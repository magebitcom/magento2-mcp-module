<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model;

use Magebit\Mcp\Api\Data\TokenInterface;
use Magebit\Mcp\Model\Token;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokenScopesTest extends TestCase
{
    public function testSqlNullMeansEveryToolTheRoleAllows(): void
    {
        self::assertNull($this->tokenWith(null)->getScopes());
    }

    public function testAStoredListIsReturned(): void
    {
        self::assertSame(['system.store.list'], $this->tokenWith('["system.store.list"]')->getScopes());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableValueProvider(): array
    {
        return [
            'empty string' => [''],
            'not json' => ['system.store.list'],
            'json object' => ['{"a":"system.store.list"}'],
            'scalar' => ['"system.store.list"'],
            'list without strings' => ['[1, 2, null]'],
            'empty list' => ['[]'],
        ];
    }

    /**
     * @dataProvider unusableValueProvider
     * @param string $stored
     * @return void
     */
    #[DataProvider('unusableValueProvider')]
    public function testAnUnusableStoredValueMeansNoTools(string $stored): void
    {
        self::assertSame([], $this->tokenWith($stored)->getScopes());
    }

    /**
     * @param string|null $stored
     * @return Token
     */
    private function tokenWith(?string $stored): Token
    {
        /** @var Token $token */
        $token = (new ObjectManager($this))->getObject(Token::class);
        $token->setData(TokenInterface::SCOPES_JSON, $stored);
        return $token;
    }
}
