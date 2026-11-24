<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Contract;

use PhrameCms\Admin\Navigation\AdminMenuItem;

interface AdminMenuProviderInterface
{
    public const string SERVICE_TAG = 'phrame.admin_menu';

    /**
     * @return list<AdminMenuItem>
     */
    public function items(): array;
}
