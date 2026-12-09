# Spec: Order values — let a store choose what HyrosWoo sends for shipping, taxes and costs

Status: implemented in 1.3.0 (tasks 1-8 of `tasks/todo.md`). Not yet checked on a live store (task 9).

## Objective

Give a store an optional settings section, **Order values**, that controls the amounts HyrosWoo sends to Hyros in `POST /orders` for shipping, shipping tax, cost of goods and payment-processing cost. A store that changes nothing keeps sending exactly what it sends today.

### Why

A client store (prices entered net, flat 23% VAT on products and shipping) reported that Hyros shows product amounts including VAT and shipping excluding VAT. One of their orders, as WooCommerce has it and as Hyros stored it:

| | WooCommerce | Sent by HyrosWoo 1.2.x | Hyros shows |
|---|---|---|---|
| Product after discount, net | 76.01 | `price` 89.42 − `itemDiscount` 13.41 | |
| Product VAT | 17.48 | `items[].taxes` 17.48 | Taxes 17.48 |
| Shipping, net | 11.37 | `shippingCost` 11.37 | Shipping 11.37 |
| Shipping VAT | 2.62 | **not sent** | |
| Cost of goods | 10.15 (as stored) | `costOfGoods` 10.15 | COGS 10.15 |
| Amount paid | 107.48 | | Income **104.86** |

The cause is in `Hyros_Tracker::send_sale()`: it sends `WC_Order::get_shipping_total()` (always net) and never sends `get_shipping_tax()`. Income in Hyros is therefore short by the shipping VAT on every order with taxed shipping, and shipping is on a different tax basis than the products. Hyros support confirmed Hyros stores what the plugin sends and has no setting of its own for this.

The same client says their cost of goods arrives including VAT. HyrosWoo sends the stored cost unchanged, so a store that enters costs gross has no way to send them net.

### Users

- **Store admin** (WordPress `manage_options`): picks the options that match how their store enters prices and costs.
- **Hyros support**: reads the activity log to see which options produced a given order's numbers.
- **Developer on the store**: uses one filter for cases the settings do not cover.

### What we are building

Four controls. Each has a default that reproduces 1.2.x.

1. **Shipping tax** — where the shipping tax of an order goes.
   - `Not sent` (default, 1.2.x behaviour)
   - `Included in shipping` — `shippingCost` = shipping net + shipping tax. This is the client's request ("the amount shown in the checkout order summary").
   - `Added to taxes` — `shippingCost` stays net and the shipping tax is sent as the order-level `taxes`. This mirrors the native Hyros WooCommerce integration.
2. **Shipping adjustment** — `None` (default), `Percentage` or `Fixed amount`, applied to the shipping amount after control 1. Covers stores where WooCommerce holds no shipping tax (for example +23%).
3. **Cost of goods**
   - Tax handling: `As stored` (default), `Stored cost includes tax — send it net`, `Stored cost excludes tax — send it gross`. The tax rate is the order line's own effective rate (line tax ÷ line total), so no rate has to be configured.
   - Adjustment: `None` (default), `Percentage` or `Fixed amount per unit`, applied after the tax handling.
   - Only shown as active when "Send COGS" is on.
4. **Payment processing cost** — a percentage of the order total plus a fixed amount per order, sent as the order-level `hardCost`. Both default to 0 (nothing sent). Hyros documents `hardCost` as a merchant cost that is not added to revenue.

Plus, for developers: a `hyros_woo_order_payload` filter on the final payload.

### Rules

- **Defaults change nothing.** With every control at its default, the `POST /orders` payload is identical, key for key and value for value, to what 1.2.2 sends for the same order.
- Shipping: `base` = shipping net, plus shipping tax when control 1 is `Included in shipping`. Then the adjustment: percentage → `base × (1 + p/100)`; fixed → `base + amount`. No adjustment is applied when `base` is 0 (free shipping stays free). The result is never below 0 and `shippingCost` is omitted when it is 0, as today.
- Order-level `taxes` is sent only in `Added to taxes` mode and only when the shipping tax is above 0.
- Cost of goods: `rate` = line tax ÷ line total (0 when the line total is 0). `includes tax` → `cost ÷ (1 + rate)`; `excludes tax` → `cost × (1 + rate)`. Then the adjustment. Never below 0; omitted when 0, as today.
- Processing cost: `order total × p/100 + fixed`, omitted when 0. The order total is `WC_Order::get_total()`.
- Amounts are rounded to 4 decimals, the precision `send_sale()` already uses.
- Product `price`, `taxes`, `itemDiscount` and the product `tag` are not affected by any control. The tag is the product's identity in Hyros and refunds match on it.
- Refunds are unchanged: they keep sending the cash WooCommerce returned. With `Not sent`, a fully refunded order with taxed shipping is refunded for more than Hyros recorded as income (true today as well); the two shipping-tax modes remove that mismatch. Adjustments apply to the sale only.
- The activity log entry of a sale records the non-default options that were applied.

### Worked example (the order above)

| Shipping tax setting | `shippingCost` | order `taxes` | Hyros Income |
|---|---|---|---|
| Not sent | 11.37 | — | 104.86 |
| Included in shipping | 13.99 | — | 107.48 |
| Added to taxes | 11.37 | 2.62 | 107.48 |
| Not sent + adjustment +23% | 13.9851 | — | 107.48 (rounded) |

Cost of goods 10.15 with `Stored cost includes tax`: rate = 17.48 ÷ 76.01 = 0.22997, sent 8.2522.

### Out of scope

- Changing orders already in Hyros. `PUT /orders/{id}` soft-deletes and recreates the order's sales; a resync tool needs its own spec.
- WooCommerce fee lines (COD fee, surcharges). They are not sent today and stay that way.
- A "net everything" mode that drops product tax. It would require refunds to be sent net as well.
- Choosing which plugin the cost of goods is read from. HyrosWoo keeps reading `_wc_cog_cost`.
- Adjusting product prices.

## Tech stack

- PHP 7.4+ (plugin files must lint on 7.4), WordPress 5.8+, WooCommerce 6.0+, HPOS compatible.
- No Composer, no build step, no new dependencies.
- Admin UI: the existing server-rendered settings page with jQuery and `admin-ajax.php`.
- Hyros REST API `POST /api/v1.0/orders`: `shippingCost`, order-level `taxes`, `hardCost`, `items[].costOfGoods`.

## Commands

```
Test (all):   for t in tests/test-*.php; do php "$t" || exit 1; done
Test (one):   php tests/test-order-values.php
Lint (7.4):   git ls-files '*.php' | grep -v '^tests/' | xargs -n1 php -l
Build zip:    bash build.sh            # writes dist/hyros-woo-<version>.zip
Live smoke:   bash smoke-hyros.sh      # needs a Hyros API key; see Boundaries
```

CI (`.github/workflows/ci.yml`) lints the plugin on PHP 7.4 and runs every `tests/test-*.php` on PHP 8.3.

## Project structure

```
hyros-woo.php                        Bootstrap, autoload map, version
includes/class-hyros-order-values.php   NEW. Settings model + the four calculations. No HTTP, no hooks.
includes/class-hyros-tracker.php     send_sale() asks Hyros_Order_Values for the amounts
includes/class-hyros-settings.php    Renders, validates and saves the new section
admin/views/settings-page.php        "Order values" card
admin/js/hyros-woo-admin.js          Collects the new fields; shows/hides value inputs
includes/class-hyros-logger.php      Shows the applied options on a sale entry
uninstall.php                        Deletes the new option
tests/test-order-values.php          NEW. Calculations and settings sanitising
tests/test-sale-payload.php          Payload regression, including "defaults change nothing"
HyrosWoo-Documentation.md, readme.txt   Docs and changelog
```

Settings are stored in one option, `hyros_woo_order_values`, an array:

```php
[
    'shipping_tax'        => 'exclude',   // exclude | in_shipping | in_taxes
    'shipping_adjust'     => ['type' => 'none', 'value' => 0.0],   // none | percent | fixed
    'cogs_tax'            => 'as_stored', // as_stored | remove_tax | add_tax
    'cogs_adjust'         => ['type' => 'none', 'value' => 0.0],
    'processing_percent'  => 0.0,
    'processing_fixed'    => 0.0,
]
```

## Code style

Follow the existing files: one class per file, static methods, typed parameters and return types, `defined('ABSPATH') || exit;` first, WordPress escaping and sanitising functions, docblocks that say why. Nothing that needs PHP 8 in plugin files.

```php
/**
 * Shipping amount to report for an order.
 *
 * WooCommerce stores shipping net. Whether its tax belongs in the shipping
 * figure is the store's call, so it is a setting rather than a guess.
 */
public function shipping_cost(float $shipping_net, float $shipping_tax): float {
    $amount = 'in_shipping' === $this->shipping_tax ? $shipping_net + $shipping_tax : $shipping_net;
    if ($amount <= 0) {
        return 0.0; // Free shipping stays free: no adjustment on nothing.
    }
    return max(0.0, round(self::adjust($amount, $this->shipping_adjust), 4));
}
```

`Hyros_Order_Values` takes plain numbers, not `WC_Order`, so it is testable without WooCommerce fakes. `send_sale()` reads the order and passes the numbers in.

## Testing strategy

- Bare PHP CLI harnesses in `tests/`, no PHPUnit, sharing `tests/fakes.php` where WooCommerce fakes are needed. Each test file exits non-zero on failure.
- `tests/test-order-values.php` (unit): every mode of every control, the worked example above, free shipping, zero-tax lines, negative and out-of-range input, unknown mode names falling back to the default.
- `tests/test-sale-payload.php` (payload): with no option stored, the payload for the existing fixtures is unchanged; one case per shipping-tax mode using the example order's numbers; cost-of-goods and `hardCost` cases.
- Settings save: sanitising is a pure function on the posted array and is unit-tested; the AJAX handler itself is checked manually.
- Manual, on a test store connected to a non-client Hyros account: place one taxed-shipping order per shipping-tax mode and compare Income, Shipping, Taxes and COGS in Hyros with WooCommerce.
- A test is written before the code it covers and must fail first.

## Boundaries

- **Always:** keep the default payload identical to 1.2.2; run all test harnesses before a commit; validate and clamp every posted value server-side; check nonce and `manage_options` on save; keep plugin files PHP 7.4 compatible; update the docs and changelog with the code.
- **Ask first:** changing a default for existing installs; sending any write (order, refund, lead) to a client's production Hyros account; adding a dependency; raising the minimum PHP or WooCommerce version; touching the product tag or refund amounts.
- **Never:** commit `.env.local` or any API key; print an API key in a log or test output; adjust product prices or tags; change what stores that touch no setting send.

## Success criteria

1. With no `hyros_woo_order_values` option stored, `tests/test-sale-payload.php` shows a payload identical to 1.2.2 for every existing fixture.
2. For the example order's numbers, `Included in shipping` sends `shippingCost` 13.99 and no order-level `taxes`; `Added to taxes` sends `shippingCost` 11.37 and `taxes` 2.62.
3. Shipping adjustment +23% on 11.37 net sends 13.9851; a fixed +2.00 sends 13.37; free shipping sends no `shippingCost` under any adjustment.
4. Cost of goods 10.15 on a line with total 76.01 and tax 17.48 is sent as 8.2522 with `Stored cost includes tax`, 12.4842 with `Stored cost excludes tax`, 10.15 with `As stored`.
5. Processing cost 1.5% + 1.00 on a 107.48 order sends `hardCost` 2.6122; with both at 0 no `hardCost` key is sent.
6. Posting an unknown mode, a non-numeric value or a percentage outside −100…1000 saves the default or the clamped value, never the raw input.
7. The settings page shows the section, saves it, and shows the saved values after reload; a user without `manage_options` cannot save.
8. A sale's activity-log entry lists the non-default options applied; with defaults it is unchanged.
9. On a live test order with taxed shipping, Hyros Income equals the WooCommerce amount paid in both shipping-tax modes.
10. All harnesses pass in CI on PHP 8.3 and the plugin lints on PHP 7.4.

## Verified against the live API (2026-12-09)

Test orders on a throwaway lead, read back with `GET /sales` and deleted afterwards.

| Sent | Stored sale `price` | Stored `hardCost` |
|---|---|---|
| item 1.00, `items[].taxes` 0.23 | 1.23 | 0.23 |
| the same + `shippingCost` 0.40 + order-level `taxes` 0.09 | 1.72 | 0.72 |
| item 1.00, `items[].taxes` 0.23, `costOfGoods` 0.30, order-level `hardCost` 0.15 | 1.23 | 0.68 |

- Order-level `taxes` is **added on top of** `items[].taxes`, and both count as income. `Added to taxes` is therefore safe to ship.
- `shippingCost` counts as income.
- Order-level `hardCost` is not added to income. It is stored in the sale's hard cost together with taxes, shipping and cost of goods, so Hyros shows it as part of total hard costs.

## Assumptions

1. The feature lives in HyrosWoo (the client runs it), not in the official Hyros Tracking plugin, which only installs the tracking script.
2. `Not sent` stays the default for existing and new installs, so no store's reported numbers move on update.
3. The effective tax rate of an order line is good enough for the cost-of-goods conversion; no rate table is configured.
4. Product tax keeps being sent as it is today.
5. One global setting per store is enough; no per-country, per-product or per-shipping-method rules.

## Open questions

1. **Is the client's stored cost of goods really gross?** 10.15 on a 76.01 net line does not settle it. Ask which cost plugin they use and whether they enter costs with VAT.
2. **Should the default become `Included in shipping` for new installs?** It is the correct income, but it makes two stores on the same version report differently. Recommendation: keep `Not sent` and mention the setting in the changelog.
3. **Do existing orders need correcting in Hyros?** Out of scope here; needs a decision on whether a resync is wanted at all.
