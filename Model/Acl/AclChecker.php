<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Acl;

use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\AuthorizationFactory;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Authorization\Policy\Acl as AclPolicy;
use Magento\User\Model\User;
use Throwable;

/**
 * Checks whether a specific admin user may use a specific ACL resource, giving the answer the admin panel
 * would give that user.
 *
 * MCP requests have no admin session, so Magento's RoleLocator knows no role. The check runs through a
 * {@see \Magento\Framework\Authorization} created for the user's ACL role, so plugins on
 * `Authorization::isAllowed()` (such as Hyvä Advanced Admin Permissions' deny roles, extra roles and
 * expiring grants) take part, and the user is published through `UserContextInterface` while it runs
 * ({@see AclEvaluationScope}). Without such plugins the answer is the plain ACL's, as before.
 *
 * A resource that is not in the merged ACL tree is denied to every role, including one allowed everything.
 */
class AclChecker
{
    /**
     * @var array<string, AuthorizationInterface>
     */
    private array $authorizations = [];

    /**
     * @param AclBuilder $aclBuilder
     * @param AuthorizationFactory $authorizationFactory
     * @param AclPolicy $aclPolicy The ACL policy itself, not the PolicyInterface preference (allow-all by default).
     * @param AclEvaluationScope $evaluationScope
     */
    public function __construct(
        private readonly AclBuilder $aclBuilder,
        private readonly AuthorizationFactory $authorizationFactory,
        private readonly AclPolicy $aclPolicy,
        private readonly AclEvaluationScope $evaluationScope
    ) {
    }

    /**
     * @param User $user
     * @param string $resource
     * @return bool
     */
    public function isAllowed(User $user, string $resource): bool
    {
        $aclRole = (string) $user->getAclRole();
        $userId = $user->getId();
        if ($aclRole === '' || $resource === '' || !is_scalar($userId) || (int) $userId <= 0) {
            return false;
        }
        try {
            if (!$this->aclBuilder->getAcl()->hasResource($resource)) {
                return false;
            }
            return (bool) $this->evaluationScope->run(
                (int) $userId,
                fn (): bool => (bool) $this->authorizationFor($aclRole)->isAllowed($resource)
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param string $aclRole
     * @return AuthorizationInterface
     */
    private function authorizationFor(string $aclRole): AuthorizationInterface
    {
        return $this->authorizations[$aclRole] ??= $this->authorizationFactory->create([
            'aclPolicy' => $this->aclPolicy,
            'roleLocator' => new FixedRoleLocator($aclRole),
        ]);
    }
}
