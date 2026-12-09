<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Navigation;

use JsonSerializable;
use PhrameCms\Admin\Exception\AdminException;
use PhrameCms\Routing\Http\SafeUrlValidator;

final readonly class AdminMenuItem implements JsonSerializable
{
    public const string ICON_PATTERN = '/\A[a-z][a-z0-9_-]*\z/';

    /** @var list<AdminMenuItem> */
    public array $children;

    /**
     * @param list<AdminMenuItem> $children
     *
     * @throws AdminException
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $path,
        public string $group,
        public int $weight = 0,
        public ?string $requiredPermission = null,
        public ?string $icon = null,
        public ?string $badge = null,
        public bool $external = false,
        array $children = [],
    ) {
        if (trim($id) === '') {
            throw new AdminException('Admin menu item ID must be a non-empty string.');
        }

        if (trim($label) === '') {
            throw new AdminException('Admin menu item label must be a non-empty string.');
        }

        if ($external) {
            if (!SafeUrlValidator::isSafeUrl($path)) {
                throw new AdminException('External admin menu item path must be a safe relative "/" path or http(s):// URL with no control characters.');
            }
        } elseif (!SafeUrlValidator::isSafeRelativePath($path)) {
            throw new AdminException('Admin menu item path must start with "/" and contain no control characters.');
        }

        if (trim($group) === '') {
            throw new AdminException('Admin menu item group must be a non-empty string.');
        }

        if ($requiredPermission !== null && trim($requiredPermission) === '') {
            throw new AdminException('Admin menu item required permission must be a non-empty string or null.');
        }

        if ($icon !== null && preg_match(self::ICON_PATTERN, $icon) !== 1) {
            throw new AdminException('Admin menu item icon must match ^[a-z][a-z0-9_-]*$ or be null.');
        }

        if ($badge !== null && (trim($badge) === '' || preg_match('/[\x00-\x1F\x7F]/', $badge) === 1)) {
            throw new AdminException('Admin menu item badge must be a non-empty string with no control characters, or null.');
        }

        $normalizedChildren = [];
        foreach ($children as $child) {
            if (!$child instanceof self) {
                throw new AdminException(sprintf(
                    'Admin menu item children must be instances of %s, got %s.',
                    self::class,
                    get_debug_type($child),
                ));
            }

            $normalizedChildren[] = $child;
        }

        $this->children = $normalizedChildren;
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     path: string,
     *     group: string,
     *     weight: int,
     *     requiredPermission: ?string,
     *     icon: ?string,
     *     badge: ?string,
     *     external: bool,
     *     children: list<array<string, mixed>>,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'path' => $this->path,
            'group' => $this->group,
            'weight' => $this->weight,
            'requiredPermission' => $this->requiredPermission,
            'icon' => $this->icon,
            'badge' => $this->badge,
            'external' => $this->external,
            'children' => array_map(
                static fn(self $child): array => $child->toArray(),
                $this->children,
            ),
        ];
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     path: string,
     *     group: string,
     *     weight: int,
     *     requiredPermission: ?string,
     *     icon: ?string,
     *     badge: ?string,
     *     external: bool,
     *     children: list<array<string, mixed>>,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
