<?php
/**
 * Customer e-mail of a Frenet shipping status.
 *
 * @package woo-shipping-gateway
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

/**
 * One e-mail per Frenet status, editable in WooCommerce > Settings > Emails. They go to the customer, except
 * "Delayed", which only the store sees and which goes to the store's recipients.
 */
class WC_Frenet_Email_Status extends WC_Email {

	/**
	 * Status without "wc-".
	 *
	 * @var string
	 */
	private $status;

	/**
	 * Default of the "enabled" field.
	 *
	 * @var string
	 */
	private $enabled_default;

	/**
	 * Constructor.
	 *
	 * @param string $status          Status without "wc-".
	 * @param string $enabled_default "yes" or "no".
	 */
	public function __construct( $status, $enabled_default ) {
		$this->status          = $status;
		$this->id              = 'frenet_status_' . str_replace( '-', '_', $status );
		$this->customer_email  = WC_Frenet_Order_Statuses::customer_sees( $status );
		$this->title           = $this->texts()['title'];
		$this->description     = $this->customer_email
			? __( 'Sent to the customer when the Frenet status flow moves the order to this status.', 'woo-shipping-gateway' )
			: __( 'Sent to the store when the Frenet tracking reports a delay. The customer keeps seeing "In transit" and gets no e-mail.', 'woo-shipping-gateway' );
		$this->template_html   = 'emails/frenet-status.php';
		$this->template_plain  = 'emails/plain/frenet-status.php';
		$this->template_base   = WOO_FRENET_PATH . 'templates/';
		$this->placeholders    = array(
			'{order_date}'              => '',
			'{order_number}'            => '',
			'{order_billing_full_name}' => '',
		);
		$this->enabled_default = $enabled_default;
		add_action( 'wc_frenet_status_email_' . $status, array( $this, 'trigger' ) );
		add_filter( 'woocommerce_prepare_email_for_preview', array( $this, 'preview' ) );
		parent::__construct();
		if ( ! $this->customer_email ) {
			$this->recipient = $this->get_option( 'recipient', get_option( 'admin_email' ) );
		}
	}

	/**
	 * WC_Email defaults "enabled" to yes; some statuses default to no. The store e-mail also asks for its recipients.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		$this->form_fields['enabled']['default'] = $this->enabled_default;
		if ( ! $this->customer_email ) {
			$this->form_fields = array_slice( $this->form_fields, 0, 1, true ) + array(
				'recipient' => array(
					'title'       => __( 'Recipient(s)', 'woo-shipping-gateway' ),
					'type'        => 'text',
					/* translators: %s: WordPress admin e-mail */
					'description' => sprintf( __( 'Recipients of this e-mail, separated by commas. Defaults to %s.', 'woo-shipping-gateway' ), '<code>' . esc_html( (string) get_option( 'admin_email' ) ) . '</code>' ),
					'placeholder' => '',
					'default'     => '',
					'desc_tip'    => true,
				),
			) + array_slice( $this->form_fields, 1, null, true );
		}
	}

	/**
	 * Title in the e-mail list, default subject and default heading of the status, translated when asked (so in the
	 * customer's language while the e-mail is sent).
	 *
	 * @return array{title: string, subject: string, heading: string}
	 */
	private function texts() {
		switch ( $this->status ) {
			case 'frenet-label':
				return array(
					'title'   => __( 'Order label created (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} is being prepared for shipping', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order is being prepared for shipping', 'woo-shipping-gateway' ),
				);
			case 'frenet-awaiting':
				return array(
					'title'   => __( 'Order awaiting posting (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} is ready to be shipped', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order is ready to be shipped', 'woo-shipping-gateway' ),
				);
			case 'frenet-posted':
				return array(
					'title'   => __( 'Order posted (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} was shipped', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order was shipped', 'woo-shipping-gateway' ),
				);
			case 'frenet-delayed':
				return array(
					'title'   => __( 'Order delayed (Frenet, to the store)', 'woo-shipping-gateway' ),
					'subject' => __( '[{site_title}]: order #{order_number} is delayed', 'woo-shipping-gateway' ),
					'heading' => __( 'Order delayed', 'woo-shipping-gateway' ),
				);
			case 'frenet-delivering':
				return array(
					'title'   => __( 'Order out for delivery (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} is out for delivery', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order is out for delivery', 'woo-shipping-gateway' ),
				);
			case 'frenet-lost':
				return array(
					'title'   => __( 'Order lost (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'News about the delivery of your order #{order_number}', 'woo-shipping-gateway' ),
					'heading' => __( 'There is a problem with the delivery of your order', 'woo-shipping-gateway' ),
				);
			case 'frenet-pickup':
				return array(
					'title'   => __( 'Order awaiting pickup (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} is waiting for pickup', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order is waiting for pickup', 'woo-shipping-gateway' ),
				);
			case 'frenet-delivered':
				return array(
					'title'   => __( 'Order delivered (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} was delivered', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order was delivered', 'woo-shipping-gateway' ),
				);
			case 'frenet-returning':
				return array(
					'title'   => __( 'Order returning (Frenet)', 'woo-shipping-gateway' ),
					'subject' => __( 'Your order #{order_number} is being returned', 'woo-shipping-gateway' ),
					'heading' => __( 'Your order is being returned', 'woo-shipping-gateway' ),
				);
		}
		return array(
			'title'   => __( 'Order in transit (Frenet)', 'woo-shipping-gateway' ),
			'subject' => __( 'Your order #{order_number} is on its way', 'woo-shipping-gateway' ),
			'heading' => __( 'Your order is on its way', 'woo-shipping-gateway' ),
		);
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return $this->texts()['subject'];
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return $this->texts()['heading'];
	}

	/**
	 * Gives the order of the WooCommerce e-mail preview a sample tracking code and page.
	 *
	 * @param WC_Email $email E-mail being previewed.
	 * @return WC_Email
	 */
	public function preview( $email ) {
		if ( $email === $this ) {
			WC_Frenet_Email_Timeline::sample( $email->object );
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
		$this->object                                    = $order;
		$this->placeholders['{order_date}']              = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}']            = $order->get_order_number();
		$this->placeholders['{order_billing_full_name}'] = $order->get_formatted_billing_full_name();
		if ( $this->customer_email ) {
			$this->recipient = $order->get_billing_email();
		}
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * Template variables.
	 *
	 * @param bool $plain Plain text.
	 * @return array<string, mixed>
	 */
	private function args( $plain ) {
		$order   = $this->object;
		$labels  = WC_Frenet_Order_Statuses::labels();
		$t       = WC_Frenet_Tracking::get( $order );
		$palette = WC_Frenet_Email_Timeline::palette();
		return array(
			'order'              => $order,
			'email_heading'      => $this->get_heading(),
			'additional_content' => $this->get_additional_content(),
			'status_label'       => $labels[ 'wc-' . $this->status ] ?? '',
			'tracking_code'      => $t['code'],
			'tracking_url'       => WC_Frenet_Tracking::link( $order ),
			'events'             => $t['events'],
			'timeline'           => WC_Frenet_Email_Timeline::steps( $this->status, $order, $palette ),
			'palette'            => $palette,
			'email_improvements' => class_exists( FeaturesUtil::class ) && FeaturesUtil::feature_is_enabled( 'email_improvements' ),
			'sent_to_admin'      => ! $this->customer_email,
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
