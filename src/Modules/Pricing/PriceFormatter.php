<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Pricing;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Catalog\ServiceProduct;
use WC_Product;

final class PriceFormatter implements Module
{
    public function register(): void
    {
        add_filter('woocommerce_get_price_html', [self::class, 'format'], 20, 2);
    }

    public static function format(string $html, WC_Product $product): string
    {
        if (!ServiceProduct::isService($product)) {
            return $html;
        }

        $mode = ServiceProduct::priceMode($product);

        if ($mode === 'request') {
            return esc_html__('Цена по запросу', 'sx-service-engine');
        }

        if ($mode === 'monthly' && $html !== '') {
            /* translators: %s: WooCommerce price HTML. */
            return sprintf(esc_html__('%s / мес.', 'sx-service-engine'), $html);
        }

        if ($mode !== 'from') {
            return $html;
        }

        $amount = $product->is_type('variable')
            ? $product->get_variation_price('min', true)
            : $product->get_price();

        if ($amount === '') {
            return $html;
        }

        $amount = $product->is_type('variable')
            ? (float) $amount
            : wc_get_price_to_display($product, ['price' => $amount]);

        /* translators: %s: lowest WooCommerce price. */
        return sprintf(esc_html__('от %s', 'sx-service-engine'), wc_price($amount)) . $product->get_price_suffix();
    }
}
