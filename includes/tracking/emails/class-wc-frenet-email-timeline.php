<?php
/**
 * Delivery timeline of the Frenet status e-mails.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Steps of the order up to the delivery, painted as they are done, in the colors of the store's e-mails.
 */
class WC_Frenet_Email_Timeline {

	const DONE  = 'done';
	const TODO  = 'todo';
	const ALERT = 'alert';

	/**
	 * Steps of the order for an e-mail of the given status.
	 *
	 * @param string        $status Status with or without "wc-".
	 * @param WC_Order|null $order  Order.
	 * @return array<int, array{label: string, icon: string, state: string}>
	 */
	public static function steps( $status, $order ) {
		$slug    = WC_Frenet_Order_Statuses::with_prefix( $status );
		$step    = WC_Frenet_Order_Statuses::STEPS[ $slug ] ?? 0;
		$problem = in_array( $slug, WC_Frenet_Order_Statuses::NOT_PAID, true );
		$mile    = $order instanceof WC_Order && $step >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::RETURNING ] ? self::last_mile( $order ) : '';
		$near    = in_array( $slug, array( WC_Frenet_Order_Statuses::DELIVERING, WC_Frenet_Order_Statuses::PICKUP, WC_Frenet_Order_Statuses::DELIVERED ), true ) || '' !== $mile;
		$paid    = $order instanceof WC_Order && WC_Frenet_Status_Flow::paid( $order );
		$pickup  = WC_Frenet_Order_Statuses::PICKUP === $slug || 'pickup' === $mile;
		$labels  = WC_Frenet_Order_Statuses::labels();
		$steps   = array(
			array( _x( 'Order placed', 'Delivery timeline', 'woo-shipping-gateway' ), 'cart', true ),
			array( _x( 'Payment approved', 'Delivery timeline', 'woo-shipping-gateway' ), 'card', $paid ),
			array( _x( 'Shipped', 'Delivery timeline', 'woo-shipping-gateway' ), 'box', $step >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::POSTED ] ),
			$pickup
				? array( _x( 'Awaiting pickup', 'Delivery timeline', 'woo-shipping-gateway' ), 'store', true )
				: array( _x( 'Out for delivery', 'Delivery timeline', 'woo-shipping-gateway' ), 'truck', $near ),
			$problem
				? array( $labels[ $slug ], 'alert', null )
				: array( _x( 'Delivered', 'Delivery timeline', 'woo-shipping-gateway' ), 'home', WC_Frenet_Order_Statuses::DELIVERED === $slug ),
		);
		$tones   = self::palette();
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
		$miles  = array(
			WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::DELIVERING ) => 'delivering',
			WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::PICKUP )     => 'pickup',
		);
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
		$base = (string) get_option( 'woocommerce_email_base_color', '#7f54b3' );
		$base = '' !== $base ? $base : '#7f54b3';
		$text = (string) get_option( 'woocommerce_email_text_color', '#3c3c3c' );
		$hex  = ltrim( $base, '#' );
		$hex  = 3 === strlen( $hex ) ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex;
		return array(
			'done'  => $base,
			'todo'  => '#e0e0e0',
			'alert' => '#d63638',
			'text'  => '' !== $text ? $text : '#3c3c3c',
			'muted' => '#8c8f94',
			'tone'  => wc_hex_is_light( '#' . $hex ) ? 'dark' : 'white',
		);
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
