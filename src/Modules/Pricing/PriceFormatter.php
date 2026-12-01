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

    public static function format(string $html, WC_Product $product, string $context = 'shop'): string
    {
        if (!ServiceProduct::isService($product)) {
            return $html;
        }

        $mode = ServiceProduct::priceMode($product);
        if ($mode === 'request') {
            return esc_html__('Цена по запросу', 'sx-service-engine');
        }

        if ($mode === 'fixed' && get_woocommerce_currency() !== 'RUB') {
            return $html;
        }

        $price = self::productPrice($product, $mode === 'fixed', $context);
        if ($price === '') {
            return $html;
        }

        return match ($mode) {
            /* translators: %s: displayed minimum price. */
            'from' => sprintf(esc_html__('от %s', 'sx-service-engine'), $price),
            /* translators: %s: displayed minimum monthly price. */
            'monthly' => sprintf(esc_html__('от %s / мес.', 'sx-service-engine'), $price),
            default => $price,
        };
    }

    private static function productPrice(WC_Product $product, bool $fixed, string $context): string
    {
        if ($product->is_type('variable')) {
            $prices = $product->get_variation_prices(true);
            if ($prices['price'] === []) {
                return '';
            }

            $minimum = reset($prices['price']);
            $maximum = end($prices['price']);
            $regular = reset($prices['regular_price']);

            $price = self::money($minimum);
            if ($fixed && (float) $minimum !== (float) $maximum) {
                $price = wc_format_price_range($price, self::money($maximum));
            } elseif ($fixed && $product->is_on_sale() && $regular === end($prices['regular_price'])) {
                $price = wc_format_sale_price(self::money($regular), $price);
            }

            return $price . $product->get_price_suffix();
        }

        $raw = $product->get_price();
        if ($raw === '') {
            return '';
        }

        $price = self::money(self::displayAmount($product, $raw, $context));
        if ($fixed && $product->is_on_sale()) {
            $regular = self::displayAmount($product, $product->get_regular_price(), $context);
            $price = wc_format_sale_price(self::money($regular), $price);
        }

        return $price . $product->get_price_suffix($raw);
    }

    private static function displayAmount(WC_Product $product, string $raw, string $context): float|string
    {
        $display = wc_get_price_to_display($product, ['price' => $raw, 'display_context' => $context]);

        // Preserve the saved precision when WooCommerce did not adjust the numeric amount.
        return (float) $raw === (float) $display ? $raw : $display;
    }

    private static function money(float|string $amount): string
    {
        if (get_woocommerce_currency() !== 'RUB') {
            return wc_price($amount);
        }

        $value = is_float($amount)
            ? wc_format_decimal($amount, max(8, wc_get_rounding_precision()), true)
            : wc_format_decimal($amount, false);
        $parts = explode('.', $value, 2);
        $decimals = strlen(rtrim($parts[1] ?? '', '0'));

        return wc_price($amount, [
            'currency' => 'RUB',
            'thousand_separator' => "\u{00A0}",
            'decimal_separator' => ',',
            'decimals' => $decimals,
        ]);
    }
}
