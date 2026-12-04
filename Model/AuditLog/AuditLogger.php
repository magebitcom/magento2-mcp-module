<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\AuditLog;

use Magebit\Mcp\Api\Data\AuditEntryInterface;
use Magebit\Mcp\Api\LoggerInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Throwable;

/**
 * Writes one row to `magebit_mcp_audit_log` via a raw INSERT — no repository, no model
 * events, and storage errors never 500s the request. {@see PiiRedactor} runs as a last-line
 * defense and the JSON payload is byte-capped to prevent log-column DoS.
 *
 * Both JSON columns hold valid JSON whatever the size of the payload: one over its budget is stored
 * as the envelope `{"__truncated__": true, "original_bytes": N, "head": "<start of the encoded JSON>"}`.
 * If the insert still fails, the row is written again with both payload columns replaced by
 * `{"__dropped__": true}`, and the failure is logged at error level with the request id.
 */
class AuditLogger
{
    private const TABLE = 'magebit_mcp_audit_log';
    private const MAX_JSON_BYTES = 4096;
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    private const DROPPED_PAYLOAD = '{"__dropped__":true}';

    /**
     * @param ResourceConnection $resourceConnection
     * @param DateTime $dateTime
     * @param PiiRedactor $redactor
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly DateTime $dateTime,
        private readonly PiiRedactor $redactor,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param AuditContext $context
     * @return void
     */
    public function write(AuditContext $context): void
    {
        $row = null;
        try {
            $row = $this->buildRow($context);
            $this->insert($row);
            return;
        } catch (Throwable $e) {
            $this->logger->error('MCP audit log write failed; retrying without the payload.', [
                'exception' => $e,
                'request_id' => $this->serializeRequestId($context->requestId),
                'method' => $context->method,
                'tool' => $context->toolName,
            ]);
        }

        try {
            $row ??= $this->buildRow($context, false);
            $row[AuditEntryInterface::ARGUMENTS_JSON] = self::DROPPED_PAYLOAD;
            $row[AuditEntryInterface::RESULT_SUMMARY_JSON] = self::DROPPED_PAYLOAD;
            $this->insert($row);
        } catch (Throwable $e) {
            $this->logger->error('MCP audit log write failed; no audit row was written.', [
                'exception' => $e,
                'request_id' => $this->serializeRequestId($context->requestId),
                'method' => $context->method,
                'tool' => $context->toolName,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return void
     */
    private function insert(array $row): void
    {
        $this->resourceConnection->getConnection()->insert(
            $this->resourceConnection->getTableName(self::TABLE),
            $row
        );
    }

    /**
     * @param AuditContext $context
     * @param bool $withPayload
     * @return array<string, mixed>
     */
    private function buildRow(AuditContext $context, bool $withPayload = true): array
    {
        return [
            AuditEntryInterface::TOKEN_ID => $context->tokenId,
            AuditEntryInterface::ADMIN_USER_ID => $context->adminUserId,
            AuditEntryInterface::REQUEST_ID => $this->serializeRequestId($context->requestId),
            AuditEntryInterface::PROTOCOL_VERSION => $context->protocolVersion,
            AuditEntryInterface::METHOD => $context->method,
            AuditEntryInterface::TOOL_NAME => $context->toolName,
            AuditEntryInterface::PROMPT_NAME => $context->promptName,
            AuditEntryInterface::ARGUMENTS_JSON => $withPayload ? $this->encodeArguments($context->arguments) : null,
            AuditEntryInterface::RESULT_SUMMARY_JSON => $withPayload
                ? $this->encodeSummary($context->resultSummary)
                : null,
            AuditEntryInterface::RESPONSE_STATUS => $context->responseStatus !== ''
                ? $context->responseStatus
                : AuditEntryInterface::STATUS_OK,
            AuditEntryInterface::ERROR_CODE => $context->errorCode,
            AuditEntryInterface::DURATION_MS => $context->durationMs,
            AuditEntryInterface::IP_ADDRESS => $context->ipAddress,
            AuditEntryInterface::USER_AGENT => $this->truncate($context->userAgent, 255),
            AuditEntryInterface::CREATED_AT => $this->dateTime->gmtDate(),
        ];
    }

    /**
     * @param int|string|null $id
     * @return ?string
     */
    private function serializeRequestId(int|string|null $id): ?string
    {
        return $id === null ? null : $this->truncate((string) $id, 128);
    }

    /**
     * @param array<int|string, mixed>|null $arguments
     * @return string|null
     */
    private function encodeArguments(?array $arguments): ?string
    {
        if ($arguments === null) {
            return null;
        }
        $redacted = $this->redactor->redact($arguments);
        return is_array($redacted) ? $this->encode($redacted) : null;
    }

    /**
     * @param array<int|string, mixed>|null $summary
     * @return string|null
     */
    private function encodeSummary(?array $summary): ?string
    {
        if ($summary === null || $summary === []) {
            return null;
        }
        $redacted = $this->redactor->redact($summary);

        return is_array($redacted) ? $this->encode($redacted) : null;
    }

    /**
     * @param array<int|string, mixed> $data
     * @return string|null
     */
    private function encode(array $data): ?string
    {
        $encoded = json_encode($data, self::JSON_FLAGS);
        if ($encoded === false) {
            return null;
        }
        if (strlen($encoded) > self::MAX_JSON_BYTES) {
            return $this->truncationEnvelope($encoded, self::MAX_JSON_BYTES);
        }
        return $encoded;
    }

    /**
     * A valid-JSON stand-in for a payload over its budget, holding the start of the encoded payload as a string.
     *
     * The head starts at all the room left and shrinks until the envelope fits. Every byte removed from the head
     * removes one or two bytes of output (`"` and `\` are the only characters left to escape in already-encoded
     * JSON; multibyte characters stay as they are), so each round removes half the overshoot, rounded up.
     * `mb_strcut` never splits a UTF-8 character.
     *
     * @param string $encoded
     * @param int $budget
     * @return string|null
     */
    private function truncationEnvelope(string $encoded, int $budget): ?string
    {
        $envelope = ['__truncated__' => true, 'original_bytes' => strlen($encoded), 'head' => ''];
        $empty = json_encode($envelope, self::JSON_FLAGS);
        if ($empty === false) {
            return null;
        }
        $headBytes = max(0, $budget - strlen($empty));
        while (true) {
            $envelope['head'] = mb_strcut($encoded, 0, $headBytes, 'UTF-8');
            $result = json_encode($envelope, self::JSON_FLAGS);
            if ($result === false) {
                return null;
            }
            if (strlen($result) <= $budget || $headBytes === 0) {
                return $result;
            }
            $overshoot = strlen($result) - $budget;
            $headBytes = max(0, min($headBytes, strlen($envelope['head'])) - intdiv($overshoot + 1, 2));
        }
    }

    /**
     * @param ?string $value
     * @param int $maxBytes
     * @return ?string
     */
    private function truncate(?string $value, int $maxBytes): ?string
    {
        if ($value === null) {
            return null;
        }
        return strlen($value) <= $maxBytes ? $value : substr($value, 0, $maxBytes);
    }
}
