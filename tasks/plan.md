# Implementation Plan: Order values settings (HyrosWoo 1.3.0)

Spec: [SPEC.md](../SPEC.md). Tasks: [todo.md](todo.md).

## Overview

Add an optional **Order values** section to the HyrosWoo settings so a store can choose what is sent to Hyros for shipping tax, shipping, cost of goods and payment-processing cost. A store that touches nothing keeps sending the 1.2.2 payload. The first slice (shipping tax) is the one the reporting client needs and can ship on its own.

## Prerequisite

The 1.2.2 fixes on branch `fix/refund-review-findings` are not committed and their tests have not been run (no PHP on the machine they were written on). They must be green in CI and merged before this work starts: Task 1 builds on `tests/fakes.php` and on the CI job that runs the harnesses.

## Architecture decisions

- **One new class, `Hyros_Order_Values`, with no WordPress or WooCommerce objects in its calculations.** It takes numbers (shipping net, shipping tax, line total, line tax, stored cost, order total) and returns numbers. `send_sale()` reads the order and passes them in. The calculations are then testable with a bare PHP CLI and `send_sale()` gains four calls instead of four blocks of branching.
- **One option, `hyros_woo_order_values` (array), sanitised in one place.** `Hyros_Order_Values::sanitize(array $raw): array` is used by both the save handler and the loader, so a hand-edited or outdated option can never produce an unknown mode at send time. A missing option means defaults.
- **Defaults are the legacy behaviour, enforced by a regression test.** The existing payload fixtures are asserted unchanged with no option stored. This is the guard for every later task.
- **Product price, tax, discount and tag are not touched.** The tag is the product's identity in Hyros and refunds match on it.
- **Refunds are not touched.** They keep sending the cash WooCommerce returned.
- **`Added to taxes` ships only if verified.** It depends on how Hyros combines order-level `taxes` with `items[].taxes`, which the API reference does not state. The mode is built last in its phase and gated on Task 0.

## Dependency graph

```
Task 0  Live verification on a test Hyros account      (needs a decision; blocks Task 4 only)

Task 1  Hyros_Order_Values: model, sanitize, defaults
   │
   ├── Task 2  Shipping tax "Included in shipping"   ── calc + payload + UI + save   ← client's fix
   │      └── Task 3  Shipping adjustment (percent / fixed)
   │      └── Task 4  Shipping tax "Added to taxes"   (after Task 0)
   │
   ├── Task 5  Cost of goods: tax handling + adjustment
   └── Task 6  Payment processing cost → hardCost
                    │
Task 7  Activity log + hyros_woo_order_payload filter   (after 2, 5, 6)
Task 8  Docs, changelog, uninstall, version 1.3.0
Task 9  End-to-end check on a test store, then client rollout
```

Tasks 5 and 6 are independent of Tasks 3 and 4 and of each other. They all edit `send_sale()` and the settings view, so run them in sequence in one session rather than in parallel.

## Phases

### Phase 0 — Verify what Hyros does (no code)
- Task 0: live verification of order-level `taxes` and `hardCost`

### Phase 1 — Shipping (the client's problem)
- Task 1: settings model with defaults
- Task 2: shipping tax included in shipping, end to end
- Checkpoint A: releasable as 1.3.0-beta for the client's store
- Task 3: shipping adjustment
- Task 4: shipping tax added to taxes (only if Task 0 confirms)

### Phase 2 — Costs
- Task 5: cost of goods tax handling and adjustment
- Task 6: payment processing cost
- Checkpoint B

### Phase 3 — Supportability and release
- Task 7: activity log and developer filter
- Task 8: docs, changelog, uninstall, version
- Task 9: end-to-end check and rollout
- Checkpoint C: complete

## Risks and mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| Order-level `taxes` replaces rather than adds to `items[].taxes`, or is ignored | High: wrong income in `Added to taxes` mode | Task 0 before Task 4. If unverified, ship without the mode; `Included in shipping` covers the client. |
| A default drifts and existing stores start sending different numbers | High | Regression test with no option stored, written in Task 1 and run in CI on every push. |
| Hyros shows `hardCost` in a way stores do not expect (for example merged into COGS) | Medium | Task 0 checks the display; the setting's help text says where the number appears. |
| The line's effective tax rate is off by rounding (17.48 ÷ 76.01 = 22.997%, not 23%) | Low: cost differs by a fraction of a cent | Accepted; documented in the help text. The percentage adjustment gives an exact rate if a store wants one. |
| Stores with tax-inclusive price entry | Medium | `get_shipping_total()` and line totals are net in WooCommerce regardless of how prices are entered; covered by a test with a tax-inclusive fixture. |
| A percentage adjustment used as a stand-in for tax makes refunds differ from recorded income | Low | Documented: adjustments apply to the sale only. |
| No local PHP on the authoring machine | Medium: slower feedback | CI runs the harnesses; each task's verification names the CI job. Install PHP locally if the machine's owner allows it. |
| Test orders written to a client's production account | High | Boundary in the spec: ask first. Task 0 and Task 9 name the account they need. |

## Open questions

Carried from the spec; the first three block specific tasks.

1. Which Hyros account can take test orders? Blocks Tasks 0 and 9.
2. Does order-level `taxes` add to `items[].taxes`? Answered by Task 0; blocks Task 4.
3. How is `hardCost` displayed? Answered by Task 0; informs Task 6's help text.
4. Is the client's stored cost of goods really gross, and which cost plugin writes it? Informs what the client is told to select in Task 9.
5. Should new installs default to `Included in shipping`? Recommendation: no.
6. Is a resync of existing orders wanted? Out of scope here.

---

# Addendum: Carrier cost on free-shipping orders (HyrosWoo 1.4.0)

Spec: [SPEC.md](../SPEC.md), section "Addendum: Carrier cost on free-shipping orders (1.4.0)". Tasks 10-14 in [todo.md](todo.md). Task 9 of the 1.3.0 plan stays open and is independent of this work.

## Overview

Add one amount to **Order values**: what the store pays the carrier for an order the customer was charged no shipping for. `send_sale()` adds it to the order-level `hardCost` on those orders only. With the amount at 0 nothing changes for any store.

## Architecture decisions

- **The amount goes into `hardCost`, next to the payment-processing cost.** Hyros keeps `hardCost` out of income and stores it in the sale's hard cost (verified for 1.3.0). No new payload field and no new Hyros behaviour to verify beyond the split across several sales.
- **The model stays free of WooCommerce objects.** `Hyros_Order_Values::free_shipping_cost(float $shipping_charged, bool $ships_by_carrier)` returns the amount or 0. `send_sale()` works out the boolean from the order's shipping lines in a small private helper and passes it in.
- **"Shipped by a carrier" = at least one shipping line that is not `local_pickup` or `pickup_location`.** No shipping line means nothing was shipped. Third-party pickup-point methods count as carrier shipments.
- **`hard_cost()` is not changed.** It returns 0 for an unpaid order; the carrier cost must still apply to a fully discounted order that ships, so the two are summed in `send_sale()`.
- **The same option and the same save path.** `hyros_woo_order_values` gains the key `free_shipping_cost`; `sanitize()` fills it with 0 when a 1.3.0 option lacks it, so there is no migration and `uninstall.php` needs no change.
- **The log names the amount per order, not per setting.** `describe()` gets the amount that was added to this order and mentions it only when it is above 0, so support can tell which orders carried it.

## Dependency graph

```
Task 10  Model: setting 'free_shipping_cost' + free_shipping_cost()
   │
   ├── Task 11  send_sale(): carrier detection, amount added to hardCost, log entry
   │
   └── Task 12  Settings page field (view + JS; save already goes through sanitize())
                    │
Task 13  Docs, changelog, version 1.4.0, zip          (after 11 and 12)
Task 14  Check on a store, then client rollout         (after 13; needs a go-ahead)
```

Tasks 11 and 12 do not depend on each other. Task 11 comes first because it holds the behaviour; until Task 12 the setting can only be set through the option.

## Phases

### Phase 4 — Carrier cost
- Task 10: setting and calculation
- Task 11: payload and log
- Checkpoint D: behaviour complete and green in CI
- Task 12: settings field

### Phase 5 — Release
- Task 13: docs, changelog, version, zip
- Task 14: store check and rollout
- Checkpoint E: complete

## Risks and mitigations

| Risk | Impact | Mitigation |
|---|---|---|
| The amount is added to orders that were not shipped (virtual products, local pickup) | High: costs invented on those orders | Two conditions, each with its own test: a shipping line exists, and it is not a local-pickup method. |
| A store's pickup method has a third-party id and is treated as a carrier shipment | Medium | Documented; the `hyros_woo_order_payload` filter can remove the cost. Open question 1 asks the store what methods it uses. |
| The default drifts and stores that set nothing start sending `hardCost` | High | The existing default-payload regression runs unchanged; one more assertion with the key missing from the option. |
| Hyros splits an order-level `hardCost` across several sales in an unexpected way | Low: the order's total cost is the same | Task 14 reads the sales of a real multi-product order back. |
| Hyros does not subtract hard cost in the report the store reads | Medium: the feature would not show where the store looks | Task 14 checks the profit figure in that report; open question 4. |
| No local PHP on the authoring machine | Medium: slower feedback | Work on a branch with a pull request; CI runs the harnesses on every push. |
| Test orders written to a client's production account | High | Ask first (spec boundary). Task 14 names what it needs. |

## Open questions

Carried from the addendum. None blocks Tasks 10-13.

1. One amount for every free-shipping order, or does it vary by country or carrier? Changes the scope if it varies.
2. Is `hardCost` acceptable, or must the number appear as cost of goods? Changes Task 11 only.
3. How does Hyros split an order-level `hardCost` across several sales? Answered in Task 14.
4. Which Hyros report does the store read profit from? Needed for Task 14.
