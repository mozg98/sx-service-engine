<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Cart;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Catalog\ServiceProduct;
use WC_Cart;
use WC_Product;

final class CartService implements Module
{
    public const EMPTY = 'empty';
    public const QUOTE = 'quote';
    public const PURCHASE = 'purchase';
    public const MIXED = 'mixed';

    public function register(): void
    {
        add_filter('woocommerce_is_sold_individually', [$this, 'soldIndividually'], 10, 2);
        add_filter('woocommerce_product_add_to_cart_text', [$this, 'buttonText'], 20, 2);
        add_filter('woocommerce_product_single_add_to_cart_text', [$this, 'buttonText'], 20, 2);
        add_filter('woocommerce_product_supports', [$this, 'productSupports'], 20, 3);
        add_filter('woocommerce_add_to_cart_redirect', [$this, 'checkoutRedirect'], 20, 2);
        add_filter('woocommerce_add_to_cart_validation', [$this, 'validateAddition'], 20, 4);
        add_action('woocommerce_cart_loaded_from_session', [$this, 'normalizeSavedQuantities']);
        add_action('woocommerce_check_cart_items', [$this, 'checkCart']);
        add_filter('woocommerce_cart_needs_shipping', [$this, 'needsShipping']);
        add_filter('woocommerce_cart_needs_shipping_address', [$this, 'needsShipping']);
    }

    public static function mode(?WC_Cart $cart = null): string
    {
        if (!did_action('wp_loaded')) {
            return self::EMPTY;
        }

        $cart ??= WC()->cart;

        if (!$cart) {
            return self::EMPTY;
        }

        $mode = self::EMPTY;
        foreach ($cart->get_cart() as $item) {
            $product = $item['data'] ?? null;
            $itemMode = $product instanceof WC_Product && ServiceProduct::isQuote($product)
                ? self::QUOTE
                : self::PURCHASE;
            if ($mode !== self::EMPTY && $mode !== $itemMode) {
                return self::MIXED;
            }
            $mode = $itemMode;
        }

        return $mode;
    }

    public static function mixedMessage(): string
    {
        return __('Оформите запрос стоимости и покупку отдельно. Удалите лишние позиции из корзины.', 'sx-service-engine');
    }

    public function soldIndividually(bool $soldIndividually, WC_Product $product): bool
    {
        return $soldIndividually || ServiceProduct::isService($product);
    }

    public function buttonText(string $text, WC_Product $product): string
    {
        if (!ServiceProduct::isService($product) || !$product->is_purchasable() || !$product->is_in_stock()) {
            return $text;
        }

        return ServiceProduct::isQuote($product)
            ? __('Запросить стоимость', 'sx-service-engine')
            : __('Заказать услугу', 'sx-service-engine');
    }

    public function productSupports(bool $supports, string $feature, WC_Product $product): bool
    {
        // The archive uses a regular link so the successful add can redirect to checkout.
        return $supports && !($feature === 'ajax_add_to_cart' && ServiceProduct::isQuote($product));
    }

    public function checkoutRedirect(mixed $url, ?WC_Product $product = null): mixed
    {
        return $product && ServiceProduct::isQuote($product) && self::mode() === self::QUOTE
            ? wc_get_checkout_url()
            : $url;
    }

    public function validateAddition(
        bool $valid,
        int $productId,
        mixed $quantity,
        int $variationId = 0
    ): bool {
        if (!$valid) {
            return false;
        }

        $product = wc_get_product($variationId ?: $productId);
        if (!$product) {
            return $valid;
        }

        $cartMode = self::mode();
        $newMode = ServiceProduct::isQuote($product) ? self::QUOTE : self::PURCHASE;

        if ($cartMode !== self::EMPTY && $cartMode !== $newMode) {
            $this->addMixedNotice();

            return false;
        }

        return true;
    }

    public function normalizeSavedQuantities(WC_Cart $cart): void
    {
        if (!did_action('wp_loaded')) {
            return;
        }

        $changed = false;

        foreach ($cart->get_cart_contents() as $key => $item) {
            $product = $item['data'] ?? null;
            if ($product instanceof WC_Product && $item['quantity'] > 1 && ServiceProduct::isService($product)) {
                $cart->set_quantity($key, 1, false);
                $changed = true;
            }
        }

        if ($changed) {
            $cart->calculate_totals();
        }
    }

    public function checkCart(): void
    {
        if (self::mode() === self::MIXED) {
            $this->addMixedNotice();
        }
    }

    public function needsShipping(bool $needsShipping): bool
    {
        return $needsShipping && self::mode() !== self::QUOTE;
    }

    private function addMixedNotice(): void
    {
        $text = self::mixedMessage();
        if (!wc_has_notice($text, 'error')) {
            wc_add_notice($text, 'error');
        }
    }
}
