<?php
/**
 * Regression tests for Hyros_Refunds::handle_refund().
 *
 * Hyros stores refunds as absolute amounts (verified against the live API):
 * PUT /sales sets one sale's refunded amount, DELETE /orders?refundedAmount
 * sets the whole order's and overwrites every sale. So each run sends, per
 * sale, the cumulative amount WooCommerce has refunded — never one event's
 * amount, and never an order-level call next to sale-level ones.
 * Run with: php tests/test-partial-refund.php
 *
 * No PHPUnit: the plugin has no test dependencies and this must stay runnable
 * from a bare PHP CLI.
 */

require_once __DIR__ . '/fakes.php';

// -------------------------------------------------------------------- helpers

function sale(string $id, string $tag, float $price, float $refunded = 0.0, string $order_id = '1001'): array {
    return [
        'id'       => $id,
        'orderId'  => $order_id,
        'quantity' => 1,
        'price'    => ['price' => $price, 'refunded' => $refunded],
        'product'  => ['tag' => $tag, 'name' => $id],
    ];
}

/** A product line of an order. */
function line(string $name, int $qty, float $subtotal, int $product_id): WC_Order_Item_Product {
    return new WC_Order_Item_Product($name, $qty, $subtotal, $subtotal, 0.0, $product_id);
}

/** A refund line: negative quantity and total, pointing at the original order line. */
function refund_line(string $name, int $qty, float $total, int $product_id, int $original_item_id): WC_Order_Item_Product {
    return new WC_Order_Item_Product($name, -$qty, -$total, -$total, 0.0, $product_id, 0, ['_refunded_item_id' => $original_item_id]);
}

/** A tracked order with no refunds yet. Resets every fake. */
function tracked_order(int $id, array $items, float $total): WC_Order {
    $GLOBALS['order_registry']   = [];
    $GLOBALS['scheduled_events'] = [];
    reset_options();
    Hyros_Logger::$entries = [];
    Hyros_API::reset();

    $order = new WC_Order($id, $items, $total);
    $order->meta['_hyros_sale_tracked'] = 'yes';
    $GLOBALS['order_registry'][$id]     = $order;
    return $order;
}

/** Add a WooCommerce refund to an order, as wc_create_refund() would. */
function add_refund(WC_Order $order, int $refund_id, array $refund_items, float $total): void {
    $refund                                = new WC_Order_Refund($refund_id, $refund_items, -$total);
    $order->refunds[]                      = $refund;
    $order->total_refunded                += $total;
    $GLOBALS['order_registry'][$refund_id] = $refund;
}

/** What GET /sales returns from now on. */
function hyros_has(array $sales): void {
    Hyros_API::$sales_response = Hyros_API::sales_found($sales);
}

/** Order 1001: five products at $20 (order lines 11-15, products 101-105). */
function five_products(): WC_Order {
    $items = [];
    for ($i = 1; $i <= 5; $i++) {
        $items[10 + $i] = line("Product $i", 1, 20.00, 100 + $i);
    }
    return tracked_order(1001, $items, 100.00);
}

/** The five Hyros sales of order 1001. $refunded: sale number => amount Hyros already shows. */
function five_sales(float $price = 20.0, array $refunded = []): array {
    $sales = [];
    for ($i = 1; $i <= 5; $i++) {
        $sales[] = sale("sle-$i", "\$woocommerce-product-$i-20", $price, $refunded[$i] ?? 0.0);
    }
    return $sales;
}

/** Order 490: Omni $3, Hyrolian $1.50, Sven $2, Test 1 x2 $2, shipping $6.99, total $15.49. */
function order_490(): WC_Order {
    return tracked_order(490, [
        31 => line('Omni', 1, 3.00, 488),
        32 => line('Hyrolian', 1, 1.50, 486),
        33 => line('Sven', 1, 2.00, 487),
        34 => line('Test 1', 2, 2.00, 485),
    ], 15.49);
}

/**
 * Order 490's sales. Hyros spread the shipping evenly into the sale prices
 * (+1.75 each: 4.75 / 3.25 / 3.75 / 3.75).
 *
 * @param float[] $refunded Amounts Hyros already shows, in the order Omni, Hyrolian, Sven, Test 1.
 */
function sales_490(array $refunded = []): array {
    return [
        sale('sle-omni', '$woocommerce-omni-3', 4.75, $refunded[0] ?? 0.0, '490'),
        sale('sle-hyro', '$woocommerce-hyrolian-15', 3.25, $refunded[1] ?? 0.0, '490'),
        sale('sle-sven', '$woocommerce-sven-2', 3.75, $refunded[2] ?? 0.0, '490'),
        sale('sle-test', '$woocommerce-test-1-1', 3.75, $refunded[3] ?? 0.0, '490'),
    ];
}

/** Refund 491 of order 490: Omni and Sven, $5.00. */
function refund_omni_and_sven(WC_Order $order): void {
    add_refund($order, 491, [41 => refund_line('Omni', 1, 3.00, 488, 31), 42 => refund_line('Sven', 1, 2.00, 487, 33)], 5.00);
}

/** Sale-level calls made so far: sale id => amount, formatted. */
function puts(): array {
    $out = [];
    foreach (Hyros_API::calls_to('refund_sales') as $call) {
        $out[$call[1][0]] = number_format($call[2], 2, '.', '');
    }
    ksort($out);
    return $out;
}

/** Order-level calls made so far: amounts, formatted. "0.00" is a call without an amount (full refund). */
function deletes(): array {
    return array_map(fn($call) => number_format($call[2], 2, '.', ''), Hyros_API::calls_to('send_refund'));
}

function recorded_total(WC_Order $order): float { return (float) $order->get_meta('_hyros_refunded_total'); }
function logged(string $event): bool { return in_array($event, Hyros_Logger::events(), true); }

// ------------------------- refund one product out of five

echo "\nRefund 1 of 5 products (\$20 of \$100) — must hit only that product's sale\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has(five_sales());
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('reports Hyros in sync', true, $result);
check('one sale-level call, for product 1, for its 20.00', ['sle-1' => '20.00'], puts());
check('no order-level call', [], deletes());
check('recorded total is 20.00', 20.0, recorded_total($order));
check('logged as refund_tracked', true, logged('refund_tracked'));

echo "\nThe same refund event again — nothing is sent twice\n";

Hyros_API::$calls = [];
check('still in sync', true, Hyros_Refunds::handle_refund(1001, 2001));
check('no API call at all', 0, count(Hyros_API::$calls));

// ------------------------- partial quantity, then a second refund of the same line

echo "\nRefund 2 of 5 units of one line — partial amount on that line's sale\n";

$order = tracked_order(1001, [11 => line('Bundle', 5, 100.00, 300)], 100.00);
add_refund($order, 2001, [21 => refund_line('Bundle', 2, 40.00, 300, 11)], 40.00);
hyros_has([sale('sle-q', '$woocommerce-bundle-20', 100.0)]);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('reports Hyros in sync', true, $result);
check('the sale is set to 40.00', ['sle-q' => '40.00'], puts());
check('no order-level call', [], deletes());

echo "\n...then 1 more unit of the same line — the sale is set to the cumulative 60.00\n";

Hyros_API::$calls = [];
add_refund($order, 2002, [22 => refund_line('Bundle', 1, 20.00, 300, 11)], 20.00);
hyros_has([sale('sle-q', '$woocommerce-bundle-20', 100.0, 40.0)]);
$result = Hyros_Refunds::handle_refund(1001, 2002);

check('reports Hyros in sync', true, $result);
// Hyros replaces a sale's refunded amount: sending only the new 20.00 would lose the first 40.00.
check('the sale is set to 60.00, not 20.00', ['sle-q' => '60.00'], puts());
check('no order-level call', [], deletes());
check('recorded total is 60.00', 60.0, recorded_total($order));

// ------------------------- product + shipping

echo "\nRefund \$20 product + \$5 shipping — shipping goes back to each sale, no order-level call\n";

// Each Hyros sale price is 21: the 20 product plus a 1.00 share of the 5.00 shipping.
$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 25.00);
hyros_has(five_sales(21.0));
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('reports Hyros in sync', true, $result);
check(
    'product 1 fully refunded, the others by their shipping share',
    ['sle-1' => '21.00', 'sle-2' => '1.00', 'sle-3' => '1.00', 'sle-4' => '1.00', 'sle-5' => '1.00'],
    puts()
);
// An order-level call would overwrite every sale with a price-proportional split of its amount.
check('no order-level call', [], deletes());
check('recorded total is the full 25.00', 25.0, recorded_total($order));

echo "\nRefund Omni + \$4 of shipping on order 490 — shipping is split evenly, not by price\n";

$order = order_490();
add_refund($order, 491, [41 => refund_line('Omni', 1, 3.00, 488, 31)], 7.00);
hyros_has(sales_490());
$result = Hyros_Refunds::handle_refund(490, 491);

check('reports Hyros in sync', true, $result);
check(
    'Omni 3.00 + 1.00, the other three 1.00 each',
    ['sle-hyro' => '1.00', 'sle-omni' => '4.00', 'sle-sven' => '1.00', 'sle-test' => '1.00'],
    puts()
);
check('no order-level call', [], deletes());

// ------------------------- sales not ingested yet

echo "\nHyros sales not ingested yet — retry scheduled, nothing sent\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has([]);
$result = Hyros_Refunds::handle_refund(1001, 2001);
$events = $GLOBALS['scheduled_events'];

check('not in sync yet', false, $result);
check('no refund call made', [[], []], [puts(), deletes()]);
check('one retry scheduled for the order', [[1001, 0]], array_column($events, 'args'));
check('one retry used', 1, $order->get_meta('_hyros_refund_attempts'));
check('nothing recorded', 0.0, recorded_total($order));

echo "\nRetries exhausted — the total is recorded order-wide so it is not lost\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has([]);
$order->meta['_hyros_refund_attempts'] = 3; // MAX_RETRIES used
$result = Hyros_Refunds::handle_refund(1001);

check('reports Hyros in sync (fallback)', true, $result);
check('order-level call with the total', ['20.00'], deletes());
check('no further retry scheduled', 0, count($GLOBALS['scheduled_events']));
check('retry counter cleared', '', $order->get_meta('_hyros_refund_attempts'));

// ------------------------- sales lookup fails

echo "\nGET /sales rejected (403, key lacks Get Sales) — order-level fallback immediately\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
Hyros_API::$sales_response = Hyros_API::sales_failed('Forbidden', 403, false);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('reports Hyros in sync (fallback)', true, $result);
check('order-level call with the total', ['20.00'], deletes());
check('no sale-level call', [], puts());

echo "\nGET /sales fails transiently (503) — retried, not recorded order-wide\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
Hyros_API::$sales_response = Hyros_API::sales_failed('Service Unavailable', 503, true);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not in sync yet', false, $result);
check('nothing sent', [[], []], [puts(), deletes()]);
check('one retry scheduled', 1, count($GLOBALS['scheduled_events']));

// ------------------------- amount-only refunds

echo "\nAmount-only refund (no line items) — order-level, sales never queried\n";

$order = five_products();
add_refund($order, 2001, [], 15.00);
hyros_has(five_sales());
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('reports Hyros in sync', true, $result);
check('order-level call with 15.00', ['15.00'], deletes());
check('sales never queried', 0, count(Hyros_API::calls_to('get_sales_for_email')));

echo "\n...then a second amount-only refund of 10.00 — the order is set to the cumulative 25.00\n";

Hyros_API::$calls = [];
add_refund($order, 2002, [], 10.00);
$result = Hyros_Refunds::handle_refund(1001, 2002);

check('reports Hyros in sync', true, $result);
// Hyros replaces the order's refunded amount: sending 10.00 would leave 10.00, not 25.00.
check('order-level call with 25.00, not 10.00', ['25.00'], deletes());
check('recorded total is 25.00', 25.0, recorded_total($order));

// ------------------------- two sales with the same tag

echo "\nTwo lines of the same product at the same price — each refund takes its own sale\n";

// Total 45: two lines of 20 plus 5 shipping, so refunding both lines is not a full refund.
$order = tracked_order(1001, [11 => line('Product 1', 1, 20.00, 101), 12 => line('Product 1', 1, 20.00, 101)], 45.00);
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 12)], 20.00);
hyros_has([sale('sle-a', '$woocommerce-product-1-20', 22.5), sale('sle-b', '$woocommerce-product-1-20', 22.5)]);
Hyros_Refunds::handle_refund(1001, 2001);
check('one of the two sales is refunded', ['sle-a' => '20.00'], puts());

Hyros_API::$calls = [];
add_refund($order, 2002, [22 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has([sale('sle-a', '$woocommerce-product-1-20', 22.5, 20.0), sale('sle-b', '$woocommerce-product-1-20', 22.5)]);
Hyros_Refunds::handle_refund(1001, 2002);
check('the second refund goes to the other sale; the first is left alone', ['sle-b' => '20.00'], puts());

echo "\nTwo lines of the same product at different prices — refund hits the right one\n";

$order = tracked_order(1001, [11 => line('Gift Card', 1, 10.00, 700), 12 => line('Gift Card', 1, 25.00, 700)], 35.00);
add_refund($order, 2001, [21 => refund_line('Gift Card', 1, 10.00, 700, 11)], 10.00);
hyros_has([sale('sle-10', '$woocommerce-gift-card-10', 10.0), sale('sle-25', '$woocommerce-gift-card-25', 25.0)]);
Hyros_Refunds::handle_refund(1001, 2001);

check('the 10.00 line\'s sale is refunded', ['sle-10' => '10.00'], puts());
check('no order-level call', [], deletes());

// ------------------------- order 490 regression

echo "\nOrder 490 regression — refund \$5 of items, Hyros sales carry shipping shares\n";

$order = order_490();
refund_omni_and_sven($order);
hyros_has(sales_490());
$result = Hyros_Refunds::handle_refund(490, 491);

check('reports Hyros in sync', true, $result);
// The exact WC cash per line, not the sale price that includes a shipping share.
check('Omni 3.00 (not 4.75) and Sven 2.00 (not 3.75)', ['sle-omni' => '3.00', 'sle-sven' => '2.00'], puts());
check('no order-level call (no shipping was refunded)', [], deletes());

// ------------------------- a sale-level call fails transiently

echo "\nOne of two sale-level calls times out — retried, never recorded order-wide\n";

$order = order_490();
refund_omni_and_sven($order);
hyros_has(sales_490());
Hyros_API::$sale_results = ['sle-sven' => Hyros_API::failed('cURL error 28: timed out', true)];
$result = Hyros_Refunds::handle_refund(490, 491);

check('not in sync yet', false, $result);
check('no order-level call', [], deletes());
check('nothing recorded as done', 0.0, recorded_total($order));
check('one retry scheduled', 1, count($GLOBALS['scheduled_events']));
check('logged as refund_retry_scheduled', true, logged('refund_retry_scheduled'));

echo "\n...the retry, once Hyros shows Omni's refund, only sets Sven\n";

pop_scheduled();
Hyros_API::$calls        = [];
Hyros_API::$sale_results = [];
hyros_has(sales_490([3.0]));
$result = Hyros_Refunds::handle_refund(490);

check('now in sync', true, $result);
check('only Sven\'s sale is set', ['sle-sven' => '2.00'], puts());
check('no order-level call', [], deletes());
check('recorded total equals the 5.00 refunded', 5.0, recorded_total($order));
check('retry counter cleared', '', $order->get_meta('_hyros_refund_attempts'));

echo "\nA retry before Hyros shows the first attempt re-sends the same absolute amounts\n";

$order = order_490();
refund_omni_and_sven($order);
$order->meta['_hyros_refund_attempts'] = 1;
hyros_has(sales_490()); // Hyros is asynchronous: Omni still shows 0
Hyros_Refunds::handle_refund(490);

// Setting 3.00 twice is still 3.00 — nothing is double-counted.
check('Omni is set to 3.00 again, Sven to 2.00', ['sle-omni' => '3.00', 'sle-sven' => '2.00'], puts());

// ------------------------- a sale-level call is rejected

echo "\nOne sale-level call is rejected (400) — the total is recorded order-wide instead\n";

$order = order_490();
refund_omni_and_sven($order);
hyros_has(sales_490());
Hyros_API::$sale_results = ['sle-sven' => Hyros_API::failed('Bad Request', false, 0, 400)];
$result = Hyros_Refunds::handle_refund(490, 491);

check('reports Hyros in sync (fallback)', true, $result);
check('one order-level call with the whole 5.00', ['5.00'], deletes());
check('recorded total equals the 5.00 refunded', 5.0, recorded_total($order));

echo "\n...then Hyrolian is refunded too — the order total is set again, nothing counted twice\n";

// The order-level call left a share of the 5.00 on every sale, including Test 1,
// which has no refund of its own. A sale-level call cannot clear that share.
Hyros_API::reset();
add_refund($order, 492, [43 => refund_line('Hyrolian', 1, 1.50, 486, 32)], 1.50);
hyros_has(sales_490([1.53, 1.05, 1.21, 1.21]));
$result = Hyros_Refunds::handle_refund(490, 492);

check('reports Hyros in sync', true, $result);
check('no sale-level call', [], puts());
check('order-level call with the cumulative 6.50', ['6.50'], deletes());
check('recorded total is 6.50', 6.5, recorded_total($order));

// ------------------------- order-level call fails

echo "\nOrder-level call rejected (400) — reported as failed, never as recorded\n";

$order = five_products();
add_refund($order, 2001, [], 15.00);
Hyros_API::$refund_results = [Hyros_API::failed('Bad Request', false, 0, 400)];
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not reported as in sync', false, $result);
check('nothing recorded', 0.0, recorded_total($order));
check('no retry for a rejected call', 0, count($GLOBALS['scheduled_events']));
check('logged as refund_failed', true, logged('refund_failed'));

echo "\nOrder-level call hits a 429 — retried after the Retry-After Hyros asked for\n";

$order = five_products();
add_refund($order, 2001, [], 60.00);
Hyros_API::$refund_results = [Hyros_API::failed('You have reached the limit of api requests', true, 42, 429)];
$result = Hyros_Refunds::handle_refund(1001, 2001);
$events = $GLOBALS['scheduled_events'];

check('not in sync yet', false, $result);
check('nothing recorded', 0.0, recorded_total($order));
check('one retry scheduled for the order', [[1001, 0]], array_column($events, 'args'));
check('retry waits the 42s from Retry-After', true, abs(($events[0]['delay'] ?? 0) - 42) <= 1);

pop_scheduled();
Hyros_API::$calls = [];
$result = Hyros_Refunds::handle_refund(1001);

check('the retry records it', true, $result);
check('order-level call for the 60.00', ['60.00'], deletes());
check('recorded total is 60.00', 60.0, recorded_total($order));

// ------------------------- a line refund followed by an amount-only refund

echo "\nOne product refunded, then \$40 without lines — the \$40 lands on the other sales\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
add_refund($order, 2002, [], 40.00);
$order->meta['_hyros_refunded_total'] = '20';
hyros_has(five_sales(20.0, [1 => 20.0]));
$result = Hyros_Refunds::handle_refund(1001, 2002);

check('reports Hyros in sync', true, $result);
check(
    'the four other sales get 10.00 each; product 1 is not pushed above its price',
    ['sle-2' => '10.00', 'sle-3' => '10.00', 'sle-4' => '10.00', 'sle-5' => '10.00'],
    puts()
);
check('no order-level call', [], deletes());
check('recorded total is 60.00', 60.0, recorded_total($order));

// ------------------------- full refunds

echo "\nOne product refunded, then the rest of the order — one full-refund call\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
add_refund($order, 2002, [], 80.00);
$order->meta['_hyros_refunded_total'] = '20';
hyros_has(five_sales(20.0, [1 => 20.0]));
$result = Hyros_Refunds::handle_refund(1001);

check('reports Hyros in sync', true, $result);
// Without an amount Hyros marks every sale of the order as fully refunded.
check('one order-level call without an amount', ['0.00'], deletes());
check('no sale-level call, sales never queried', [[], 0], [puts(), count(Hyros_API::calls_to('get_sales_for_email'))]);
check('recorded total is 100.00', 100.0, recorded_total($order));

Hyros_API::$calls = [];
check('a second run is in sync', true, Hyros_Refunds::handle_refund(1001));
check('and sends nothing', 0, count(Hyros_API::$calls));

echo "\nStatus set to refunded before WooCommerce wrote its refund record — still a full refund\n";

$order = five_products();
$order->status = 'refunded';
$result = Hyros_Refunds::handle_refund(1001);

check('reports Hyros in sync', true, $result);
check('one order-level call without an amount', ['0.00'], deletes());
check('recorded total is the order total', 100.0, recorded_total($order));

echo "\nFull refund hits a 503 — retried, then recorded\n";

$order = five_products();
add_refund($order, 2001, [], 100.00);
Hyros_API::$refund_results = [Hyros_API::failed('Service Unavailable', true, 0, 503)];
$result = Hyros_Refunds::handle_refund(1001);

check('not in sync yet', false, $result);
check('one retry scheduled', 1, count($GLOBALS['scheduled_events']));

pop_scheduled();
Hyros_API::$calls = [];
check('the retry records it', true, Hyros_Refunds::handle_refund(1001));
check('one order-level call without an amount', ['0.00'], deletes());

// ------------------------- decimal price, tax, and more refunded than Hyros recorded

echo "\nDecimal price with tax — the tag still matches and the tax is part of the amount\n";

// Line: 89.42 before discount, 76.01 after, + 17.48 tax. Shipping 11.37 + 2.62 tax.
// Hyros recorded 104.86 for the sale: the shipping tax was never sent.
$order = tracked_order(1001, [11 => new WC_Order_Item_Product('Silver Bracelet', 1, 89.42, 76.01, 17.48, 900)], 107.48);
add_refund($order, 2001, [21 => new WC_Order_Item_Product('Silver Bracelet', -1, -89.42, -76.01, -17.48, 900, 0, ['_refunded_item_id' => 11])], 93.49);
// The plugin sent "$woocommerce-silver-bracelet-89.42"; Hyros returns it without the decimal point.
hyros_has([sale('sle-bracelet', '$woocommerce-silver-bracelet-8942', 104.86)]);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('reports Hyros in sync', true, $result);
check('the sale is matched and set to 76.01 + 17.48', ['sle-bracelet' => '93.49'], puts());
check('no order-level call', [], deletes());

echo "\n...then \$12 more, past what Hyros recorded — the sale is capped at its price\n";

Hyros_API::$calls = [];
add_refund($order, 2002, [], 12.00); // 105.49 refunded of 107.48
hyros_has([sale('sle-bracelet', '$woocommerce-silver-bracelet-8942', 104.86, 93.49)]);
$result = Hyros_Refunds::handle_refund(1001, 2002);

check('reports Hyros in sync', true, $result);
check('the sale is set to its full 104.86, not 105.49', ['sle-bracelet' => '104.86'], puts());
check('no order-level call', [], deletes());
check('recorded total is what WooCommerce refunded', 105.49, recorded_total($order));

// ------------------------- locking

echo "\nRefund lock held by another request — nothing sent, short retry scheduled\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has(five_sales());
$GLOBALS['options']['hyros_woo_refund_lock_1001'] = time();
$result = Hyros_Refunds::handle_refund(1001, 2001);
$events = $GLOBALS['scheduled_events'];

check('not in sync', false, $result);
check('no API call at all', 0, count(Hyros_API::$calls));
check('one retry scheduled', 1, count($events));
check('retry is about a minute away', true, abs(($events[0]['delay'] ?? 0) - 60) <= 1);

echo "\nThe lock is released after a normal run\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has(five_sales());
Hyros_Refunds::handle_refund(1001, 2001);
check('no refund lock left behind', false, array_key_exists('hyros_woo_refund_lock_1001', $GLOBALS['options']));

// ------------------------- refund arrives before the sale was tracked

echo "\nRefund before the sale is tracked — queued, then sent once the sale is tracked\n";

$order = five_products();
add_refund($order, 2001, [21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00);
hyros_has(five_sales());
unset($order->meta['_hyros_sale_tracked']);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not in sync', false, $result);
check('no API call at all', 0, count(Hyros_API::$calls));
check('one refund queued', 1, count((array) $order->get_meta('_hyros_pending_refunds')));

$order->meta['_hyros_sale_tracked'] = 'yes';
Hyros_Refunds::flush_pending_refunds($order);

check('queue emptied', '', $order->get_meta('_hyros_pending_refunds'));
check('the refund was sent at sale level', ['sle-1' => '20.00'], puts());
check('recorded total is 20.00', 20.0, recorded_total($order));

finish();
