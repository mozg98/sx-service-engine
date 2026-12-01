<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Catalog;

use WC_Product;
use WP_CLI;

final class ConfigureServicesCommand
{
    /** Preview or apply quote defaults to a reviewed list of product IDs. */
    public function __invoke(array $args, array $options): void
    {
        if (!$args) {
            WP_CLI::error('Specify WooCommerce product IDs.');
        }

        $products = [];
        foreach ($args as $argument) {
            if (!ctype_digit($argument) || (int) $argument < 1) {
                WP_CLI::error('Invalid WooCommerce product ID: ' . $argument);
            }

            $product = wc_get_product((int) $argument);
            if (!$product instanceof WC_Product || !ServiceProduct::supportsServiceSettings($product)) {
                WP_CLI::error('Expected a simple or variable WooCommerce product: ' . $argument);
            }
            if ($product->get_status() === 'trash') {
                WP_CLI::error('Product is in the trash: ' . $argument);
            }

            $products[$product->get_id()] = $product;
        }

        $apply = \WP_CLI\Utils\get_flag_value($options, 'apply', false);
        foreach ($products as $id => $product) {
            WP_CLI::log(sprintf('%d %s', $id, $product->get_name()));
            if (!$apply) {
                continue;
            }

            $product->update_meta_data(ServiceProduct::SERVICE_META, 'yes');
            $product->update_meta_data(ServiceProduct::PRICE_META, 'from');
            $product->update_meta_data(ServiceProduct::PURCHASE_META, 'quote');
            $product->save_meta_data();
        }

        WP_CLI::success(
            $apply
                ? 'Quote defaults applied to the listed products.'
                : 'Preview only. Add --apply after verifying the list.'
        );
    }
}
