<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Controller\Adminhtml\Token;

use Magebit\Mcp\Controller\Adminhtml\Token\ResourceTree;
use Magebit\Mcp\Helper\Acl\ToolResourceTree;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use PHPUnit\Framework\TestCase;

class ResourceTreeTest extends TestCase
{
    public function testBuildsTheTreeOfAnAdminTheSessionMayView(): void
    {
        $tree = $this->createMock(ToolResourceTree::class);
        $tree->expects(self::once())->method('build')->with(9)->willReturn([]);

        $this->controller(9, true, $tree)->execute();
    }

    public function testBuildsTheEmptyTreeForAnAdminTheSessionMayNotView(): void
    {
        $tree = $this->createMock(ToolResourceTree::class);
        $tree->expects(self::once())->method('build')->with(null)->willReturn([]);

        $this->controller(9, false, $tree)->execute();
    }

    /**
     * @param int $requestedId
     * @param bool $mayView
     * @param ToolResourceTree $tree
     * @return ResourceTree
     */
    private function controller(int $requestedId, bool $mayView, ToolResourceTree $tree): ResourceTree
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->with('admin_user_id')->willReturn((string) $requestedId);
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);

        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnSelf();
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('mayView')->with($requestedId)->willReturn($mayView);

        return new ResourceTree($context, $jsonFactory, $tree, $guard);
    }
}
