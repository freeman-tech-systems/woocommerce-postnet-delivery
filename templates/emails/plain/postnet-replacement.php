<?php
/**
 * Customer PostNet replacement shipped email (plain text).
 *
 * Override this template by copying it to yourtheme/woocommerce/emails/plain/postnet-replacement.php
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

printf(esc_html__('A replacement for item(s) from your order #%s has been handed to PostNet. You can use the details below to track it.', 'delivery-options-postnet-woocommerce'), esc_html($order->get_order_number()));
echo "\n\n";

echo esc_html__('Waybill number:', 'delivery-options-postnet-woocommerce') . ' ' . esc_html($shipment['waybill_number']) . "\n";
if ( ! empty($shipment['tracking_url']) ) {
  echo esc_html__('Track your replacement:', 'delivery-options-postnet-woocommerce') . ' ' . esc_url($shipment['tracking_url']) . "\n";
}

if ( ! empty($shipment['items']) ) {
  echo "\n" . esc_html__('Items in this shipment', 'delivery-options-postnet-woocommerce') . "\n";
  foreach ($shipment['items'] as $item) {
    echo '- ' . esc_html($item['name']) . ' x ' . esc_html($item['qty']) . "\n";
  }
}

if ( ! empty($additional_content) ) {
  echo "\n" . esc_html(wp_strip_all_tags(wptexturize($additional_content))) . "\n";
}

echo "\n" . esc_html(apply_filters('woocommerce_email_footer_text', get_option('woocommerce_email_footer_text'))) . "\n";
