<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Theme;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Contract\AdminThemeInterface;
use PhrameCms\Admin\Http\AdminResponder;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use Throwable;

final readonly class AdminSettingsResolver
{
    private string $defaultTheme;
    private string $defaultBrandName;
    private string $defaultColorScheme;
    private string $defaultAccent;

    public function __construct(
        private AdminThemeRegistry $themeRegistry,
        private ?ConfigStorageInterface $configStorage = null,
        string $defaultTheme = DefaultAdminTheme::ID,
        string $defaultBrandName = AdminResponder::DEFAULT_BRAND_NAME,
        string $defaultColorScheme = AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        string $defaultAccent = AdminSettingsSchemaProvider::DEFAULT_ACCENT,
    ) {
        $trimmedTheme = trim($defaultTheme);
        $this->defaultTheme = $trimmedTheme !== '' ? $trimmedTheme : DefaultAdminTheme::ID;

        $trimmedBrand = trim($defaultBrandName);
        $this->defaultBrandName = $trimmedBrand !== '' ? $trimmedBrand : AdminResponder::DEFAULT_BRAND_NAME;

        $this->defaultColorScheme = self::normalizeEnumValue(
            $defaultColorScheme,
            AdminSettingsSchemaProvider::COLOR_SCHEMES,
            AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        );
        $this->defaultAccent = self::normalizeEnumValue(
            $defaultAccent,
            AdminSettingsSchemaProvider::ACCENTS,
            AdminSettingsSchemaProvider::DEFAULT_ACCENT,
        );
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

        $colorScheme = self::normalizeEnumValue(
            $stored['color_scheme'] ?? null,
            AdminSettingsSchemaProvider::COLOR_SCHEMES,
            $this->defaultColorScheme,
        );

        $accent = self::normalizeEnumValue(
            $stored['accent'] ?? null,
            AdminSettingsSchemaProvider::ACCENTS,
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
        return $this->themeRegistry->resolve($settings->theme);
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

    /**
     * @param list<string> $allowed
     */
    private static function normalizeEnumValue(mixed $value, array $allowed, string $fallback): string
    {
        if (!is_string($value)) {
            return $fallback;
        }

        $trimmed = trim($value);

        return in_array($trimmed, $allowed, true) ? $trimmed : $fallback;
    }
}
