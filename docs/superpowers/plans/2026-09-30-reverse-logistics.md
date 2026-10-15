# Reverse Logistics Implementation Plan

**Goal:** Book return collections and replacement waybills from the WooCommerce order screen, each with an optional payment request to the customer, without touching the behaviour of the existing outbound waybill.

**Spec:** `docs/superpowers/specs/2026-09-30-reverse-logistics-design.md`

**Architecture:** Single-file procedural plugin kept; new code in `includes/`. Pure helpers unit tested with the standalone runner. The PostNet API gains three small additions in the `postnet2` repo, deployed before the plugin.

**Order of work:** API first (so staging can be exercised end to end), then plugin data and flows, then UI, then release.

---

## Task 1: API additions (`postnet2`, branch `feature/plugin-returns-api`)

- [x] `shipment_type` field (outbound | return | replacement) validated on the order endpoint; email subject and `{{shipment_type}}`, `{{shipment_type_label}}` tags; items template shows collect-from and deliver-to for returns
- [x] `pickup_date`, `ready_time`, `closing_time` validated (format, not in the past, ready before closing) and honoured by `createCollectionRequest`; the old same-day or next-day rule stays the default
- [x] `processPluginCollection` at `postnet_api-process_plugin_collection`: books a collection for an existing waybill; GET returns the field spec; `Permission::addClassException` added
- [x] `docs/api/openapi.yaml` and `docs/api/api-documentation.html` updated in the same commit; YAML validated
- [ ] Deploy to staging, run against an Aramex test store: outbound unchanged, return with customer sender, same-store CDS return, rebook after a forced collection failure
- [ ] Deploy to production before the plugin release

## Task 2: Pure helpers (TDD)

- [x] `includes/shipment-helpers.php`: reference suffixing, ids, next index, reasons and default payer, default pickup, API error formatting, prorating, ZA province names, door service keys
- [x] `tests/test-shipment-helpers.php`, run with `php tests/test-shipment-helpers.php`

## Task 3: Data and flows (`includes/reverse-logistics.php`)

- [x] Shipment records in `_postnet_shipments` through the order meta API; get, get-one, put
- [x] Settings readers: return address, destinations per order, default destination, receiver contact for store returns
- [x] Order lines: shippable lines net of refunds and collection-only items, selection with prorated totals, API item shape, rate for selected lines under Fixed or Variable
- [x] Addresses: customer from shipping or billing with province name, settings address to generic, generic to API sender_* or receiver_*; cached is-main lookup
- [x] `wc_postnet_delivery_api_post()`: shared client, parses the `errors` object
- [x] Payment orders: fee-only pending child order under the shipping tax class, linked by meta; live payment state; invoice email send; parent note on child status change
- [x] `wc_postnet_delivery_book_return()`, `wc_postnet_delivery_send_replacement()`, `wc_postnet_delivery_rebook_collection()`

## Task 4: UI (`includes/reverse-logistics-ui.php`, JS, CSS)

- [x] Panel on the order screen: table of shipments, forms for return and replacement, rebook inline form, payment link copy and email
- [x] Payment orders show a notice pointing at the parent instead of the panel
- [x] AJAX: book return, send replacement, rebook collection, email payment link, quote replacement
- [x] `js/wc-postnet-delivery-admin-order.js` rewritten (also removes the inline duplicate that double-bound Create Waybill)
- [x] `css/wc-postnet-delivery-admin.css`
- [x] Customer summary on order details and emails, HTML and plain

## Task 5: Main file, emails, settings

- [x] Version 1.1.0, includes, `POSTNET_PLUGIN_VERSION`
- [x] Outbound `wc_postnet_delivery_create_waybill()` sends through the shared client; legacy meta unchanged
- [x] Settings: Returns Go To, Return Collection Cost, Return Address; sanitizer and defaults
- [x] Email classes `WC_Postnet_Delivery_Return_Email`, `WC_Postnet_Delivery_Replacement_Email` with HTML and plain templates, registered alongside the waybill email
- [x] README features and changelog

## Task 6: QA

- [x] Local Docker WordPress against a mocked PostNet API (2026-09-30): settings sanitizer; panel renders on a PostNet order, payment orders show the parent notice; forms toggle; reason drives payer; destination reveals speed; item picker; quote updates on service change; payment order created with the fee taxed as WooCommerce taxes it; pay-for-order page shows the fee; invoice email carries the pay link; payment status and parent note after paying; rebook inline form; API `errors` object surfaced for returns and the outbound path; return email held until the collection is booked
- [x] Multi Site Mode (mocked): return to a collection address, store return using the collection address contact, replacement with collection from the chosen depot, default depot from the order, rebook of a failed replacement collection
- [x] Live on woodemo against the production API with the test-store key (2026-10-15): return to the seller's store (same-store CDS accepted, waybill TST27615226), return to the seller's address with a booked collection (TST10993612, ref J15D989), replacement to the customer's store (TST03775477), Express replacement charged to the customer with the quote at R185 (TST56616406), payment order settled with cash on delivery and reflected on the parent, outbound retry (TST32449782), settings saved through the sanitizer. Found and fixed: collections on an Aramex test store used production credentials (API), and Aramex refuses a second collection per waybill (rebook now offered only after a failure)
- [x] Regression: Create Waybill in standard mode fires once and writes the legacy meta (browser and PHP); Multi Site Mode outbound covered by the PHP pass; checkout untouched by this change
- [x] HPOS on (the QA container). HPOS off not exercised; the new meta uses the order object API and the legacy keys are unchanged

## Task 7: Release

- [ ] API to production
- [ ] Plugin: tag, deploy to WordPress.org with `deploy.sh`, manual update on sites with auto-updates off
