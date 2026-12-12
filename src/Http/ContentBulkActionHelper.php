<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Http;

use PhrameCms\Admin\View\AdminPresenter;
use PhrameCms\Entity\Workflow\WorkflowState;

/**
 * Pure helper for parsing and summarizing bulk content list actions (`delete` / `transition:<state>`).
 */
final readonly class ContentBulkActionHelper
{
    private function __construct() {}

    /**
     * @return array{type: 'delete'}|array{type: 'transition', state: WorkflowState}|null
     */
    public static function parseBulkAction(mixed $rawAction): ?array
    {
        if (!is_string($rawAction)) {
            return null;
        }

        $action = trim($rawAction);
        if ($action === 'delete') {
            return ['type' => 'delete'];
        }

        if (str_starts_with($action, 'transition:')) {
            $targetState = WorkflowState::tryFrom(substr($action, strlen('transition:')));
            if ($targetState !== null) {
                return ['type' => 'transition', 'state' => $targetState];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function extractBulkIds(mixed $rawIds): array
    {
        if (!is_array($rawIds)) {
            return [];
        }

        $ids = [];
        foreach ($rawIds as $rawId) {
            if (!is_string($rawId)) {
                continue;
            }

            $trimmed = trim($rawId);
            if ($trimmed !== '' && !in_array($trimmed, $ids, true)) {
                $ids[] = $trimmed;
            }
        }

        return $ids;
    }

    /**
     * @param array<array-key, mixed> $form
     *
     * @return array<string, mixed>
     */
    public static function extractBulkReturnQuery(array $form): array
    {
        $query = [];

        if (is_string($form['return_state'] ?? null) && trim($form['return_state']) !== '') {
            $query['state'] = trim($form['return_state']);
        }

        if (is_string($form['return_q'] ?? null) && trim($form['return_q']) !== '') {
            $query['q'] = trim($form['return_q']);
        }

        if (is_array($form['return_filter'] ?? null)) {
            $query['filter'] = $form['return_filter'];
        }

        if (isset($form['return_limit'])) {
            $query['limit'] = $form['return_limit'];
        }

        if (isset($form['return_offset'])) {
            $query['offset'] = $form['return_offset'];
        }

        if (is_string($form['return_sort'] ?? null) && trim($form['return_sort']) !== '') {
            $query['sort'] = trim($form['return_sort']);
        }

        if (is_string($form['return_dir'] ?? null) && trim($form['return_dir']) !== '') {
            $query['dir'] = trim($form['return_dir']);
        }

        return $query;
    }

    /**
     * @param array{type: 'delete'}|array{type: 'transition', state: WorkflowState} $action
     */
    public static function formatBulkSummary(array $action, int $succeededCount, int $skippedCount): ?string
    {
        if ($action['type'] === 'delete') {
            return $succeededCount > 0
                ? sprintf('Deleted %d item(s) permanently.', $succeededCount)
                : null;
        }

        $stateLabel = AdminPresenter::workflowStateLabel($action['state']->value);
        if ($succeededCount > 0 && $skippedCount > 0) {
            return sprintf(
                'Transitioned %d item(s) to %s (%d already in %s, skipped).',
                $succeededCount,
                $stateLabel,
                $skippedCount,
                $stateLabel,
            );
        }

        if ($succeededCount > 0) {
            return sprintf('Transitioned %d item(s) to %s.', $succeededCount, $stateLabel);
        }

        if ($skippedCount > 0) {
            return sprintf('All %d selected item(s) were already in %s (0 changed).', $skippedCount, $stateLabel);
        }

        return null;
    }
}
