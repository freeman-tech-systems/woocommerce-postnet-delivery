<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Customer emails for PostNet returns and replacements.
 *
 * Both are switched on and off by the same "Waybill Email" checkbox on the
 * PostNet Delivery settings page as the outbound waybill email. Subject,
 * heading and additional content are customisable under
 * WooCommerce > Settings > Emails.
 */
abstract class WC_Postnet_Delivery_Shipment_Email extends WC_Email {
  /** @var array the shipment record */
  public $shipment = array();

  public function __construct() {
    $this->customer_email = true;
    $this->template_base  = trailingslashit(dirname(__DIR__)) . 'templates/';
    $this->placeholders   = array(
      '{order_number}'   => '',
      '{waybill_number}' => '',
      '{reference}'      => '',
    );

    add_action($this->trigger_action(), array($this, 'trigger'), 10, 2);

    parent::__construct();
  }

  /** The plugin action this email listens to. */
  abstract protected function trigger_action();

  /**
   * One switch for all PostNet customer emails.
   */
  public function is_enabled() {
    $options = get_option('wc_postnet_delivery_options', array());
    $enabled = !empty($options['waybill_email_enabled']);
    return apply_filters('woocommerce_email_enabled_' . $this->id, $enabled, $this->object, $this);
  }

  /**
   * @param int    $order_id
   * @param string $shipment_id
   */
  public function trigger($order_id, $shipment_id) {
    $this->setup_locale();

    $order = wc_get_order($order_id);
    $shipment = $order ? wc_postnet_delivery_get_shipment($order, $shipment_id) : null;
    if ($order && $shipment) {
      $this->object                          = $order;
      $this->shipment                        = $shipment;
      $this->recipient                       = $order->get_billing_email();
      $this->placeholders['{order_number}']   = $order->get_order_number();
      $this->placeholders['{waybill_number}'] = $shipment['waybill_number'];
      $this->placeholders['{reference}']      = $shipment['reference'];
    }

    if ($this->object && $this->shipment && $this->is_enabled() && $this->get_recipient() && !empty($this->shipment['waybill_number'])) {
      $this->send($this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments());
    }

    $this->restore_locale();
  }

  protected function template_args($plain_text) {
    return array(
      'order'              => $this->object,
      'shipment'           => $this->shipment,
      'email_heading'      => $this->get_heading(),
      'additional_content' => method_exists($this, 'get_additional_content') ? $this->get_additional_content() : '',
      'sent_to_admin'      => false,
      'plain_text'         => $plain_text,
      'email'              => $this,
    );
  }

  public function get_content_html() {
    return wc_get_template_html($this->template_html, $this->template_args(false), '', $this->template_base);
  }

  public function get_content_plain() {
    return wc_get_template_html($this->template_plain, $this->template_args(true), '', $this->template_base);
  }

  public function init_form_fields() {
    $placeholder_text = sprintf(__('Available placeholders: %s', 'delivery-options-postnet-woocommerce'), '<code>{site_title}, {order_number}, {waybill_number}, {reference}</code>');

    $this->form_fields = array(
      'subject' => array(
        'title'       => __('Subject', 'delivery-options-postnet-woocommerce'),
        'type'        => 'text',
        'desc_tip'    => true,
        'description' => $placeholder_text,
        'placeholder' => $this->get_default_subject(),
        'default'     => '',
      ),
      'heading' => array(
        'title'       => __('Email heading', 'delivery-options-postnet-woocommerce'),
        'type'        => 'text',
        'desc_tip'    => true,
        'description' => $placeholder_text,
        'placeholder' => $this->get_default_heading(),
        'default'     => '',
      ),
      'additional_content' => array(
        'title'       => __('Additional content', 'delivery-options-postnet-woocommerce'),
        'description' => __('Text to appear below the main email content.', 'delivery-options-postnet-woocommerce') . ' ' . $placeholder_text,
        'css'         => 'width:400px; height: 75px;',
        'placeholder' => __('N/A', 'delivery-options-postnet-woocommerce'),
        'type'        => 'textarea',
        'default'     => '',
        'desc_tip'    => true,
      ),
      'email_type' => array(
        'title'       => __('Email type', 'delivery-options-postnet-woocommerce'),
        'type'        => 'select',
        'description' => __('Choose which format of email to send.', 'delivery-options-postnet-woocommerce'),
        'default'     => 'html',
        'class'       => 'email_type wc-enhanced-select',
        'options'     => $this->get_email_type_options(),
        'desc_tip'    => true,
      ),
    );
  }
}

/**
 * Sent when a return collection has been booked with the courier.
 */
class WC_Postnet_Delivery_Return_Email extends WC_Postnet_Delivery_Shipment_Email {
  public function __construct() {
    $this->id             = 'wc_postnet_delivery_return';
    $this->title          = __('PostNet Return Collection Booked', 'delivery-options-postnet-woocommerce');
    $this->description    = __('Sent to the customer when a courier collection for a return is booked, with the collection date, reference and tracking link. Switched on or off together with the waybill email on the PostNet Delivery settings page.', 'delivery-options-postnet-woocommerce');
    $this->template_html  = 'emails/postnet-return.php';
    $this->template_plain = 'emails/plain/postnet-return.php';
    parent::__construct();
  }

  protected function trigger_action() {
    return 'wc_postnet_delivery_return_booked';
  }

  public function get_default_subject() {
    return __('Your return for {site_title} order #{order_number} will be collected', 'delivery-options-postnet-woocommerce');
  }

  public function get_default_heading() {
    return __('Your return collection is booked', 'delivery-options-postnet-woocommerce');
  }
}

/**
 * Sent when a replacement shipment has been created.
 */
class WC_Postnet_Delivery_Replacement_Email extends WC_Postnet_Delivery_Shipment_Email {
  public function __construct() {
    $this->id             = 'wc_postnet_delivery_replacement';
    $this->title          = __('PostNet Replacement Shipped', 'delivery-options-postnet-woocommerce');
    $this->description    = __('Sent to the customer when a replacement shipment is created for their order, with the waybill number and tracking link. Switched on or off together with the waybill email on the PostNet Delivery settings page.', 'delivery-options-postnet-woocommerce');
    $this->template_html  = 'emails/postnet-replacement.php';
    $this->template_plain = 'emails/plain/postnet-replacement.php';
    parent::__construct();
  }

  protected function trigger_action() {
    return 'wc_postnet_delivery_replacement_created';
  }

  public function get_default_subject() {
    return __('A replacement for your {site_title} order #{order_number} is on its way', 'delivery-options-postnet-woocommerce');
  }

  public function get_default_heading() {
    return __('Your replacement has been shipped', 'delivery-options-postnet-woocommerce');
  }
}
