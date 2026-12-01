<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Checkout;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Cart\CartService;

final class CheckoutFields implements Module
{
    public const CALLBACK_DATE = 'sx_callback_date';
    public const TASK_DESCRIPTION = 'sx_task_description';
    public const TASK_MAX_LENGTH = 2000;

    public function register(): void
    {
        add_filter('woocommerce_checkout_fields', [$this, 'fields'], 40);
        add_filter('woocommerce_checkout_registration_required', [$this, 'registrationSetting']);
        add_filter('woocommerce_checkout_registration_enabled', [$this, 'registrationSetting']);
        add_filter('woocommerce_enable_order_notes_field', [$this, 'showAdditionalFields']);
        add_filter('woocommerce_form_field_date', [$this, 'renderDateFallback'], 10, 4);
    }

    public function fields(array $fields): array
    {
        if (CartService::mode() !== CartService::QUOTE) {
            return $fields;
        }

        $billing = [];
        $definitions = [
            'billing_first_name' => [__('Имя', 'sx-service-engine'), 'text', 'given-name', true],
            'billing_last_name' => [__('Фамилия', 'sx-service-engine'), 'text', 'family-name', true],
            'billing_company' => [__('Компания', 'sx-service-engine'), 'text', 'organization', false],
            'billing_phone' => [__('Телефон', 'sx-service-engine'), 'tel', 'tel', true],
            'billing_email' => [__('Электронная почта', 'sx-service-engine'), 'email', 'email', false],
        ];
        $priority = 10;
        foreach ($definitions as $key => [$label, $type, $autocomplete, $required]) {
            $billing[$key] = [
                'label' => $label,
                'type' => $type,
                'autocomplete' => $autocomplete,
                'required' => $required,
                'class' => ['form-row-wide'],
                'priority' => $priority,
            ] + ($fields['billing'][$key] ?? []);
            $priority += 10;
        }
        $billing['billing_email']['validate'] = ['email'];
        $billing['billing_phone']['validate'] = ['phone'];

        $fields['billing'] = $billing;
        $fields['shipping'] = [];
        $fields['account'] = [];
        $fields['order'] = [
            self::CALLBACK_DATE => [
                'label' => __('Дата обратного звонка', 'sx-service-engine'),
                'type' => 'date',
                'required' => false,
                'class' => ['form-row-wide'],
                'priority' => 10,
                'custom_attributes' => ['min' => current_datetime()->format('Y-m-d')],
            ],
            self::TASK_DESCRIPTION => [
                'label' => __('Описание задачи', 'sx-service-engine'),
                'type' => 'textarea',
                'required' => false,
                'class' => ['form-row-wide'],
                'priority' => 20,
                'maxlength' => self::TASK_MAX_LENGTH,
            ],
        ];

        return $fields;
    }

    public function registrationSetting(bool $enabled): bool
    {
        return $enabled && CartService::mode() !== CartService::QUOTE;
    }

    public function showAdditionalFields(mixed $enabled): mixed
    {
        return CartService::mode() === CartService::QUOTE ? true : $enabled;
    }

    public function renderDateFallback(string $html, string $key, array $args, mixed $value): string
    {
        if ($html !== '' || $key !== self::CALLBACK_DATE || CartService::mode() !== CartService::QUOTE) {
            return $html;
        }

        return sprintf(
            '<p class="form-row form-row-wide" id="%1$s_field"><label for="%1$s">%2$s <span class="optional">%3$s</span></label>'
            . '<span class="woocommerce-input-wrapper"><input type="date" class="input-text" id="%1$s" '
            . 'name="%1$s" min="%4$s" value="%5$s"></span></p>',
            esc_attr($key),
            esc_html($args['label']),
            esc_html__('(необязательно)', 'sx-service-engine'),
            esc_attr($args['custom_attributes']['min']),
            esc_attr((string) $value)
        );
    }
}
