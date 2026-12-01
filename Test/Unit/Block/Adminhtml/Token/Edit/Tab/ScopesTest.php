<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Block\Adminhtml\Token\Edit\Tab;

use Magebit\Mcp\Api\ToolRegistryInterface;
use Magebit\Mcp\Block\Adminhtml\Token\Edit\Tab\Scopes;
use Magebit\Mcp\Helper\Acl\ToolResourceTree;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Model\Adminhtml\FormDataPersistence;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\TestCase;

class ScopesTest extends TestCase
{
    public function testInitialTreeShowsARestoredAdminTheSessionMayView(): void
    {
        $tree = $this->createMock(ToolResourceTree::class);
        $tree->expects(self::once())->method('build')->with(9)->willReturn([]);

        $this->block($tree, true)->getInitialTreeJson();
    }

    public function testInitialTreeHidesARestoredAdminTheSessionMayNotView(): void
    {
        $tree = $this->createMock(ToolResourceTree::class);
        $tree->expects(self::once())->method('build')->with(null)->willReturn([]);

        $this->block($tree, false)->getInitialTreeJson();
    }

    /**
     * @param ToolResourceTree $tree
     * @param bool $mayView
     * @return Scopes
     */
    private function block(ToolResourceTree $tree, bool $mayView): Scopes
    {
        $persistence = $this->createMock(FormDataPersistence::class);
        $persistence->method('get')->willReturn(['admin_user_id' => '9']);
        $json = $this->createMock(Json::class);
        $json->method('serialize')->willReturn('[]');
        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('mayView')->with(9)->willReturn($mayView);

        $objectManager = new ObjectManager($this);
        $objectManager->prepareObjectManager();
        /** @var Scopes $block */
        $block = $objectManager->getObject(Scopes::class, [
            'context' => $this->createMock(Context::class),
            'toolResourceTree' => $tree,
            'toolRegistry' => $this->createMock(ToolRegistryInterface::class),
            'formDataPersistence' => $persistence,
            'jsonSerializer' => $json,
            'ownerGuard' => $guard,
        ]);
        return $block;
    }
}
