<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Catalog;

use WC_Product;

final class ServiceProduct
{
    public const SERVICE_META = '_sx_is_service';
    public const PRICE_META = '_sx_price_mode';
    public const PURCHASE_META = '_sx_purchase_mode';
    public const PRICE_MODES = ['from', 'fixed', 'request', 'monthly'];
    public const PURCHASE_MODES = ['quote', 'purchase'];

    public static function isService(WC_Product $product): bool
    {
        $product = self::settingsProduct($product);

        return self::supportsServiceSettings($product) && $product->get_meta(self::SERVICE_META) === 'yes';
    }

    public static function priceMode(WC_Product $product): string
    {
        $mode = self::settingsProduct($product)->get_meta(self::PRICE_META);

        return in_array($mode, self::PRICE_MODES, true) ? $mode : 'fixed';
    }

    public static function isQuote(WC_Product $product): bool
    {
        $product = self::settingsProduct($product);

        return self::isService($product) && $product->get_meta(self::PURCHASE_META) === 'quote';
    }

    public static function supportsServiceSettings(WC_Product $product): bool
    {
        return $product->is_type(['simple', 'variable']);
    }

    private static function settingsProduct(WC_Product $product): WC_Product
    {
        if ($product->is_type('variation') && $product->get_parent_id()) {
            return wc_get_product($product->get_parent_id()) ?: $product;
        }

        return $product;
    }
}
