<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Security;

final class SubmissionLimits
{
    private const LIMIT = 12;
    private const WINDOW = 900;

    public function claim(string $key, int $expiry): bool
    {
        return $this->insert($key, $expiry, 0) === 1;
    }

    public function release(string $key): void
    {
        global $wpdb;

        $wpdb->delete($wpdb->prefix . 'wc_rate_limits', ['rate_limit_key' => $key], ['%s']);
    }

    public function allow(string $identity, int $now): bool
    {
        global $wpdb;

        $expiry = (intdiv($now, self::WINDOW) + 1) * self::WINDOW;
        $key = 'sxse-quote-rate-' . hash_hmac('sha256', $expiry . ':' . $identity, wp_salt('nonce'));

        if ($this->insert($key, $expiry, self::LIMIT) === false) {
            return false;
        }

        return $wpdb->query($wpdb->prepare(
            'UPDATE %i SET rate_limit_remaining = rate_limit_remaining - 1
             WHERE rate_limit_key = %s AND rate_limit_remaining > 0',
            $wpdb->prefix . 'wc_rate_limits',
            $key
        )) === 1;
    }

    private function insert(string $key, int $expiry, int $remaining): int|false
    {
        global $wpdb;

        // The unique key arbitrates concurrent requests. WooCommerce prunes expired rows.
        return $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (rate_limit_key, rate_limit_expiry, rate_limit_remaining) VALUES (%s, %d, %d)',
            $wpdb->prefix . 'wc_rate_limits',
            $key,
            $expiry,
            $remaining
        ));
    }
}
