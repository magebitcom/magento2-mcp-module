<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Controller\Adminhtml\Token;

use Magebit\Mcp\Helper\Acl\ToolResourceTree;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * AJAX endpoint backing the MCP token "Resource Access" tree. Re-emits the
 * jstree payload for a given admin user, so the picker can re-render every
 * time the operator picks a different admin from the form's dropdown.
 * Another admin user's permissions are shown only to a role that may create
 * connections for other admin users; otherwise every node comes back disabled.
 */
class ResourceTree extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Magebit_Mcp::mcp_tokens';

    /**
     * @param Context $context
     * @param JsonFactory $jsonFactory
     * @param ToolResourceTree $toolResourceTree
     * @param ConnectionOwnerGuard $ownerGuard
     */
    public function __construct(
        Context $context,
        private readonly JsonFactory $jsonFactory,
        private readonly ToolResourceTree $toolResourceTree,
        private readonly ConnectionOwnerGuard $ownerGuard
    ) {
        parent::__construct($context);
    }

    /**
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $rawId = $this->getRequest()->getParam('admin_user_id');
        $adminUserId = is_scalar($rawId) ? (int) $rawId : 0;

        $visible = $adminUserId > 0 && $this->ownerGuard->mayView($adminUserId);
        $tree = $this->toolResourceTree->build($visible ? $adminUserId : null);

        /** @var \Magento\Framework\Controller\Result\Json $result */
        $result = $this->jsonFactory->create();
        $result->setData(['tree' => $tree]);
        return $result;
    }
}
