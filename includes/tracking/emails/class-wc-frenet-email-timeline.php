<?php
/**
 * Delivery timeline of the Frenet status e-mails.
 *
 * @package woo-shipping-gateway
 */

use Automattic\WooCommerce\Internal\Email\EmailColors;

defined( 'ABSPATH' ) || exit;

/**
 * Steps of the order from its posting to the delivery, painted as they are done, in the colors of the store's e-mails.
 */
class WC_Frenet_Email_Timeline {

	const DONE  = 'done';
	const TODO  = 'todo';
	const ALERT = 'alert';

	/**
	 * Status the timeline of an order shows: exactly its own, with Completed, the exit and the completion status as
	 * Delivered.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function status( WC_Order $order ) {
		$status = $order->get_status();
		return in_array( $status, array( 'completed', WC_Frenet_Status_Flow::exit_status(), WC_Frenet_Status_Flow::completion() ), true ) ? WC_Frenet_Order_Statuses::DELIVERED : $status;
	}

	/**
	 * Steps of the order from its posting to the delivery for an e-mail of the given status; none before it is posted.
	 *
	 * @param string                $status  Status with or without "wc-".
	 * @param WC_Order|null         $order   Order.
	 * @param array<string, string> $palette Colors from palette(), when the caller already has them.
	 * @return array<int, array{label: string, icon: string, state: string}>
	 */
	public static function steps( $status, $order, $palette = array() ) {
		$slug = WC_Frenet_Order_Statuses::with_prefix( $status );
		$step = WC_Frenet_Order_Statuses::STEPS[ $slug ] ?? 0;
		if ( $step < WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::POSTED ] ) {
			return array();
		}
		$problem = in_array( $slug, WC_Frenet_Order_Statuses::NOT_PAID, true );
		$mile    = $order instanceof WC_Order && $step >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::RETURNING ] ? self::last_mile( $order ) : '';
		$near    = in_array( $slug, array( WC_Frenet_Order_Statuses::DELIVERING, WC_Frenet_Order_Statuses::PICKUP, WC_Frenet_Order_Statuses::DELIVERED ), true ) || '' !== $mile;
		$pickup  = WC_Frenet_Order_Statuses::PICKUP === $slug || 'pickup' === $mile;
		$labels  = WC_Frenet_Order_Statuses::labels();
		$steps   = array(
			array( _x( 'Shipped', 'Delivery timeline', 'woo-shipping-gateway' ), 'box', true ),
			array( _x( 'In transit', 'Delivery timeline', 'woo-shipping-gateway' ), 'truck', $step >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::TRANSIT ] ),
			$pickup
				? array( _x( 'Awaiting pickup', 'Delivery timeline', 'woo-shipping-gateway' ), 'store', true )
				: array( _x( 'Out for delivery', 'Delivery timeline', 'woo-shipping-gateway' ), 'pin', $near ),
			$problem
				? array( $labels[ $slug ], 'alert', null )
				: array( _x( 'Delivered', 'Delivery timeline', 'woo-shipping-gateway' ), 'home', WC_Frenet_Order_Statuses::DELIVERED === $slug ),
		);
		$tones   = $palette ? $palette : self::palette();
		$out     = array();
		foreach ( $steps as $item ) {
			$state = null === $item[2] ? self::ALERT : ( $item[2] ? self::DONE : self::TODO );
			$tone  = self::DONE === $state ? $tones['tone'] : ( self::ALERT === $state ? 'white' : 'grey' );
			$out[] = array(
				'label' => $item[0],
				'icon'  => self::icon( $item[1], $tone ),
				'state' => $state,
			);
		}
		return $out;
	}

	/**
	 * Last mile of the order ('delivering', 'pickup' or ''): the latest such tracking event, else the status it went through.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function last_mile( WC_Order $order ) {
		$miles  = WC_Frenet_Order_Statuses::miles();
		$events = $order->get_meta( '_frenet_tracking_events' );
		foreach ( array_reverse( is_array( $events ) ? $events : array() ) as $event ) {
			$status = is_array( $event ) ? WC_Frenet_Tracking::status_for_event( $event ) : '';
			if ( isset( $miles[ $status ] ) ) {
				return $miles[ $status ];
			}
		}
		return (string) $order->get_meta( WC_Frenet_Order_Statuses::LAST_MILE );
	}

	/**
	 * Colors of the timeline: the base and text colors of the store's e-mails, a grey for the steps to come and a red
	 * for a delivery that went wrong; "tone" is the color of the icons on the base color.
	 *
	 * @return array{done: string, todo: string, alert: string, text: string, muted: string, tone: string}
	 */
	public static function palette() {
		$base = self::color( 'woocommerce_email_base_color', 'base', '#7f54b3' );
		$text = self::color( 'woocommerce_email_text_color', 'body_text', '#3c3c3c' );
		$hex  = ltrim( $base, '#' );
		$hex  = 3 === strlen( $hex ) ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex;
		return array(
			'done'  => $base,
			'todo'  => '#e0e0e0',
			'alert' => '#d63638',
			'text'  => $text,
			'muted' => '#8c8f94',
			'tone'  => wc_hex_is_light( '#' . $hex ) ? 'dark' : 'white',
		);
	}

	/**
	 * Gives the WooCommerce preview order, which has no tracking, a sample Frenet label: code and Rastreio Frenet page
	 * (the "Track my order" button only links codes of Frenet labels).
	 *
	 * @param WC_Order $order Preview order.
	 * @return bool
	 */
	public static function sample( $order ) {
		if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( '_frenet_tracking_code' ) ) {
			return false;
		}
		$order->update_meta_data( '_frenet_tracking_code', 'AA123456789BR' );
		$order->update_meta_data( '_frenet_label_tracking', 'AA123456789BR' );
		$order->update_meta_data( '_frenet_tracking_url', WC_Frenet_Tracking::PUBLIC_PAGE . 'COR/AA123456789BR' );
		$order->update_meta_data( '_frenet_shipment_id', 'PREVIEW' );
		$order->update_meta_data( '_frenet_shipment_status', (string) WC_Frenet_Labels_Service::STATUS_PAID );
		return true;
	}

	/**
	 * Color of the store's e-mails: the unsaved one while previewing, else the saved one, else WooCommerce's default;
	 * only valid hex colors count.
	 *
	 * @param string $option   Option of the color.
	 * @param string $key      Key of the color among WooCommerce's defaults.
	 * @param string $fallback Color when WooCommerce has no usable defaults.
	 * @return string
	 */
	private static function color( $option, $key, $fallback ) {
		$color = apply_filters( 'woocommerce_is_email_preview', false ) ? (string) sanitize_hex_color( (string) get_transient( $option ) ) : '';
		$color = '' !== $color ? $color : (string) sanitize_hex_color( (string) get_option( $option, '' ) );
		if ( '' !== $color ) {
			return $color;
		}
		$defaults = array();
		if ( class_exists( EmailColors::class ) && method_exists( EmailColors::class, 'get_default_colors' ) ) {
			try {
				$defaults = EmailColors::get_default_colors();
			} catch ( Throwable $e ) {
				$defaults = array();
			}
		}
		$color = is_array( $defaults ) ? ( $defaults[ $key ] ?? '' ) : '';
		return is_string( $color ) && '' !== $color ? $color : $fallback;
	}

	/**
	 * Address of an icon of the timeline.
	 *
	 * @param string $name Icon.
	 * @param string $tone white, dark or grey.
	 * @return string
	 */
	private static function icon( $name, $tone ) {
		return plugins_url( 'assets/images/email/' . $name . '-' . $tone . '.png', WOO_FRENET_PATH . 'woo-shipping-gateway.php' );
	}
}
