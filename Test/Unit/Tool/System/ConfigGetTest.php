<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Tool\System;

use Magebit\Mcp\Exception\ForbiddenException;
use Magebit\Mcp\Model\Config\ConfigReadAcl;
use Magebit\Mcp\Model\Config\SensitiveFieldGuard;
use Magebit\Mcp\Tool\System\ConfigGet;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\Structure\Element\Group;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ConfigGetTest extends TestCase
{
    /**
     * @phpstan-var ScopeConfigInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ScopeConfigInterface&MockObject $scopeConfig;

    /**
     * @phpstan-var Structure&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private Structure&MockObject $configStructure;

    /**
     * @phpstan-var ConfigReadAcl&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private ConfigReadAcl&MockObject $readAcl;

    /**
     * @phpstan-var StoreManagerInterface&MockObject
     */
    // phpcs:ignore Magento2.Commenting.ClassPropertyPHPDocFormatting
    private StoreManagerInterface&MockObject $storeManager;

    private ConfigGet $tool;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->configStructure = $this->createMock(Structure::class);
        $this->readAcl = $this->createMock(ConfigReadAcl::class);
        $this->readAcl->method('resourcesFor')->willReturnCallback(
            static fn (string $path): ?array => str_starts_with($path, 'undeclared/')
                ? null
                : ['Magento_Config::config_general']
        );
        $this->storeManager = $this->createMock(StoreManagerInterface::class);
        $this->tool = new ConfigGet(
            $this->scopeConfig,
            new SensitiveFieldGuard($this->configStructure),
            $this->readAcl,
            $this->storeManager
        );
    }

    public function testReadingNeedsTheConfigurationPermission(): void
    {
        self::assertSame('Magento_Config::config', $this->tool->getUnderlyingAclResource());
    }

    public function testReadingNeedsTheResourceOfTheDeclaringSection(): void
    {
        self::assertSame(
            ['Magento_Config::config_general'],
            $this->tool->getContextualAclResources(['path' => 'general/store_information/name'])
        );
    }

    public function testMalformedArgumentsResolveToNoContextualResources(): void
    {
        self::assertSame([], $this->tool->getContextualAclResources(['path' => ['not', 'a', 'string']]));
        self::assertSame([], $this->tool->getContextualAclResources([]));
        self::assertSame([], $this->tool->getContextualAclResources(['path' => 'undeclared/x/y']));
    }

    /**
     * An error while looking up the section's permission reaches the caller, which refuses the call, instead of
     * reading as "no section permission needed".
     *
     * @return void
     */
    public function testAnErrorResolvingTheSectionPermissionIsNotSwallowed(): void
    {
        $this->configStructure->method('getFieldPaths')->willThrowException(new RuntimeException('structure'));
        $tool = new ConfigGet(
            $this->scopeConfig,
            new SensitiveFieldGuard($this->configStructure),
            new ConfigReadAcl($this->configStructure),
            $this->storeManager
        );

        $this->expectException(RuntimeException::class);
        $tool->getContextualAclResources(['path' => 'general/store_information/name']);
    }

    /**
     * @return void
     */
    public function testNoValueIsReadWhenTheSectionPermissionCannotBeResolved(): void
    {
        $this->configStructure->method('getFieldPaths')->willThrowException(new RuntimeException('structure'));
        $this->configStructure->method('getElementByConfigPath')->willReturn($this->createMock(Field::class));
        $this->scopeConfig->expects(self::never())->method('getValue');
        $tool = new ConfigGet(
            $this->scopeConfig,
            new SensitiveFieldGuard($this->configStructure),
            new ConfigReadAcl($this->configStructure),
            $this->storeManager
        );

        $this->expectException(RuntimeException::class);
        $tool->execute(['path' => 'general/store_information/name']);
    }

    public function testUndeclaredPathIsRefused(): void
    {
        $this->configStructure->method('getElementByConfigPath')->willReturn(null);
        $this->scopeConfig->expects(self::never())->method('getValue');

        $this->expectException(ForbiddenException::class);
        $this->tool->execute(['path' => 'undeclared/general/threshold']);
    }

    public function testGroupPathIsRejected(): void
    {
        // A 3-segment path that resolves to a Group (rather than a Field) must
        // be refused — otherwise `ScopeConfigInterface::getValue()` would
        // return the entire group sub-tree, bypassing per-field sensitivity
        // checks and leaking sibling secrets (CVE-class info disclosure).
        $group = $this->createMock(Group::class);
        $this->configStructure
            ->expects(self::once())
            ->method('getElementByConfigPath')
            ->with('payment/braintree/anything')
            ->willReturn($group);
        $this->scopeConfig->expects(self::never())->method('getValue');

        $result = $this->tool->execute(['path' => 'payment/braintree/anything']);

        $audit = $result->getAuditSummary();
        self::assertTrue($audit['forbidden']);
        self::assertSame('non_field_path', $audit['reason']);
    }

    public function testEncryptedFieldIsRejected(): void
    {
        $field = $this->createMock(Field::class);
        $field->method('getType')->willReturn('text');
        $field->method('getAttribute')
            ->with('backend_model')
            ->willReturn(\Magento\Config\Model\Config\Backend\Encrypted::class);
        $this->configStructure
            ->method('getElementByConfigPath')
            ->willReturn($field);
        $this->scopeConfig->expects(self::never())->method('getValue');

        $result = $this->tool->execute(['path' => 'payment/braintree/sandbox_private_key']);

        $audit = $result->getAuditSummary();
        self::assertTrue($audit['forbidden']);
        self::assertSame('encrypted_backend_model', $audit['reason']);
    }

    public function testKeywordBlockedPath(): void
    {
        $this->configStructure
            ->method('getElementByConfigPath')
            ->willReturn(null);
        $this->scopeConfig->expects(self::never())->method('getValue');

        $result = $this->tool->execute(['path' => 'custom/api/api_key']);

        $audit = $result->getAuditSummary();
        self::assertTrue($audit['forbidden']);
        self::assertSame('path_keyword_blocked', $audit['reason']);
    }

    public function testRegularFieldPathReturnsValue(): void
    {
        $field = $this->createMock(Field::class);
        $field->method('getType')->willReturn('text');
        $field->method('getAttribute')
            ->with('backend_model')
            ->willReturn(null);
        $this->configStructure
            ->method('getElementByConfigPath')
            ->willReturn($field);
        $this->scopeConfig
            ->expects(self::once())
            ->method('getValue')
            ->with('general/store_information/name', 'default', null)
            ->willReturn('Acme Storefront');

        $result = $this->tool->execute(['path' => 'general/store_information/name']);

        $audit = $result->getAuditSummary();
        self::assertArrayNotHasKey('forbidden', $audit);
        self::assertSame('general/store_information/name', $audit['path']);

        $decoded = $this->decodeContent($result->getContent());
        self::assertFalse($decoded['forbidden']);
        self::assertSame('Acme Storefront', $decoded['value']);
    }

    public function testUnknownStoreViewCodeIsAnError(): void
    {
        $this->storeManager->method('getStore')->with('nope')
            ->willThrowException(new NoSuchEntityException(__('missing')));
        $this->scopeConfig->expects(self::never())->method('getValue');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Unknown store view scope code "nope".');
        $this->tool->execute(['path' => 'general/locale/code', 'scope' => 'stores', 'scope_code' => 'nope']);
    }

    public function testUnknownWebsiteCodeIsAnError(): void
    {
        $this->storeManager->method('getWebsite')->with('nope')
            ->willThrowException(new NoSuchEntityException(__('missing')));
        $this->scopeConfig->expects(self::never())->method('getValue');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Unknown website scope code "nope".');
        $this->tool->execute(['path' => 'general/locale/code', 'scope' => 'websites', 'scope_code' => 'nope']);
    }

    public function testKnownScopeCodeIsRead(): void
    {
        $this->configStructure->method('getElementByConfigPath')->willReturn(null);
        $this->storeManager->expects(self::once())->method('getStore')->with('default');
        $this->scopeConfig->expects(self::once())->method('getValue')
            ->with('general/locale/code', 'stores', 'default')
            ->willReturn('en_US');

        $result = $this->tool->execute(
            ['path' => 'general/locale/code', 'scope' => 'stores', 'scope_code' => 'default']
        );

        self::assertSame('en_US', $this->decodeContent($result->getContent())['value']);
    }

    public function testDefaultScopeSkipsTheScopeCodeCheck(): void
    {
        $this->configStructure->method('getElementByConfigPath')->willReturn(null);
        $this->storeManager->expects(self::never())->method('getStore');
        $this->storeManager->expects(self::never())->method('getWebsite');
        $this->scopeConfig->expects(self::once())->method('getValue')
            ->with('general/locale/code', 'default', 'default')
            ->willReturn('en_US');

        $result = $this->tool->execute(
            ['path' => 'general/locale/code', 'scope' => 'default', 'scope_code' => 'default']
        );

        self::assertSame('en_US', $this->decodeContent($result->getContent())['value']);
    }

    public function testArrayResultIsRefused(): void
    {
        // Backstop for the group-bypass: even if `getElementByConfigPath`
        // returns null (path has no system.xml entry), ScopeConfig may still
        // hand back an associative sub-tree from cached config — that must
        // not leak.
        $this->configStructure
            ->method('getElementByConfigPath')
            ->willReturn(null);
        $this->scopeConfig
            ->method('getValue')
            ->willReturn([
                'sandbox_private_key' => 'SECRET',
                'environment' => 'sandbox',
            ]);

        $result = $this->tool->execute(['path' => 'payment/custom/sandbox']);

        $audit = $result->getAuditSummary();
        self::assertTrue($audit['forbidden']);
        self::assertSame('non_leaf_value', $audit['reason']);
        $decoded = $this->decodeContent($result->getContent());
        self::assertTrue($decoded['forbidden']);
        self::assertNull($decoded['value']);
    }

    /**
     * @param array<int, array<string, mixed>> $content
     * @return array<string, mixed>
     */
    private function decodeContent(array $content): array
    {
        self::assertArrayHasKey(0, $content);
        $text = $content[0]['text'] ?? null;
        self::assertIsString($text);
        $decoded = json_decode($text, true);
        self::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
