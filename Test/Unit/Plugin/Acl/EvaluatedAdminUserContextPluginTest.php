<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Plugin\Acl;

use Magebit\Mcp\Model\Acl\AclEvaluationScope;
use Magebit\Mcp\Plugin\Acl\EvaluatedAdminUserContextPlugin;
use Magento\Authorization\Model\UserContextInterface;
use PHPUnit\Framework\TestCase;

class EvaluatedAdminUserContextPluginTest extends TestCase
{
    public function testOutsideAnEvaluationTheUserContextIsUnchanged(): void
    {
        $plugin = new EvaluatedAdminUserContextPlugin(new AclEvaluationScope());
        $subject = $this->createMock(UserContextInterface::class);

        self::assertSame(42, $plugin->afterGetUserId($subject, 42));
        self::assertNull($plugin->afterGetUserId($subject, null));
        self::assertSame(UserContextInterface::USER_TYPE_CUSTOMER, $plugin->afterGetUserType(
            $subject,
            UserContextInterface::USER_TYPE_CUSTOMER
        ));
    }

    public function testDuringAnEvaluationTheEvaluatedAdminIsTheUser(): void
    {
        $scope = new AclEvaluationScope();
        $plugin = new EvaluatedAdminUserContextPlugin($scope);
        $subject = $this->createMock(UserContextInterface::class);

        $seen = $scope->run(7, static fn (): array => [
            $plugin->afterGetUserId($subject, null),
            $plugin->afterGetUserType($subject, null),
        ]);

        self::assertSame([7, UserContextInterface::USER_TYPE_ADMIN], $seen);
    }

    public function testNestedEvaluationsRestoreTheOuterUser(): void
    {
        $scope = new AclEvaluationScope();
        $inner = $scope->run(7, static fn (): array => [
            $scope->run(9, static fn (): ?int => $scope->getUserId()),
            $scope->getUserId(),
        ]);

        self::assertSame([9, 7], $inner);
        self::assertNull($scope->getUserId());
    }
}
