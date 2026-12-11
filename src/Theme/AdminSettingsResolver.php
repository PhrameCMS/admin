<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Theme;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Theme\ThemeRegistry;
use Throwable;

final readonly class AdminSettingsResolver
{
    private string $defaultTheme;
    private string $defaultBrandName;
    private string $defaultColorScheme;
    private string $defaultAccent;
    private AdminThemeInterface $fallbackTheme;

    /**
     * @param ThemeRegistry<AdminThemeInterface> $themeRegistry
     */
    public function __construct(
        private ThemeRegistry $themeRegistry,
        private ?ConfigStorageInterface $configStorage = null,
        string $defaultTheme = DefaultAdminTheme::ID,
        string $defaultBrandName = AdminResponder::DEFAULT_BRAND_NAME,
        string $defaultColorScheme = AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        string $defaultAccent = AdminSettingsSchemaProvider::DEFAULT_ACCENT,
        ?AdminThemeInterface $fallbackTheme = null,
    ) {
        $trimmedTheme = trim($defaultTheme);
        $this->defaultTheme = $trimmedTheme !== '' ? $trimmedTheme : DefaultAdminTheme::ID;

        $trimmedBrand = trim($defaultBrandName);
        $this->defaultBrandName = $trimmedBrand !== '' ? $trimmedBrand : AdminResponder::DEFAULT_BRAND_NAME;

        $this->defaultColorScheme = AdminSettingsSchemaProvider::normalizeColorScheme(
            $defaultColorScheme,
            AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        );
        $this->defaultAccent = AdminSettingsSchemaProvider::normalizeAccent(
            $defaultAccent,
            AdminSettingsSchemaProvider::DEFAULT_ACCENT,
        );
        $this->fallbackTheme = $fallbackTheme ?? new DefaultAdminTheme();
    }

    public function settings(): AdminSettings
    {
        if ($this->configStorage === null) {
            return $this->fallbackSettings();
        }

        try {
            $stored = $this->configStorage->read(AdminSettingsSchemaProvider::CONFIG_NAME);
        } catch (Throwable) {
            return $this->fallbackSettings();
        }

        if ($stored === null) {
            return $this->fallbackSettings();
        }

        $theme = is_string($stored['theme'] ?? null) && trim($stored['theme']) !== ''
            ? trim($stored['theme'])
            : $this->defaultTheme;

        $brandName = is_string($stored['brand_name'] ?? null) && trim($stored['brand_name']) !== ''
            ? trim($stored['brand_name'])
            : $this->defaultBrandName;

        $colorScheme = AdminSettingsSchemaProvider::normalizeColorScheme(
            $stored['color_scheme'] ?? null,
            $this->defaultColorScheme,
        );

        $accent = AdminSettingsSchemaProvider::normalizeAccent(
            $stored['accent'] ?? null,
            $this->defaultAccent,
        );

        return new AdminSettings(
            theme: $theme,
            brandName: $brandName,
            colorScheme: $colorScheme,
            accent: $accent,
        );
    }

    public function resolveTheme(AdminSettings $settings): AdminThemeInterface
    {
        return $this->themeRegistry->resolveOrDefault($settings->theme, $this->fallbackTheme);
    }

    public function activeTheme(): AdminThemeInterface
    {
        return $this->resolveTheme($this->settings());
    }

    public function brandName(): string
    {
        return $this->settings()->brandName;
    }

    public function colorScheme(): string
    {
        return $this->settings()->colorScheme;
    }

    public function accent(): string
    {
        return $this->settings()->accent;
    }

    private function fallbackSettings(): AdminSettings
    {
        return new AdminSettings(
            theme: $this->defaultTheme,
            brandName: $this->defaultBrandName,
            colorScheme: $this->defaultColorScheme,
            accent: $this->defaultAccent,
        );
    }
}
