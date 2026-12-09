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
