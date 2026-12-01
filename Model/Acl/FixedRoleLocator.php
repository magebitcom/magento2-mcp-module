<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Acl;

use Magento\Framework\Authorization\RoleLocatorInterface;

/**
 * Role locator answering with one given ACL role, so an Authorization instance evaluates that role.
 *
 * Created with `new` by {@see AclChecker}, never through the object manager, so plugins on the role
 * locator interface cannot change which role is evaluated.
 */
class FixedRoleLocator implements RoleLocatorInterface
{
    /**
     * @param string $aclRoleId
     */
    public function __construct(
        private readonly string $aclRoleId
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getAclRoleId()
    {
        return $this->aclRoleId;
    }
}
