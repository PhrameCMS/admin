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

    public function __construct(
        private AdminThemeRegistry $themeRegistry,
        private ?ConfigStorageInterface $configStorage = null,
        string $defaultTheme = DefaultAdminTheme::ID,
        string $defaultBrandName = AdminResponder::DEFAULT_BRAND_NAME,
    ) {
        $trimmedTheme = trim($defaultTheme);
        $this->defaultTheme = $trimmedTheme !== '' ? $trimmedTheme : DefaultAdminTheme::ID;

        $trimmedBrand = trim($defaultBrandName);
        $this->defaultBrandName = $trimmedBrand !== '' ? $trimmedBrand : AdminResponder::DEFAULT_BRAND_NAME;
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

        return new AdminSettings(
            theme: $theme,
            brandName: $brandName,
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

    private function fallbackSettings(): AdminSettings
    {
        return new AdminSettings(
            theme: $this->defaultTheme,
            brandName: $this->defaultBrandName,
        );
    }
}
