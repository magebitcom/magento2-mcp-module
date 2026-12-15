<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Ui\Component\Listing\Column;

use Magebit\Mcp\Ui\Component\Listing\Column\TokenScopes;
use Magento\Framework\Escaper;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\Processor;
use Magento\Framework\View\Element\UiComponentFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokenScopesTest extends TestCase
{
    public function testSqlNullRendersAsAllGranted(): void
    {
        self::assertStringContainsString('(all granted)', $this->render(null));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusableValueProvider(): array
    {
        return ['empty string' => [''], 'not json' => ['oops'], 'empty list' => ['[]'], 'no strings' => ['[1]']];
    }

    /**
     * @dataProvider unusableValueProvider
     * @param string $stored
     * @return void
     */
    #[DataProvider('unusableValueProvider')]
    public function testAnUnusableValueRendersAsNoTools(string $stored): void
    {
        self::assertStringContainsString('(no tools)', $this->render($stored));
    }

    /**
     * @param string|null $stored
     * @return string
     */
    private function render(?string $stored): string
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('getProcessor')->willReturn($this->createMock(Processor::class));
        $escaper = $this->createMock(Escaper::class);
        $escaper->method('escapeHtml')->willReturnArgument(0);
        $column = new TokenScopes(
            $context,
            $this->createMock(UiComponentFactory::class),
            $escaper,
            [],
            ['name' => 'scopes_json']
        );
        /** @var array{data: array{items: array<int, array<string, mixed>>}} $result */
        $result = $column->prepareDataSource(['data' => ['items' => [['scopes_json' => $stored]]]]);
        $cell = $result['data']['items'][0]['scopes_json'] ?? null;
        self::assertIsString($cell);
        return $cell;
    }
}
