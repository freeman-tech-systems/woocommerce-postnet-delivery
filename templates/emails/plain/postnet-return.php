<?php
/**
 * Customer PostNet return collection email (plain text).
 *
 * Override this template by copying it to yourtheme/woocommerce/emails/plain/postnet-return.php
 *
 * @var WC_Order $order
 * @var array    $shipment
 * @var string   $email_heading
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

echo "= " . esc_html(wp_strip_all_tags($email_heading)) . " =\n\n";

printf(esc_html__('Hi %s,', 'delivery-options-postnet-woocommerce'), esc_html($order->get_billing_first_name()));
echo "\n\n";

printf(esc_html__('A courier collection has been booked for the return of item(s) from your order #%s. Please have the parcel packed and ready for the driver.', 'delivery-options-postnet-woocommerce'), esc_html($order->get_order_number()));
echo "\n\n";

if ( ! empty($shipment['pickup_date']) ) {
  echo esc_html__('Collection date:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html(date_i18n(wc_date_format(), strtotime($shipment['pickup_date'])));
  if ( ! empty($shipment['ready_time']) ) {
    echo ' ' . sprintf(esc_html__('from %s', 'delivery-options-postnet-woocommerce'), esc_html($shipment['ready_time']));
  }
  echo "\n";
}
if ( ! empty($shipment['collection_reference']) ) {
  echo esc_html__('Collection reference:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['collection_reference']) . "\n";
}
echo esc_html__('Waybill number:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['waybill_number']) . "\n";
if ( ! empty($shipment['tracking_url']) ) {
  echo esc_html__('Track the return:', 'delivery-options-postnet-woocommerce') . ' ' . esc_url($shipment['tracking_url']) . "\n";
}

if ( ! empty($shipment['items']) ) {
  echo "\n" . esc_html__('Items being returned', 'delivery-options-postnet-woocommerce') . "\n";
  foreach ($shipment['items'] as $item) {
    echo '- ' . esc_html($item['name']) . ' x ' . esc_html($item['qty']) . "\n";
  }
}

if ( ! empty($additional_content) ) {
  echo "\n" . esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n";
}

echo "\n" . esc_html(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text'))) . "\n";
