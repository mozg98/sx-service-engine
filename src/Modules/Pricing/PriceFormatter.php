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

            $activePrices = self::variationAmounts($prices['price'], 'get_price', $context);
            $regularPrices = $fixed && $product->is_on_sale()
                ? self::variationAmounts($prices['regular_price'], 'get_regular_price', $context)
                : [];

            $minimum = reset($activePrices);
            $maximum = end($activePrices);

            $price = self::money($minimum);
            if ($fixed && (float) $minimum !== (float) $maximum) {
                $price = wc_format_price_range($price, self::money($maximum));
            } elseif ($regularPrices !== [] && reset($regularPrices) === end($regularPrices)) {
                $price = wc_format_sale_price(self::money(reset($regularPrices)), $price);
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

    private static function variationAmounts(array $prices, string $getter, string $context): array
    {
        if (get_woocommerce_currency() !== 'RUB') {
            return $prices;
        }

        foreach ($prices as $id => $rounded) {
            $variation = wc_get_product($id);
            if (!$variation) {
                continue;
            }

            $raw = $variation->$getter();
            if ($raw === '') {
                continue;
            }

            $amount = self::displayAmount($variation, $raw, $context);
            // WooCommerce rounds variation arrays to store precision before display.
            // Keep a third-party variation price if it differs from the native value.
            if (wc_format_decimal((float) $amount, wc_get_price_decimals()) === (string) $rounded) {
                $prices[$id] = $amount;
            }
        }

        asort($prices, SORT_NUMERIC);

        return $prices;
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
            'price_format' => '%2$s&nbsp;%1$s',
            'thousand_separator' => "\u{00A0}",
            'decimal_separator' => ',',
            'decimals' => $decimals,
        ]);
    }
}
