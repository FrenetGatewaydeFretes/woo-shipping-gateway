<?php
/**
 * Delivery timeline of the Frenet status e-mails.
 *
 * @package woo-shipping-gateway
 */

use Automattic\WooCommerce\Internal\Email\EmailColors;

defined( 'ABSPATH' ) || exit;

/**
 * Steps of the order up to the delivery, painted as they are done, in the colors of the store's e-mails.
 */
class WC_Frenet_Email_Timeline {

	const DONE  = 'done';
	const TODO  = 'todo';
	const ALERT = 'alert';

	/**
	 * WooCommerce e-mails of the customer that show the timeline of orders shipped with Frenet.
	 *
	 * @var array<int, string>
	 */
	const STORE_EMAILS = array( 'customer_processing_order', 'customer_completed_order' );

	/**
	 * Order meta with the Frenet status the timeline of the completed e-mail shows, kept when the order is completed.
	 *
	 * @var string
	 */
	const COMPLETED_STEP = '_frenet_completed_step';

	/**
	 * Hooks the timeline into the store's own processing and completed e-mails.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_email_header', array( __CLASS__, 'store_html' ), 20, 2 );
		add_action( 'woocommerce_email_order_details', array( __CLASS__, 'store_plain' ), 5, 4 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'completed' ), 5, 3 );
	}

	/**
	 * Keeps where the order was when completed: Delivered by the flow or from the exit status, else its Frenet status.
	 *
	 * @param int                   $order_id   Order id.
	 * @param WC_Order|null         $order      Order.
	 * @param array<string, string> $transition Status change (from, to).
	 * @return void
	 */
	public static function completed( $order_id, $order = null, $transition = array() ) {
		$flow = 'completed' === WC_Frenet_Status_Flow::moving_to();
		$from = is_array( $transition ) && isset( $transition['from'] ) ? (string) $transition['from'] : '';
		if ( ! $flow && '' === $from ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$slug    = WC_Frenet_Order_Statuses::with_prefix( $from );
		$step    = WC_Frenet_Order_Statuses::STEPS[ $slug ] ?? 0;
		$shipped = $step >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::POSTED ];
		$reached = $flow || WC_Frenet_Status_Flow::exit_status() === $from ? WC_Frenet_Order_Statuses::DELIVERED : ( $shipped ? $slug : '' );
		if ( (string) $order->get_meta( self::COMPLETED_STEP ) === $reached ) {
			return;
		}
		if ( '' === $reached ) {
			$order->delete_meta_data( self::COMPLETED_STEP );
		} else {
			$order->update_meta_data( self::COMPLETED_STEP, $reached );
		}
		$order->save_meta_data();
	}

	/**
	 * Timeline below the heading of a store e-mail of an order shipped with Frenet.
	 *
	 * @param string        $heading Heading.
	 * @param WC_Email|null $email   E-mail.
	 * @return void
	 */
	public static function store_html( $heading, $email = null ) {
		$order = self::store_order( $email );
		if ( null === $order ) {
			return;
		}
		$palette = self::palette();
		wc_get_template(
			'emails/frenet-status-timeline.php',
			array(
				'steps'   => self::steps( self::store_status( $email->id, $order ), $order, $palette ),
				'palette' => $palette,
			),
			'',
			WOO_FRENET_PATH . 'templates/'
		);
	}

	/**
	 * Timeline above the order details of a plain text store e-mail of an order shipped with Frenet.
	 *
	 * @param WC_Order      $order         Order.
	 * @param bool          $sent_to_admin Sent to the store.
	 * @param bool          $plain_text    Plain text.
	 * @param WC_Email|null $email         E-mail.
	 * @return void
	 */
	public static function store_plain( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		$shipped = $plain_text && ! $sent_to_admin ? self::store_order( $email ) : null;
		if ( null === $shipped ) {
			return;
		}
		wc_get_template( 'emails/plain/frenet-status-timeline.php', array( 'steps' => self::steps( self::store_status( $email->id, $shipped ), $shipped ) ), '', WOO_FRENET_PATH . 'templates/' );
	}

	/**
	 * Status the code of the order implies: Label created for a label not yet posted, else In transit.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function shipped_status( WC_Order $order ) {
		$code   = (string) $order->get_meta( '_frenet_tracking_code' );
		$posted = in_array( (int) $order->get_meta( '_frenet_shipment_status' ), array( WC_Frenet_Labels_Service::STATUS_POSTED, WC_Frenet_Labels_Service::STATUS_AT_DROP_OFF ), true );
		return '' !== $code && (string) $order->get_meta( '_frenet_label_tracking' ) === $code && ! $posted ? WC_Frenet_Order_Statuses::LABEL : WC_Frenet_Order_Statuses::TRANSIT;
	}

	/**
	 * Order of a processing or completed store e-mail shipped with Frenet, any in the preview, if the store uses the statuses.
	 *
	 * @param WC_Email|null $email E-mail.
	 * @return WC_Order|null
	 */
	private static function store_order( $email ) {
		if ( ! $email instanceof WC_Email || ! in_array( $email->id, self::STORE_EMAILS, true ) || ! $email->object instanceof WC_Order || ! WC_Frenet_Order_Statuses::imported() ) {
			return null;
		}
		$order  = $email->object;
		$frenet = '' !== WC_Frenet_Tracking::service_from_rate( $order ) || '' !== (string) $order->get_meta( '_frenet_tracking_code' );
		return $frenet || apply_filters( 'woocommerce_is_email_preview', false ) ? $order : null;
	}

	/**
	 * Status of the timeline in a store e-mail: Processing as is, else the Frenet status the order is or was in.
	 *
	 * @param string   $id    E-mail id.
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private static function store_status( $id, WC_Order $order ) {
		if ( 'customer_processing_order' === $id ) {
			return 'processing';
		}
		$status = $order->get_status();
		if ( WC_Frenet_Order_Statuses::is_frenet( $status ) ) {
			return $status;
		}
		$reached = 'completed' === $status ? (string) $order->get_meta( self::COMPLETED_STEP ) : '';
		return '' !== $reached ? $reached : self::shipped_status( $order );
	}

	/**
	 * Steps of the order for an e-mail of the given status.
	 *
	 * @param string                $status  Status with or without "wc-".
	 * @param WC_Order|null         $order   Order.
	 * @param array<string, string> $palette Colors from palette(), when the caller already has them.
	 * @return array<int, array{label: string, icon: string, state: string}>
	 */
	public static function steps( $status, $order, $palette = array() ) {
		$slug    = WC_Frenet_Order_Statuses::with_prefix( $status );
		$step    = WC_Frenet_Order_Statuses::STEPS[ $slug ] ?? 0;
		$problem = in_array( $slug, WC_Frenet_Order_Statuses::NOT_PAID, true );
		$mile    = $order instanceof WC_Order && $step >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::RETURNING ] ? self::last_mile( $order ) : '';
		$near    = in_array( $slug, array( WC_Frenet_Order_Statuses::DELIVERING, WC_Frenet_Order_Statuses::PICKUP, WC_Frenet_Order_Statuses::DELIVERED ), true ) || '' !== $mile;
		$paid    = $order instanceof WC_Order && ( WC_Frenet_Status_Flow::paid( $order ) || ( $problem && 'yes' === $order->get_meta( WC_Frenet_Order_Statuses::WAS_PAID ) ) );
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
	 * Gives the WooCommerce preview order, which has no tracking, a sample code and tracking page.
	 *
	 * @param WC_Order $order Preview order.
	 * @return bool
	 */
	public static function sample( $order ) {
		if ( ! $order instanceof WC_Order || '' !== (string) $order->get_meta( '_frenet_tracking_code' ) ) {
			return false;
		}
		$order->update_meta_data( '_frenet_tracking_code', 'AA123456789BR' );
		$order->update_meta_data( '_frenet_tracking_url', home_url( '/' ) );
		return true;
	}

	/**
	 * Color of the store's e-mails: the unsaved one while previewing, else the saved one, else WooCommerce's default.
	 *
	 * @param string $option   Option of the color.
	 * @param string $key      Key of the color among WooCommerce's defaults.
	 * @param string $fallback Color when WooCommerce has no usable defaults.
	 * @return string
	 */
	private static function color( $option, $key, $fallback ) {
		$color = apply_filters( 'woocommerce_is_email_preview', false ) ? (string) get_transient( $option ) : '';
		$color = '' !== $color ? $color : (string) get_option( $option, '' );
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
