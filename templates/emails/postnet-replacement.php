<?php
/**
 * Customer PostNet replacement shipped email (HTML).
 *
 * Override this template by copying it to yourtheme/woocommerce/emails/postnet-replacement.php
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

do_action('woocommerce_email_header', $email_heading, $email); ?>

<p><?php printf(esc_html__('Hi %s,', 'delivery-options-postnet-woocommerce'), esc_html($order->get_billing_first_name())); ?></p>

<p><?php printf(esc_html__('A replacement for item(s) from your order #%s has been handed to PostNet. You can use the details below to track it.', 'delivery-options-postnet-woocommerce'), esc_html($order->get_order_number())); ?></p>

<p><strong><?php esc_html_e('Waybill number:', 'delivery-options-postnet-woocommerce'); ?></strong> <?php echo esc_html($shipment['waybill_number']); ?></p>

<?php if ( ! empty($shipment['tracking_url']) ) : ?>
<p><a href="<?php echo esc_url($shipment['tracking_url']); ?>" target="_blank"><?php esc_html_e('Track your replacement', 'delivery-options-postnet-woocommerce'); ?></a></p>
<?php endif; ?>

<?php if ( ! empty($shipment['items']) ) : ?>
<h2><?php esc_html_e('Items in this shipment', 'delivery-options-postnet-woocommerce'); ?></h2>
<ul>
<?php foreach ($shipment['items'] as $item) : ?>
  <li><?php echo esc_html($item['name']); ?> &times; <?php echo esc_html($item['qty']); ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<?php
if ( ! empty($additional_content) ) {
  echo wp_kses_post(wpautop(wptexturize($additional_content)));
}

do_action('woocommerce_email_footer', $email);
