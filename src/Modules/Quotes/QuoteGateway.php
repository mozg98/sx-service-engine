<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Quotes;

use SX\ServiceEngine\Modules\Cart\CartService;
use SX\ServiceEngine\Modules\Security\SubmissionLimits;
use WC_Order;
use WC_Payment_Gateway;

final class QuoteGateway extends WC_Payment_Gateway
{
    public const ID = 'sx_request_quote';
    public const SUBMITTED = 'sx_service_engine_quote_submitted';

    public function __construct()
    {
        $this->id = self::ID;
        $this->enabled = 'yes';
        $this->method_title = __('Запрос стоимости SX', 'sx-service-engine');
        $this->title = __('Запрос стоимости', 'sx-service-engine');
        $this->description = __('Отправьте заявку. Стоимость и условия согласуем отдельно.', 'sx-service-engine');
        $this->order_button_text = __('Отправить запрос стоимости', 'sx-service-engine');
        $this->has_fields = false;
    }

    public function is_available(): bool
    {
        return CartService::mode() === CartService::QUOTE && parent::is_available();
    }

    public function process_payment($order_id): array
    {
        $orderId = absint($order_id);
        if (!$orderId) {
            return $this->failed();
        }

        $limits = new SubmissionLimits();
        $key = 'sxse-quote-order-' . $orderId;
        $now = time();
        $expiry = $now + 300;
        if ($limits->claimOrder($key, $expiry, $now) !== true) {
            return $this->failed();
        }

        try {
            return $this->submit($orderId);
        } finally {
            $limits->release($key, $expiry);
        }
    }

    private function submit(int $orderId): array
    {
        $order = wc_get_order($orderId);

        if (
            !$order instanceof WC_Order
            || !QuoteStatus::isQuote($order)
            || $order->get_payment_method() !== self::ID
            || $order->get_date_paid()
        ) {
            return $this->failed();
        }

        if (!$order->has_status(QuoteStatus::STATUS)) {
            if (!$order->has_status(['pending', 'failed']) || CartService::mode() !== CartService::QUOTE) {
                return $this->failed();
            }

            $saved = $order->update_status(
                QuoteStatus::STATUS,
                __('Получен запрос стоимости. Оплата не принималась.', 'sx-service-engine')
            );
            if (!$saved) {
                return $this->failed();
            }

            do_action(self::SUBMITTED, $order);

            if (WC()->cart) {
                WC()->cart->empty_cart();
            }
        }

        return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
    }

    private function failed(): array
    {
        wc_add_notice(__('Не удалось сохранить запрос стоимости. Проверьте корзину и попробуйте ещё раз.', 'sx-service-engine'), 'error');

        return ['result' => 'failure'];
    }
}
