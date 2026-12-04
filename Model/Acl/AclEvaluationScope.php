<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Acl;

/**
 * The admin user an MCP permission check is being answered for, while {@see AclChecker} runs it.
 *
 * MCP callers have no admin session, so authorization plugins that look up the acting admin (Hyvä Advanced Admin
 * Permissions, for one) would otherwise not know whom to answer for. During a check the user is published through
 * {@see \Magento\Authorization\Model\UserContextInterface} (see the plugin of the same name), the way Magento's own
 * web API identifies a token's admin. Outside a check nothing changes.
 */
class AclEvaluationScope
{
    /**
     * @var int|null
     */
    private ?int $userId = null;

    /**
     * Run a permission check answered for the given admin user; the previous user is restored afterwards.
     *
     * @template T
     * @param int $userId
     * @param callable(): T $evaluation
     * @return T
     */
    public function run(int $userId, callable $evaluation): mixed
    {
        $previous = $this->userId;
        $this->userId = $userId;
        try {
            return $evaluation();
        } finally {
            $this->userId = $previous;
        }
    }

    /**
     * The admin user id of the check in progress, or null outside one.
     *
     * @return int|null
     */
    public function getUserId(): ?int
    {
        return $this->userId;
    }
}
