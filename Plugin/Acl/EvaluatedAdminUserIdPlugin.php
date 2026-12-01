<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Plugin\Acl;

use Magebit\Mcp\Model\Acl\AclEvaluationScope;

/**
 * Optional integration with Hyvä Advanced Admin Permissions, declared in di.xml only (no PHP dependency).
 *
 * That module finds the admin a permission check is about through its admin-user-id resolver, which reads the
 * admin session in the admin panel. While {@see \Magebit\Mcp\Model\Acl\AclChecker} answers a check for another
 * admin user (a connection created for them, their tool tree), the resolver reports that admin user instead,
 * so their own roles, deny roles and grant expiry decide. No effect outside a check, or without the module.
 */
class EvaluatedAdminUserIdPlugin
{
    /**
     * @param AclEvaluationScope $evaluationScope
     */
    public function __construct(
        private readonly AclEvaluationScope $evaluationScope
    ) {
    }

    /**
     * @param object $subject
     * @param int|null $result
     * @return int|null
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetUserId(object $subject, ?int $result): ?int
    {
        return $this->evaluationScope->getUserId() ?? $result;
    }
}
