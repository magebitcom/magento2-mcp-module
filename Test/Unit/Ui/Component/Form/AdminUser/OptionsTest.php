<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Form\AdminUser;

use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magebit\Mcp\Ui\Component\Form\AdminUser\Options;
use Magento\Framework\DataObject;
use Magento\User\Model\ResourceModel\User\Collection;
use Magento\User\Model\ResourceModel\User\CollectionFactory;
use PHPUnit\Framework\TestCase;

class OptionsTest extends TestCase
{
    public function testListsOnlyTheSignedInAdminWithoutTheOtherAdminsResource(): void
    {
        $filters = [];
        $options = $this->options(false, 5, $filters)->toOptionArray();

        self::assertContains(['user_id', ['eq' => 5]], $filters);
        self::assertSame([5], $this->ids($options));
    }

    public function testListsEveryActiveAdminWithTheOtherAdminsResource(): void
    {
        $filters = [];
        $options = $this->options(true, 5, $filters)->toOptionArray();

        self::assertNotContains(['user_id', ['eq' => 5]], $filters);
        self::assertSame([5, 9], $this->ids($options));
    }

    public function testListsNobodyWithoutASignedInAdmin(): void
    {
        $filters = [];
        $options = $this->options(false, null, $filters)->toOptionArray();

        self::assertSame([], $this->ids($options));
    }

    /**
     * @param bool $mayChooseOthers
     * @param int|null $currentUserId
     * @param array<int, array{0: string, 1: mixed}> $filters
     * @return Options
     */
    private function options(bool $mayChooseOthers, ?int $currentUserId, array &$filters): Options
    {
        $collection = $this->createMock(Collection::class);
        $collection->method('addFieldToFilter')->willReturnCallback(
            function (string $field, mixed $condition) use (&$filters, $collection) {
                $filters[] = [$field, $condition];
                return $collection;
            }
        );
        $collection->method('addFieldToSelect')->willReturnSelf();
        $collection->method('setOrder')->willReturnSelf();
        $collection->method('getItems')->willReturnCallback(function () use (&$filters): array {
            $users = [
                new DataObject(['user_id' => 5, 'username' => 'me']),
                new DataObject(['user_id' => 9, 'username' => 'other']),
            ];
            foreach ($filters as [$field, $condition]) {
                if ($field === 'user_id' && is_array($condition)) {
                    $users = array_filter($users, fn (DataObject $u) => $u->getData('user_id') === $condition['eq']);
                }
            }
            return array_values($users);
        });
        $factory = $this->createMock(CollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $guard = $this->createMock(ConnectionOwnerGuard::class);
        $guard->method('mayChooseOtherAdmins')->willReturn($mayChooseOthers);
        $guard->method('currentUserId')->willReturn($currentUserId);

        return new Options($factory, $guard);
    }

    /**
     * @param array<int, array{value: int|string, label: string}> $options
     * @return array<int, int|string>
     */
    private function ids(array $options): array
    {
        return array_values(array_filter(
            array_column($options, 'value'),
            static fn ($value): bool => $value !== ''
        ));
    }
}
