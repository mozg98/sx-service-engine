<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Quotes;

use SX\ServiceEngine\Core\Module;
use WC_Order;

final class QuoteNotifications implements Module
{
    public function register(): void
    {
        add_action(QuoteGateway::SUBMITTED, [$this, 'send']);
    }

    public function send(WC_Order $order): void
    {
        $number = $order->get_order_number();

        $admin = sanitize_email((string) get_option('admin_email'));
        if ($admin !== '') {
            /* translators: %s: quote request number. */
            $subject = sprintf(__('Новый запрос стоимости №%s', 'sx-service-engine'), $number);
            $message = implode("\n", [
                __('В WooCommerce зарегистрирован новый запрос стоимости.', 'sx-service-engine'),
                $order->get_edit_order_url(),
            ]);
            $this->mail($admin, $subject, $message, $order);
        }

        $customer = $order->get_billing_email();
        if (is_email($customer)) {
            /* translators: %s: quote request number. */
            $subject = sprintf(__('Запрос стоимости №%s принят', 'sx-service-engine'), $number);
            $message = __('Получили ваш запрос. Мы свяжемся с вами для уточнения задачи и согласования стоимости.', 'sx-service-engine');
            $this->mail($customer, $subject, $message, $order);
        }
    }

    private function mail(string $recipient, string $subject, string $message, WC_Order $order): void
    {
        if (!wp_mail($recipient, $subject, $message)) {
            wc_get_logger()->warning('Quote notification could not be sent.', [
                'source' => 'sx-service-engine',
                'order_id' => $order->get_id(),
            ]);
        }
    }
}
