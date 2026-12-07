<?php

declare(strict_types=1);

namespace PhrameCms\Admin\View;

use DateTimeImmutable;
use DateTimeZone;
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

    /** @var array<string, string> */
    private const array WORKFLOW_STATE_LABELS = [
        'draft' => 'Draft',
        'in_review' => 'In Review',
        'published' => 'Published',
        'archived' => 'Archived',
    ];

    /** @var array<string, string> */
    private const array WORKFLOW_TRANSITION_VERBS = [
        'published' => 'Publish',
        'in_review' => 'Submit for Review',
        'draft' => 'Move to Draft',
        'archived' => 'Archive',
    ];

    /**
     * Humanizes a workflow state machine name (e.g. `in_review` -> `In Review`).
     */
    public static function workflowStateLabel(string $state): string
    {
        $normalized = strtolower(trim($state));
        if ($normalized === '') {
            return '';
        }

        if (isset(self::WORKFLOW_STATE_LABELS[$normalized])) {
            return self::WORKFLOW_STATE_LABELS[$normalized];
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

        if (isset(self::WORKFLOW_TRANSITION_VERBS[$normalized])) {
            return self::WORKFLOW_TRANSITION_VERBS[$normalized];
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
        $trimmed = trim($value);
        if ($trimmed === '') {
            return '';
        }

        // Preserve already-humanized labels that contain spaces and uppercase letters (e.g. "Dog Breeds", "iOS App").
        if (str_contains($trimmed, ' ') && preg_match('/\p{Lu}/u', $trimmed) === 1) {
            return $trimmed;
        }

        $spaced = preg_replace('/[_-]+/', ' ', $trimmed) ?? $trimmed;

        // Split camelCase boundaries when the token contains lowercase letters.
        if (preg_match('/\p{Ll}/u', $spaced) === 1) {
            $spaced = preg_replace('/(?<=[\p{Ll}\d])(?=\p{Lu})/u', ' ', $spaced) ?? $spaced;
        }

        $parts = preg_split('/\s+/u', trim($spaced), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts) || $parts === []) {
            return $trimmed;
        }

        $words = [];
        foreach ($parts as $part) {
            $lower = mb_strtolower($part, 'UTF-8');
            $first = mb_strtoupper(mb_substr($lower, 0, 1, 'UTF-8'), 'UTF-8');
            $rest = mb_substr($lower, 1, null, 'UTF-8');
            $words[] = $first . $rest;
        }

        return implode(' ', $words);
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
