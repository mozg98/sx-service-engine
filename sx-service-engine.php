<?php
/**
 * Plugin Name: SX Service Engine
 * Description: Modular foundation for the SX Agency service catalog.
 * Version: 0.1.0
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Author: SX Agency
 * Text Domain: sx-service-engine
 */

declare(strict_types=1);

use SX\ServiceEngine\Core\Bootstrap;
use SX\ServiceEngine\Core\Requirements;

if (!defined('ABSPATH') || PHP_VERSION_ID < 80200) {
    return;
}

require __DIR__ . '/src/autoload.php';

register_activation_hook(__FILE__, [Requirements::class, 'validateActivation']);

add_action('plugins_loaded', [new Bootstrap([]), 'boot'], 20);
