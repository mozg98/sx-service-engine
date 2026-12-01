<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Quotes;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Cart\CartService;
use WC_Order;

final class QuoteStatus implements Module
{
    public const STATUS = 'sx-quote';
    public const POST_STATUS = 'wc-sx-quote';
    public const ORDER_META = '_sx_quote';

    public function register(): void
    {
        add_action('init', [$this, 'registerStatus']);
        add_filter('wc_order_statuses', [$this, 'showInOrderStatuses']);
        add_filter('woocommerce_analytics_excluded_order_statuses', [$this, 'excludeFromAnalytics']);
        add_filter('woocommerce_order_needs_payment', [$this, 'needsPayment'], 30, 2);
        add_filter('woocommerce_valid_order_statuses_for_payment_complete', [$this, 'paymentCompleteStatuses'], 30, 2);
        add_filter('woocommerce_order_hold_stock_minutes', [$this, 'holdStockMinutes'], 20, 2);
        add_filter('woocommerce_create_order', [$this, 'separatePendingOrders']);
        add_action('woocommerce_checkout_create_order', [$this, 'markQuote'], 30);
    }

    public static function isQuote(WC_Order $order): bool
    {
        return $order->has_status(self::STATUS)
            || $order->get_meta(self::ORDER_META) === 'yes'
            || $order->get_payment_method() === QuoteGateway::ID;
    }

    public function registerStatus(): void
    {
        register_post_status(self::POST_STATUS, [
            'label' => __('Запрос стоимости', 'sx-service-engine'),
            'public' => true,
            'exclude_from_search' => true,
            'show_in_admin_all_list' => true,
            'show_in_admin_status_list' => true,
            'label_count' => _n_noop(
                'Запрос стоимости <span class="count">(%s)</span>',
                'Запросы стоимости <span class="count">(%s)</span>',
                'sx-service-engine'
            ),
        ]);
    }

    public function showInOrderStatuses(array $statuses): array
    {
        $statuses[self::POST_STATUS] = __('Запрос стоимости', 'sx-service-engine');

        return $statuses;
    }

    public function excludeFromAnalytics(array $statuses): array
    {
        // Analytics adds the wc- prefix itself before building its queries.
        if (!in_array(self::STATUS, $statuses, true)) {
            $statuses[] = self::STATUS;
        }

        return $statuses;
    }

    public function needsPayment(bool $needsPayment, WC_Order $order): bool
    {
        return $needsPayment && !self::isQuote($order);
    }

    public function paymentCompleteStatuses(array $statuses, WC_Order $order): array
    {
        return self::isQuote($order) ? [] : $statuses;
    }

    public function holdStockMinutes(int $minutes, WC_Order $order): int
    {
        return self::isQuote($order) ? 0 : $minutes;
    }

    public function separatePendingOrders(mixed $orderId): mixed
    {
        if ($orderId || !WC()->session) {
            return $orderId;
        }

        $pending = wc_get_order((int) WC()->session->get('order_awaiting_payment'));
        if (
            $pending instanceof WC_Order
            && self::isQuote($pending) !== (CartService::mode() === CartService::QUOTE)
        ) {
            WC()->session->__unset('order_awaiting_payment');
        }

        return $orderId;
    }

    public function markQuote(WC_Order $order): void
    {
        if (CartService::mode() === CartService::QUOTE) {
            $order->update_meta_data(self::ORDER_META, 'yes');
        }
    }
}
