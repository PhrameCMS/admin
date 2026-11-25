<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Theme;

use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Exception\AdminException;

final readonly class AdminThemeRegistry
{
    public const string ID_PATTERN = '/^[a-z][a-z0-9_]*$/D';

    /** @var array<string, AdminThemeInterface> */
    private array $themes;

    /**
     * @param iterable<AdminThemeInterface> $themes
     *
     * @throws AdminException
     */
    public function __construct(iterable $themes = [])
    {
        $registered = [];

        foreach ($themes as $theme) {
            $id = $theme->id();

            if (preg_match(self::ID_PATTERN, $id) !== 1) {
                throw new AdminException(sprintf(
                    'Invalid admin theme ID "%s": must match %s.',
                    $id,
                    self::ID_PATTERN,
                ));
            }

            if (array_key_exists($id, $registered)) {
                throw new AdminException(sprintf(
                    'Duplicate admin theme ID "%s".',
                    $id,
                ));
            }

            $registered[$id] = $theme;
        }

        if (!array_key_exists(DefaultAdminTheme::ID, $registered)) {
            $registered = [DefaultAdminTheme::ID => new DefaultAdminTheme()] + $registered;
        }

        $this->themes = $registered;
    }

    /**
     * @return list<AdminThemeInterface>
     */
    public function all(): array
    {
        return array_values($this->themes);
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->themes);
    }

    /**
     * @throws AdminException
     */
    public function get(string $id): AdminThemeInterface
    {
        if (!array_key_exists($id, $this->themes)) {
            throw new AdminException(sprintf('Unknown admin theme "%s".', $id));
        }

        return $this->themes[$id];
    }

    public function resolve(string $id): AdminThemeInterface
    {
        return $this->themes[$id] ?? $this->themes[DefaultAdminTheme::ID];
    }
}
