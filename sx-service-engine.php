<?php
/**
 * Plugin Name: SX Service Engine
 * Description: Service catalog and quote checkout for WooCommerce.
 * Version: 1.0.1
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Requires Plugins: woocommerce
 * Author: SX Agency
 * Text Domain: sx-service-engine
 */

declare(strict_types=1);

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use SX\ServiceEngine\Core\Bootstrap;
use SX\ServiceEngine\Core\Requirements;
use SX\ServiceEngine\Modules\Cart\CartService;
use SX\ServiceEngine\Modules\Catalog\ProductSettings;
use SX\ServiceEngine\Modules\Checkout\CheckoutFields;
use SX\ServiceEngine\Modules\Checkout\CheckoutOrderData;
use SX\ServiceEngine\Modules\Checkout\CheckoutValidator;
use SX\ServiceEngine\Modules\Pricing\PriceFormatter;
use SX\ServiceEngine\Modules\Quotes\QuoteFlow;
use SX\ServiceEngine\Modules\Quotes\QuoteNotifications;
use SX\ServiceEngine\Modules\Quotes\QuoteStatus;
use SX\ServiceEngine\Modules\Security\Antispam;

if (!defined('ABSPATH') || PHP_VERSION_ID < 80200) {
    return;
}

require __DIR__ . '/src/autoload.php';

register_activation_hook(__FILE__, [Requirements::class, 'validateActivation']);

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(FeaturesUtil::class)) {
        FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, false);
    }
});

add_action('plugins_loaded', [new Bootstrap([
    new ProductSettings(),
    new PriceFormatter(),
    new CartService(),
    new CheckoutFields(),
    new CheckoutValidator(),
    new CheckoutOrderData(),
    new QuoteStatus(),
    new QuoteFlow(),
    new QuoteNotifications(),
    new Antispam(),
]), 'boot'], 20);
