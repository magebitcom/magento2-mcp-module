<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Test\Unit\Model\AuditLog;

use Magebit\Mcp\Api\Data\AuditEntryInterface;
use Magebit\Mcp\Api\LoggerInterface;
use Magebit\Mcp\Model\AuditLog\AuditContext;
use Magebit\Mcp\Model\AuditLog\AuditLogger;
use Magebit\Mcp\Model\AuditLog\ItemDetailTrimmer;
use Magebit\Mcp\Model\AuditLog\PiiRedactor;
use Magebit\Mcp\Model\AuditLog\Strategy\FingerprintStrategy;
use Magebit\Mcp\Model\AuditLog\TextRedactor;
use Magebit\Mcp\Model\Tool\Bulk\ItemAuditCollector;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * Random mixes of applied, refused and skipped items through the real collector, PII redactor and audit logger: the
 * stored summary is valid JSON within its budget, names every applied item with its key and replaced value, and
 * counts exactly the entries it leaves out.
 *
 * Seeded, so a failure names a seed and a case that reproduce it; set MCP_AUDIT_PROPERTY_SEED to run other mixes.
 */
class ItemAuditSummaryPropertyTest extends TestCase
{
    private const SEED = 20261202;

    private const CASES = 250;

    /**
     * The largest synchronous batch of a bulk tool.
     */
    private const MAX_ITEMS = 50;

    /**
     * A background job runs larger batches into the same collector and summary.
     */
    private const MAX_JOB_ITEMS = 200;

    private const JOB_CASES = 60;

    /**
     * Value sizes around the trimmer's refused-item limit, the summary budget and the collector's bound.
     */
    private const EDGE_SIZES = [
        0, 1, 40, 200, 254, 255, 256, 300, 1000, 4500, 8000,
        16383, 16384, 16385, 27000, 32767, 32768, 32769, 40000,
        65023, 65024, 65535, 65536, 65537, 70000,
    ];

    private const CHARACTERS = ['B', 'é', '"'];

    /**
     * Strings that encode to this many bytes or fewer are never replaced by a cut marker, which takes more.
     */
    private const NEVER_CUT_BYTES = 40;

    /**
     * State of the seeded xorshift generator, so a seed gives the same items on every PHP build.
     *
     * @var int
     */
    private int $state = 1;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $row = null;

    /**
     * @return void
     */
    public function testEveryAppliedItemIsNamedAndEveryMissingEntryCounted(): void
    {
        $this->runCases(self::CASES, self::MAX_ITEMS, false);
    }

    /**
     * In a job's larger batch, applied items are named as long as their bare entries fit the budget; past that,
     * trailing ones are counted, and refused or skipped items are left out before any applied one.
     *
     * @return void
     */
    public function testJobSizedBatchesLeaveOutRefusedItemsFirstAndCountEveryMissingEntry(): void
    {
        $this->runCases(self::JOB_CASES, self::MAX_JOB_ITEMS, true);
    }

    /**
     * @param int $cases
     * @param int $maxItems
     * @param bool $mayLeaveOutApplied
     * @return void
     */
    private function runCases(int $cases, int $maxItems, bool $mayLeaveOutApplied): void
    {
        $env = getenv('MCP_AUDIT_PROPERTY_SEED');
        $seed = is_string($env) && $env !== '' ? (int) $env : self::SEED;
        $this->state = ($seed & 0xFFFFFFFF) ?: 1;
        $logger = $this->logger();

        for ($case = 0; $case < $cases; $case++) {
            $items = $this->randomItems($maxItems);
            $label = sprintf('seed %d, max %d items, case %d', $seed, $maxItems, $case);
            $this->assertSummaryHolds($items, $this->auditedSummary($logger, $items), $label, $mayLeaveOutApplied);
        }
    }

    /**
     * A batch that refuses many padded items before one applied item whose replaced value is large: the applied item
     * keeps its short strings whole, and only the large replaced value is cut.
     *
     * @return void
     */
    public function testAnAppliedItemWithALargeReplacedValueAfterManyRefusedItemsIsNamed(): void
    {
        $items = [];
        for ($i = 0; $i < 40; $i++) {
            $items[] = $this->item('error', 'secaudit/junk/p' . $i, null, str_repeat('B', 4500));
        }
        $items[] = $this->item('ok', 'general/store_information/name', str_repeat('W', 65024), 'marker');

        $encoded = $this->auditedSummary($this->logger(), $items);
        $this->assertSummaryHolds($items, $encoded, 'fixed case');
        $summary = json_decode($encoded, true);
        self::assertIsArray($summary);
        self::assertIsArray($summary['items']);
        $applied = end($summary['items']);
        self::assertIsArray($applied);
        /**
         * @var array{
         *     detail: array{
         *         path: string,
         *         scope: string,
         *         scope_code: string|null,
         *         value: string,
         *         previous: array<string, bool|int|string>
         *     }
         * } $applied
         */
        self::assertSame(
            ['path' => 'general/store_information/name', 'scope' => 'default', 'scope_code' => null],
            array_intersect_key($applied['detail'], ['path' => 1, 'scope' => 1, 'scope_code' => 1])
        );
        self::assertSame('marker', $applied['detail']['value']);
        self::assertTrue($applied['detail']['previous']['__truncated__'] ?? false);
        self::assertSame(65024, $applied['detail']['previous']['original_bytes'] ?? null);
    }

    /**
     * Refused items that alone fill the summary budget leave the summary first; every applied item stays named.
     *
     * @return void
     */
    public function testRefusedItemsFillingTheBudgetLeaveBeforeAnyAppliedItem(): void
    {
        $items = [];
        for ($i = 0; $i < 80; $i++) {
            $items[] = $this->item('error', 'secaudit/junk/p' . $i, null, str_repeat('B', 300));
        }
        for ($i = 0; $i < 5; $i++) {
            $items[] = $this->item('ok', 'general/store_information/field_' . $i, 'old', 'new');
        }

        $this->assertSummaryHolds($items, $this->auditedSummary($this->logger(), $items), 'refused fill');
    }

    /**
     * @param list<array{status: string, path: string, detail: array<string, mixed>}> $items
     * @param string $encoded
     * @param string $label
     * @param bool $mayLeaveOutApplied Whether applied items past the budget may be left out (counted, trailing).
     * @return void
     */
    private function assertSummaryHolds(
        array $items,
        string $encoded,
        string $label,
        bool $mayLeaveOutApplied = false
    ): void {
        self::assertLessThanOrEqual(AuditLogger::SUMMARY_BUDGET_BYTES, strlen($encoded), $label);
        $summary = json_decode($encoded, true);
        self::assertIsArray($summary, $label . ': not valid JSON');
        self::assertSame(count($items), $summary['total'] ?? null, $label);
        $kept = $summary['items'] ?? null;
        self::assertIsArray($kept, $label . ': no items list');

        $present = [];
        foreach ($kept as $entry) {
            self::assertIsArray($entry, $label);
            self::assertIsInt($entry['index'] ?? null, $label);
            $present[$entry['index']] = $entry;
        }
        self::assertCount(count($kept), $present, $label . ': an index is listed twice');
        self::assertSame(
            count($items) - count($kept),
            $summary['items_truncated'] ?? 0,
            $label . ': items_truncated does not match the missing entries'
        );

        $missingApplied = [];
        foreach ($items as $index => $item) {
            if ($item['status'] !== 'ok') {
                continue;
            }
            if ($mayLeaveOutApplied && !isset($present[$index])) {
                $missingApplied[] = $index;
                continue;
            }
            self::assertArrayHasKey($index, $present, $label . ': applied item ' . $index . ' is missing');
            self::assertSame($item['path'], $present[$index]['key'], $label . ': key of item ' . $index);
            self::assertSame('ok', $present[$index]['status'], $label);
            self::assertIsArray($present[$index]['detail'] ?? null, $label);
            self::assertArrayHasKey('previous', $present[$index]['detail'], $label . ': previous of item ' . $index);
            foreach ($item['detail'] as $name => $value) {
                $encodedBytes = strlen((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                if (is_string($value) && $encodedBytes <= self::NEVER_CUT_BYTES) {
                    // A marker would be longer than the string it replaces.
                    $kept = $present[$index]['detail'][$name];
                    self::assertSame($value, $kept, $label . ': ' . $name . ' of ' . $index);
                }
            }
        }
        if ($missingApplied === []) {
            return;
        }
        // Applied items are left out only after every refused or skipped one, and only from the end.
        foreach ($present as $index => $entry) {
            self::assertSame('ok', $entry['status'], $label . ': item ' . $index . ' kept over an applied item');
            self::assertLessThan(min($missingApplied), $index, $label . ': applied items not left out from the end');
        }
    }

    /**
     * @param int $maxItems
     * @return list<array{status: string, path: string, detail: array<string, mixed>}>
     */
    private function randomItems(int $maxItems): array
    {
        $items = [];
        $count = $this->random(1, $maxItems);
        // Each case has its own share of applied items and its own value sizes, so lopsided batches come up too.
        $appliedShare = $this->random(0, 10);
        $smallValues = $this->random(0, 2) === 0;
        for ($i = 0; $i < $count; $i++) {
            $status = $this->random(1, 10) <= $appliedShare ? 'ok' : ($this->random(0, 4) === 0 ? 'skipped' : 'error');
            $path = sprintf('section_%d/group/field_%d', $this->random(0, 99), $i);
            $items[] = $this->item(
                $status,
                $path,
                $status === 'ok' ? $this->randomValue($smallValues) : null,
                $this->randomValue($smallValues)
            );
        }
        return $items;
    }

    /**
     * @param string $status
     * @param string $path
     * @param string|null $previous Only applied items carry the value they replaced.
     * @param string $value
     * @return array{status: string, path: string, detail: array<string, mixed>}
     */
    private function item(string $status, string $path, ?string $previous, string $value): array
    {
        $detail = ['path' => $path, 'scope' => 'default', 'scope_code' => null];
        if ($previous !== null) {
            $detail['previous'] = $previous;
        }
        $detail['value'] = $value;
        return ['status' => $status, 'path' => $path, 'detail' => $detail];
    }

    /**
     * @param bool $small Sizes up to a little over the refused-item limit only.
     * @return string
     */
    private function randomValue(bool $small): string
    {
        $size = match ($small ? 1 : $this->random(0, 3)) {
            0 => $this->random(0, 70000),
            1 => $this->random(0, 600),
            default => self::EDGE_SIZES[$this->random(0, count(self::EDGE_SIZES) - 1)],
        };
        $character = self::CHARACTERS[$this->random(0, count(self::CHARACTERS) - 1)];
        // Sizes are in bytes; a two-byte character fills half as many times.
        return str_repeat($character, intdiv($size, strlen($character)));
    }

    /**
     * Runs the items through a fresh collector and the logger, as a bulk call does, and returns the stored summary.
     *
     * @param AuditLogger $logger
     * @param list<array{status: string, path: string, detail: array<string, mixed>}> $items
     * @return string
     */
    private function auditedSummary(AuditLogger $logger, array $items): string
    {
        $collector = new ItemAuditCollector(new ItemDetailTrimmer());
        $collector->begin();
        $counts = ['ok' => 0, 'error' => 0, 'skipped' => 0];
        foreach ($items as $index => $item) {
            $collector->add($index, $item['path'], $item['status'], $item['detail']);
            $counts[$item['status']]++;
        }

        $context = new AuditContext();
        $context->method = 'tools/call';
        $context->toolName = 'system.config.set';
        $context->resultSummary = [
            'total' => count($items),
            'ok' => $counts['ok'],
            'failed' => $counts['error'],
            'skipped' => $counts['skipped'],
            'item_count' => count($items),
        ] + $collector->toSummary();
        $this->row = null;
        $logger->write($context);

        $encoded = $this->insertedRow()[AuditEntryInterface::RESULT_SUMMARY_JSON] ?? null;
        self::assertIsString($encoded);
        return $encoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function insertedRow(): ?array
    {
        return $this->row;
    }

    /**
     * A number in [$min, $max] from a 32-bit xorshift generator.
     *
     * @param int $min
     * @param int $max
     * @return int
     */
    private function random(int $min, int $max): int
    {
        $x = $this->state;
        $x ^= ($x << 13) & 0xFFFFFFFF;
        $x ^= $x >> 17;
        $x ^= ($x << 5) & 0xFFFFFFFF;
        $this->state = $x;
        return $min + $x % ($max - $min + 1);
    }

    /**
     * @return AuditLogger
     */
    private function logger(): AuditLogger
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->with('crypt/key')->willReturn('unit-test-crypt-key');
        $moduleLogger = $this->createMock(LoggerInterface::class);
        $redactor = new PiiRedactor(
            $deploymentConfig,
            [],
            new TextRedactor(new FingerprintStrategy($deploymentConfig), $moduleLogger, ['EMAIL'])
        );
        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('insert')->willReturnCallback(
            function (string $table, array $data): int {
                $this->row = $data;
                return 1;
            }
        );
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnArgument(0);

        return new AuditLogger(
            $resource,
            $this->createMock(DateTime::class),
            $redactor,
            $moduleLogger,
            new ItemDetailTrimmer()
        );
    }
}
