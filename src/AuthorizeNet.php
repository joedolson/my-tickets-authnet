<?php
/**
 * My Tickets: Authorize.net payment gateway
 *
 * @package     My Tickets: Authorize.net
 * @author      Joe Dolson
 * @copyright   2014-2026 Joe Dolson
 * @license     GPL-2.0+
 *
 * @wordpress-plugin
 * Plugin Name: My Tickets: Authorize.net
 * Plugin URI: https://www.joedolson.com/my-tickets/add-ons/
 * Description: Add support for the Authorize.net payment gateway to My Tickets.
 * Author: Joe Dolson
 * Author URI: https://www.joedolson.com
 * Text Domain: my-tickets-authnet
 * License:     GPL-2.0+
 * License URI: http://www.gnu.org/license/gpl-2.0.txt
 * Domain Path: lang
 * Version:     1.3.2
 * Requires Plugins: my-tickets
 */

/*
	Copyright 2014-2026  Joe Dolson (email : joe@joedolson.com)

	This program is free software; you can redistribute it and/or modify
	it under the terms of the GNU General Public License as published by
	the Free Software Foundation; either version 2 of the License, or
	(at your option) any later version.

	This program is distributed in the hope that it will be useful,
	but WITHOUT ANY WARRANTY; without even the implied warranty of
	MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
	GNU General Public License for more details.

	You should have received a copy of the GNU General Public License
	along with this program; if not, write to the Free Software
	Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
*/

global $amt_version;
$amt_version = '1.3.2';

require_once __DIR__ . '/mta-payment.php';

add_action( 'init', 'mta_load_textdomain' );
/**
 * Load internationalization.
 */
function mta_load_textdomain() {
	load_plugin_textdomain( 'my-tickets-authnet', false, dirname( plugin_basename( __FILE__ ) ) . '/lang' );
}

// The URL of the site with EDD installed.
define( 'EDD_MTA_STORE_URL', 'https://www.joedolson.com' );

if ( ! class_exists( 'EDD_SL_Plugin_Updater' ) ) {
	// load our custom updater if it doesn't already exist.
	include __DIR__ . '/updates/EDD_SL_Plugin_Updater.php';
}

// retrieve our license key from the DB.
$license_key = trim( get_option( 'mta_license_key' ) );
// setup the updater.

if ( class_exists( 'EDD_SL_Plugin_Updater' ) ) { // prevent fatal error if doesn't exist for some reason.
	$edd_updater = new EDD_SL_Plugin_Updater(
		EDD_MTA_STORE_URL,
		__FILE__,
		array(
			'version' => $amt_version, // current version number.
			'license' => $license_key, // license key (use above to retrieve from DB).
			'item_id' => 5733, // ID of this plugin.
			'author'  => 'Joe Dolson', // author of this plugin.
			'url'     => home_url(),
		)
	);
}

add_filter( 'mt_setup_gateways', 'mt_setup_authnet', 10, 1 );
/**
 * Setup the Authorize.net gateway settings.
 *
 * @param array $gateways Existing gateways.
 *
 * @return array
 */
function mt_setup_authnet( $gateways ) {
	// this key is how the gateway will be referenced in all contexts.
	$gateways['authorizenet'] = array(
		'label'  => __( 'Authorize.net', 'my-tickets-authnet' ),
		'fields' => array(
			'api' => __( 'API Login ID', 'my-tickets-authnet' ),
			'key' => __( 'Transaction Key', 'my-tickets-authnet' ),
		),
	);

	return $gateways;
}

add_filter( 'mt_shipping_fields', 'mt_authnet_shipping_fields', 10, 2 );
/**
 * Process the shipping fields to match the Auth.net format.
 *
 * @param string $form Purchase form.
 * @param string $gateway Current gateway.
 *
 * @return string
 */
function mt_authnet_shipping_fields( $form, $gateway ) {
	if ( 'authorizenet' === $gateway ) {
		$search  = array(
			'mt_shipping_street',
			'mt_shipping_street2',
			'mt_shipping_city',
			'mt_shipping_state',
			'mt_shipping_country',
			'mt_shipping_code',
		);
		$replace = array(
			'x_ship_to_address',
			'x_shipping_street2',
			'x_ship_to_city',
			'x_ship_to_state',
			'x_ship_to_country',
			'x_ship_to_zip',
		);

		return str_replace( $search, $replace, $form );
	}

	return $form;
}

register_activation_hook( __FILE__, 'mta_install' );

/**
 * Install My Tickets Authorize.net
 */
function mta_install() {
	wp_schedule_event( time() + 300, 'five_minutes', 'mta_authnet_cron' );
}

add_action( 'mta_authnet_cron', 'mta_process_cron' );
/**
 * Cron job to process authnet updates.
 */
function mta_process_cron() {
	$args       = array(
		'post_type'   => 'mt-payments',
		'numberposts' => 50,
		'fields'      => 'ids',
		'post_status' => 'any',
		'meta_query'  => array(
			array(
				'key'     => '_data_cleaned',
				'compare' => 'NOT EXISTS',
			),
		),
	);
	$items      = get_posts( $args );
	$data_found = ( count( $items ) > 0 ) ? true : false;
	if ( ! $data_found ) {
		wp_clear_scheduled_hook( 'mta_authnet_cron' );
	}
	if ( $items ) {
		foreach ( $items as $post_id ) {
			mta_remove_card_data( $post_id );
		}
	}
}

/**
 * Add custom cron interval for 5 minutes.
 *
 * @param array $schedules Default array of schedules.
 *
 * @return array
 */
function mta_add_cron_interval( $schedules ) {
	$schedules['five_minutes'] = array(
		'interval' => 300,
		'display'  => esc_html__( 'Every Five Minutes', 'my-tickets-authnet' ),
	);
	return $schedules;
}
add_filter( 'cron_schedules', 'mta_add_cron_interval' );

/**
 * Error logging stored provided credit cards. This routine removes them from the database.
 *
 * @param int $post_id Post ID.
 */
function mta_remove_card_data( $post_id ) {
	$logs = get_post_meta( $post_id, '_error_log', false );
	foreach ( $logs as $log ) {
		$continue = false;
		$data     = is_array( $log ) ? $log[3] : false;
		if ( is_array( $data ) ) {
			// If record has a card number set, remove it.
			if ( isset( $data['card-number'] ) && ! empty( $data['card-number'] ) ) {
				$data['card-number'] = '';
				$continue            = true;
			}
			if ( isset( $data['card-cvc'] ) && ! empty( $data['card-cvc'] ) ) {
				$data['card-cvc'] = '';
				$continue         = true;
			}
			if ( $continue ) {
				$prev_log = $log;
				$log[3]   = $data;
				update_post_meta( $post_id, '_error_log', $log, $prev_log );
			}
		}
	}
	update_post_meta( $post_id, '_data_cleaned', 'true' );
}

add_filter( 'mt_format_transaction', 'mt_authnet_transaction', 10, 2 );
/**
 * Customize transaction data from gateway.
 *
 * @param array  $transaction Transaction data.
 * @param string $gateway current gateway.
 *
 * @return array
 */
function mt_authnet_transaction( $transaction, $gateway ) {
	if ( 'authorizenet' === $gateway ) {
		// alter return value if desired.
	}

	return $transaction;
}

add_filter( 'mt_response_messages', 'mt_authnet_messages', 10, 2 );
/**
 * Feeds custom response messages to return page (cart)
 *
 * @param string $message Response from gateway.
 * @param string $code Coded response.
 *
 * @return string message.
 */
function mt_authnet_messages( $message, $code ) {
	if ( isset( $_GET['gateway'] ) && 'authorizenet' === $_GET['gateway'] ) {
		$options = array_merge( mt_default_settings(), get_option( 'mt_settings' ) );
		if ( 1 === (int) $code || 'thanks' === $code ) {
			$receipt_id     = wp_strip_all_tags( sanitize_text_field( $_GET['receipt_id'] ) );
			$transaction_id = wp_strip_all_tags( sanitize_text_field( $_GET['transaction_id'] ) );
			$receipt        = esc_url( add_query_arg( array( 'receipt_id' => $receipt_id ), get_permalink( $options['mt_receipt_page'] ) ) );
			// Translators: Transaction ID, URL to receipt.
			return sprintf( __( 'Thank you for your purchase! Your Authorize.net transaction id is: #%1$s. <a href="%2$s">View your receipt</a>', 'my-tickets-authnet' ), $transaction_id, $receipt );
		} else {
			// Translators: error message from Authorize.net.
			return sprintf( __( 'Sorry, an error occurred: %s', 'my-tickets-authnet' ), '<strong>' . esc_html( $_GET['response_reason_text'] ) . '</strong>' );
		}
	}

	return $message;
}

add_filter( 'mt_gateway', 'mt_gateway_authorizenet', 10, 3 );
/**
 * Generates purchase form to be displayed under shopping cart confirmation.
 *
 * @param string $form Purchase form.
 * @param string $gateway name of gateway.
 * @param array  $args data for current cart.
 *
 * @return string updated form.
 */
function mt_gateway_authorizenet( $form, $gateway, $args ) {
	if ( 'authorizenet' === $gateway ) {
		$options    = array_merge( mt_default_settings(), get_option( 'mt_settings' ) );
		$payment_id = $args['payment'];
		$amount     = $args['total'];
		$handling   = mt_get_cart_handling( $options, $gateway );
		$shipping   = ( 'postal' === $args['method'] ) ? $options['mt_shipping'] : 0;
		$total      = ( $amount + $handling + $shipping );
		$form       = mt_authnet_form( $payment_id, $total, $args );
		$form      .= apply_filters( 'mt_authnet_form', '', $gateway, $args );
	}

	return $form;
}

add_action( 'mt_license_fields', 'mta_license_field' );
/**
 * Insert license key field onto license keys page.
 *
 * @param string $fields Existing fields.
 *
 * @return string
 */
function mta_license_field( $fields ) {
	$field  = 'mta_license_key';
	$active = ( 'valid' === get_option( 'mta_license_key_valid' ) ) ? ' <span class="license-activated">(active)</span>' : '';
	$name   = __( 'My Tickets: Authorize.net', 'my-tickets-authnet' );
	return $fields . "
	<p class='license'>
		<label for='$field'>$name$active</label><br/>
		<input type='text' name='$field' id='$field' class='widefat mt-license' value='" . esc_attr( trim( get_option( $field ) ) ) . "' />
	</p>";
}

add_action( 'mt_save_license', 'mta_save_license', 10, 2 );
/**
 * Save license key.
 *
 * @param string $response Other message responses.
 * @param array  $post POST data.
 *
 * @return string
 */
function mta_save_license( $response, $post ) {
	$field  = 'mta_license_key';
	$verify = mt_verify_key( $field, 5733, EDD_MTA_STORE_URL, 'My Tickets: Authorize.net' );
	$verify = ( $verify ) ? "<li>$verify</li>" : '';

	return $response . $verify;
}

if ( 'true' === get_option( 'mta_license_key_valid' ) || 'valid' === get_option( 'mta_license_key_valid' ) ) {
	/**
	 * Exists and returns true if plugin is licensed.
	 *
	 * @return true
	 */
	function mta_valid() {
		return true;
	}
} else {
	add_action( 'admin_notices', 'mta_licensed' );
}

/**
 * Display admin notice if license not provided.
 */
function mta_licensed() {
	global $current_screen;
	if ( stripos( $current_screen->id, 'my-tickets' ) ) {
		// Translators: Settings page URL.
		$message = sprintf( __( "Please <a href='%s'>enter your My Tickets: Authorize.net license key</a> to be eligible for support.", 'my-tickets-authnet' ), admin_url( 'admin.php?page=my-tickets#mta_license_key' ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		} else {
			echo "<div class='error'><p>$message</p></div>";
		}
	}
}

add_action( 'admin_notices', 'mta_requires_ssl' );
/**
 * Authorize.net only functions under SSL. Notify user that this is required.
 */
function mta_requires_ssl() {
	global $current_screen;
	if ( stripos( $current_screen->id, 'my-tickets' ) ) {
		if ( 0 === stripos( home_url(), 'https' ) ) {
			return;
		} else {
			echo '<div class="error"><p>' . __( 'Authorize.net requires an SSL Certificate. Please switch your site to HTTPS. <a href="https://websitesetup.org/http-to-https-wordpress/">How to switch WordPress to HTTPS</a>', 'my-tickets-authnet' ) . '</p></div>';
		}
	}
}

/**
 * Get currencies supported by gateway.
 */
function mt_authnet_supported() {
	return array( 'USD', 'CAD', 'GBP', 'EUR', 'AUD', 'NZD' );
}

add_filter( 'mt_currencies', 'mt_authnet_currencies', 10, 1 );
/**
 * Parse currency information from base set.
 *
 * @param array $currencies All currencies.
 *
 * @return array
 */
function mt_authnet_currencies( $currencies ) {
	$options     = ( ! is_array( get_option( 'mt_settings' ) ) ) ? array() : get_option( 'mt_settings' );
	$defaults    = mt_default_settings();
	$options     = array_merge( $defaults, $options );
	$mt_gateways = $options['mt_gateway'];

	if ( is_array( $mt_gateways ) && in_array( 'authorizenet', $mt_gateways, true ) ) {
		$authnet = mt_authnet_supported();
		$return  = array();
		foreach ( $authnet as $currency ) {
			$keys = array_keys( $currencies );
			if ( in_array( $currency, $keys, true ) ) {
				$return[ $currency ] = $currencies[ $currency ];
			}
		}

		return $return;
	}

	return $currencies;
}

/**
 * Set up form for making a Authorize.net payment via AIM.
 *
 * @param integer $payment_id ID for this payment.
 * @param float   $total Total amount of payment.
 * @param array   $args Payment arguments.
 *
 * @return string
 */
function mt_authnet_form( $payment_id, $total, $args ) {
	$year  = date( 'Y' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
	$years = '';
	for ( $i = 0; $i < 20; $i++ ) {
		$years .= "<option value='$year'>$year</option>";
		++$year;
	}
	$nonce = wp_create_nonce( 'my-tickets-authnet' );
	$form  = "
	<div class='payment-errors' aria-live='assertive'></div>
	<form action='' method='POST' id='my-tickets-authnet-payment-form'>
		<input type='hidden' name='_wp_authnet_nonce' value='$nonce' />
		<input type='hidden' name='_mt_action' value='authnet' />
		<div class='card section'>
		<fieldset>
			<legend>" . __( 'Credit Card Details', 'my-tickets-authnet' ) . "</legend>
			<div class='card fields'>
				<div class='form-row'>
					<label for='mt-card-name'>" . __( 'Name on card', 'my-tickets-authnet' ) . '</label>
					<input type="text" id="mt-card-name" size="20" autocomplete="cc-name" class="card-name" name="mt-card-name" />
				</div>
				<div class="form-row">
					<label for="mt-cc-number">' . __( 'Credit Card Number', 'my-tickets-authnet' ) . '</label>
					<input type="text" id="mt-cc-number" size="20" autocomplete="cc-number" class="card-number cc-num" name="card-number" />
				</div>
				<div class="form-row">
					<label for="cvc">' . __( 'CVC', 'my-tickets-authnet' ) . '</label>
					<input type="text" size="4" autocomplete="off" class="card-cvc cc-cvc" name="card-cvc" id="cvc" />
				</div>
				<div class="form-row">
				<fieldset>
					<legend>' . __( 'Expiration (MM/YY)', 'my-tickets-authnet' ) . '</legend>
					<label for="expiry-month" class="screen-reader-text">' . __( 'Expiration month', 'my-tickets-authnet' ) . '</label>
					<select autocomplete="cc-exp-month" class="card-expiry-month" id="expiry-month" name="expiry-month">
						<option value="01">01</option>
						<option value="02">02</option>
						<option value="03">03</option>
						<option value="04">04</option>
						<option value="05">05</option>
						<option value="06">06</option>
						<option value="07">07</option>
						<option value="08">08</option>
						<option value="09">09</option>
						<option value="10">10</option>
						<option value="11">11</option>
						<option value="12">12</option>
					</select>
					<span> / </span>
					<label for="expiry-year" class="screen-reader-text">' . __( 'Expiration year', 'my-tickets-authnet' ) . '</label>
					<select autocomplete="cc-exp-year" class="card-expiry-year" id="expiry-year" name="expiry-year">
						' . $years . '
					</select>
				</fieldset>
				</div>
			</div>
		</fieldset>
		</div>
		<div class="address section">
		<fieldset>
		<legend>' . __( 'Billing Address', 'my-tickets-authnet' ) . '</legend>
			<div class="card fields">
				<div class="form-row">
					<label for="address1">' . __( 'Address (1)', 'my-tickets-authnet' ) . '</label>
					<input type="text" autocomplete="billing address-line1" id="address1" name="card_address" class="card-address" />
				</div>
				<div class="form-row">
					<label for="address2">' . __( 'Address (2)', 'my-tickets-authnet' ) . '</label>
					<input type="text" autocomplete="billing address-line2" id="address2" name="card_address_2" class="card-address-2" />
				</div>
				<div class="form-row">
					<label for="card_city">' . __( 'City', 'my-tickets-authnet' ) . '</label>
					<input type="text" autocomplete="billing address-level2" id="card_city" name="card_city" class="card-city" />
				</div>
				<div class="form-row">
					<label for="card_zip">' . __( 'Zip / Postal Code', 'my-tickets-authnet' ) . '</label>
					<input type="text" autocomplete="billing postal-code" id="card_zip" name="card_zip" class="card-zip" />
				</div>
				<div class="form-row">
					<label for="card_country">' . __( 'Country', 'my-tickets-authnet' ) . '</label>
					<input type="text" autocomplete="billing country" id="card_country" name="card_country" class="card-country" />
				</div>
				<div class="form-row">
					<label for="card_state">' . __( 'State', 'my-tickets-authnet' ) . '</label>
					<input type="text" autocomplete="billing address-level1" id="card_state" name="card_state" class="card-state" />
				</div>
			</div>
		</fieldset>
		</div>';
	$form .= "<input type='hidden' name='payment_id' value='" . esc_attr( $payment_id ) . "' />
	<input type='hidden' name='amount' value='" . esc_attr( $total ) . "' />";
	$form .= mt_render_field( 'address', 'authnet' );
	$form .= "<input type='submit' name='authnet_submit' id='mt-authnet-submit' class='button' value='" . esc_attr( apply_filters( 'mt_gateway_button_text', __( 'Pay Now', 'my-tickets-authnet' ), 'authnet' ) ) . "' />";
	$form .= apply_filters( 'mt_authnet_form', '', 'authnet', $args );
	$form .= '</form>';

	return $form;
}

/**
 * Set cURL to use SSL version supporting TLS 1.2
 *
 * @param object $handle CURL object.
 */
function mta_http_api_curl( $handle ) {
	curl_setopt( $handle, CURLOPT_SSLVERSION, 6 );
}
add_action( 'http_api_curl', 'mta_http_api_curl' );

add_action( 'wp_enqueue_scripts', 'mta_public_enqueue_scripts' );
/**
 * Enqueue public-facing scripts and styles. Localize scripts.
 */
function mta_public_enqueue_scripts() {
	global $amt_version;
	if ( SCRIPT_DEBUG ) {
		$amt_version = $amt_version . '-' . wp_rand( 10000, 99999 );
	}
	$payments_url = plugins_url( 'js/jquery.payment.js', __FILE__ );
	wp_enqueue_script( 'mt.payments', $payments_url, array( 'jquery' ), $amt_version );
	wp_enqueue_script( 'mta', plugins_url( 'js/mta.js', __FILE__ ), array( 'mt.payments' ), $amt_version, true );
	wp_enqueue_style( 'mta.css', plugins_url( 'css/style.css', __FILE__ ), array(), $amt_version );
}
