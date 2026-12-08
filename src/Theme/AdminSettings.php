<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Theme;

use PhrameCms\Admin\Config\AdminSettingsSchemaProvider;
use PhrameCms\Admin\Http\AdminResponder;

final readonly class AdminSettings
{
    public function __construct(
        public string $theme = DefaultAdminTheme::ID,
        public string $brandName = AdminResponder::DEFAULT_BRAND_NAME,
        public string $colorScheme = AdminSettingsSchemaProvider::DEFAULT_COLOR_SCHEME,
        public string $accent = AdminSettingsSchemaProvider::DEFAULT_ACCENT,
    ) {}
}
