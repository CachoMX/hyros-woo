<?php
/**
 * Tests for the "Order values" settings (Hyros_Order_Values) and for what they
 * make Hyros_Tracker::send_sale() put in the POST /orders payload.
 *
 * The rule that matters most: a store that changes nothing keeps sending
 * exactly what it sent before the setting existed.
 * Run with: php tests/test-order-values.php
 */

require_once __DIR__ . '/fakes.php';

// ------------------------- settings: defaults and sanitising

echo "\nNo settings stored — every option is at its default\n";

reset_options();
$defaults = Hyros_Order_Values::defaults();

check('from_options() gives the defaults', $defaults, Hyros_Order_Values::from_options()->to_array());
check('and reports itself as default', true, Hyros_Order_Values::from_options()->is_default());
check('a stored non-array option gives the defaults', $defaults, (new Hyros_Order_Values('garbage'))->to_array());

echo "\nValid settings are kept\n";

$valid = [
    'shipping_tax'       => 'in_shipping',
    'shipping_adjust'    => ['type' => 'percent', 'value' => 23.0],
    'cogs_tax'           => 'remove_tax',
    'cogs_adjust'        => ['type' => 'fixed', 'value' => -0.5],
    'processing_percent' => 1.5,
    'processing_fixed'   => 1.0,
    'free_shipping_cost' => 8.5,
];
check('sanitize() returns them unchanged', $valid, Hyros_Order_Values::sanitize($valid));
check('and they are not the defaults', false, (new Hyros_Order_Values($valid))->is_default());

echo "\nPosted values arrive as strings\n";

$posted = Hyros_Order_Values::sanitize([
    'shipping_tax'       => 'in_shipping',
    'shipping_adjust'    => ['type' => 'percent', 'value' => '23'],
    'cogs_adjust'        => ['type' => 'fixed', 'value' => '1,25'],
    'processing_percent' => ' 2.9 ',
    'processing_fixed'   => '0.30',
]);
check('a numeric string becomes a number', ['type' => 'percent', 'value' => 23.0], $posted['shipping_adjust']);
check('a decimal comma is accepted', ['type' => 'fixed', 'value' => 1.25], $posted['cogs_adjust']);
check('surrounding spaces are ignored', 2.9, $posted['processing_percent']);
check('processing fixed amount', 0.3, $posted['processing_fixed']);

echo "\nInvalid input never reaches the stored settings\n";

$bad = Hyros_Order_Values::sanitize([
    'shipping_tax'       => 'gross',
    'shipping_adjust'    => ['type' => 'multiply', 'value' => 5],
    'cogs_tax'           => ['remove_tax'],
    'cogs_adjust'        => 'percent',
    'processing_percent' => 'abc',
    'processing_fixed'   => -3,
]);
check('all of it falls back to the defaults', $defaults, $bad);

check('a percentage above 1000 is clamped', 1000.0,
    Hyros_Order_Values::sanitize(['shipping_adjust' => ['type' => 'percent', 'value' => '5000']])['shipping_adjust']['value']);
check('a percentage below -100 is clamped', -100.0,
    Hyros_Order_Values::sanitize(['cogs_adjust' => ['type' => 'percent', 'value' => -250]])['cogs_adjust']['value']);
check('a non-numeric adjustment value is no adjustment', ['type' => 'none', 'value' => 0.0],
    Hyros_Order_Values::sanitize(['shipping_adjust' => ['type' => 'percent', 'value' => 'lots']])['shipping_adjust']);
check('a zero adjustment is no adjustment', ['type' => 'none', 'value' => 0.0],
    Hyros_Order_Values::sanitize(['shipping_adjust' => ['type' => 'fixed', 'value' => '0']])['shipping_adjust']);
check('a processing percentage above 100 is clamped', 100.0,
    Hyros_Order_Values::sanitize(['processing_percent' => 400])['processing_percent']);
check('an infinite number is clamped', 1000.0,
    Hyros_Order_Values::sanitize(['shipping_adjust' => ['type' => 'percent', 'value' => '1e999']])['shipping_adjust']['value']);

// ------------------------- shipping cost on free-shipping orders: the setting

echo "\nShipping cost on free-shipping orders — the setting\n";

$stored_by_130 = $defaults;
unset($stored_by_130['free_shipping_cost']);

check('the default is 0', true, array_key_exists('free_shipping_cost', $defaults) && 0.0 === $defaults['free_shipping_cost']);
check('an option stored by 1.3.0, without the key, is still the defaults', true, (new Hyros_Order_Values($stored_by_130))->is_default());

$amount_saved = fn($posted) => Hyros_Order_Values::sanitize(['free_shipping_cost' => $posted])['free_shipping_cost'] ?? 'missing';

check('a posted amount is kept', 8.5, $amount_saved('8.50'));
check('a decimal comma is accepted', 8.5, $amount_saved('8,50'));
check('a negative amount is saved as 0', 0.0, $amount_saved(-3));
check('a non-numeric amount is saved as 0', 0.0, $amount_saved('abc'));
check('an absurd amount is capped', 1000000.0, $amount_saved('5000000'));

echo "\nShipping cost on free-shipping orders — which orders get it (8.50 set)\n";

$carrier_paid = new Hyros_Order_Values(['free_shipping_cost' => 8.5]);

check('charged no shipping, shipped by a carrier: 8.5', 8.5, $carrier_paid->free_shipping_cost(0.0, true));
check('the customer paid shipping: nothing', 0.0, $carrier_paid->free_shipping_cost(11.37, true));
check('not shipped by a carrier: nothing', 0.0, $carrier_paid->free_shipping_cost(0.0, false));
check('no amount set: nothing', 0.0, (new Hyros_Order_Values())->free_shipping_cost(0.0, true));

// ------------------------- payload: the example order

/**
 * The order from the spec: line 89.42 before discount, 76.01 after, 17.48 tax,
 * stored cost of goods 10.15; shipping 11.37 + 2.62 tax; paid 107.48.
 *
 * @param array   $order_values Stored "Order values" option; empty for none stored.
 * @param array   $options      Other plugin options.
 * @param float[] $shipping     Shipping net and shipping tax.
 * @return array The POST /orders payload send_sale() built.
 */
function payload_for_example_order(array $order_values = [], array $options = [], array $shipping = [11.37, 2.62]): array {
    $item       = new WC_Order_Item_Product('Silver Bracelet', 1, 89.42, 76.01, 17.48, 900);
    $item->cost = 10.15;

    $order                 = new WC_Order(7001, [11 => $item], 107.48);
    [$order->shipping_total, $order->shipping_tax] = $shipping;

    return tracked_payload($order, $order_values, $options);
}

/**
 * Track an order with the given settings stored.
 *
 * @return array The POST /orders payload send_sale() built.
 */
function tracked_payload(WC_Order $order, array $order_values = [], array $options = []): array {
    $GLOBALS['order_registry'] = [$order->get_id() => $order];
    reset_options($options + ($order_values ? [Hyros_Order_Values::OPTION => $order_values] : []));
    Hyros_Logger::$entries = [];
    Hyros_API::reset();

    Hyros_Tracker::handle_sale($order->get_id());

    $calls = Hyros_API::calls_to('send_order');
    return $calls[0][1] ?? [];
}

/**
 * A 120.00 order with no tax, for the shipping cost of free-shipping orders.
 *
 * @param array    $order_values     Stored "Order values" option.
 * @param string[] $shipping_methods Method id of each shipping line; empty for an order with nothing to ship.
 * @param float    $shipping_charged What the customer paid for shipping.
 * @param float    $paid             Order total; 0 for a fully discounted order.
 * @return array The POST /orders payload send_sale() built.
 */
function payload_for_shipped_order(array $order_values, array $shipping_methods, float $shipping_charged = 0.0, float $paid = 120.0): array {
    $item  = new WC_Order_Item_Product('Silver Bracelet', 1, 120.0, $paid, 0.0, 900);
    $order = new WC_Order(7002, [12 => $item], $paid + $shipping_charged);

    $order->shipping_total = $shipping_charged;
    $order->shipping_lines = array_map(fn(string $method_id) => new WC_Order_Item_Shipping($method_id), $shipping_methods);

    return tracked_payload($order, $order_values);
}

const SEND_COGS = ['hyros_woo_send_cogs' => 'yes'];

echo "\nNo settings stored — the payload is what 1.2.x sent\n";

$payload = payload_for_example_order([], SEND_COGS);

check(
    'order-level keys',
    ['email', 'items', 'orderId', 'date', 'currency', 'firstName', 'lastName', 'shippingCost'],
    array_keys($payload)
);
check(
    'item keys',
    ['name', 'price', 'externalId', 'quantity', 'tag', 'taxes', 'itemDiscount', 'costOfGoods'],
    array_keys($payload['items'][0] ?? [])
);
check('shippingCost is the net shipping', 11.37, $payload['shippingCost'] ?? null);
check('costOfGoods is the stored cost', 10.15, $payload['items'][0]['costOfGoods'] ?? null);
check('item price, taxes and discount', [89.42, 17.48, 13.41], [
    $payload['items'][0]['price'] ?? null,
    $payload['items'][0]['taxes'] ?? null,
    $payload['items'][0]['itemDiscount'] ?? null,
]);
check('product tag', '$woocommerce-silver-bracelet-89.42', $payload['items'][0]['tag'] ?? null);

// ------------------------- shipping tax

echo "\nShipping tax: Included in shipping\n";

$in_shipping = new Hyros_Order_Values(['shipping_tax' => 'in_shipping']);
$unchanged   = new Hyros_Order_Values();

check('11.37 net + 2.62 tax is sent as 13.99', 13.99, $in_shipping->shipping_cost(11.37, 2.62));
check('"Not sent" keeps the net 11.37', 11.37, $unchanged->shipping_cost(11.37, 2.62));
check('free shipping stays free', [0.0, 0.0], [$in_shipping->shipping_cost(0.0, 0.0), $unchanged->shipping_cost(0.0, 0.0)]);

$payload = payload_for_example_order(['shipping_tax' => 'in_shipping']);

check('payload shippingCost is 13.99', 13.99, $payload['shippingCost'] ?? null);
check('no order-level taxes', false, array_key_exists('taxes', $payload));
check('item taxes are untouched', 17.48, $payload['items'][0]['taxes'] ?? null);

$payload = payload_for_example_order(['shipping_tax' => 'in_shipping'], [], [0.0, 0.0]);
check('free shipping sends no shippingCost', false, array_key_exists('shippingCost', $payload));

// ------------------------- shipping tax: added to taxes

echo "\nShipping tax: Added to taxes\n";

$in_taxes = new Hyros_Order_Values(['shipping_tax' => 'in_taxes']);

check('shipping stays net', 11.37, $in_taxes->shipping_cost(11.37, 2.62));
check('the shipping tax is the order-level taxes', 2.62, $in_taxes->order_taxes(2.62));
check('no order-level taxes in the other modes', [0.0, 0.0], [$unchanged->order_taxes(2.62), $in_shipping->order_taxes(2.62)]);

$payload = payload_for_example_order(['shipping_tax' => 'in_taxes']);

check('payload shippingCost is 11.37', 11.37, $payload['shippingCost'] ?? null);
check('payload taxes is 2.62', 2.62, $payload['taxes'] ?? null);
check('item taxes are untouched', 17.48, $payload['items'][0]['taxes'] ?? null);

$payload = payload_for_example_order(['shipping_tax' => 'in_taxes'], [], [11.37, 0.0]);
check('no taxes key when the shipping carries no tax', false, array_key_exists('taxes', $payload));

// ------------------------- shipping adjustment

echo "\nShipping adjustment\n";

$percent = fn(float $value) => new Hyros_Order_Values(['shipping_adjust' => ['type' => 'percent', 'value' => $value]]);
$fixed   = fn(float $value) => new Hyros_Order_Values(['shipping_adjust' => ['type' => 'fixed', 'value' => $value]]);

check('+23% on 11.37 is 13.9851', 13.9851, $percent(23)->shipping_cost(11.37, 2.62));
check('fixed +2.00 on 11.37 is 13.37', 13.37, $fixed(2)->shipping_cost(11.37, 2.62));
check('-100% leaves nothing', 0.0, $percent(-100)->shipping_cost(11.37, 2.62));
check('a fixed reduction larger than the shipping never goes negative', 0.0, $fixed(-20)->shipping_cost(11.37, 2.62));
check('free shipping is not adjusted', [0.0, 0.0], [$percent(23)->shipping_cost(0.0, 0.0), $fixed(2)->shipping_cost(0.0, 0.0)]);

$both = new Hyros_Order_Values(['shipping_tax' => 'in_shipping', 'shipping_adjust' => ['type' => 'percent', 'value' => 10]]);
check('the adjustment applies after the shipping tax: 13.99 + 10%', 15.389, $both->shipping_cost(11.37, 2.62));
check('the adjustment never touches the order-level taxes', 2.62,
    (new Hyros_Order_Values(['shipping_tax' => 'in_taxes', 'shipping_adjust' => ['type' => 'percent', 'value' => 10]]))->order_taxes(2.62));

$payload = payload_for_example_order(['shipping_adjust' => ['type' => 'percent', 'value' => 23]]);
check('payload shippingCost with +23% is 13.9851', 13.9851, $payload['shippingCost'] ?? null);

$payload = payload_for_example_order(['shipping_adjust' => ['type' => 'percent', 'value' => -100]]);
check('-100% sends no shippingCost', false, array_key_exists('shippingCost', $payload));

// ------------------------- cost of goods

/** Four decimals as text: these amounts are specified to the last digit. */
function d4(float $amount): string { return number_format($amount, 4, '.', ''); }

echo "\nCost of goods: 10.15 stored, line total 76.01, line tax 17.48\n";

$net_cost   = new Hyros_Order_Values(['cogs_tax' => 'remove_tax']);
$gross_cost = new Hyros_Order_Values(['cogs_tax' => 'add_tax']);

check('"Send as stored" sends 10.15', '10.1500', d4($unchanged->cost_of_goods(10.15, 76.01, 17.48)));
check('stored cost includes tax: sent without it, 8.2522', '8.2522', d4($net_cost->cost_of_goods(10.15, 76.01, 17.48)));
check('stored cost excludes tax: sent with it, 12.4842', '12.4842', d4($gross_cost->cost_of_goods(10.15, 76.01, 17.48)));
check('a line that carried no tax is sent as stored', ['10.1500', '10.1500'],
    [d4($net_cost->cost_of_goods(10.15, 76.01, 0.0)), d4($gross_cost->cost_of_goods(10.15, 76.01, 0.0))]);
check('a free line (total 0) is sent as stored', '10.1500', d4($net_cost->cost_of_goods(10.15, 0.0, 0.0)));
check('no stored cost, nothing to send', 0.0, $net_cost->cost_of_goods(0.0, 76.01, 17.48));

echo "\nCost of goods adjustment\n";

$cost_plus_10 = new Hyros_Order_Values(['cogs_adjust' => ['type' => 'percent', 'value' => 10]]);
$net_plus_10  = new Hyros_Order_Values(['cogs_tax' => 'remove_tax', 'cogs_adjust' => ['type' => 'percent', 'value' => 10]]);
$cost_minus   = new Hyros_Order_Values(['cogs_adjust' => ['type' => 'fixed', 'value' => -20]]);

check('+10% on 10.15 is 11.165', '11.1650', d4($cost_plus_10->cost_of_goods(10.15, 76.01, 17.48)));
check('the adjustment applies after the tax handling: 8.2522 + 10%', '9.0775', d4($net_plus_10->cost_of_goods(10.15, 76.01, 17.48)));
check('a fixed reduction larger than the cost never goes negative', 0.0, $cost_minus->cost_of_goods(10.15, 76.01, 17.48));

echo "\nCost of goods in the payload\n";

$payload = payload_for_example_order(['cogs_tax' => 'remove_tax'], SEND_COGS);
check('costOfGoods is sent without tax', '8.2522', d4((float) ($payload['items'][0]['costOfGoods'] ?? 0)));

$payload = payload_for_example_order(['cogs_tax' => 'remove_tax']);
check('with "Send COGS" off no costOfGoods is sent', false, array_key_exists('costOfGoods', $payload['items'][0] ?? []));

$payload = payload_for_example_order(['cogs_adjust' => ['type' => 'fixed', 'value' => -20]], SEND_COGS);
check('a cost adjusted down to 0 is not sent', false, array_key_exists('costOfGoods', $payload['items'][0] ?? []));

// ------------------------- payment processing cost

echo "\nPayment processing cost\n";

$stripe_like = ['processing_percent' => 1.5, 'processing_fixed' => 1.0];
$processing  = new Hyros_Order_Values($stripe_like);

check('1.5% + 1.00 on 107.48 is 2.6122', '2.6122', d4($processing->hard_cost(107.48)));
check('only a percentage', '3.1169', d4((new Hyros_Order_Values(['processing_percent' => 2.9]))->hard_cost(107.48)));
check('only a fixed amount', '0.3000', d4((new Hyros_Order_Values(['processing_fixed' => 0.3]))->hard_cost(107.48)));
check('nothing configured, nothing to send', 0.0, $unchanged->hard_cost(107.48));
check('a free order has no processing cost', 0.0, $processing->hard_cost(0.0));

$payload = payload_for_example_order($stripe_like);
check('payload hardCost is 2.6122', '2.6122', d4((float) ($payload['hardCost'] ?? 0)));
check('income fields are untouched', [11.37, 89.42], [$payload['shippingCost'] ?? null, $payload['items'][0]['price'] ?? null]);

$payload = payload_for_example_order(['shipping_tax' => 'in_shipping']);
check('no hardCost key when both are 0', false, array_key_exists('hardCost', $payload));

// ------------------------- shipping cost on free-shipping orders: the payload

echo "\nShipping cost on free-shipping orders (8.50 set) — orders that get it\n";

$carrier = ['free_shipping_cost' => 8.5];

$payload = payload_for_shipped_order($carrier, ['free_shipping']);
check('free shipping by a carrier: hardCost 8.5', '8.5000', d4((float) ($payload['hardCost'] ?? 0)));
check('and no shippingCost: the customer paid none', false, array_key_exists('shippingCost', $payload));

$payload = payload_for_shipped_order($carrier + $stripe_like, ['free_shipping']);
check('added to the processing cost of a 120.00 order: 2.8 + 8.5', '11.3000', d4((float) ($payload['hardCost'] ?? 0)));

$payload = payload_for_shipped_order($carrier + $stripe_like, ['free_shipping'], 0.0, 0.0);
check('a fully discounted order still costs the parcel: 8.5', '8.5000', d4((float) ($payload['hardCost'] ?? 0)));

$payload = payload_for_shipped_order($carrier, ['flat_rate']);
check('a paid method that came out at 0 counts as free shipping', '8.5000', d4((float) ($payload['hardCost'] ?? 0)));

$payload = payload_for_shipped_order($carrier, ['parcel_locker_plugin']);
check('a third-party pickup point is a carrier shipment', '8.5000', d4((float) ($payload['hardCost'] ?? 0)));

$payload = payload_for_shipped_order($carrier, ['local_pickup', 'free_shipping']);
check('one package collected, one shipped: the amount is added once', '8.5000', d4((float) ($payload['hardCost'] ?? 0)));

echo "\nShipping cost on free-shipping orders (8.50 set) — orders that do not\n";

$payload = payload_for_shipped_order($carrier, ['flat_rate'], 11.37);
check('the customer paid shipping: no hardCost', false, array_key_exists('hardCost', $payload));
check('and the shipping is sent as before', 11.37, $payload['shippingCost'] ?? null);

$payload = payload_for_shipped_order($carrier + $stripe_like, ['flat_rate'], 11.37);
check('paid shipping with a processing cost: only the processing cost', '2.9706', d4((float) ($payload['hardCost'] ?? 0)));

$payload = payload_for_shipped_order($carrier, ['local_pickup']);
check('local pickup (classic checkout): no hardCost', false, array_key_exists('hardCost', $payload));

$payload = payload_for_shipped_order($carrier, ['pickup_location']);
check('local pickup (block checkout): no hardCost', false, array_key_exists('hardCost', $payload));

$payload = payload_for_shipped_order($carrier, []);
check('nothing to ship (no shipping line): no hardCost', false, array_key_exists('hardCost', $payload));

$payload = payload_for_shipped_order([], ['free_shipping']);
check('no amount set: a free-shipping order sends no hardCost', false, array_key_exists('hardCost', $payload));
check('and its keys are the ones 1.3.0 sent', ['email', 'items', 'orderId', 'date', 'currency', 'firstName', 'lastName'], array_keys($payload));

// ------------------------- activity log

/** The detail text of the sale_tracked entry logged by the last payload_for_example_order(). */
function sale_log_detail(): ?string {
    foreach (Hyros_Logger::$entries as $entry) {
        if ('sale_tracked' === $entry[1]) {
            return $entry[2];
        }
    }
    return null;
}

echo "\nActivity log — a sale lists the non-default options applied to it\n";

payload_for_example_order([], SEND_COGS);
check('with the defaults the entry is unchanged (no detail)', '', sale_log_detail());

payload_for_example_order(['shipping_tax' => 'in_shipping']);
check('"Included in shipping" is named', 'Order values: shipping tax included in shipping', sale_log_detail());

payload_for_example_order([
    'shipping_tax'       => 'in_taxes',
    'shipping_adjust'    => ['type' => 'percent', 'value' => 23],
    'cogs_tax'           => 'remove_tax',
    'cogs_adjust'        => ['type' => 'fixed', 'value' => -0.5],
    'processing_percent' => 1.5,
    'processing_fixed'   => 1,
], SEND_COGS);
check(
    'every non-default option is listed',
    'Order values: shipping tax added to taxes; shipping +23%; cost of goods sent without tax; cost of goods -0.5 fixed; processing cost 1.5% + 1',
    sale_log_detail()
);

payload_for_example_order(['cogs_tax' => 'remove_tax']);
check('cost-of-goods options are not listed while no cost of goods is sent', '', sale_log_detail());

payload_for_shipped_order($carrier, ['free_shipping']);
check('the free-shipping cost is named on an order it was added to', 'Order values: free-shipping cost 8.5', sale_log_detail());

payload_for_shipped_order($carrier, ['flat_rate'], 11.37);
check('and not on an order whose customer paid shipping', '', sale_log_detail());

payload_for_shipped_order($carrier + $stripe_like, ['free_shipping']);
check('it follows the other options', 'Order values: processing cost 1.5% + 1; free-shipping cost 8.5', sale_log_detail());

// ------------------------- developer filter

echo "\nhyros_woo_order_payload filter\n";

$GLOBALS['test_filters']['hyros_woo_order_payload'] = function (array $payload, WC_Order $order): array {
    $payload['shippingCost'] = 5.0;
    return $payload;
};
$payload = payload_for_example_order();
check('a filter can change shippingCost and that is what is sent', 5.0, $payload['shippingCost'] ?? null);

$GLOBALS['test_filters']['hyros_woo_order_payload'] = fn($payload, $order) => 'not a payload';
$payload = payload_for_example_order();
check('a filter that returns a non-array leaves the payload untouched', [11.37, '7001'], [$payload['shippingCost'] ?? null, $payload['orderId'] ?? null]);

$GLOBALS['test_filters'] = [];

finish();
