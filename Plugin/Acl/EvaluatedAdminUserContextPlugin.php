<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Plugin\Acl;

use Magebit\Mcp\Model\Acl\AclEvaluationScope;
use Magento\Authorization\Model\UserContextInterface;

/**
 * While {@see \Magebit\Mcp\Model\Acl\AclChecker} answers a permission check for an admin user, the user context
 * reports that admin user, so authorization plugins that read it answer for them. No effect outside a check.
 */
class EvaluatedAdminUserContextPlugin
{
    /**
     * @param AclEvaluationScope $evaluationScope
     */
    public function __construct(
        private readonly AclEvaluationScope $evaluationScope
    ) {
    }

    /**
     * @param UserContextInterface $subject
     * @param int|null $result
     * @return int|null
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetUserId(UserContextInterface $subject, $result)
    {
        return $this->evaluationScope->getUserId() ?? $result;
    }

    /**
     * @param UserContextInterface $subject
     * @param int|null $result
     * @return int|null
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterGetUserType(UserContextInterface $subject, $result)
    {
        return $this->evaluationScope->getUserId() !== null ? UserContextInterface::USER_TYPE_ADMIN : $result;
    }
}
