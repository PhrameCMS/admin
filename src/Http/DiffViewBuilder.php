<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use JsonException;
use PhrameCms\Config\Canonicalizer;
use PhrameCms\Config\Exception\ConfigException;

final readonly class DiffViewBuilder
{
    public const string DEFAULT_CHANGE_LABEL = 'pending change(s)';
    public const string DEFAULT_CHANGE_BADGE_VARIANT = 'in_review';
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
     *     change_badge_label: string,
     *     change_badge_variant: string,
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
        string $changeLabel = self::DEFAULT_CHANGE_LABEL,
        string $changeBadgeVariant = self::DEFAULT_CHANGE_BADGE_VARIANT,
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
            'change_badge_label' => sprintf('%d %s', $totalChanges, $changeLabel),
            'change_badge_variant' => $changeBadgeVariant,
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
     * Builds a structured diff preview summary for entity dry-run operation results.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param array<string, string> $fieldLabels Optional map of field machine name => human label
     *
     * @return array{
     *     action: string,
     *     state_before: ?string,
     *     state_after: ?string,
     *     rows: list<array{
     *         field: string,
     *         label: string,
     *         status: 'added'|'removed'|'changed'|'unchanged',
     *         before: string,
     *         after: string,
     *     }>,
     *     changed_rows: list<array{
     *         field: string,
     *         label: string,
     *         status: 'added'|'removed'|'changed',
     *         before: string,
     *         after: string,
     *     }>,
     *     unchanged_rows: list<array{
     *         field: string,
     *         label: string,
     *         status: 'unchanged',
     *         before: string,
     *         after: string,
     *     }>,
     *     before_json: ?string,
     *     after_json: ?string,
     * }
     */
    public function buildDiffPreview(
        string $actionLabel,
        ?array $before,
        ?array $after,
        array $fieldLabels = [],
    ): array {
        $stateBefore = is_string($before['state'] ?? null) ? $before['state'] : null;
        $stateAfter = is_string($after['state'] ?? null) ? $after['state'] : null;

        $beforeFields = is_array($before['fields'] ?? null) ? $before['fields'] : [];
        $afterFields = is_array($after['fields'] ?? null) ? $after['fields'] : [];

        $built = self::buildFieldDiffRows($beforeFields, $afterFields, $fieldLabels);

        return [
            'action' => $actionLabel,
            'state_before' => $stateBefore,
            'state_after' => $stateAfter,
            'rows' => $built['rows'],
            'changed_rows' => $built['changed_rows'],
            'unchanged_rows' => $built['unchanged_rows'],
            'before_json' => $before !== null ? self::encodePrettyJson($before) : null,
            'after_json' => $after !== null ? self::encodePrettyJson($after) : null,
        ];
    }

    /**
     * Computes field-level diff rows comparing a revision's fields against its predecessor,
     * returning only added, changed, and removed fields with human-readable labels.
     *
     * @param array<array-key, mixed> $previousFields
     * @param array<array-key, mixed> $currentFields
     * @param array<string, string> $fieldLabels Optional map of field machine name => human label
     *
     * @return list<array{
     *     field: string,
     *     label: string,
     *     status: 'added'|'removed'|'changed',
     *     before: string,
     *     after: string,
     * }>
     */
    public function buildRevisionFieldDiff(
        array $previousFields,
        array $currentFields,
        array $fieldLabels = [],
    ): array {
        return self::buildFieldDiffRows($previousFields, $currentFields, $fieldLabels)['changed_rows'];
    }

    /**
     * Formats any entity field value into a clean string for display in revision timelines and diffs.
     */
    public static function formatDisplayValue(mixed $value): string
    {
        if ($value === null) {
            return '—';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            return self::encodePrettyJson($value);
        }

        return get_debug_type($value);
    }

    /**
     * @param array<array-key, mixed> $beforeFields
     * @param array<array-key, mixed> $afterFields
     * @param array<string, string> $fieldLabels
     *
     * @return array{
     *     rows: list<array{
     *         field: string,
     *         label: string,
     *         status: 'added'|'removed'|'changed'|'unchanged',
     *         before: string,
     *         after: string,
     *     }>,
     *     changed_rows: list<array{
     *         field: string,
     *         label: string,
     *         status: 'added'|'removed'|'changed',
     *         before: string,
     *         after: string,
     *     }>,
     *     unchanged_rows: list<array{
     *         field: string,
     *         label: string,
     *         status: 'unchanged',
     *         before: string,
     *         after: string,
     *     }>,
     * }
     */
    private static function buildFieldDiffRows(
        array $beforeFields,
        array $afterFields,
        array $fieldLabels,
    ): array {
        $allFieldNames = [];
        foreach (array_keys($fieldLabels) as $orderedName) {
            if (array_key_exists($orderedName, $beforeFields) || array_key_exists($orderedName, $afterFields)) {
                $allFieldNames[$orderedName] = true;
            }
        }
        foreach (array_keys($beforeFields) as $name) {
            $allFieldNames[(string) $name] = true;
        }
        foreach (array_keys($afterFields) as $name) {
            $allFieldNames[(string) $name] = true;
        }

        $rows = [];
        $changedRows = [];
        $unchangedRows = [];

        foreach (array_keys($allFieldNames) as $fieldName) {
            $hasBefore = array_key_exists($fieldName, $beforeFields);
            $hasAfter = array_key_exists($fieldName, $afterFields);

            $formattedBefore = $hasBefore ? self::formatDisplayValue($beforeFields[$fieldName]) : '—';
            $formattedAfter = $hasAfter ? self::formatDisplayValue($afterFields[$fieldName]) : '—';
            $label = $fieldLabels[$fieldName] ?? $fieldName;

            if (!$hasBefore && $hasAfter) {
                $row = [
                    'field' => $fieldName,
                    'label' => $label,
                    'status' => 'added',
                    'before' => $formattedBefore,
                    'after' => $formattedAfter,
                ];
                $rows[] = $row;
                $changedRows[] = $row;
            } elseif ($hasBefore && !$hasAfter) {
                $row = [
                    'field' => $fieldName,
                    'label' => $label,
                    'status' => 'removed',
                    'before' => $formattedBefore,
                    'after' => $formattedAfter,
                ];
                $rows[] = $row;
                $changedRows[] = $row;
            } elseif ($formattedBefore !== $formattedAfter) {
                $row = [
                    'field' => $fieldName,
                    'label' => $label,
                    'status' => 'changed',
                    'before' => $formattedBefore,
                    'after' => $formattedAfter,
                ];
                $rows[] = $row;
                $changedRows[] = $row;
            } else {
                $row = [
                    'field' => $fieldName,
                    'label' => $label,
                    'status' => 'unchanged',
                    'before' => $formattedBefore,
                    'after' => $formattedAfter,
                ];
                $rows[] = $row;
                $unchangedRows[] = $row;
            }
        }

        return [
            'rows' => $rows,
            'changed_rows' => $changedRows,
            'unchanged_rows' => $unchangedRows,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function encodePrettyJson(array $data): string
    {
        try {
            return json_encode($data, self::FALLBACK_JSON_FLAGS);
        } catch (JsonException) {
            return '{}';
        }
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
     * Extracts normalized `before` and `after` string-keyed arrays from a raw `{before, after}` diff payload.
     *
     * @return array{before: array<string, mixed>|null, after: array<string, mixed>|null}
     */
    public static function extractObjectDiffArrays(mixed $rawDiff): array
    {
        if (!is_array($rawDiff)) {
            return ['before' => null, 'after' => null];
        }

        $before = is_array($rawDiff['before'] ?? null)
            ? self::normalizeStringKeyedArray($rawDiff['before'])
            : null;
        $after = is_array($rawDiff['after'] ?? null)
            ? self::normalizeStringKeyedArray($rawDiff['after'])
            : null;

        return [
            'before' => $before,
            'after' => $after,
        ];
    }

    /**
     * Coerces arbitrary array keys to strings for strict PHPStan/JSON object map typing.
     *
     * @param array<array-key, mixed> $input
     *
     * @return array<string, mixed>
     */
    public static function normalizeStringKeyedArray(array $input): array
    {
        $normalized = [];
        foreach ($input as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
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
