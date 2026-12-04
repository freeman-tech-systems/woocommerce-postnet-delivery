<?php
/**
 * Pure rate-calculation helpers for PostNet delivery.
 * No WordPress/WooCommerce dependencies — safe to unit test in isolation.
 */
if (!defined('ABSPATH') && php_sapi_name() !== 'cli') {
  // Allow direct CLI inclusion for tests; block web access outside WP.
  exit;
}

/**
 * Volumetric weight in kg from centimetre dimensions.
 * Returns 0.0 if any dimension <= 0 or divisor <= 0.
 */
function wc_postnet_delivery_calc_volumetric_weight($length_cm, $width_cm, $height_cm, $divisor) {
  $length_cm = (float) $length_cm;
  $width_cm  = (float) $width_cm;
  $height_cm = (float) $height_cm;
  $divisor   = (float) $divisor;
  if ($length_cm <= 0 || $width_cm <= 0 || $height_cm <= 0 || $divisor <= 0) {
    return 0.0;
  }
  return ($length_cm * $width_cm * $height_cm) / $divisor;
}

/**
 * Total chargeable weight (kg) for a shipment.
 *
 * @param array $items each ['actual' => float, 'volumetric' => float, 'qty' => int]
 * @return float Per item: max(actual, volumetric) * qty, summed across items.
 */
function wc_postnet_delivery_calc_chargeable_weight(array $items) {
  $total = 0.0;
  foreach ($items as $item) {
    $actual     = isset($item['actual']) ? (float) $item['actual'] : 0.0;
    $volumetric = isset($item['volumetric']) ? (float) $item['volumetric'] : 0.0;
    $qty        = isset($item['qty']) ? (int) $item['qty'] : 0;
    $total += max($actual, $volumetric) * $qty;
  }
  return $total;
}

/**
 * Tiered rate. Base covers up to included_kg; each kg above (rounded UP) costs per_kg.
 */
function wc_postnet_delivery_calc_tiered_rate($weight_kg, $base, $included_kg, $per_kg) {
  $weight_kg   = (float) $weight_kg;
  $base        = (float) $base;
  $included_kg = (float) $included_kg;
  $per_kg      = (float) $per_kg;
  $over = $weight_kg - $included_kg;
  if ($over <= 0) {
    return $base;
  }
  $extra_units = (int) ceil($over);
  return $base + ($extra_units * $per_kg);
}

/**
 * Whether an order subtotal reaches a service's free-delivery threshold.
 * A threshold of blank, 0 or less means the service is never free.
 */
function wc_postnet_delivery_calc_is_free($subtotal, $threshold) {
  $threshold = (float) $threshold;
  return $threshold > 0 && (float) $subtotal >= $threshold;
}

/**
 * Free-delivery threshold per service.
 *
 * Once per-service thresholds have been saved they are used as they are. Before
 * that (a store upgrading from the single Order Amount Threshold), the old
 * threshold carries over to the two Express services only: the old setting gave
 * free Express door delivery and nothing else, so the merchant's cost stays the same.
 *
 * @param array      $service_keys Service keys, e.g. array_keys(wc_postnet_delivery_service_types()).
 * @param array|null $stored       The saved free_thresholds, or null if never saved.
 * @param mixed      $legacy       The old order_amount_threshold value.
 * @return array Service key => float threshold, or '' when the service is never free.
 */
function wc_postnet_delivery_calc_free_thresholds(array $service_keys, $stored, $legacy) {
  $thresholds = array();
  if (is_array($stored)) {
    foreach ($service_keys as $service) {
      $value = isset($stored[$service]) ? (float) $stored[$service] : 0.0;
      $thresholds[$service] = $value > 0 ? $value : '';
    }
    return $thresholds;
  }
  $legacy = (float) $legacy;
  foreach ($service_keys as $service) {
    $is_express = in_array($service, array('main_centre_express', 'regional_centre_express'), true);
    $thresholds[$service] = ($legacy > 0 && $is_express) ? $legacy : '';
  }
  return $thresholds;
}
