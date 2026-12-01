<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Plugin\Acl;

use Magebit\Mcp\Model\Acl\AclEvaluationScope;
use Magebit\Mcp\Plugin\Acl\EvaluatedAdminUserIdPlugin;
use PHPUnit\Framework\TestCase;
use stdClass;

class EvaluatedAdminUserIdPluginTest extends TestCase
{
    public function testOutsideAnEvaluationTheResolvedAdminIsUnchanged(): void
    {
        $plugin = new EvaluatedAdminUserIdPlugin(new AclEvaluationScope());

        self::assertSame(3, $plugin->afterGetUserId(new stdClass(), 3));
        self::assertNull($plugin->afterGetUserId(new stdClass(), null));
    }

    public function testDuringAnEvaluationTheEvaluatedAdminReplacesTheSignedInOne(): void
    {
        $scope = new AclEvaluationScope();
        $plugin = new EvaluatedAdminUserIdPlugin($scope);

        self::assertSame(9, $scope->run(9, static fn (): ?int => $plugin->afterGetUserId(new stdClass(), 3)));
    }
}
