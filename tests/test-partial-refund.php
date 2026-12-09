<?php
/**
 * Regression tests for Hyros_Refunds::handle_refund().
 *
 * WC partial refunds are matched to individual Hyros sales by product tag
 * (PUT /sales?isRefunded=true) instead of being smeared across every product
 * by the order-level DELETE /orders?refundedAmount call. Whatever part of a
 * refund Hyros did not accept is retried on its own — an amount Hyros already
 * has is never sent twice. Run with: php tests/test-partial-refund.php
 *
 * No PHPUnit: the plugin has no test dependencies and this must stay runnable
 * from a bare PHP CLI.
 */

require_once __DIR__ . '/fakes.php';

// -------------------------------------------------------------------- helpers

function sale(string $id, string $tag, int $qty, float $price, float $refunded = 0.0, string $order_id = '1001'): array {
    return [
        'id'       => $id,
        'orderId'  => $order_id,
        'quantity' => $qty,
        'price'    => ['price' => $price, 'refunded' => $refunded],
        'product'  => ['tag' => $tag, 'name' => 'x'],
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

/** Register a tracked order with one refund and reset every fake. */
function register(WC_Order $order, WC_Order_Refund $refund, array $sales): WC_Order {
    $order->meta['_hyros_sale_tracked'] = 'yes';
    $order->refunds                     = [$refund];
    $order->total_refunded              = abs($refund->get_total());

    $GLOBALS['order_registry']   = [$order->get_id() => $order, $refund->get_id() => $refund];
    $GLOBALS['scheduled_events'] = [];
    reset_options();
    Hyros_Logger::$entries = [];
    Hyros_API::reset();
    Hyros_API::$sales_response = Hyros_API::sales_found($sales);
    return $order;
}

/** Tracked 5-product order 1001 (5 x $20) with refund 2001. Order lines have item ids 11-15. */
function scenario(array $refund_items, float $refund_total, array $sales): WC_Order {
    $items = [];
    for ($i = 1; $i <= 5; $i++) {
        $items[10 + $i] = line("Product $i", 1, 20.00, 100 + $i);
    }
    return register(new WC_Order(1001, $items, 100.00), new WC_Order_Refund(2001, $refund_items, -$refund_total), $sales);
}

function five_sales(): array {
    $sales = [];
    for ($i = 1; $i <= 5; $i++) {
        $sales[] = sale("sle-$i", "\$woocommerce-product-$i-20", 1, 20.0);
    }
    return $sales;
}

/** Order 490: shipping distributed into the Hyros sale prices. Refund 491 returns Omni + Sven. */
function order_490(): WC_Order {
    // WC: Omni $3, Hyrolian $1.50, Sven $2, Test 1 x2 $2, shipping $6.99, total $15.49.
    // Hyros distributed the shipping into the sale prices (4.75 / 3.25 / 3.75 / 3.75).
    $order = new WC_Order(490, [
        31 => line('Omni', 1, 3.00, 488),
        32 => line('Hyrolian', 1, 1.50, 486),
        33 => line('Sven', 1, 2.00, 487),
        34 => line('Test 1', 2, 2.00, 485),
    ], 15.49);
    $refund = new WC_Order_Refund(491, [
        41 => refund_line('Omni', 1, 3.00, 488, 31),
        42 => refund_line('Sven', 1, 2.00, 487, 33),
    ], -5.00);
    return register($order, $refund, sales_490());
}

function sales_490(float $omni_refunded = 0.0): array {
    return [
        sale('sle-omni', '$woocommerce-omni-3', 1, 4.75, $omni_refunded, '490'),
        sale('sle-hyro', '$woocommerce-hyrolian-1.5', 1, 3.25, 0.0, '490'),
        sale('sle-sven', '$woocommerce-sven-2', 1, 3.75, 0.0, '490'),
        sale('sle-test', '$woocommerce-test-1-1', 2, 3.75, 0.0, '490'),
    ];
}

function recorded_total(WC_Order $order): float { return (float) $order->get_meta('_hyros_refunded_total'); }
function processed_ids(WC_Order $order): array { return (array) ($order->get_meta('_hyros_refund_event_ids') ?: []); }

// ------------------------- case 1: refund one product out of five

echo "\nRefund 1 of 5 products (\$20 of \$100) — must hit only that product's sale\n";

$order  = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, five_sales());
$result = Hyros_Refunds::handle_refund(1001, 2001);
$puts   = Hyros_API::calls_to('refund_sales');

check('reports the refund as recorded', true, $result);
check('exactly one PUT /sales call', 1, count($puts));
check('the refunded sale is product 1', ['sle-1'], $puts[0][1] ?? []);
// Hyros sale prices include the distributed shipping share, so the exact WC
// cash amount must always be sent; an amount-less refund would also return
// shipping the customer never got back (order 490 regression).
check('full-line refund sends the exact WC cash amount', 20.0, $puts[0][2] ?? -1);
check('no order-level DELETE call (no remainder)', 0, count(Hyros_API::calls_to('send_refund')));
check('refund id stored as processed', [2001], processed_ids($order));
check('recorded total is 20.00', 20.0, recorded_total($order));
check('no progress record left behind', '', $order->get_meta('_hyros_refund_progress'));
check('logged as refund_tracked', true, in_array('refund_tracked', Hyros_Logger::events(), true));

echo "\nThe same refund event again — must not be sent twice\n";

Hyros_API::$calls = [];
$result = Hyros_Refunds::handle_refund(1001, 2001);
check('still reported as recorded', true, $result);
check('no API call at all', 0, count(Hyros_API::$calls));

// ------------------------- case 2: refund 2 units of a qty-5 line (partial amount)

echo "\nRefund 2 of 5 units of one qty-5 line — partial amount on one sale\n";

$order = register(
    new WC_Order(1001, [11 => line('Bundle', 5, 100.00, 300)], 100.00),
    new WC_Order_Refund(2001, [21 => refund_line('Bundle', 2, 40.00, 300, 11)], -40.00),
    [sale('sle-q', '$woocommerce-bundle-20', 5, 100.0)]
);
$result = Hyros_Refunds::handle_refund(1001, 2001);
$puts   = Hyros_API::calls_to('refund_sales');

check('reports the refund as recorded', true, $result);
check('one PUT /sales call', 1, count($puts));
check('partial amount forwarded', 40.00, $puts[0][2] ?? -1);
check('no order-level DELETE', 0, count(Hyros_API::calls_to('send_refund')));

// ------------------------- case 3: refund includes shipping — remainder goes order-level

echo "\nRefund \$20 product + \$5 shipping — remainder \$5 goes order-level\n";

$order  = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 25.00, five_sales());
$result = Hyros_Refunds::handle_refund(1001, 2001);
$dels   = Hyros_API::calls_to('send_refund');

check('reports the refund as recorded', true, $result);
check('one order-level DELETE for the remainder', 1, count($dels));
check('remainder amount is 5.00', 5.00, $dels[0][2] ?? -1);
check('recorded total is the full 25.00', 25.0, recorded_total($order));

// ------------------------- case 4: sales not ingested yet — retry, send nothing

echo "\nHyros sales not ingested yet — must schedule a retry and send nothing\n";

$order  = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, []);
$result = Hyros_Refunds::handle_refund(1001, 2001);
$events = $GLOBALS['scheduled_events'];

check('not recorded yet', false, $result);
check('no refund calls made', 0, count(Hyros_API::calls_to('refund_sales')) + count(Hyros_API::calls_to('send_refund')));
check('one retry scheduled', 1, count($events));
check('retry targets this order and refund', [1001, 2001], $events[0]['args'] ?? []);
check('refund not marked processed', [], processed_ids($order));
check('one retry used', 1, $order->get_meta('_hyros_refund_progress')[2001]['attempts'] ?? -1);

// ------------------------- case 5: retries exhausted — falls back to order-level

echo "\nRetries exhausted — falls back to DELETE ?refundedAmount so nothing is lost\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, []);
$order->meta['_hyros_refund_progress'] = [2001 => ['applied' => 0.0, 'lines' => [], 'attempts' => 3]]; // MAX_RETRIES used
$result = Hyros_Refunds::handle_refund(1001, 2001);
$dels   = Hyros_API::calls_to('send_refund');

check('reports the refund as recorded (fallback)', true, $result);
check('order-level DELETE with the full amount', 20.00, $dels[0][2] ?? -1);
check('no further retry scheduled', 0, count($GLOBALS['scheduled_events']));

// ------------------------- case 6: sales lookup rejected (e.g. key lacks Get Sales role)

echo "\nGET /sales rejected (403) — falls back to order-level refund immediately\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, []);
Hyros_API::$sales_response = Hyros_API::sales_failed('Forbidden', 403, false);
$result = Hyros_Refunds::handle_refund(1001, 2001);
$dels   = Hyros_API::calls_to('send_refund');

check('reports the refund as recorded (fallback)', true, $result);
check('order-level DELETE with the full amount', 20.00, $dels[0][2] ?? -1);
check('no PUT /sales attempted', 0, count(Hyros_API::calls_to('refund_sales')));

echo "\nGET /sales fails transiently (503) — retried, not smeared order-wide\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, []);
Hyros_API::$sales_response = Hyros_API::sales_failed('Service Unavailable', 503, true);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not recorded yet', false, $result);
check('nothing sent order-wide', 0, count(Hyros_API::calls_to('send_refund')));
check('one retry scheduled', 1, count($GLOBALS['scheduled_events']));

// ------------------------- case 7: amount-only refund (no line items)

echo "\nAmount-only refund (no line items) — straight to order-level\n";

$order  = scenario([], 15.00, five_sales());
$result = Hyros_Refunds::handle_refund(1001, 2001);
$dels   = Hyros_API::calls_to('send_refund');

check('reports the refund as recorded', true, $result);
check('order-level DELETE with the amount', 15.00, $dels[0][2] ?? -1);
check('sales never queried', 0, count(Hyros_API::calls_to('get_sales_for_email')));

// ------------------------- case 8: already-refunded sale is skipped

echo "\nSecond refund of the same product — must pick the un-refunded sale\n";

$order = scenario(
    [21 => refund_line('Product 1', 1, 20.00, 101, 11)],
    20.00,
    [
        sale('sle-old', '$woocommerce-product-1-20', 1, 20.0, 20.0), // refunded earlier
        sale('sle-new', '$woocommerce-product-1-20', 1, 20.0),
    ]
);
Hyros_Refunds::handle_refund(1001, 2001);
$puts = Hyros_API::calls_to('refund_sales');

check('refunds the un-refunded duplicate', ['sle-new'], $puts[0][1] ?? []);

echo "\nThe product's only sale already carries a refund — amount goes order-wide\n";

$order = register(
    new WC_Order(1001, [11 => line('Bundle', 5, 100.00, 300)], 100.00),
    new WC_Order_Refund(2001, [21 => refund_line('Bundle', 1, 20.00, 300, 11)], -20.00),
    [sale('sle-q', '$woocommerce-bundle-20', 5, 100.0, 40.0)] // 2 units refunded earlier
);
$result = Hyros_Refunds::handle_refund(1001, 2001);
$dels   = Hyros_API::calls_to('send_refund');

check('reports the refund as recorded', true, $result);
check('the refunded sale is not touched again', 0, count(Hyros_API::calls_to('refund_sales')));
check('the 20.00 is recorded order-wide', 20.00, $dels[0][2] ?? -1);

// ------------------------- case 9: order 490 regression — shipping distributed into sale prices

echo "\nOrder 490 regression — refund \$5 of items, Hyros sales carry shipping shares\n";

$order  = order_490();
$result = Hyros_Refunds::handle_refund(490, 491);
$puts   = Hyros_API::calls_to('refund_sales');

check('reports the refund as recorded', true, $result);
check('two PUT /sales calls (one per refunded line)', 2, count($puts));
check('Omni refunded exactly its 3.00 cash, not its 4.75 sale price', 3.00, $puts[0][2] ?? -1);
check('Sven refunded exactly its 2.00 cash, not its 3.75 sale price', 2.00, $puts[1][2] ?? -1);
check('total sent to Hyros equals the 5.00 the customer got back', 5.00, ($puts[0][2] ?? 0) + ($puts[1][2] ?? 0));
check('no order-level DELETE (no shipping was refunded)', 0, count(Hyros_API::calls_to('send_refund')));

// ------------------------- case 10: one sale-level call fails transiently

echo "\nOne of two sale-level calls times out — only that line is retried, nothing is double-counted\n";

$order = order_490();
Hyros_API::$sale_results = ['sle-sven' => Hyros_API::failed('cURL error 28: timed out', true)];
$result = Hyros_Refunds::handle_refund(490, 491);

check('not fully recorded yet', false, $result);
check('NO order-level DELETE for the whole amount', 0, count(Hyros_API::calls_to('send_refund')));
check('recorded total is only the 3.00 Hyros accepted', 3.0, recorded_total($order));
check('refund not marked processed', [], processed_ids($order));
check('one retry scheduled', 1, count($GLOBALS['scheduled_events']));
check('logged as refund_retry_scheduled', true, in_array('refund_retry_scheduled', Hyros_Logger::events(), true));

echo "\n...the retry sends only the line that failed\n";

pop_scheduled();
Hyros_API::$calls          = [];
Hyros_API::$sale_results   = [];
Hyros_API::$sales_response = Hyros_API::sales_found(sales_490(3.0)); // Omni's refund has landed
$result = Hyros_Refunds::handle_refund(490, 491);
$puts   = Hyros_API::calls_to('refund_sales');

check('now fully recorded', true, $result);
check('exactly one PUT /sales call', 1, count($puts));
check('it is Sven\'s sale', ['sle-sven'], $puts[0][1] ?? []);
check('for Sven\'s 2.00', 2.00, $puts[0][2] ?? -1);
check('no order-level DELETE', 0, count(Hyros_API::calls_to('send_refund')));
check('recorded total equals the 5.00 refunded', 5.0, recorded_total($order));
check('refund marked processed', [491], processed_ids($order));
check('progress record cleared', '', $order->get_meta('_hyros_refund_progress'));

// ------------------------- case 11: one sale-level call is rejected outright

echo "\nOne sale-level call is rejected (400) — only that line's amount goes order-wide\n";

$order = order_490();
Hyros_API::$sale_results = ['sle-sven' => Hyros_API::failed('Bad Request', false, 0, 400)];
$result = Hyros_Refunds::handle_refund(490, 491);
$dels   = Hyros_API::calls_to('send_refund');

check('reports the refund as recorded', true, $result);
check('one order-level DELETE', 1, count($dels));
check('for the rejected line\'s 2.00, not the whole 5.00', 2.00, $dels[0][2] ?? -1);
check('recorded total equals the 5.00 refunded', 5.0, recorded_total($order));

// ------------------------- case 12: the shipping remainder fails transiently

echo "\nSale-level succeeds, the \$5 remainder fails transiently — remainder is retried, not dropped\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 25.00, five_sales());
Hyros_API::$refund_results = [Hyros_API::failed('Service Unavailable', true, 0, 503)];
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not fully recorded yet', false, $result);
check('recorded total is 20.00, not 25.00', 20.0, recorded_total($order));
check('refund not marked processed', [], processed_ids($order));
check('one retry scheduled', 1, count($GLOBALS['scheduled_events']));

echo "\n...the retry sends only the remainder\n";

pop_scheduled();
Hyros_API::$calls = [];
$result = Hyros_Refunds::handle_refund(1001, 2001);
$dels   = Hyros_API::calls_to('send_refund');

check('now fully recorded', true, $result);
check('the product\'s sale is not refunded again', 0, count(Hyros_API::calls_to('refund_sales')));
check('one order-level DELETE', 1, count($dels));
check('for the 5.00 remainder', 5.00, $dels[0][2] ?? -1);
check('recorded total is 25.00', 25.0, recorded_total($order));
check('refund marked processed', [2001], processed_ids($order));

// ------------------------- case 13: the remainder is rejected for good

echo "\nThe remainder is rejected (400) — reported as failed, never as recorded\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 25.00, five_sales());
Hyros_API::$refund_results = [Hyros_API::failed('Bad Request', false, 0, 400)];
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not reported as recorded', false, $result);
check('recorded total is 20.00, not 25.00', 20.0, recorded_total($order));
check('refund not marked processed', [], processed_ids($order));
check('no retry for a rejected call', 0, count($GLOBALS['scheduled_events']));
check('logged as refund_failed', true, in_array('refund_failed', Hyros_Logger::events(), true));

// ------------------------- case 14: full refund fails transiently, honours Retry-After

echo "\nFull refund hits a 429 — retried after the Retry-After Hyros asked for\n";

$order = scenario([], 100.00, five_sales());
Hyros_API::$refund_results = [Hyros_API::failed('You have reached the limit of api requests', true, 42, 429)];
$result = Hyros_Refunds::handle_refund(1001);
$events = $GLOBALS['scheduled_events'];

check('not recorded yet', false, $result);
check('recorded total stays 0', 0.0, recorded_total($order));
check('one retry scheduled', 1, count($events));
check('retry targets the full refund (refund id 0)', [1001, 0], $events[0]['args'] ?? []);
check('retry waits the 42s from Retry-After', true, abs(($events[0]['delay'] ?? 0) - 42) <= 1);

echo "\n...and the retry records it\n";

pop_scheduled();
Hyros_API::$calls = [];
$result = Hyros_Refunds::handle_refund(1001, 0);
$dels   = Hyros_API::calls_to('send_refund');

check('now recorded', true, $result);
check('order-level DELETE for the full 100.00', 100.00, $dels[0][2] ?? -1);
check('recorded total is 100.00', 100.0, recorded_total($order));

// ------------------------- case 15: full refund while a partial refund is still pending a retry

echo "\nOrder fully refunded while a partial refund still waits for its retry — no double count\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 25.00, five_sales());
$order->meta['_hyros_refunded_total']  = '20';
$order->meta['_hyros_refund_progress'] = [2001 => ['applied' => 20.0, 'lines' => [21], 'attempts' => 1]];
$order->total_refunded                 = 100.00;
$result = Hyros_Refunds::handle_refund(1001);
$dels   = Hyros_API::calls_to('send_refund');

check('full refund recorded', true, $result);
check('only the 80.00 Hyros does not have yet is sent', 80.00, $dels[0][2] ?? -1);
check('recorded total is 100.00', 100.0, recorded_total($order));
check('the pending partial refund is now covered', [2001], processed_ids($order));

Hyros_API::$calls = [];
$result = Hyros_Refunds::handle_refund(1001, 2001); // its retry fires afterwards
check('the late retry reports recorded', true, $result);
check('and sends nothing', 0, count(Hyros_API::$calls));

// ------------------------- case 16: two order lines of the same product

echo "\nTwo lines of the same product at different prices — refund hits the right one\n";

$order = register(
    new WC_Order(1001, [11 => line('Gift Card', 1, 10.00, 700), 12 => line('Gift Card', 1, 25.00, 700)], 35.00),
    new WC_Order_Refund(2001, [21 => refund_line('Gift Card', 1, 10.00, 700, 11)], -10.00),
    [sale('sle-10', '$woocommerce-gift-card-10', 1, 10.0), sale('sle-25', '$woocommerce-gift-card-25', 1, 25.0)]
);
Hyros_Refunds::handle_refund(1001, 2001);
$puts = Hyros_API::calls_to('refund_sales');

check('the 10.00 line\'s sale is refunded', ['sle-10'], $puts[0][1] ?? []);
check('no order-level DELETE', 0, count(Hyros_API::calls_to('send_refund')));

// ------------------------- case 16b: Hyros returns the tag without the price's decimal point

echo "\nDecimal price — Hyros returns the tag without the decimal point, still matched\n";

$order = register(
    new WC_Order(1001, [11 => line('Silver Bracelet', 1, 89.42, 800), 12 => line('Greeting Card', 1, 8.12, 801)], 97.54),
    new WC_Order_Refund(2001, [21 => refund_line('Silver Bracelet', 1, 89.42, 800, 11)], -89.42),
    // The plugin sent "$woocommerce-silver-bracelet-89.42"; GET /sales returns it as below.
    [sale('sle-bracelet', '$woocommerce-silver-bracelet-8942', 1, 89.42), sale('sle-card', '$woocommerce-greeting-card-812', 1, 8.12)]
);
$result = Hyros_Refunds::handle_refund(1001, 2001);
$puts   = Hyros_API::calls_to('refund_sales');

check('reports the refund as recorded', true, $result);
check('the product\'s own sale is refunded', ['sle-bracelet'], $puts[0][1] ?? []);
check('not smeared order-wide', 0, count(Hyros_API::calls_to('send_refund')));

// ------------------------- case 17: another request is already reporting a refund for the order

echo "\nRefund lock held by another request — nothing sent, short retry scheduled\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, five_sales());
$GLOBALS['options']['hyros_woo_refund_lock_1001'] = time();
$result = Hyros_Refunds::handle_refund(1001, 2001);
$events = $GLOBALS['scheduled_events'];

check('not recorded', false, $result);
check('no API call at all', 0, count(Hyros_API::$calls));
check('one retry scheduled', 1, count($events));
check('retry is about a minute away', true, abs(($events[0]['delay'] ?? 0) - 60) <= 1);

echo "\nThe lock is released after a normal run\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, five_sales());
Hyros_Refunds::handle_refund(1001, 2001);
check('no refund lock left behind', false, array_key_exists('hyros_woo_refund_lock_1001', $GLOBALS['options']));

// ------------------------- case 18: refund arrives before the sale was tracked

echo "\nRefund before the sale is tracked — queued, then sent once the sale is tracked\n";

$order = scenario([21 => refund_line('Product 1', 1, 20.00, 101, 11)], 20.00, five_sales());
unset($order->meta['_hyros_sale_tracked']);
$result = Hyros_Refunds::handle_refund(1001, 2001);

check('not recorded', false, $result);
check('no API call at all', 0, count(Hyros_API::$calls));
check('one refund queued', 1, count((array) $order->get_meta('_hyros_pending_refunds')));

$order->meta['_hyros_sale_tracked'] = 'yes';
Hyros_Refunds::flush_pending_refunds($order);

check('queue emptied', '', $order->get_meta('_hyros_pending_refunds'));
check('the refund was sent at sale level', 1, count(Hyros_API::calls_to('refund_sales')));
check('refund marked processed', [2001], processed_ids($order));

finish();
