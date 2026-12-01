<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Core;

final class Requirements
{
    public static function hasWooCommerce(): bool
    {
        return class_exists(\WooCommerce::class, false);
    }

    public static function validateActivation(bool $networkWide): void
    {
        if (!self::hasWooCommerce()) {
            wp_die(esc_html(self::missingWooCommerceMessage()), '', ['back_link' => true]);
        }

        if ($networkWide) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';

            if (!defined('WC_PLUGIN_FILE') || !is_plugin_active_for_network(plugin_basename(WC_PLUGIN_FILE))) {
                wp_die(
                    esc_html__(
                        'Activate WooCommerce across the network before network-activating SX Service Engine.',
                        'sx-service-engine'
                    ),
                    '',
                    ['back_link' => true]
                );
            }
        }
    }

    public static function showAdminNotice(): void
    {
        if (!current_user_can('activate_plugins') && !current_user_can('manage_network_plugins')) {
            return;
        }

        printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html(self::missingWooCommerceMessage()));
    }

    private static function missingWooCommerceMessage(): string
    {
        return __('SX Service Engine requires WooCommerce to be active.', 'sx-service-engine');
    }
}
