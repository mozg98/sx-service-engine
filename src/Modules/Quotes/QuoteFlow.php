<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Quotes;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;
use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Cart\CartService;
use SX\ServiceEngine\Modules\Catalog\ServiceProduct;
use SX\ServiceEngine\Modules\Pricing\PriceFormatter;
use WC_Order;
use WC_Product;
use WP_Error;

final class QuoteFlow implements Module
{
    public function register(): void
    {
        add_filter('woocommerce_payment_gateways', [$this, 'registerGateway']);
        add_filter('woocommerce_available_payment_gateways', [$this, 'availableGateways'], 40);
        add_filter('woocommerce_coupons_enabled', [$this, 'couponsEnabled']);
        add_filter('woocommerce_coupon_is_valid', [$this, 'couponsEnabled']);
        add_filter('woocommerce_cart_needs_payment', [$this, 'requiresGatewayStep'], 20);
        add_filter('woocommerce_order_button_text', [$this, 'checkoutButton']);
        add_filter('woocommerce_thankyou_order_received_text', [$this, 'receivedMessage'], 10, 2);
        add_filter('woocommerce_cart_item_price', [$this, 'quoteLinePrice'], 20, 2);
        add_filter('woocommerce_cart_item_subtotal', [$this, 'quoteLinePrice'], 20, 2);
        add_filter('woocommerce_cart_subtotal', [$this, 'quoteTotal']);
        add_filter('woocommerce_cart_totals_order_total_html', [$this, 'quoteTotal']);
        add_action('woocommerce_after_checkout_validation', [$this, 'validateGateway'], 30, 2);
        add_action('woocommerce_store_api_checkout_update_order_meta', [$this, 'blockStoreApiQuote']);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [$this, 'blockStoreApiQuote']);
    }

    public function registerGateway(array $gateways): array
    {
        $gateways[] = QuoteGateway::class;

        return $gateways;
    }

    public function availableGateways(array $gateways): array
    {
        $mode = CartService::mode();
        if ($mode === CartService::QUOTE && !is_wc_endpoint_url('order-pay')) {
            return array_intersect_key($gateways, [QuoteGateway::ID => true]);
        }

        unset($gateways[QuoteGateway::ID]);

        return $gateways;
    }

    public function couponsEnabled(bool $enabled): bool
    {
        if (!did_action('wp_loaded') || (is_admin() && !wp_doing_ajax())) {
            return $enabled;
        }

        return $enabled && CartService::mode() !== CartService::QUOTE;
    }

    public function requiresGatewayStep(bool $needsPayment): bool
    {
        // A zero-value request must reach the quote gateway instead of WooCommerce's
        // automatic payment completion path for free orders.
        return $needsPayment || CartService::mode() === CartService::QUOTE;
    }

    public function checkoutButton(string $text): string
    {
        return CartService::mode() === CartService::QUOTE
            ? __('Отправить запрос стоимости', 'sx-service-engine')
            : $text;
    }

    public function receivedMessage(string $text, mixed $order): string
    {
        return $order instanceof WC_Order && $order->has_status(QuoteStatus::STATUS)
            ? __('Запрос стоимости принят. Мы свяжемся с вами для согласования условий.', 'sx-service-engine')
            : $text;
    }

    public function quoteLinePrice(string $html, array $item): string
    {
        $product = $item['data'] ?? null;
        if ($product instanceof WC_Product && ServiceProduct::isQuote($product)) {
            return PriceFormatter::format($html, $product, 'cart');
        }

        return $html;
    }

    public function quoteTotal(string $html): string
    {
        return CartService::mode() === CartService::QUOTE
            ? esc_html__('По согласованию', 'sx-service-engine')
            : $html;
    }

    public function validateGateway(array $data, WP_Error $errors): void
    {
        if (CartService::mode() === CartService::QUOTE && ($data['payment_method'] ?? '') !== QuoteGateway::ID) {
            $errors->add('sx_quote_gateway', __('Для этой корзины доступна только отправка запроса стоимости.', 'sx-service-engine'));
        }
    }

    public function blockStoreApiQuote(WC_Order $order): void
    {
        $mode = CartService::mode();
        if (in_array($mode, [CartService::QUOTE, CartService::MIXED], true) || QuoteStatus::isQuote($order)) {
            $text = $mode === CartService::MIXED
                ? CartService::mixedMessage()
                : __('Запрос стоимости оформляется через стандартную форму оформления на сайте.', 'sx-service-engine');
            throw new RouteException('sx_classic_checkout_required', $text, 400);
        }
    }
}
