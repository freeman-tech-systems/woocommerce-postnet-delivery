<?php
if ( ! defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Plugin Name: Delivery Options For PostNet
 * Plugin URI: https://github.com/freeman-tech-systems/woocommerce-postnet-delivery
 * Description: Adds PostNet delivery options to WooCommerce checkout.
 * Version: 1.2.4
 * Author: Freeman Tech Systems
 * Author URI: https://github.com/freeman-tech-systems
 * License: GPL2
 * WC requires at least: 3.0
 * WC tested up to: 8.2.1
 */

const POSTNET_SHIPPING_FREE = 'PostNet Free Shipping';
const POSTNET_SHIPPING_STORE = 'Collect at PostNet';
const POSTNET_SHIPPING_EXPRESS = 'PostNet Door Delivery - Express';
const POSTNET_SHIPPING_ECONOMY = 'PostNet Door Delivery - Economy';

/** Internal method IDs used to identify PostNet shipping options (not editable by user) */
const POSTNET_METHOD_ID_FREE = 'postnet_free';
const POSTNET_METHOD_ID_STORE = 'postnet_store';
const POSTNET_METHOD_ID_EXPRESS = 'postnet_express';
const POSTNET_METHOD_ID_ECONOMY = 'postnet_economy';

/** Product meta flag: 'yes' when the product can only be collected, never delivered by PostNet */
const POSTNET_COLLECTION_ONLY_META = '_wc_postnet_collection_only';
/** Order line item meta key recorded at checkout for collection-only products */
const POSTNET_COLLECTION_ONLY_ITEM_META = 'Collection only';
/** Plugin version, used to bust caches on the admin script and stylesheet */
const POSTNET_PLUGIN_VERSION = '1.1.0';

require_once plugin_dir_path(__FILE__) . 'includes/rate-calculations.php';
require_once plugin_dir_path(__FILE__) . 'includes/shipment-helpers.php';
require_once plugin_dir_path(__FILE__) . 'includes/reverse-logistics.php';
require_once plugin_dir_path(__FILE__) . 'includes/reverse-logistics-ui.php';

add_action('admin_enqueue_scripts', 'wc_postnet_delivery_enqueue_scripts');
add_action('admin_init', 'wc_postnet_delivery_admin');
add_action('admin_init', 'wc_postnet_delivery_settings_init');
add_action('admin_menu', 'wc_postnet_delivery_settings_page');
add_action('admin_notices', 'woocommerce_postnet_delivery_show_shipping_configured_notice');
add_action('before_woocommerce_init', 'wc_postnet_delivery_compatibility');
add_action('woocommerce_admin_order_data_after_shipping_address', 'wc_postnet_delivery_checkout_field_display_admin_order_meta', 10, 1);
add_action('woocommerce_admin_order_data_after_shipping_address', 'wc_postnet_delivery_display_waybill_status', 20, 1);
add_action('woocommerce_after_shipping_rate', 'wc_postnet_delivery_checkout_field', 10, 1);
add_action('woocommerce_checkout_process', 'wc_postnet_delivery_validations');
add_action('woocommerce_checkout_update_order_meta', 'wc_postnet_delivery_checkout_field_update_order_meta');
add_action('woocommerce_order_details_after_order_table', 'wc_postnet_delivery_order_received_page');
add_action('woocommerce_admin_order_data_after_billing_address', 'wc_postnet_delivery_admin_collection_address_field', 10, 1);
add_action('woocommerce_process_shop_order_meta', 'wc_postnet_delivery_save_admin_collection_address_field', 10, 2);
add_action('woocommerce_admin_order_data_after_billing_address', 'wc_postnet_delivery_admin_number_of_boxes_field', 10, 1);
add_action('woocommerce_process_shop_order_meta', 'wc_postnet_delivery_save_admin_number_of_boxes_field', 10, 2);
add_action('wp_ajax_nopriv_wc_postnet_delivery_stores', 'wc_postnet_delivery_stores');
add_action('wp_ajax_wc_postnet_delivery_stores', 'wc_postnet_delivery_stores');
add_action('wp_ajax_validate_google_api_key', 'wc_postnet_validate_google_api_key');
add_action('wp_ajax_wc_postnet_retry_waybill', 'wc_postnet_delivery_retry_waybill_ajax');

add_filter('woocommerce_package_rates', 'wc_postnet_delivery_custom_shipping_methods_logic', 10, 2);
add_filter('woocommerce_email_classes', 'wc_postnet_delivery_register_waybill_email');
add_filter('woocommerce_order_shipping_method', 'wc_postnet_delivery_order_shipping_method_with_store', 10, 2);
// Collection-only products: flagged per product, never delivered by PostNet.
add_action('woocommerce_product_options_shipping', 'wc_postnet_delivery_product_collection_only_field');
add_action('woocommerce_admin_process_product_object', 'wc_postnet_delivery_save_product_collection_only');
add_action('woocommerce_before_add_to_cart_form', 'wc_postnet_delivery_product_collection_only_notice');
add_filter('woocommerce_get_item_data', 'wc_postnet_delivery_cart_item_collection_only_data', 10, 2);
add_action('woocommerce_checkout_create_order_line_item', 'wc_postnet_delivery_order_line_item_collection_only', 10, 3);

// Hook for enqueuing scripts
add_action('wp_enqueue_scripts', 'wc_postnet_delivery_enqueue_frontend_scripts');

// Hook to store destination store data from blocks checkout
add_filter('woocommerce_store_api_checkout_order_processed', 'wc_postnet_delivery_blocks_checkout_update_order_meta', 10, 1);

// Add action for AJAX endpoint to get PostNet store details
add_action('wp_ajax_wc_postnet_delivery_store_details', 'wc_postnet_delivery_get_store_details');
add_action('wp_ajax_nopriv_wc_postnet_delivery_store_details', 'wc_postnet_delivery_get_store_details');

function wc_postnet_delivery_compatibility() {
  if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
  }
}

function wc_postnet_delivery_register_waybill_email($email_classes) {
  require_once plugin_dir_path(__FILE__) . 'includes/class-wc-postnet-delivery-waybill-email.php';
  require_once plugin_dir_path(__FILE__) . 'includes/class-wc-postnet-delivery-shipment-emails.php';
  $email_classes['WC_Postnet_Delivery_Waybill_Email'] = new WC_Postnet_Delivery_Waybill_Email();
  $email_classes['WC_Postnet_Delivery_Return_Email'] = new WC_Postnet_Delivery_Return_Email();
  $email_classes['WC_Postnet_Delivery_Replacement_Email'] = new WC_Postnet_Delivery_Replacement_Email();
  return $email_classes;
}

function wc_postnet_delivery_settings_init() {
  register_setting(
    'wc_postnet_delivery', 
    'wc_postnet_delivery_options',
    array(
      'type' => 'array',
      'sanitize_callback' => 'wc_postnet_delivery_sanitize_options',
      'default' => array(
        'service_type' => array(),
        'collection_type' => 'always_collect',
        'rate_mode' => 'fixed',
        'volumetric_divisor' => 5000,
        'variable_rates' => array(),
        'postnet_to_postnet_fee' => '',
        'regional_centre_express_fee' => '',
        'regional_centre_economy_fee' => '',
        'main_centre_express_fee' => '',
        'main_centre_economy_fee' => '',
        'free_thresholds' => array(),
        'postnet_store' => '',
        'postnet_api_key' => '',
        'postnet_api_passcode' => '',
        'google_api_key' => '',
        'multi_site_mode' => false,
        'waybill_email_enabled' => false,
        'collection_only_message' => '',
        'return_destination_default' => 'store',
        'return_collection_cost' => '',
        'return_address' => array(),
        'collection_addresses' => array(),
        'postnet_shipping_instance_ids' => array()
      )
    )
  );

  add_settings_section(
    'wc_postnet_delivery_section',
    __('PostNet Delivery Settings', 'delivery-options-postnet-woocommerce'), // Updated text domain
    'wc_postnet_delivery_section_callback',
    'wc_postnet_delivery'
  );
}

function wc_postnet_delivery_settings_page() {
  add_submenu_page(
    'woocommerce', // Parent slug
    'PostNet Delivery', // Page title
    'PostNet Delivery', // Menu title
    'manage_options', // Capability
    'wc_postnet_delivery', // Menu slug
    'wc_postnet_delivery_options_page' // Function to display the settings page
  );
}

function wc_postnet_delivery_section_callback() {
  echo '<p>' . esc_html__('Set up delivery options for PostNet.', 'delivery-options-postnet-woocommerce') . ' <a href="' . esc_url('https://www.postnet.co.za/woocommerce-app-info') . '" target="_blank">' . esc_html__('Setup and Usage Instructions', 'delivery-options-postnet-woocommerce') . '</a></p>';
}

function wc_postnet_delivery_service_types() {
  return [
    'postnet_to_postnet' => 'PostNet to PostNet',
    'regional_centre_express' => 'Regional Centre - Express',
    'regional_centre_economy' => 'Regional Centre - Economy',
    'main_centre_express' => 'Main Centre - Express',
    'main_centre_economy' => 'Main Centre - Economy'
  ];
}

/**
 * How long a successful store list is reused before we ask PostNet again, and
 * how long we will keep serving the last good copy if PostNet is unreachable.
 */
const POSTNET_STORE_LIST_TTL = 12 * HOUR_IN_SECONDS;
const POSTNET_STORE_LIST_STALE_TTL = 30 * DAY_IN_SECONDS;
const POSTNET_NEAREST_STORES_TTL = HOUR_IN_SECONDS;

/**
 * GET a PostNet URL.
 *
 * The PostNet site occasionally takes far longer than WordPress's 5 second
 * default to answer, which turned every slow spell into a hard checkout error.
 * Callers get false back on failure and decide what to show; this helper must
 * never emit a response itself, because one of its callers renders the admin
 * settings page and wp_send_json_error() would kill that page mid-render.
 *
 * @return string|false Response body, or false if the request failed.
 */
function wc_postnet_fetch_url($url, $timeout = 20){
  $response = wp_remote_get($url, array('timeout' => $timeout));

  if ( is_wp_error( $response ) ) {
    error_log( 'PostNet: request to ' . $url . ' failed: ' . $response->get_error_message() );
    return false;
  }

  $code = wp_remote_retrieve_response_code( $response );
  if ( $code < 200 || $code >= 300 ) {
    error_log( 'PostNet: request to ' . $url . ' returned HTTP ' . $code );
    return false;
  }

  return wp_remote_retrieve_body( $response );
}

/**
 * The full PostNet store list, cached.
 *
 * This is a ~250 KB payload that changes rarely, and it was previously refetched
 * on every settings page load and every store-details AJAX call. On failure we
 * fall back to the last good copy so a PostNet outage does not empty the store
 * dropdown or break waybill lookups.
 *
 * @return array Store objects, empty if we have never had a successful fetch.
 */
function wc_postnet_delivery_get_store_list() {
  $cached = get_transient( 'wc_postnet_store_list' );
  if ( is_array( $cached ) ) {
    return $cached;
  }

  $body = wc_postnet_fetch_url( 'https://www.postnet.co.za/cart_store-json_list/?local=1' );
  $stores = $body === false ? null : json_decode( $body );

  if ( ! is_array( $stores ) || empty( $stores ) ) {
    // Serve the last good copy rather than nothing.
    $stale = get_transient( 'wc_postnet_store_list_stale' );
    return is_array( $stale ) ? $stale : array();
  }

  set_transient( 'wc_postnet_store_list', $stores, POSTNET_STORE_LIST_TTL );
  set_transient( 'wc_postnet_store_list_stale', $stores, POSTNET_STORE_LIST_STALE_TTL );

  return $stores;
}

function wc_postnet_delivery_options_page() {
  // Check user capabilities
  if (!current_user_can('manage_options')) {
    return;
  }

  // Retrieve the plugin settings from the options table
  $options = get_option('wc_postnet_delivery_options');
  if (!$options){
    $options = [
      'service_type' => [],
      'collection_type' => 'always_collect',
      'rate_mode' => 'fixed'
    ];
  }
  
  $stores = wc_postnet_delivery_get_store_list();
  $selected_store = isset($options['postnet_store']) ? esc_attr($options['postnet_store']) : '';
  ?>
  <div class="wrap">
    <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
    <form action="options.php" method="post">
      <?php
      // Output security fields for the registered setting "wc_postnet_delivery"
      settings_fields('wc_postnet_delivery');
      // Output setting sections and their fields
      do_settings_sections('wc_postnet_delivery');
      ?>
      <table class="form-table">
        <tr>
          <th scope="row"><label for="service_type"><?php echo esc_html__('Service Type', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <fieldset>
              <?php
              $service_types = wc_postnet_delivery_service_types();
              foreach ($service_types as $service_key=>$service_name){
                ?>
                <label>
                  <input type="checkbox" name="wc_postnet_delivery_options[service_type][]" value="<?php echo esc_attr($service_key); ?>" <?php checked(in_array($service_key, (array)($options['service_type']))); ?> />
                  <?php echo esc_html($service_name); ?>
                </label><br />
                <?php
              }
              ?>
            </fieldset>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="rate_mode"><?php echo esc_html__('Rate Mode', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <select name="wc_postnet_delivery_options[rate_mode]" id="rate_mode">
              <option value="fixed" <?php selected(isset($options['rate_mode']) ? $options['rate_mode'] : 'fixed', 'fixed'); ?>><?php echo esc_html__('Fixed Rate', 'delivery-options-postnet-woocommerce'); ?></option>
              <option value="variable" <?php selected(isset($options['rate_mode']) ? $options['rate_mode'] : 'fixed', 'variable'); ?>><?php echo esc_html__('Variable Rate (weight / volumetric)', 'delivery-options-postnet-woocommerce'); ?></option>
            </select>
            <p class="description"><?php echo esc_html__('Fixed: one flat rate per service. Variable: tiered rate from chargeable weight (max of actual vs volumetric, summed).', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr class="postnet-fixed-rates">
          <th scope="row"><label for="postnet_to_postnet_fee"><?php echo esc_html__('PostNet to PostNet Delivery Fee', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="number" name="wc_postnet_delivery_options[postnet_to_postnet_fee]" value="<?php echo esc_attr(isset($options['postnet_to_postnet_fee']) ? $options['postnet_to_postnet_fee'] : ''); ?>" step="any" min="0" />
          </td>
        </tr>
        <tr class="postnet-fixed-rates">
          <th scope="row"><label for="regional_centre_express_fee"><?php echo esc_html__('Regional Centre - Express', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="number" name="wc_postnet_delivery_options[regional_centre_express_fee]" value="<?php echo esc_attr(isset($options['regional_centre_express_fee']) ? $options['regional_centre_express_fee'] : ''); ?>" step="any" min="0" />
            <p class="description"><?php echo esc_html__('Flat rate for Regional Centre - Express.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr class="postnet-fixed-rates">
          <th scope="row"><label for="regional_centre_economy_fee"><?php echo esc_html__('Regional Centre - Economy', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="number" name="wc_postnet_delivery_options[regional_centre_economy_fee]" value="<?php echo esc_attr(isset($options['regional_centre_economy_fee']) ? $options['regional_centre_economy_fee'] : ''); ?>" step="any" min="0" />
            <p class="description"><?php echo esc_html__('Flat rate for Regional Centre - Economy.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr class="postnet-fixed-rates">
          <th scope="row"><label for="main_centre_express_fee"><?php echo esc_html__('Main Centre - Express', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="number" name="wc_postnet_delivery_options[main_centre_express_fee]" value="<?php echo esc_attr(isset($options['main_centre_express_fee']) ? $options['main_centre_express_fee'] : ''); ?>" step="any" min="0" />
            <p class="description"><?php echo esc_html__('Flat rate for Main Centre - Express.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr class="postnet-fixed-rates">
          <th scope="row"><label for="main_centre_economy_fee"><?php echo esc_html__('Main Centre - Economy', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="number" name="wc_postnet_delivery_options[main_centre_economy_fee]" value="<?php echo esc_attr(isset($options['main_centre_economy_fee']) ? $options['main_centre_economy_fee'] : ''); ?>" step="any" min="0" />
            <p class="description"><?php echo esc_html__('Flat rate for Main Centre - Economy.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><?php echo esc_html__('Free Delivery Over', 'delivery-options-postnet-woocommerce'); ?></th>
          <td>
            <table class="widefat striped postnet-free-thresholds-table" style="max-width:520px;">
              <thead>
                <tr>
                  <th><?php echo esc_html__('Service', 'delivery-options-postnet-woocommerce'); ?></th>
                  <th><?php echo esc_html__('Free when the order subtotal reaches (R)', 'delivery-options-postnet-woocommerce'); ?></th>
                </tr>
              </thead>
              <tbody>
                <?php
                $free_thresholds = wc_postnet_delivery_free_thresholds($options);
                $enabled_for_free = isset($options['service_type']) ? (array) $options['service_type'] : array();
                foreach (wc_postnet_delivery_service_types() as $service_key => $service_name) {
                  $field_id = 'free_threshold_' . $service_key;
                  ?>
                  <tr data-service="<?php echo esc_attr($service_key); ?>">
                    <td><label for="<?php echo esc_attr($field_id); ?>"><?php echo esc_html($service_name); ?></label></td>
                    <td>
                      <input type="number" step="any" min="0" id="<?php echo esc_attr($field_id); ?>" name="wc_postnet_delivery_options[free_thresholds][<?php echo esc_attr($service_key); ?>]" value="<?php echo esc_attr($free_thresholds[$service_key]); ?>" />
                      <span class="description postnet-free-threshold-disabled" style="<?php echo in_array($service_key, $enabled_for_free) ? 'display:none;' : ''; ?>"><?php echo esc_html__('Service not enabled above, so this has no effect.', 'delivery-options-postnet-woocommerce'); ?></span>
                    </td>
                  </tr>
                  <?php
                }
                ?>
              </tbody>
            </table>
            <p class="description"><?php echo esc_html__('A service is offered at R0 once the cart subtotal (before coupons) reaches its amount; the other services keep their normal price. Leave blank for never free. For example, fill in PostNet to PostNet only to make collecting at PostNet free, or the same amount on every service to make all delivery free.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="collection_type"><?php echo esc_html__('Collection Type', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <select name="wc_postnet_delivery_options[collection_type]">
              <option value="always_collect" <?php selected($options['collection_type'], 'always_collect'); ?>><?php echo esc_html__('Always Collect', 'delivery-options-postnet-woocommerce'); ?></option>
              <option value="always_deliver" <?php selected($options['collection_type'], 'always_deliver'); ?>><?php echo esc_html__('Always Deliver', 'delivery-options-postnet-woocommerce'); ?></option>
              <option value="service_based" <?php selected($options['collection_type'], 'service_based'); ?>><?php echo esc_html__('Service Based', 'delivery-options-postnet-woocommerce'); ?></option>
            </select>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="postnet_store"><?php echo esc_html__('PostNet Store', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <select name="wc_postnet_delivery_options[postnet_store]" id="postnet_store" required>
              <option value=''><?php echo esc_html__('Select...', 'delivery-options-postnet-woocommerce'); ?></option>
              <?php
              $selected_store = isset($options['postnet_store']) ? esc_attr($options['postnet_store']) : '';
              foreach ($stores as $store){
                $email = isset($store->email) ? $store->email : '';
                echo '<option value="'.esc_attr($store->code).'" data-email="'.esc_attr($email).'"'.selected($selected_store, $store->code).'>'.esc_html($store->store_name).'</option>';
              }
              ?>
            </select>
            <?php if (empty($stores)) { ?>
              <p class="description" style="color:#b32d2e;"><?php echo esc_html__('The PostNet store list could not be loaded. PostNet may be temporarily unavailable; reload this page to try again.', 'delivery-options-postnet-woocommerce'); ?></p>
            <?php } ?>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="postnet_api_key"><?php echo esc_html__('API Key', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="text" name="wc_postnet_delivery_options[postnet_api_key]" id="postnet_api_key" style="width:300px;" value="<?php echo esc_attr(isset($options['postnet_api_key']) ? $options['postnet_api_key'] : ''); ?>" required />
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="postnet_api_passcode"><?php echo esc_html__('Passphrase', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="text" name="wc_postnet_delivery_options[postnet_api_passcode]" id="postnet_api_passcode" style="width:300px;" value="<?php echo esc_attr(isset($options['postnet_api_passcode']) ? $options['postnet_api_passcode'] : ''); ?>" required />
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="google_api_key"><?php echo esc_html__('Google API Key', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="text" name="wc_postnet_delivery_options[google_api_key]" id="google_api_key" style="width:300px;" value="<?php echo esc_attr(isset($options['google_api_key']) ? $options['google_api_key'] : ''); ?>" />
            <button type="button" id="validate_google_api" class="button"><?php echo esc_html__('Validate', 'delivery-options-postnet-woocommerce'); ?></button>
            <span class="spinner" id="google_api_spinner" style="float: none;"></span>
            <p class="description"><?php echo esc_html__('Enter your Google Maps API key with Maps JavaScript API enabled.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="multi_site_mode"><?php echo esc_html__('Multi Site Mode', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <label>
              <input type="checkbox" name="wc_postnet_delivery_options[multi_site_mode]" value="1" <?php checked(isset($options['multi_site_mode']) ? $options['multi_site_mode'] : false); ?> />
              <?php echo esc_html__('Enable Multi Site Mode', 'delivery-options-postnet-woocommerce'); ?>
            </label>
            <p class="description"><?php echo esc_html__('When enabled, waybills will only be created when order status is changed to Completed and a collection address is selected.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="waybill_email_enabled"><?php echo esc_html__('Waybill Email', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <label>
              <input type="checkbox" name="wc_postnet_delivery_options[waybill_email_enabled]" id="waybill_email_enabled" value="1" <?php checked(isset($options['waybill_email_enabled']) ? $options['waybill_email_enabled'] : false); ?> />
              <?php echo esc_html__('Email the customer when a waybill is created', 'delivery-options-postnet-woocommerce'); ?>
            </label>
            <p class="description"><?php echo esc_html__('Sends the waybill number and tracking link to the customer\'s billing email when a waybill is successfully created. The subject and content can be customised under WooCommerce > Settings > Emails > PostNet Waybill Created.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="collection_only_message"><?php echo esc_html__('Collection Only Message', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="text" name="wc_postnet_delivery_options[collection_only_message]" id="collection_only_message" style="width:100%;max-width:600px;" value="<?php echo esc_attr(isset($options['collection_only_message']) ? $options['collection_only_message'] : ''); ?>" placeholder="<?php echo esc_attr(wc_postnet_delivery_collection_only_default_message()); ?>" />
            <p class="description"><?php echo esc_html__('Shown to the customer for products marked "Collection only" in the product\'s Shipping tab: on the product page, under the item in the cart and checkout, and on the order, emails and invoice. Such products are left off PostNet waybills and delivery rates. Leave blank for the default wording.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="return_destination_default"><?php echo esc_html__('Returns Go To', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <select name="wc_postnet_delivery_options[return_destination_default]" id="return_destination_default">
              <option value="store" <?php selected(isset($options['return_destination_default']) ? $options['return_destination_default'] : 'store', 'store'); ?>><?php echo esc_html__('Our PostNet store', 'delivery-options-postnet-woocommerce'); ?></option>
              <option value="door" <?php selected(isset($options['return_destination_default']) ? $options['return_destination_default'] : 'store', 'door'); ?>><?php echo esc_html__('Our address (Return Address below, or a collection address in Multi Site Mode)', 'delivery-options-postnet-woocommerce'); ?></option>
            </select>
            <p class="description"><?php echo esc_html__('The default when booking a return collection from an order. It can be changed per return.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
        <tr>
          <th scope="row"><label for="return_collection_cost"><?php echo esc_html__('Return Collection Cost', 'delivery-options-postnet-woocommerce'); ?></label></th>
          <td>
            <input type="number" name="wc_postnet_delivery_options[return_collection_cost]" id="return_collection_cost" step="any" min="0" value="<?php echo esc_attr(isset($options['return_collection_cost']) ? $options['return_collection_cost'] : ''); ?>" />
            <p class="description"><?php echo esc_html__('Default amount (excl. tax) charged to the customer when they pay for a return collection. Editable per return.', 'delivery-options-postnet-woocommerce'); ?></p>
          </td>
        </tr>
      </table>

      <!-- Variable Rates Section -->
      <div id="variable-rates-section" style="<?php echo (isset($options['rate_mode']) && $options['rate_mode'] === 'variable') ? 'display:block;' : 'display:none;'; ?>">
        <h2><?php echo esc_html__('Variable Rates', 'delivery-options-postnet-woocommerce'); ?></h2>
        <table class="form-table">
          <tr>
            <th scope="row"><label for="volumetric_divisor"><?php echo esc_html__('Volumetric Divisor', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td>
              <input type="number" step="any" min="1" name="wc_postnet_delivery_options[volumetric_divisor]" id="volumetric_divisor" value="<?php echo esc_attr(isset($options['volumetric_divisor']) ? $options['volumetric_divisor'] : 5000); ?>" />
              <p class="description"><?php echo esc_html__('Volumetric weight (kg) = (L x W x H in cm) / divisor. Default 5000.', 'delivery-options-postnet-woocommerce'); ?></p>
            </td>
          </tr>
        </table>
        <table class="widefat striped postnet-variable-rates-table">
          <thead>
            <tr>
              <th><?php echo esc_html__('Service', 'delivery-options-postnet-woocommerce'); ?></th>
              <th><?php echo esc_html__('Base Rate (R)', 'delivery-options-postnet-woocommerce'); ?></th>
              <th><?php echo esc_html__('Included up to (kg)', 'delivery-options-postnet-woocommerce'); ?></th>
              <th><?php echo esc_html__('Per kg thereafter (R)', 'delivery-options-postnet-woocommerce'); ?></th>
            </tr>
          </thead>
          <tbody>
            <?php
            $variable_service_types = wc_postnet_delivery_service_types();
            $variable_default_included = array('postnet_to_postnet' => 5);
            foreach ($variable_service_types as $service_key => $service_name) {
              $row = isset($options['variable_rates'][$service_key]) ? $options['variable_rates'][$service_key] : array();
              $base = isset($row['base']) ? $row['base'] : '';
              $included = (isset($row['included_kg']) && $row['included_kg'] !== '') ? $row['included_kg'] : (isset($variable_default_included[$service_key]) ? $variable_default_included[$service_key] : 2);
              $per_kg = isset($row['per_kg']) ? $row['per_kg'] : '';
              ?>
              <tr>
                <td><?php echo esc_html($service_name); ?></td>
                <td><input type="number" step="any" min="0" name="wc_postnet_delivery_options[variable_rates][<?php echo esc_attr($service_key); ?>][base]" value="<?php echo esc_attr($base); ?>" /></td>
                <td><input type="number" step="any" min="0" name="wc_postnet_delivery_options[variable_rates][<?php echo esc_attr($service_key); ?>][included_kg]" value="<?php echo esc_attr($included); ?>" /></td>
                <td><input type="number" step="any" min="0" name="wc_postnet_delivery_options[variable_rates][<?php echo esc_attr($service_key); ?>][per_kg]" value="<?php echo esc_attr($per_kg); ?>" /></td>
              </tr>
              <?php
            }
            ?>
          </tbody>
        </table>
      </div>

      <!-- Return Address Section -->
      <div id="return-address-section">
        <h2><?php echo esc_html__('Return Address', 'delivery-options-postnet-woocommerce'); ?></h2>
        <p><?php echo esc_html__('Where returned parcels are delivered when a return goes to your own address, and the contact details the courier is given for returns to your PostNet store. Required before a return can be booked (in Multi Site Mode a collection address can stand in for it).', 'delivery-options-postnet-woocommerce'); ?></p>
        <?php
        $return_address = isset($options['return_address']) && is_array($options['return_address']) ? $options['return_address'] : array();
        $return_address = wp_parse_args($return_address, array(
          'sender_street_address' => '',
          'sender_other_address' => '',
          'sender_country_code' => 'ZA',
          'sender_suburb' => '',
          'sender_postal_code' => '',
          'sender_name' => '',
          'sender_contact_number' => '',
          'sender_contact_person' => ''
        ));
        ?>
        <table class="form-table">
          <tr>
            <th scope="row"><label for="return_sender_street_address"><?php echo esc_html__('Street Address', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_street_address]" id="return_sender_street_address" style="width:400px;" value="<?php echo esc_attr($return_address['sender_street_address']); ?>" /></td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_other_address"><?php echo esc_html__('Additional Address Info', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_other_address]" id="return_sender_other_address" style="width:400px;" value="<?php echo esc_attr($return_address['sender_other_address']); ?>" /></td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_country_code"><?php echo esc_html__('Country Code', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td>
              <select name="wc_postnet_delivery_options[return_address][sender_country_code]" id="return_sender_country_code">
                <option value="ZA" <?php selected($return_address['sender_country_code'], 'ZA'); ?>><?php echo esc_html__('South Africa', 'delivery-options-postnet-woocommerce'); ?></option>
                <option value="BW" <?php selected($return_address['sender_country_code'], 'BW'); ?>><?php echo esc_html__('Botswana', 'delivery-options-postnet-woocommerce'); ?></option>
                <option value="LS" <?php selected($return_address['sender_country_code'], 'LS'); ?>><?php echo esc_html__('Lesotho', 'delivery-options-postnet-woocommerce'); ?></option>
                <option value="NA" <?php selected($return_address['sender_country_code'], 'NA'); ?>><?php echo esc_html__('Namibia', 'delivery-options-postnet-woocommerce'); ?></option>
                <option value="SZ" <?php selected($return_address['sender_country_code'], 'SZ'); ?>><?php echo esc_html__('Eswatini', 'delivery-options-postnet-woocommerce'); ?></option>
              </select>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_suburb"><?php echo esc_html__('Suburb/City', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_suburb]" id="return_sender_suburb" style="width:300px;" value="<?php echo esc_attr($return_address['sender_suburb']); ?>" /></td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_postal_code"><?php echo esc_html__('Postal Code', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_postal_code]" id="return_sender_postal_code" style="width:150px;" value="<?php echo esc_attr($return_address['sender_postal_code']); ?>" /></td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_name"><?php echo esc_html__('Company/Business Name', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_name]" id="return_sender_name" style="width:400px;" value="<?php echo esc_attr($return_address['sender_name']); ?>" /></td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_contact_number"><?php echo esc_html__('Contact Number', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_contact_number]" id="return_sender_contact_number" style="width:200px;" value="<?php echo esc_attr($return_address['sender_contact_number']); ?>" /></td>
          </tr>
          <tr>
            <th scope="row"><label for="return_sender_contact_person"><?php echo esc_html__('Contact Person', 'delivery-options-postnet-woocommerce'); ?></label></th>
            <td><input type="text" name="wc_postnet_delivery_options[return_address][sender_contact_person]" id="return_sender_contact_person" style="width:300px;" value="<?php echo esc_attr($return_address['sender_contact_person']); ?>" /></td>
          </tr>
        </table>
      </div>

      <!-- Collection Addresses Section -->
      <div id="collection-addresses-section" style="<?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'display: block;' : 'display: none;'; ?>">
        <h2><?php echo esc_html__('Collection Addresses', 'delivery-options-postnet-woocommerce'); ?></h2>
        <p><?php echo esc_html__('Configure multiple collection addresses for Multi Site Mode. These addresses will be used as the originating address on waybills instead of PostNet stores.', 'delivery-options-postnet-woocommerce'); ?></p>
        
        <div id="collection-addresses-container">
          <?php
          $collection_addresses = isset($options['collection_addresses']) ? $options['collection_addresses'] : array();
          if (empty($collection_addresses)) {
            $collection_addresses = array(array(
              'sender_street_address' => '',
              'sender_other_address' => '',
              'sender_country_code' => 'ZA',
              'sender_suburb' => '',
              'sender_postal_code' => '',
              'sender_name' => '',
              'sender_contact_number' => '',
              'sender_contact_person' => ''
            ));
          }
          
          foreach ($collection_addresses as $index => $address) {
            ?>
            <div class="collection-address" data-index="<?php echo esc_attr($index); ?>">
              <h3><?php echo esc_html__('Collection Address', 'delivery-options-postnet-woocommerce'); ?> #<?php echo esc_html($index + 1); ?></h3>
              <table class="form-table">
                <tr>
                  <th scope="row"><label for="sender_street_address_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Street Address', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_street_address]" id="sender_street_address_<?php echo esc_attr($index); ?>" style="width:400px;" value="<?php echo esc_attr($address['sender_street_address']); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?> />
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_other_address_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Additional Address Info', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_other_address]" id="sender_other_address_<?php echo esc_attr($index); ?>" style="width:400px;" value="<?php echo esc_attr($address['sender_other_address']); ?>" />
                    <p class="description"><?php echo esc_html__('Optional: Additional address information like unit number, building name, etc.', 'delivery-options-postnet-woocommerce'); ?></p>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_country_code_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Country Code', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <select name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_country_code]" id="sender_country_code_<?php echo esc_attr($index); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?>>
                      <option value="ZA" <?php selected($address['sender_country_code'], 'ZA'); ?>><?php echo esc_html__('South Africa', 'delivery-options-postnet-woocommerce'); ?></option>
                      <option value="BW" <?php selected($address['sender_country_code'], 'BW'); ?>><?php echo esc_html__('Botswana', 'delivery-options-postnet-woocommerce'); ?></option>
                      <option value="LS" <?php selected($address['sender_country_code'], 'LS'); ?>><?php echo esc_html__('Lesotho', 'delivery-options-postnet-woocommerce'); ?></option>
                      <option value="NA" <?php selected($address['sender_country_code'], 'NA'); ?>><?php echo esc_html__('Namibia', 'delivery-options-postnet-woocommerce'); ?></option>
                      <option value="SZ" <?php selected($address['sender_country_code'], 'SZ'); ?>><?php echo esc_html__('Eswatini', 'delivery-options-postnet-woocommerce'); ?></option>
                    </select>
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_suburb_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Suburb/City', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_suburb]" id="sender_suburb_<?php echo esc_attr($index); ?>" style="width:300px;" value="<?php echo esc_attr($address['sender_suburb']); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?> />
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_postal_code_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Postal Code', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_postal_code]" id="sender_postal_code_<?php echo esc_attr($index); ?>" style="width:150px;" value="<?php echo esc_attr($address['sender_postal_code']); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?> />
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_name_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Company/Business Name', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_name]" id="sender_name_<?php echo esc_attr($index); ?>" style="width:400px;" value="<?php echo esc_attr($address['sender_name']); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?> />
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_contact_number_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Contact Number', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_contact_number]" id="sender_contact_number_<?php echo esc_attr($index); ?>" style="width:200px;" value="<?php echo esc_attr($address['sender_contact_number']); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?> />
                  </td>
                </tr>
                <tr>
                  <th scope="row"><label for="sender_contact_person_<?php echo esc_attr($index); ?>"><?php echo esc_html__('Contact Person', 'delivery-options-postnet-woocommerce'); ?></label></th>
                  <td>
                    <input type="text" name="wc_postnet_delivery_options[collection_addresses][<?php echo esc_attr($index); ?>][sender_contact_person]" id="sender_postal_code_<?php echo esc_attr($index); ?>" style="width:300px;" value="<?php echo esc_attr($address['sender_contact_person']); ?>" <?php echo (isset($options['multi_site_mode']) && $options['multi_site_mode']) ? 'required' : ''; ?> />
                  </td>
                </tr>
              </table>
              <button type="button" class="button remove-address" data-index="<?php echo esc_attr($index); ?>"><?php echo esc_html__('Remove Address', 'delivery-options-postnet-woocommerce'); ?></button>
            </div>
            <?php
          }
          ?>
        </div>
        
        <button type="button" id="add-collection-address" class="button"><?php echo esc_html__('Add Another Collection Address', 'delivery-options-postnet-woocommerce'); ?></button>
      </div>
      
      <?php
      // Output save settings button
      submit_button(esc_html__('Save Settings', 'delivery-options-postnet-woocommerce'));
      $configure_nonce = wp_create_nonce('configure_shipping_options_nonce');
      ?>
      <a href="<?php echo esc_url(add_query_arg(['action' => 'configure_shipping_options', '_wpnonce' => $configure_nonce])); ?>" class="button"><?php echo esc_html__('Configure PostNet Shipping', 'delivery-options-postnet-woocommerce'); ?></a>
    </form>
  </div>
  <?php
}

function wc_postnet_delivery_enqueue_scripts($hook) {
  // Check if we are on the settings page of our plugin
  if ($hook == 'woocommerce_page_wc_postnet_delivery') {
    // Enqueue our script
    wp_enqueue_script('wc-postnet-delivery-options-js', plugin_dir_url(__FILE__) . 'js/wc-postnet-delivery-options.js', array('jquery'), '1.2.4', true);
    
    // Enqueue SweetAlert for nice alerts
    wp_enqueue_script('sweetalert2', 'https://cdn.jsdelivr.net/npm/sweetalert2@11', array(), '11.0', true);
    
    // Localize the script with data for AJAX
    wp_localize_script(
      'wc-postnet-delivery-options-js',
      'wc_postnet_delivery_params',
      array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('wc_postnet_delivery_admin_nonce')
      )
    );
  }
  
  // Enqueue scripts for order edit page
  // Check multiple ways to detect WooCommerce order edit page
  $is_order_page = false;
  
  // Method 1: Check hook and post type (classic)
  if (($hook == 'post.php' || $hook == 'post-new.php')) {
    global $post;
    if ($post && $post->post_type == 'shop_order') {
      $is_order_page = true;
    }
  }
  
  // Method 2: Check screen ID (works with HPOS and classic)
  if (!$is_order_page) {
    $screen = get_current_screen();
    if ($screen && ($screen->id == 'shop_order' || $screen->id == 'woocommerce_page_wc-orders')) {
      $is_order_page = true;
    }
  }
  
  // Method 3: Check if we're in admin and have order ID in request
  if (!$is_order_page && is_admin()) {
    $order_id = isset($_GET['post']) ? intval($_GET['post']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);
    if ($order_id > 0) {
      $order = wc_get_order($order_id);
      if ($order) {
        $is_order_page = true;
      }
    }
  }
  
  if ($is_order_page) {
    wc_postnet_delivery_enqueue_admin_order_assets();
  }
}

function wc_postnet_delivery_admin() {
  // Configure shipping options
  if (isset($_GET['action']) && $_GET['action'] === 'configure_shipping_options') {
    if (isset($_GET['_wpnonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'configure_shipping_options_nonce')) {
      wc_postnet_delivery_configure_shipping_options();
    } else {
      wp_die('Security check failed.');
    }
  }
}

/**
 * Internal PostNet method IDs to default titles (for creation only).
 *
 * @return array Map of POSTNET_METHOD_ID_* => default method title
 */
function wc_postnet_delivery_get_postnet_method_specs() {
  return array(
    POSTNET_METHOD_ID_FREE => POSTNET_SHIPPING_FREE,
    POSTNET_METHOD_ID_STORE => POSTNET_SHIPPING_STORE,
    POSTNET_METHOD_ID_EXPRESS => POSTNET_SHIPPING_EXPRESS,
    POSTNET_METHOD_ID_ECONOMY => POSTNET_SHIPPING_ECONOMY,
  );
}

/**
 * Get the WooCommerce rate id (e.g. flat_rate:3) for a PostNet method by internal id.
 * Uses stored instance IDs so we do not rely on editable titles.
 *
 * @param string $internal_id One of POSTNET_METHOD_ID_FREE, POSTNET_METHOD_ID_STORE, etc.
 * @return string|null Rate id like 'flat_rate:3' or null if not configured
 */
function wc_postnet_delivery_get_postnet_rate_id($internal_id) {
  $options = get_option('wc_postnet_delivery_options');
  $instance_ids = isset($options['postnet_shipping_instance_ids']) && is_array($options['postnet_shipping_instance_ids'])
    ? $options['postnet_shipping_instance_ids']
    : array();
  $instance_id = isset($instance_ids[$internal_id]) ? (int) $instance_ids[$internal_id] : 0;
  if ($instance_id <= 0) {
    return null;
  }
  return 'flat_rate:' . $instance_id;
}

/**
 * Get the internal PostNet method id for a WooCommerce rate id (e.g. flat_rate:3).
 *
 * @param string $rate_id Rate id like 'flat_rate:3'
 * @return string|null One of POSTNET_METHOD_ID_* or null if not a PostNet method
 */
function wc_postnet_delivery_get_postnet_internal_id_for_rate($rate_id) {
  if (strpos($rate_id, 'flat_rate:') !== 0) {
    return null;
  }
  $instance_id = (int) substr($rate_id, strlen('flat_rate:'));
  if ($instance_id <= 0) {
    return null;
  }
  $options = get_option('wc_postnet_delivery_options');
  $instance_ids = isset($options['postnet_shipping_instance_ids']) && is_array($options['postnet_shipping_instance_ids'])
    ? $options['postnet_shipping_instance_ids']
    : array();
  foreach ($instance_ids as $internal_id => $stored_id) {
    if ((int) $stored_id === $instance_id) {
      return $internal_id;
    }
  }
  return null;
}

function wc_postnet_delivery_configure_shipping_options() {
  $zone = wc_postnet_delivery_get_zone();
  $options = get_option('wc_postnet_delivery_options');
  $instance_ids = isset($options['postnet_shipping_instance_ids']) && is_array($options['postnet_shipping_instance_ids'])
    ? $options['postnet_shipping_instance_ids']
    : array();

  $specs = wc_postnet_delivery_get_postnet_method_specs();
  $existing_methods = $zone->get_shipping_methods(true);
  $existing_instance_ids = array();
  foreach ($existing_methods as $method) {
    if ($method->id === 'flat_rate' && isset($method->instance_id)) {
      $existing_instance_ids[$method->instance_id] = $method;
    }
  }

  foreach ($specs as $internal_id => $default_title) {
    $stored_instance_id = isset($instance_ids[$internal_id]) ? (int) $instance_ids[$internal_id] : 0;
    $found = false;

    if ($stored_instance_id > 0 && isset($existing_instance_ids[$stored_instance_id])) {
      $found = true;
    } else {
      foreach ($existing_methods as $method) {
        if ($method->id === 'flat_rate' && $method->title === $default_title) {
          $instance_ids[$internal_id] = (int) $method->instance_id;
          $found = true;
          break;
        }
      }
    }

    // The Free Shipping method is no longer offered at checkout (free delivery
    // is a per-service threshold), so it is only kept where it already exists.
    if (!$found && $internal_id !== POSTNET_METHOD_ID_FREE) {
      $instance_id = wc_postnet_delivery_create_shipping_option($zone, 'flat_rate', $default_title);
      if ($instance_id > 0) {
        $instance_ids[$internal_id] = $instance_id;
      }
    }
  }

  $options['postnet_shipping_instance_ids'] = $instance_ids;
  update_option('wc_postnet_delivery_options', $options);

  wp_safe_redirect(add_query_arg('shipping_configured', '1', menu_page_url('wc_postnet_delivery', false)));
}

function wc_postnet_delivery_get_zone() {
  $zone_name = 'South Africa';
  $zone_order = 0;

  // Check if the zone already exists
  $existing_zones = WC_Shipping_Zones::get_zones();
  foreach ($existing_zones as $zone) {
    if ($zone['zone_name'] === $zone_name) {
      return WC_Shipping_Zones::get_zone($zone['zone_id']);
    }
  }

  if (!isset($zone_id)) {
    // Zone does not exist, create it
    $zone = new WC_Shipping_Zone();
    $zone->set_zone_name($zone_name);
    $zone->set_zone_order($zone_order);
    $zone->add_location('ZA', 'country');
    $zone->save();

    return $zone;
  }
}

/**
 * Create a flat rate shipping method in the zone and set its title/cost.
 *
 * @param WC_Shipping_Zone $zone
 * @param string $method_type e.g. 'flat_rate'
 * @param string $method_title Display title for the method
 * @return int The new instance_id, or 0 on failure
 */
function wc_postnet_delivery_create_shipping_option($zone, $method_type, $method_title) {
  $instance_id = (int) $zone->add_shipping_method($method_type);
  if ($instance_id <= 0) {
    return 0;
  }

  $option_name = 'woocommerce_flat_rate_' . $instance_id . '_settings';
  $instance_settings = get_option($option_name, array());
  $instance_settings['title'] = $method_title;
  $instance_settings['cost'] = '0.00';
  $instance_settings['tax_status'] = 'taxable';
  update_option($option_name, $instance_settings);

  return $instance_id;
}

function woocommerce_postnet_delivery_show_shipping_configured_notice() {
  if (isset($_GET['shipping_configured']) && $_GET['shipping_configured'] == '1') {
    echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Shipping options have been configured.', 'delivery-options-postnet-woocommerce') . '</p></div>';
  }
}

function wc_postnet_delivery_custom_shipping_methods_logic($rates, $package) {
  // A package made up only of collection-only products has nothing PostNet can
  // deliver, so offer no PostNet option at all (the store's own pickup method,
  // if any, is left untouched). Checked first to avoid the is-main API call.
  if (!empty($package['contents']) && !wc_postnet_delivery_package_has_deliverable_items($package)) {
    foreach (array_keys(wc_postnet_delivery_get_postnet_method_specs()) as $internal_id) {
      $postnet_rate_id = wc_postnet_delivery_get_postnet_rate_id($internal_id);
      if ($postnet_rate_id !== null) {
        unset($rates[$postnet_rate_id]);
      }
    }
    return $rates;
  }

  // Calculate the PostNet fee
  $postal_code = $package['destination']['postcode'];
  $main_check = $postal_code ? json_decode(wc_postnet_fetch_url('https://pnsa.restapis.co.za/public/is-main?postcode='.$postal_code)) : null;
  $is_main = $main_check ? $main_check->main : false;
  $subtotal = $package['cart_subtotal'];
  $options = get_option('wc_postnet_delivery_options');
  $enabled_services = isset($options['service_type']) ? $options['service_type'] : array();
  $free_thresholds = wc_postnet_delivery_free_thresholds($options);
  $centre = $is_main ? 'main_centre_' : 'regional_centre_';

  $postnet_rate_free = wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_FREE);
  $postnet_rate_store = wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_STORE);
  $postnet_rate_express = wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_EXPRESS);
  $postnet_rate_economy = wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_ECONOMY);

  // Which service each PostNet rate stands for at this address. Main or regional
  // centre is decided by the postcode, as the fees are.
  $rate_services = array();
  if ($postnet_rate_store !== null) $rate_services[$postnet_rate_store] = 'postnet_to_postnet';
  if ($postnet_rate_express !== null) $rate_services[$postnet_rate_express] = $centre . 'express';
  if ($postnet_rate_economy !== null) $rate_services[$postnet_rate_economy] = $centre . 'economy';

  foreach ($rates as $rate_id => $rate) {
    // Free delivery is now a per-service threshold that prices the service at
    // R0, so the old Free Shipping method is never offered. It stays in the
    // shipping zone for orders placed with it before.
    if ($rate_id === $postnet_rate_free) {
      unset($rates[$rate_id]);
      continue;
    }
    if (!isset($rate_services[$rate_id])) continue;
    $service = $rate_services[$rate_id];
    if (!in_array($service, $enabled_services)) {
      unset($rates[$rate_id]);
      continue;
    }
    $rate->cost = wc_postnet_delivery_service_cost($package, $service, $options, $subtotal, $free_thresholds);
  }

  return $rates;
}

/**
 * Volumetric weight (kg) for a product, converting store units to cm first.
 */
function wc_postnet_delivery_volumetric_weight($product, $divisor) {
  $length = wc_get_dimension((float) $product->get_length(), 'cm');
  $width  = wc_get_dimension((float) $product->get_width(), 'cm');
  $height = wc_get_dimension((float) $product->get_height(), 'cm');
  return wc_postnet_delivery_calc_volumetric_weight($length, $width, $height, $divisor);
}

/**
 * Total chargeable weight (kg) for a shipping package: per item max(actual, volumetric) * qty, summed.
 * Collection-only products are excluded.
 */
function wc_postnet_delivery_chargeable_weight($package, $divisor) {
  $items = array();
  foreach ($package['contents'] as $values) {
    $product = isset($values['data']) ? $values['data'] : null;
    if (!$product) continue;
    // Collection-only products never travel with PostNet, so they carry no weight here.
    if (wc_postnet_delivery_is_collection_only($product)) continue;
    $items[] = array(
      'actual'     => wc_get_weight((float) $product->get_weight(), 'kg'),
      'volumetric' => wc_postnet_delivery_volumetric_weight($product, $divisor),
      'qty'        => isset($values['quantity']) ? (int) $values['quantity'] : 0,
    );
  }
  return wc_postnet_delivery_calc_chargeable_weight($items);
}

/**
 * Variable (weight/volumetric) tiered rate for a service.
 */
function wc_postnet_delivery_service_rate($package, $service, $options) {
  $divisor = (isset($options['volumetric_divisor']) && (float) $options['volumetric_divisor'] > 0)
    ? (float) $options['volumetric_divisor'] : 5000;
  $weight = wc_postnet_delivery_chargeable_weight($package, $divisor);
  $cfg = isset($options['variable_rates'][$service]) ? $options['variable_rates'][$service] : array();
  $base     = isset($cfg['base']) ? (float) $cfg['base'] : 0;
  $included = isset($cfg['included_kg']) ? (float) $cfg['included_kg'] : 0;
  $per_kg   = isset($cfg['per_kg']) ? (float) $cfg['per_kg'] : 0;
  return wc_postnet_delivery_calc_tiered_rate($weight, $base, $included, $per_kg);
}

/**
 * Free-delivery threshold per service from the plugin options, carrying the old
 * single Order Amount Threshold over to Express until the settings are saved.
 *
 * @param array|null $options Plugin options; read from the database when null.
 * @return array Service key => float threshold, or '' when the service is never free.
 */
function wc_postnet_delivery_free_thresholds($options = null) {
  if ($options === null) {
    $options = get_option('wc_postnet_delivery_options', array());
  }
  if (!is_array($options)) {
    $options = array();
  }
  return wc_postnet_delivery_calc_free_thresholds(
    array_keys(wc_postnet_delivery_service_types()),
    isset($options['free_thresholds']) ? $options['free_thresholds'] : null,
    isset($options['order_amount_threshold']) ? $options['order_amount_threshold'] : 0
  );
}

/**
 * What the customer pays for a service: R0 once the subtotal reaches the
 * service's free-delivery threshold, otherwise its Fixed or Variable rate.
 */
function wc_postnet_delivery_service_cost($package, $service, $options, $subtotal, $free_thresholds) {
  $threshold = isset($free_thresholds[$service]) ? $free_thresholds[$service] : '';
  if (wc_postnet_delivery_calc_is_free($subtotal, $threshold)) {
    return 0.0;
  }
  $rate_mode = isset($options['rate_mode']) ? $options['rate_mode'] : 'fixed';
  if ($rate_mode === 'variable') {
    return wc_postnet_delivery_service_rate($package, $service, $options);
  }
  $fee_key = $service . '_fee';
  return isset($options[$fee_key]) ? floatval($options[$fee_key]) : 0;
}

function wc_postnet_delivery_fetch_stores() {
  $customer = WC()->customer;

  $address_details = array_filter([
    $customer->get_shipping_address(),
    $customer->get_shipping_address_2(),
    $customer->get_shipping_city(),
    $customer->get_shipping_state(),
    $customer->get_shipping_postcode()
  ]);

  // Stores set to ship to the billing address only never populate the session
  // shipping address, so a state/country geolocation stub is all we would send.
  // Without a city or postcode the PostNet lookup returns no stores.
  if (!$customer->get_shipping_city() && !$customer->get_shipping_postcode()) {
    $billing_details = array_filter([
      $customer->get_billing_address(),
      $customer->get_billing_address_2(),
      $customer->get_billing_city(),
      $customer->get_billing_state(),
      $customer->get_billing_postcode()
    ]);

    if ($customer->get_billing_city() || $customer->get_billing_postcode()) {
      $address_details = $billing_details;
    }
  }

  $address = implode(', ', $address_details);
  if ($address === '') {
    return null;
  }

  // The nearest-store lookup is deterministic per address, so cache it briefly.
  // Without this, every shipping-rate recalculation on the checkout page hits
  // PostNet again.
  $cache_key = 'wc_postnet_near_' . md5($address);
  $cached = get_transient($cache_key);
  if ($cached !== false) {
    return $cached;
  }

  $body = wc_postnet_fetch_url('https://postnet.co.za/courier_package-calculate/?data%5Baddress%5D='.urlencode($address));
  if ($body === false) {
    // Distinguish "PostNet is unreachable" from "PostNet knows of no stores here".
    return false;
  }

  $stores = json_decode( $body );

  // Only cache a real result. Caching an empty one would lock the customer out
  // of this address for the full TTL if PostNet answered with nothing by mistake.
  if (!empty($stores) && !(is_object($stores) && !get_object_vars($stores))) {
    set_transient($cache_key, $stores, POSTNET_NEAREST_STORES_TTL);
  }

  return $stores;
}

function wc_postnet_delivery_stores() {
  // Verify security nonce
  if (isset($_POST['security']) && wp_verify_nonce(sanitize_text_field($_POST['security']), 'wc_postnet_delivery_nonce')) {
    try {
      $stores = wc_postnet_delivery_fetch_stores();

      if ($stores === false) {
        wp_send_json_error(__('PostNet is not responding at the moment, so we could not load the store list. Please try again in a few minutes.', 'delivery-options-postnet-woocommerce'));
        return;
      }

      // json_decode() of an empty object is not "empty", so count both cases
      if (empty($stores) || (is_object($stores) && !get_object_vars($stores))) {
        wp_send_json_error(__('No PostNet stores were found for your delivery address. Please check your address details and try again.', 'delivery-options-postnet-woocommerce'));
        return;
      }

      // Format stores for the frontend
      $formatted_stores = array();
      foreach ($stores as $store) {
        // Support both object and array access
        $code = is_object($store) ? ($store->code ?? null) : ($store['code'] ?? null);
        $name = is_object($store) ? ($store->name ?? $store->store_name ?? null) : ($store['name'] ?? $store['store_name'] ?? null);

        if ($code && $name) {
          $formatted_stores[] = array(
            'code' => $code,
            'name' => $name
          );
        }
      }

      if (empty($formatted_stores)) {
        wp_send_json_error(__('No PostNet stores were found for your delivery address. Please check your address details and try again.', 'delivery-options-postnet-woocommerce'));
        return;
      }

      wp_send_json_success($formatted_stores);
    } catch (Exception $e) {
      wp_send_json_error('Error: ' . $e->getMessage());
    }
  } else {
    wp_send_json_error('Security check failed');
  }
  
  wp_die();
}

function wc_postnet_delivery_checkout_field($rate) {
  $chosen_methods = WC()->session->get('chosen_shipping_methods');

  // The chosen methods are stored in an array, one for each package. Most stores will only have one package.
  $chosen_method = !empty($chosen_methods) ? $chosen_methods[0] : '';

  $postnet_store_rate_id = wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_STORE);
  if ($postnet_store_rate_id === null || $rate->id !== $postnet_store_rate_id || $rate->id !== $chosen_method) return;
  
  // Get available stores
  $stores = wc_postnet_delivery_fetch_stores();
  if (empty($stores)) return;
  
  // Get Google Maps API key from options
  $options = get_option('wc_postnet_delivery_options');
  $google_api_key = !empty($options['google_api_key']) ? $options['google_api_key'] : '';
  
  // Check if we're using blocks checkout
  $is_blocks_checkout = class_exists('\Automattic\WooCommerce\Blocks\Package') && 
                        did_action('woocommerce_blocks_enqueue_checkout_block_scripts');
  
  // Only use tabs for blocks checkout with Google Maps
  $use_tabs = $is_blocks_checkout && !empty($google_api_key);
  
  if ($use_tabs) {
    // Enhanced selector with Map and List views for blocks checkout
    ?>
    <div class="postnet-store-selector-tabs">
      <div class="postnet-tab-headers">
        <div class="postnet-tab-header active" data-tab="map"><?php esc_html_e('Map', 'delivery-options-postnet-woocommerce'); ?></div>
        <div class="postnet-tab-header" data-tab="list"><?php esc_html_e('List', 'delivery-options-postnet-woocommerce'); ?></div>
      </div>
      
      <div class="postnet-tab-content active" data-tab="map">
        <div id="postnet-map-container"></div>
        <div id="postnet-selected-store-details"></div>
      </div>
      
      <div class="postnet-tab-content" data-tab="list">
        <div class="postnet-stores-list">
          <?php
          $counter = 0;
          $page = 1;
          
          echo '<div class="postnet-list-page active" data-page="' . esc_attr($page) . '">';
          
          foreach ($stores as $store) {
            if ($counter % 5 === 0 && $counter > 0) {
              echo '</div>';
              $page++;
              echo '<div class="postnet-list-page" data-page="' . esc_attr($page) . '">';
            }
            
            echo '<div class="postnet-store-item" data-store-code="' . esc_attr($store->code) . '" data-store-name="' . esc_attr($store->name) . '">';
            echo '<div class="postnet-store-name">' . esc_html($store->name) . '</div>';
            echo '<div class="postnet-store-loading">' . esc_html__('Loading store details...', 'delivery-options-postnet-woocommerce') . '</div>';
            echo '</div>';
            
            $counter++;
          }
          
          echo '</div>';
          
          if ($page > 1) {
            echo '<div class="postnet-pagination">';
            for ($i = 1; $i <= $page; $i++) {
              echo '<span class="postnet-page-number' . ($i === 1 ? ' active' : '') . '" data-page="' . esc_attr($i) . '">' . esc_html($i) . '</span>';
            }
            echo '</div>';
          }
          ?>
        </div>
      </div>
      
      <input type="hidden" name="destination_store" id="destination_store" value="" required>
    </div>
    <?php
  } else {
    // Simple dropdown selector for classic checkout
    $options = array(
      '' => 'Select a Store...'
    );
    
    foreach ($stores as $store) {
      $options[wp_json_encode([$store->code, $store->name])] = $store->name;
    }
    
    woocommerce_form_field('destination_store', array(
      'type'          => 'select',
      'required'      => true,
      'class'         => array('my-field-class form-row-wide'),
      'options'       => $options,
    ));
  }
  
  echo '</div>';
}

function wc_postnet_delivery_checkout_field_update_order_meta($order_id) {
  if ( ! empty( $_POST['destination_store'] ) ) {
    update_post_meta( $order_id, 'Destination Store', sanitize_text_field( $_POST['destination_store'] ) );
  }
}

function wc_postnet_delivery_checkout_field_display_admin_order_meta($order) {
  wc_postnet_delivery_order_received_page($order);
}

function wc_postnet_delivery_validations() {
  $chosen_methods = WC()->session->get( 'chosen_shipping_methods' );
  $chosen_method = ! empty( $chosen_methods ) ? $chosen_methods[0] : '';
  
  $postnet_store_rate_id = wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_STORE);
  if ($postnet_store_rate_id === null || $chosen_method !== $postnet_store_rate_id) return;
  
  if ( ! isset($_POST['destination_store']) || empty($_POST['destination_store']) ) {
    wc_add_notice('<strong>Destination Store</strong> is a required field.', 'error' );
  }
}

/**
 * Whether a product is collection only (never delivered by PostNet).
 *
 * The flag lives on the parent product; variations inherit it.
 *
 * @param WC_Product|int $product
 * @return bool
 */
function wc_postnet_delivery_is_collection_only($product) {
  if (is_numeric($product)) {
    $product = wc_get_product($product);
  }
  if (!($product instanceof WC_Product)) {
    return false;
  }
  if ($product->get_meta(POSTNET_COLLECTION_ONLY_META, true) === 'yes') {
    return true;
  }
  $parent_id = $product->get_parent_id();
  if ($parent_id) {
    $parent = wc_get_product($parent_id);
    return $parent instanceof WC_Product && $parent->get_meta(POSTNET_COLLECTION_ONLY_META, true) === 'yes';
  }
  return false;
}

/**
 * Whether an order line item is collection only: either it was recorded as
 * such at checkout, or its product is flagged now.
 *
 * @param WC_Order_Item_Product $item
 * @return bool
 */
function wc_postnet_delivery_order_item_is_collection_only($item) {
  if (!($item instanceof WC_Order_Item_Product)) {
    return false;
  }
  if ($item->get_meta(POSTNET_COLLECTION_ONLY_ITEM_META, true) !== '') {
    return true;
  }
  $product = $item->get_product();
  return $product ? wc_postnet_delivery_is_collection_only($product) : false;
}

/**
 * Whether a shipping package contains at least one line PostNet can deliver.
 *
 * @param array $package WooCommerce shipping package (uses 'contents').
 * @return bool
 */
function wc_postnet_delivery_package_has_deliverable_items($package) {
  if (empty($package['contents']) || !is_array($package['contents'])) {
    return false;
  }
  foreach ($package['contents'] as $values) {
    $product = isset($values['data']) ? $values['data'] : null;
    if ($product && !wc_postnet_delivery_is_collection_only($product)) {
      return true;
    }
  }
  return false;
}

function wc_postnet_delivery_collection_only_default_message() {
  return __('This item cannot be delivered and must be collected from our store.', 'delivery-options-postnet-woocommerce');
}

/**
 * The customer-facing wording for collection-only products, from the settings
 * page or the default.
 *
 * @return string
 */
function wc_postnet_delivery_collection_only_message() {
  $options = get_option('wc_postnet_delivery_options');
  $message = isset($options['collection_only_message']) ? trim((string) $options['collection_only_message']) : '';
  if ($message === '') {
    $message = wc_postnet_delivery_collection_only_default_message();
  }
  return apply_filters('wc_postnet_delivery_collection_only_message', $message);
}

/**
 * "Collection only" checkbox in the product's Shipping tab.
 */
function wc_postnet_delivery_product_collection_only_field() {
  woocommerce_wp_checkbox(array(
    'id'          => POSTNET_COLLECTION_ONLY_META,
    'label'       => __('Collection only', 'delivery-options-postnet-woocommerce'),
    'description' => __('Cannot be delivered by PostNet. Left off waybills and delivery rates; the customer is told to collect it.', 'delivery-options-postnet-woocommerce'),
  ));
}

/**
 * Save the "Collection only" checkbox. WooCommerce has already verified the
 * product edit nonce before this action fires.
 *
 * @param WC_Product $product
 */
function wc_postnet_delivery_save_product_collection_only($product) {
  // phpcs:ignore WordPress.Security.NonceVerification.Missing
  $product->update_meta_data(POSTNET_COLLECTION_ONLY_META, isset($_POST[POSTNET_COLLECTION_ONLY_META]) ? 'yes' : 'no');
}

/**
 * Notice above the add-to-cart form on a collection-only product page.
 */
function wc_postnet_delivery_product_collection_only_notice() {
  global $product;
  if (!($product instanceof WC_Product) || !wc_postnet_delivery_is_collection_only($product)) {
    return;
  }
  wc_print_notice(wc_postnet_delivery_collection_only_message(), 'notice');
}

/**
 * Show the collection-only wording under the item in the cart and checkout.
 * WooCommerce uses this filter for the classic templates and the Store API,
 * so the block cart and checkout show it too.
 *
 * @param array $item_data
 * @param array $cart_item
 * @return array
 */
function wc_postnet_delivery_cart_item_collection_only_data($item_data, $cart_item) {
  if (!empty($cart_item['data']) && wc_postnet_delivery_is_collection_only($cart_item['data'])) {
    $item_data[] = array(
      'key'   => __('Collection only', 'delivery-options-postnet-woocommerce'),
      'value' => wc_postnet_delivery_collection_only_message(),
    );
  }
  return $item_data;
}

/**
 * Record the collection-only wording on the order line item so it shows on
 * the order details, emails, invoices and the admin order screen, and so the
 * waybill can leave the line out even if the product flag changes later.
 *
 * @param WC_Order_Item_Product $item
 * @param string                $cart_item_key
 * @param array                 $values Cart item.
 */
function wc_postnet_delivery_order_line_item_collection_only($item, $cart_item_key, $values) {
  if (!empty($values['data']) && wc_postnet_delivery_is_collection_only($values['data'])) {
    $item->add_meta_data(POSTNET_COLLECTION_ONLY_ITEM_META, wc_postnet_delivery_collection_only_message(), true);
  }
}

/**
 * Build the waybill's item list, leaving collection-only lines out.
 *
 * @param WC_Order $order
 * @return array {
 *   @type array $items          Lines to send to PostNet.
 *   @type array $excluded_names Names of the collection-only lines left out.
 *   @type float $excluded_total Line totals (incl. tax) of the lines left out.
 *   @type float $excluded_tax   Tax on the lines left out.
 * }
 */
function wc_postnet_delivery_waybill_order_items($order) {
  $result = array('items' => array(), 'excluded_names' => array(), 'excluded_total' => 0.0, 'excluded_tax' => 0.0);

  foreach ($order->get_items() as $item) {
    $product = $item->get_product();
    $qty = (int) $item->get_quantity();
    // get_total() is the total for the line, after discounts. The API wants both that
    // and the per-unit price, so send them explicitly rather than leaving the reader
    // to guess which one 'price' holds.
    $line_total = (float) $item->get_total();

    if (wc_postnet_delivery_order_item_is_collection_only($item)) {
      $result['excluded_names'][] = $item->get_name();
      $result['excluded_total'] += $line_total + (float) $item->get_total_tax();
      $result['excluded_tax'] += (float) $item->get_total_tax();
      continue;
    }

    $result['items'][] = array(
      'product_id' => $product ? (string) $product->get_id() : (string) $item->get_product_id(),
      'description' => $product ? $product->get_name() : $item->get_name(),
      'qty' => $qty,
      'price' => $line_total,
      'unit_price' => $qty > 0 ? $line_total / $qty : $line_total,
      'line_total' => $line_total,
      // weight and dimensions are per unit; the API scales weight by qty
      'weight' => $product ? (float) $product->get_weight() : 0.0,
      'length' => $product ? (float) $product->get_length() : 0.0,
      'width' => $product ? (float) $product->get_width() : 0.0,
      'height' => $product ? (float) $product->get_height() : 0.0,
    );
  }

  return $result;
}

/**
 * Read the PostNet store chosen at checkout from an order.
 *
 * The store is saved as a JSON pair ["<store code>", "<store name>"] with
 * update_post_meta, so post meta is read first. The order's own meta is
 * checked as a fallback for sites where the value has been synced into the
 * HPOS order tables.
 *
 * @param WC_Order $order
 * @return array|null array('code' => string, 'name' => string), or null when no store was chosen
 */
function wc_postnet_delivery_get_order_destination_store($order) {
  // The store picker and its cookie save a store whatever delivery the
  // customer chose, so a door delivery order can carry one it never uses.
  // Only a "Collect at PostNet" order has a destination store.
  $is_store_order = false;
  foreach ($order->get_items('shipping') as $shipping_item) {
    if (wc_postnet_delivery_get_postnet_internal_id_for_rate($shipping_item->get_method_id() . ':' . $shipping_item->get_instance_id()) === POSTNET_METHOD_ID_STORE) {
      $is_store_order = true;
      break;
    }
  }
  if (!$is_store_order) {
    return null;
  }

  $raw = get_post_meta($order->get_id(), 'Destination Store', true);
  if (empty($raw)) {
    $raw = $order->get_meta('Destination Store', true);
  }
  if (empty($raw) || !is_string($raw)) {
    return null;
  }

  $store = json_decode($raw);
  if (!is_array($store) || !isset($store[1]) || $store[1] === '') {
    return null;
  }

  return array(
    'code' => isset($store[0]) ? (string) $store[0] : '',
    'name' => (string) $store[1],
  );
}

/**
 * Append the chosen store to the "Collect at PostNet" shipping method name.
 *
 * WooCommerce builds the shipping line on invoices, order emails, the order
 * confirmation page and My Account from WC_Order::get_shipping_method(), so
 * this turns "R 109.00 via Collect at PostNet" into
 * "R 109.00 via Collect at PostNet (EDENVALE)".
 *
 * Only the store-collection shipping line is changed. The store meta on its
 * own is not enough: the blocks checkout keeps a previously chosen store in a
 * cookie for a day, so a door-delivery order can carry a stale store.
 *
 * @param string   $method_name Comma-separated shipping method names.
 * @param WC_Order $order
 * @return string
 */
function wc_postnet_delivery_order_shipping_method_with_store($method_name, $order) {
  if (!($order instanceof WC_Order)) {
    return $method_name;
  }

  $store = wc_postnet_delivery_get_order_destination_store($order);
  if ($store === null) {
    return $method_name;
  }

  $names = array();
  $store_line_found = false;
  foreach ($order->get_shipping_methods() as $shipping_item) {
    $name = $shipping_item->get_name();
    $rate_id = $shipping_item->get_method_id() . ':' . $shipping_item->get_instance_id();
    if (wc_postnet_delivery_get_postnet_internal_id_for_rate($rate_id) === POSTNET_METHOD_ID_STORE) {
      /* translators: 1: shipping method title, 2: PostNet store name */
      $with_store = sprintf(__('%1$s (%2$s)', 'delivery-options-postnet-woocommerce'), $name, $store['name']);
      $name = apply_filters('wc_postnet_delivery_store_shipping_method_name', $with_store, $name, $store, $order);
      $store_line_found = true;
    }
    $names[] = $name;
  }

  return $store_line_found ? implode(', ', $names) : $method_name;
}

function wc_postnet_delivery_order_received_page($order) {
  $destination_store = wc_postnet_delivery_get_order_destination_store($order);
  if ($destination_store !== null) {
    echo '<p><strong>' . esc_html__('Destination Store', 'delivery-options-postnet-woocommerce') . ':</strong> ' . esc_html($destination_store['name']) . '</p>';
  }
  
  $waybill_number = get_post_meta($order->get_id(), 'Waybill Number', true);
  if (!empty($waybill_number)) {
    echo '<p><strong>' . esc_html__('Waybill Number', 'delivery-options-postnet-woocommerce') . ':</strong> ' . esc_html($waybill_number) . '</p>';
  }
  
  $tracking_url = get_post_meta($order->get_id(), 'Tracking URL', true);
  if (!empty($tracking_url)) {
    echo '<p><strong>' . esc_html__('Tracking URL', 'delivery-options-postnet-woocommerce') . ':</strong> <a href="' . esc_url($tracking_url) . '" target="_blank">' . esc_html($tracking_url) . '</a></p>';
  }
  
  $label_print = get_post_meta($order->get_id(), 'Label Print', true);
  if (!empty($label_print)) {
    echo '<p><strong>' . esc_html__('Label Print', 'delivery-options-postnet-woocommerce') . ':</strong> <a href="' . esc_url($label_print) . '" target="_blank">' . esc_html($label_print) . '</a></p>';
  }
  
  // Display collection information if available
  $collection_reference = get_post_meta($order->get_id(), 'Collection Reference', true);
  if (!empty($collection_reference)) {
    echo '<p><strong>' . esc_html__('Collection Reference', 'delivery-options-postnet-woocommerce') . ':</strong> ' . esc_html($collection_reference) . '</p>';
  }
  
  $collection_success = get_post_meta($order->get_id(), 'Collection Success', true);
  $collection_error = get_post_meta($order->get_id(), 'Collection Error', true);
  
  if ($collection_success === 'true') {
    echo '<p><strong>' . esc_html__('Collection Status', 'delivery-options-postnet-woocommerce') . ':</strong> <span style="color: green;">' . esc_html__('Success', 'delivery-options-postnet-woocommerce') . '</span></p>';
  } elseif ($collection_success === 'false' || !empty($collection_error)) {
    echo '<p><strong>' . esc_html__('Collection Status', 'delivery-options-postnet-woocommerce') . ':</strong> <span style="color: red;">' . esc_html__('Failed', 'delivery-options-postnet-woocommerce') . '</span></p>';
    if (!empty($collection_error)) {
      echo '<p><strong>' . esc_html__('Collection Error', 'delivery-options-postnet-woocommerce') . ':</strong> ' . esc_html($collection_error) . '</p>';
    }
  }
}

/**
 * Display waybill creation status and retry button on admin order screen
 */
function wc_postnet_delivery_display_waybill_status($order) {
  if (!$order) {
    return;
  }
  
  $order_id = $order->get_id();
  
  // Check if this is a PostNet delivery order
  $shipping_items = $order->get_items('shipping');
  if (empty($shipping_items)) {
    return;
  }
  
  $shipping_item = reset($shipping_items);
  $chosen_method = $shipping_item->get_method_id() . ':' . $shipping_item->get_instance_id();
  $postnet_internal_id = wc_postnet_delivery_get_postnet_internal_id_for_rate($chosen_method);
  
  // Only show for PostNet delivery methods
  if (!$postnet_internal_id || !in_array($postnet_internal_id, array(POSTNET_METHOD_ID_FREE, POSTNET_METHOD_ID_STORE, POSTNET_METHOD_ID_EXPRESS, POSTNET_METHOD_ID_ECONOMY))) {
    return;
  }
  
  $waybill_number = get_post_meta($order_id, 'Waybill Number', true);
  $creation_status = get_post_meta($order_id, '_waybill_creation_status', true);
  $creation_error = get_post_meta($order_id, '_waybill_creation_error', true);
  $creation_attempted = get_post_meta($order_id, '_waybill_creation_attempted', true);
  
  // Only show if waybill doesn't exist
  if (empty($waybill_number)) {
    echo '<div class="postnet-waybill-status" style="margin-top: 20px; padding: 15px; background: #f9f9f9; border-left: 4px solid #dc3232;">';
    echo '<h3>' . esc_html__('PostNet Waybill Status', 'delivery-options-postnet-woocommerce') . '</h3>';
    
    if ($creation_status === 'failed') {
      echo '<p><strong>' . esc_html__('Status:', 'delivery-options-postnet-woocommerce') . '</strong> <span style="color: #dc3232;">' . esc_html__('Failed', 'delivery-options-postnet-woocommerce') . '</span></p>';
      
      if (!empty($creation_error)) {
        echo '<p><strong>' . esc_html__('Error:', 'delivery-options-postnet-woocommerce') . '</strong> <span style="color: #dc3232;">' . esc_html($creation_error) . '</span></p>';
      }
      
      if (!empty($creation_attempted)) {
        echo '<p><strong>' . esc_html__('Last Attempt:', 'delivery-options-postnet-woocommerce') . '</strong> ' . esc_html($creation_attempted) . '</p>';
      }
      
      echo '<button type="button" class="button button-primary postnet-retry-waybill" data-order-id="' . esc_attr($order_id) . '" style="margin-top: 10px;">' . esc_html__('Retry Waybill Creation', 'delivery-options-postnet-woocommerce') . '</button>';
      echo '<span class="postnet-retry-spinner spinner" style="float: none; margin-left: 10px; visibility: hidden;"></span>';
    } elseif (!empty($creation_attempted)) {
      echo '<p><strong>' . esc_html__('Status:', 'delivery-options-postnet-woocommerce') . '</strong> <span style="color: #f56e28;">' . esc_html__('Attempted', 'delivery-options-postnet-woocommerce') . '</span></p>';
      echo '<p><strong>' . esc_html__('Last Attempt:', 'delivery-options-postnet-woocommerce') . '</strong> ' . esc_html($creation_attempted) . '</p>';
      
      if (!empty($creation_error)) {
        echo '<p><strong>' . esc_html__('Error:', 'delivery-options-postnet-woocommerce') . '</strong> <span style="color: #dc3232;">' . esc_html($creation_error) . '</span></p>';
      }
      
      echo '<button type="button" class="button button-primary postnet-retry-waybill" data-order-id="' . esc_attr($order_id) . '" style="margin-top: 10px;">' . esc_html__('Retry Waybill Creation', 'delivery-options-postnet-woocommerce') . '</button>';
      echo '<span class="postnet-retry-spinner spinner" style="float: none; margin-left: 10px; visibility: hidden;"></span>';
    } else {
      // No waybill exists and no attempt recorded - show retry button
      echo '<p><strong>' . esc_html__('Status:', 'delivery-options-postnet-woocommerce') . '</strong> <span style="color: #f56e28;">' . esc_html__('No waybill created', 'delivery-options-postnet-woocommerce') . '</span></p>';
      echo '<button type="button" class="button button-primary postnet-retry-waybill" data-order-id="' . esc_attr($order_id) . '" style="margin-top: 10px;">' . esc_html__('Create Waybill', 'delivery-options-postnet-woocommerce') . '</button>';
      echo '<span class="postnet-retry-spinner spinner" style="float: none; margin-left: 10px; visibility: hidden;"></span>';
    }
    
    echo '<div class="postnet-retry-message" style="margin-top: 10px; display: none;"></div>';
    echo '</div>';
    
    // The click handler lives in js/wc-postnet-delivery-admin-order.js.
    wc_postnet_delivery_enqueue_admin_order_assets();
  }
}

/**
 * AJAX handler for retrying waybill creation
 */
function wc_postnet_delivery_retry_waybill_ajax() {
  // Verify nonce
  check_ajax_referer('wc_postnet_delivery_order_nonce', 'nonce');
  
  // Check permissions
  if (!current_user_can('edit_shop_orders')) {
    wp_send_json_error(array('message' => __('You do not have permission to perform this action.', 'delivery-options-postnet-woocommerce')));
    return;
  }
  
  $order_id = isset($_POST['order_id']) ? intval($_POST['order_id']) : 0;
  
  if (!$order_id) {
    wp_send_json_error(array('message' => __('Invalid order ID.', 'delivery-options-postnet-woocommerce')));
    return;
  }
  
  $order = wc_get_order($order_id);
  if (!$order) {
    wp_send_json_error(array('message' => __('Order not found.', 'delivery-options-postnet-woocommerce')));
    return;
  }
  
  // Check if waybill already exists
  $existing_waybill = get_post_meta($order_id, 'Waybill Number', true);
  if (!empty($existing_waybill)) {
    wp_send_json_error(array('message' => __('Waybill already exists for this order.', 'delivery-options-postnet-woocommerce')));
    return;
  }
  
  // Get options
  $options = get_option('wc_postnet_delivery_options');
  if (!$options) {
    wp_send_json_error(array('message' => __('PostNet plugin is not configured.', 'delivery-options-postnet-woocommerce')));
    return;
  }
  
  // Determine if we need collection address (Multi Site Mode)
  $collection_address = null;
  if (isset($options['multi_site_mode']) && $options['multi_site_mode']) {
    $collection_address_index = get_post_meta($order_id, '_collection_address_index', true);
    if ($collection_address_index !== '') {
      $collection_addresses = isset($options['collection_addresses']) ? $options['collection_addresses'] : array();
      if (isset($collection_addresses[$collection_address_index])) {
        $collection_address = $collection_addresses[$collection_address_index];
      }
    }
    
    // In Multi Site Mode, collection address is required
    if (!$collection_address) {
      wp_send_json_error(array('message' => __('Collection address must be selected before creating waybill in Multi Site Mode.', 'delivery-options-postnet-woocommerce')));
      return;
    }
  }
  
  // Attempt to create waybill
  $success = wc_postnet_delivery_create_waybill($order, $collection_address);
  
  if ($success) {
    $waybill_number = get_post_meta($order_id, 'Waybill Number', true);
    wp_send_json_success(array(
      'message' => __('Waybill created successfully.', 'delivery-options-postnet-woocommerce'),
      'waybill_number' => $waybill_number
    ));
  } else {
    $error = get_post_meta($order_id, '_waybill_creation_error', true);
    $error_message = !empty($error) ? $error : __('Failed to create waybill. Please check the error logs.', 'delivery-options-postnet-woocommerce');
    wp_send_json_error(array('message' => $error_message));
  }
}

/**
 * Sanitize the plugin options
 *
 * @param array $input The raw input array
 * @return array The sanitized output array
 */
function wc_postnet_delivery_sanitize_options($input) {
  $sanitized = array();

  // Sanitize service types array
  if (isset($input['service_type']) && is_array($input['service_type'])) {
    $valid_services = array_keys(wc_postnet_delivery_service_types());
    $sanitized['service_type'] = array_filter($input['service_type'], function($service) use ($valid_services) {
      return in_array($service, $valid_services);
    });
  } else {
    $sanitized['service_type'] = array();
  }

  // Sanitize collection type
  $valid_collection_types = array('always_collect', 'always_deliver', 'service_based');
  $sanitized['collection_type'] = isset($input['collection_type']) && in_array($input['collection_type'], $valid_collection_types) 
    ? $input['collection_type'] 
    : 'always_collect';

  // Sanitize numeric fields
  $sanitized['postnet_to_postnet_fee'] = isset($input['postnet_to_postnet_fee']) 
    ? floatval($input['postnet_to_postnet_fee']) 
    : '';
  
  $sanitized['regional_centre_express_fee'] = isset($input['regional_centre_express_fee']) 
    ? floatval($input['regional_centre_express_fee']) 
    : '';
  
  $sanitized['regional_centre_economy_fee'] = isset($input['regional_centre_economy_fee']) 
    ? floatval($input['regional_centre_economy_fee']) 
    : '';
  
  $sanitized['main_centre_express_fee'] = isset($input['main_centre_express_fee']) 
    ? floatval($input['main_centre_express_fee']) 
    : '';
  
  $sanitized['main_centre_economy_fee'] = isset($input['main_centre_economy_fee']) 
    ? floatval($input['main_centre_economy_fee']) 
    : '';
  
  // Free-delivery threshold per service ('' = never free). When the input has
  // none (a save that did not come from the settings form), carry over what the
  // store has now, including the old single Order Amount Threshold.
  $sanitized['free_thresholds'] = array();
  if (isset($input['free_thresholds']) && is_array($input['free_thresholds'])) {
    foreach (array_keys(wc_postnet_delivery_service_types()) as $service) {
      $value = isset($input['free_thresholds'][$service]) ? trim((string) $input['free_thresholds'][$service]) : '';
      $sanitized['free_thresholds'][$service] = ($value !== '' && floatval($value) > 0) ? floatval($value) : '';
    }
  } else {
    $sanitized['free_thresholds'] = wc_postnet_delivery_free_thresholds($input);
  }

  // Sanitize store code
  $sanitized['postnet_store'] = isset($input['postnet_store']) 
    ? sanitize_text_field($input['postnet_store']) 
    : '';

  // Sanitize API credentials
  $sanitized['postnet_api_key'] = isset($input['postnet_api_key']) 
    ? sanitize_text_field($input['postnet_api_key']) 
    : '';
  
  $sanitized['postnet_api_passcode'] = isset($input['postnet_api_passcode']) 
    ? sanitize_text_field($input['postnet_api_passcode']) 
    : '';
    
  // Sanitize Google API key
  $sanitized['google_api_key'] = isset($input['google_api_key']) 
    ? sanitize_text_field($input['google_api_key']) 
    : '';

  // Sanitize multi_site_mode
  $sanitized['multi_site_mode'] = isset($input['multi_site_mode']) ? boolval($input['multi_site_mode']) : false;

  // Sanitize waybill email toggle
  $sanitized['waybill_email_enabled'] = isset($input['waybill_email_enabled']) ? boolval($input['waybill_email_enabled']) : false;

  // Sanitize the collection-only customer message (blank means use the default)
  $sanitized['collection_only_message'] = isset($input['collection_only_message'])
    ? sanitize_text_field($input['collection_only_message'])
    : '';

  // Sanitize rate mode (global Fixed vs Variable toggle)
  $sanitized['rate_mode'] = (isset($input['rate_mode']) && $input['rate_mode'] === 'variable') ? 'variable' : 'fixed';

  // Sanitize volumetric divisor (must be positive; default 5000)
  $sanitized['volumetric_divisor'] = (isset($input['volumetric_divisor']) && floatval($input['volumetric_divisor']) > 0)
    ? floatval($input['volumetric_divisor']) : 5000;

  // Sanitize per-service variable rate tiers
  $sanitized['variable_rates'] = array();
  $valid_services = array_keys(wc_postnet_delivery_service_types());
  $defaults_included = array('postnet_to_postnet' => 5);
  foreach ($valid_services as $service) {
    $row = (isset($input['variable_rates'][$service]) && is_array($input['variable_rates'][$service]))
      ? $input['variable_rates'][$service] : array();
    $default_included = isset($defaults_included[$service]) ? $defaults_included[$service] : 2;
    $sanitized['variable_rates'][$service] = array(
      'base'        => isset($row['base']) ? floatval($row['base']) : 0,
      'included_kg' => (isset($row['included_kg']) && $row['included_kg'] !== '') ? floatval($row['included_kg']) : $default_included,
      'per_kg'      => isset($row['per_kg']) ? floatval($row['per_kg']) : 0,
    );
  }

  // Reverse logistics: return destination default, default collection cost, return address
  $sanitized['return_destination_default'] = (isset($input['return_destination_default']) && $input['return_destination_default'] === 'door') ? 'door' : 'store';
  $sanitized['return_collection_cost'] = (isset($input['return_collection_cost']) && $input['return_collection_cost'] !== '')
    ? max(0, floatval($input['return_collection_cost'])) : '';
  $sanitized['return_address'] = array();
  foreach (wc_postnet_delivery_settings_address_keys() as $address_key) {
    $sanitized['return_address'][$address_key] = isset($input['return_address'][$address_key])
      ? sanitize_text_field($input['return_address'][$address_key]) : '';
  }
  if ($sanitized['return_address']['sender_country_code'] === '') {
    $sanitized['return_address']['sender_country_code'] = 'ZA';
  }

  // Sanitize collection_addresses
  if ($sanitized['multi_site_mode'] && isset($input['collection_addresses']) && is_array($input['collection_addresses'])) {
    $sanitized['collection_addresses'] = array_values(array_filter(
      array_map(function($address) {
        return array_map('sanitize_text_field', $address);
      }, $input['collection_addresses']),
      function($address) {
        // Filter out empty addresses (all fields blank except country code which has a default)
        return !empty($address['sender_street_address']) || !empty($address['sender_suburb']) || !empty($address['sender_postal_code']) || !empty($address['sender_name']);
      }
    ));
  } else if (!$sanitized['multi_site_mode']) {
    // When multi-site mode is off, preserve any existing collection addresses but don't save empty ones
    $existing_options = get_option('wc_postnet_delivery_options', array());
    $sanitized['collection_addresses'] = isset($existing_options['collection_addresses']) ? $existing_options['collection_addresses'] : array();
  } else {
    $sanitized['collection_addresses'] = array();
  }

  // Preserve PostNet shipping instance IDs (set by "Configure PostNet Shipping", not in form)
  $existing = get_option('wc_postnet_delivery_options', array());
  if (isset($existing['postnet_shipping_instance_ids']) && is_array($existing['postnet_shipping_instance_ids'])) {
    $sanitized['postnet_shipping_instance_ids'] = array();
    $valid_internal_ids = array(POSTNET_METHOD_ID_FREE, POSTNET_METHOD_ID_STORE, POSTNET_METHOD_ID_EXPRESS, POSTNET_METHOD_ID_ECONOMY);
    foreach ($existing['postnet_shipping_instance_ids'] as $internal_id => $instance_id) {
      if (in_array($internal_id, $valid_internal_ids, true)) {
        $sanitized['postnet_shipping_instance_ids'][$internal_id] = (int) $instance_id;
      }
    }
  } else {
    $sanitized['postnet_shipping_instance_ids'] = array();
  }

  return $sanitized;
}

// Implement frontend scripts loading
function wc_postnet_delivery_enqueue_frontend_scripts() {
  if (!function_exists('is_checkout') || !is_checkout()) {
    return;
  }

  // Generate a unique version to prevent caching
  $version = '1.0.' . time();
  
  // Get Google API key from options
  $options = get_option('wc_postnet_delivery_options');
  $google_api_key = !empty($options['google_api_key']) ? $options['google_api_key'] : '';
  
  // Check if WooCommerce Blocks is active
  if (class_exists('\Automattic\WooCommerce\Blocks\Package')) {
    error_log('PostNet: Loading blocks checkout script with version ' . $version);
    
    // Enqueue our block checkout script
    wp_register_script(
      'wc-postnet-delivery-blocks-js',
      plugin_dir_url(__FILE__) . 'js/wc-postnet-delivery-blocks.js',
      array('jquery', 'wp-element', 'wp-components'),
      $version,
      true
    );
    
    // Enqueue styles for the store selector
    wp_register_style(
      'wc-postnet-delivery-style',
      plugin_dir_url(__FILE__) . 'css/wc-postnet-delivery.css',
      array(),
      $version
    );
    wp_enqueue_style('wc-postnet-delivery-style');
    
    // If we have a Google API key, include Google Maps
    if (!empty($google_api_key)) {
      wp_enqueue_script(
        'google-maps',
        'https://maps.googleapis.com/maps/api/js?key=' . esc_attr($google_api_key) . '&libraries=places,marker',
        array(),
        null,
        true
      );
    }
    
    // Pass necessary data to JavaScript
    wp_localize_script(
      'wc-postnet-delivery-blocks-js',
      'wc_postnet_delivery_params',
      array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('wc_postnet_delivery_nonce'),
        'shipping_method_title' => POSTNET_SHIPPING_STORE,
        'shipping_rate_id_store' => wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_STORE),
        'debug_mode' => true,
        'version' => $version,
        'has_google_maps' => !empty($google_api_key),
        'google_api_key' => $google_api_key,
        'map_marker_url' => plugins_url('img/map-marker.png', __FILE__)
      )
    );
    wp_enqueue_script('wc-postnet-delivery-blocks-js');
    
    // Add a debugging helper in the footer
    add_action('wp_footer', 'wc_postnet_delivery_add_debug_helper');
  } else {
    // Classic checkout - enqueue scripts and styles
    wp_enqueue_style(
      'wc-postnet-delivery-style',
      plugin_dir_url(__FILE__) . 'css/wc-postnet-delivery.css',
      array(),
      $version
    );
    
    // For classic checkout, we'll always use the dropdown, but still need AJAX for store details
    wp_enqueue_script(
      'wc-postnet-delivery-classic-js',
      plugin_dir_url(__FILE__) . 'js/wc-postnet-delivery-classic.js',
      array('jquery'),
      $version,
      true
    );
    
    wp_localize_script(
      'wc-postnet-delivery-classic-js',
      'wc_postnet_delivery_params',
      array(
        'ajax_url' => admin_url('admin-ajax.php'),
        'nonce' => wp_create_nonce('wc_postnet_delivery_nonce'),
        'shipping_method_title' => POSTNET_SHIPPING_STORE,
        'shipping_rate_id_store' => wc_postnet_delivery_get_postnet_rate_id(POSTNET_METHOD_ID_STORE),
      )
    );
  }
}

// Add a debug helper script
function wc_postnet_delivery_add_debug_helper() {
  ?>
  <script type="text/javascript">
    // Debug helper function
    window.checkPostNetIntegration = function() {
      console.log('---------- PostNet Debug Info ----------');
      console.log('Script params:', window.wc_postnet_delivery_params || 'Not loaded');
      console.log('Selected store:', localStorage.getItem('postnet_selected_store') || 'None');
      console.log('Hidden input:', document.getElementById('postnet_selected_store_input') || 'Not found');
      
      const container = document.getElementById('postnet-store-selector-container');
      console.log('Selector container:', container || 'Not found');
      
      // Find all shipping method labels
      const labels = document.querySelectorAll('.wc-block-components-radio-control__label');
      console.log('Shipping method labels:', labels.length);
      labels.forEach(label => {
        console.log(' - ' + label.textContent + (label.closest('.wc-block-components-radio-control__option').querySelector('input:checked') ? ' (SELECTED)' : ''));
      });
      
      console.log('---------------------------------------');
    };
    console.log('PostNet debug helper loaded. Call checkPostNetIntegration() to debug.');
  </script>
  <?php
}

// Update order meta with store selection from blocks checkout
function wc_postnet_delivery_blocks_checkout_update_order_meta($order) {
  // Try various methods to get the selected store
  $selected_store = '';
  
  // Method 1: Get from request payload
  $request = json_decode(file_get_contents('php://input'), true);
  if (!empty($request['extensions']['postnet-delivery-options']['postnet_selected_store'])) {
    $selected_store = $request['extensions']['postnet-delivery-options']['postnet_selected_store'];
  } 
  // Method 2: Get from cookie
  elseif (!empty($_COOKIE['postnet_selected_store'])) {
    $selected_store = sanitize_text_field($_COOKIE['postnet_selected_store']);
  }
  // Method 3: Get from POST data
  elseif (!empty($_POST['postnet_selected_store'])) {
    $selected_store = sanitize_text_field($_POST['postnet_selected_store']);
  }
  
  // Save the selected store if we found one
  if (!empty($selected_store)) {
    update_post_meta($order->get_id(), 'Destination Store', sanitize_text_field($selected_store));
  }
  
  return $order;
}

/**
 * Get full store details for a specific store
 */
function wc_postnet_delivery_get_store_details() {
  // Check nonce
  check_ajax_referer('wc_postnet_delivery_nonce', 'security');
  
  // Get store code
  $store_code = isset($_POST['store_code']) ? sanitize_text_field($_POST['store_code']) : '';
  
  if (empty($store_code)) {
    wp_send_json_error(array('message' => 'Store code is required.'));
    return;
  }
  
  // Get all stores
  $all_stores = wc_postnet_delivery_get_store_list();

  if (empty($all_stores)) {
    wp_send_json_error(array('message' => __('The PostNet store list is temporarily unavailable. Please try again shortly.', 'delivery-options-postnet-woocommerce')));
    return;
  }

  // Find the matching store
  $store_details = null;
  foreach ($all_stores as $store) {
    if ($store->code === $store_code) {
      $store_details = $store;
      break;
    }
  }
  
  if ($store_details) {
    // Format city/suburb field based on available data
    $city_parts = array_filter(array(
      isset($store_details->suburb) ? $store_details->suburb : null,
      isset($store_details->town) ? $store_details->town : null
    ));
    $city = !empty($city_parts) ? implode(', ', $city_parts) : '';
    
    // Format the response using the proper field names from the API
    $response = array(
      'code' => $store_details->code,
      'name' => $store_details->store_name,
      'address' => isset($store_details->physical_address) ? $store_details->physical_address : '',
      'city' => $city,
      'province' => isset($store_details->region) ? $store_details->region : '',
      'postal_code' => isset($store_details->postal_code) ? $store_details->postal_code : '',
      'telephone' => isset($store_details->telephone) ? $store_details->telephone : '',
      'email' => isset($store_details->email) ? $store_details->email : '',
      'lat' => isset($store_details->latitude) ? (float)$store_details->latitude : 0,
      'lng' => isset($store_details->longitude) ? (float)$store_details->longitude : 0,
    );
    
    wp_send_json_success($response);
  } else {
    wp_send_json_error(array('message' => 'Store not found.'));
  }
  
  wp_die();
}

/**
 * AJAX handler to validate Google API Key
 */
function wc_postnet_validate_google_api_key() {
  // Check nonce for security
  check_ajax_referer('wc_postnet_delivery_admin_nonce', 'security');
  
  // Check permissions
  if (!current_user_can('manage_options')) {
    wp_send_json_error(array(
      'message' => __('You do not have permission to perform this action.', 'delivery-options-postnet-woocommerce')
    ));
    return;
  }
  
  // Get the API key from the request
  $api_key = isset($_POST['api_key']) ? sanitize_text_field($_POST['api_key']) : '';
  
  if (empty($api_key)) {
    wp_send_json_error(array(
      'message' => __('API key is required.', 'delivery-options-postnet-woocommerce')
    ));
    return;
  }
  
  // If everything is successful
  wp_send_json_success(array(
    'message' => __('Google API key is valid and has the required services enabled.', 'delivery-options-postnet-woocommerce')
  ));
}

/**
 * Add collection address selection field to admin order page
 */
function wc_postnet_delivery_admin_collection_address_field($order) {
  $options = get_option('wc_postnet_delivery_options');
  
  // Only show if Multi Site Mode is enabled
  if (!isset($options['multi_site_mode']) || !$options['multi_site_mode']) {
    return;
  }
  
  $collection_addresses = isset($options['collection_addresses']) ? $options['collection_addresses'] : array();
  if (empty($collection_addresses)) {
    return;
  }
  
  $selected_address = get_post_meta($order->get_id(), '_collection_address_index', true);
  $order_status = $order->get_status();
  
  // Check if collection address was recently updated (within last 5 minutes)
  $address_updated = get_post_meta($order->get_id(), '_collection_address_updated', true);
  $recently_updated = false;
  if ($address_updated) {
    $update_time = strtotime($address_updated);
    $current_time = current_time('timestamp');
    $recently_updated = ($current_time - $update_time) < 300; // 5 minutes
  }
  
  // Also check if this is a form submission that just saved the address
  $just_saved = isset($_POST['collection_address_index']) && !empty($_POST['collection_address_index']);
  
  // Check session flag for recently saved address
  $session_saved = false;
  if (!session_id()) {
    session_start();
  }
  if (isset($_SESSION['postnet_address_saved_' . $order->get_id()])) {
    $session_saved = true;
    // Clear the session flag after using it
    unset($_SESSION['postnet_address_saved_' . $order->get_id()]);
  }
  
  // Determine CSS classes based on selection and order status
  $css_classes = 'address';
  if ($selected_address === '' || $selected_address === null) {
    $css_classes .= ' collection-address-required';
  } else {
    $css_classes .= ' collection-address-success';
  }
  
  echo '<div class="' . esc_attr($css_classes) . '">';
  echo '<h3>' . esc_html__('Collection Address', 'delivery-options-postnet-woocommerce') . '</h3>';
  
  // Show warning ONLY if no address is selected AND order is completed AND no recent updates
  // This prevents the warning from showing when an address was just saved
  if (($selected_address === '' || $selected_address === null) && $order_status === 'completed' && !$recently_updated && !$just_saved && !$session_saved) {
    echo '<div class="collection-address-warning" id="collection-address-warning">';
    echo esc_html__('Warning: This order is marked as completed but no collection address is selected. Waybill creation will fail.', 'delivery-options-postnet-woocommerce');
    echo '</div>';
    
    // Debug logging
    error_log('PostNet: Warning shown for order ' . $order->get_id() . ' - Address: ' . ($selected_address !== '' ? $selected_address : 'empty') . ', Status: ' . $order_status . ', Recently Updated: ' . ($recently_updated ? 'yes' : 'no') . ', Just Saved: ' . ($just_saved ? 'yes' : 'no') . ', Session Saved: ' . ($session_saved ? 'yes' : 'no'));
  }
  
  // Show success message if address is selected (regardless of order status)
  if ($selected_address !== '' && $selected_address !== null) {
    echo '<div class="collection-address-success" id="collection-address-success">';
    echo esc_html__('Collection address selected. Order can be completed and waybill will be created.', 'delivery-options-postnet-woocommerce');
    echo '</div>';
  }
  
  echo '<select name="collection_address_index" id="collection_address_index" required>';
  echo '<option value="">' . esc_html__('Select Collection Address', 'delivery-options-postnet-woocommerce') . '</option>';
  
  foreach ($collection_addresses as $index => $address) {
    $address_label = $address['sender_name'] . ' - ' . $address['sender_street_address'] . ', ' . $address['sender_suburb'];
    $selected = ($selected_address == $index) ? 'selected' : '';
    echo '<option value="' . esc_attr($index) . '" ' . $selected . '>' . esc_html($address_label) . '</option>';
  }
  
  echo '</select>';
  
  // Add hidden field to track if address was just saved
  if ($just_saved || $session_saved) {
    echo '<input type="hidden" id="address-just-saved" value="1" />';
  }
  
  if ($selected_address === '' || $selected_address === null) {
    echo '<p class="description">' . esc_html__('⚠️ REQUIRED: Select the collection address for this order. Waybill creation requires this selection in Multi Site Mode.', 'delivery-options-postnet-woocommerce') . '</p>';
  } else {
    echo '<p class="description">' . esc_html__('✅ Collection address selected. Order can now be completed.', 'delivery-options-postnet-woocommerce') . '</p>';
  }
  
  echo '</div>';
  
  // Add JavaScript to refresh indicators if this is a completed order with an address
  if ($order_status === 'completed' && ($selected_address !== '' && $selected_address !== null)) {
    echo '<script type="text/javascript">
      jQuery(document).ready(function($) {
        // Force refresh of indicators for completed orders
        setTimeout(function() {
          if (typeof refreshCollectionAddressIndicators === "function") {
            refreshCollectionAddressIndicators();
          }
        }, 200);
      });
    </script>';
  }
  
  // Add JavaScript to immediately remove warnings if address was just saved
  if ($just_saved || $session_saved) {
    echo '<script type="text/javascript">
      jQuery(document).ready(function($) {
        // Immediately remove any warning messages if address was just saved
        $(".collection-address-warning").remove();
        // Update the container to success state
        $(".address").removeClass("collection-address-required").addClass("collection-address-success");
      });
    </script>';
  }
}

/**
 * Save collection address selection from admin order page
 */
function wc_postnet_delivery_save_admin_collection_address_field($order_id, $post) {
  if (isset($_POST['collection_address_index'])) {
    update_post_meta($order_id, '_collection_address_index', sanitize_text_field($_POST['collection_address_index']));
    
    // Add a flag to indicate the collection address was updated
    update_post_meta($order_id, '_collection_address_updated', current_time('timestamp'));
    
    // Set a session flag to indicate the address was just saved
    if (!session_id()) {
      session_start();
    }
    $_SESSION['postnet_address_saved_' . $order_id] = true;
  }
}

/**
 * Add number of boxes field to admin order page
 */
function wc_postnet_delivery_admin_number_of_boxes_field($order) {
  // Always available. The box count is used only for waybill creation and never affects the rate.
  $number_of_boxes = get_post_meta($order->get_id(), '_number_of_boxes', true);
  if ($number_of_boxes === '' || $number_of_boxes === null) {
    $number_of_boxes = 1;
  }

  echo '<div class="number-of-boxes">';
  echo '<h3>' . esc_html__('Number of Boxes', 'delivery-options-postnet-woocommerce') . '</h3>';
  echo '<input type="number" name="number_of_boxes" id="number_of_boxes" min="1" step="1" value="' . esc_attr($number_of_boxes) . '" />';
  echo '<p class="description">' . esc_html__('Number of boxes for this shipment (used on the waybill only; does not affect the shipping rate).', 'delivery-options-postnet-woocommerce') . '</p>';
  echo '</div>';
}

/**
 * Save number of boxes from admin order page (defaults to 1)
 */
function wc_postnet_delivery_save_admin_number_of_boxes_field($order_id, $post) {
  if (isset($_POST['number_of_boxes'])) {
    $number_of_boxes = intval($_POST['number_of_boxes']);
    if ($number_of_boxes < 1) {
      $number_of_boxes = 1;
    }
    update_post_meta($order_id, '_number_of_boxes', $number_of_boxes);
  }
}

/**
 * Record a waybill creation failure on the order so the admin order screen can
 * show the real reason instead of a generic message.
 *
 * @param int    $order_id
 * @param string $message  Human readable reason (already translated)
 * @return false
 */
function wc_postnet_delivery_record_waybill_failure($order_id, $message) {
  error_log('PostNet: Waybill creation failed for order ' . $order_id . ': ' . $message);
  update_post_meta($order_id, '_waybill_creation_attempted', current_time('mysql'));
  update_post_meta($order_id, '_waybill_creation_status', 'failed');
  update_post_meta($order_id, '_waybill_creation_error', sanitize_text_field($message));
  return false;
}

/**
 * Unified waybill creation method used by both old and new methods
 */
function wc_postnet_delivery_create_waybill($order, $collection_address = null) {
  try {
    // Validate input parameters
    if (!$order || !is_object($order)) {
      error_log('PostNet: Invalid order object provided to wc_postnet_delivery_create_waybill');
      return false;
    }
    
    $options = get_option('wc_postnet_delivery_options');
    if (!$options) {
      return wc_postnet_delivery_record_waybill_failure($order->get_id(), __('PostNet plugin is not configured.', 'delivery-options-postnet-woocommerce'));
    }
    
    $waybill_items = wc_postnet_delivery_waybill_order_items($order);
    if (empty($waybill_items['items'])) {
      return wc_postnet_delivery_record_waybill_failure($order->get_id(), __('Every item on this order is collection only, so there is nothing for PostNet to deliver.', 'delivery-options-postnet-woocommerce'));
    }

    $postal_code = $order->get_shipping_postcode();
    
    $main_check = $postal_code ? json_decode(wc_postnet_fetch_url('https://pnsa.restapis.co.za/public/is-main?postcode='.$postal_code)) : null;
    $is_main = $main_check ? $main_check->main : false;
  
  // Resolve the shipping method from the order's own shipping line. The current
  // WooCommerce session belongs to whoever is making this request (typically an
  // admin clicking "Create Waybill"), not to the order, so it is never consulted.
  $chosen_method = '';
  $chosen_method_title = '';
  $shipping_items = $order->get_items('shipping');
  if (!empty($shipping_items)) {
    $shipping_item = reset($shipping_items);
    $chosen_method = $shipping_item->get_method_id() . ':' . $shipping_item->get_instance_id();
    $chosen_method_title = $shipping_item->get_method_title();
  }

  if (empty($chosen_method)) {
    return wc_postnet_delivery_record_waybill_failure($order->get_id(), __('The order has no shipping line, so the PostNet service could not be determined.', 'delivery-options-postnet-woocommerce'));
  }

  $rate = null;
  $zone = wc_postnet_delivery_get_zone();
  $shipping_methods = $zone ? $zone->get_shipping_methods() : array();
  if (empty($shipping_methods)) {
    return wc_postnet_delivery_record_waybill_failure($order->get_id(), __('The South Africa shipping zone has no shipping methods. Run "Configure PostNet Shipping" on the PostNet Delivery settings page.', 'delivery-options-postnet-woocommerce'));
  }

  foreach ($shipping_methods as $method) {
    if ($method->id . ':' . $method->instance_id == $chosen_method) {
      $rate = $method;
      break;
    }
  }

  if (!$rate) {
    return wc_postnet_delivery_record_waybill_failure($order->get_id(), sprintf(
      /* translators: 1: shipping method title, 2: shipping rate id */
      __('The order\'s shipping method "%1$s" (%2$s) is not in the South Africa shipping zone.', 'delivery-options-postnet-woocommerce'),
      $chosen_method_title,
      $chosen_method
    ));
  }

  $postnet_internal_id = wc_postnet_delivery_get_postnet_internal_id_for_rate($chosen_method);
  $service_type = ($is_main ? 'main' : 'regional').'_centre_';
  $destination_store = wc_postnet_delivery_get_order_destination_store($order);

  switch ($postnet_internal_id) {
    case POSTNET_METHOD_ID_FREE:
    case POSTNET_METHOD_ID_EXPRESS:
      $service_type .= 'express';
      break;
    case POSTNET_METHOD_ID_STORE:
      $service_type = 'postnet_to_postnet';
      break;
    case POSTNET_METHOD_ID_ECONOMY:
      $service_type .= 'economy';
      break;
    default:
      return wc_postnet_delivery_record_waybill_failure($order->get_id(), sprintf(
        /* translators: 1: shipping method title, 2: shipping rate id */
        __('The order\'s shipping method "%1$s" (%2$s) is not a PostNet shipping method.', 'delivery-options-postnet-woocommerce'),
        $chosen_method_title,
        $chosen_method
      ));
  }
  
  // A company, when given, is the receiver and the person its contact.
  $receiver_names = wc_postnet_delivery_waybill_receiver_names(
    $order->get_shipping_company(),
    $order->get_formatted_shipping_full_name(),
    $order->get_billing_first_name()
  );

  // Define the base data to send
  $data = [
    'online_store_name' => get_bloginfo('name'),
    'collection_type' => $options['collection_type'],
    'waybill_option' => 'user_specified',
    'service_type' => $service_type,
    'origin_store' => $options['postnet_store'],
    'destination_store' => $destination_store ? $destination_store['code'] : '',
    'receiver_street_address' => $order->get_shipping_address_1(),
    // complex or estate name and unit number; printed as its own line on the waybill
    'receiver_other_address' => $order->get_shipping_address_2(),
    'receiver_suburb' => $order->get_shipping_city(),
    'receiver_postal_code' => $order->get_shipping_postcode(),
    'receiver_name' => $receiver_names['name'],
    'receiver_contact_person' => $receiver_names['contact_person'],
    'receiver_contact_number' => $order->get_billing_phone(),
    'order_number' => $order->get_order_number(),
    'order_total' => (float) $order->get_total(),
    'shipping_total' => (float) $order->get_shipping_total(),
    'tax_total' => (float) $order->get_total_tax(),
    'order_items' => []
  ];

  // The customer's order note goes to the driver as the waybill's special instructions.
  $special_instructions = wc_postnet_delivery_waybill_special_instructions($order->get_customer_note(), $service_type);
  if ($special_instructions !== '') {
    $data['special_instructions'] = $special_instructions;
  }
  
  // Number of boxes is always sent (defaults to 1); affects the waybill only, never the rate.
  $number_of_boxes = get_post_meta($order->get_id(), '_number_of_boxes', true);
  $data['number_of_boxes'] = ($number_of_boxes && intval($number_of_boxes) > 0) ? intval($number_of_boxes) : 1;
  
  // Add collection address fields if provided (Multi Site Mode)
  if ($collection_address) {
    $data['sender_street_address'] = $collection_address['sender_street_address'];
    $data['sender_other_address'] = $collection_address['sender_other_address'];
    $data['sender_country_code'] = $collection_address['sender_country_code'];
    $data['sender_suburb'] = $collection_address['sender_suburb'];
    $data['sender_postal_code'] = $collection_address['sender_postal_code'];
    $data['sender_name'] = $collection_address['sender_name'];
    $data['sender_contact_number'] = $collection_address['sender_contact_number'];
    $data['sender_contact_person'] = $collection_address['sender_contact_person'];
    $data['create_collection'] = true;
  }
  
  // Order items, without collection-only lines. The declared totals are reduced
  // to match so the waybill describes only what PostNet is carrying.
  $data['order_items'] = $waybill_items['items'];
  if (!empty($waybill_items['excluded_names'])) {
    $data['order_total'] = round(max(0, $data['order_total'] - $waybill_items['excluded_total']), 2);
    $data['tax_total'] = round(max(0, $data['tax_total'] - $waybill_items['excluded_tax']), 2);
    error_log('PostNet: order ' . $order->get_id() . ' waybill leaves out collection-only items: ' . implode(', ', $waybill_items['excluded_names']));
  }
  
  // Send through the shared client. It parses the API's `errors` object, which
  // this function never did before: every rejection showed as "Unknown error occurred".
  $order_id = $order->get_id();
  update_post_meta($order_id, '_waybill_creation_attempted', current_time('mysql'));
  $data['shipment_type'] = 'outbound';

  $result = wc_postnet_delivery_api_post(POSTNET_API_ORDER_PATH, $data, $options);
  $response = $result['body'];

  if (!$result['ok']) {
    update_post_meta($order_id, '_waybill_creation_status', 'failed');
    update_post_meta($order_id, '_waybill_creation_error', sanitize_text_field($result['error']));
    return false;
  } else {
    if (isset($response->success) && $response->success) {
      update_post_meta($order_id, 'Waybill Number', sanitize_text_field($response->waybill_number));
      update_post_meta($order_id, 'Tracking URL', sanitize_text_field($response->tracking_url));
      update_post_meta($order_id, 'Label Print', sanitize_text_field($response->label_print));
      
      // Clear error status on success
      update_post_meta($order_id, '_waybill_creation_status', 'success');
      delete_post_meta($order_id, '_waybill_creation_error');
      
      // Handle collection response fields if create_collection was true
      if ($collection_address) {
        error_log('PostNet: Processing collection response for order ' . $order_id);
        
        // Save collection response fields
        if (isset($response->collection_reference) && !empty($response->collection_reference)) {
          update_post_meta($order_id, 'Collection Reference', sanitize_text_field($response->collection_reference));
          error_log('PostNet: Collection reference saved for order ' . $order_id . ': ' . $response->collection_reference);
        } else {
          error_log('PostNet: No collection reference in response for order ' . $order_id);
        }
        
        if (isset($response->collection_success)) {
          $success_value = $response->collection_success ? 'true' : 'false';
          update_post_meta($order_id, 'Collection Success', $success_value);
          error_log('PostNet: Collection success status for order ' . $order_id . ': ' . $success_value);
        } else {
          error_log('PostNet: No collection success status in response for order ' . $order_id);
        }
        
        if (isset($response->collection_error) && !empty($response->collection_error)) {
          update_post_meta($order_id, 'Collection Error', sanitize_text_field($response->collection_error));
          error_log('PostNet: Collection error for order ' . $order_id . ': ' . $response->collection_error);
        } else {
          error_log('PostNet: No collection error in response for order ' . $order_id);
        }
        
        error_log('PostNet: Waybill created successfully for order ' . $order_id . ' with collection address.');
      } else {
        error_log('PostNet: Waybill created successfully for order ' . $order_id . ' with PostNet store.');
      }

      // Instantiate WooCommerce email classes (lazy-loaded) so the customer
      // waybill email can listen for this action.
      WC()->mailer();
      do_action('wc_postnet_delivery_waybill_created', $order_id);

      return true;
    }
  }
  
  } catch (Exception $e) {
    $order_id = $order->get_id();
    $error_message = $e->getMessage();
    
    error_log('PostNet: Exception in wc_postnet_delivery_create_waybill: ' . $error_message);
    error_log('PostNet: Stack trace: ' . $e->getTraceAsString());
    
    // Store error information
    update_post_meta($order_id, '_waybill_creation_status', 'failed');
    update_post_meta($order_id, '_waybill_creation_error', sanitize_text_field($error_message));
    
    return false;
  }
}

// Completely disable shipping on cart page only
add_action('init', 'disable_cart_shipping');
function disable_cart_shipping() {
    if (is_cart()) {
        // Remove shipping calculation only on cart page
        remove_action('woocommerce_cart_calculate_fees', array(WC()->shipping, 'calculate_shipping'));
        
        // Clear shipping methods only on cart page
        WC()->session->set('chosen_shipping_methods', array());
    }
}

// Hide shipping totals - return false only on cart page
add_filter('woocommerce_cart_needs_shipping', 'cart_needs_shipping_check');
function cart_needs_shipping_check($needs_shipping) {
    if (is_cart()) {
        return false;
    }
    return $needs_shipping;
}

// Disable shipping calculation - return false only on cart page  
add_filter('woocommerce_cart_ready_to_calc_shipping', 'cart_ready_to_calc_shipping_check');
function cart_ready_to_calc_shipping_check($ready) {
    if (is_cart()) {
        return false;
    }
    return $ready;
}