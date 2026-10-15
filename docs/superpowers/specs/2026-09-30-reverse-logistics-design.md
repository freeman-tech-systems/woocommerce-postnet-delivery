# Design: Reverse Logistics (returns and replacements)

**Date:** 2026-09-30
**Plugin:** Delivery Options For PostNet (`wc-postnet-delivery.php`), version 1.1.0
**Branches:** plugin `feature/reverse-logistics`; PostNet site `feature/plugin-returns-api` (repo `postnet2`)

## 1. Goals

1. From the WooCommerce order screen, book an Aramex **return collection** from the customer, ending at the seller's PostNet store or at the seller's own address, chosen per return.
2. From the same order, create a **replacement waybill** for a second outbound shipment, with the items, service and boxes chosen by the seller.
3. For either, optionally charge the customer through a **payment link**. When the fault is the seller's, both actions must work at no cost to the buyer.
4. Returns and replacements are independent: either can happen without the other, in any order, more than once.
5. Keep the existing outbound waybill flow behaviourally unchanged.

## 2. Locked decisions

| Decision | Choice |
|---|---|
| Return destination | Per return: seller's PostNet store, or seller's door. Default from settings (store). |
| API-side changes | Ship with this release: rebook-collection endpoint, pickup date and ready time, shipment-type flag for the store email. API deploys to production before the plugin release. |
| Order number sent to PostNet | Suffixed: `{order}-RET{n}` for returns, `{order}-REP{n}` for replacements. |
| Collection date | Seller sets pickup date and ready time on the return form; PostNet's same-day or next-day rule is the prefilled value. |
| Reasons | Fixed list with a default payer, seller can override; optional note. `faulty` -> seller, `incorrect_item` -> seller, `changed_mind` -> customer, `other` -> customer. |
| Return collection cost | Settings default, editable per return. |
| Replacement delivery cost | Prefilled from the current Fixed or Variable rate for the chosen service and selected items, editable. Same service as the original order by default. Free-shipping threshold never applies. |
| Tax on charges | Taxable, using the WooCommerce shipping tax class. |
| Payment link | A linked pending child order with one fee line, paid on WooCommerce's own pay-for-order page. Any gateway the store has. |
| Payment vs booking | Fully decoupled. Booking never waits for payment. Paid or unpaid shown on the parent order. Nothing automatic on payment or non-payment. |
| Sending the link | Shown on the order screen to copy, with an "Email to customer" button that sends WooCommerce's Customer invoice email. |
| Unpaid child order | Seller cancels it manually if they give up. |
| Items | Seller picks items and quantities; whole order preselected. |
| Repeatability | Any number of returns and replacements per order, stored as a list. |
| Multi Site Mode | Return-to-door goes to a collection address (the order's selected one by default). Replacement goes out from the selected collection address with a collection booked, as the outbound does today. |
| Customer emails | Two new emails, "return collection booked" and "replacement shipped", under the existing Waybill Email switch. Shipments also listed on My Account and order pages. |
| Order status | Parent order status untouched. Every action adds an order note. No custom statuses. |
| Out of scope | Customer-initiated returns from My Account (estimated separately). Refunds (native WooCommerce). |
| Architecture | Keep the single-file procedural plugin. Pure helpers in `includes/`, unit tested with the standalone runner. Email classes in `includes/`. |

## 3. What the PostNet API already does (verified in `postnet2`)

`postnet_api-process_plugin_order` (`PostnetApi::processPluginOrder`) is a pass-through to Aramex `SubmitWaybill` and, when `create_collection` is true, `SubmitCollection`. Both are billed to the **origin store's** online account number. With `create_collection` the sender is whatever address the caller supplies, so a return is the same call with the customer as sender. When `service_type` is `postnet_to_postnet` and `destination_store` is set, the receiver address is taken from that store. Unknown fields pass validation and reach the Aramex payload builders. Nothing is stored on the PostNet side.

Gaps closed in this release (section 9): no way to rebook a collection for an existing waybill, no caller control of pickup date, and a store notification email that assumes an outbound order.

## 4. Data model (plugin)

The existing outbound waybill keeps its single meta keys (`Waybill Number`, `Tracking URL`, `Label Print`, `Collection Reference`, `_waybill_creation_*`). Returns and replacements live in a new order meta `_postnet_shipments`, an array of records written through the order object's meta API (HPOS safe):

```
id                  'ret-1' | 'rep-2'  (type prefix + per-type counter)
type                'return' | 'replacement'
status              'booked' | 'collection_failed' | 'failed'
created_at          mysql datetime (site time)
created_by          user id
reason              key from the fixed list (returns only)
reason_note         string
payer               'seller' | 'customer'
cost                float, ex tax, amount charged to the customer (0 when seller pays)
payment_order_id    child order id, 0 when seller pays
items               [ { item_id, product_id, name, qty } ]
number_of_boxes     int
service_type        API service key
destination         'store' | 'door' (returns)
receiver            snapshot of the receiver fields sent
sender              snapshot of the sender fields sent (returns)
pickup_date         Y-m-d (returns; replacements in Multi Site Mode)
ready_time          H:i
reference           the suffixed order number sent to PostNet
waybill_number, tracking_url, label_print
collection_reference, collection_error
error               last error text
attempted_at        mysql datetime
collection_address_index  (replacement, Multi Site Mode)
```

Payment status is not stored; it is read live from the child order.

Child orders carry `_postnet_parent_order_id` and `_postnet_shipment_id`. `parent_id` is not used, to stay clear of WooCommerce features that treat child orders specially.

## 5. Return flow

Form on the order screen: items and quantities (whole order preselected, collection-only lines excluded), reason, payer (defaulted from reason), cost (defaulted from settings), return to (PostNet store, or an address), service level for door returns (Express or Economy, default Economy), pickup date and ready time (defaulted from PostNet's rule), boxes, note.

Payload to `process_plugin_order`:

- `origin_store` = the configured PostNet store (the account that pays Aramex).
- `create_collection` = true, `pickup_date`, `ready_time`, `shipment_type` = `return`.
- `sender_*` = the customer from the order's shipping address, with `sender_other_address` = address line 2, `sender_state` = province name from WooCommerce's ZA states, contact number from billing phone (shipping phone when present). Every sender field is sent explicitly because the API silently falls back to the seller's data for missing ones.
- Return to store: `service_type` = `postnet_to_postnet`, `destination_store` = the configured store, receiver contact fields from the return address settings.
- Return to door: `service_type` = main or regional Express or Economy from the `is-main` lookup on the **seller's** postcode; `receiver_*` = the return address (single site) or the chosen collection address (Multi Site Mode).
- `order_number` = `{order}-RET{n}`; `order_items` = selected lines with per-unit weight and dimensions; `order_total` = value of the selected items incl. tax plus the charge to the customer; `shipping_total` = the charge ex tax (0 when seller pays); `tax_total` accordingly.

Response handling: waybill fields stored on the record; `collection_reference` on success; `collection_error` sets status `collection_failed` and shows a **Rebook collection** action which calls the new `process_plugin_collection` endpoint with the same addresses and a fresh pickup date. Rebooking is offered only while no collection exists: Aramex refuses a second collection on a waybill it has accepted (status 25) and returns the existing reference, which the API passes back as an idempotent success flagged `already_booked` (found during live QA on 2026-10-15). HTTP 400 stores the parsed `errors` object as the error text with status `failed`.

If payer is customer and cost > 0, a child order is created (section 7) and its pay URL is shown. Order note on the parent. Customer email (section 8).

## 6. Replacement flow

Form: items and quantities, service (Collect at PostNet only when the original order has a destination store; Express; Economy; default = the original order's service), cost (prefilled from the rate engine for the chosen service and selected items via an AJAX quote), payer, boxes, and in Multi Site Mode the collection address plus pickup date and ready time.

Payload is the existing outbound payload with: `order_number` = `{order}-REP{n}`, `shipment_type` = `replacement`, the selected items only, totals reduced to the selected items plus the charge, and in Multi Site Mode the sender fields, `create_collection`, `pickup_date` and `ready_time`.

The rate prefill builds weight items from the selected order lines (product weight and dimensions) and reuses the pure helpers in `includes/rate-calculations.php`: Fixed mode returns the per-service fee, Variable mode returns the tiered rate. The `is-main` lookup runs on the customer's postcode.

## 7. Payment link

When payer is customer and cost > 0, the plugin creates a WooCommerce order with `created_via` = `postnet_reverse_logistics`, the parent's customer id, billing and shipping addresses copied, one `WC_Order_Item_Fee` named "Return collection for order #{n}" or "Replacement delivery for order #{n}" with the cost, taxable under the shipping tax class, totals calculated, status `pending`. The record stores the child id. The parent gets a note with the child order number; the child gets a note pointing back.

Order screen shows the pay URL with a copy button and an "Email payment link" button which triggers WooCommerce's Customer invoice email for the child order (for pending orders it contains the pay link). Payment status is the child's status, shown live. On the child's status changes the parent gets a note. Fee-only orders have nothing to process, so WooCommerce completes them on payment.

The child order's own screen shows a notice linking to the parent and does not show the PostNet shipments panel.

## 8. Customer-facing

Two new email classes under the existing `waybill_email_enabled` switch, each with HTML and plain templates and its own subject and heading settings:

- `WC_Postnet_Delivery_Return_Email` ("PostNet Return Collection Booked"): collection reference, pickup date and ready time, waybill number, tracking link, items.
- `WC_Postnet_Delivery_Replacement_Email` ("PostNet Replacement Shipped"): waybill number, tracking link, items.

Triggered by `wc_postnet_delivery_return_booked` and `wc_postnet_delivery_replacement_created` with `($order_id, $shipment_id)`.

The order details block (My Account, order received page, order emails) lists each return and replacement with its reference, waybill, tracking link, and for returns the collection reference and pickup date.

## 9. API changes (postnet2, `sites/postnet/PostnetApi.class`)

1. **`processPluginCollection`** at `postnet_api-process_plugin_collection` (POST, Basic auth, `Permission::addClassException`). Fields: `origin_store` (validated), `service_type`, `waybill_number`, `order_number`, all `sender_*` and `receiver_*` (required except `sender_other_address`, `sender_country_code`), `order_items` (for parcel weights and values), optional `pickup_date`, `ready_time`, `closing_time`, `shipment_type`. Calls the existing `createCollectionRequest` with the supplied addresses. Responds `{success: true, collection_reference}` or HTTP 400 `{errors: {"Collection Booking": description}}`.
2. **Pickup date and ready time** honoured by `createCollectionRequest` when supplied and valid (`Y-m-d` not in the past; `H:i` or `H:i:s` before closing time); otherwise the current same-day or next-day rule.
3. **`shipment_type`** (`outbound` default, `return`, `replacement`) validated on both endpoints. Store email subject becomes "Return Shipment Inbound - {store}" or "Replacement Order - {store}". New template tags `{{shipment_type}}` and `{{shipment_type_label}}`, listed in the template help. The items template labels the parties "Collect from" and "Deliver to" for returns.
4. `docs/api/openapi.yaml` updated in the same commit.

## 10. Settings (plugin)

- **Return Address**: the same eight fields as a collection address. Required to use returns. Used as the receiver for door returns in single-site mode and for the receiver contact fields on store returns.
- **Default return destination**: PostNet store or Our address.
- **Default return collection cost** (R, ex tax).

Sanitizer validates all three. Reasons are a fixed list in code.

## 11. Admin order screen

The current waybill status block becomes the top of a **PostNet Shipments** panel: outbound status and Create Waybill button exactly as today, then a table of returns and replacements (type, reference, waybill with label and tracking links, collection reference or error, payment status with link and email button, actions), then **Book return collection** and **Send replacement** buttons that reveal their forms. Inline JavaScript moves to `js/wc-postnet-delivery-admin-order.js`; an admin stylesheet `css/wc-postnet-delivery-admin.css` is enqueued on order pages.

AJAX actions (nonce `wc_postnet_delivery_order_nonce`, capability `edit_shop_orders`): `wc_postnet_book_return`, `wc_postnet_send_replacement`, `wc_postnet_rebook_collection`, `wc_postnet_email_payment_link`, `wc_postnet_quote_replacement`.

## 12. Refactor of the outbound path

`wc_postnet_delivery_create_waybill()` is split into: payload construction (unchanged logic), `wc_postnet_delivery_api_post($path, $data)` (auth, timeout, JSON decode, error parsing), and legacy meta storage. The new flows reuse the post helper and the item builder. The existing bug where an API `errors` object was reported as "Unknown error occurred" is fixed in the shared error parser.

## 13. Files

- `wc-postnet-delivery.php`: settings, sanitizer, version, includes, outbound refactor onto the shared API client.
- `includes/shipment-helpers.php` (new, pure): reference suffixing, next index, default payer, default pickup, API error formatting, prorating, province names, door service keys.
- `includes/reverse-logistics.php` (new): storage, configuration, order lines, addresses, API client, payment orders, booking flows.
- `includes/reverse-logistics-ui.php` (new): admin panel, AJAX handlers, customer summary, asset loading.
- `includes/class-wc-postnet-delivery-shipment-email.php` (new): abstract base plus the two email classes.
- `templates/emails/postnet-return.php`, `postnet-replacement.php` and `plain/` variants (new).
- `js/wc-postnet-delivery-admin-order.js`, `css/wc-postnet-delivery-admin.css`.
- `tests/test-shipment-helpers.php` (new).
- `README.txt`: features, changelog, version.
- postnet2: `sites/postnet/PostnetApi.class`, `sites/postnet/plg/Postnet.plg`, `sites/postnet/tpl/PostnetApi.EmailTemplateInfo.tpl`, `sites/postnet/tpl/PostnetApi.PluginOrderItems.tpl`, `docs/api/openapi.yaml`.

## 14. Risks

- Aramex accepting a CDS waybill whose origin and destination store are the same, and collecting from a residential address on a store account, is assumed from the API shape, not proven. Verify on staging with a test store before release.
- The outbound refactor touches the live flow; retest Create Waybill in standard and Multi Site Mode.
- Some gateways enforce minimum amounts or reject product-less orders on pay-for-order. Test with the gateways on the target sites.
