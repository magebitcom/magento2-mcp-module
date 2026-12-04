<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\OAuth;

use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Exception\OAuthException;
use Magebit\Mcp\Model\Auth\TokenHasher;
use Magebit\Mcp\Model\OAuth\AccessTokenIssuer;
use Magebit\Mcp\Model\OAuth\Client;
use Magebit\Mcp\Model\OAuth\ClientRepository;
use Magebit\Mcp\Model\OAuth\IssuedTokenPair;
use Magebit\Mcp\Model\OAuth\RefreshToken;
use Magebit\Mcp\Model\OAuth\RefreshTokenRepository;
use Magebit\Mcp\Model\OAuth\RefreshTokenRotator;
use Magebit\Mcp\Model\Token;
use Magebit\Mcp\Model\TokenRepository;
use Magento\Framework\Exception\NoSuchEntityException;
use Magebit\Mcp\Model\Auth\AdminUserLookup;
use Magebit\Mcp\Model\OAuth\AdminAuthorizationDecision;
use Magebit\Mcp\Model\OAuth\AdminAuthorizationGate;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use Magebit\Mcp\Api\ToolInterface;
use Magebit\Mcp\Model\Tool\WriteMode;
use PHPUnit\Framework\TestCase;

class RefreshTokenRotatorTest extends TestCase
{
    public function testRotateRejectsUnknownRefreshToken(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->with('presented')->willReturn('h');

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->with('h')
            ->willThrowException(NoSuchEntityException::singleField('token_hash', '<redacted>'));

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $this->createMock(TokenRepository::class),
            $this->createMock(ClientRepository::class),
            $this->createMock(AccessTokenIssuer::class),
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame(400, $e->httpStatus);
            self::assertSame('Refresh token not recognized.', $e->getMessage());
        }
    }

    public function testRotateRejectsRefreshFromDifferentClient(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getOAuthClientId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->expects(self::never())->method('revoke');

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->expects(self::never())->method('revoke');

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $this->createMock(ClientRepository::class),
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Refresh token does not belong to this client.', $e->getMessage());
        }
    }

    public function testRotateRejectsExpiredToken(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(true);
        $refresh->method('isRevoked')->willReturn(false);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->expects(self::never())->method('revoke');

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->expects(self::never())->method('revoke');

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $this->createMock(ClientRepository::class),
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Refresh token is expired.', $e->getMessage());
        }
    }

    public function testRotateOnReusedRevokedTokenWalksTheChainAndThrows(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $reused = $this->createMock(RefreshToken::class);
        $reused->method('getId')->willReturn(33);
        $reused->method('getOAuthClientId')->willReturn(7);
        $reused->method('isExpired')->willReturn(false);
        $reused->method('isRevoked')->willReturn(true);

        $child = $this->createMock(RefreshToken::class);
        $child->method('getId')->willReturn(34);
        $child->method('getAccessTokenId')->willReturn(101);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($reused);
        $refreshRepo->method('getChildren')->willReturnCallback(
            static fn (int $id): array => $id === 33 ? [$child] : []
        );
        $refreshRepo->expects(self::once())->method('revoke')->with(34)->willReturn(true);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->expects(self::once())->method('revoke')->with(101);

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $this->createMock(ClientRepository::class),
            $issuer,
            $logger,
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Refresh token reuse detected.', $e->getMessage());
        }
    }

    public function testRotateOnRevokedAndExpiredTokenStillDetectsReuse(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        // Some databases reset expires_at to "now" when the row is revoked, so a replay looks expired too.
        $reused = $this->createMock(RefreshToken::class);
        $reused->method('getId')->willReturn(33);
        $reused->method('getOAuthClientId')->willReturn(7);
        $reused->method('isExpired')->willReturn(true);
        $reused->method('isRevoked')->willReturn(true);

        $child = $this->createMock(RefreshToken::class);
        $child->method('getId')->willReturn(34);
        $child->method('getAccessTokenId')->willReturn(101);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($reused);
        $refreshRepo->method('getChildren')->willReturnCallback(
            static fn (int $id): array => $id === 33 ? [$child] : []
        );
        $refreshRepo->expects(self::once())->method('revoke')->with(34)->willReturn(true);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->expects(self::once())->method('revoke')->with(101);

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $this->createMock(ClientRepository::class),
            $issuer,
            $logger,
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Refresh token reuse detected.', $e->getMessage());
        }
    }

    public function testRotateOnLostCasRaceTreatsAsReuseAndThrows(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        // Lost the CAS race — revoke returns false, no descendants.
        $refreshRepo->expects(self::once())->method('revoke')->with(33)->willReturn(false);
        $refreshRepo->method('getChildren')->willReturn([]);

        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->with(99)->willReturn($accessToken);
        $tokenRepo->expects(self::never())->method('revoke');

        $client = $this->createMock(Client::class);
        $client->method('getAllowedTools')->willReturn(['*']);
        $clientRepo = $this->createMock(ClientRepository::class);
        $clientRepo->method('getById')->willReturn($client);

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $clientRepo,
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Refresh token reuse detected.', $e->getMessage());
        }
    }

    public function testRotateRejectsIfPairedAccessTokenMissing(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->expects(self::never())->method('revoke');

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->with(99)
            ->willThrowException(NoSuchEntityException::singleField('id', 99));
        $tokenRepo->expects(self::never())->method('revoke');

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $this->createMock(ClientRepository::class),
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame('Linked access token row missing.', $e->getMessage());
        }
    }

    public function testRotateRefusesRefreshWhosePairedAccessTokenWasRevoked(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->expects(self::once())->method('revoke')->with(33)->willReturn(true);

        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);
        $accessToken->method('isRevoked')->willReturn(true);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->with(99)->willReturn($accessToken);

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $clientRepo = $this->createMock(ClientRepository::class);
        $clientRepo->method('getById')->willReturn($this->createMock(Client::class));

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $clientRepo,
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_grant', $e->oauthError);
            self::assertSame(
                'This connection was revoked; re-authorise the connection.',
                $e->getMessage()
            );
        }
    }

    public function testRotateRefusesAGrantWithoutTools(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->expects(self::never())->method('revoke');

        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);
        $accessToken->method('isRevoked')->willReturn(false);
        $accessToken->method('getScopes')->willReturn([]);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->willReturn($accessToken);

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $clientRepo = $this->createMock(ClientRepository::class);
        $clientRepo->method('getById')->willReturn($this->createMock(Client::class));

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $clientRepo,
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('grants no tools');
        $rotator->rotate('presented', 7);
    }

    /**
     * A concurrent rotation of the same refresh revoked it and its access token between the read and this check:
     * the caller lost the rotation, which is reuse, so the chain the winner started is revoked.
     */
    public function testRotateTreatsALostRaceOnARevokedConnectionAsReuse(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $child = $this->createMock(RefreshToken::class);
        $child->method('getId')->willReturn(34);
        $child->method('getAccessTokenId')->willReturn(100);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->method('revoke')->willReturnCallback(static fn (int $id): bool => $id !== 33);
        $refreshRepo->method('getChildren')->willReturnCallback(
            static fn (int $parent): array => $parent === 33 ? [$child] : []
        );

        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);
        $accessToken->method('isRevoked')->willReturn(true);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->with(99)->willReturn($accessToken);
        $tokenRepo->expects(self::once())->method('revoke')->with(100);

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $this->createMock(ClientRepository::class),
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Refresh token reuse detected.');
        $rotator->rotate('presented', 7);
    }

    public function testRotateRejectsIfClientNoLongerExists(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->expects(self::never())->method('revoke');

        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->with(99)->willReturn($accessToken);
        $tokenRepo->expects(self::never())->method('revoke');

        $clientRepo = $this->createMock(ClientRepository::class);
        $clientRepo->method('getById')->with(7)
            ->willThrowException(NoSuchEntityException::singleField('id', 7));

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $clientRepo,
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        try {
            $rotator->rotate('presented', 7);
            self::fail('Expected OAuthException');
        } catch (OAuthException $e) {
            self::assertSame('invalid_client', $e->oauthError);
            self::assertSame(401, $e->httpStatus);
            self::assertSame('Client no longer exists.', $e->getMessage());
        }
    }

    public function testRotateHappyPathRevokesOldAndIssuesNewWithParentLink(): void
    {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->with('presented')->willReturn('h');

        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('isExpired')->willReturn(false);
        $refresh->method('isRevoked')->willReturn(false);
        $refresh->method('getAccessTokenId')->willReturn(99);

        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->with('h')->willReturn($refresh);
        $refreshRepo->expects(self::once())->method('revoke')->with(33)->willReturn(true);

        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);
        $accessToken->method('getAdminUserId')->willReturn(42);
        $accessToken->method('getAllowWrites')->willReturn(true);
        $accessToken->method('getScopes')->willReturn(['catalog.product.list']);

        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->with(99)->willReturn($accessToken);
        $tokenRepo->expects(self::once())->method('revoke')->with(99)->willReturn($accessToken);

        $client = $this->createMock(Client::class);
        $client->method('getName')->willReturn('Claude');
        $client->method('getAllowedTools')->willReturnCallback(fn (): array => $this->clientCap);

        $clientRepo = $this->createMock(ClientRepository::class);
        $clientRepo->method('getById')->with(7)->willReturn($client);

        $expectedPair = new IssuedTokenPair(
            accessToken: 'new-access',
            accessTokenId: 100,
            expiresIn: 3600,
            refreshToken: 'new-refresh',
            refreshTokenId: 34,
            grantedScope: 'mcp:read mcp:write'
        );

        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())
            ->method('issue')
            ->with(7, 'Claude', 42, false, ['catalog.product.list'], 33)
            ->willReturn($expectedPair);

        $rotator = new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $clientRepo,
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );

        $pair = $rotator->rotate('presented', 7);

        self::assertSame($expectedPair, $pair);
    }

    /**
     * @var array<int, string> Tools the OAuth client may grant now; `*` is every tool.
     */
    private array $clientCap = ['*'];

    private bool $gateAllows = true;

    private int $adminActive = 1;

    private ?string $adminLockExpires = null;

    public function testRefreshNarrowsALiteralGrantToTheClientsCurrentCap(): void
    {
        $this->clientCap = ['catalog.product.list'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, false, ['catalog.product.list'], 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(['catalog.product.list', 'sales.order.get'], $issuer)->rotate('presented', 7);
    }

    public function testRefreshTurnsAWildcardGrantIntoTheClientsCurrentLiteralCap(): void
    {
        $this->clientCap = ['catalog.product.list'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, false, ['catalog.product.list'], 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(null, $issuer)->rotate('presented', 7);
    }

    public function testRefreshIsRefusedWhenAWildcardGrantMeetsACapOfUnregisteredTools(): void
    {
        $this->clientCap = ['gone.tool.name'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');

        $this->expectException(OAuthException::class);
        $this->rotatorFor(null, $issuer)->rotate('presented', 7);
    }

    public function testARefreshNarrowedToReadOnlyToolsClearsTheWriteFlag(): void
    {
        $this->clientCap = ['catalog.product.list'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, false, ['catalog.product.list'], 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(['catalog.product.list', 'system.cache.flush'], $issuer)->rotate('presented', 7);
    }

    public function testARefreshKeepsTheWriteFlagWhileAWriteToolRemains(): void
    {
        $this->clientCap = ['catalog.product.list', 'system.cache.flush'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, true, ['catalog.product.list', 'system.cache.flush'], 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(['catalog.product.list', 'system.cache.flush'], $issuer)->rotate('presented', 7);
    }

    public function testARefreshOfAWildcardGrantUnderAWildcardCapKeepsTheWriteFlag(): void
    {
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, true, null, 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(null, $issuer)->rotate('presented', 7);
    }

    public function testARefreshOfAReadOnlyWildcardGrantKeepsOnlyReadToolsOfALiteralCap(): void
    {
        $this->clientCap = ['catalog.product.list', 'system.cache.flush'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, false, ['catalog.product.list'], 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(null, $issuer, null, false)->rotate('presented', 7);
    }

    public function testARefreshOfAReadOnlyGrantKeepsNoWriteToolOfItsOwnList(): void
    {
        $this->clientCap = ['catalog.product.list', 'system.cache.flush'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')
            ->with(7, 'Claude', 42, false, ['catalog.product.list'], 33)
            ->willReturn($this->issuedPair());

        $this->rotatorFor(['catalog.product.list', 'system.cache.flush'], $issuer, null, false)
            ->rotate('presented', 7);
    }

    public function testARefreshOfAReadOnlyGrantIsRefusedWhenTheCapHasOnlyWriteTools(): void
    {
        $this->clientCap = ['system.cache.flush'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');
        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->expects(self::never())->method('revoke');

        $this->expectException(OAuthException::class);
        $this->rotatorFor(null, $issuer, $refreshRepo, false)->rotate('presented', 7);
    }

    public function testRefreshIsRefusedWhenTheClientNoLongerAllowsAnyGrantedTool(): void
    {
        $this->clientCap = ['sales.order.get'];
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');
        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->expects(self::never())->method('revoke');

        $this->expectException(OAuthException::class);
        $this->rotatorFor(['catalog.product.list'], $issuer, $refreshRepo)->rotate('presented', 7);
    }

    public function testRefreshIsRefusedWhileTheAdminIsInactive(): void
    {
        $this->adminActive = 0;
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');
        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->expects(self::never())->method('revoke');

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('inactive');
        $this->rotatorFor(['catalog.product.list'], $issuer, $refreshRepo)->rotate('presented', 7);
    }

    public function testRefreshIsRefusedWhileTheAdminIsLocked(): void
    {
        $this->adminLockExpires = gmdate('Y-m-d H:i:s', time() + 600);
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');
        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->expects(self::never())->method('revoke');

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('locked');
        $this->rotatorFor(['catalog.product.list'], $issuer, $refreshRepo)->rotate('presented', 7);
    }

    /**
     * A lock is temporary: the refresh refused during it is left as it was and works once the lock has passed.
     *
     * @return void
     */
    public function testTheSameRefreshWorksAgainOnceTheLockHasPassed(): void
    {
        $this->adminLockExpires = gmdate('Y-m-d H:i:s', time() + 600);
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::once())->method('issue')->willReturn($this->issuedPair());
        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->expects(self::once())->method('revoke')->with(33)->willReturn(true);
        $rotator = $this->rotatorFor(['catalog.product.list'], $issuer, $refreshRepo);

        try {
            $rotator->rotate('presented', 7);
            self::fail('A refresh for a locked admin was not refused.');
        } catch (OAuthException) {
            // Refused while the lock lasts.
        }
        $this->adminLockExpires = gmdate('Y-m-d H:i:s', time() - 60);

        self::assertSame('new-access', $rotator->rotate('presented', 7)->accessToken);
    }

    public function testRefreshIsRefusedWhenTheClientNoLongerAllowsTheAdmin(): void
    {
        $this->gateAllows = false;
        $issuer = $this->createMock(AccessTokenIssuer::class);
        $issuer->expects(self::never())->method('issue');
        $refreshRepo = $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->expects(self::never())->method('revoke');

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('no longer allows this admin user');
        $this->rotatorFor(['catalog.product.list'], $issuer, $refreshRepo)->rotate('presented', 7);
    }

    /**
     * A happy-path rotator for refresh 33 of client 7, paired with access token 99 of admin 42.
     *
     * @param array<int, string>|null $scopes
     * @param AccessTokenIssuer $issuer
     * @param (RefreshTokenRepository&MockObject)|null $refreshRepo
     * @return RefreshTokenRotator
     */
    private function rotatorFor(
        ?array $scopes,
        AccessTokenIssuer $issuer,
        ?RefreshTokenRepository $refreshRepo = null,
        bool $allowWrites = true
    ): RefreshTokenRotator {
        $hasher = $this->createMock(TokenHasher::class);
        $hasher->method('hash')->willReturn('h');
        $refresh = $this->createMock(RefreshToken::class);
        $refresh->method('getId')->willReturn(33);
        $refresh->method('getOAuthClientId')->willReturn(7);
        $refresh->method('getAccessTokenId')->willReturn(99);
        $refreshRepo ??= $this->createMock(RefreshTokenRepository::class);
        $refreshRepo->method('getByHash')->willReturn($refresh);
        $refreshRepo->method('revoke')->willReturn(true);
        $accessToken = $this->createMock(Token::class);
        $accessToken->method('getId')->willReturn(99);
        $accessToken->method('getAdminUserId')->willReturn(42);
        $accessToken->method('getAllowWrites')->willReturn($allowWrites);
        $accessToken->method('getScopes')->willReturn($scopes);
        $tokenRepo = $this->createMock(TokenRepository::class);
        $tokenRepo->method('getById')->willReturn($accessToken);
        $client = $this->createMock(Client::class);
        $client->method('getName')->willReturn('Claude');
        $client->method('getAllowedTools')->willReturnCallback(fn (): array => $this->clientCap);
        $clientRepo = $this->createMock(ClientRepository::class);
        $clientRepo->method('getById')->willReturn($client);

        return new RefreshTokenRotator(
            $hasher,
            $refreshRepo,
            $tokenRepo,
            $clientRepo,
            $issuer,
            $this->createMock(LoggerInterface::class),
            $this->adminLookup(),
            $this->gate(),
            $this->registry()
        );
    }

    /**
     * @return ToolRegistryInterface Knows the tool names these tests grant.
     */
    private function registry(): ToolRegistryInterface
    {
        $known = ['catalog.product.list', 'sales.order.get', 'system.cache.flush'];
        $registry = $this->createMock(ToolRegistryInterface::class);
        $registry->method('has')->willReturnCallback(
            static fn (string $name): bool => in_array($name, $known, true)
        );
        $registry->method('get')->willReturnCallback(function (string $name): ToolInterface {
            $tool = $this->createMock(ToolInterface::class);
            $tool->method('getName')->willReturn($name);
            $tool->method('getWriteMode')->willReturn(
                $name === 'system.cache.flush' ? WriteMode::WRITE : WriteMode::READ
            );
            return $tool;
        });
        return $registry;
    }

    /**
     * @return IssuedTokenPair
     */
    private function issuedPair(): IssuedTokenPair
    {
        return new IssuedTokenPair(
            accessToken: 'new-access',
            accessTokenId: 100,
            expiresIn: 3600,
            refreshToken: 'new-refresh',
            refreshTokenId: 34,
            grantedScope: 'mcp:read'
        );
    }

    /**
     * @return AdminUserLookup
     */
    private function adminLookup(): AdminUserLookup
    {
        $admin = $this->createMock(User::class);
        $admin->method('getIsActive')->willReturnCallback(fn (): int => $this->adminActive);
        $admin->method('getData')->willReturnCallback(
            fn (string $key = ''): mixed => $key === 'lock_expires' ? $this->adminLockExpires : null
        );
        $lookup = $this->createMock(AdminUserLookup::class);
        $lookup->method('getById')->willReturn($admin);
        return $lookup;
    }

    /**
     * @return AdminAuthorizationGate Answers as $this->gateAllows says.
     */
    private function gate(): AdminAuthorizationGate
    {
        $gate = $this->createMock(AdminAuthorizationGate::class);
        $gate->method('decide')->willReturnCallback(
            fn (): AdminAuthorizationDecision => $this->gateAllows
                ? AdminAuthorizationDecision::ALLOW
                : AdminAuthorizationDecision::DENIED_NOT_WHITELISTED
        );
        return $gate;
    }

}
