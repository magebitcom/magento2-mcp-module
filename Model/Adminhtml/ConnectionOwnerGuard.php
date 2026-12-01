<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Adminhtml;

use Magebit\Mcp\Model\Acl\AclChecker;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\User;

/**
 * Decides for which admin user the signed-in admin may create an MCP connection in the admin panel.
 *
 * A connection runs with its admin user's permissions, so it is created for the signed-in admin's own user
 * by default. Creating one for another admin user needs {@see self::OTHER_ADMINS_RESOURCE}, and even then only
 * for an admin user whose permissions are all held by the signed-in admin too: a connection never carries a
 * permission the admin who created it does not have. The CLI is not covered; shell access is full trust.
 */
class ConnectionOwnerGuard
{
    public const OTHER_ADMINS_RESOURCE = 'Magebit_Mcp::mcp_tokens_other_admins';

    /**
     * @param Session $authSession
     * @param AuthorizationInterface $authorization
     * @param AclChecker $aclChecker
     * @param AclBuilder $aclBuilder
     */
    public function __construct(
        private readonly Session $authSession,
        private readonly AuthorizationInterface $authorization,
        private readonly AclChecker $aclChecker,
        private readonly AclBuilder $aclBuilder
    ) {
    }

    /**
     * Id of the signed-in admin user, or null without one.
     *
     * @return int|null
     */
    public function currentUserId(): ?int
    {
        $user = $this->authSession->getUser();
        if (!$user instanceof User) {
            return null;
        }
        $id = $user->getId();
        return is_scalar($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * Whether the signed-in admin may pick an admin user other than their own.
     *
     * @return bool
     */
    public function mayChooseOtherAdmins(): bool
    {
        return $this->authorization->isAllowed(self::OTHER_ADMINS_RESOURCE);
    }

    /**
     * Whether the signed-in admin may see the tool permissions of the given admin user.
     *
     * @param int $adminUserId
     * @return bool
     */
    public function mayView(int $adminUserId): bool
    {
        $current = $this->currentUserId();
        if ($current !== null && $current === $adminUserId) {
            return true;
        }
        return $this->mayChooseOtherAdmins();
    }

    /**
     * Refuses an admin user the signed-in admin may not create a connection for.
     *
     * @param User $target
     * @return void
     * @throws LocalizedException
     */
    public function assertMayIssueFor(User $target): void
    {
        $current = $this->currentUserId();
        if ($current === null) {
            throw new LocalizedException(__('Sign in again to create a connection.'));
        }
        $targetId = $target->getId();
        if (is_scalar($targetId) && (int) $targetId === $current) {
            return;
        }
        if (!$this->mayChooseOtherAdmins()) {
            throw new LocalizedException(
                __('Your role allows creating connections only for your own admin user.')
            );
        }
        foreach ($this->aclBuilder->getAcl()->getResources() as $resource) {
            $resource = (string) $resource;
            if ($this->aclChecker->isAllowed($target, $resource) && !$this->authorization->isAllowed($resource)) {
                throw new LocalizedException(__(
                    'The selected admin user has permissions your role does not have (%1). '
                    . 'A connection can only be created for an admin user whose permissions you hold too.',
                    $resource
                ));
            }
        }
    }
}
