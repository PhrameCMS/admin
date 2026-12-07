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
     * Builds sorted, permission-filtered navigation groups (including nested children,
     * icons, badges, and external indicators) for the authenticated actor.
     *
     * @return list<array{
     *     group: string,
     *     label: string,
     *     items: list<array{
     *         id: string,
     *         label: string,
     *         path: string,
     *         icon: ?string,
     *         badge: ?string,
     *         external: bool,
     *         active: bool,
     *         has_active_child: bool,
     *         children: list<array<string, mixed>>,
     *     }>,
     * }>
     */
    public function buildForActor(ActorInterface $actor, string $currentPath): array
    {
        $normalizedCurrent = self::normalizePath($currentPath);

        /** @var array<string, list<AdminMenuItem>> $grouped */
        $grouped = [];

        foreach ($this->providers as $provider) {
            $providerItems = $provider instanceof CoreAdminMenuProvider
                ? $provider->itemsForActor($actor)
                : $provider->items();

            foreach ($providerItems as $item) {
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
            $items = self::sortItems($grouped[$groupName]);
            $renderedItems = [];

            foreach ($items as $item) {
                $renderedItems[] = $this->renderItem($actor, $item, $normalizedCurrent);
            }

            $result[] = [
                'group' => $groupName,
                'label' => self::groupLabel($groupName),
                'items' => $renderedItems,
            ];
        }

        return $result;
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     path: string,
     *     icon: ?string,
     *     badge: ?string,
     *     external: bool,
     *     active: bool,
     *     has_active_child: bool,
     *     children: list<array<string, mixed>>,
     * }
     */
    private function renderItem(ActorInterface $actor, AdminMenuItem $item, string $normalizedCurrent): array
    {
        $permittedChildren = [];
        foreach ($item->children as $child) {
            if ($this->isPermitted($actor, $child)) {
                $permittedChildren[] = $child;
            }
        }
        $sortedChildren = self::sortItems($permittedChildren);

        $renderedChildren = [];
        foreach ($sortedChildren as $child) {
            $renderedChildren[] = $this->renderItem($actor, $child, $normalizedCurrent);
        }

        // If multiple sibling children match the current path (e.g. "/admin/content" and
        // "/admin/content/content/article"), keep only the most specific matching sibling(s) active.
        $renderedChildren = self::refineSiblingActiveStates($renderedChildren);

        $hasActiveChild = false;
        foreach ($renderedChildren as $renderedChild) {
            if ($renderedChild['active'] || $renderedChild['has_active_child']) {
                $hasActiveChild = true;
                break;
            }
        }

        $active = !$item->external
            && self::isActivePath($normalizedCurrent, self::normalizePath($item->path));

        return [
            'id' => $item->id,
            'label' => $item->label,
            'path' => $item->path,
            'icon' => $item->icon,
            'badge' => $item->badge,
            'external' => $item->external,
            'active' => $active,
            'has_active_child' => $hasActiveChild,
            'children' => $renderedChildren,
        ];
    }

    /**
     * @param list<AdminMenuItem> $items
     *
     * @return list<AdminMenuItem>
     */
    private static function sortItems(array $items): array
    {
        usort(
            $items,
            static fn(AdminMenuItem $a, AdminMenuItem $b): int => ($a->weight <=> $b->weight)
                ?: strcmp($a->label, $b->label)
                ?: strcmp($a->id, $b->id),
        );

        return $items;
    }

    /**
     * @param list<array{
     *     id: string,
     *     label: string,
     *     path: string,
     *     icon: ?string,
     *     badge: ?string,
     *     external: bool,
     *     active: bool,
     *     has_active_child: bool,
     *     children: list<array<string, mixed>>,
     * }> $siblings
     *
     * @return list<array{
     *     id: string,
     *     label: string,
     *     path: string,
     *     icon: ?string,
     *     badge: ?string,
     *     external: bool,
     *     active: bool,
     *     has_active_child: bool,
     *     children: list<array<string, mixed>>,
     * }>
     */
    private static function refineSiblingActiveStates(array $siblings): array
    {
        $maxMatchLength = -1;
        foreach ($siblings as $sibling) {
            if (!$sibling['active']) {
                continue;
            }

            $length = strlen(self::normalizePath($sibling['path']));
            if ($length > $maxMatchLength) {
                $maxMatchLength = $length;
            }
        }

        if ($maxMatchLength < 0) {
            return $siblings;
        }

        foreach ($siblings as $index => $sibling) {
            if ($sibling['active'] && strlen(self::normalizePath($sibling['path'])) < $maxMatchLength) {
                $siblings[$index]['active'] = false;
            }
        }

        return $siblings;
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
