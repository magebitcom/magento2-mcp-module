<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\Config;

use Magebit\Mcp\Model\Config\ConfigReadAcl;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Section;
use PHPUnit\Framework\TestCase;

class ConfigReadAclTest extends TestCase
{
    public function testDeclaredFieldNeedsItsSectionResource(): void
    {
        self::assertSame(
            ['Magento_Payment::payment'],
            $this->acl()->resourcesFor('payment/checkmo/title')
        );
    }

    public function testRedirectedFieldNeedsTheResourceOfTheSectionThatDeclaresIt(): void
    {
        self::assertSame(
            ['Magento_Analytics::analytics_settings'],
            $this->acl()->resourcesFor('analytics/subscription/enabled')
        );
    }

    public function testEveryDeclaringSectionIsRequired(): void
    {
        self::assertSame(
            ['Magento_Payment::payment', 'Magento_Sales::config_sales'],
            $this->acl()->resourcesFor('shared/stored/value')
        );
    }

    public function testUndeclaredPathHasNoResources(): void
    {
        self::assertNull($this->acl()->resourcesFor('analytics/general/token'));
    }

    public function testSectionWithoutResourceHasNoResources(): void
    {
        self::assertNull($this->acl()->resourcesFor('open/group/field'));
    }

    /**
     * @return ConfigReadAcl
     */
    private function acl(): ConfigReadAcl
    {
        $structure = $this->createMock(Structure::class);
        $structure->method('getFieldPaths')->willReturn([
            'payment/checkmo/title' => ['payment/checkmo/title'],
            'analytics/subscription/enabled' => ['analytics/general/enabled'],
            'shared/stored/value' => ['payment/a/b', 'sales/c/d'],
            'open/group/field' => ['open/group/field'],
        ]);
        $sections = [
            'payment' => 'Magento_Payment::payment',
            'analytics' => 'Magento_Analytics::analytics_settings',
            'sales' => 'Magento_Sales::config_sales',
            'open' => null,
        ];
        $structure->method('getElement')->willReturnCallback(function (string $id) use ($sections) {
            $section = $this->createMock(Section::class);
            $section->method('getAttribute')->with('resource')->willReturn($sections[$id] ?? null);
            return $section;
        });

        return new ConfigReadAcl($structure);
    }
}
