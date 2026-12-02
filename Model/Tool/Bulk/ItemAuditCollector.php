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
 * {@see ItemDetailTrimmer::UNAPPLIED_MAX_BYTES}, and it is evicted to make room for an applied one. When an applied
 * item does not fit, every applied item kept so far and the new one share a lower string limit
 * ({@see ItemDetailTrimmer}: the replaced value is cut last), so no applied item is left out for the size of another.
 * Only once applied items do not fit even with every string cut are the new one and every later item counted instead
 * of kept.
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

    /**
     * Limit for the strings of applied entries outside {@see ItemDetailTrimmer::PROTECTED_KEYS}; null while uncut.
     *
     * @var int|null
     */
    private ?int $limit = null;

    /**
     * Limit for the strings of applied entries under {@see ItemDetailTrimmer::PROTECTED_KEYS}; null while uncut.
     *
     * @var int|null
     */
    private ?int $protectedLimit = null;

    /**
     * Created per run through the generated `ItemAuditCollectorFactory`.
     *
     * @param ItemDetailTrimmer $trimmer
     * @param int $maxBytes
     */
    public function __construct(
        private readonly ItemDetailTrimmer $trimmer,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES
    ) {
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
        /** @var array{index: int, key: string|null, status: string, detail: array<string, mixed>} $entry */
        $entry = $applied
            ? $this->trimApplied($entry, $this->limit, $this->protectedLimit)
            : $this->trimmer->trim(
                $entry,
                ItemDetailTrimmer::UNAPPLIED_MAX_BYTES,
                ItemDetailTrimmer::UNAPPLIED_MAX_BYTES
            );
        $size = $this->size($entry);
        if ($size === null || $this->full) {
            // Not storable as JSON (e.g. invalid UTF-8), or past the bound; counted so the row still says so.
            $this->dropped++;
            return;
        }
        if ($applied && !$this->fits($size)) {
            $this->evictUnappliedFor($size);
            if (!$this->fits($size)) {
                if (!$this->shareRoomWith($entry)) {
                    $this->full = true;
                    $this->dropped++;
                }
                return;
            }
        }
        // +1 for the separating comma.
        if (!$this->fits($size)) {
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
     * Keeps the new applied entry by lowering the string limits of every kept applied entry and the new one together.
     * Tried in order: the limit outside the replaced value; one shared limit for every string, so short ones stay
     * whole; the replaced value's own limit, with the others cut to nothing. Each lowering at least halves the limit
     * it changes, so a long run lowers it only a few dozen times. False, with nothing changed, when the entries do not
     * fit even with every string cut.
     *
     * @param array{index: int, key: string|null, status: string, detail: array<string, mixed>} $entry
     * @return bool
     */
    private function shareRoomWith(array $entry): bool
    {
        $entries = [...$this->entries, $entry];
        $longest = 0;
        foreach ($entries as $kept) {
            if ($this->trimmer->isApplied($kept)) {
                $longest = max($longest, $this->trimmer->longestString($kept));
            }
        }
        $current = $this->limit ?? PHP_INT_MAX;
        $phases = [
            [$this->halved($this->limit), fn (int $limit): array => [$limit, $this->protectedLimit]],
            [$this->halved($this->protectedLimit), static fn (int $limit): array => [min($limit, $current), $limit]],
            [$this->halved($this->protectedLimit), static fn (int $limit): array => [0, $limit]],
        ];
        foreach ($phases as [$high, $limitsFor]) {
            $found = $this->largestFitting($entries, min($longest, $high), $limitsFor);
            if ($found !== null) {
                [$limit, $protectedLimit] = $limitsFor($found);
                return $this->keep($entries, $limit, $protectedLimit);
            }
        }
        return false;
    }

    /**
     * The largest value in [0, $high] for which the entries fit under the limits $limitsFor gives for it (the limit
     * outside the replaced value, and the replaced value's own); null when none does.
     *
     * @param list<array{index: int, key: string|null, status: string, detail: array<string, mixed>}> $entries
     * @param int $high
     * @param callable(int): array{0: int, 1: int|null} $limitsFor
     * @return int|null
     */
    private function largestFitting(array $entries, int $high, callable $limitsFor): ?int
    {
        $best = null;
        $low = 0;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            [$limit, $protectedLimit] = $limitsFor($mid);
            $bytes = $this->bytesOf($entries, $limit, $protectedLimit);
            if ($bytes !== null && $bytes <= $this->maxBytes) {
                $best = $mid;
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }
        return $best;
    }

    /**
     * @param list<array{index: int, key: string|null, status: string, detail: array<string, mixed>}> $entries
     * @param int $limit
     * @param int|null $protectedLimit
     * @return bool
     */
    private function keep(array $entries, int $limit, ?int $protectedLimit): bool
    {
        $kept = [];
        $bytes = 0;
        foreach ($entries as $entry) {
            $entry = $this->trimmer->isApplied($entry) ? $this->trimApplied($entry, $limit, $protectedLimit) : $entry;
            $size = $this->size($entry);
            if ($size === null) {
                return false;
            }
            $bytes += $size + 1;
            $kept[] = $entry;
        }
        if ($bytes > $this->maxBytes) {
            return false;
        }
        $this->entries = $kept;
        $this->bytes = $bytes;
        $this->limit = $limit;
        $this->protectedLimit = $protectedLimit;
        return true;
    }

    /**
     * Bytes the entries take with applied ones cut to the given limits, separators included; null if one cannot be
     * encoded.
     *
     * @param list<array{index: int, key: string|null, status: string, detail: array<string, mixed>}> $entries
     * @param int $limit
     * @param int|null $protectedLimit
     * @return int|null
     */
    private function bytesOf(array $entries, int $limit, ?int $protectedLimit): ?int
    {
        $bytes = 0;
        foreach ($entries as $entry) {
            $size = $this->size(
                $this->trimmer->isApplied($entry) ? $this->trimApplied($entry, $limit, $protectedLimit) : $entry
            );
            if ($size === null) {
                return null;
            }
            $bytes += $size + 1;
        }
        return $bytes;
    }

    /**
     * @param array{index: int, key: string|null, status: string, detail: array<string, mixed>} $entry
     * @param int|null $limit
     * @param int|null $protectedLimit
     * @return array{index: int, key: string|null, status: string, detail: array<string, mixed>}
     */
    private function trimApplied(array $entry, ?int $limit, ?int $protectedLimit): array
    {
        if ($limit === null && $protectedLimit === null) {
            return $entry;
        }
        /** @var array{index: int, key: string|null, status: string, detail: array<string, mixed>} $trimmed */
        $trimmed = $this->trimmer->trim($entry, $limit ?? PHP_INT_MAX, $protectedLimit ?? PHP_INT_MAX);
        return $trimmed;
    }

    /**
     * @param int|null $limit
     * @return int
     */
    private function halved(?int $limit): int
    {
        return $limit === null ? PHP_INT_MAX : intdiv($limit, 2);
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
