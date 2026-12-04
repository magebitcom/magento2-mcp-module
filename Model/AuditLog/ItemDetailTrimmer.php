<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\AuditLog;

/**
 * Cuts the long strings of one bulk item's audit entry (`{index, key, status, detail}`) so a large item is kept
 * shorter instead of being left out.
 *
 * A cut string becomes `{"__truncated__": true, "original_bytes": N, "head": "<first bytes>"}`, unless that would
 * take more bytes than the string itself, which is then kept whole: a lower limit never makes an entry longer, so
 * callers can search for the longest limit that fits. Strings under
 * {@see self::PROTECTED_KEYS} (the value an item replaced, which nothing else records) have their own limit, so
 * callers can cut everything else first. Entries that are not arrays, and entries without a `detail` array, are
 * returned unchanged.
 */
class ItemDetailTrimmer
{
    /**
     * Longest `key` kept; a key is an item's identity (a config path), never a payload.
     */
    public const KEY_MAX_BYTES = 255;

    /**
     * Longest string kept in a refused or failed item's detail; such an item changed nothing.
     */
    public const UNAPPLIED_MAX_BYTES = 255;

    public const PROTECTED_KEYS = ['previous'];

    /**
     * The encoding the audit summary is stored with, used to compare a string with its cut form.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * @param mixed $entry
     * @return bool
     */
    public function isApplied(mixed $entry): bool
    {
        return is_array($entry) && ($entry['status'] ?? null) === 'ok';
    }

    /**
     * @param mixed $entry
     * @param int $maxBytes Limit for every string in `detail` outside {@see self::PROTECTED_KEYS}.
     * @param int $protectedMaxBytes Limit for strings under {@see self::PROTECTED_KEYS}.
     * @return mixed
     */
    public function trim(mixed $entry, int $maxBytes, int $protectedMaxBytes): mixed
    {
        if (!is_array($entry) || !isset($entry['detail']) || !is_array($entry['detail'])) {
            return $entry;
        }
        if (isset($entry['key']) && is_string($entry['key']) && strlen($entry['key']) > self::KEY_MAX_BYTES) {
            $entry['key'] = mb_strcut($entry['key'], 0, self::KEY_MAX_BYTES, 'UTF-8');
        }
        foreach ($entry['detail'] as $name => $value) {
            $limit = in_array($name, self::PROTECTED_KEYS, true) ? $protectedMaxBytes : $maxBytes;
            $entry['detail'][$name] = $this->cut($value, $limit);
        }
        return $entry;
    }

    /**
     * Length of the longest string anywhere in an entry's detail, for callers searching for a limit.
     *
     * @param mixed $entry
     * @return int
     */
    public function longestString(mixed $entry): int
    {
        if (!is_array($entry) || !isset($entry['detail']) || !is_array($entry['detail'])) {
            return 0;
        }
        $longest = 0;
        array_walk_recursive($entry['detail'], static function ($value) use (&$longest): void {
            if (is_string($value)) {
                $longest = max($longest, strlen($value));
            }
        });
        return $longest;
    }

    /**
     * @param mixed $value
     * @param int $maxBytes
     * @return mixed
     */
    private function cut(mixed $value, int $maxBytes): mixed
    {
        if (is_string($value)) {
            if (strlen($value) <= $maxBytes) {
                return $value;
            }
            $cut = [
                '__truncated__' => true,
                'original_bytes' => strlen($value),
                'head' => mb_strcut($value, 0, max(0, $maxBytes), 'UTF-8'),
            ];
            $whole = json_encode($value, self::JSON_FLAGS);
            $marker = json_encode($cut, self::JSON_FLAGS);
            return $whole !== false && $marker !== false && strlen($whole) <= strlen($marker) ? $value : $cut;
        }
        if (is_array($value)) {
            if (($value['__truncated__'] ?? null) === true && isset($value['head']) && is_string($value['head'])) {
                // Already cut once (by the collector); only the head can shrink further.
                $value['head'] = mb_strcut($value['head'], 0, max(0, $maxBytes), 'UTF-8');
                return $value;
            }
            foreach ($value as $k => $inner) {
                $value[$k] = $this->cut($inner, $maxBytes);
            }
        }
        return $value;
    }
}
