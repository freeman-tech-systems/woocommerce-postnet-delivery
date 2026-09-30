<?php
/**
 * Customer PostNet return collection email (HTML).
 *
 * Override this template by copying it to yourtheme/woocommerce/emails/postnet-return.php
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

<p><?php printf(esc_html__('A courier collection has been booked for the return of item(s) from your order #%s. Please have the parcel packed and ready for the driver.', 'delivery-options-postnet-woocommerce'), esc_html($order->get_order_number())); ?></p>

<?php if ( ! empty($shipment['pickup_date']) ) : ?>
<p><strong><?php esc_html_e('Collection date:', 'delivery-options-postnet-woocommerce'); ?></strong> <?php echo esc_html(date_i18n(wc_date_format(), strtotime($shipment['pickup_date']))); ?>
<?php if ( ! empty($shipment['ready_time']) ) : ?>
<?php printf(esc_html__('from %s', 'delivery-options-postnet-woocommerce'), esc_html($shipment['ready_time'])); ?>
<?php endif; ?></p>
<?php endif; ?>

<?php if ( ! empty($shipment['collection_reference']) ) : ?>
<p><strong><?php esc_html_e('Collection reference:', 'delivery-options-postnet-woocommerce'); ?></strong> <?php echo esc_html($shipment['collection_reference']); ?></p>
<?php endif; ?>

<p><strong><?php esc_html_e('Waybill number:', 'delivery-options-postnet-woocommerce'); ?></strong> <?php echo esc_html($shipment['waybill_number']); ?></p>

<?php if ( ! empty($shipment['tracking_url']) ) : ?>
<p><a href="<?php echo esc_url($shipment['tracking_url']); ?>" target="_blank"><?php esc_html_e('Track the return', 'delivery-options-postnet-woocommerce'); ?></a></p>
<?php endif; ?>

<?php if ( ! empty($shipment['items']) ) : ?>
<h2><?php esc_html_e('Items being returned', 'delivery-options-postnet-woocommerce'); ?></h2>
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
