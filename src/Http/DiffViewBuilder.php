<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use JsonException;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Exception\ConfigException;

final readonly class DiffViewBuilder
{
    private const int FALLBACK_JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * Builds a structured view model for multi-object ConfigDiff payloads
     * ({created, updated, deleted}) rendered by partials/diff_preview.html.twig.
     *
     * @param array<array-key, mixed> $rawDiff
     * @param list<array{name: string, value: string}> $confirmFields
     *
     * @return array{
     *     mode: 'config_diff',
     *     title: string,
     *     is_dry_run: bool,
     *     summary: ?string,
     *     is_empty: bool,
     *     total_changes: int,
     *     created: list<array{name: string, before_json: ?string, after_json: ?string}>,
     *     updated: list<array{name: string, before_json: ?string, after_json: ?string}>,
     *     deleted: list<array{name: string, before_json: ?string, after_json: ?string}>,
     *     confirm_action: ?string,
     *     confirm_label: ?string,
     *     confirm_fields: list<array{name: string, value: string}>,
     * }
     */
    public function buildConfigDiff(
        array $rawDiff,
        string $title,
        bool $isDryRun,
        ?string $summary = null,
        ?string $confirmAction = null,
        ?string $confirmLabel = null,
        array $confirmFields = [],
    ): array {
        $created = $this->normalizeChangeList($rawDiff['created'] ?? $rawDiff['added'] ?? null);
        $updated = $this->normalizeChangeList($rawDiff['updated'] ?? $rawDiff['modified'] ?? null);
        $deleted = $this->normalizeChangeList($rawDiff['deleted'] ?? $rawDiff['removed'] ?? null);
        $totalChanges = count($created) + count($updated) + count($deleted);

        return [
            'mode' => 'config_diff',
            'title' => $title,
            'is_dry_run' => $isDryRun,
            'summary' => $summary,
            'is_empty' => $totalChanges === 0,
            'total_changes' => $totalChanges,
            'created' => $created,
            'updated' => $updated,
            'deleted' => $deleted,
            'confirm_action' => $confirmAction,
            'confirm_label' => $confirmLabel,
            'confirm_fields' => $confirmFields,
        ];
    }

    /**
     * Builds a structured view model for single-object schema diffs ({before, after})
     * rendered by partials/diff_preview.html.twig.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param list<array{name: string, value: string}> $confirmFields
     *
     * @return array{
     *     mode: 'object_diff',
     *     title: string,
     *     is_dry_run: bool,
     *     target: string,
     *     changed: bool,
     *     rows: list<array{field: string, status: string, before: string, after: string}>,
     *     before_json: ?string,
     *     after_json: ?string,
     *     confirm_action: ?string,
     *     confirm_label: ?string,
     *     confirm_fields: list<array{name: string, value: string}>,
     * }
     */
    public function buildObjectDiff(
        string $title,
        string $target,
        ?array $before,
        ?array $after,
        bool $changed,
        ?string $confirmAction = null,
        ?string $confirmLabel = null,
        array $confirmFields = [],
        bool $isDryRun = true,
    ): array {
        $beforeMap = $before ?? [];
        $afterMap = $after ?? [];

        $keys = array_values(array_unique([
            ...array_keys($beforeMap),
            ...array_keys($afterMap),
        ]));
        sort($keys, SORT_STRING);

        $rows = [];
        foreach ($keys as $key) {
            $hasBefore = array_key_exists($key, $beforeMap);
            $hasAfter = array_key_exists($key, $afterMap);
            $beforeVal = $hasBefore ? $beforeMap[$key] : null;
            $afterVal = $hasAfter ? $afterMap[$key] : null;

            if (!$hasBefore && $hasAfter) {
                $status = 'added';
            } elseif ($hasBefore && !$hasAfter) {
                $status = 'removed';
            } elseif ($beforeVal !== $afterVal) {
                $status = 'changed';
            } else {
                $status = 'unchanged';
            }

            $rows[] = [
                'field' => $key,
                'status' => $status,
                'before' => $hasBefore ? $this->formatScalarOrJson($beforeVal) : '—',
                'after' => $hasAfter ? $this->formatScalarOrJson($afterVal) : '—',
            ];
        }

        return [
            'mode' => 'object_diff',
            'title' => $title,
            'is_dry_run' => $isDryRun,
            'target' => $target,
            'changed' => $changed,
            'rows' => $rows,
            'before_json' => $before !== null ? $this->encodeCanonicalJson($before) : null,
            'after_json' => $after !== null ? $this->encodeCanonicalJson($after) : null,
            'confirm_action' => $confirmAction,
            'confirm_label' => $confirmLabel,
            'confirm_fields' => $confirmFields,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function encodeCanonicalJson(array $data): string
    {
        try {
            return rtrim(Canonicalizer::encode($data), "\n");
        } catch (ConfigException) {
            try {
                return json_encode($data, self::FALLBACK_JSON_FLAGS);
            } catch (JsonException) {
                return '{}';
            }
        }
    }

    /**
     * @return list<array{name: string, before_json: ?string, after_json: ?string}>
     */
    private function normalizeChangeList(mixed $rawList): array
    {
        if (!is_array($rawList)) {
            return [];
        }

        $items = [];
        foreach ($rawList as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $name = is_string($entry['name'] ?? null) ? $entry['name'] : '';
            if ($name === '') {
                continue;
            }

            $before = is_array($entry['before'] ?? null) ? $entry['before'] : null;
            $after = is_array($entry['after'] ?? null) ? $entry['after'] : null;

            $items[] = [
                'name' => $name,
                'before_json' => $before !== null ? $this->encodeCanonicalJson($before) : null,
                'after_json' => $after !== null ? $this->encodeCanonicalJson($after) : null,
            ];
        }

        return $items;
    }

    private function formatScalarOrJson(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            return $value === '' ? '""' : $value;
        }

        if (is_array($value)) {
            return $this->encodeCanonicalJson($value);
        }

        return get_debug_type($value);
    }
}
