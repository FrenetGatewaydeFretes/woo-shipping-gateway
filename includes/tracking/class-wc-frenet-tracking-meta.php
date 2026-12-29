<?php
/**
 * Standard names of the Frenet tracking code and link: mirror meta.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin reads and writes the tracking code and link in _frenet_tracking_code and _frenet_tracking_url. Every
 * write also goes to frenet_tracking_code and frenet_tracking_url, the names shared by the Frenet modules of the other
 * platforms.
 *
 * All four keys are protected meta, so they stay out of the "Custom fields" box of the order screen.
 */
class WC_Frenet_Tracking_Meta {

	const CODE    = '_frenet_tracking_code';
	const URL     = '_frenet_tracking_url';
	const MIRRORS = array(
		self::CODE => 'frenet_tracking_code',
		self::URL  => 'frenet_tracking_url',
	);

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'is_protected_meta', array( __CLASS__, 'protect' ), 10, 2 );
	}

	/**
	 * Sets a meta and its mirror, when it has one. An empty value removes both.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 * @param string   $value Value.
	 * @return void
	 */
	public static function update( WC_Order $order, $key, $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			self::delete( $order, $key );
			return;
		}
		$order->update_meta_data( $key, $value );
		if ( isset( self::MIRRORS[ $key ] ) ) {
			$order->update_meta_data( self::MIRRORS[ $key ], $value );
		}
	}

	/**
	 * Removes a meta and its mirror, when it has one.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 * @return void
	 */
	public static function delete( WC_Order $order, $key ) {
		$order->delete_meta_data( $key );
		if ( isset( self::MIRRORS[ $key ] ) ) {
			$order->delete_meta_data( self::MIRRORS[ $key ] );
		}
	}

	/**
	 * Keeps the tracking meta, with and without "_", out of the "Custom fields" box.
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $key       Meta key.
	 * @return bool
	 */
	public static function protect( $is_protected, $key ) {
		return $is_protected || in_array( $key, self::MIRRORS, true );
	}
}
