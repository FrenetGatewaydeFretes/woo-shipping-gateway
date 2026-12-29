<?php
/**
 * Standard names of the Frenet tracking code and link: mirror meta and backfill of old orders.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * The plugin reads and writes the tracking code and link in _frenet_tracking_code and _frenet_tracking_url. Every
 * write also goes to frenet_tracking_code and frenet_tracking_url, the names shared by the Frenet modules of the other
 * platforms.
 *
 * All four keys are protected meta, so they stay out of the "Custom fields" box of the order screen. Orders saved by
 * 3.0 and 3.1 get the mirror meta in the background, in batches of Action Scheduler.
 */
class WC_Frenet_Tracking_Meta {

	const CODE    = '_frenet_tracking_code';
	const URL     = '_frenet_tracking_url';
	const MIRRORS = array(
		self::CODE => 'frenet_tracking_code',
		self::URL  => 'frenet_tracking_url',
	);
	const HOOK    = 'woocommerce_frenet_tracking_mirror';
	const STATE   = 'woocommerce_frenet_tracking_mirror';
	const GROUP   = 'woo-shipping-gateway';
	const BATCH   = 50;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'is_protected_meta', array( __CLASS__, 'protect' ), 10, 2 );
		add_action( self::HOOK, array( __CLASS__, 'backfill' ) );
		add_action( 'init', array( __CLASS__, 'schedule_backfill' ), 20 );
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
	 * Copies the tracking code and link to their mirror meta, without saving the order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool Whether a mirror changed.
	 */
	public static function mirror( WC_Order $order ) {
		$changed = false;
		foreach ( self::MIRRORS as $key => $mirror ) {
			$has  = $order->meta_exists( $key );
			$want = $has ? (string) $order->get_meta( $key ) : null;
			$now  = $order->meta_exists( $mirror ) ? (string) $order->get_meta( $mirror ) : null;
			if ( $want === $now ) {
				continue;
			}
			if ( $has ) {
				$order->update_meta_data( $mirror, $want );
			} else {
				$order->delete_meta_data( $mirror );
			}
			$changed = true;
		}
		return $changed;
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

	/**
	 * Queues the backfill of the mirror meta once, after the plugin is updated.
	 *
	 * @return void
	 */
	public static function schedule_backfill() {
		if ( 'done' === get_option( self::STATE ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( did_action( 'action_scheduler_init' ) && ! as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
				as_enqueue_async_action( self::HOOK, array(), self::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Copies the code and link of one batch of old orders to the mirror meta and queues the next batch, until no order
	 * is left.
	 *
	 * @return void
	 */
	public static function backfill() {
		$orders  = self::unmirrored( self::BATCH );
		$changed = false;
		foreach ( $orders as $order ) {
			if ( $order instanceof WC_Order && self::mirror( $order ) ) {
				$order->save_meta_data();
				$changed = true;
			}
		}
		if ( ! $changed || count( $orders ) < self::BATCH ) {
			update_option( self::STATE, 'done', true );
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP );
			return;
		}
		wp_schedule_single_event( time(), self::HOOK );
	}

	/**
	 * Orders with a tracking code or link whose mirror meta is missing, oldest first.
	 *
	 * @param int $limit Max orders.
	 * @return array<int, WC_Order>
	 */
	public static function unmirrored( $limit ) {
		$missing = array( 'relation' => 'OR' );
		foreach ( self::MIRRORS as $key => $mirror ) {
			$missing[] = array(
				'relation' => 'AND',
				array(
					'key'     => $key,
					'compare' => 'EXISTS',
				),
				array(
					'key'     => $mirror,
					'compare' => 'NOT EXISTS',
				),
			);
		}
		return (array) WC_Frenet_Order_Query::find(
			array(
				'limit'   => (int) $limit,
				'type'    => 'shop_order',
				'status'  => 'any',
				'orderby' => 'ID',
				'order'   => 'ASC',
			),
			$missing
		);
	}
}
