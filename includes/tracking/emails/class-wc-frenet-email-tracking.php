<?php
/**
 * Customer e-mail with the tracking code.
 *
 * @package woo-shipping-gateway
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * Customer e-mail with the tracking code, sent when a code is added by hand or imported in bulk.
 * Editable in WooCommerce > Settings > Emails.
 */
class WC_Frenet_Email_Tracking extends WC_Email {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id             = 'frenet_tracking';
		$this->customer_email = true;
		$this->title          = __( 'Tracking code (Frenet)', 'woo-shipping-gateway' );
		$this->description    = __( 'Sent to the customer when a tracking code is added to the order.', 'woo-shipping-gateway' );
		$this->template_html  = 'emails/frenet-tracking.php';
		$this->template_plain = 'emails/plain/frenet-tracking.php';
		$this->template_base  = WOO_FRENET_PATH . 'templates/';
		$this->placeholders   = array(
			'{order_number}'  => '',
			'{tracking_code}' => '',
		);
		add_action( 'wc_frenet_tracking_email', array( $this, 'trigger' ) );
		add_filter( 'woocommerce_prepare_email_for_preview', array( $this, 'preview' ) );
		parent::__construct();
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( 'Tracking code of your order #{order_number}', 'woo-shipping-gateway' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Your tracking code', 'woo-shipping-gateway' );
	}

	/**
	 * Sample tracking code on the order of the WooCommerce e-mail preview.
	 *
	 * @param WC_Email $email E-mail.
	 * @return WC_Email
	 */
	public function preview( $email ) {
		if ( $email instanceof self && $email->object instanceof WC_Order && '' === (string) $email->object->get_meta( '_frenet_tracking_code' ) ) {
			$email->object->update_meta_data( '_frenet_tracking_code', 'AA123456789BR' );
			$email->placeholders['{tracking_code}'] = 'AA123456789BR';
		}
		return $email;
	}

	/**
	 * Sends the e-mail.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function trigger( $order_id ) {
		$this->setup_locale();
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			$this->restore_locale();
			return;
		}
		$this->object                          = $order;
		$this->recipient                       = $order->get_billing_email();
		$this->placeholders['{order_number}']  = $order->get_order_number();
		$this->placeholders['{tracking_code}'] = (string) $order->get_meta( '_frenet_tracking_code' );
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * Status of the timeline: the order's own (the exit is Delivered once tracking shows it), or the least its code implies.
	 *
	 * @param WC_Order|null $order Order.
	 * @return string
	 */
	private function timeline_status( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return WC_Frenet_Order_Statuses::TRANSIT;
		}
		$code    = (string) $order->get_meta( '_frenet_tracking_code' );
		$minimum = '' !== $code && (string) $order->get_meta( '_frenet_label_tracking' ) === $code ? WC_Frenet_Order_Statuses::LABEL : WC_Frenet_Order_Statuses::TRANSIT;
		$current = WC_Frenet_Status_Flow::exit_status() === $order->get_status() && $this->delivered( $order ) ? WC_Frenet_Order_Statuses::DELIVERED : WC_Frenet_Order_Statuses::with_prefix( $order->get_status() );
		$steps   = WC_Frenet_Order_Statuses::STEPS;
		return isset( $steps[ $current ] ) && $steps[ $current ] >= $steps[ $minimum ] ? $current : $minimum;
	}

	/**
	 * Whether the tracking events of the order report the delivery.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function delivered( WC_Order $order ) {
		$events = $order->get_meta( '_frenet_tracking_events' );
		foreach ( is_array( $events ) ? $events : array() as $event ) {
			if ( is_array( $event ) && WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::DELIVERED ) === WC_Frenet_Tracking::status_for_event( $event ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Template variables.
	 *
	 * @param bool $plain Plain text.
	 * @return array<string, mixed>
	 */
	private function args( $plain ) {
		$t      = WC_Frenet_Tracking::get( $this->object );
		$status = $this->timeline_status( $this->object );
		return array(
			'order'              => $this->object,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'tracking_code'      => $t['code'],
			'tracking_url'       => $t['url'],
			'shipped'            => WC_Frenet_Order_Statuses::STEPS[ $status ] >= WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::POSTED ],
			'timeline'           => WC_Frenet_Email_Timeline::steps( $status, $this->object ),
			'palette'            => WC_Frenet_Email_Timeline::palette(),
			'email_improvements' => class_exists( FeaturesUtil::class ) && FeaturesUtil::feature_is_enabled( 'email_improvements' ),
			'sent_to_admin'      => false,
			'plain_text'         => $plain,
			'email'              => $this,
		);
	}

	/**
	 * HTML content.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->args( false ), '', $this->template_base );
	}

	/**
	 * Plain content.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->args( true ), '', $this->template_base );
	}
}
