<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Ui\Component\Form\AdminUser;

use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\User\Model\ResourceModel\User\CollectionFactory;

/**
 * Admin-user dropdown source for the token form. Inactive users are filtered
 * out so the operator can't mint a token the authenticator would reject.
 * Lists only the signed-in admin unless their role may create connections for
 * other admin users ({@see ConnectionOwnerGuard}).
 */
class Options implements OptionSourceInterface
{
    /**
     * @param CollectionFactory $userCollectionFactory
     * @param ConnectionOwnerGuard $ownerGuard
     */
    public function __construct(
        private readonly CollectionFactory $userCollectionFactory,
        private readonly ConnectionOwnerGuard $ownerGuard
    ) {
    }

    /**
     * @return array<int, array{value: int|string, label: string}>
     */
    public function toOptionArray(): array
    {
        $options = [
            ['value' => '', 'label' => (string) __('-- Select admin user --')],
        ];

        $collection = $this->userCollectionFactory->create();
        $collection->addFieldToFilter('is_active', ['eq' => 1]);
        if (!$this->ownerGuard->mayChooseOtherAdmins()) {
            $currentUserId = $this->ownerGuard->currentUserId();
            if ($currentUserId === null) {
                return $options;
            }
            $collection->addFieldToFilter('user_id', ['eq' => $currentUserId]);
        }
        $collection->addFieldToSelect(['user_id', 'username', 'firstname', 'lastname']);
        $collection->setOrder('username', 'ASC');

        foreach ($collection->getItems() as $user) {
            $rawId = $user->getData('user_id');
            if (!is_scalar($rawId)) {
                continue;
            }
            $id = (int) $rawId;
            $username = $this->stringData($user->getData('username'));
            $first = $this->stringData($user->getData('firstname'));
            $last = $this->stringData($user->getData('lastname'));
            $fullName = trim($first . ' ' . $last);

            $options[] = [
                'value' => $id,
                'label' => $fullName !== ''
                    ? sprintf('%s (%s)', $username, $fullName)
                    : $username,
            ];
        }

        return $options;
    }

    /**
     * @param mixed $value
     * @return string
     */
    private function stringData(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
