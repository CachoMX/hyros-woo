# Tasks: Order values settings (HyrosWoo 1.3.0)

Plan: [plan.md](plan.md). Spec: [SPEC.md](../SPEC.md).

Test command for every task: `for t in tests/test-*.php; do php "$t" || exit 1; done` (also run by the `tests` job in CI). Lint: the `php-lint` job.

- [ ] **Prerequisite:** 1.2.2 fixes on `fix/refund-review-findings` are green in CI and merged.

## Phase 0 — Verify what Hyros does

- [ ] **Task 0: Live verification of order-level `taxes` and `hardCost`** (no code, needs a test Hyros account)
  - Description: send three orders to a non-client Hyros account and read them back with `GET /sales`: (a) `items[].taxes` only, (b) `items[].taxes` plus order-level `taxes`, (c) order-level `hardCost`. Record what Income, Taxes and hard cost show for each. Delete the test lead afterwards.
  - Acceptance:
    - [ ] Written answer: does order-level `taxes` add to `items[].taxes`?
    - [ ] Written answer: where does `hardCost` appear, and is it kept out of income?
    - [ ] Results added to SPEC.md, replacing open questions 1 and 2.
  - Verify: the three request ids resolve to `PROCESSED` in `GET /requests/{id}`; test data removed.
  - Dependencies: a Hyros account that may receive test orders.
  - Files: `SPEC.md`
  - Scope: XS

## Phase 1 — Shipping

- [ ] **Task 1: `Hyros_Order_Values` settings model with legacy defaults**
  - Description: new class that loads `hyros_woo_order_values`, sanitises it, and exposes the settings. No calculation yet beyond returning legacy values. Adds the regression test that the sale payload is unchanged when no option is stored.
  - Acceptance:
    - [ ] `Hyros_Order_Values::sanitize()` returns defaults for a missing option, unknown mode names and non-numeric values, and clamps percentages to −100…1000.
    - [ ] `tests/test-sale-payload.php` asserts the full payload of the existing fixtures with no option stored.
    - [ ] Class is in the autoload map and lints on PHP 7.4.
  - Verify: `php tests/test-order-values.php` and `php tests/test-sale-payload.php` pass; CI green.
  - Dependencies: prerequisite.
  - Files: `includes/class-hyros-order-values.php` (new), `tests/test-order-values.php` (new), `tests/test-sale-payload.php`, `hyros-woo.php`
  - Scope: M

- [ ] **Task 2: Shipping tax "Included in shipping", end to end**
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

- [ ] **Task 3: Shipping adjustment (percentage or fixed amount)**
  - Description: `shipping_adjust` type and value in the model and UI; applied after the shipping-tax mode. The value input is hidden while the type is `None`.
  - Acceptance:
    - [ ] +23% on 11.37 sends 13.9851; fixed +2.00 sends 13.37; −100% sends no `shippingCost`.
    - [ ] No adjustment is applied to free shipping; the result is never negative.
    - [ ] Out-of-range and non-numeric input is clamped or reset on save.
  - Verify: harnesses pass; manual: type and value persist after reload.
  - Dependencies: Task 2.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-settings.php`, `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`, `tests/test-order-values.php`
  - Scope: S

- [ ] **Task 4: Shipping tax "Added to taxes"** (only if Task 0 confirms the taxes add up)
  - Description: third option of the "Shipping tax" select; sends the shipping tax as order-level `taxes` and leaves `shippingCost` net.
  - Acceptance:
    - [ ] With `in_taxes`, net 11.37 and tax 2.62 send `shippingCost` 11.37 and `taxes` 2.62.
    - [ ] No `taxes` key when the shipping tax is 0.
    - [ ] If Task 0 did not confirm, this task is closed as "not shipped" and the option is absent from the UI and from `sanitize()`.
  - Verify: harnesses pass.
  - Dependencies: Task 0, Task 2.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-tracker.php`, `admin/views/settings-page.php`, tests
  - Scope: S

## Phase 2 — Costs

- [ ] **Task 5: Cost of goods tax handling and adjustment**
  - Description: `cost_of_goods(stored, line_total, line_tax)` in the model; `send_sale()` passes the line's totals; UI row with tax handling select and adjustment, disabled while "Send COGS" is off.
  - Acceptance:
    - [ ] 10.15 on a line with total 76.01 and tax 17.48 sends 8.2522 (`remove_tax`), 12.4842 (`add_tax`), 10.15 (`as_stored`).
    - [ ] A line with no tax is unchanged in every mode; adjustment applies after tax handling; never negative.
    - [ ] With "Send COGS" off, no `costOfGoods` is sent whatever the setting.
  - Verify: harnesses pass; manual: row is disabled when "Send COGS" is unchecked.
  - Dependencies: Task 1.
  - Files: `includes/class-hyros-order-values.php`, `includes/class-hyros-tracker.php`, `includes/class-hyros-settings.php`, `admin/views/settings-page.php`, `admin/js/hyros-woo-admin.js`, tests
  - Scope: M

- [ ] **Task 6: Payment processing cost sent as `hardCost`**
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

- [ ] **Task 7: Activity log entry and developer filter**
  - Description: a sale's log entry lists the non-default options applied; `apply_filters('hyros_woo_order_payload', $payload, $order)` runs just before `send_order()`.
  - Acceptance:
    - [ ] With defaults the log entry is unchanged; with `in_shipping` it names the mode.
    - [ ] A filter callback can change `shippingCost` and the changed value is what is sent.
    - [ ] A filter that returns a non-array leaves the payload untouched.
  - Verify: harnesses pass; manual: order page activity log shows the applied options.
  - Dependencies: Tasks 2, 5, 6.
  - Files: `includes/class-hyros-tracker.php`, `includes/class-hyros-logger.php`, tests
  - Scope: S

- [ ] **Task 8: Docs, changelog, uninstall, version 1.3.0**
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
