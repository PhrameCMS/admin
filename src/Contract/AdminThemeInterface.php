<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Theme\Contract\ThemeInterface;

/**
 * Marker theme contract for Admin UI themes discovered via the `phrame.admin_theme` service tag.
 */
interface AdminThemeInterface extends ThemeInterface
{
    public const string SERVICE_TAG = 'phrame.admin_theme';
}
