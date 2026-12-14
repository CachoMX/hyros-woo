# Tasks: Order values settings (HyrosWoo 1.3.0)

Plan: [plan.md](plan.md). Spec: [SPEC.md](../SPEC.md).

Test command for every task: `for t in tests/test-*.php; do php "$t" || exit 1; done` (also run by the `tests` job in CI). Lint: the `php-lint` job.

- [ ] **Prerequisite:** 1.2.2 fixes on `fix/refund-review-findings` are green in CI and merged.

## Phase 0 — Verify what Hyros does

- [x] **Task 0: Live verification of order-level `taxes` and `hardCost`** (done 2026-12-09)
  - Result: order-level `taxes` is added on top of `items[].taxes` and both count as income. `hardCost` is kept out of income and stored in the sale's hard cost together with taxes, shipping and cost of goods. Details in SPEC.md, "Verified against the live API".
  - Test lead and sales were deleted afterwards. Task 4 is unblocked.

## Phase 1 — Shipping

- [x] **Task 1: `Hyros_Order_Values` settings model with legacy defaults**
  - Description: new class that loads `hyros_woo_order_values`, sanitises it, and exposes the settings. No calculation yet beyond returning legacy values. Adds the regression test that the sale payload is unchanged when no option is stored.
  - Acceptance:
    - [ ] `Hyros_Order_Values::sanitize()` returns defaults for a missing option, unknown mode names and non-numeric values, and clamps percentages to −100…1000.
    - [ ] `tests/test-sale-payload.php` asserts the full payload of the existing fixtures with no option stored.
    - [ ] Class is in the autoload map and lints on PHP 7.4.
  - Verify: `php tests/test-order-values.php` and `php tests/test-sale-payload.php` pass; CI green.
  - Dependencies: prerequisite.
  - Files: `includes/class-hyros-order-values.php` (new), `tests/test-order-values.php` (new), `tests/test-sale-payload.php`, `hyros-woo.php`
  - Scope: M

- [x] **Task 2: Shipping tax "Included in shipping", end to end**
  - Description: `shipping_cost(net, tax)` in the model, used by `send_sale()`; a "Shipping tax" select in a new **Order values** card with `Not sent` and `Included in shipping`; saved through `ajax_save` via `sanitize()`.
  - Acceptance:
    - [ ] With `in_shipping`, shipping net 11.37 and tax 2.62 send `shippingCost` 13.99 and no order-level `taxes`.
    - [ ] With `exclude` (default) the payload is unchanged; free shipping sends no `shippingCost` in either mode.
    - [ ] The select saves, survives a reload, and a user without `manage_options` cannot save it.
  - Verify: harnesses pass; manual: change the setting in wp-admin, reload, value persists.
  - Dependencies: Task 1.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-tracker.php`, `includes/class-hyros-settings.php`, `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`, tests
  - Scope: M (5 source files; the UI part is one select)

### Checkpoint A — after Tasks 1-2
- [ ] All harnesses pass in CI; plugin lints on PHP 7.4.
- [ ] `bash build.sh` produces a zip that activates on a test store.
- [ ] Default payload regression still green.
- [ ] Review with the human: is this enough to send the client a beta build?

- [x] **Task 3: Shipping adjustment (percentage or fixed amount)**
  - Description: `shipping_adjust` type and value in the model and UI; applied after the shipping-tax mode. The value input is hidden while the type is `None`.
  - Acceptance:
    - [ ] +23% on 11.37 sends 13.9851; fixed +2.00 sends 13.37; −100% sends no `shippingCost`.
    - [ ] No adjustment is applied to free shipping; the result is never negative.
    - [ ] Out-of-range and non-numeric input is clamped or reset on save.
  - Verify: harnesses pass; manual: type and value persist after reload.
  - Dependencies: Task 2.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-settings.php`, `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`, `tests/test-order-values.php`
  - Scope: S

- [x] **Task 4: Shipping tax "Added to taxes"** (Task 0 confirmed the taxes add up)
  - Description: third option of the "Shipping tax" select; sends the shipping tax as order-level `taxes` and leaves `shippingCost` net.
  - Acceptance:
    - [ ] With `in_taxes`, net 11.37 and tax 2.62 send `shippingCost` 11.37 and `taxes` 2.62.
    - [ ] No `taxes` key when the shipping tax is 0.
  - Verify: harnesses pass.
  - Dependencies: Task 0, Task 2.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-tracker.php`, `admin/views/settings-page.php`, tests
  - Scope: S

## Phase 2 — Costs

- [x] **Task 5: Cost of goods tax handling and adjustment**
  - Description: `cost_of_goods(stored, line_total, line_tax)` in the model; `send_sale()` passes the line's totals; UI row with tax handling select and adjustment, disabled while "Send COGS" is off.
  - Acceptance:
    - [ ] 10.15 on a line with total 76.01 and tax 17.48 sends 8.2522 (`remove_tax`), 12.4842 (`add_tax`), 10.15 (`as_stored`).
    - [ ] A line with no tax is unchanged in every mode; adjustment applies after tax handling; never negative.
    - [ ] With "Send COGS" off, no `costOfGoods` is sent whatever the setting.
  - Verify: harnesses pass; manual: row is disabled when "Send COGS" is unchecked.
  - Dependencies: Task 1.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-tracker.php`, `includes/class-hyros-settings.php`, `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`, tests
  - Scope: M

- [x] **Task 6: Payment processing cost sent as `hardCost`**
  - Description: `hard_cost(order_total)` in the model; percentage and fixed inputs in the UI; help text states where Hyros shows the number (from Task 0).
  - Acceptance:
    - [ ] 1.5% + 1.00 on 107.48 sends `hardCost` 2.6122.
    - [ ] Both at 0 sends no `hardCost` key; negative input is reset to 0.
  - Verify: harnesses pass.
  - Dependencies: Task 1; Task 0 for the help text.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-tracker.php`, `includes/class-hyros-settings.php`, `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`, tests
  - Scope: S

### Checkpoint B — after Tasks 3-6
- [ ] All harnesses pass in CI; default payload regression still green.
- [ ] Settings page: every control saves, reloads and validates.
- [ ] Review with the human before the release tasks.

## Phase 3 — Supportability and release

- [x] **Task 7: Activity log entry and developer filter**
  - Description: a sale's log entry lists the non-default options applied; `apply_filters('hyros_woo_order_payload', $payload, $order)` runs just before `send_order()`.
  - Acceptance:
    - [ ] With defaults the log entry is unchanged; with `in_shipping` it names the mode.
    - [ ] A filter callback can change `shippingCost` and the changed value is what is sent.
    - [ ] A filter that returns a non-array leaves the payload untouched.
  - Verify: harnesses pass; manual: order page activity log shows the applied options.
  - Dependencies: Tasks 2, 5, 6.
  - Files: `includes/class-hyros-tracker.php`, `includes/class-hyros-logger.php`, tests
  - Scope: S

- [x] **Task 8: Docs, changelog, uninstall, version 1.3.0**
  - Description: document the section, the option and the filter; add the changelog entry; delete `hyros_woo_order_values` on uninstall; bump the version.
  - Acceptance:
    - [ ] `HyrosWoo-Documentation.md` has an "Order values" section with the worked example and the option reference.
    - [ ] `readme.txt` changelog and stable tag say 1.3.0; `hyros-woo.php` version matches.
    - [ ] `uninstall.php` deletes the option.
  - Verify: `bash build.sh` produces `dist/hyros-woo-1.3.0.zip`.
  - Dependencies: Tasks 2-7.
  - Files: `HyrosWoo-Documentation.md`, `readme.txt`, `hyros-woo.php`, `uninstall.php`
  - Scope: S

- [ ] **Task 9: End-to-end check on a test store, then client rollout**
  - Description: on a test store connected to a test Hyros account, place one taxed-shipping order per shipping-tax mode and compare Hyros with WooCommerce. Then give the client the build and the setting to choose.
  - Acceptance:
    - [ ] In each shipping-tax mode that shipped, Hyros Income equals the WooCommerce amount paid.
    - [ ] A partial refund of one of those orders is recorded for the cash returned.
    - [ ] Client instructions written: which option to select, that existing orders do not change, and what to select for cost of goods once open question 4 is answered.
  - Verify: screenshots or `GET /sales` output for the test orders attached to the release notes.
  - Dependencies: Task 8; a test Hyros account.
  - Files: none
  - Scope: S

### Checkpoint C — complete
- [ ] All ten success criteria in SPEC.md are met.
- [ ] CI green on the release commit.
- [ ] Human sign-off on the release and on the client message.

---

# Tasks: Carrier cost on free-shipping orders (HyrosWoo 1.4.0)

Plan: [plan.md](plan.md), addendum. Spec: [SPEC.md](../SPEC.md), addendum. Same test and lint commands as above. Work happens on a branch with a pull request so CI runs the harnesses.

## Phase 4 — Carrier cost

- [x] **Task 10: Setting `free_shipping_cost` and its calculation**
  - Description: the option gains the key `free_shipping_cost` (default 0); `Hyros_Order_Values::free_shipping_cost(float $shipping_charged, bool $ships_by_carrier)` returns the amount for a carrier-shipped order charged no shipping, otherwise 0.
  - Acceptance:
    - [ ] `sanitize()` returns 0 for a missing key, a negative or a non-numeric value, accepts a decimal comma, and caps the amount at 1000000; `defaults()` includes the key and `is_default()` is still true for a 1.3.0 option.
    - [ ] With the amount at 8.50: 8.5 for shipping charged 0 and shipped by a carrier; 0 when shipping was charged; 0 when not shipped by a carrier.
    - [ ] With the amount at 0 the method returns 0 in every case.
  - Verify: `php tests/test-order-values.php` (new cases fail before the code exists); CI green.
  - Dependencies: none.
  - Files: `includes/class-hyros-order-values.php`, `tests/test-order-values.php`
  - Scope: S

- [x] **Task 11: Free-shipping orders send the amount in `hardCost`, and the log says so**
  - Description: `send_sale()` works out whether the order ships by a carrier (a shipping line that is not `local_pickup` or `pickup_location`), adds `free_shipping_cost()` to the processing cost and sends the sum as `hardCost`. `describe()` names the amount on the orders it was added to. `tests/fakes.php` gets `WC_Order::get_shipping_methods()` and a shipping line with `get_method_id()`.
  - Acceptance:
    - [ ] Amount 8.50, `free_shipping` line, shipping total 0: `hardCost` 8.5 and no `shippingCost`; with processing cost 1.5% + 1.00 on a 120.00 total: `hardCost` 11.3; a fully discounted order that ships: `hardCost` 8.5.
    - [ ] Paid shipping, `local_pickup`, `pickup_location` and an order with no shipping line send no carrier cost; with the amount at 0 every existing payload assertion passes unchanged.
    - [ ] The log detail is `Order values: free-shipping cost 8.5` on an order the amount was added to and does not mention it on any other.
  - Verify: `php tests/test-order-values.php` and `php tests/test-sale-payload.php`; CI green.
  - Dependencies: Task 10.
  - Files: `includes/class-hyros-tracker.php`, `includes/class-hyros-order-values.php`, `tests/fakes.php`, `tests/test-order-values.php`
  - Scope: M

### Checkpoint D — after Tasks 10-11
- [ ] All harnesses pass in CI; plugin lints on PHP 7.4.
- [ ] Default payload regression still green.
- [ ] Review with the human: answers to open questions 1 and 2 before the field is added.

- [x] **Task 12: "Shipping cost on free-shipping orders" field in Order values** (code in place; the field has not been opened in a browser yet, so the three acceptance checks below are still open)
  - Description: one row in the **Order values** block with a number input and help text that says when the amount is added and that Hyros counts it as a cost, not income; the admin script posts it with the other order values.
  - Acceptance:
    - [ ] The field shows the saved amount, saves a new one and shows it after reload; an empty field saves 0.
    - [ ] A negative amount typed into the field is saved as 0 (server-side, through `sanitize()`).
    - [ ] The help text names the two conditions and the local-pickup exception.
  - Verify: manual on a WordPress install: save, reload, check the stored option; harnesses still pass.
  - Dependencies: Task 10.
  - Files: `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`
  - Scope: S

## Phase 5 — Release

- [x] **Task 13: Docs, changelog, version 1.4.0**
  - Description: document the control, its rules and the worked example; add the option key to the option reference; changelog entry; bump the version.
  - Acceptance:
    - [ ] `HyrosWoo-Documentation.md` describes the control in the "Order values" section, with the table of which orders get the amount.
    - [ ] `readme.txt` changelog and stable tag say 1.4.0; `hyros-woo.php` version matches.
    - [ ] `bash build.sh` produces `dist/hyros-woo-1.4.0.zip` with forward-slash entries under one `hyros-woo/` folder.
  - Verify: the zip installs and activates on a WordPress install.
  - Dependencies: Tasks 11, 12.
  - Files: `HyrosWoo-Documentation.md`, `readme.txt`, `hyros-woo.php`
  - Scope: S

- [ ] **Task 14: Check on a store, then client rollout**
  - Description: with the amount set, place a free-shipping order with two products, a paid-shipping order and a local-pickup order; read the sales back from Hyros. Then give the store the build and the amount to enter.
  - Acceptance:
    - [ ] The free-shipping order's hard cost in Hyros is higher by the amount (summed over its sales) and its income is unchanged; the other two orders carry no carrier cost.
    - [ ] The profit figure in the report the store uses reflects the cost.
    - [ ] Instructions for the store written: where the field is, what to enter, that existing orders do not change.
  - Verify: `GET /sales` output or screenshots for the three orders.
  - Dependencies: Task 13; a go-ahead for test orders if the store is connected to a client's production Hyros account.
  - Files: none
  - Scope: S

### Checkpoint E — complete
- [ ] All ten success criteria of the addendum are met.
- [ ] CI green on the release commit.
- [ ] Human sign-off on the release and on the message to the store.
