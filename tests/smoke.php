<?php

declare(strict_types=1);

use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as OrderStats;
use SX\ServiceEngine\Modules\Cart\CartService;
use SX\ServiceEngine\Modules\Checkout\CheckoutFields;
use SX\ServiceEngine\Modules\Checkout\CheckoutOrderData;
use SX\ServiceEngine\Modules\Quotes\QuoteGateway;
use SX\ServiceEngine\Modules\Quotes\QuoteStatus;
use SX\ServiceEngine\Modules\Security\SubmissionLimits;

if (!defined('WP_CLI') || !WP_CLI) {
    exit;
}

final class SXTestCheckoutResponse extends Error
{
}

function sx_test(bool $passed, string $test): void
{
    if (!$passed) {
        throw new RuntimeException($test);
    }

    echo "PASS: $test\n";
}

function sx_test_product(string $name, string $price, bool $isQuote): WC_Product
{
    $product = new WC_Product_Simple();
    $product->set_name($name);
    $product->set_status('publish');
    $product->set_regular_price($price);
    $product->set_virtual(true);
    if ($isQuote) {
        $product->update_meta_data('_sx_is_service', 'yes');
        $product->update_meta_data('_sx_price_mode', 'from');
        $product->update_meta_data('_sx_purchase_mode', 'quote');
    }
    $product->save();

    return $product;
}

function sx_test_checkout(array $data): array
{
    wc_maybe_define_constant('WOOCOMMERCE_CHECKOUT', true);
    wc_maybe_define_constant('DOING_AJAX', true);
    add_filter('wp_die_ajax_handler', static fn () => static function (): void {
        throw new SXTestCheckoutResponse();
    });

    $_POST = wp_slash($data);
    $_REQUEST = $_POST;
    ob_start();
    try {
        WC()->checkout()->process_checkout();
    } catch (SXTestCheckoutResponse) {
        return json_decode((string) ob_get_contents(), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        ob_end_clean();
    }

    throw new RuntimeException('WooCommerce did not send the checkout response.');
}

update_option('woocommerce_enable_guest_checkout', defined('SX_PURCHASE_SMOKE') ? 'yes' : 'no');
update_option('admin_email', 'admin@example.com');

$expectHpos = getenv('SX_HPOS');
if ($expectHpos !== false) {
    $usesHpos = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    sx_test($usesHpos === ($expectHpos === 'yes'), 'Expected WooCommerce order storage is enabled');
}

$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
wp_set_current_user(0);
wc_load_cart();
WC()->cart->empty_cart();

$service = sx_test_product('Quote fixture', '0', true);
$priced = sx_test_product('Priced quote fixture', '50000', true);
$standard = sx_test_product('Purchase fixture', '100', false);

if (defined('SX_PURCHASE_SMOKE')) {
    WC()->cart->add_to_cart($standard->get_id(), 2);
    $pending = wc_create_order();
    $pending->set_cart_hash(WC()->cart->get_cart_hash());
    $pending->update_meta_data(QuoteStatus::ORDER_META, 'yes');
    $pending->save();
    WC()->session->set('order_awaiting_payment', $pending->get_id());
    sx_test(!empty(WC()->checkout()->get_checkout_fields('billing')['billing_address_1']), 'Standard checkout preserves the address fields');
    $response = sx_test_checkout([
        'billing_first_name' => 'Taylor',
        'billing_last_name' => 'Test',
        'billing_country' => 'US',
        'billing_address_1' => '100 Example Road',
        'billing_city' => 'Los Angeles',
        'billing_state' => 'CA',
        'billing_postcode' => '90001',
        'billing_phone' => '+1 213 555 0100',
        'billing_email' => 'buyer@example.com',
        'payment_method' => 'cod',
        'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
    ]);
    sx_test(($response['result'] ?? '') === 'success', 'Native purchase checkout processes successfully');
    $order = wc_get_order($response['order_id'] ?? 0);
    sx_test($order instanceof WC_Order && $order->get_payment_method() === 'cod', 'Native gateway creates the purchase');
    sx_test(!QuoteStatus::isQuote($order) && (float) $order->get_total() === 200.0, 'Purchase keeps its WooCommerce amount and status');

    sx_test(
        $order->get_id() !== $pending->get_id() && QuoteStatus::isQuote(wc_get_order($pending->get_id())),
        'INT-04 ordinary purchase does not reuse an unfinished quote'
    );

    return;
}

require __DIR__ . '/pricing-and-history.php';
$service->set_manage_stock(true);
$service->set_stock_quantity(7);
$service->save();

sx_test(str_contains($priced->get_price_html(), 'от '), 'Marked catalog price has the from prefix');
sx_test((float) $priced->get_price() === 50000.0, 'Catalog pricing does not mutate numeric prices');
sx_test(!str_contains($standard->get_price_html(), 'от '), 'Standard product retains native HTML');
sx_test($service->is_sold_individually(), 'Quote service is sold individually');
sx_test(!$standard->is_sold_individually(), 'Regular product quantity is unchanged');

WC()->cart->add_to_cart($standard->get_id(), 2);
sx_test(CartService::mode() === CartService::PURCHASE, 'Regular product uses purchase flow');
$gateways = ['cod' => WC()->payment_gateways()->payment_gateways()['cod']];
sx_test(apply_filters('woocommerce_available_payment_gateways', $gateways) === $gateways, 'Standard checkout preserves the native COD gateway');
sx_test(!apply_filters('woocommerce_add_to_cart_validation', true, $service->get_id(), 1), 'Quote cannot be added to regular cart');
WC()->cart->empty_cart();
wc_clear_notices();

$line = WC()->cart->add_to_cart($service->get_id());
WC()->cart->set_quantity($line, 3);
do_action('woocommerce_cart_loaded_from_session', WC()->cart);
sx_test(WC()->cart->get_cart_item($line)['quantity'] === 1, 'Saved cart quantities normalize after a product becomes a service');
sx_test(CartService::mode() === CartService::QUOTE, 'Marked product uses quote flow');
sx_test(!apply_filters('woocommerce_coupons_enabled', true), 'Quote cart disables coupons after wp_loaded');

// Reproduce the init-time coupon check with a non-empty quote cart.
$loadedCount = $GLOBALS['wp_actions']['wp_loaded'];
try {
    unset($GLOBALS['wp_actions']['wp_loaded']);
    sx_test(CartService::mode() === CartService::EMPTY, 'Cart mode stays neutral before wp_loaded');
    sx_test(apply_filters('woocommerce_coupons_enabled', true), 'Early coupon check preserves enabled state');
    sx_test(!apply_filters('woocommerce_coupons_enabled', false), 'Early coupon check preserves disabled state');
} finally {
    $GLOBALS['wp_actions']['wp_loaded'] = $loadedCount;
}
sx_test(!apply_filters('woocommerce_add_to_cart_validation', true, $standard->get_id(), 1), 'Regular product cannot be added to quote cart');
wc_clear_notices();
sx_test(
    apply_filters('woocommerce_add_to_cart_redirect', false, $service) === wc_get_checkout_url(),
    'Quote redirects into checkout'
);
sx_test(array_keys(WC()->payment_gateways()->get_available_payment_gateways()) === [QuoteGateway::ID], 'Only quote gateway is offered');
sx_test(WC()->cart->needs_payment(), 'Zero price still goes through quote submission gateway');
sx_test(!WC()->checkout()->is_registration_required(), 'Quote checkout can proceed as guest');

$fields = WC()->checkout()->get_checkout_fields();
sx_test(
    !$fields['billing']['billing_email']['required'] &&
    $fields['billing']['billing_phone']['required'] &&
    !isset($fields['billing']['billing_address_1']),
    'Quote checkout fields have their expected requirements'
);
$date = current_datetime()->format('Y-m-d');
$html = woocommerce_form_field(CheckoutFields::CALLBACK_DATE, $fields['order'][CheckoutFields::CALLBACK_DATE] + ['return' => true], '');
sx_test(str_contains($html, 'type="date"') && str_contains($html, 'min="' . $date . '"'), 'Native callback date has today as minimum');

ob_start();
do_action('woocommerce_checkout_before_order_review');
$securityFields = (string) ob_get_clean();
sx_test(
    preg_match('/name="sx_submission_token" value="([^"]+)"/', $securityFields, $matches) === 1,
    'Classic checkout renders a signed form token'
);

$submitted = [
    'billing_first_name' => 'Тест',
    'billing_last_name' => 'Запрос',
    'billing_phone' => '+7 900 000 00 01',
    'billing_email' => 'customer@example.com',
    'payment_method' => QuoteGateway::ID,
    CheckoutFields::CALLBACK_DATE => $date,
    CheckoutFields::TASK_DESCRIPTION => "Первая строка\nВторая строка",
    'sx_submission_token' => $matches[1],
    'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
];

$_POST = $submitted + ['sx_contact_reference' => 'filled'];
$errors = new WP_Error();
do_action('woocommerce_after_checkout_validation', $submitted, $errors);
sx_test(in_array('sx_quote_honeypot', $errors->get_error_codes(), true), 'Honeypot rejects a filled field');
unset($_POST['sx_contact_reference']);

$errors = new WP_Error();
do_action('woocommerce_after_checkout_validation', array_replace($submitted, [CheckoutFields::CALLBACK_DATE => '2025-02-29']), $errors);
sx_test(in_array('sx_callback_date', $errors->get_error_codes(), true), 'Invalid callback date fails server validation');

$mails = [];
add_filter('pre_wp_mail', static function ($value, $mail) use (&$mails) {
    $mails[] = $mail;

    return true;
}, 10, 2);

global $wpdb;
$missingTable = static function (string $sql) use ($wpdb): string {
    return str_starts_with($sql, 'INSERT IGNORE INTO')
        ? str_replace($wpdb->prefix . 'wc_rate_limits', $wpdb->prefix . 'sx_fixture_missing_limits', $sql)
        : $sql;
};
add_filter('query', $missingTable);
$errors = new WP_Error();
$_POST = $submitted;
do_action('woocommerce_after_checkout_validation', $submitted, $errors);
remove_filter('query', $missingTable);
sx_test($errors->get_error_codes() === ['sx_quote_storage'], 'SEC-04 storage outage is distinct from a replay and fails closed');

$pending = wc_create_order();
$pending->set_cart_hash(WC()->cart->get_cart_hash());
$pending->set_payment_method('cod');
$pending->save();
WC()->session->set('order_awaiting_payment', $pending->get_id());

$failCreation = static function (): void {
    throw new RuntimeException('Fixture order creation failure.');
};
add_action('woocommerce_checkout_create_order', $failCreation, 99);
$failed = sx_test_checkout($submitted);
remove_action('woocommerce_checkout_create_order', $failCreation, 99);
sx_test(($failed['result'] ?? '') === 'failure' && $mails === [], 'SEC-03 order creation error is recoverable');

$stockHold = null;
add_action('woocommerce_checkout_order_created', static function (WC_Order $created) use (&$stockHold, $service): void {
    $stockHold = wc_get_held_stock_quantity($service);
}, 99);
$paymentCompleted = 0;
add_action('woocommerce_payment_complete', static function () use (&$paymentCompleted): void {
    ++$paymentCompleted;
});

$before = count(wc_get_orders(['status' => QuoteStatus::STATUS, 'limit' => -1, 'return' => 'ids']));
$response = sx_test_checkout($submitted);
sx_test(($response['result'] ?? '') === 'success', 'SEC-03 the same token succeeds on retry after creation failure');

$quotes = wc_get_orders(['status' => QuoteStatus::STATUS, 'limit' => -1, 'orderby' => 'ID', 'order' => 'DESC']);
sx_test(count($quotes) === $before + 1, 'Exactly one quote is persisted');
$order = $quotes[0];
sx_test($order->get_id() !== $pending->get_id(), 'Quote does not reuse an unfinished ordinary order');
sx_test($paymentCompleted === 0, 'QUOTE-01 payment_complete was not invoked');
sx_test($stockHold === 0 && (int) wc_get_product($service->get_id())->get_stock_quantity() === 7, 'QUOTE-03 no stock hold or reduction');
$mailCount = count($mails);
$reprocessed = (new QuoteGateway())->process_payment($order->get_id());
sx_test($reprocessed['result'] === 'success' && count($mails) === $mailCount, 'QUOTE-04 reprocessing does not send notifications');
sx_test($order->get_payment_method() === QuoteGateway::ID, 'Quote gateway is recorded');
sx_test(!$order->get_date_paid() && !$order->is_paid() && !$order->needs_payment(), 'Quote is unpaid and can no longer be paid at checkout');
sx_test($order->get_meta(CheckoutOrderData::DATE_META) === $date, 'Callback date is persisted through WooCommerce CRUD');
sx_test($order->get_meta(CheckoutOrderData::TASK_META) === $submitted[CheckoutFields::TASK_DESCRIPTION], 'Task description preserves line breaks');
sx_test(
    in_array('admin@example.com', array_column($mails, 'to'), true)
    && in_array('customer@example.com', array_column($mails, 'to'), true),
    'Administrator and customer notifications were queued for mail'
);
$order->set_total(777);
$order->save();
OrderStats::sync_order($order->get_id());
$sale = wc_create_order();
$sale->set_total(123);
$sale->set_status('completed');
$sale->save();
OrderStats::sync_order($sale->get_id());
$report = (new OrderStats())->get_data([
    'after' => current_datetime()->modify('-1 day')->format('Y-m-d H:i:s'),
    'before' => current_datetime()->modify('+1 day')->format('Y-m-d H:i:s'),
]);
sx_test((float) ($report->totals->total_sales ?? -1) === 123.0, 'Analytics includes a real sale and excludes the positive-value quote');

WC()->cart->add_to_cart($service->get_id());
$errors = new WP_Error();
do_action('woocommerce_after_checkout_validation', $submitted, $errors);
sx_test(in_array('sx_quote_duplicate', $errors->get_error_codes(), true), 'Repeated submission token is rejected');

ob_start();
do_action('woocommerce_checkout_before_order_review');
$securityFields = (string) ob_get_clean();
sx_test(preg_match('/name="sx_submission_token" value="([^"]+)"/', $securityFields, $matches) === 1, 'Fresh form gets a new signed token');
$mails = [];
$response = sx_test_checkout(array_replace($submitted, [
    'billing_email' => '',
    'sx_submission_token' => $matches[1],
]));
sx_test(($response['result'] ?? '') === 'success', 'Email is optional in guest quote checkout: ' . wp_json_encode($response));
sx_test(array_column($mails, 'to') === ['admin@example.com'], 'Quote without an email only notifies the administrator');

$userId = wp_create_user('quote-fixture-customer', 'fixture-password', 'account@example.com');
sx_test(is_int($userId), 'Authorized quote fixture account exists');
wp_set_current_user($userId);
WC()->cart->add_to_cart($service->get_id());
ob_start();
do_action('woocommerce_checkout_before_order_review');
$securityFields = (string) ob_get_clean();
preg_match('/name="sx_submission_token" value="([^"]+)"/', $securityFields, $matches);
$response = sx_test_checkout(array_replace($submitted, [
    'billing_email' => 'account@example.com',
    'sx_submission_token' => $matches[1],
    'woocommerce-process-checkout-nonce' => wp_create_nonce('woocommerce-process_checkout'),
]));
$accountOrder = ($response['result'] ?? '') === 'success' ? wc_get_order($response['order_id']) : false;
sx_test($accountOrder instanceof WC_Order && $accountOrder->get_customer_id() === $userId, 'INT-03 authenticated quote is assigned to its customer');

$limits = new SubmissionLimits();
$identity = wp_generate_uuid4();
$now = intdiv(time(), 900) * 900;
for ($i = 0; $i < 12; ++$i) {
    if (!$limits->allow($identity, $now)) {
        throw new RuntimeException('Limiter blocked a request below the threshold.');
    }
}
sx_test($limits->allow($identity, $now) === false, 'Rate limit blocks the next request');
sx_test($limits->allow($identity, $now + 900), 'Rate limit resets for the next window');

$expiredKey = 'sxse-quote-form-fixture-' . wp_generate_uuid4();
sx_test($limits->claim($expiredKey, time() - 3) === true, 'Expired limiter fixture is written');
$cleanup = has_action('woocommerce_cleanup_rate_limits_wrapper')
    ? 'woocommerce_cleanup_rate_limits_wrapper'
    : 'woocommerce_cleanup_rate_limits';
do_action($cleanup);
sx_test($limits->claim($expiredKey, time() + 60) === true, 'WooCommerce cleanup removes expired SX rows');
