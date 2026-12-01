<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Catalog;

use SX\ServiceEngine\Core\Module;
use WC_Product;

final class ProductSettings implements Module
{
    public function register(): void
    {
        add_action('woocommerce_product_options_general_product_data', [$this, 'render']);
        add_action('woocommerce_admin_process_product_object', [$this, 'save']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('sx-service-engine mark-services', new ConfigureServicesCommand(), [
                'synopsis' => '<product-id>... [--apply]',
            ]);
        }
    }

    public function render(): void
    {
        echo '<div class="options_group show_if_simple show_if_variable">';
        woocommerce_wp_checkbox([
            'id' => ServiceProduct::SERVICE_META,
            'label' => __('Услуга SX', 'sx-service-engine'),
        ]);
        woocommerce_wp_select([
            'id' => ServiceProduct::PRICE_META,
            'label' => __('Формат показа цены', 'sx-service-engine'),
            'options' => [
                'fixed' => __('Фиксированная', 'sx-service-engine'),
                'from' => __('От указанной суммы', 'sx-service-engine'),
                'request' => __('По запросу', 'sx-service-engine'),
                'monthly' => __('Ежемесячная стоимость от', 'sx-service-engine'),
            ],
        ]);
        woocommerce_wp_select([
            'id' => ServiceProduct::PURCHASE_META,
            'label' => __('Сценарий оформления', 'sx-service-engine'),
            'options' => [
                'purchase' => __('Стандартная покупка', 'sx-service-engine'),
                'quote' => __('Запрос стоимости', 'sx-service-engine'),
            ],
        ]);
        echo '</div>';
    }

    public function save(WC_Product $product): void
    {
        // WooCommerce verifies the product form nonce before invoking this hook.
        if (!current_user_can('edit_post', $product->get_id())) {
            return;
        }

        $price = $this->postedMode(ServiceProduct::PRICE_META, ServiceProduct::PRICE_MODES);
        $purchase = $this->postedMode(ServiceProduct::PURCHASE_META, ServiceProduct::PURCHASE_MODES);

        // These selects identify our form and prevent unrelated saves from clearing settings.
        if ($price === null || $purchase === null) {
            return;
        }

        $service = $_POST[ServiceProduct::SERVICE_META] ?? '';
        $enabled = $service === 'yes' && ServiceProduct::supportsServiceSettings($product);

        $product->update_meta_data(ServiceProduct::SERVICE_META, $enabled ? 'yes' : 'no');
        $product->update_meta_data(ServiceProduct::PRICE_META, $price);
        $product->update_meta_data(ServiceProduct::PURCHASE_META, $purchase);
    }

    /** @param list<string> $allowed */
    private function postedMode(string $key, array $allowed): ?string
    {
        $value = $_POST[$key] ?? null;
        $value = is_string($value) ? wp_unslash($value) : null;

        return in_array($value, $allowed, true) ? $value : null;
    }
}
