<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Navigation;

use PhrameCms\Admin\Contract\AdminMenuProviderInterface;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;

final readonly class AdminMenuBuilder
{
    /** @var array<string, int> */
    private const array GROUP_ORDER = [
        'overview' => 0,
        'content' => 1,
        'structure' => 2,
        'system' => 3,
    ];

    /** @var array<string, string> */
    private const array GROUP_LABELS = [
        'overview' => 'Overview',
        'content' => 'Content',
        'structure' => 'Structure',
        'system' => 'System',
    ];

    /** @var list<AdminMenuProviderInterface> */
    private array $providers;

    /**
     * @param iterable<AdminMenuProviderInterface> $providers
     */
    public function __construct(
        iterable $providers,
        private PolicyEnforcerInterface $policyEnforcer,
    ) {
        $list = [];
        foreach ($providers as $provider) {
            $list[] = $provider;
        }

        $this->providers = $list;
    }

    /**
     * Builds sorted, permission-filtered navigation groups for the authenticated actor.
     *
     * @return list<array{
     *     group: string,
     *     label: string,
     *     items: list<array{
     *         id: string,
     *         label: string,
     *         path: string,
     *         active: bool,
     *     }>,
     * }>
     */
    public function buildForActor(ActorInterface $actor, string $currentPath): array
    {
        $normalizedCurrent = self::normalizePath($currentPath);

        /** @var array<string, list<AdminMenuItem>> $grouped */
        $grouped = [];

        foreach ($this->providers as $provider) {
            foreach ($provider->items() as $item) {
                if (!$this->isPermitted($actor, $item)) {
                    continue;
                }

                $grouped[$item->group][] = $item;
            }
        }

        $groupNames = array_keys($grouped);
        usort(
            $groupNames,
            static function (string $a, string $b): int {
                $orderA = self::GROUP_ORDER[$a] ?? PHP_INT_MAX;
                $orderB = self::GROUP_ORDER[$b] ?? PHP_INT_MAX;

                return ($orderA <=> $orderB) ?: strcmp($a, $b);
            },
        );

        $result = [];
        foreach ($groupNames as $groupName) {
            $items = $grouped[$groupName];
            usort(
                $items,
                static fn(AdminMenuItem $a, AdminMenuItem $b): int => ($a->weight <=> $b->weight)
                    ?: strcmp($a->label, $b->label)
                    ?: strcmp($a->id, $b->id),
            );

            $renderedItems = [];
            foreach ($items as $item) {
                $renderedItems[] = [
                    'id' => $item->id,
                    'label' => $item->label,
                    'path' => $item->path,
                    'active' => self::isActivePath($normalizedCurrent, self::normalizePath($item->path)),
                ];
            }

            $result[] = [
                'group' => $groupName,
                'label' => self::groupLabel($groupName),
                'items' => $renderedItems,
            ];
        }

        return $result;
    }

    private function isPermitted(ActorInterface $actor, AdminMenuItem $item): bool
    {
        if ($item->requiredPermission === null) {
            return true;
        }

        try {
            $this->policyEnforcer->assertAllowed(
                actor: $actor,
                operation: 'admin.menu.' . $item->id,
                requiredPermissions: [$item->requiredPermission],
            );

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    private static function groupLabel(string $group): string
    {
        if (array_key_exists($group, self::GROUP_LABELS)) {
            return self::GROUP_LABELS[$group];
        }

        return ucwords(str_replace(['_', '-'], ' ', $group));
    }

    private static function normalizePath(string $path): string
    {
        $trimmed = trim($path, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed;
    }

    private static function isActivePath(string $currentPath, string $itemPath): bool
    {
        if ($itemPath === '/admin') {
            return $currentPath === '/admin';
        }

        return $currentPath === $itemPath || str_starts_with($currentPath, $itemPath . '/');
    }
}
