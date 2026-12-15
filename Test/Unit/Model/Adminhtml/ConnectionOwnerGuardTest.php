<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Adminhtml;

use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Adminhtml\ConnectionOwnerGuard;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConnectionOwnerGuardTest extends TestCase
{
    /**
     * @phpstan-var AuthorizationInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AuthorizationInterface&MockObject $authorization;

    /**
     * @phpstan-var AclChecker&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AclChecker&MockObject $aclChecker;

    /**
     * @var array<string, bool>
     */
    private array $sessionGrants = [];

    /**
     * @var array<string, bool>
     */
    private array $targetGrants = [];

    protected function setUp(): void
    {
        $this->authorization = $this->createMock(AuthorizationInterface::class);
        $this->authorization->method('isAllowed')->willReturnCallback(
            fn (string $resource): bool => $this->sessionGrants[$resource] ?? false
        );
        $this->aclChecker = $this->createMock(AclChecker::class);
        $this->aclChecker->method('isAllowed')->willReturnCallback(
            fn (User $user, string $resource): bool => $this->targetGrants[$resource] ?? false
        );
    }

    public function testOwnUserIsAlwaysAccepted(): void
    {
        $this->guard(5)->assertMayIssueFor($this->user(5));
        $this->addToAssertionCount(1);
    }

    public function testOtherUserIsRefusedWithoutTheOtherAdminsResource(): void
    {
        $this->sessionGrants = ['Magebit_Mcp::mcp_tokens' => true, 'Magento_Backend::admin' => true];
        $this->targetGrants = ['Magento_Backend::admin' => true];

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('only for your own admin user');
        $this->guard(5)->assertMayIssueFor($this->user(9));
    }

    public function testOtherUserWithMorePermissionsIsRefused(): void
    {
        $this->sessionGrants = [
            ConnectionOwnerGuard::OTHER_ADMINS_RESOURCE => true,
            'Magento_Backend::admin' => true,
        ];
        $this->targetGrants = ['Magento_Backend::admin' => true, 'Magento_Sales::sales' => true];

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Magento_Sales::sales');
        $this->guard(5)->assertMayIssueFor($this->user(9));
    }

    public function testOtherUserWithinTheSessionPermissionsIsAccepted(): void
    {
        $this->sessionGrants = [
            ConnectionOwnerGuard::OTHER_ADMINS_RESOURCE => true,
            'Magento_Backend::admin' => true,
            'Magento_Sales::sales' => true,
        ];
        $this->targetGrants = ['Magento_Backend::admin' => true, 'Magento_Sales::sales' => true];

        $this->guard(5)->assertMayIssueFor($this->user(9));
        $this->addToAssertionCount(1);
    }

    public function testNoSessionUserIsRefused(): void
    {
        $this->expectException(LocalizedException::class);
        $this->guard(null)->assertMayIssueFor($this->user(9));
    }

    public function testMayChooseOtherAdminsFollowsTheResource(): void
    {
        self::assertFalse($this->guard(5)->mayChooseOtherAdmins());
        $this->sessionGrants = [ConnectionOwnerGuard::OTHER_ADMINS_RESOURCE => true];
        self::assertTrue($this->guard(5)->mayChooseOtherAdmins());
    }

    public function testMayViewLimitsOtherUsersToTheResourceHolders(): void
    {
        self::assertTrue($this->guard(5)->mayView(5));
        self::assertFalse($this->guard(5)->mayView(9));
        $this->sessionGrants = [ConnectionOwnerGuard::OTHER_ADMINS_RESOURCE => true];
        self::assertTrue($this->guard(5)->mayView(9));
    }

    /**
     * @param int|null $sessionUserId
     * @return ConnectionOwnerGuard
     */
    private function guard(?int $sessionUserId): ConnectionOwnerGuard
    {
        // getUser() is a magic method on the session, so it is answered through __call.
        $sessionUser = $sessionUserId === null ? null : $this->user($sessionUserId);
        $session = $this->createMock(Session::class);
        $session->method('__call')->willReturnCallback(
            static fn (string $method): ?User => $method === 'getUser' ? $sessionUser : null
        );

        $acl = $this->createMock(Acl::class);
        $acl->method('getResources')->willReturn([
            'Magento_Backend::admin',
            'Magento_Sales::sales',
            'Magebit_Mcp::mcp_tokens',
            ConnectionOwnerGuard::OTHER_ADMINS_RESOURCE,
        ]);
        $aclBuilder = $this->createMock(AclBuilder::class);
        $aclBuilder->method('getAcl')->willReturn($acl);

        return new ConnectionOwnerGuard($session, $this->authorization, $this->aclChecker, $aclBuilder);
    }

    /**
     * @param int $id
     * @return User
     */
    private function user(int $id): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        return $user;
    }
}
