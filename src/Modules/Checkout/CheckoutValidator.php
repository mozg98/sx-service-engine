<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Checkout;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Cart\CartService;
use WP_Error;

final class CheckoutValidator implements Module
{
    public function register(): void
    {
        add_action('woocommerce_checkout_process', [$this, 'validateShape']);
        add_action('woocommerce_after_checkout_validation', [$this, 'validate'], 20, 2);
    }

    public function validateShape(): void
    {
        if (CartService::mode() !== CartService::QUOTE) {
            return;
        }

        $keys = [
            'billing_first_name',
            'billing_last_name',
            'billing_company',
            'billing_phone',
            'billing_email',
            'payment_method',
            CheckoutFields::CALLBACK_DATE,
            CheckoutFields::TASK_DESCRIPTION,
        ];
        foreach ($keys as $key) {
            if (isset($_POST[$key]) && !is_string($_POST[$key])) {
                throw new \RuntimeException(__('Проверьте данные в форме запроса стоимости.', 'sx-service-engine'));
            }
        }
    }

    public function validate(array $data, WP_Error $errors): void
    {
        $mode = CartService::mode();

        if ($mode === CartService::MIXED) {
            if (!wc_has_notice(CartService::mixedMessage(), 'error')) {
                $errors->add('sx_mixed_cart', CartService::mixedMessage());
            }

            return;
        }

        if ($mode !== CartService::QUOTE) {
            return;
        }

        $phone = $data['billing_phone'] ?? '';
        if ($phone !== '' && !$errors->get_error_message('billing_phone_validation')) {
            $digits = is_string($phone) ? preg_replace('/[^0-9]/', '', $phone) : '';
            $length = strlen($digits ?? '');
            if ($length < 7 || $length > 15) {
                $errors->add('sx_billing_phone', __('Проверьте номер телефона.', 'sx-service-engine'), [
                    'id' => 'billing_phone',
                ]);
            }
        }

        $date = $data[CheckoutFields::CALLBACK_DATE] ?? '';
        if ($date !== '' && !$this->isValidCallbackDate($date)) {
            $errors->add('sx_callback_date', __('Укажите сегодняшнюю или будущую дату звонка.', 'sx-service-engine'), [
                'id' => CheckoutFields::CALLBACK_DATE,
            ]);
        }

        $description = $data[CheckoutFields::TASK_DESCRIPTION] ?? '';
        if (!is_string($description) || !preg_match('/\A.{0,' . CheckoutFields::TASK_MAX_LENGTH . '}\z/su', $description)) {
            $errors->add('sx_task_description', __('Описание задачи должно содержать не более 2000 символов.', 'sx-service-engine'), [
                'id' => CheckoutFields::TASK_DESCRIPTION,
            ]);
        }
    }

    private function isValidCallbackDate(mixed $date): bool
    {
        if (!is_string($date) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            && $date >= current_datetime()->format('Y-m-d');
    }
}
