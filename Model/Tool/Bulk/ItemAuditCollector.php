<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Tool\Bulk;

use Magebit\Mcp\Api\BulkItemAuditInterface;
use Magebit\Mcp\Model\AuditLog\AuditLogger;
use Magebit\Mcp\Model\AuditLog\ItemDetailTrimmer;

/**
 * Collects the per-item audit detail of one bulk run ({@see BulkItemAuditInterface}) for its audit row.
 *
 * Bounded: it keeps entries up to a byte cap and only counts the rest, so a long job run holds no more than that. The
 * cap is twice the audit summary budget, because redaction can shrink entries before {@see AuditLogger} fits the
 * final summary into the budget. Applied items come first: a refused or failed item's strings are cut to
 * {@see ItemDetailTrimmer::UNAPPLIED_MAX_BYTES}, it is evicted to make room for an applied one, and an applied item
 * that does not fit whole is kept with its strings cut ({@see ItemDetailTrimmer}). Only once an applied item does not
 * fit even cut are it and every later item counted instead of kept.
 */
class ItemAuditCollector
{
    public const DEFAULT_MAX_BYTES = 2 * AuditLogger::SUMMARY_BUDGET_BYTES;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private bool $collecting = false;

    /**
     * @var list<array{index: int, key: string|null, status: string, detail: array<string, mixed>}>
     */
    private array $entries = [];

    private int $bytes = 0;

    private int $dropped = 0;

    private bool $full = false;

    private readonly ItemDetailTrimmer $trimmer;

    /**
     * @param int $maxBytes
     * @param ItemDetailTrimmer|null $trimmer The collector is created with `new`; a null default keeps it compilable.
     */
    public function __construct(
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
        ?ItemDetailTrimmer $trimmer = null
    ) {
        $this->trimmer = $trimmer ?? new ItemDetailTrimmer();
    }

    /**
     * Marks the run as one of a tool that gives item detail; until then nothing is collected or reported.
     *
     * @return void
     */
    public function begin(): void
    {
        $this->collecting = true;
    }

    /**
     * @param int $index
     * @param string|null $key
     * @param string $status
     * @param array<string, mixed> $detail
     * @return void
     */
    public function add(int $index, ?string $key, string $status, array $detail): void
    {
        if (!$this->collecting) {
            return;
        }
        $entry = ['index' => $index, 'key' => $key, 'status' => $status, 'detail' => $detail];
        $applied = $this->trimmer->isApplied($entry);
        if (!$applied) {
            /** @var array{index: int, key: string|null, status: string, detail: array<string, mixed>} $entry */
            $entry = $this->trimmer->trim(
                $entry,
                ItemDetailTrimmer::UNAPPLIED_MAX_BYTES,
                ItemDetailTrimmer::UNAPPLIED_MAX_BYTES
            );
        }
        $size = $this->size($entry);
        if ($size === null || $this->full) {
            // Not storable as JSON (e.g. invalid UTF-8), or past the bound; counted so the row still says so.
            $this->dropped++;
            return;
        }
        if ($applied && !$this->fits($size)) {
            $this->evictUnappliedFor($size);
            if (!$this->fits($size)) {
                $entry = $this->cutToFit($entry);
                $size = $entry === null ? null : $this->size($entry);
            }
        }
        // +1 for the separating comma.
        if ($entry === null || $size === null || !$this->fits($size)) {
            if ($applied) {
                $this->full = true;
            }
            $this->dropped++;
            return;
        }
        $this->bytes += $size + 1;
        $this->entries[] = $entry;
    }

    /**
     * @param int $size
     * @return bool
     */
    private function fits(int $size): bool
    {
        return $this->bytes + $size + 1 <= $this->maxBytes;
    }

    /**
     * Evicts kept refused or failed entries, latest first, until an entry of the given size fits or none is left.
     *
     * @param int $size
     * @return void
     */
    private function evictUnappliedFor(int $size): void
    {
        $last = count($this->entries) - 1;
        for ($i = $last; $i >= 0 && !$this->fits($size); $i--) {
            if ($this->trimmer->isApplied($this->entries[$i])) {
                continue;
            }
            $this->bytes -= (int) $this->size($this->entries[$i]) + 1;
            array_splice($this->entries, $i, 1);
            $this->dropped++;
        }
    }

    /**
     * The entry with its strings cut to the longest length that fits the room left (the replaced value last), or
     * null when it does not fit even with every string cut.
     *
     * @param array{index: int, key: string|null, status: string, detail: array<string, mixed>} $entry
     * @return array{index: int, key: string|null, status: string, detail: array<string, mixed>}|null
     */
    private function cutToFit(array $entry): ?array
    {
        $longest = $this->trimmer->longestString($entry);
        foreach ([true, false] as $cutOthersFirst) {
            $best = null;
            $low = 0;
            $high = $longest;
            while ($low <= $high) {
                $mid = intdiv($low + $high, 2);
                /** @var array{index: int, key: string|null, status: string, detail: array<string, mixed>} $candidate */
                $candidate = $cutOthersFirst
                    ? $this->trimmer->trim($entry, $mid, PHP_INT_MAX)
                    : $this->trimmer->trim($entry, 0, $mid);
                $size = $this->size($candidate);
                if ($size !== null && $this->fits($size)) {
                    $best = $candidate;
                    $low = $mid + 1;
                } else {
                    $high = $mid - 1;
                }
            }
            if ($best !== null) {
                return $best;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $entry
     * @return int|null
     */
    private function size(array $entry): ?int
    {
        $encoded = json_encode($entry, self::JSON_FLAGS);
        return $encoded === false ? null : strlen($encoded);
    }

    /**
     * The keys to add to the audit summary: none when the run never began, otherwise `items` and, when entries were
     * left out, `items_truncated`.
     *
     * @return array{items?: list<array{index: int, key: string|null, status: string, detail: array<string, mixed>}>, items_truncated?: int}
     */
    public function toSummary(): array
    {
        if (!$this->collecting) {
            return [];
        }
        $summary = ['items' => $this->entries];
        if ($this->dropped > 0) {
            $summary['items_truncated'] = $this->dropped;
        }
        return $summary;
    }
}
