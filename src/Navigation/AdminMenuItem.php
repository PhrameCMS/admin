<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Navigation;

use JsonSerializable;
use PhrameCms\Admin\Exception\AdminException;

final readonly class AdminMenuItem implements JsonSerializable
{
    /**
     * @throws AdminException
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $path,
        public string $group,
        public int $weight = 0,
        public ?string $requiredPermission = null,
    ) {
        if (trim($id) === '') {
            throw new AdminException('Admin menu item ID must be a non-empty string.');
        }

        if (trim($label) === '') {
            throw new AdminException('Admin menu item label must be a non-empty string.');
        }

        if (
            $path === ''
            || !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            throw new AdminException('Admin menu item path must start with "/" and contain no control characters.');
        }

        if (trim($group) === '') {
            throw new AdminException('Admin menu item group must be a non-empty string.');
        }

        if ($requiredPermission !== null && trim($requiredPermission) === '') {
            throw new AdminException('Admin menu item required permission must be a non-empty string or null.');
        }
    }

    /**
     * @return array{
     *     id: string,
     *     label: string,
     *     path: string,
     *     group: string,
     *     weight: int,
     *     requiredPermission: ?string,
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
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
