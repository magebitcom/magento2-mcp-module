<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Acl;

use Magebit\Mcp\Model\Acl\AclChecker;
use Magebit\Mcp\Model\Acl\AclEvaluationScope;
use Magento\Framework\Acl;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\Authorization;
use Magento\Framework\Authorization\Policy\Acl as AclPolicy;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationFactory;
use Magento\User\Model\User;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

class AclCheckerTest extends TestCase
{
    /**
     * @phpstan-var AclBuilder&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private AclBuilder&MockObject $aclBuilder;

    /**
     * @phpstan-var Acl&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private Acl&MockObject $acl;

    private AclChecker $checker;

    private AclEvaluationScope $scope;

    /**
     * @var callable|null Stands in for an authorization plugin: (resource, role, evaluated user id) => ?bool.
     */
    private $plugin = null;

    protected function setUp(): void
    {
        $this->aclBuilder = $this->createMock(AclBuilder::class);
        $this->acl = $this->createMock(Acl::class);
        $this->aclBuilder->method('getAcl')->willReturn($this->acl);
        $this->acl->method('hasResource')->willReturnCallback(
            static fn (string $resource): bool => $resource !== 'Magebit_Mcp::ghost_resource'
        );
        $this->scope = new AclEvaluationScope();

        $factory = $this->createMock(AuthorizationFactory::class);
        $factory->method('create')->willReturnCallback(
            fn (array $data): Authorization => $this->pluggedAuthorization($data['aclPolicy'], $data['roleLocator'])
        );

        $this->checker = new AclChecker($this->aclBuilder, $factory, $this->aclPolicy(), $this->scope);
    }

    /**
     * Magento 2.4.9 gave the policy a role context, which it otherwise takes from the object manager.
     *
     * @return AclPolicy
     */
    private function aclPolicy(): AclPolicy
    {
        $arguments = [$this->aclBuilder];
        $roleContext = 'Magento\\Framework\\Acl\\Role\\CurrentRoleContext';
        if (class_exists($roleContext)) {
            $arguments[] = new $roleContext();
        }

        return (new ReflectionClass(AclPolicy::class))->newInstanceArgs($arguments);
    }

    /**
     * The answer comes from the ACL policy itself, never from whatever PolicyInterface preference an area sets
     * (the framework default allows everything).
     */
    public function testTheCheckerAsksTheAclPolicyItself(): void
    {
        $types = [];
        foreach ((new \ReflectionClass(AclChecker::class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $type = $parameter->getType();
            $types[$parameter->getName()] = $type instanceof \ReflectionNamedType ? $type->getName() : null;
        }

        self::assertSame(AclPolicy::class, $types['aclPolicy'] ?? null);
    }

    public function testAResourceOutsideTheAclTreeIsDeniedEvenToAFullRole(): void
    {
        $this->acl->method('isAllowed')->willReturn(true);

        $this->assertFalse($this->checker->isAllowed($this->userWith(5, '1'), 'Magebit_Mcp::ghost_resource'));
    }

    public function testAnAuthorizationPluginRefusalIsTheAnswer(): void
    {
        $user = $this->userWith(5, '17');
        $this->acl->method('isAllowed')->willReturn(true);
        $this->plugin = static fn (string $resource): ?bool => $resource === 'Magebit_Mcp::tool_system_store_list'
            ? false
            : null;

        $this->assertFalse($this->checker->isAllowed($user, 'Magebit_Mcp::tool_system_store_list'));
        $this->assertTrue($this->checker->isAllowed($user, 'Magebit_Mcp::tool_system_store_info'));
    }

    public function testThePluginSeesTheEvaluatedAdminUserAndItsRole(): void
    {
        $seen = [];
        $this->plugin = static function (string $resource, string $role, ?int $userId) use (&$seen): ?bool {
            $seen[] = [$role, $userId];
            return null;
        };
        $this->acl->method('isAllowed')->willReturn(true);

        $this->checker->isAllowed($this->userWith(5, '17'), 'Magebit_Mcp::tools');
        $this->checker->isAllowed($this->userWith(9, '23'), 'Magebit_Mcp::tools');

        $this->assertSame([['17', 5], ['23', 9]], $seen);
        $this->assertNull($this->scope->getUserId(), 'the evaluated user is not left behind');
    }

    public function testTheEvaluatedUserIsClearedWhenTheCheckThrows(): void
    {
        $this->plugin = static function (): ?bool {
            throw new RuntimeException('plugin failure');
        };

        $this->assertFalse($this->checker->isAllowed($this->userWith(5, '17'), 'Magebit_Mcp::tools'));
        $this->assertNull($this->scope->getUserId());
    }

    /**
     * @param int $id
     * @param string $role
     * @return User
     */
    private function userWith(int $id, string $role): User
    {
        $user = $this->createMock(User::class);
        $user->method('getId')->willReturn($id);
        $user->method('getAclRole')->willReturn($role);
        return $user;
    }

    /**
     * An Authorization whose answer an "around" stand-in may replace, as an interceptor plugin would.
     *
     * @param PolicyInterface $policy
     * @param RoleLocatorInterface $locator
     * @return Authorization
     */
    private function pluggedAuthorization(PolicyInterface $policy, RoleLocatorInterface $locator): Authorization
    {
        $test = $this;
        return new class ($policy, $locator, $test) extends Authorization {
            /**
             * @param PolicyInterface $policy
             * @param RoleLocatorInterface $locator
             * @param AclCheckerTest $test
             */
            public function __construct(
                PolicyInterface $policy,
                private readonly RoleLocatorInterface $locator,
                private readonly AclCheckerTest $test
            ) {
                parent::__construct($policy, $locator);
            }

            /**
             * @param string $resource
             * @param string|null $privilege
             * @return bool
             */
            public function isAllowed($resource, $privilege = null)
            {
                $answer = $this->test->pluginAnswer($resource, (string) $this->locator->getAclRoleId());
                return $answer ?? parent::isAllowed($resource, $privilege);
            }
        };
    }

    /**
     * @param string $resource
     * @param string $role
     * @return bool|null
     */
    public function pluginAnswer(string $resource, string $role): ?bool
    {
        return $this->plugin === null ? null : ($this->plugin)($resource, $role, $this->scope->getUserId());
    }

    public function testGrantsWhenLaminasAclReturnsTrue(): void
    {
        $user = $this->userWith(5, '17');
        $this->acl->expects($this->once())
            ->method('isAllowed')
            ->with('17', 'Magebit_Mcp::tool_sales_order_get')
            ->willReturn(true);

        $this->assertTrue($this->checker->isAllowed($user, 'Magebit_Mcp::tool_sales_order_get'));
    }

    public function testDeniesWhenLaminasAclReturnsFalse(): void
    {
        $user = $this->userWith(5, '17');
        $this->acl->method('isAllowed')->willReturn(false);

        $this->assertFalse($this->checker->isAllowed($user, 'Magebit_Mcp::tool_sales_order_get'));
    }

    public function testDeniesWhenUserHasNoAclRole(): void
    {
        $user = $this->createMock(User::class);
        $user->method('getAclRole')->willReturn(null);
        $this->acl->expects($this->never())->method('isAllowed');

        $this->assertFalse($this->checker->isAllowed($user, 'Magebit_Mcp::anything'));
    }

    /**
     * A resource in the ACL tree, so the question reaches the ACL, which throws.
     *
     * @return void
     */
    public function testDeniesWhenLaminasAclThrows(): void
    {
        $user = $this->userWith(5, '17');
        $this->acl->expects(self::atLeastOnce())->method('isAllowed')
            ->willThrowException(new RuntimeException('unknown role or resource'));

        $this->assertFalse($this->checker->isAllowed($user, 'Magebit_Mcp::tools'));
    }
}
