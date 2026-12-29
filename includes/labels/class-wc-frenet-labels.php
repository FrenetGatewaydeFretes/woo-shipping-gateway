<?php
/**
 * Bootstrap of the Frenet labels module.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Frenet labels (shipments) inside the official plugin: loads the classes and wires the hooks.
 * Nothing here touches the quote or the existing shipping method settings.
 */
require_once __DIR__ . '/class-wc-frenet-labels-compare.php';
require_once __DIR__ . '/class-wc-frenet-labels-nfe.php';
require_once __DIR__ . '/class-wc-frenet-labels-settings.php';
require_once __DIR__ . '/class-wc-frenet-labels-carriers.php';
require_once __DIR__ . '/class-wc-frenet-labels-api.php';
require_once __DIR__ . '/class-wc-frenet-labels-payload.php';
require_once __DIR__ . '/class-wc-frenet-labels-service.php';
require_once __DIR__ . '/class-wc-frenet-labels-dropoff.php';
require_once __DIR__ . '/class-wc-frenet-labels-admin.php';
require_once __DIR__ . '/class-wc-frenet-labels-setup.php';
require_once __DIR__ . '/class-wc-frenet-labels-auto.php';
require_once __DIR__ . '/class-wc-frenet-labels-products.php';
require_once dirname( __DIR__ ) . '/checkout/class-wc-frenet-br-document.php';
require_once dirname( __DIR__ ) . '/checkout/class-wc-frenet-field-map.php';
require_once dirname( __DIR__ ) . '/checkout/class-wc-frenet-checkout-fields.php';

require_once dirname( __DIR__ ) . '/tracking/class-wc-frenet-tracking-module.php';

WC_Frenet_Labels_Settings::init();
WC_Frenet_Checkout_Fields::init();
add_action( WC_Frenet_Labels_Service::POLL_HOOK, array( 'WC_Frenet_Labels_Service', 'poll' ), 10, 2 );
add_action( WC_Frenet_Labels_Service::RECOVER_HOOK, array( 'WC_Frenet_Labels_Service', 'recover' ), 10, 2 );
add_action(
	'rest_api_init',
	static function () {
		// NotificationUrl of "Adicionar saldo": Frenet credits the wallet itself; this only drops the cached balance.
		register_rest_route(
			'frenet/v1',
			'/deposit',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'permission_callback' => static function ( WP_REST_Request $request ) {
					$key = $request->get_query_params()['k'] ?? '';
					if ( is_string( $key ) && hash_equals( WC_Frenet_Labels_Settings::deposit_key(), $key ) ) {
						return true;
					}
					return new WP_Error( 'frenet_deposit_key', __( 'Invalid deposit notification key.', 'woo-shipping-gateway' ), array( 'status' => 403 ) );
				},
				'callback'            => static function () {
					WC_Frenet_Labels_Service::forget_wallet();
					return new WP_REST_Response( array( 'ok' => true ), 200 );
				},
			)
		);
	}
);
// Automatic shipments listen to order status changes on the storefront too, not only in the admin.
WC_Frenet_Labels_Auto::init();
if ( is_admin() ) {
	WC_Frenet_Labels_Admin::init();
	WC_Frenet_Labels_Setup::init();
	WC_Frenet_Labels_Products::init();
}
