<?php
/**
 * @author    Magebit <info@magebit.com>
 * @copyright Copyright (c) Magebit, Ltd. (https://magebit.com)
 * @license   MIT
 */
declare(strict_types=1);

namespace Magebit\Mcp\Model\Util;

use InvalidArgumentException;
use Magebit\Mcp\Api\FieldResolverInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * Sorts + filters field resolvers before a tool dispatches them.
 *
 * Tool-module agnostic via the {@see \Magebit\Mcp\Api\FieldResolverInterface}
 * marker. The pipeline deliberately does NOT call `resolve()` itself — per-entity
 * signatures differ (OrderInterface vs InvoiceInterface …) so tools invoke each
 * planned resolver with its correctly-typed entity.
 *
 * Caller-driven selectors:
 *   - `fields: string[]`  — whitelist; when non-empty, only listed keys run.
 *   - `exclude: string[]` — blacklist; always subtracted.
 *
 * A key that matches no resolver fails loud too, naming the valid keys, so a
 * misspelt selector is not read as an empty result.
 *
 * Duplicate keys fail loud — two modules fighting for the same slice is a
 * configuration error, not a silent "last wins".
 */
class ResolverPipeline
{
    /**
     * @template T of FieldResolverInterface
     * @param array<int, T> $resolvers
     * @param array<string, mixed> $args
     * @param array<int, string> $additionalKeys Valid keys of resolvers the caller left out of `$resolvers`
     * @return array<int, T>
     * @throws InvalidArgumentException
     * @throws LocalizedException
     */
    public function plan(array $resolvers, array $args, array $additionalKeys = []): array
    {
        $include = $this->stringList($args, 'fields');
        $exclude = $this->stringList($args, 'exclude');

        $ordered = $this->sortedCopy($resolvers);
        $this->assertKnownKeys($ordered, $additionalKeys, ['fields' => $include, 'exclude' => $exclude]);

        $plan = [];
        $seenKeys = [];
        foreach ($ordered as $resolver) {
            $key = $resolver->getKey();

            if (isset($seenKeys[$key])) {
                throw new InvalidArgumentException(sprintf(
                    'Duplicate MCP field resolver for key "%s" — two resolvers registered.',
                    $key
                ));
            }
            $seenKeys[$key] = true;

            if ($include !== [] && !in_array($key, $include, true)) {
                continue;
            }
            if (in_array($key, $exclude, true)) {
                continue;
            }

            $plan[] = $resolver;
        }

        return $plan;
    }

    /**
     * @param array<int, FieldResolverInterface> $resolvers
     * @param array<int, string> $additionalKeys
     * @param array<string, array<int, string>> $selectors
     * @return void
     * @throws LocalizedException
     */
    private function assertKnownKeys(array $resolvers, array $additionalKeys, array $selectors): void
    {
        $valid = array_merge(
            array_map(static fn(FieldResolverInterface $r): string => $r->getKey(), $resolvers),
            $additionalKeys
        );
        foreach ($selectors as $argument => $keys) {
            $unknown = array_values(array_unique(array_diff($keys, $valid)));
            if ($unknown !== []) {
                throw new LocalizedException(__(
                    'Unknown key %1 in "%2". Valid keys: %3.',
                    '"' . implode('", "', $unknown) . '"',
                    $argument,
                    implode(', ', array_unique($valid))
                ));
            }
        }
    }

    /**
     * Copy + sort so the DI-supplied array isn't mutated across calls.
     *
     * @template T of FieldResolverInterface
     * @param array<int, T> $resolvers
     * @return array<int, T>
     */
    private function sortedCopy(array $resolvers): array
    {
        $sorted = array_values($resolvers);
        usort(
            $sorted,
            static fn(FieldResolverInterface $a, FieldResolverInterface $b): int
                => $a->getSortOrder() <=> $b->getSortOrder()
        );
        return $sorted;
    }

    /**
     * Tolerates scalar misuse: `fields: "totals"` becomes `["totals"]`.
     *
     * @param array<string, mixed> $args
     * @param string $key
     * @return array<int, string>
     */
    private function stringList(array $args, string $key): array
    {
        $raw = $args[$key] ?? null;
        if ($raw === null || $raw === '') {
            return [];
        }
        if (is_string($raw)) {
            return [$raw];
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }
        return $out;
    }
}
