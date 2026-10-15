<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Reverse logistics UI: the "PostNet Returns & Replacements" panel on the
 * admin order screen, its AJAX handlers, and the customer-facing summary on
 * order pages and emails.
 */

/* -------------------------------------------------------------------------
 * Assets
 * ---------------------------------------------------------------------- */

/**
 * Script, style and strings for the order screen. Idempotent, so both the
 * enqueue hook and the panel itself can call it.
 */
function wc_postnet_delivery_enqueue_admin_order_assets() {
  static $done = false;
  if ($done) {
    return;
  }
  $done = true;

  $base = plugin_dir_url(dirname(__FILE__));
  wp_enqueue_style('wc-postnet-delivery-admin-css', $base . 'css/wc-postnet-delivery-admin.css', array(), POSTNET_PLUGIN_VERSION);
  wp_enqueue_script('wc-postnet-delivery-admin-order-js', $base . 'js/wc-postnet-delivery-admin-order.js', array('jquery'), POSTNET_PLUGIN_VERSION, true);
  wp_localize_script('wc-postnet-delivery-admin-order-js', 'wc_postnet_delivery_order_params', array(
    'ajax_url'    => admin_url('admin-ajax.php'),
    'nonce'       => wp_create_nonce('wc_postnet_delivery_order_nonce'),
    'error_label' => __('Error:', 'delivery-options-postnet-woocommerce'),
    'ajax_error'  => __('An error occurred while processing your request.', 'delivery-options-postnet-woocommerce'),
    'i18n'        => array(
      'confirm_return'      => __('Book a courier collection from the customer now?', 'delivery-options-postnet-woocommerce'),
      'confirm_replacement' => __('Create a replacement waybill with PostNet now?', 'delivery-options-postnet-woocommerce'),
      'confirm_rebook'      => __('Book the collection for this date?', 'delivery-options-postnet-woocommerce'),
      'copied'              => __('Copied', 'delivery-options-postnet-woocommerce'),
      'copy_failed'         => __('Could not copy. Select the link and copy it manually.', 'delivery-options-postnet-woocommerce'),
      'quoting'             => __('Calculating…', 'delivery-options-postnet-woocommerce'),
      'reloading'           => __('Done. Reloading the order…', 'delivery-options-postnet-woocommerce'),
    ),
  ));
}

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

/**
 * Whether the order's shipping line is one of the PostNet methods.
 */
function wc_postnet_delivery_order_uses_postnet($order) {
  $shipping_items = $order->get_items('shipping');
  if (empty($shipping_items)) {
    return false;
  }
  $shipping_item = reset($shipping_items);
  $internal = wc_postnet_delivery_get_postnet_internal_id_for_rate($shipping_item->get_method_id() . ':' . $shipping_item->get_instance_id());
  return in_array($internal, array(POSTNET_METHOD_ID_FREE, POSTNET_METHOD_ID_STORE, POSTNET_METHOD_ID_EXPRESS, POSTNET_METHOD_ID_ECONOMY), true);
}

function wc_postnet_delivery_shipment_type_label($type) {
  return $type === POSTNET_SHIPMENT_TYPE_RETURN
    ? __('Return', 'delivery-options-postnet-woocommerce')
    : __('Replacement', 'delivery-options-postnet-woocommerce');
}

function wc_postnet_delivery_shipment_status_badge(array $shipment) {
  switch ($shipment['status']) {
    case 'booked':
      return '<span class="postnet-badge postnet-badge-booked">' . esc_html__('Booked', 'delivery-options-postnet-woocommerce') . '</span>';
    case 'collection_failed':
      return '<span class="postnet-badge postnet-badge-failed">' . esc_html__('Collection failed', 'delivery-options-postnet-woocommerce') . '</span>';
    default:
      return '<span class="postnet-badge">' . esc_html($shipment['status']) . '</span>';
  }
}

function wc_postnet_delivery_service_label($service_type) {
  $types = wc_postnet_delivery_service_types();
  return isset($types[$service_type]) ? $types[$service_type] : $service_type;
}

function wc_postnet_delivery_format_pickup(array $shipment) {
  if (empty($shipment['pickup_date'])) {
    return '';
  }
  $text = date_i18n(get_option('date_format'), strtotime($shipment['pickup_date']));
  if (!empty($shipment['ready_time'])) {
    /* translators: 1: date, 2: time */
    $text = sprintf(__('%1$s from %2$s', 'delivery-options-postnet-woocommerce'), $text, $shipment['ready_time']);
  }
  return $text;
}

/**
 * The items table shared by both forms.
 */
function wc_postnet_delivery_render_items_picker(array $lines) {
  echo '<table class="postnet-items widefat striped">';
  echo '<thead><tr><th class="check-column"></th><th>' . esc_html__('Item', 'delivery-options-postnet-woocommerce') . '</th><th>' . esc_html__('Quantity', 'delivery-options-postnet-woocommerce') . '</th></tr></thead><tbody>';
  foreach ($lines as $line) {
    $id = (int) $line['item_id'];
    echo '<tr>';
    echo '<td><input type="checkbox" name="pn_items[' . $id . '][include]" value="1" checked class="postnet-item-include" /></td>';
    echo '<td>' . esc_html($line['name']) . '</td>';
    echo '<td><input type="number" name="pn_items[' . $id . '][qty]" min="0" max="' . esc_attr($line['qty']) . '" step="1" value="' . esc_attr($line['qty']) . '" class="postnet-item-qty" /> <small>' . sprintf(esc_html__('of %d', 'delivery-options-postnet-woocommerce'), (int) $line['qty']) . '</small></td>';
    echo '</tr>';
  }
  echo '</tbody></table>';
}

function wc_postnet_delivery_render_reason_fields($default_payer_note) {
  $reasons = wc_postnet_delivery_return_reasons();
  $labels = wc_postnet_delivery_return_reason_labels();
  echo '<div class="postnet-cols">';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Reason', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<select name="pn_reason" class="postnet-reason">';
  foreach ($reasons as $key => $payer) {
    echo '<option value="' . esc_attr($key) . '" data-payer="' . esc_attr($payer) . '">' . esc_html($labels[$key]) . '</option>';
  }
  echo '</select>';
  echo '<p class="description">' . esc_html($default_payer_note) . '</p></div>';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Note (optional)', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<input type="text" name="pn_reason_note" maxlength="200" /></div>';
  echo '</div>';
}

function wc_postnet_delivery_render_charge_fields($cost_label, $default_cost, $currency_symbol) {
  echo '<div class="postnet-cols">';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Who pays', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<label><input type="radio" name="pn_payer" value="seller" class="postnet-payer" checked /> ' . esc_html__('We do (no charge to the customer)', 'delivery-options-postnet-woocommerce') . '</label><br />';
  echo '<label><input type="radio" name="pn_payer" value="customer" class="postnet-payer" /> ' . esc_html__('The customer, via a payment link', 'delivery-options-postnet-woocommerce') . '</label></div>';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html($cost_label) . ' (' . esc_html($currency_symbol) . ', ' . esc_html__('excl. tax', 'delivery-options-postnet-woocommerce') . ')</label>';
  echo '<input type="number" name="pn_cost" min="0" step="0.01" value="' . esc_attr($default_cost) . '" class="postnet-cost" disabled /> <span class="postnet-quote-status"></span>';
  echo '<p class="description postnet-cost-description"></p></div>';
  echo '</div>';
}

function wc_postnet_delivery_render_pickup_fields() {
  $default = wc_postnet_delivery_default_pickup(current_time('timestamp'));
  echo '<div class="postnet-cols">';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Collection date', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<input type="date" name="pn_pickup_date" value="' . esc_attr($default['date']) . '" min="' . esc_attr(current_time('Y-m-d')) . '" /></div>';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Ready from', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<input type="time" name="pn_ready_time" value="' . esc_attr($default['ready_time']) . '" max="16:59" />';
  echo '<p class="description">' . esc_html__('The courier collects until 17:00.', 'delivery-options-postnet-woocommerce') . '</p></div>';
  echo '</div>';
}

/* -------------------------------------------------------------------------
 * Admin panel
 * ---------------------------------------------------------------------- */

/**
 * Notice on a payment order pointing back to the order it belongs to.
 */
function wc_postnet_delivery_render_payment_order_notice($order) {
  $parent = wc_get_order((int) $order->get_meta(POSTNET_PAYMENT_PARENT_META, true));
  $shipment_id = (string) $order->get_meta(POSTNET_PAYMENT_SHIPMENT_META, true);
  $shipment = $parent ? wc_postnet_delivery_get_shipment($parent, $shipment_id) : null;
  echo '<div class="postnet-payment-notice"><strong>' . esc_html__('PostNet payment request', 'delivery-options-postnet-woocommerce') . '</strong><br />';
  if ($parent) {
    printf(
      /* translators: 1: link to parent order, 2: shipment reference */
      esc_html__('This order collects payment for %2$s on order %1$s. It is settled by the customer through the pay-for-order link and needs no shipping of its own.', 'delivery-options-postnet-woocommerce'),
      '<a href="' . esc_url($parent->get_edit_order_url()) . '">#' . esc_html($parent->get_order_number()) . '</a>',
      esc_html($shipment ? $shipment['reference'] : $shipment_id)
    );
  } else {
    esc_html_e('This order collects payment for a PostNet return or replacement, but its parent order could not be found.', 'delivery-options-postnet-woocommerce');
  }
  echo '</div>';
}

function wc_postnet_delivery_render_shipments_panel($order) {
  if (!($order instanceof WC_Order)) {
    return;
  }
  if ((int) $order->get_meta(POSTNET_PAYMENT_PARENT_META, true) > 0) {
    wc_postnet_delivery_render_payment_order_notice($order);
    return;
  }
  if (!wc_postnet_delivery_order_uses_postnet($order)) {
    return;
  }

  wc_postnet_delivery_enqueue_admin_order_assets();

  $options = get_option('wc_postnet_delivery_options');
  $shipments = wc_postnet_delivery_get_shipments($order);
  $lines = wc_postnet_delivery_shippable_order_lines($order);
  $currency_symbol = get_woocommerce_currency_symbol($order->get_currency());
  $multi_site = !empty($options['multi_site_mode']);

  echo '<div class="postnet-shipments" id="postnet-shipments" data-order-id="' . esc_attr($order->get_id()) . '">';
  echo '<h3>' . esc_html__('PostNet Returns & Replacements', 'delivery-options-postnet-woocommerce') . '</h3>';

  if (empty($shipments)) {
    echo '<p>' . esc_html__('No returns or replacements yet.', 'delivery-options-postnet-woocommerce') . '</p>';
  } else {
    wc_postnet_delivery_render_shipments_table($order, $shipments);
  }

  if (empty($lines)) {
    echo '<p class="description">' . esc_html__('This order has no items PostNet can carry, so nothing can be returned or replaced through PostNet.', 'delivery-options-postnet-woocommerce') . '</p>';
    echo '</div>';
    return;
  }

  echo '<div class="postnet-actions">';
  echo '<button type="button" class="button postnet-rl-toggle" data-target="postnet-return-form">' . esc_html__('Book return collection', 'delivery-options-postnet-woocommerce') . '</button>';
  echo '<button type="button" class="button postnet-rl-toggle" data-target="postnet-replacement-form">' . esc_html__('Send replacement', 'delivery-options-postnet-woocommerce') . '</button>';
  echo '<span class="spinner postnet-rl-spinner"></span>';
  echo '</div>';
  echo '<div class="postnet-rl-message"></div>';

  wc_postnet_delivery_render_return_form($order, $options, $lines, $currency_symbol);
  wc_postnet_delivery_render_replacement_form($order, $options, $lines, $currency_symbol, $multi_site);

  echo '</div>';
}

function wc_postnet_delivery_render_shipments_table($order, array $shipments) {
  echo '<table class="widefat striped postnet-shipments-table"><thead><tr>';
  echo '<th>' . esc_html__('Shipment', 'delivery-options-postnet-woocommerce') . '</th>';
  echo '<th>' . esc_html__('Waybill', 'delivery-options-postnet-woocommerce') . '</th>';
  echo '<th>' . esc_html__('Collection', 'delivery-options-postnet-woocommerce') . '</th>';
  echo '<th>' . esc_html__('Charge to customer', 'delivery-options-postnet-woocommerce') . '</th>';
  echo '<th>' . esc_html__('Items', 'delivery-options-postnet-woocommerce') . '</th>';
  echo '</tr></thead><tbody>';

  $reason_labels = wc_postnet_delivery_return_reason_labels();

  foreach (array_reverse($shipments) as $shipment) {
    $is_return = $shipment['type'] === POSTNET_SHIPMENT_TYPE_RETURN;
    echo '<tr data-shipment-id="' . esc_attr($shipment['id']) . '">';

    // Shipment
    echo '<td><strong>' . esc_html(wc_postnet_delivery_shipment_type_label($shipment['type'])) . '</strong> ' . wc_postnet_delivery_shipment_status_badge($shipment);
    echo '<small>' . esc_html($shipment['reference']) . '</small>';
    if (!empty($shipment['created_at'])) {
      $user = !empty($shipment['created_by']) ? get_userdata((int) $shipment['created_by']) : null;
      echo '<small>' . esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($shipment['created_at']))) . ($user ? ', ' . esc_html($user->display_name) : '') . '</small>';
    }
    if (!empty($shipment['reason']) && isset($reason_labels[$shipment['reason']])) {
      echo '<small>' . esc_html($reason_labels[$shipment['reason']]) . (!empty($shipment['reason_note']) ? ': ' . esc_html($shipment['reason_note']) : '') . '</small>';
    }
    echo '<small>' . esc_html(wc_postnet_delivery_service_label($shipment['service_type']));
    if (!empty($shipment['destination_label'])) {
      echo ' &rarr; ' . esc_html($shipment['destination_label']);
    }
    echo '</small></td>';

    // Waybill
    echo '<td>';
    if (!empty($shipment['waybill_number'])) {
      echo esc_html($shipment['waybill_number']);
      $links = array();
      if (!empty($shipment['label_print'])) {
        $links[] = '<a href="' . esc_url($shipment['label_print']) . '" target="_blank">' . esc_html__('Label', 'delivery-options-postnet-woocommerce') . '</a>';
      }
      if (!empty($shipment['tracking_url'])) {
        $links[] = '<a href="' . esc_url($shipment['tracking_url']) . '" target="_blank">' . esc_html__('Track', 'delivery-options-postnet-woocommerce') . '</a>';
      }
      if ($links) {
        echo '<small>' . implode(' | ', $links) . '</small>';
      }
    } else {
      echo '&mdash;';
    }
    echo '</td>';

    // Collection
    echo '<td>';
    $has_collection = $is_return || !empty($shipment['sender']);
    if (!$has_collection) {
      echo '&mdash;';
    } else {
      if (!empty($shipment['collection_reference'])) {
        echo esc_html($shipment['collection_reference']);
      }
      $pickup = wc_postnet_delivery_format_pickup($shipment);
      if ($pickup) {
        echo '<small>' . esc_html($pickup) . '</small>';
      }
      if (!empty($shipment['collection_error'])) {
        echo '<small style="color:#b32d2e;">' . esc_html($shipment['collection_error']) . '</small>';
      }
      // The courier refuses a second collection on a waybill it has already
      // accepted, so rebooking is only offered while none exists.
      if (!empty($shipment['waybill_number']) && !empty($shipment['sender']) && $shipment['status'] === 'collection_failed') {
        $default = wc_postnet_delivery_default_pickup(current_time('timestamp'));
        echo '<button type="button" class="button button-small postnet-rebook-toggle">' . esc_html__('Rebook collection', 'delivery-options-postnet-woocommerce') . '</button>';
        echo '<div class="postnet-inline-form" style="display:none;">';
        echo '<input type="date" class="postnet-rebook-date" value="' . esc_attr($default['date']) . '" min="' . esc_attr(current_time('Y-m-d')) . '" />';
        echo '<input type="time" class="postnet-rebook-time" value="' . esc_attr($default['ready_time']) . '" max="16:59" />';
        echo '<button type="button" class="button button-small button-primary postnet-rebook-submit">' . esc_html__('Book', 'delivery-options-postnet-woocommerce') . '</button>';
        echo '</div>';
      }
    }
    echo '</td>';

    // Charge
    echo '<td>';
    if ($shipment['payer'] !== 'customer' || (float) $shipment['cost'] <= 0) {
      echo esc_html__('None (we pay)', 'delivery-options-postnet-woocommerce');
    } else {
      $payment = wc_postnet_delivery_shipment_payment_state($shipment);
      echo wp_kses_post(wc_price($shipment['cost'], array('currency' => $order->get_currency()))) . ' <small>' . esc_html__('excl. tax', 'delivery-options-postnet-woocommerce') . '</small>';
      $badge_class = $payment['status'] === 'paid' ? 'postnet-badge-paid' : ($payment['status'] === 'pending' ? 'postnet-badge-pending' : ($payment['status'] === 'cancelled' ? 'postnet-badge-failed' : ''));
      echo '<span class="postnet-badge ' . esc_attr($badge_class) . '">' . esc_html($payment['label']) . '</span>';
      if ($payment['order']) {
        echo '<small><a href="' . esc_url($payment['order']->get_edit_order_url()) . '">' . sprintf(esc_html__('Payment order #%s', 'delivery-options-postnet-woocommerce'), esc_html($payment['order']->get_order_number())) . '</a></small>';
      }
      if ($payment['status'] === 'pending' && $payment['url']) {
        echo '<input type="text" class="postnet-pay-link" readonly value="' . esc_attr($payment['url']) . '" />';
        echo '<div class="postnet-inline-form">';
        echo '<button type="button" class="button button-small postnet-copy-link">' . esc_html__('Copy link', 'delivery-options-postnet-woocommerce') . '</button> ';
        echo '<button type="button" class="button button-small postnet-email-link">' . esc_html__('Email link to customer', 'delivery-options-postnet-woocommerce') . '</button>';
        echo '</div>';
      }
    }
    echo '</td>';

    // Items
    echo '<td>';
    foreach ((array) $shipment['items'] as $item) {
      echo esc_html($item['name']) . ' &times; ' . (int) $item['qty'] . '<br />';
    }
    if (!empty($shipment['number_of_boxes']) && (int) $shipment['number_of_boxes'] > 1) {
      echo '<small>' . sprintf(esc_html__('%d boxes', 'delivery-options-postnet-woocommerce'), (int) $shipment['number_of_boxes']) . '</small>';
    }
    echo '</td>';

    echo '</tr>';
  }
  echo '</tbody></table>';
}

function wc_postnet_delivery_render_return_form($order, $options, array $lines, $currency_symbol) {
  $destinations = wc_postnet_delivery_return_destinations($order, $options);
  $default_destination = wc_postnet_delivery_default_return_destination($order, $options, $destinations);
  $return_address = wc_postnet_delivery_get_return_address($options);
  $customer = wc_postnet_delivery_order_customer_address($order);

  echo '<div class="postnet-rl-form" id="postnet-return-form" data-action="wc_postnet_book_return" style="display:none;">';
  echo '<h4>' . esc_html__('Book a return collection', 'delivery-options-postnet-woocommerce') . '</h4>';

  if (!$return_address && !wc_postnet_delivery_return_receiver_contact($order, $options)) {
    echo '<div class="notice notice-warning inline"><p>' . sprintf(
      /* translators: %s: link to settings */
      esc_html__('Fill in the Return Address on the %s page before booking a return. The courier needs a contact person and number at the receiving end.', 'delivery-options-postnet-woocommerce'),
      '<a href="' . esc_url(menu_page_url('wc_postnet_delivery', false)) . '">' . esc_html__('PostNet Delivery settings', 'delivery-options-postnet-woocommerce') . '</a>'
    ) . '</p></div>';
  }

  echo '<p class="description">' . sprintf(
    /* translators: %s: customer address */
    esc_html__('The courier will collect from the customer at: %s', 'delivery-options-postnet-woocommerce'),
    '<strong>' . esc_html(wc_postnet_delivery_format_generic_address($customer)) . ($customer['contact_number'] ? ', ' . esc_html($customer['contact_number']) : '') . '</strong>'
  ) . '</p>';

  wc_postnet_delivery_render_items_picker($lines);

  echo '<div class="postnet-cols">';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Return to', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<select name="pn_destination" class="postnet-destination">';
  foreach ($destinations as $key => $destination) {
    echo '<option value="' . esc_attr($key) . '" ' . selected($key, $default_destination, false) . '>' . esc_html($destination['label']) . '</option>';
  }
  echo '</select>';
  if (count($destinations) === 1) {
    echo '<p class="description">' . esc_html__('Add a Return Address in settings to allow returns to your own address.', 'delivery-options-postnet-woocommerce') . '</p>';
  }
  echo '</div>';
  echo '<div class="postnet-field postnet-service-level-field" style="' . ($default_destination === 'store' ? 'display:none;' : '') . '"><label class="postnet-field-label">' . esc_html__('Door delivery speed', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<select name="pn_service_level"><option value="economy">' . esc_html__('Economy', 'delivery-options-postnet-woocommerce') . '</option><option value="express">' . esc_html__('Express', 'delivery-options-postnet-woocommerce') . '</option></select></div>';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Number of boxes', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<input type="number" name="pn_number_of_boxes" min="1" step="1" value="1" /></div>';
  echo '</div>';

  wc_postnet_delivery_render_pickup_fields();
  wc_postnet_delivery_render_reason_fields(__('Faulty or incorrect items default to us paying; a change of mind defaults to the customer. You can override below.', 'delivery-options-postnet-woocommerce'));
  wc_postnet_delivery_render_charge_fields(
    __('Collection cost', 'delivery-options-postnet-woocommerce'),
    isset($options['return_collection_cost']) && $options['return_collection_cost'] !== '' ? $options['return_collection_cost'] : '0',
    $currency_symbol
  );

  echo '<p><button type="button" class="button button-primary postnet-rl-submit">' . esc_html__('Book collection', 'delivery-options-postnet-woocommerce') . '</button> ';
  echo '<button type="button" class="button postnet-rl-cancel">' . esc_html__('Cancel', 'delivery-options-postnet-woocommerce') . '</button></p>';
  echo '</div>';
}

function wc_postnet_delivery_render_replacement_form($order, $options, array $lines, $currency_symbol, $multi_site) {
  $services = wc_postnet_delivery_replacement_services($order, $options);
  $default_service = wc_postnet_delivery_order_service_key($order);
  if (!isset($services[$default_service])) {
    $keys = array_keys($services);
    $default_service = $keys ? $keys[0] : '';
  }
  $customer = wc_postnet_delivery_order_customer_address($order);

  echo '<div class="postnet-rl-form" id="postnet-replacement-form" data-action="wc_postnet_send_replacement" style="display:none;">';
  echo '<h4>' . esc_html__('Send a replacement', 'delivery-options-postnet-woocommerce') . '</h4>';

  if (empty($services)) {
    echo '<div class="notice notice-warning inline"><p>' . esc_html__('No PostNet service is enabled on the settings page, so a replacement cannot be sent.', 'delivery-options-postnet-woocommerce') . '</p></div>';
  }

  echo '<p class="description">' . sprintf(
    /* translators: %s: customer address */
    esc_html__('Delivering to: %s', 'delivery-options-postnet-woocommerce'),
    '<strong>' . esc_html(wc_postnet_delivery_format_generic_address($customer)) . '</strong>'
  ) . '</p>';

  wc_postnet_delivery_render_items_picker($lines);

  echo '<div class="postnet-cols">';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Service', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<select name="pn_service" class="postnet-service">';
  foreach ($services as $key => $label) {
    $suffix = '';
    if ($key === 'store') {
      $store = wc_postnet_delivery_get_order_destination_store($order);
      $suffix = $store ? ' (' . $store['name'] . ')' : '';
    }
    echo '<option value="' . esc_attr($key) . '" ' . selected($key, $default_service, false) . '>' . esc_html($label . $suffix) . '</option>';
  }
  echo '</select></div>';
  echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Number of boxes', 'delivery-options-postnet-woocommerce') . '</label>';
  echo '<input type="number" name="pn_number_of_boxes" min="1" step="1" value="1" /></div>';
  echo '</div>';

  if ($multi_site) {
    $addresses = isset($options['collection_addresses']) ? $options['collection_addresses'] : array();
    $selected = get_post_meta($order->get_id(), '_collection_address_index', true);
    echo '<div class="postnet-field"><label class="postnet-field-label">' . esc_html__('Send from (collection address)', 'delivery-options-postnet-woocommerce') . '</label>';
    echo '<select name="pn_collection_address_index">';
    foreach ($addresses as $index => $address) {
      echo '<option value="' . esc_attr($index) . '" ' . selected((string) $index, (string) $selected, false) . '>' . esc_html(wc_postnet_delivery_settings_address_label($address)) . '</option>';
    }
    echo '</select></div>';
    wc_postnet_delivery_render_pickup_fields();
  }

  wc_postnet_delivery_render_reason_fields(__('Faulty or incorrect items default to us paying for the delivery; a change of mind defaults to the customer.', 'delivery-options-postnet-woocommerce'));
  wc_postnet_delivery_render_charge_fields(__('Delivery cost', 'delivery-options-postnet-woocommerce'), '', $currency_symbol);

  echo '<p><button type="button" class="button button-primary postnet-rl-submit"' . (empty($services) ? ' disabled' : '') . '>' . esc_html__('Create replacement waybill', 'delivery-options-postnet-woocommerce') . '</button> ';
  echo '<button type="button" class="button postnet-rl-cancel">' . esc_html__('Cancel', 'delivery-options-postnet-woocommerce') . '</button></p>';
  echo '</div>';
}
add_action('woocommerce_admin_order_data_after_shipping_address', 'wc_postnet_delivery_render_shipments_panel', 30, 1);

/* -------------------------------------------------------------------------
 * AJAX
 * ---------------------------------------------------------------------- */

/**
 * Shared preamble: nonce, capability, order. Sends the error and exits on failure.
 *
 * @return WC_Order
 */
function wc_postnet_delivery_rl_ajax_order() {
  check_ajax_referer('wc_postnet_delivery_order_nonce', 'nonce');
  if (!current_user_can('edit_shop_orders')) {
    wp_send_json_error(array('message' => __('You do not have permission to perform this action.', 'delivery-options-postnet-woocommerce')));
  }
  $order = wc_get_order(isset($_POST['order_id']) ? intval($_POST['order_id']) : 0);
  if (!$order) {
    wp_send_json_error(array('message' => __('Order not found.', 'delivery-options-postnet-woocommerce')));
  }
  return $order;
}

/**
 * The panel's fields, posted with a pn_ prefix so they never collide with the
 * order form they sit inside, as plain keys.
 */
function wc_postnet_delivery_rl_form_input() {
  $input = array();
  foreach ($_POST as $key => $value) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the caller
    if (strpos($key, 'pn_') === 0) {
      $input[substr($key, 3)] = wp_unslash($value);
    }
  }
  return $input;
}

function wc_postnet_delivery_rl_respond($result, $success_message) {
  if (is_wp_error($result)) {
    wp_send_json_error(array('message' => $result->get_error_message()));
  }
  wp_send_json_success(array('message' => $success_message, 'reload' => true));
}

function wc_postnet_delivery_ajax_book_return() {
  $order = wc_postnet_delivery_rl_ajax_order();
  $record = wc_postnet_delivery_book_return($order, wc_postnet_delivery_rl_form_input());
  $message = is_wp_error($record) ? '' : sprintf(
    /* translators: 1: reference, 2: waybill number */
    __('Return %1$s booked, waybill %2$s.', 'delivery-options-postnet-woocommerce'), $record['reference'], $record['waybill_number']
  );
  if (!is_wp_error($record) && $record['status'] === 'collection_failed') {
    $message .= ' ' . __('The collection itself failed; use "Rebook collection" in the table.', 'delivery-options-postnet-woocommerce');
  }
  wc_postnet_delivery_rl_respond($record, $message);
}
add_action('wp_ajax_wc_postnet_book_return', 'wc_postnet_delivery_ajax_book_return');

function wc_postnet_delivery_ajax_send_replacement() {
  $order = wc_postnet_delivery_rl_ajax_order();
  $record = wc_postnet_delivery_send_replacement($order, wc_postnet_delivery_rl_form_input());
  $message = is_wp_error($record) ? '' : sprintf(
    /* translators: 1: reference, 2: waybill number */
    __('Replacement %1$s created, waybill %2$s.', 'delivery-options-postnet-woocommerce'), $record['reference'], $record['waybill_number']
  );
  wc_postnet_delivery_rl_respond($record, $message);
}
add_action('wp_ajax_wc_postnet_send_replacement', 'wc_postnet_delivery_ajax_send_replacement');

function wc_postnet_delivery_ajax_rebook_collection() {
  $order = wc_postnet_delivery_rl_ajax_order();
  $record = wc_postnet_delivery_rebook_collection(
    $order,
    isset($_POST['shipment_id']) ? sanitize_text_field(wp_unslash($_POST['shipment_id'])) : '',
    isset($_POST['pickup_date']) ? sanitize_text_field(wp_unslash($_POST['pickup_date'])) : '',
    isset($_POST['ready_time']) ? sanitize_text_field(wp_unslash($_POST['ready_time'])) : ''
  );
  $message = is_wp_error($record) ? '' : sprintf(
    /* translators: %s: collection reference */
    __('Collection booked, reference %s.', 'delivery-options-postnet-woocommerce'), $record['collection_reference']
  );
  wc_postnet_delivery_rl_respond($record, $message);
}
add_action('wp_ajax_wc_postnet_rebook_collection', 'wc_postnet_delivery_ajax_rebook_collection');

function wc_postnet_delivery_ajax_email_payment_link() {
  $order = wc_postnet_delivery_rl_ajax_order();
  $shipment = wc_postnet_delivery_get_shipment($order, isset($_POST['shipment_id']) ? sanitize_text_field(wp_unslash($_POST['shipment_id'])) : '');
  $child = $shipment && !empty($shipment['payment_order_id']) ? wc_get_order((int) $shipment['payment_order_id']) : null;
  if (!$child) {
    wp_send_json_error(array('message' => __('There is no payment order for this shipment.', 'delivery-options-postnet-woocommerce')));
  }
  if (!wc_postnet_delivery_email_payment_link($child)) {
    wp_send_json_error(array('message' => __('WooCommerce\'s customer invoice email is not available.', 'delivery-options-postnet-woocommerce')));
  }
  wp_send_json_success(array(
    /* translators: %s: email address */
    'message' => sprintf(__('Payment link emailed to %s.', 'delivery-options-postnet-woocommerce'), $child->get_billing_email()),
    'reload'  => false,
  ));
}
add_action('wp_ajax_wc_postnet_email_payment_link', 'wc_postnet_delivery_ajax_email_payment_link');

function wc_postnet_delivery_ajax_quote_replacement() {
  $order = wc_postnet_delivery_rl_ajax_order();
  $input = wc_postnet_delivery_rl_form_input();
  $quote = wc_postnet_delivery_quote_replacement(
    $order,
    isset($input['service']) ? sanitize_text_field($input['service']) : '',
    wc_postnet_delivery_read_item_selection(isset($input['items']) ? $input['items'] : array())
  );
  if (is_wp_error($quote)) {
    wp_send_json_error(array('message' => $quote->get_error_message()));
  }
  wp_send_json_success(array('cost' => number_format((float) $quote, 2, '.', ''), 'formatted' => wp_strip_all_tags(wc_price($quote, array('currency' => $order->get_currency())))));
}
add_action('wp_ajax_wc_postnet_quote_replacement', 'wc_postnet_delivery_ajax_quote_replacement');

/* -------------------------------------------------------------------------
 * Customer-facing summary
 * ---------------------------------------------------------------------- */

/**
 * Returns and replacements on the order details block (My Account, order
 * received page) and under the order table in emails.
 *
 * @param WC_Order $order
 * @param bool     $sent_to_admin
 * @param bool     $plain_text
 * @param WC_Email $email
 */
function wc_postnet_delivery_render_shipments_summary($order, $sent_to_admin = false, $plain_text = false, $email = null) {
  if (!($order instanceof WC_Order)) {
    return;
  }
  $shipments = array_filter(wc_postnet_delivery_get_shipments($order), function($shipment) {
    return !empty($shipment['waybill_number']);
  });
  if (empty($shipments)) {
    return;
  }

  if ($plain_text) {
    echo "\n" . esc_html__('Returns and replacements', 'delivery-options-postnet-woocommerce') . "\n\n";
    foreach ($shipments as $shipment) {
      echo esc_html(wc_postnet_delivery_shipment_type_label($shipment['type'])) . ' ' . esc_html($shipment['reference']) . "\n";
      echo esc_html__('Waybill Number:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['waybill_number']) . "\n";
      if (!empty($shipment['tracking_url'])) {
        echo esc_html__('Tracking URL:', 'delivery-options-postnet-woocommerce') . ' ' . esc_url($shipment['tracking_url']) . "\n";
      }
      if (!empty($shipment['collection_reference'])) {
        echo esc_html__('Collection Reference:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['collection_reference']) . "\n";
      }
      $pickup = wc_postnet_delivery_format_pickup($shipment);
      if ($shipment['type'] === POSTNET_SHIPMENT_TYPE_RETURN && $pickup) {
        echo esc_html__('Collection:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($pickup) . "\n";
      }
      echo "\n";
    }
    return;
  }

  echo '<section class="postnet-order-shipments"><h2>' . esc_html__('Returns and replacements', 'delivery-options-postnet-woocommerce') . '</h2>';
  foreach ($shipments as $shipment) {
    echo '<p><strong>' . esc_html(wc_postnet_delivery_shipment_type_label($shipment['type'])) . ' ' . esc_html($shipment['reference']) . '</strong><br />';
    echo esc_html__('Waybill Number:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['waybill_number']);
    if (!empty($shipment['tracking_url'])) {
      echo ' &middot; <a href="' . esc_url($shipment['tracking_url']) . '" target="_blank">' . esc_html__('Track', 'delivery-options-postnet-woocommerce') . '</a>';
    }
    if (!empty($shipment['collection_reference'])) {
      echo '<br />' . esc_html__('Collection Reference:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['collection_reference']);
    }
    $pickup = wc_postnet_delivery_format_pickup($shipment);
    if ($shipment['type'] === POSTNET_SHIPMENT_TYPE_RETURN && $pickup) {
      echo '<br />' . esc_html__('Collection:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($pickup);
    }
    if (!empty($shipment['items'])) {
      $names = array();
      foreach ((array) $shipment['items'] as $item) {
        $names[] = $item['name'] . ' × ' . (int) $item['qty'];
      }
      echo '<br />' . esc_html(implode(', ', $names));
    }
    echo '</p>';
  }
  echo '</section>';
}
add_action('woocommerce_order_details_after_order_table', 'wc_postnet_delivery_render_shipments_summary', 11, 1);
add_action('woocommerce_email_after_order_table', 'wc_postnet_delivery_render_shipments_summary', 10, 4);
