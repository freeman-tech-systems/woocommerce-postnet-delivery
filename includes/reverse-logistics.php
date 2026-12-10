<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Reverse logistics: return collections and replacement waybills booked from
 * the WooCommerce order screen, with an optional payment request to the
 * customer for either.
 *
 * The outbound waybill keeps its original single meta keys. Returns and
 * replacements are records in the `_postnet_shipments` order meta, written
 * through the order object so HPOS and post storage both work.
 */

const POSTNET_SHIPMENTS_META = '_postnet_shipments';
const POSTNET_PAYMENT_PARENT_META = '_postnet_parent_order_id';
const POSTNET_PAYMENT_SHIPMENT_META = '_postnet_shipment_id';
const POSTNET_API_BASE = 'https://www.postnet.co.za/';
const POSTNET_API_ORDER_PATH = 'postnet_api-process_plugin_order';
const POSTNET_API_COLLECTION_PATH = 'postnet_api-process_plugin_collection';

/* -------------------------------------------------------------------------
 * Storage
 * ---------------------------------------------------------------------- */

/**
 * All return and replacement records on an order, oldest first.
 *
 * @param WC_Order $order
 * @return array
 */
function wc_postnet_delivery_get_shipments($order) {
  $shipments = $order->get_meta(POSTNET_SHIPMENTS_META, true);
  if (!is_array($shipments)) {
    $legacy = get_post_meta($order->get_id(), POSTNET_SHIPMENTS_META, true);
    $shipments = is_array($legacy) ? $legacy : array();
  }
  return array_values($shipments);
}

/**
 * @param WC_Order $order
 * @param string   $id e.g. 'ret-1'
 * @return array|null
 */
function wc_postnet_delivery_get_shipment($order, $id) {
  foreach (wc_postnet_delivery_get_shipments($order) as $shipment) {
    if (isset($shipment['id']) && $shipment['id'] === $id) {
      return $shipment;
    }
  }
  return null;
}

/**
 * Insert or replace a record (matched on id) and save the order.
 *
 * @param WC_Order $order
 * @param array    $record
 * @return array the stored record
 */
function wc_postnet_delivery_put_shipment($order, array $record) {
  $shipments = wc_postnet_delivery_get_shipments($order);
  $replaced = false;
  foreach ($shipments as $i => $existing) {
    if (isset($existing['id']) && $existing['id'] === $record['id']) {
      $shipments[$i] = $record;
      $replaced = true;
      break;
    }
  }
  if (!$replaced) {
    $shipments[] = $record;
  }
  $order->update_meta_data(POSTNET_SHIPMENTS_META, array_values($shipments));
  $order->save();
  return $record;
}

/* -------------------------------------------------------------------------
 * Configuration
 * ---------------------------------------------------------------------- */

/**
 * @return array reason key => translated label
 */
function wc_postnet_delivery_return_reason_labels() {
  return array(
    'faulty'         => __('Product faulty or damaged', 'delivery-options-postnet-woocommerce'),
    'incorrect_item' => __('Incorrect item sent', 'delivery-options-postnet-woocommerce'),
    'changed_mind'   => __('Customer changed their mind', 'delivery-options-postnet-woocommerce'),
    'other'          => __('Other', 'delivery-options-postnet-woocommerce'),
  );
}

/**
 * The keys a settings address (return address or collection address) carries.
 */
function wc_postnet_delivery_settings_address_keys() {
  return array('sender_street_address', 'sender_other_address', 'sender_country_code', 'sender_suburb', 'sender_postal_code', 'sender_name', 'sender_contact_number', 'sender_contact_person');
}

/**
 * Whether a settings address has every field the courier needs.
 */
function wc_postnet_delivery_settings_address_complete($address) {
  if (!is_array($address)) {
    return false;
  }
  foreach (array('sender_street_address', 'sender_suburb', 'sender_postal_code', 'sender_name', 'sender_contact_number', 'sender_contact_person') as $key) {
    if (empty($address[$key])) {
      return false;
    }
  }
  return true;
}

/**
 * The seller's return address from settings, or null when incomplete.
 *
 * @param array|null $options
 * @return array|null settings-shaped address (sender_* keys)
 */
function wc_postnet_delivery_get_return_address($options = null) {
  if ($options === null) {
    $options = get_option('wc_postnet_delivery_options');
  }
  $address = isset($options['return_address']) ? $options['return_address'] : null;
  return wc_postnet_delivery_settings_address_complete($address) ? $address : null;
}

/**
 * One-line label for a settings address.
 */
function wc_postnet_delivery_settings_address_label($address) {
  return trim(implode(', ', array_filter(array(
    isset($address['sender_name']) ? $address['sender_name'] : '',
    isset($address['sender_street_address']) ? $address['sender_street_address'] : '',
    isset($address['sender_suburb']) ? $address['sender_suburb'] : '',
  ))));
}

/**
 * Name of the configured origin store, from the cached store list.
 */
function wc_postnet_delivery_configured_store_name($options) {
  $code = isset($options['postnet_store']) ? $options['postnet_store'] : '';
  foreach (wc_postnet_delivery_get_store_list() as $store) {
    if (isset($store->code) && $store->code === $code) {
      return isset($store->store_name) ? $store->store_name : $code;
    }
  }
  return $code;
}

/**
 * Where a return can end for this order.
 *
 * @param WC_Order $order
 * @param array    $options
 * @return array key => array('label' => string, 'address' => settings address|null)
 *               Keys: 'store', 'address:return', 'address:<collection index>'.
 */
function wc_postnet_delivery_return_destinations($order, $options) {
  $destinations = array();

  $destinations['store'] = array(
    /* translators: %s: PostNet store name */
    'label'   => sprintf(__('Our PostNet store (%s)', 'delivery-options-postnet-woocommerce'), wc_postnet_delivery_configured_store_name($options)),
    'address' => null,
  );

  if (!empty($options['multi_site_mode']) && !empty($options['collection_addresses']) && is_array($options['collection_addresses'])) {
    foreach ($options['collection_addresses'] as $index => $address) {
      if (wc_postnet_delivery_settings_address_complete($address)) {
        $destinations['address:' . $index] = array(
          /* translators: %s: address summary */
          'label'   => sprintf(__('Our address: %s', 'delivery-options-postnet-woocommerce'), wc_postnet_delivery_settings_address_label($address)),
          'address' => $address,
        );
      }
    }
  } else {
    $return_address = wc_postnet_delivery_get_return_address($options);
    if ($return_address) {
      $destinations['address:return'] = array(
        'label'   => sprintf(__('Our address: %s', 'delivery-options-postnet-woocommerce'), wc_postnet_delivery_settings_address_label($return_address)),
        'address' => $return_address,
      );
    }
  }

  return $destinations;
}

/**
 * Default destination key for a return on this order.
 */
function wc_postnet_delivery_default_return_destination($order, $options, array $destinations) {
  $prefer_door = isset($options['return_destination_default']) && $options['return_destination_default'] === 'door';
  if ($prefer_door) {
    $selected = get_post_meta($order->get_id(), '_collection_address_index', true);
    if ($selected !== '' && isset($destinations['address:' . $selected])) {
      return 'address:' . $selected;
    }
    foreach (array_keys($destinations) as $key) {
      if ($key !== 'store') {
        return $key;
      }
    }
  }
  return 'store';
}

/**
 * The seller contact used as the receiver on a return to the PostNet store.
 * The API replaces the address with the store's own, but still requires the
 * receiver fields, so these come from the return address or, in Multi Site
 * Mode, the first complete collection address.
 *
 * @return array|null settings-shaped address
 */
function wc_postnet_delivery_return_receiver_contact($order, $options) {
  $return_address = wc_postnet_delivery_get_return_address($options);
  if ($return_address) {
    return $return_address;
  }
  if (!empty($options['multi_site_mode']) && !empty($options['collection_addresses']) && is_array($options['collection_addresses'])) {
    $selected = get_post_meta($order->get_id(), '_collection_address_index', true);
    if ($selected !== '' && isset($options['collection_addresses'][$selected]) && wc_postnet_delivery_settings_address_complete($options['collection_addresses'][$selected])) {
      return $options['collection_addresses'][$selected];
    }
    foreach ($options['collection_addresses'] as $address) {
      if (wc_postnet_delivery_settings_address_complete($address)) {
        return $address;
      }
    }
  }
  return null;
}

/* -------------------------------------------------------------------------
 * Order lines
 * ---------------------------------------------------------------------- */

/**
 * Lines PostNet can carry: product lines that are not collection only, with
 * refunded quantities taken off.
 *
 * @param WC_Order $order
 * @return array item_id => line
 */
function wc_postnet_delivery_shippable_order_lines($order) {
  $lines = array();
  foreach ($order->get_items() as $item_id => $item) {
    if (!($item instanceof WC_Order_Item_Product) || wc_postnet_delivery_order_item_is_collection_only($item)) {
      continue;
    }
    $full_qty = (int) $item->get_quantity();
    $qty = $full_qty - abs((int) $order->get_qty_refunded_for_item($item_id));
    if ($qty <= 0) {
      continue;
    }
    $product = $item->get_product();
    $lines[$item_id] = array(
      'item_id'    => (int) $item_id,
      'product_id' => $product ? $product->get_id() : $item->get_product_id(),
      'product'    => $product ? $product : null,
      'name'       => $item->get_name(),
      'qty'        => $qty,
      'full_qty'   => $full_qty,
      'line_total' => (float) $item->get_total(),
      'line_tax'   => (float) $item->get_total_tax(),
      'weight'     => $product ? (float) $product->get_weight() : 0.0,
      'length'     => $product ? (float) $product->get_length() : 0.0,
      'width'      => $product ? (float) $product->get_width() : 0.0,
      'height'     => $product ? (float) $product->get_height() : 0.0,
    );
  }
  return $lines;
}

/**
 * Apply the seller's item selection to the shippable lines.
 *
 * @param WC_Order $order
 * @param array    $selection item_id => quantity
 * @return array item_id => line with selected_qty, selected_total, selected_tax
 */
function wc_postnet_delivery_select_order_lines($order, array $selection) {
  $lines = wc_postnet_delivery_shippable_order_lines($order);
  $selected = array();
  foreach ($selection as $item_id => $qty) {
    $item_id = (int) $item_id;
    $qty = (int) $qty;
    if ($qty <= 0 || !isset($lines[$item_id])) {
      continue;
    }
    $line = $lines[$item_id];
    $line['selected_qty'] = min($qty, $line['qty']);
    $line['selected_total'] = wc_postnet_delivery_prorate($line['line_total'], $line['full_qty'], $line['selected_qty']);
    $line['selected_tax'] = wc_postnet_delivery_prorate($line['line_tax'], $line['full_qty'], $line['selected_qty']);
    $selected[$item_id] = $line;
  }
  return $selected;
}

/**
 * Read the items[] field of a submitted form into item_id => qty.
 */
function wc_postnet_delivery_read_item_selection($raw) {
  $selection = array();
  if (!is_array($raw)) {
    return $selection;
  }
  foreach ($raw as $item_id => $fields) {
    if (!is_array($fields) || empty($fields['include'])) {
      continue;
    }
    $selection[(int) $item_id] = isset($fields['qty']) ? (int) $fields['qty'] : 0;
  }
  return $selection;
}

/**
 * Selected lines in the shape the PostNet API wants.
 */
function wc_postnet_delivery_lines_to_api_items(array $lines) {
  $items = array();
  foreach ($lines as $line) {
    $qty = (int) $line['selected_qty'];
    $line_total = (float) $line['selected_total'];
    $items[] = array(
      'product_id'  => (string) $line['product_id'],
      'description' => $line['name'],
      'qty'         => $qty,
      'price'       => $line_total,
      'unit_price'  => $qty > 0 ? round($line_total / $qty, 2) : $line_total,
      'line_total'  => $line_total,
      'weight'      => (float) $line['weight'],
      'length'      => (float) $line['length'],
      'width'       => (float) $line['width'],
      'height'      => (float) $line['height'],
    );
  }
  return $items;
}

/**
 * Compact item summary stored on a shipment record.
 */
function wc_postnet_delivery_lines_summary(array $lines) {
  $summary = array();
  foreach ($lines as $line) {
    $summary[] = array(
      'item_id'    => (int) $line['item_id'],
      'product_id' => (int) $line['product_id'],
      'name'       => $line['name'],
      'qty'        => (int) $line['selected_qty'],
    );
  }
  return $summary;
}

/**
 * Delivery rate for a set of selected lines under the current Rate Mode.
 *
 * @param array  $lines   selected lines
 * @param string $service API service key
 * @param array  $options plugin options
 * @return float
 */
function wc_postnet_delivery_lines_rate(array $lines, $service, $options) {
  $rate_mode = isset($options['rate_mode']) ? $options['rate_mode'] : 'fixed';

  if ($rate_mode !== 'variable') {
    $key = $service . '_fee';
    return isset($options[$key]) ? (float) $options[$key] : 0.0;
  }

  $divisor = (isset($options['volumetric_divisor']) && (float) $options['volumetric_divisor'] > 0) ? (float) $options['volumetric_divisor'] : 5000;
  $items = array();
  foreach ($lines as $line) {
    $product = $line['product'];
    $items[] = array(
      'actual'     => wc_get_weight((float) $line['weight'], 'kg'),
      'volumetric' => $product ? wc_postnet_delivery_volumetric_weight($product, $divisor) : 0.0,
      'qty'        => (int) $line['selected_qty'],
    );
  }
  $weight = wc_postnet_delivery_calc_chargeable_weight($items);
  $cfg = isset($options['variable_rates'][$service]) ? $options['variable_rates'][$service] : array();
  return wc_postnet_delivery_calc_tiered_rate(
    $weight,
    isset($cfg['base']) ? (float) $cfg['base'] : 0,
    isset($cfg['included_kg']) ? (float) $cfg['included_kg'] : 0,
    isset($cfg['per_kg']) ? (float) $cfg['per_kg'] : 0
  );
}

/* -------------------------------------------------------------------------
 * Addresses
 * ---------------------------------------------------------------------- */

/**
 * Whether a postcode is a main centre, cached for a day.
 */
function wc_postnet_delivery_postcode_is_main($postcode) {
  $postcode = trim((string) $postcode);
  if ($postcode === '') {
    return false;
  }
  $key = 'wc_postnet_ismain_' . md5($postcode);
  $cached = get_transient($key);
  if ($cached !== false) {
    return $cached === 'yes';
  }
  $body = wc_postnet_fetch_url('https://pnsa.restapis.co.za/public/is-main?postcode=' . rawurlencode($postcode));
  $decoded = $body ? json_decode($body) : null;
  $is_main = is_object($decoded) && !empty($decoded->main);
  if (is_object($decoded)) {
    set_transient($key, $is_main ? 'yes' : 'no', DAY_IN_SECONDS);
  }
  return $is_main;
}

/**
 * Province name for a WooCommerce state code.
 */
function wc_postnet_delivery_province_name($country, $state) {
  if ($country === 'ZA' && function_exists('WC') && WC()->countries) {
    $states = WC()->countries->get_states('ZA');
    if (is_array($states) && isset($states[$state])) {
      return $states[$state];
    }
    return wc_postnet_delivery_za_province_name($state);
  }
  return (string) $state;
}

/**
 * The customer as a generic address, from the shipping address or, on
 * ship-to-billing-only stores, the billing address.
 *
 * @param WC_Order $order
 * @return array street_address, other_address, suburb, postal_code, country_code, state, name, contact_person, contact_number
 */
function wc_postnet_delivery_order_customer_address($order) {
  $use_shipping = $order->get_shipping_address_1() !== '' || $order->get_shipping_city() !== '';
  $prefix = $use_shipping ? 'shipping' : 'billing';
  $get = function($field) use ($order, $prefix) {
    $method = 'get_' . $prefix . '_' . $field;
    return method_exists($order, $method) ? (string) $order->$method() : '';
  };

  $person = trim($get('first_name') . ' ' . $get('last_name'));
  $company = $get('company');
  $phone = $use_shipping ? $get('phone') : '';
  if ($phone === '') {
    $phone = (string) $order->get_billing_phone();
  }
  $country = $get('country') !== '' ? $get('country') : 'ZA';

  return array(
    'street_address' => $get('address_1'),
    'other_address'  => $get('address_2'),
    'suburb'         => $get('city'),
    'postal_code'    => $get('postcode'),
    'country_code'   => $country,
    'state'          => wc_postnet_delivery_province_name($country, $get('state')),
    'name'           => $company !== '' ? $company : $person,
    'contact_person' => $person,
    'contact_number' => $phone,
  );
}

/**
 * A settings address (sender_* keys) as a generic address.
 */
function wc_postnet_delivery_settings_address_to_generic(array $address) {
  return array(
    'street_address' => isset($address['sender_street_address']) ? $address['sender_street_address'] : '',
    'other_address'  => isset($address['sender_other_address']) ? $address['sender_other_address'] : '',
    'suburb'         => isset($address['sender_suburb']) ? $address['sender_suburb'] : '',
    'postal_code'    => isset($address['sender_postal_code']) ? $address['sender_postal_code'] : '',
    'country_code'   => !empty($address['sender_country_code']) ? $address['sender_country_code'] : 'ZA',
    'state'          => '',
    'name'           => isset($address['sender_name']) ? $address['sender_name'] : '',
    'contact_person' => isset($address['sender_contact_person']) ? $address['sender_contact_person'] : '',
    'contact_number' => isset($address['sender_contact_number']) ? $address['sender_contact_number'] : '',
  );
}

/**
 * Generic address to the API's sender_* or receiver_* fields.
 *
 * @param array  $address generic address
 * @param string $role    'sender' | 'receiver'
 * @return array
 */
function wc_postnet_delivery_address_to_api_fields(array $address, $role) {
  $fields = array(
    $role . '_street_address' => $address['street_address'],
    $role . '_other_address'  => $address['other_address'],
    $role . '_suburb'         => $address['suburb'],
    $role . '_postal_code'    => $address['postal_code'],
    $role . '_name'           => $address['name'],
    $role . '_contact_person' => $address['contact_person'],
    $role . '_contact_number' => $address['contact_number'],
  );
  if ($address['state'] !== '') {
    $fields[$role . '_state'] = $address['state'];
  }
  if ($role === 'sender') {
    $fields['sender_country_code'] = $address['country_code'];
  }
  return $fields;
}

/**
 * Human-readable one-liner for a generic address.
 */
function wc_postnet_delivery_format_generic_address(array $address) {
  return implode(', ', array_filter(array(
    $address['name'],
    $address['street_address'],
    $address['other_address'],
    $address['suburb'],
    $address['postal_code'],
  )));
}

/* -------------------------------------------------------------------------
 * PostNet API client
 * ---------------------------------------------------------------------- */

/**
 * POST JSON to a PostNet plugin API endpoint with the configured credentials.
 *
 * Success is `success: true` in the body. Anything else is turned into one
 * readable error line, including the API's `errors` object which the old
 * code never parsed (every rejection showed as "Unknown error occurred").
 *
 * @param string     $path    e.g. POSTNET_API_ORDER_PATH
 * @param array      $data
 * @param array|null $options plugin options
 * @return array ok (bool), body (object|null), error (string), code (int)
 */
function wc_postnet_delivery_api_post($path, array $data, $options = null) {
  if ($options === null) {
    $options = get_option('wc_postnet_delivery_options');
  }
  $username = isset($options['postnet_api_key']) ? $options['postnet_api_key'] : '';
  $password = isset($options['postnet_api_passcode']) ? $options['postnet_api_passcode'] : '';

  $response = wp_remote_post(POSTNET_API_BASE . $path, array(
    'method'    => 'POST',
    'headers'   => array(
      'Content-Type'  => 'application/json',
      'Authorization' => 'Basic ' . base64_encode($username . ':' . $password),
    ),
    'body'      => wp_json_encode($data),
    'timeout'   => 45,
    'sslverify' => false,
  ));

  if (is_wp_error($response)) {
    $error = $response->get_error_message();
    error_log('PostNet: ' . $path . ' request failed: ' . $error);
    return array('ok' => false, 'body' => null, 'error' => $error, 'code' => 0);
  }

  $raw = wp_remote_retrieve_body($response);
  $code = (int) wp_remote_retrieve_response_code($response);
  $body = json_decode($raw);

  if (is_object($body) && !empty($body->success)) {
    return array('ok' => true, 'body' => $body, 'error' => '', 'code' => $code);
  }

  $error = '';
  if (is_object($body)) {
    if (isset($body->errors)) {
      $error = wc_postnet_delivery_format_api_errors($body->errors);
    } elseif (isset($body->error)) {
      $error = is_string($body->error) ? $body->error : wp_json_encode($body->error);
    } elseif (isset($body->message)) {
      $error = is_string($body->message) ? $body->message : wp_json_encode($body->message);
    }
  } elseif ($code === 401) {
    $error = __('PostNet rejected the API key and passphrase. Check them on the PostNet Delivery settings page.', 'delivery-options-postnet-woocommerce');
  }
  if ($error === '') {
    /* translators: %d: HTTP status code */
    $error = sprintf(__('PostNet returned an unexpected response (HTTP %d).', 'delivery-options-postnet-woocommerce'), $code);
  }

  error_log('PostNet: ' . $path . ' did not succeed (HTTP ' . $code . '): ' . $error . ' - response: ' . substr((string) $raw, 0, 1000));
  return array('ok' => false, 'body' => $body, 'error' => $error, 'code' => $code);
}

/* -------------------------------------------------------------------------
 * Charges and payment orders
 * ---------------------------------------------------------------------- */

/**
 * Tax class for return and replacement charges: the shipping tax class, or
 * the standard class when shipping inherits from the cart.
 */
function wc_postnet_delivery_charge_tax_class() {
  $class = get_option('woocommerce_shipping_tax_class', '');
  return ($class === 'inherit' || $class === null) ? '' : (string) $class;
}

/**
 * Tax on a charge for this order's customer.
 */
function wc_postnet_delivery_charge_tax($amount, $order) {
  if (!wc_tax_enabled() || (float) $amount <= 0) {
    return 0.0;
  }
  $rates = WC_Tax::find_rates(array_merge(
    wc_postnet_delivery_order_tax_location($order),
    array('tax_class' => wc_postnet_delivery_charge_tax_class())
  ));
  return round((float) array_sum(WC_Tax::calc_tax((float) $amount, $rates, false)), 2);
}

/**
 * The location WooCommerce itself would tax this order's fees at, so the
 * amount quoted to PostNet matches what the payment order charges.
 * Mirrors WC_Abstract_Order::get_tax_location(), which is protected.
 */
function wc_postnet_delivery_order_tax_location($order) {
  $based_on = get_option('woocommerce_tax_based_on', 'shipping');
  if ($based_on === 'shipping' && !$order->get_shipping_country()) {
    $based_on = 'billing';
  }
  if ($based_on === 'base') {
    return array(
      'country'  => WC()->countries->get_base_country(),
      'state'    => WC()->countries->get_base_state(),
      'postcode' => WC()->countries->get_base_postcode(),
      'city'     => WC()->countries->get_base_city(),
    );
  }
  $prefix = $based_on === 'billing' ? 'billing' : 'shipping';
  return array(
    'country'  => $order->{"get_{$prefix}_country"}(),
    'state'    => $order->{"get_{$prefix}_state"}(),
    'postcode' => $order->{"get_{$prefix}_postcode"}(),
    'city'     => $order->{"get_{$prefix}_city"}(),
  );
}

/**
 * Label for the fee line and notes of a payment request.
 */
function wc_postnet_delivery_charge_label(array $shipment, $parent) {
  if ($shipment['type'] === POSTNET_SHIPMENT_TYPE_RETURN) {
    /* translators: %s: parent order number */
    return sprintf(__('Return collection for order #%s', 'delivery-options-postnet-woocommerce'), $parent->get_order_number());
  }
  /* translators: %s: parent order number */
  return sprintf(__('Replacement delivery for order #%s', 'delivery-options-postnet-woocommerce'), $parent->get_order_number());
}

/**
 * Create the pending order the customer pays through WooCommerce's own
 * pay-for-order page. One fee line, taxable under the shipping tax class,
 * addresses copied from the parent, linked back through meta.
 *
 * @param WC_Order $parent
 * @param array    $shipment record with 'cost' (ex tax)
 * @return WC_Order|WP_Error
 */
function wc_postnet_delivery_create_payment_order($parent, array $shipment) {
  $child = wc_create_order(array(
    'customer_id' => $parent->get_customer_id(),
    'created_via' => 'postnet_reverse_logistics',
    'status'      => 'pending',
  ));
  if (is_wp_error($child)) {
    return $child;
  }

  $child->set_address($parent->get_address('billing'), 'billing');
  $child->set_address($parent->get_address('shipping'), 'shipping');
  $child->set_currency($parent->get_currency());
  $child->set_customer_ip_address($parent->get_customer_ip_address());

  $fee = new WC_Order_Item_Fee();
  $fee->set_name(wc_postnet_delivery_charge_label($shipment, $parent));
  $fee->set_amount((float) $shipment['cost']);
  $fee->set_total((float) $shipment['cost']);
  $fee->set_tax_status(wc_tax_enabled() ? 'taxable' : 'none');
  $fee->set_tax_class(wc_postnet_delivery_charge_tax_class());
  $child->add_item($fee);

  $child->update_meta_data(POSTNET_PAYMENT_PARENT_META, $parent->get_id());
  $child->update_meta_data(POSTNET_PAYMENT_SHIPMENT_META, $shipment['id']);
  $child->calculate_totals(true);
  $child->add_order_note(sprintf(
    /* translators: 1: shipment reference, 2: parent order number */
    __('Payment request for %1$s on order #%2$s. The customer pays this through the pay-for-order link.', 'delivery-options-postnet-woocommerce'),
    $shipment['reference'],
    $parent->get_order_number()
  ));
  $child->save();

  return $child;
}

/**
 * Send WooCommerce's Customer invoice email for a payment order; for a
 * pending order it carries the pay link.
 *
 * @param WC_Order $child
 * @return bool
 */
function wc_postnet_delivery_email_payment_link($child) {
  $mailer = WC()->mailer();
  $emails = $mailer->get_emails();
  if (!isset($emails['WC_Email_Customer_Invoice'])) {
    return false;
  }
  do_action('woocommerce_before_resend_order_emails', $child, 'customer_invoice');
  $emails['WC_Email_Customer_Invoice']->trigger($child->get_id(), $child);
  do_action('woocommerce_after_resend_order_email', $child, 'customer_invoice');
  $child->add_order_note(__('Payment link emailed to the customer.', 'delivery-options-postnet-woocommerce'));
  return true;
}

/**
 * Live payment state of a shipment record.
 *
 * @return array status ('none'|'pending'|'paid'|'cancelled'|'other'), label, url, order (WC_Order|null)
 */
function wc_postnet_delivery_shipment_payment_state(array $shipment) {
  $state = array('status' => 'none', 'label' => __('No charge to the customer', 'delivery-options-postnet-woocommerce'), 'url' => '', 'order' => null);
  if (empty($shipment['payment_order_id'])) {
    if (!empty($shipment['cost']) && (float) $shipment['cost'] > 0 && $shipment['payer'] === 'customer') {
      $state['label'] = __('Payment order could not be created', 'delivery-options-postnet-woocommerce');
    }
    return $state;
  }
  $child = wc_get_order((int) $shipment['payment_order_id']);
  if (!$child) {
    $state['label'] = __('Payment order missing', 'delivery-options-postnet-woocommerce');
    return $state;
  }
  $state['order'] = $child;
  $status = $child->get_status();
  if ($child->is_paid()) {
    $state['status'] = 'paid';
    $state['label'] = __('Paid', 'delivery-options-postnet-woocommerce');
  } elseif (in_array($status, array('cancelled', 'failed', 'refunded'), true)) {
    $state['status'] = 'cancelled';
    $state['label'] = wc_get_order_status_name($status);
  } elseif ($child->needs_payment()) {
    $state['status'] = 'pending';
    $state['label'] = __('Awaiting payment', 'delivery-options-postnet-woocommerce');
    $state['url'] = $child->get_checkout_payment_url();
  } else {
    $state['status'] = 'other';
    $state['label'] = wc_get_order_status_name($status);
  }
  return $state;
}

/**
 * Note the parent order whenever a payment order changes status.
 */
function wc_postnet_delivery_payment_order_status_changed($order_id, $from, $to, $order) {
  if (!($order instanceof WC_Order)) {
    return;
  }
  $parent_id = (int) $order->get_meta(POSTNET_PAYMENT_PARENT_META, true);
  if (!$parent_id) {
    return;
  }
  $parent = wc_get_order($parent_id);
  if (!$parent) {
    return;
  }
  $shipment_id = (string) $order->get_meta(POSTNET_PAYMENT_SHIPMENT_META, true);
  $shipment = wc_postnet_delivery_get_shipment($parent, $shipment_id);
  $parent->add_order_note(sprintf(
    /* translators: 1: payment order number, 2: shipment reference, 3: new status name */
    __('Payment order #%1$s for %2$s is now %3$s.', 'delivery-options-postnet-woocommerce'),
    $order->get_order_number(),
    $shipment ? $shipment['reference'] : $shipment_id,
    wc_get_order_status_name($to)
  ));
}
add_action('woocommerce_order_status_changed', 'wc_postnet_delivery_payment_order_status_changed', 10, 4);

/* -------------------------------------------------------------------------
 * Booking flows
 * ---------------------------------------------------------------------- */

/**
 * Validate a pickup date and time from a form; fall back to PostNet's rule.
 *
 * @return array|WP_Error array('date' => Y-m-d, 'ready_time' => H:i)
 */
function wc_postnet_delivery_read_pickup($date, $ready_time) {
  $default = wc_postnet_delivery_default_pickup(current_time('timestamp'));
  $date = trim((string) $date);
  $ready_time = trim((string) $ready_time);

  if ($date === '') {
    $date = $default['date'];
  }
  $parsed = DateTime::createFromFormat('Y-m-d', $date);
  if (!$parsed || $parsed->format('Y-m-d') !== $date) {
    return new WP_Error('pickup_date', __('The pickup date must be a valid date.', 'delivery-options-postnet-woocommerce'));
  }
  if ($date < current_time('Y-m-d')) {
    return new WP_Error('pickup_date', __('The pickup date cannot be in the past.', 'delivery-options-postnet-woocommerce'));
  }

  if ($ready_time === '') {
    $ready_time = $default['ready_time'];
  }
  if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $ready_time)) {
    return new WP_Error('ready_time', __('The ready time must be a valid time of day.', 'delivery-options-postnet-woocommerce'));
  }
  $ready_time = substr($ready_time, 0, 5);
  if ($ready_time >= '17:00') {
    return new WP_Error('ready_time', __('The ready time must be before 17:00, when the courier stops collecting.', 'delivery-options-postnet-woocommerce'));
  }

  return array('date' => $date, 'ready_time' => $ready_time);
}

/**
 * Common validation for both flows: the plugin is configured and the
 * selection is not empty.
 *
 * @return array|WP_Error selected lines
 */
function wc_postnet_delivery_prepare_booking($order, array $input, $options) {
  if (empty($options['postnet_store']) || empty($options['postnet_api_key'])) {
    return new WP_Error('config', __('The PostNet store, API key and passphrase must be set on the PostNet Delivery settings page first.', 'delivery-options-postnet-woocommerce'));
  }
  $lines = wc_postnet_delivery_select_order_lines($order, wc_postnet_delivery_read_item_selection(isset($input['items']) ? $input['items'] : array()));
  if (empty($lines)) {
    return new WP_Error('items', __('Select at least one item with a quantity of one or more.', 'delivery-options-postnet-woocommerce'));
  }
  return $lines;
}

/**
 * Reason, payer and cost from a form, with the reason driving the default payer.
 */
function wc_postnet_delivery_read_charge(array $input, $default_cost) {
  $reasons = wc_postnet_delivery_return_reasons();
  $reason = isset($input['reason']) && isset($reasons[$input['reason']]) ? $input['reason'] : 'other';
  $payer = isset($input['payer']) && in_array($input['payer'], array('seller', 'customer'), true) ? $input['payer'] : wc_postnet_delivery_reason_default_payer($reason);
  $cost = 0.0;
  if ($payer === 'customer') {
    $cost = isset($input['cost']) && $input['cost'] !== '' ? max(0, (float) wc_format_decimal(wp_unslash($input['cost']))) : (float) $default_cost;
  }
  return array(
    'reason'      => $reason,
    'reason_note' => isset($input['reason_note']) ? sanitize_text_field(wp_unslash($input['reason_note'])) : '',
    'payer'       => $payer,
    'cost'        => round($cost, 2),
  );
}

/**
 * Totals for the API payload: the selected items plus whatever the customer
 * is charged for this shipment.
 */
function wc_postnet_delivery_shipment_totals(array $lines, $charge, $charge_tax) {
  $items_total = 0.0;
  $items_tax = 0.0;
  foreach ($lines as $line) {
    $items_total += (float) $line['selected_total'] + (float) $line['selected_tax'];
    $items_tax += (float) $line['selected_tax'];
  }
  return array(
    'order_total'    => round($items_total + $charge + $charge_tax, 2),
    'shipping_total' => round($charge, 2),
    'tax_total'      => round($items_tax + $charge_tax, 2),
  );
}

/**
 * Store the outcome of a successful API call on a record, create the payment
 * order when the customer pays, note the parent, and fire the customer email.
 */
function wc_postnet_delivery_finish_booking($order, array $record, $body, array $sender_fields, array $receiver_fields, $email_action) {
  $record['waybill_number'] = isset($body->waybill_number) ? sanitize_text_field($body->waybill_number) : '';
  $record['tracking_url'] = isset($body->tracking_url) ? esc_url_raw($body->tracking_url) : '';
  $record['label_print'] = isset($body->label_print) ? esc_url_raw($body->label_print) : '';
  $record['sender'] = $sender_fields;
  $record['receiver'] = $receiver_fields;

  if (!empty($body->collection_error)) {
    $record['status'] = 'collection_failed';
    $record['collection_error'] = sanitize_text_field($body->collection_error);
  } elseif (!empty($body->collection_reference)) {
    $record['status'] = 'booked';
    $record['collection_reference'] = sanitize_text_field($body->collection_reference);
  } else {
    $record['status'] = 'booked';
  }

  if ($record['payer'] === 'customer' && (float) $record['cost'] > 0) {
    $child = wc_postnet_delivery_create_payment_order($order, $record);
    if (is_wp_error($child)) {
      error_log('PostNet: payment order for ' . $record['reference'] . ' failed: ' . $child->get_error_message());
      $record['error'] = $child->get_error_message();
    } else {
      $record['payment_order_id'] = $child->get_id();
    }
  }

  wc_postnet_delivery_put_shipment($order, $record);

  $label = $record['type'] === POSTNET_SHIPMENT_TYPE_RETURN
    ? __('Return collection', 'delivery-options-postnet-woocommerce')
    : __('Replacement', 'delivery-options-postnet-woocommerce');
  $note = sprintf(
    /* translators: 1: shipment kind, 2: reference, 3: waybill number */
    __('%1$s %2$s booked with PostNet, waybill %3$s.', 'delivery-options-postnet-woocommerce'),
    $label, $record['reference'], $record['waybill_number']
  );
  if ($record['status'] === 'collection_failed') {
    /* translators: %s: courier error */
    $note .= ' ' . sprintf(__('The collection could not be booked: %s. Use "Rebook collection" on the order screen.', 'delivery-options-postnet-woocommerce'), $record['collection_error']);
  } elseif (!empty($record['collection_reference'])) {
    /* translators: %s: collection reference */
    $note .= ' ' . sprintf(__('Collection reference %s.', 'delivery-options-postnet-woocommerce'), $record['collection_reference']);
  }
  if ($record['payer'] === 'customer' && (float) $record['cost'] > 0) {
    $note .= ' ' . ($record['payment_order_id']
      /* translators: 1: amount, 2: payment order number */
      ? sprintf(__('Customer to pay %1$s via payment order #%2$s.', 'delivery-options-postnet-woocommerce'), wc_price($record['cost'], array('currency' => $order->get_currency())), wc_get_order($record['payment_order_id'])->get_order_number())
      : __('The payment order could not be created.', 'delivery-options-postnet-woocommerce'));
  } else {
    $note .= ' ' . __('No charge to the customer.', 'delivery-options-postnet-woocommerce');
  }
  $order->add_order_note(wp_strip_all_tags($note));

  // A return email promises a collection, so it waits until one is booked
  // (see wc_postnet_delivery_rebook_collection). Replacements always mail.
  if ($record['status'] === 'booked' || $record['type'] !== POSTNET_SHIPMENT_TYPE_RETURN) {
    wc_postnet_delivery_fire_shipment_email($order, $record['id'], $email_action);
  }

  return $record;
}

/**
 * Fire a shipment email action with the WooCommerce email classes loaded
 * (they are lazy, so nothing would listen otherwise).
 */
function wc_postnet_delivery_fire_shipment_email($order, $shipment_id, $action) {
  WC()->mailer();
  do_action($action, $order->get_id(), $shipment_id);
}

/**
 * Book an Aramex collection from the customer for the selected items.
 *
 * @param WC_Order $order
 * @param array    $input form fields: items, reason, reason_note, payer, cost, destination,
 *                        service_level, pickup_date, ready_time, number_of_boxes
 * @return array|WP_Error the stored record
 */
function wc_postnet_delivery_book_return($order, array $input) {
  $options = get_option('wc_postnet_delivery_options');

  $lines = wc_postnet_delivery_prepare_booking($order, $input, $options);
  if (is_wp_error($lines)) {
    return $lines;
  }

  $destinations = wc_postnet_delivery_return_destinations($order, $options);
  $destination_key = isset($input['destination']) ? sanitize_text_field(wp_unslash($input['destination'])) : 'store';
  if (!isset($destinations[$destination_key])) {
    return new WP_Error('destination', __('Choose where the return should be delivered.', 'delivery-options-postnet-woocommerce'));
  }

  $customer = wc_postnet_delivery_order_customer_address($order);
  foreach (array('street_address', 'suburb', 'postal_code', 'contact_number') as $field) {
    if (trim((string) $customer[$field]) === '') {
      return new WP_Error('address', __('The order has no complete customer address and phone number, which the courier needs to collect. Edit the shipping address first.', 'delivery-options-postnet-woocommerce'));
    }
  }

  $pickup = wc_postnet_delivery_read_pickup(isset($input['pickup_date']) ? $input['pickup_date'] : '', isset($input['ready_time']) ? $input['ready_time'] : '');
  if (is_wp_error($pickup)) {
    return $pickup;
  }

  $charge = wc_postnet_delivery_read_charge($input, isset($options['return_collection_cost']) ? $options['return_collection_cost'] : 0);
  $boxes = isset($input['number_of_boxes']) ? max(1, (int) $input['number_of_boxes']) : 1;

  if ($destination_key === 'store') {
    $contact = wc_postnet_delivery_return_receiver_contact($order, $options);
    if (!$contact) {
      return new WP_Error('return_address', __('Fill in the Return Address on the PostNet Delivery settings page first. The courier needs a contact person and number at the receiving end.', 'delivery-options-postnet-woocommerce'));
    }
    $receiver = wc_postnet_delivery_settings_address_to_generic($contact);
    $service_type = 'postnet_to_postnet';
    $destination_store = $options['postnet_store'];
    $receiver_label = $destinations['store']['label'];
  } else {
    $receiver = wc_postnet_delivery_settings_address_to_generic($destinations[$destination_key]['address']);
    $level = isset($input['service_level']) && $input['service_level'] === 'express' ? 'express' : 'economy';
    $service_type = wc_postnet_delivery_door_service_key(wc_postnet_delivery_postcode_is_main($receiver['postal_code']), $level);
    $destination_store = '';
    $receiver_label = wc_postnet_delivery_format_generic_address($receiver);
  }

  $shipments = wc_postnet_delivery_get_shipments($order);
  $index = wc_postnet_delivery_next_shipment_index($shipments, POSTNET_SHIPMENT_TYPE_RETURN);
  $reference = wc_postnet_delivery_shipment_reference($order->get_order_number(), POSTNET_SHIPMENT_TYPE_RETURN, $index);

  $charge_tax = wc_postnet_delivery_charge_tax($charge['cost'], $order);
  $sender_fields = wc_postnet_delivery_address_to_api_fields($customer, 'sender');
  $receiver_fields = wc_postnet_delivery_address_to_api_fields($receiver, 'receiver');

  $data = array_merge(array(
    'online_store_name' => get_bloginfo('name'),
    'collection_type'   => isset($options['collection_type']) ? $options['collection_type'] : 'always_collect',
    'shipment_type'     => 'return',
    'waybill_option'    => 'user_specified',
    'number_of_boxes'   => $boxes,
    'service_type'      => $service_type,
    'origin_store'      => $options['postnet_store'],
    'destination_store' => $destination_store,
    'order_number'      => $reference,
    'order_items'       => wc_postnet_delivery_lines_to_api_items($lines),
    'create_collection' => true,
    'pickup_date'       => $pickup['date'],
    'ready_time'        => $pickup['ready_time'],
  ), $sender_fields, $receiver_fields, wc_postnet_delivery_shipment_totals($lines, $charge['cost'], $charge_tax));

  $result = wc_postnet_delivery_api_post(POSTNET_API_ORDER_PATH, $data, $options);
  if (!$result['ok']) {
    /* translators: 1: reference, 2: error */
    $order->add_order_note(sprintf(__('Return collection %1$s could not be booked: %2$s', 'delivery-options-postnet-woocommerce'), $reference, $result['error']));
    return new WP_Error('api', $result['error']);
  }

  $record = array_merge(array(
    'id'                   => wc_postnet_delivery_shipment_id(POSTNET_SHIPMENT_TYPE_RETURN, $index),
    'index'                => $index,
    'type'                 => POSTNET_SHIPMENT_TYPE_RETURN,
    'status'               => 'booked',
    'created_at'           => current_time('mysql'),
    'created_by'           => get_current_user_id(),
    'payment_order_id'     => 0,
    'items'                => wc_postnet_delivery_lines_summary($lines),
    'number_of_boxes'      => $boxes,
    'service_type'         => $service_type,
    'destination'          => $destination_key === 'store' ? 'store' : 'door',
    'destination_label'    => $receiver_label,
    'pickup_date'          => $pickup['date'],
    'ready_time'           => $pickup['ready_time'],
    'reference'            => $reference,
    'waybill_number'       => '',
    'tracking_url'         => '',
    'label_print'          => '',
    'collection_reference' => '',
    'collection_error'     => '',
    'error'                => '',
    'attempted_at'         => current_time('mysql'),
  ), $charge);

  return wc_postnet_delivery_finish_booking($order, $record, $result['body'], $sender_fields, $receiver_fields, 'wc_postnet_delivery_return_booked');
}

/**
 * Services a replacement can be sent with on this order.
 *
 * @return array key ('store'|'express'|'economy') => label
 */
function wc_postnet_delivery_replacement_services($order, $options) {
  $services = array();
  $enabled = isset($options['service_type']) ? (array) $options['service_type'] : array();
  if (wc_postnet_delivery_get_order_destination_store($order) !== null && in_array('postnet_to_postnet', $enabled, true)) {
    $services['store'] = POSTNET_SHIPPING_STORE;
  }
  if (in_array('main_centre_express', $enabled, true) || in_array('regional_centre_express', $enabled, true)) {
    $services['express'] = POSTNET_SHIPPING_EXPRESS;
  }
  if (in_array('main_centre_economy', $enabled, true) || in_array('regional_centre_economy', $enabled, true)) {
    $services['economy'] = POSTNET_SHIPPING_ECONOMY;
  }
  return $services;
}

/**
 * The service key of the order's original shipping line: 'store', 'express' or 'economy'.
 */
function wc_postnet_delivery_order_service_key($order) {
  foreach ($order->get_items('shipping') as $item) {
    $internal = wc_postnet_delivery_get_postnet_internal_id_for_rate($item->get_method_id() . ':' . $item->get_instance_id());
    if ($internal === POSTNET_METHOD_ID_STORE) return 'store';
    if ($internal === POSTNET_METHOD_ID_ECONOMY) return 'economy';
    if ($internal === POSTNET_METHOD_ID_EXPRESS || $internal === POSTNET_METHOD_ID_FREE) return 'express';
  }
  return 'express';
}

/**
 * Resolve a replacement service choice to the API service key for this customer.
 *
 * @return array|WP_Error array('service_type' => ..., 'destination_store' => ...)
 */
function wc_postnet_delivery_resolve_replacement_service($order, $service_key, $options) {
  $available = wc_postnet_delivery_replacement_services($order, $options);
  if (!isset($available[$service_key])) {
    return new WP_Error('service', __('Choose a delivery service for the replacement.', 'delivery-options-postnet-woocommerce'));
  }
  if ($service_key === 'store') {
    $store = wc_postnet_delivery_get_order_destination_store($order);
    return array('service_type' => 'postnet_to_postnet', 'destination_store' => $store['code']);
  }
  $customer = wc_postnet_delivery_order_customer_address($order);
  return array(
    'service_type'      => wc_postnet_delivery_door_service_key(wc_postnet_delivery_postcode_is_main($customer['postal_code']), $service_key),
    'destination_store' => '',
  );
}

/**
 * Delivery cost quote for a replacement: the current rate for the chosen
 * service and selected items.
 *
 * @return float|WP_Error
 */
function wc_postnet_delivery_quote_replacement($order, $service_key, array $selection) {
  $options = get_option('wc_postnet_delivery_options');
  $lines = wc_postnet_delivery_select_order_lines($order, $selection);
  if (empty($lines)) {
    return 0.0;
  }
  $resolved = wc_postnet_delivery_resolve_replacement_service($order, $service_key, $options);
  if (is_wp_error($resolved)) {
    return $resolved;
  }
  return round(wc_postnet_delivery_lines_rate($lines, $resolved['service_type'], $options), 2);
}

/**
 * Create a second outbound waybill for the selected items.
 *
 * @param WC_Order $order
 * @param array    $input form fields: items, service, reason, reason_note, payer, cost,
 *                        number_of_boxes, collection_address_index, pickup_date, ready_time
 * @return array|WP_Error the stored record
 */
function wc_postnet_delivery_send_replacement($order, array $input) {
  $options = get_option('wc_postnet_delivery_options');

  $lines = wc_postnet_delivery_prepare_booking($order, $input, $options);
  if (is_wp_error($lines)) {
    return $lines;
  }

  $service_key = isset($input['service']) ? sanitize_text_field(wp_unslash($input['service'])) : wc_postnet_delivery_order_service_key($order);
  $resolved = wc_postnet_delivery_resolve_replacement_service($order, $service_key, $options);
  if (is_wp_error($resolved)) {
    return $resolved;
  }

  $customer = wc_postnet_delivery_order_customer_address($order);
  if ($resolved['destination_store'] === '') {
    foreach (array('street_address', 'suburb', 'postal_code') as $field) {
      if (trim((string) $customer[$field]) === '') {
        return new WP_Error('address', __('The order has no complete customer address to deliver to. Edit the shipping address first.', 'delivery-options-postnet-woocommerce'));
      }
    }
  }

  $default_cost = wc_postnet_delivery_lines_rate($lines, $resolved['service_type'], $options);
  $charge = wc_postnet_delivery_read_charge($input, $default_cost);
  $boxes = isset($input['number_of_boxes']) ? max(1, (int) $input['number_of_boxes']) : 1;

  $shipments = wc_postnet_delivery_get_shipments($order);
  $index = wc_postnet_delivery_next_shipment_index($shipments, POSTNET_SHIPMENT_TYPE_REPLACEMENT);
  $reference = wc_postnet_delivery_shipment_reference($order->get_order_number(), POSTNET_SHIPMENT_TYPE_REPLACEMENT, $index);
  $charge_tax = wc_postnet_delivery_charge_tax($charge['cost'], $order);
  $receiver_fields = wc_postnet_delivery_address_to_api_fields($customer, 'receiver');

  $data = array_merge(array(
    'online_store_name' => get_bloginfo('name'),
    'collection_type'   => isset($options['collection_type']) ? $options['collection_type'] : 'always_collect',
    'shipment_type'     => 'replacement',
    'waybill_option'    => 'user_specified',
    'number_of_boxes'   => $boxes,
    'service_type'      => $resolved['service_type'],
    'origin_store'      => $options['postnet_store'],
    'destination_store' => $resolved['destination_store'],
    'order_number'      => $reference,
    'order_items'       => wc_postnet_delivery_lines_to_api_items($lines),
  ), $receiver_fields, wc_postnet_delivery_shipment_totals($lines, $charge['cost'], $charge_tax));

  // A replacement goes to the same door as the order, so it carries the same delivery note.
  $special_instructions = wc_postnet_delivery_waybill_special_instructions($order->get_customer_note(), $resolved['service_type']);
  if ($special_instructions !== '') {
    $data['special_instructions'] = $special_instructions;
  }

  $sender_fields = array();
  $pickup = array('date' => '', 'ready_time' => '');
  $collection_address_index = '';
  if (!empty($options['multi_site_mode'])) {
    $collection_address_index = isset($input['collection_address_index']) ? sanitize_text_field(wp_unslash($input['collection_address_index'])) : get_post_meta($order->get_id(), '_collection_address_index', true);
    $addresses = isset($options['collection_addresses']) ? $options['collection_addresses'] : array();
    if ($collection_address_index === '' || !isset($addresses[$collection_address_index])) {
      return new WP_Error('collection_address', __('Select the collection address the replacement is sent from.', 'delivery-options-postnet-woocommerce'));
    }
    $pickup = wc_postnet_delivery_read_pickup(isset($input['pickup_date']) ? $input['pickup_date'] : '', isset($input['ready_time']) ? $input['ready_time'] : '');
    if (is_wp_error($pickup)) {
      return $pickup;
    }
    $sender_fields = wc_postnet_delivery_address_to_api_fields(wc_postnet_delivery_settings_address_to_generic($addresses[$collection_address_index]), 'sender');
    $data = array_merge($data, $sender_fields, array(
      'create_collection' => true,
      'pickup_date'       => $pickup['date'],
      'ready_time'        => $pickup['ready_time'],
    ));
  }

  $result = wc_postnet_delivery_api_post(POSTNET_API_ORDER_PATH, $data, $options);
  if (!$result['ok']) {
    /* translators: 1: reference, 2: error */
    $order->add_order_note(sprintf(__('Replacement %1$s could not be created: %2$s', 'delivery-options-postnet-woocommerce'), $reference, $result['error']));
    return new WP_Error('api', $result['error']);
  }

  $record = array_merge(array(
    'id'                       => wc_postnet_delivery_shipment_id(POSTNET_SHIPMENT_TYPE_REPLACEMENT, $index),
    'index'                    => $index,
    'type'                     => POSTNET_SHIPMENT_TYPE_REPLACEMENT,
    'status'                   => 'booked',
    'created_at'               => current_time('mysql'),
    'created_by'               => get_current_user_id(),
    'payment_order_id'         => 0,
    'items'                    => wc_postnet_delivery_lines_summary($lines),
    'number_of_boxes'          => $boxes,
    'service_type'             => $resolved['service_type'],
    'service_key'              => $service_key,
    'destination'              => $resolved['destination_store'] !== '' ? 'store' : 'door',
    'destination_label'        => $resolved['destination_store'] !== '' ? wc_postnet_delivery_get_order_destination_store($order)['name'] : wc_postnet_delivery_format_generic_address($customer),
    'collection_address_index' => $collection_address_index,
    'pickup_date'              => $pickup['date'],
    'ready_time'               => $pickup['ready_time'],
    'reference'                => $reference,
    'waybill_number'           => '',
    'tracking_url'             => '',
    'label_print'              => '',
    'collection_reference'     => '',
    'collection_error'         => '',
    'error'                    => '',
    'attempted_at'             => current_time('mysql'),
  ), $charge);

  return wc_postnet_delivery_finish_booking($order, $record, $result['body'], $sender_fields, $receiver_fields, 'wc_postnet_delivery_replacement_created');
}

/**
 * Book the collection again for a shipment whose waybill exists but whose
 * collection failed, or whose pickup day must change.
 *
 * @return array|WP_Error the updated record
 */
function wc_postnet_delivery_rebook_collection($order, $shipment_id, $pickup_date, $ready_time) {
  $options = get_option('wc_postnet_delivery_options');
  $record = wc_postnet_delivery_get_shipment($order, $shipment_id);
  if (!$record || empty($record['waybill_number'])) {
    return new WP_Error('shipment', __('There is no waybill to book a collection for.', 'delivery-options-postnet-woocommerce'));
  }
  if (empty($record['sender']) || empty($record['receiver'])) {
    return new WP_Error('shipment', __('This shipment has no collection address on record, so its collection cannot be rebooked from here.', 'delivery-options-postnet-woocommerce'));
  }

  $pickup = wc_postnet_delivery_read_pickup($pickup_date, $ready_time);
  if (is_wp_error($pickup)) {
    return $pickup;
  }

  $selection = array();
  foreach ((array) $record['items'] as $item) {
    $selection[(int) $item['item_id']] = (int) $item['qty'];
  }
  $lines = wc_postnet_delivery_select_order_lines($order, $selection);
  $items = !empty($lines) ? wc_postnet_delivery_lines_to_api_items($lines) : array(array(
    'product_id' => '0', 'description' => $record['reference'], 'qty' => 1, 'price' => 0.0, 'weight' => 0.0,
  ));

  $data = array_merge(array(
    'origin_store'   => $options['postnet_store'],
    'service_type'   => $record['service_type'],
    'shipment_type'  => $record['type'],
    'waybill_number' => $record['waybill_number'],
    'order_number'   => $record['reference'],
    'order_items'    => $items,
    'pickup_date'    => $pickup['date'],
    'ready_time'     => $pickup['ready_time'],
  ), (array) $record['sender'], (array) $record['receiver']);

  $result = wc_postnet_delivery_api_post(POSTNET_API_COLLECTION_PATH, $data, $options);
  $record['attempted_at'] = current_time('mysql');
  // The courier keeps the original slot when it reports the collection as
  // already booked, so only a fresh booking takes the requested date.
  $already_booked = $result['ok'] && !empty($result['body']->already_booked);
  if ($result['ok'] && !$already_booked) {
    $record['pickup_date'] = $pickup['date'];
    $record['ready_time'] = $pickup['ready_time'];
  }

  if (!$result['ok']) {
    // A refusal never cancels a collection the courier already holds.
    if (empty($record['collection_reference'])) {
      $record['status'] = 'collection_failed';
      $record['collection_error'] = $result['error'];
    }
    wc_postnet_delivery_put_shipment($order, $record);
    /* translators: 1: reference, 2: error */
    $order->add_order_note(sprintf(__('Collection for %1$s could not be rebooked: %2$s', 'delivery-options-postnet-woocommerce'), $record['reference'], $result['error']));
    return new WP_Error('api', $result['error']);
  }

  $record['status'] = 'booked';
  $record['collection_error'] = '';
  $record['collection_reference'] = isset($result['body']->collection_reference) ? sanitize_text_field($result['body']->collection_reference) : '';
  wc_postnet_delivery_put_shipment($order, $record);
  if ($already_booked) {
    $order->add_order_note(sprintf(
      /* translators: 1: reference, 2: collection reference */
      __('The courier reports the collection for %1$s was already booked, reference %2$s. The original collection slot stands; contact the courier to change it.', 'delivery-options-postnet-woocommerce'),
      $record['reference'], $record['collection_reference']
    ));
  } else {
    $order->add_order_note(sprintf(
      /* translators: 1: reference, 2: collection reference, 3: date, 4: time */
      __('Collection for %1$s booked, reference %2$s, pickup %3$s from %4$s.', 'delivery-options-postnet-woocommerce'),
      $record['reference'], $record['collection_reference'], $record['pickup_date'], $record['ready_time']
    ));
  }

  if ($record['type'] === POSTNET_SHIPMENT_TYPE_RETURN) {
    wc_postnet_delivery_fire_shipment_email($order, $record['id'], 'wc_postnet_delivery_return_booked');
  }

  return $record;
}
