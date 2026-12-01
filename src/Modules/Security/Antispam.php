<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Security;

use SX\ServiceEngine\Core\Module;
use SX\ServiceEngine\Modules\Cart\CartService;
use SX\ServiceEngine\Modules\Quotes\QuoteStatus;
use WC_Order;
use WP_Error;

final class Antispam implements Module
{
    private const HONEYPOT = 'sx_contact_reference';
    private const TOKEN = 'sx_submission_token';
    private const TOKEN_LIFETIME = 7200;

    private ?string $claimedKey = null;

    public function register(): void
    {
        // Older WooCommerce schedules the cleanup hook without loading its listener.
        class_exists(\WC_Rate_Limiter::class);

        add_action('woocommerce_checkout_before_order_review', [$this, 'render']);
        add_action('woocommerce_after_checkout_validation', [$this, 'validate'], PHP_INT_MAX, 2);
        add_action('woocommerce_checkout_create_order', [$this, 'ensureValidated'], 5);
        add_action('woocommerce_checkout_order_exception', [$this, 'releaseAfterOrderError']);
    }

    public function render(): void
    {
        $session = $this->sessionId();
        if (CartService::mode() !== CartService::QUOTE || $session === '') {
            return;
        }

        $stamp = (time() + self::TOKEN_LIFETIME) . '.' . wp_generate_uuid4();
        $token = $stamp . '.' . $this->sign($stamp, $session);

        printf('<input type="hidden" name="%s" value="%s">', esc_attr(self::TOKEN), esc_attr($token));
        printf(
            '<div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">'
            . '<label for="%1$s">%2$s</label>'
            . '<input type="text" name="%1$s" id="%1$s" tabindex="-1" autocomplete="off"></div>',
            esc_attr(self::HONEYPOT),
            esc_html__('Оставьте это поле пустым', 'sx-service-engine')
        );
    }

    public function validate(array $data, WP_Error $errors): void
    {
        $this->claimedKey = null;
        if (CartService::mode() !== CartService::QUOTE || $errors->has_errors() || wc_notice_count('error')) {
            return;
        }

        if (($_POST[self::HONEYPOT] ?? '') !== '') {
            $errors->add('sx_quote_honeypot', $this->invalidFormMessage());

            return;
        }

        $session = $this->sessionId();
        $token = $_POST[self::TOKEN] ?? '';
        if ($session === '' || !is_string($token)) {
            $errors->add('sx_quote_token', $this->invalidFormMessage());

            return;
        }

        $token = wp_unslash($token);
        if (!preg_match('/^([1-9][0-9]{0,10})\.([a-f0-9-]{36})\.([a-f0-9]{64})$/D', $token, $parts)) {
            $errors->add('sx_quote_token', $this->invalidFormMessage());

            return;
        }

        [, $expiry, $id, $signature] = $parts;
        $now = time();
        if ((int) $expiry <= $now || !hash_equals($this->sign($expiry . '.' . $id, $session), $signature)) {
            $errors->add('sx_quote_token', $this->invalidFormMessage());

            return;
        }

        $key = 'sxse-quote-form-' . $signature;
        $store = new SubmissionLimits();
        $claim = $store->claim($key, (int) $expiry);
        if ($claim === null) {
            $errors->add('sx_quote_storage', $this->storageMessage());

            return;
        }

        if (!$claim) {
            $errors->add('sx_quote_duplicate', __('Эта форма уже отправляется. Проверьте подтверждение или обновите страницу.', 'sx-service-engine'));

            return;
        }

        $allowed = $store->allow($this->rateIdentity($session), $now);
        if (!$allowed) {
            $store->release($key);
            if ($allowed === null) {
                $errors->add('sx_quote_storage', $this->storageMessage());
            } else {
                $errors->add('sx_quote_rate_limit', __('Слишком много запросов. Повторите попытку через несколько минут.', 'sx-service-engine'));
            }

            return;
        }

        $this->claimedKey = $key;
    }

    public function ensureValidated(): void
    {
        if (CartService::mode() === CartService::QUOTE && $this->claimedKey === null) {
            throw new \RuntimeException($this->invalidFormMessage());
        }
    }

    public function releaseAfterOrderError(WC_Order $order): void
    {
        if ($this->claimedKey === null || $order->has_status(QuoteStatus::STATUS)) {
            return;
        }

        // WooCommerce caught an order-creation exception before the quote gateway was run.
        (new SubmissionLimits())->release($this->claimedKey);
        $this->claimedKey = null;
    }

    private function storageMessage(): string
    {
        return __('Запрос временно недоступен. Повторите попытку позже.', 'sx-service-engine');
    }

    private function sessionId(): string
    {
        return WC()->session ? (string) WC()->session->get_customer_id() : '';
    }

    private function sign(string $value, string $session): string
    {
        return hash_hmac('sha256', $session . ':' . $value, wp_salt('nonce'));
    }

    private function rateIdentity(string $session): string
    {
        if (get_current_user_id()) {
            return 'user:' . get_current_user_id();
        }

        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP)) {
            return 'ip:' . inet_pton($address);
        }

        return 'session:' . $session;
    }

    private function invalidFormMessage(): string
    {
        return __('Не удалось подтвердить форму запроса. Обновите страницу и попробуйте ещё раз.', 'sx-service-engine');
    }
}
