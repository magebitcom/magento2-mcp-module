<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\OAuth;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Exception\OAuthException;
use Magebit\Mcp\Model\Auth\AdminLock;
use Magebit\Mcp\Model\Auth\AdminUserLookup;
use Magebit\Mcp\Model\Auth\TokenHasher;
use Magebit\Mcp\Model\TokenRepository;
use Magebit\Mcp\Model\Tool\WriteMode;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * Revoke-on-use refresh-token rotation per OAuth 2.1 §6.1.
 *
 * Rotation is gated by a compare-and-swap on `revoked_at`: only the caller that flips the
 * presented refresh from active to revoked gets to mint the successor pair. A racing caller
 * (legitimate retry or attacker replay) sees the row already revoked, which is the §6.1
 * reuse-detection signal — at that point the entire chain rotated from the reused refresh
 * is revoked and the client is forced to re-authorize.
 */
class RefreshTokenRotator
{
    /**
     * @param TokenHasher $tokenHasher
     * @param RefreshTokenRepository $refreshTokenRepository
     * @param TokenRepository $tokenRepository
     * @param ClientRepository $clientRepository
     * @param AccessTokenIssuer $accessTokenIssuer
     * @param LoggerInterface $logger
     * @param ToolRegistryInterface $toolRegistry
     * @param AdminUserLookup $adminUserLookup
     * @param AdminAuthorizationGate $adminAuthorizationGate
     */
    public function __construct(
        private readonly TokenHasher $tokenHasher,
        private readonly RefreshTokenRepository $refreshTokenRepository,
        private readonly TokenRepository $tokenRepository,
        private readonly ClientRepository $clientRepository,
        private readonly AccessTokenIssuer $accessTokenIssuer,
        private readonly LoggerInterface $logger,
        private readonly ToolRegistryInterface $toolRegistry,
        private readonly AdminUserLookup $adminUserLookup,
        private readonly AdminAuthorizationGate $adminAuthorizationGate
    ) {
    }

    /**
     * @param string $presentedRefreshToken
     * @param int $oauthClientId
     * @return IssuedTokenPair
     * @throws OAuthException
     */
    public function rotate(string $presentedRefreshToken, int $oauthClientId): IssuedTokenPair
    {
        $hash = $this->tokenHasher->hash($presentedRefreshToken);

        try {
            $stored = $this->refreshTokenRepository->getByHash($hash);
        } catch (NoSuchEntityException) {
            throw new OAuthException('invalid_grant', 'Refresh token not recognized.');
        }

        if ($stored->getOAuthClientId() !== $oauthClientId) {
            throw new OAuthException('invalid_grant', 'Refresh token does not belong to this client.');
        }

        $storedId = (int) $stored->getId();

        // Revoked is checked first so a replayed token that is also expired still triggers reuse detection.
        if ($stored->isRevoked()) {
            // Already-revoked refresh presented again → §6.1 reuse-detected. Either an
            // attacker replayed, or the legitimate client retried after a successful rotate
            // race lost. Either way: revoke the chain rooted at this token and demand
            // re-authorization.
            $this->revokeChain($storedId);
            throw new OAuthException('invalid_grant', 'Refresh token reuse detected.');
        }
        if ($stored->isExpired()) {
            throw new OAuthException('invalid_grant', 'Refresh token is expired.');
        }

        try {
            $oldAccessToken = $this->tokenRepository->getById($stored->getAccessTokenId());
        } catch (NoSuchEntityException) {
            throw new OAuthException('invalid_grant', 'Linked access token row missing.');
        }

        // Rotation revokes the refresh before its access token, so a live refresh paired with a revoked
        // access token means the connection itself was revoked (grid, CLI, client-wide revoke, re-auth
        // policy). The refresh dies with it, and stays dead if the client is re-enabled or re-keyed.
        if ($oldAccessToken->isRevoked()) {
            if (!$this->refreshTokenRepository->revoke($storedId)) {
                // A concurrent rotation of this refresh won and revoked both: this caller lost, which is reuse.
                $this->revokeChain($storedId);
                throw new OAuthException('invalid_grant', 'Refresh token reuse detected.');
            }
            throw new OAuthException(
                'invalid_grant',
                'This connection was revoked; re-authorise the connection.'
            );
        }

        try {
            $client = $this->clientRepository->getById($oauthClientId);
        } catch (NoSuchEntityException) {
            throw new OAuthException('invalid_client', 'Client no longer exists.', 401);
        }

        // Resolved before anything is revoked, so a refused refresh leaves the pair untouched. The client's current
        // limits apply on every refresh: its admin gate, and its tool cap, which narrows the grant and never widens it.
        $this->assertClientStillAllowsAdmin($client, $oldAccessToken->getAdminUserId());
        $toolNames = $this->withinClientCap(
            $this->replayableToolNames($oldAccessToken->getScopes()),
            $client->getAllowedTools(),
            $oldAccessToken->getAllowWrites()
        );
        // The write flag never outlives the write tools: a grant narrowed to read tools only is a read-only grant,
        // as the code exchange would issue it. A flag that was off stays off.
        $allowWrites = $oldAccessToken->getAllowWrites()
            && ($toolNames === null || $this->hasWriteTool($toolNames));

        // CAS revoke. Lost race → another caller already rotated this refresh: the row they
        // minted is downstream, so revoke the chain and signal §6.1 reuse to the caller.
        if (!$this->refreshTokenRepository->revoke($storedId)) {
            $this->revokeChain($storedId);
            throw new OAuthException('invalid_grant', 'Refresh token reuse detected.');
        }
        $this->tokenRepository->revoke((int) $oldAccessToken->getId());

        // Preserve the original grant across rotation, narrowed as above. The OAuth-protocol scope summary
        // is recomputed by the issuer from the tool list, so we only need to forward
        // the per-tool allowlist + write flag here, plus the record of what consent offered
        // (unchanged, so grant drift keeps counting from the original consent).
        return $this->accessTokenIssuer->issue(
            oauthClientId: $oauthClientId,
            oauthClientName: $client->getName(),
            adminUserId: $oldAccessToken->getAdminUserId(),
            allowWrites: $allowWrites,
            toolNames: $toolNames,
            parentRefreshTokenId: $storedId,
            offeredTools: $oldAccessToken->getOfferedTools()
        );
    }

    /**
     * The grant to replay. A wildcard (null) stays the wildcard, so the connection keeps seeing new tools.
     * A literal list loses the names that are no longer registered and never gains any. A grant without
     * tools (`[]`, or a list that loses every name) is refused: replaying `[]` would be stored as the wildcard.
     *
     * @param array<int, string>|null $scopes
     * @return array<int, string>|null
     * @throws OAuthException
     */
    private function replayableToolNames(?array $scopes): ?array
    {
        if ($scopes === null) {
            return null;
        }
        if ($scopes === []) {
            throw new OAuthException(
                'invalid_grant',
                'This connection grants no tools; re-authorise the connection.'
            );
        }
        $kept = array_values(array_filter(
            $scopes,
            fn (string $name): bool => $this->toolRegistry->has($name)
        ));
        if ($kept === []) {
            throw new OAuthException(
                'invalid_grant',
                'None of the tools this connection was granted exist any more; re-authorise the connection.'
            );
        }
        return $kept;
    }

    /**
     * @param Client $client
     * @param int $adminUserId
     * @return void
     * @throws OAuthException
     */
    private function assertClientStillAllowsAdmin(Client $client, int $adminUserId): void
    {
        try {
            $admin = $this->adminUserLookup->getById($adminUserId);
        } catch (NoSuchEntityException) {
            throw new OAuthException('invalid_grant', 'The admin user of this connection no longer exists.');
        }
        // Refused, not revoked: like a personal token, the connection works again once the admin user is
        // reactivated or the lock has passed.
        if ((int) $admin->getIsActive() !== 1) {
            throw new OAuthException('invalid_grant', 'The admin user of this connection is inactive.');
        }
        if (AdminLock::isLocked($admin)) {
            throw new OAuthException(
                'invalid_grant',
                'The admin user of this connection is locked; try again once the lock has passed.'
            );
        }
        if (!$this->adminAuthorizationGate->decide($client, $admin)->isAllowed()) {
            throw new OAuthException(
                'invalid_grant',
                'The client no longer allows this admin user; re-authorise the connection.'
            );
        }
    }

    /**
     * The grant narrowed to what the client may grant now. A wildcard cap leaves it as it is; a literal cap turns a
     * wildcard grant into the cap's registered tools and cuts a literal grant to the tools in both. A grant without
     * writes keeps no write tool, so the narrowed list (and the scope summarised from it) never exceeds its write flag.
     *
     * @param array<int, string>|null $toolNames
     * @param array<int, string> $clientCap
     * @param bool $allowWrites
     * @return array<int, string>|null
     * @throws OAuthException When nothing is left.
     */
    private function withinClientCap(?array $toolNames, array $clientCap, bool $allowWrites): ?array
    {
        if (ToolGrantResolver::isWildcard($clientCap)) {
            return $toolNames;
        }
        $kept = $toolNames === null
            ? array_values(array_filter($clientCap, fn (string $name): bool => $this->toolRegistry->has($name)))
            : array_values(array_intersect($toolNames, $clientCap));
        if (!$allowWrites) {
            $kept = array_values(array_filter($kept, fn (string $name): bool => !$this->isWriteTool($name)));
        }
        if ($kept === []) {
            throw new OAuthException(
                'invalid_grant',
                'The client no longer allows any tool this connection was granted; re-authorise the connection.'
            );
        }
        return $kept;
    }

    /**
     * @param array<int, string> $toolNames
     * @return bool
     */
    private function hasWriteTool(array $toolNames): bool
    {
        foreach ($toolNames as $name) {
            if ($this->isWriteTool($name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string $name
     * @return bool
     */
    private function isWriteTool(string $name): bool
    {
        try {
            return $this->toolRegistry->get($name)->getWriteMode() === WriteMode::WRITE;
        } catch (NoSuchEntityException) {
            return false;
        }
    }

    /**
     * Walks the rotation chain rooted at the given refresh-token id and revokes every
     * descendant (refresh + paired access). The root itself was already revoked by the
     * caller. Bounded depth so a corrupted FK loop can't spin forever.
     *
     * @param int $rootId
     * @return void
     */
    private function revokeChain(int $rootId): void
    {
        $this->logger->warning(
            'OAuth refresh-token reuse detected; revoking rotation chain.',
            ['root_refresh_token_id' => $rootId]
        );

        $frontier = [$rootId];
        $depth = 0;
        while ($frontier !== [] && $depth < 32) {
            $next = [];
            foreach ($frontier as $parentId) {
                foreach ($this->refreshTokenRepository->getChildren($parentId) as $child) {
                    $childId = $child->getId();
                    if ($childId === null) {
                        continue;
                    }
                    $this->refreshTokenRepository->revoke($childId);
                    try {
                        $this->tokenRepository->revoke($child->getAccessTokenId());
                    } catch (NoSuchEntityException) {
                        // Access row already gone (cron purge or admin delete) — refresh row
                        // is still revoked, which is what matters for §6.1 enforcement.
                    }
                    $next[] = $childId;
                }
            }
            $frontier = $next;
            $depth++;
        }
    }
}
