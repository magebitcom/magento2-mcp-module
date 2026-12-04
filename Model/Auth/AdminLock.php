<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Auth;

use Magento\User\Model\User;

/**
 * Whether an admin account is locked (`admin_user.lock_expires` in the future, set after too many failed admin
 * logins; `bin/magento admin:user:unlock` clears it). A locked admin cannot sign in to the admin panel, and their
 * MCP connections and background jobs are refused for as long as the lock lasts.
 */
class AdminLock
{
    /**
     * @param User $admin
     * @param int|null $now Unix time; the current time when null.
     * @return bool
     */
    public static function isLocked(User $admin, ?int $now = null): bool
    {
        $lockExpires = $admin->getData('lock_expires');
        if (!is_string($lockExpires) || $lockExpires === '') {
            return false;
        }
        // Stored in UTC, as Magento writes it.
        $until = strtotime($lockExpires . ' UTC');
        return $until !== false && $until > ($now ?? time());
    }
}
