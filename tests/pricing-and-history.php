<?php

declare(strict_types=1);

use SX\ServiceEngine\Modules\Checkout\CheckoutOrderData;
use SX\ServiceEngine\Modules\Pricing\PriceFormatter;

function sx_test_price_text(string $html): string
{
    $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return trim(preg_replace('/\s+/u', ' ', $text));
}

update_option('woocommerce_currency', 'RUB');
update_option('woocommerce_currency_pos', 'left');
update_option('woocommerce_price_thousand_sep', '');
update_option('woocommerce_price_decimal_sep', ',');
update_option('woocommerce_price_num_decimals', 0);

$product = sx_test_product('RUB service fixture', '50000', true);
$minimumText = sx_test_price_text($product->get_price_html());
if ($minimumText !== 'от 50 000 ₽') {
    echo 'PRICE-01 diagnostics: ' . wp_json_encode([
        'actual' => $minimumText,
        'active' => get_option('active_plugins'),
        'formatter' => has_filter('woocommerce_get_price_html', [PriceFormatter::class, 'format']),
        'currency' => get_woocommerce_currency(),
        'raw' => $product->get_price(),
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
}
sx_test($minimumText === 'от 50 000 ₽', 'PRICE-01 RUB minimum');
$product->update_meta_data('_sx_price_mode', 'fixed');
sx_test(sx_test_price_text($product->get_price_html()) === '50 000 ₽', 'PRICE-02 RUB fixed');
$product->update_meta_data('_sx_price_mode', 'request');
sx_test(sx_test_price_text($product->get_price_html()) === 'Цена по запросу', 'PRICE-03 on request');
$product->set_price('15000');
$product->update_meta_data('_sx_price_mode', 'monthly');
sx_test(sx_test_price_text($product->get_price_html()) === 'от 15 000 ₽ / мес.', 'PRICE-04 monthly minimum');
$product->set_price('15000.1250');
sx_test(sx_test_price_text($product->get_price_html()) === 'от 15 000,125 ₽ / мес.', 'PRICE-05 significant fraction with zero store decimals');
sx_test((float) $product->get_price() === 15000.125 && wc_get_price_decimals() === 0, 'PRICE-06 price and store precision unchanged');

$ordinary = sx_test_product('Ordinary RUB fixture', '50000', false);
sx_test(sx_test_price_text($ordinary->get_price_html()) === sx_test_price_text(wc_price(50000)), 'PRICE-07 ordinary product is native');

$variable = new WC_Product_Variable();
$variable->set_name('Variable quote fixture');
$variable->set_status('publish');
$variable->update_meta_data('_sx_is_service', 'yes');
$variable->update_meta_data('_sx_price_mode', 'monthly');
$variable->save();
foreach (['25000', '15000.25'] as $amount) {
    $variation = new WC_Product_Variation();
    $variation->set_parent_id($variable->get_id());
    $variation->set_regular_price($amount);
    $variation->set_status('publish');
    $variation->save();
}
$variable = wc_get_product($variable->get_id());
sx_test(sx_test_price_text($variable->get_price_html()) === 'от 15 000,25 ₽ / мес.', 'PRICE-08 variable minimum retains the fraction');
$variable->update_meta_data('_sx_price_mode', 'fixed');
$range = sx_test_price_text($variable->get_price_html());
sx_test(str_contains($range, '15 000,25 ₽') && str_contains($range, '25 000 ₽'), 'PRICE-08 fixed variable range is native');
$variable->update_meta_data('_sx_price_mode', 'monthly');
$html = $variable->get_price_html();
sx_test(PriceFormatter::format($html, $variable) === $html, 'PRICE-09 no repeated affixes');

$order = wc_create_order();
foreach (['billing_date', '_billing_date'] as $key) {
    $order->update_meta_data($key, '31.12.2019');
    $order->save();
    ob_start();
    (new CheckoutOrderData())->showOnOrder(wc_get_order($order->get_id()));
    sx_test(str_contains((string) ob_get_clean(), '31.12.2019'), 'DATA-01 reads legacy ' . $key);
    $order->delete_meta_data($key);
}
$order->update_meta_data('billing_date', '31.12.2019');
$order->update_meta_data(CheckoutOrderData::DATE_META, '2030-01-02');
$order->save();
ob_start();
(new CheckoutOrderData())->showOnOrder(wc_get_order($order->get_id()));
$html = (string) ob_get_clean();
sx_test(str_contains($html, '2030-01-02') && !str_contains($html, '31.12.2019'), 'DATA-02 new date takes precedence');
