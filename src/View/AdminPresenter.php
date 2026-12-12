<?php

declare(strict_types=1);

namespace PhrameCms\Admin\View;

use DateTimeImmutable;
use DateTimeZone;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Form\EnumLabelFormatter;
use Throwable;

/**
 * Pure presentation helper for humanizing workflow states, transitions,
 * timestamps, and machine-token enum values across the Admin UI.
 *
 * Contains zero Twig coupling so it may be safely shared by controllers,
 * form/filter builders, and internal template filters.
 */
final class AdminPresenter
{
    private const string ISO_DATE_PREFIX_PATTERN = '/\A\d{4}-\d{2}-\d{2}/';

    /**
     * Humanizes a workflow state machine name (e.g. `in_review` -> `In Review`).
     */
    public static function workflowStateLabel(string $state): string
    {
        $normalized = strtolower(trim($state));
        if ($normalized === '') {
            return '';
        }

        $builtIn = WorkflowState::tryFrom($normalized);
        if ($builtIn !== null) {
            return $builtIn->label();
        }

        return self::humanizeEnumValue($state);
    }

    /**
     * Returns an explicit action verb for transitioning to the given workflow state.
     */
    public static function workflowTransitionVerb(string $targetState): string
    {
        $normalized = strtolower(trim($targetState));
        if ($normalized === '') {
            return '';
        }

        $builtIn = WorkflowState::tryFrom($normalized);
        if ($builtIn !== null) {
            return $builtIn->transitionVerb();
        }

        return 'Move to ' . self::workflowStateLabel($targetState);
    }

    /**
     * Formats an ISO-8601 UTC timestamp into a compact single-line human label
     * (e.g. `Nov 28, 2026 · 06:25`). Returns `—` for empty/null values.
     */
    public static function formatTimestamp(?string $timestamp): string
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return '—';
        }

        $trimmed = trim($timestamp);
        $parsed = self::parseUtcDateTime($trimmed);
        if ($parsed === null) {
            return $trimmed;
        }

        return $parsed->format('M j, Y · H:i');
    }

    /**
     * Formats an ISO-8601 timestamp into an explicit UTC tooltip string
     * (e.g. `2026-11-28 06:25:42 UTC`).
     */
    public static function formatTimestampTitle(?string $timestamp): string
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return '';
        }

        $trimmed = trim($timestamp);
        $parsed = self::parseUtcDateTime($trimmed);
        if ($parsed === null) {
            return $trimmed;
        }

        return $parsed->format('Y-m-d H:i:s') . ' UTC';
    }

    /**
     * Renders an HTML-escaped `<time>` element with non-wrapping class `admin-time`
     * and UTC tooltip title, or a muted em-dash placeholder for empty values.
     */
    public static function formatTimestampHtml(?string $timestamp): string
    {
        if ($timestamp === null || trim($timestamp) === '') {
            return '<span class="muted-text">—</span>';
        }

        $trimmed = trim($timestamp);
        $display = self::formatTimestamp($trimmed);
        $title = self::formatTimestampTitle($trimmed);

        return sprintf(
            '<time datetime="%s" title="%s" class="admin-time">%s</time>',
            self::escapeHtml($trimmed),
            self::escapeHtml($title),
            self::escapeHtml($display),
        );
    }

    /**
     * Humanizes a machine enum value (snake_case, kebab-case, camelCase, lowercase)
     * into a readable label while leaving already-formatted human labels untouched.
     */
    public static function humanizeEnumValue(string $value): string
    {
        return EnumLabelFormatter::humanize($value);
    }

    /**
     * Formats an actor type token (`agent`, `human`, `system`, or custom) into a consistent UI badge label.
     */
    public static function actorTypeLabel(string $actorType): string
    {
        return match ($actorType) {
            ActorType::Agent->value => 'AI Agent',
            ActorType::Human->value => 'Human',
            ActorType::System->value => 'System',
            default => ucfirst($actorType !== '' ? $actorType : 'Unknown'),
        };
    }

    /**
     * Resolves an entity's human-readable display label, preferring `displayLabel` from the
     * entity payload and falling back to common title-like field values.
     *
     * @param array<array-key, mixed> $rawEntity
     * @param array<array-key, mixed> $fields
     */
    public static function resolveEntityDisplayLabel(array $rawEntity, array $fields, string $fallback): string
    {
        $displayLabel = $rawEntity['displayLabel'] ?? null;
        if (is_string($displayLabel) && trim($displayLabel) !== '') {
            return $displayLabel;
        }

        return self::extractDisplayTitle($fields, $fallback);
    }

    /**
     * Extracts a display title from common candidate fields (`title`, `name`, `label`, `slug`).
     *
     * @param array<array-key, mixed> $fields
     */
    public static function extractDisplayTitle(array $fields, string $fallback): string
    {
        foreach (['title', 'name', 'label', 'slug'] as $candidate) {
            $value = $fields[$candidate] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return $fallback;
    }

    private static function parseUtcDateTime(string $timestamp): ?DateTimeImmutable
    {
        if (preg_match(self::ISO_DATE_PREFIX_PATTERN, $timestamp) !== 1) {
            return null;
        }

        try {
            $utc = new DateTimeZone('UTC');

            return (new DateTimeImmutable($timestamp, $utc))->setTimezone($utc);
        } catch (Throwable) {
            return null;
        }
    }

    private static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
