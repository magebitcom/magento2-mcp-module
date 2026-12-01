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
use Magebit\Mcp\Model\AuditLog\PiiRedactor;
use Magebit\Mcp\Model\AuditLog\Strategy\FingerprintStrategy;
use Magebit\Mcp\Model\AuditLog\TextRedactor;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\DateTime;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AuditLoggerTest extends TestCase
{
    private ResourceConnection&MockObject $resourceConnection;

    private AdapterInterface&MockObject $connection;

    private DateTime&MockObject $dateTime;

    private LoggerInterface&MockObject $logger;

    private PiiRedactor&MockObject $redactor;

    private AuditLogger $auditLogger;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        $this->resourceConnection = $this->createMock(ResourceConnection::class);
        $this->connection = $this->createMock(AdapterInterface::class);
        $this->dateTime = $this->createMock(DateTime::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->redactor = $this->createMock(PiiRedactor::class);

        $this->resourceConnection->method('getConnection')->willReturn($this->connection);
        $this->resourceConnection->method('getTableName')
            ->willReturnCallback(static fn (string $name): string => $name);
        $this->dateTime->method('gmtDate')->willReturn('2026-04-28 12:00:00');

        $this->auditLogger = new AuditLogger(
            $this->resourceConnection,
            $this->dateTime,
            $this->redactor,
            $this->logger
        );
    }

    /**
     * @return void
     */
    public function testResultSummaryIsRedactedNotOnlyArguments(): void
    {
        $this->redactor->expects(self::exactly(2))
            ->method('redact')
            ->willReturnArgument(0);
        $this->connection->expects(self::once())->method('insert');
        $this->logger->expects(self::never())->method('error');

        $this->auditLogger->write(
            $this->contextWithSummary(['sql' => "SELECT 1 WHERE email = 'jane@example.com'"])
        );
    }

    /**
     * Round-trip proof with a real redaction pipeline: a literal e-mail address inside the
     * SQL summary (what `db.query` writes) must never reach the inserted row, and the row
     * must instead carry the deterministic fingerprint the pattern pass produces.
     *
     * @return void
     */
    public function testResultSummaryEmailIsFingerprintedNotLeakedInInsertedRow(): void
    {
        $deploymentConfig = $this->createMock(DeploymentConfig::class);
        $deploymentConfig->method('get')->with('crypt/key')->willReturn('unit-test-crypt-key');

        $textRedactor = new TextRedactor(
            new FingerprintStrategy($deploymentConfig),
            $this->logger,
            ['EMAIL']
        );
        $realRedactor = new PiiRedactor($deploymentConfig, [], $textRedactor);

        $auditLogger = new AuditLogger($this->resourceConnection, $this->dateTime, $realRedactor, $this->logger);

        $capturedRow = null;
        $this->connection->expects(self::once())->method('insert')
            ->with(
                self::anything(),
                self::callback(function (array $row) use (&$capturedRow): bool {
                    $capturedRow = $row;
                    return true;
                })
            );
        $this->logger->expects(self::never())->method('error');

        $auditLogger->write(
            $this->contextWithSummary(['sql' => "SELECT 1 WHERE email = 'jane@example.com'"])
        );

        self::assertIsArray($capturedRow);
        self::assertIsString($capturedRow[AuditEntryInterface::RESULT_SUMMARY_JSON]);
        self::assertStringNotContainsString('jane@example.com', $capturedRow[AuditEntryInterface::RESULT_SUMMARY_JSON]);
        self::assertMatchesRegularExpression(
            '/\[EMAIL:[0-9a-f]{16}\]/',
            $capturedRow[AuditEntryInterface::RESULT_SUMMARY_JSON]
        );
    }

    public function testArgumentsOverBudgetAreStoredAsValidMarkedJson(): void
    {
        $this->redactor->method('redact')->willReturnArgument(0);
        $context = $this->contextWithSummary(['ok' => true]);
        $context->arguments = ['cache_type' => array_fill(0, 600, 'config_padding')];

        $row = $this->writeAndCapture($context);

        $this->assertMarkedEnvelope($row[AuditEntryInterface::ARGUMENTS_JSON]);
    }

    public function testResultSummaryOverBudgetIsStoredAsValidMarkedJson(): void
    {
        $this->redactor->method('redact')->willReturnArgument(0);
        $context = $this->contextWithSummary(['rows' => array_fill(0, 600, 'summary_padding')]);

        $row = $this->writeAndCapture($context);

        $this->assertMarkedEnvelope($row[AuditEntryInterface::RESULT_SUMMARY_JSON]);
    }

    public function testMultibyteArgumentsOverBudgetStayValidJson(): void
    {
        $this->redactor->method('redact')->willReturnArgument(0);
        $context = $this->contextWithSummary(['ok' => true]);
        $context->arguments = ['text' => str_repeat("\u{00e9}\"\\", 3000)];

        $row = $this->writeAndCapture($context);

        $this->assertMarkedEnvelope($row[AuditEntryInterface::ARGUMENTS_JSON]);
    }

    public function testFailedInsertIsRetriedWithoutThePayloadAndLoggedWithTheRequestId(): void
    {
        $this->redactor->method('redact')->willReturnArgument(0);
        $context = $this->contextWithSummary(['ok' => true]);
        $context->requestId = 'req-42';

        $rows = [];
        $this->connection->expects(self::exactly(2))->method('insert')->willReturnCallback(
            function (string $table, array $row) use (&$rows): int {
                $rows[] = $row;
                if (count($rows) === 1) {
                    throw new \RuntimeException('Invalid JSON text');
                }
                return 1;
            }
        );
        $this->logger->expects(self::once())->method('error')->with(
            self::stringContains('payload'),
            self::callback(static fn (array $ctx): bool => ($ctx['request_id'] ?? null) === 'req-42')
        );

        $this->auditLogger->write($context);

        self::assertSame('req-42', $rows[1][AuditEntryInterface::REQUEST_ID]);
        self::assertSame('db.query', $rows[1][AuditEntryInterface::TOOL_NAME]);
        foreach ([AuditEntryInterface::ARGUMENTS_JSON, AuditEntryInterface::RESULT_SUMMARY_JSON] as $column) {
            $decoded = json_decode((string) $rows[1][$column], true);
            self::assertIsArray($decoded);
            self::assertTrue($decoded['__dropped__'] ?? false);
        }
    }

    public function testFailedRetryIsLoggedAgain(): void
    {
        $this->redactor->method('redact')->willReturnArgument(0);
        $this->connection->expects(self::exactly(2))->method('insert')
            ->willThrowException(new \RuntimeException('database gone'));
        $this->logger->expects(self::exactly(2))->method('error');

        $this->auditLogger->write($this->contextWithSummary(['ok' => true]));
    }

    /**
     * @param AuditContext $context
     * @return array<string, mixed>
     */
    private function writeAndCapture(AuditContext $context): array
    {
        $captured = [];
        $this->connection->expects(self::once())->method('insert')->willReturnCallback(
            function (string $table, array $row) use (&$captured): int {
                $captured = $row;
                return 1;
            }
        );
        $this->logger->expects(self::never())->method('error');
        $this->auditLogger->write($context);
        return $captured;
    }

    /**
     * @param mixed $stored
     * @return void
     */
    private function assertMarkedEnvelope(mixed $stored): void
    {
        self::assertIsString($stored);
        self::assertLessThanOrEqual(4096, strlen($stored));
        $decoded = json_decode($stored, true);
        self::assertIsArray($decoded, 'stored value must be valid JSON');
        self::assertTrue($decoded['__truncated__'] ?? false);
        self::assertIsInt($decoded['original_bytes'] ?? null);
        self::assertIsString($decoded['head'] ?? null);
    }

    /**
     * @param array<int|string, mixed> $summary
     * @return AuditContext
     */
    private function contextWithSummary(array $summary): AuditContext
    {
        $context = new AuditContext();
        $context->method = 'tools/call';
        $context->toolName = 'db.query';
        $context->arguments = ['table' => 'customer_entity'];
        $context->resultSummary = $summary;

        return $context;
    }
}
