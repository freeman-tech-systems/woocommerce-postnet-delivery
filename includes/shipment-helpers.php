<?php
/**
 * Pure helpers for PostNet returns and replacements (reverse logistics).
 * No WordPress/WooCommerce dependencies — safe to unit test in isolation.
 */
if (!defined('ABSPATH') && php_sapi_name() !== 'cli') {
  // Allow direct CLI inclusion for tests; block web access outside WP.
  exit;
}

const POSTNET_SHIPMENT_TYPE_RETURN = 'return';
const POSTNET_SHIPMENT_TYPE_REPLACEMENT = 'replacement';

/**
 * Reference sent to PostNet for a return or replacement, derived from the
 * order number so the store email, label and tracking stay recognisable.
 *
 * @param string $order_number
 * @param string $type  POSTNET_SHIPMENT_TYPE_RETURN | POSTNET_SHIPMENT_TYPE_REPLACEMENT
 * @param int    $index 1-based per-type counter
 * @return string e.g. "1042-RET1", "1042-REP2"
 */
function wc_postnet_delivery_shipment_reference($order_number, $type, $index) {
  $suffix = ($type === POSTNET_SHIPMENT_TYPE_RETURN) ? 'RET' : 'REP';
  return (string) $order_number . '-' . $suffix . max(1, (int) $index);
}

/**
 * Shipment record id, e.g. "ret-1" or "rep-2".
 */
function wc_postnet_delivery_shipment_id($type, $index) {
  $prefix = ($type === POSTNET_SHIPMENT_TYPE_RETURN) ? 'ret' : 'rep';
  return $prefix . '-' . max(1, (int) $index);
}

/**
 * Next 1-based index for a shipment type given the existing records.
 * Uses the highest existing index rather than a count so a deleted record
 * never causes a reused reference.
 *
 * @param array  $shipments existing records, each with 'type' and 'index'
 * @param string $type
 * @return int
 */
function wc_postnet_delivery_next_shipment_index(array $shipments, $type) {
  $max = 0;
  foreach ($shipments as $shipment) {
    if (isset($shipment['type'], $shipment['index']) && $shipment['type'] === $type) {
      $max = max($max, (int) $shipment['index']);
    }
  }
  return $max + 1;
}

/**
 * Fixed list of return reasons and who pays by default.
 * Labels are added in the WordPress layer so they can be translated.
 *
 * @return array reason key => 'seller' | 'customer'
 */
function wc_postnet_delivery_return_reasons() {
  return array(
    'faulty'         => 'seller',
    'incorrect_item' => 'seller',
    'changed_mind'   => 'customer',
    'other'          => 'customer',
  );
}

/**
 * Default payer for a reason; unknown reasons default to the customer so the
 * seller has to consciously waive the charge.
 */
function wc_postnet_delivery_reason_default_payer($reason) {
  $reasons = wc_postnet_delivery_return_reasons();
  return isset($reasons[$reason]) ? $reasons[$reason] : 'customer';
}

/**
 * The collection window PostNet applies when none is given: today from 14:00
 * if it is before 14:00, otherwise the next day from 11:00. Mirrored here so
 * the form can show the seller what will happen before they change it.
 *
 * @param int $now Unix timestamp in the site's timezone
 * @return array ['date' => 'Y-m-d', 'ready_time' => 'H:i']
 */
function wc_postnet_delivery_default_pickup($now) {
  $hour = (int) date('G', $now);
  if ($hour >= 14) {
    return array('date' => date('Y-m-d', $now + 86400), 'ready_time' => '11:00');
  }
  return array('date' => date('Y-m-d', $now), 'ready_time' => '14:00');
}

/**
 * Flatten the PostNet API's `errors` object into one readable line.
 *
 * The API answers HTTP 400 with {"errors": {field: message, "order_items[0]": {qty: message},
 * "Waybill Creation": message}}. Nested entries are joined with their path.
 *
 * @param mixed $errors decoded JSON (array or object), or a string
 * @param string $prefix internal, for recursion
 * @return string
 */
function wc_postnet_delivery_format_api_errors($errors, $prefix = '') {
  if (is_object($errors)) {
    $errors = get_object_vars($errors);
  }
  if (is_string($errors)) {
    return $prefix !== '' ? $prefix . ': ' . $errors : $errors;
  }
  if (!is_array($errors)) {
    return '';
  }
  $parts = array();
  foreach ($errors as $key => $value) {
    $path = $prefix !== '' ? $prefix . '.' . $key : (string) $key;
    if (is_array($value) || is_object($value)) {
      $nested = wc_postnet_delivery_format_api_errors($value, $path);
      if ($nested !== '') {
        $parts[] = $nested;
      }
    } else {
      $parts[] = $path . ': ' . (string) $value;
    }
  }
  return implode('; ', $parts);
}

/**
 * Share of a line amount that belongs to a selected quantity.
 *
 * @param float $amount   line total for the full quantity
 * @param int   $qty      full quantity
 * @param int   $selected quantity being returned or replaced
 * @return float rounded to cents
 */
function wc_postnet_delivery_prorate($amount, $qty, $selected) {
  $qty = (int) $qty;
  $selected = max(0, (int) $selected);
  if ($qty <= 0 || $selected <= 0) {
    return 0.0;
  }
  if ($selected >= $qty) {
    return round((float) $amount, 2);
  }
  return round((float) $amount * $selected / $qty, 2);
}

/**
 * South African province name for a WooCommerce state code. The courier's
 * collection booking wants the name, WooCommerce stores the code.
 *
 * @param string $code e.g. 'GP'
 * @return string the name, or the code unchanged when unknown
 */
function wc_postnet_delivery_za_province_name($code) {
  $map = array(
    'EC'  => 'Eastern Cape',
    'FS'  => 'Free State',
    'GP'  => 'Gauteng',
    'KZN' => 'KwaZulu-Natal',
    'LP'  => 'Limpopo',
    'MP'  => 'Mpumalanga',
    'NC'  => 'Northern Cape',
    'NW'  => 'North West',
    'WC'  => 'Western Cape',
  );
  $code = strtoupper(trim((string) $code));
  return isset($map[$code]) ? $map[$code] : (string) $code;
}

/**
 * Door-delivery service key for a service level and centre type.
 *
 * @param bool   $is_main destination postcode is a main centre
 * @param string $level   'express' | 'economy'
 * @return string API service_type key
 */
function wc_postnet_delivery_door_service_key($is_main, $level) {
  $level = ($level === 'express') ? 'express' : 'economy';
  return ($is_main ? 'main' : 'regional') . '_centre_' . $level;
}

/**
 * Receiver name and contact person for an outbound order waybill.
 * When the customer gave a company, the company is the receiver and the
 * person's full name is the contact; otherwise the person is the receiver
 * and the billing first name stays the contact, as before.
 *
 * @param string $company    shipping company
 * @param string $full_name  shipping first and last name
 * @param string $first_name billing first name
 * @return array array('name' => string, 'contact_person' => string)
 */
function wc_postnet_delivery_waybill_receiver_names($company, $full_name, $first_name) {
  $company = trim((string) $company);
  $full_name = trim((string) $full_name);
  $first_name = trim((string) $first_name);
  if ($company === '') {
    return array('name' => $full_name, 'contact_person' => $first_name);
  }
  return array('name' => $company, 'contact_person' => $full_name !== '' ? $full_name : $first_name);
}

/**
 * Delivery instructions for a door delivery waybill, taken from the
 * customer's order note ("special notes for delivery" at checkout) and
 * printed on the label for the driver. Collect at PostNet waybills get none:
 * a gate code or "leave with security" means nothing at a PostNet store.
 * The API cuts the text to its own length limit, so it is not cut here.
 *
 * @param string $customer_note the order's customer note
 * @param string $service_type  the API service_type for the waybill
 * @return string one line of plain text, or '' when there is nothing to send
 */
function wc_postnet_delivery_waybill_special_instructions($customer_note, $service_type) {
  if ($service_type === 'postnet_to_postnet') {
    return '';
  }
  $note = strip_tags((string) $customer_note);
  // null means invalid UTF-8: keep the text as it is rather than lose the note
  $collapsed = preg_replace('/\s+/u', ' ', $note);
  return trim($collapsed !== null ? $collapsed : $note);
}
