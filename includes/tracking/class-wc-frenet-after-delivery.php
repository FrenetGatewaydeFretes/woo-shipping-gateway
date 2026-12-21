<?php
/**
 * After the delivery: moves the order from the exit status to the completion status.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Once the flow moves an order to the exit status (Frenet reported the delivery), the order goes to the completion
 * status right away or after the days set.
 *
 * Order meta (HPOS-safe, always through WC_Order):
 *   _frenet_delivered_at   when the package was delivered (date of the delivery event, else when the flow saw it)
 *   _frenet_complete_at    when the order goes from the exit status to the completion status
 */
class WC_Frenet_After_Delivery {

	const DELIVERED_AT = '_frenet_delivered_at';
	const COMPLETE_AT  = '_frenet_complete_at';
	const MAX_DAYS     = 90;
	const BATCH        = 50;

	/**
	 * Days after the delivery before the order goes to the completion status (0: right away).
	 *
	 * @return int
	 */
	public static function completion_days() {
		return self::days( WC_Frenet_Labels_Settings::get( 'flow_completion_days' ) );
	}

	/**
	 * Whole number of days between 0 and MAX_DAYS. Pure: unit tested.
	 *
	 * @param mixed $value Value typed or saved.
	 * @return int
	 */
	public static function days( $value ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( ! preg_match( '/^\d+$/', $value ) ) {
			return 0;
		}
		return min( self::MAX_DAYS, (int) $value );
	}

	/**
	 * When the package of an order was delivered: the date of its latest delivery event, or now when that date is
	 * unknown or in the future.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $now   Current time.
	 * @return int
	 */
	public static function delivery_time( WC_Order $order, $now ) {
		$events = (array) $order->get_meta( '_frenet_tracking_events' );
		foreach ( array_reverse( $events ) as $event ) {
			if ( is_array( $event ) && 'frenet-delivered' === WC_Frenet_Tracking::status_for_event( $event ) ) {
				$time = WC_Frenet_Tracking::event_time( (string) ( $event['date'] ?? '' ) );
				return $time > 0 && $time <= $now ? $time : $now;
			}
		}
		return $now;
	}

	/**
	 * The flow has just moved the order to the exit status: notes the delivery and completes the order now or schedules
	 * it.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function delivered( WC_Order $order ) {
		$now  = time();
		$at   = self::delivery_time( $order, $now );
		$days = self::completion_days();
		$order->update_meta_data( self::DELIVERED_AT, (string) $at );
		$order->delete_meta_data( self::COMPLETE_AT );
		if ( '' !== WC_Frenet_Status_Flow::completion() && $days > 0 ) {
			$order->update_meta_data( self::COMPLETE_AT, (string) ( $at + $days * DAY_IN_SECONDS ) );
		}
		$order->save();
		if ( '' !== WC_Frenet_Status_Flow::completion() && ( 0 === $days || $at + $days * DAY_IN_SECONDS <= $now ) ) {
			self::complete( $order );
		}
	}

	/**
	 * Moves the order from the exit status to the completion status and forgets the date it was waiting for.
	 *
	 * @param WC_Order $order Order.
	 * @return bool Whether the status changed.
	 */
	public static function complete( WC_Order $order ) {
		$days = self::completion_days();
		$note = 0 === $days
			? __( 'Order completed after the delivery.', 'woo-shipping-gateway' )
			/* translators: %d: number of days */
			: sprintf( _n( 'Order completed %d day after the delivery.', 'Order completed %d days after the delivery.', $days, 'woo-shipping-gateway' ), $days );
		$moved = WC_Frenet_Status_Flow::complete( $order, $note );
		if ( '' !== (string) $order->get_meta( self::COMPLETE_AT ) ) {
			$order->delete_meta_data( self::COMPLETE_AT );
			$order->save();
		}
		return $moved;
	}

	/**
	 * Hourly run, after the tracking check: completes the orders whose day came.
	 *
	 * @return array{completed: int}
	 */
	public static function cron() {
		$out = array(
			'completed' => 0,
		);
		if ( ! WC_Frenet_Status_Flow::on() ) {
			return $out;
		}
		$now = time();
		foreach ( self::orders( self::COMPLETE_AT, '<=', $now, self::BATCH ) as $order ) {
			$out['completed'] += self::complete( $order ) ? 1 : 0;
		}
		return $out;
	}

	/**
	 * Orders whose meta compares as given to a time, oldest first.
	 *
	 * @param string $key     Meta key.
	 * @param string $compare Comparison.
	 * @param int    $time    Time.
	 * @param int    $limit   Max orders.
	 * @return array<int, WC_Order>
	 */
	private static function orders( $key, $compare, $time, $limit ) {
		return array_filter(
			(array) wc_get_orders(
				array(
					'limit'      => (int) $limit,
					'type'       => 'shop_order',
					'status'     => array_keys( wc_get_order_statuses() ),
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- orders waiting for a step after the delivery.
						array(
							'key'     => $key,
							'value'   => (int) $time,
							'compare' => $compare,
							'type'    => 'NUMERIC',
						),
					),
					'orderby'    => 'date ID',
					'order'      => 'ASC',
				)
			),
			function ( $order ) {
				return $order instanceof WC_Order;
			}
		);
	}
}
