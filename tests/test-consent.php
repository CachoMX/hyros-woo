<?php
/**
 * Regression tests for the "require marketing consent" setting.
 *
 * Sales are usually reported from a payment webhook or a WP-Cron retry, where
 * the shopper's consent cookie does not exist. Consent is therefore stored on
 * the order at checkout and read from there. Run with: php tests/test-consent.php
 */

require_once __DIR__ . '/fakes.php';

/** Register a paid, untracked order and reset every fake. */
function paid_order(int $id, array $options = []): WC_Order {
    $order = new WC_Order($id, [11 => new WC_Order_Item_Product('Product 1', 1, 20.00, 20.00, 0.0, 101)], 20.00);
    $GLOBALS['order_registry'] = [$id => $order];
    reset_options($options);
    Hyros_Logger::$entries = [];
    Hyros_API::reset();
    $_COOKIE = [];
    return $order;
}

const REQUIRE_CONSENT = ['hyros_woo_require_consent' => 'yes'];

// ------------------------- consent not required

echo "\nConsent not required — the sale is sent\n";

$order = paid_order(1);
Hyros_Tracker::handle_sale(1);
check('one POST /orders call', 1, count(Hyros_API::calls_to('send_order')));
check('order marked tracked', 'yes', $order->get_meta('_hyros_sale_tracked'));

// ------------------------- consent stored at checkout, sale reported from a webhook

echo "\nConsent granted at checkout, sale reported with no cookie (webhook / cron)\n";

$order = paid_order(2, REQUIRE_CONSENT);
$order->meta['_hyros_consent'] = 'yes';
Hyros_Tracker::handle_sale(2);
check('the sale is sent', 1, count(Hyros_API::calls_to('send_order')));

echo "\n...and the WP-Cron retry path honours it too\n";

$order = paid_order(3, REQUIRE_CONSENT);
$order->meta['_hyros_consent'] = 'yes';
Hyros_Tracker::handle_retry(3);
check('the sale is sent', 1, count(Hyros_API::calls_to('send_order')));

echo "\nConsent refused at checkout\n";

$order = paid_order(4, REQUIRE_CONSENT);
$order->meta['_hyros_consent'] = 'no';
$_COOKIE['wp_consent_marketing'] = 'allow'; // a later visitor's cookie must not override the order's answer
Hyros_Tracker::handle_sale(4);
check('nothing is sent', 0, count(Hyros_API::calls_to('send_order')));
check('logged as skipped', true, in_array('sale_skipped_no_consent', Hyros_Logger::events(), true));

echo "\nNo stored answer and no cookie (order created before 1.2.2)\n";

$order = paid_order(5, REQUIRE_CONSENT);
Hyros_Tracker::handle_sale(5);
check('nothing is sent', 0, count(Hyros_API::calls_to('send_order')));

echo "\nNo stored answer, but the shopper's cookie grants consent in this request\n";

$order = paid_order(6, REQUIRE_CONSENT);
$_COOKIE['wp_consent_marketing'] = 'allow';
Hyros_Tracker::handle_sale(6);
check('the sale is sent', 1, count(Hyros_API::calls_to('send_order')));

// ------------------------- capture at checkout

echo "\nCheckout stores the shopper's answer on the order\n";

$order = paid_order(7, REQUIRE_CONSENT);
$_COOKIE['wp_consent_marketing'] = 'allow';
Hyros_Tracker::capture_consent($order);
check('granted is stored as yes', 'yes', $order->get_meta('_hyros_consent'));

$order = paid_order(8, REQUIRE_CONSENT);
Hyros_Tracker::capture_consent($order);
check('no cookie is stored as no', 'no', $order->get_meta('_hyros_consent'));

$order = paid_order(9);
Hyros_Tracker::capture_consent($order);
check('nothing is stored when consent is not required', '', $order->get_meta('_hyros_consent'));

finish();
