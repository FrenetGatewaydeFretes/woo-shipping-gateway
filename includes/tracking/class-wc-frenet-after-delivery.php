<?php
/**
 * After the delivery: moves the order from the exit status to the completion status and watches the tracking for a
 * return during the return period.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Once the flow moves an order to the exit status (Frenet reported the delivery), the order goes to the completion
 * status right away or after the days set, and, while "Returning" is automatic, the tracking stays checked for the days
 * of the return period: a return reported on the same tracking code then moves the order to "Returning" and the order
 * is no longer completed.
 *
 * Order meta (HPOS-safe, always through WC_Order):
 *   _frenet_delivered_at    when the package was delivered (date of the delivery event, else when the flow saw it)
 *   _frenet_complete_at     when the order goes from the exit status to the completion status
 *   _frenet_return_until    until when a return reported by the tracking moves the order to "Returning"
 *   _frenet_return_checked when the tracking was last checked during the return period
 */
class WC_Frenet_After_Delivery {

	const CRON         = 'woocommerce_frenet_after_delivery';
	const SCHEDULE     = 'woocommerce_frenet_after_delivery_schedule';
	const DELIVERED_AT = '_frenet_delivered_at';
	const COMPLETE_AT  = '_frenet_complete_at';
	const RETURN_UNTIL = '_frenet_return_until';
	const CHECKED_AT   = '_frenet_return_checked';
	const MAX_DAYS     = 90;
	const RETURN_DAYS  = 7;
	const CHECK_EVERY  = 21600;
	const BATCH        = 50;
	const TIME_LIMIT   = 20;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( self::CRON, array( __CLASS__, 'run' ) );
	}

	/**
	 * Hourly run of its own (scheduled while the automatic status is on, whatever the hourly tracking check): the step
	 * after the delivery, logged when it did something.
	 *
	 * @return array{completed: int, checked: int, closed: int}
	 */
	public static function run() {
		$out = self::cron();
		if ( $out['completed'] + $out['checked'] + $out['closed'] > 0 ) {
			WC_Frenet_Labels_Api::log( sprintf( 'After the delivery: %d orders completed, %d checked in the return period, %d return periods closed.', $out['completed'], $out['checked'], $out['closed'] ) );
		}
		return $out;
	}

	/**
	 * Days after the delivery before the order goes to the completion status (0: right away).
	 *
	 * @return int
	 */
	public static function completion_days() {
		return self::days( WC_Frenet_Labels_Settings::get( 'flow_completion_days' ) );
	}

	/**
	 * Days after the delivery while a return reported by the tracking moves the order to "Returning" (0: never).
	 *
	 * @return int
	 */
	public static function return_days() {
		return self::days( WC_Frenet_Labels_Settings::get( 'flow_return_days' ) );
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
	 * The flow has just moved the order to the exit status: notes the delivery, completes the order now or schedules
	 * it, and opens the return period.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function delivered( WC_Order $order ) {
		$now  = time();
		$at   = self::delivery_time( $order, $now );
		$days = self::completion_days();
		$back = self::return_days();
		$order->update_meta_data( self::DELIVERED_AT, (string) $at );
		$order->delete_meta_data( self::COMPLETE_AT );
		$order->delete_meta_data( self::RETURN_UNTIL );
		$order->delete_meta_data( self::CHECKED_AT );
		if ( '' !== WC_Frenet_Status_Flow::completion() && $days > 0 ) {
			$order->update_meta_data( self::COMPLETE_AT, (string) ( $at + $days * DAY_IN_SECONDS ) );
		}
		if ( $back > 0 && self::returns_on() && $at + $back * DAY_IN_SECONDS > $now ) {
			$order->update_meta_data( self::RETURN_UNTIL, (string) ( $at + $back * DAY_IN_SECONDS ) );
			$order->update_meta_data( self::CHECKED_AT, (string) $now );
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
	 * Whether the order is waiting for something after the delivery: its completion or the end of the return period.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function pending( WC_Order $order ) {
		return '' !== (string) $order->get_meta( self::COMPLETE_AT ) || self::watching( $order, time() );
	}

	/**
	 * Whether the return period of the order is still open.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $now   Current time.
	 * @return bool
	 */
	public static function watching( WC_Order $order, $now ) {
		return (int) $order->get_meta( self::RETURN_UNTIL ) > $now;
	}

	/**
	 * Whether a return reported by the tracking can move an order: "Returning" is on and automatic.
	 *
	 * @return bool
	 */
	public static function returns_on() {
		return WC_Frenet_Order_Statuses::automatic( WC_Frenet_Order_Statuses::RETURNING );
	}

	/**
	 * Whether a tracking event takes the order back to "Returning": the event is a return, "Returning" is on and
	 * automatic, the order is in the exit or completion status, nobody changed it by hand and its return period is
	 * still open.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $target Frenet status without "wc-".
	 * @return bool
	 */
	public static function returned( WC_Order $order, $target ) {
		if ( WC_Frenet_Order_Statuses::RETURNING !== WC_Frenet_Order_Statuses::with_prefix( (string) $target ) || ! self::returns_on() ) {
			return false;
		}
		return self::watchable( $order ) && self::watching( $order, time() );
	}

	/**
	 * Whether a return could still move the order: it is in the exit or completion status and nobody changed it by hand.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function watchable( WC_Order $order ) {
		$after = array_filter( array( WC_Frenet_Status_Flow::exit_status(), WC_Frenet_Status_Flow::completion() ) );
		return in_array( $order->get_status(), $after, true ) && ! WC_Frenet_Status_Flow::manual( $order );
	}

	/**
	 * The order went back to "Returning": it is no longer completed nor watched.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function stop( WC_Order $order ) {
		$order->delete_meta_data( self::COMPLETE_AT );
		$order->delete_meta_data( self::RETURN_UNTIL );
		$order->delete_meta_data( self::CHECKED_AT );
		$order->save();
	}

	/**
	 * Step after the delivery: completes the orders whose day came, checks the tracking of the orders in their return
	 * period (each one at most every CHECK_EVERY seconds, the ones checked longest ago first) and closes the return
	 * periods that ended or whose order a return can no longer move. BATCH orders at most of each, and no tracking check
	 * starts after TIME_LIMIT seconds: the orders left keep their turn for the next run.
	 *
	 * @return array{completed: int, checked: int, closed: int}
	 */
	public static function cron() {
		$out = array(
			'completed' => 0,
			'checked'   => 0,
			'closed'    => 0,
		);
		if ( ! WC_Frenet_Status_Flow::on() ) {
			return $out;
		}
		$now      = time();
		$deadline = microtime( true ) + self::TIME_LIMIT;
		foreach ( self::orders( array( self::clause( self::COMPLETE_AT, '<=', $now ) ) ) as $order ) {
			$out['completed'] += self::complete( $order ) ? 1 : 0;
		}
		$due = array(
			'relation' => 'AND',
			self::clause( self::RETURN_UNTIL, '>', $now ),
			'checked'  => self::clause( self::CHECKED_AT, '<=', $now - self::CHECK_EVERY ),
		);
		foreach ( self::returns_on() ? self::orders( $due, array( 'checked' => 'ASC' ) ) : array() as $order ) {
			if ( ! self::watchable( $order ) ) {
				self::close( $order );
				++$out['closed'];
				continue;
			}
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			$order->update_meta_data( self::CHECKED_AT, (string) $now );
			$order->save();
			WC_Frenet_Tracking::sync( $order );
			++$out['checked'];
		}
		foreach ( self::orders( array( self::clause( self::RETURN_UNTIL, '<=', $now ) ) ) as $order ) {
			self::close( $order );
			++$out['closed'];
		}
		return $out;
	}

	/**
	 * Ends the return period of the order.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private static function close( WC_Order $order ) {
		$order->delete_meta_data( self::RETURN_UNTIL );
		$order->delete_meta_data( self::CHECKED_AT );
		$order->save();
	}

	/**
	 * Meta condition comparing a time saved in the order to a time.
	 *
	 * @param string $key     Meta key.
	 * @param string $compare Comparison.
	 * @param int    $time    Time.
	 * @return array{key: string, value: int, compare: string, type: string}
	 */
	private static function clause( $key, $compare, $time ) {
		return array(
			'key'     => $key,
			'value'   => (int) $time,
			'compare' => $compare,
			'type'    => 'NUMERIC',
		);
	}

	/**
	 * BATCH orders matching the meta conditions, oldest first unless an order is given.
	 *
	 * @param array<int|string, mixed>     $meta    Meta conditions, as in "meta_query".
	 * @param string|array<string, string> $orderby Order of the orders.
	 * @return array<int, WC_Order>
	 */
	private static function orders( array $meta, $orderby = 'date ID' ) {
		return array_filter(
			(array) WC_Frenet_Order_Query::find(
				array(
					'limit'   => self::BATCH,
					'type'    => 'shop_order',
					'status'  => array_keys( wc_get_order_statuses() ),
					'orderby' => $orderby,
					'order'   => 'ASC',
				),
				$meta
			),
			function ( $order ) {
				return $order instanceof WC_Order;
			}
		);
	}
}
