<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Checkout;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Cart\CartService;
use WC_Order;

final class CheckoutOrderData implements Module
{
    public const DATE_META = '_sx_callback_date';
    private const LEGACY_DATE_KEYS = ['billing_date', '_billing_date'];
    public const TASK_META = '_sx_task_description';

    public function register(): void
    {
        add_action('woocommerce_checkout_create_order', [$this, 'save'], 20, 2);
        add_action('woocommerce_admin_order_data_after_billing_address', [$this, 'showOnOrder']);
    }

    public function save(WC_Order $order, array $data): void
    {
        if (CartService::mode() !== CartService::QUOTE) {
            return;
        }

        $this->saveField($order, self::DATE_META, $data[CheckoutFields::CALLBACK_DATE] ?? '');
        $this->saveField($order, self::TASK_META, $data[CheckoutFields::TASK_DESCRIPTION] ?? '');
    }

    public function showOnOrder(WC_Order $order): void
    {
        $date = $this->callbackDate($order);
        if (is_string($date) && $date !== '') {
            printf('<p><strong>%s</strong> %s</p>', esc_html__('Дата обратного звонка', 'sx-service-engine'), esc_html($date));
        }

        $description = $order->get_meta(self::TASK_META);
        if (is_string($description) && $description !== '') {
            printf(
                '<p><strong>%s</strong><br>%s</p>',
                esc_html__('Описание задачи', 'sx-service-engine'),
                nl2br(esc_html($description))
            );
        }
    }

    private function callbackDate(WC_Order $order): string
    {
        if ($order->meta_exists(self::DATE_META)) {
            $date = $order->get_meta(self::DATE_META);

            return is_string($date) ? $date : '';
        }

        foreach (self::LEGACY_DATE_KEYS as $key) {
            $date = $order->get_meta($key);
            if (is_string($date) && trim($date) !== '') {
                return $date;
            }
        }

        return '';
    }

    private function saveField(WC_Order $order, string $key, string $value): void
    {
        if ($value === '') {
            $order->delete_meta_data($key);
        } else {
            $order->update_meta_data($key, $value);
        }
    }
}
