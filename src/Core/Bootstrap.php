<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Core;

final class Bootstrap
{
    /** @param list<Module> $modules */
    public function __construct(private readonly array $modules)
    {
    }

    public function boot(): void
    {
        if (!Requirements::hasWooCommerce()) {
            add_action('admin_notices', [Requirements::class, 'showAdminNotice']);
            add_action('network_admin_notices', [Requirements::class, 'showAdminNotice']);

            return;
        }

        foreach ($this->modules as $module) {
            $module->register();
        }
    }
}
