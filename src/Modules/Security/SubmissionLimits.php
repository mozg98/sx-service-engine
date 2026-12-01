<?php

declare(strict_types=1);

namespace SX\ServiceEngine\Modules\Security;

final class SubmissionLimits
{
    private const LIMIT = 12;
    private const WINDOW = 900;

    public function claim(string $key, int $expiry): ?bool
    {
        $result = $this->insert($key, $expiry, 0);

        return $result === false ? null : $result === 1;
    }

    public function claimOrder(string $key, int $expiry, int $now): ?bool
    {
        global $wpdb;

        $deleted = $this->query($wpdb->prepare(
            'DELETE FROM %i WHERE rate_limit_key = %s AND rate_limit_expiry <= %d',
            $wpdb->prefix . 'wc_rate_limits',
            $key,
            $now
        ));

        return $deleted === false ? null : $this->claim($key, $expiry);
    }

    public function release(string $key, ?int $expiry = null): void
    {
        global $wpdb;

        $table = $wpdb->prefix . 'wc_rate_limits';
        $sql = $expiry === null
            ? $wpdb->prepare('DELETE FROM %i WHERE rate_limit_key = %s', $table, $key)
            : $wpdb->prepare('DELETE FROM %i WHERE rate_limit_key = %s AND rate_limit_expiry = %d', $table, $key, $expiry);
        $this->query($sql);
    }

    public function allow(string $identity, int $now): ?bool
    {
        global $wpdb;

        $expiry = (intdiv($now, self::WINDOW) + 1) * self::WINDOW;
        $key = 'sxse-quote-rate-' . hash_hmac('sha256', $expiry . ':' . $identity, wp_salt('nonce'));

        if ($this->insert($key, $expiry, self::LIMIT) === false) {
            return null;
        }

        $result = $this->query($wpdb->prepare(
            'UPDATE %i SET rate_limit_remaining = rate_limit_remaining - 1
             WHERE rate_limit_key = %s AND rate_limit_remaining > 0',
            $wpdb->prefix . 'wc_rate_limits',
            $key
        ));

        return $result === false ? null : $result === 1;
    }

    private function insert(string $key, int $expiry, int $remaining): int|false
    {
        global $wpdb;

        // The unique key arbitrates concurrent requests. WooCommerce prunes expired rows.
        return $this->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (rate_limit_key, rate_limit_expiry, rate_limit_remaining) VALUES (%s, %d, %d)',
            $wpdb->prefix . 'wc_rate_limits',
            $key,
            $expiry,
            $remaining
        ));
    }

    private function query(string $sql): int|false
    {
        global $wpdb;

        $previous = $wpdb->suppress_errors(true);
        try {
            $result = $wpdb->query($sql);
        } finally {
            $wpdb->suppress_errors($previous);
        }

        if ($result === false) {
            wc_get_logger()->error('Quote submission storage is unavailable.', ['source' => 'sx-service-engine']);
        }

        return $result;
    }
}
