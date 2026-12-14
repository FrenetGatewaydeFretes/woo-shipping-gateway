<?php
/**
 * Frenet labels: create, pay, print, cancel, wallet and statement.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shipments and labels through the Frenet WhiteLabel API.
 *
 * Two journeys, chosen in the settings and on the button:
 *  - "panel": POST /orders → the shipment waits for payment and is paid/printed in the Frenet panel.
 *  - "here":  POST /shipments → POST /shipments/checkout (wallet) → GET /shipments/{id}/label (cron polls).
 * Safety rules validated live (2026-09-30): the shipment id is stored before paying; the checkout answer is
 * not reliable, so the real status (GET /shipments/{id}) decides; DELETE on a paid label does nothing, so
 * paid labels are cancelled with POST /{id}/cancel and the status read afterwards decides.
 *
 * Order meta: _frenet_shipment_id, _frenet_shipment_status, _frenet_label_journey, _frenet_service_code,
 * _frenet_shipment_price, _frenet_tracking_code, _frenet_nfe_key.
 */
class WC_Frenet_Labels_Service {

	const POLL_HOOK = 'woocommerce_frenet_labels_poll';
	const POLL_MAX  = 10;
	const WALLET    = 'woocommerce_frenet_labels_wallet';
	const ENABLED   = 'woocommerce_frenet_labels_enabled';

	// Frenet did not answer a creation: Frenet order id still looked for ("156-3"), and [service, journey] of that attempt.
	const RECOVER         = '_frenet_create_unanswered';
	const RECOVER_SERVICE = '_frenet_create_unanswered_service';
	const RECOVER_HOOK    = 'woocommerce_frenet_labels_recover';
	const RECOVER_MAX     = 5;
	const RECOVER_AT      = '_frenet_create_unanswered_at';
	const RECOVER_WINDOW  = 30 * MINUTE_IN_SECONDS;
	const FIND_PAGES      = 3;

	/** Action Scheduler group of the poll and recover jobs (same as the automatic shipments). */
	const JOB_GROUP = 'woo-shipping-gateway';

	/** Option row that lets one wallet payment run at a time, and after how many seconds a lock left behind is dropped. */
	const PAY_LOCK     = 'wc_frenet_labels_pay_lock';
	const PAY_LOCK_TTL = 120;

	/** Smallest deposit Mercado Pago takes through Frenet: R$ 3 is refused, R$ 4 passes (validated live 2026-10-27). */
	const DEPOSIT_MIN = 5;

	/** Per-user transient (suffix: user id) with the shipment ids Frenet left out of the last printed PDF. */
	const PRINT_FAILED = 'frenet_labels_print_failed_';

	/** REST route (under /wp-json/) Frenet calls when a wallet deposit changes. */
	const DEPOSIT_ROUTE = 'frenet/v1/deposit';


	const STATUS_CREATED          = 1;
	const STATUS_PENDING_PAYMENT  = 2;
	const STATUS_PAYMENT_FAILED   = 3;
	const STATUS_PAID             = 4;
	const STATUS_POSTED           = 5;
	const STATUS_CANCEL_SCHEDULED = 6;
	const STATUS_CANCELLED        = 7;
	const STATUS_DELETED          = 9;
	const STATUS_AT_DROP_OFF      = 18;
	const PAID_STATUSES           = array( 4, 5, 18 );
	const GONE_STATUSES           = array( 6, 7, 9 );
	const UNPAID_STATUSES         = array( 1, 2, 3 );
	// Last label error of the order ("Observações"): JSON {message, at}. Cleared when the label goes through.
	const ISSUE = '_frenet_label_issue';
	// Carrier codes Frenet refused for lack of an NF-e key (learned from its answers; QA 2026-10-15: JTE and JAD).
	const NFE_CARRIERS = 'woocommerce_frenet_labels_nfe_carriers';

	/**
	 * ServiceCode the customer chose (woo-shipping-gateway stores the rate id as FRENET_ID = "FRENET_<code>").
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function chosen_service( WC_Order $order ) {
		foreach ( $order->get_shipping_methods() as $item ) {
			$id = (string) $item->get_meta( 'FRENET_ID' );
			if ( 0 === strpos( $id, 'FRENET_' ) ) {
				return substr( $id, 7 );
			}
		}
		return '';
	}

	/**
	 * Whether the order still has a live Frenet shipment (not cancelled/deleted).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function has_shipment( WC_Order $order ) {
		return '' !== (string) $order->get_meta( '_frenet_shipment_id' )
			&& ! in_array( (int) $order->get_meta( '_frenet_shipment_status' ), self::GONE_STATUSES, true );
	}

	/**
	 * Every carrier for the order, with the cheapest/fastest marked and the default choice.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function compare( WC_Order $order ) {
		if ( ! WC_Frenet_Labels_Payload::items( $order ) ) {
			return new WP_Error( 'frenet_labels_no_items', __( 'This order has no product to ship.', 'woo-shipping-gateway' ) );
		}
		$to  = WC_Frenet_Labels_Payload::recipient( $order );
		$raw = WC_Frenet_Labels_Api::quote( $to['postcode'], WC_Frenet_Labels_Payload::declared_value( $order ), WC_Frenet_Labels_Payload::volume( $order ) );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$services = WC_Frenet_Labels_Compare::only( WC_Frenet_Labels_Compare::normalize( $raw ), self::enabled_services() );
		if ( ! $services ) {
			return new WP_Error( 'frenet_labels_no_service', __( 'No carrier delivers this package to this CEP right now. Check the weight, the size and the address.', 'woo-shipping-gateway' ) );
		}
		$chosen   = self::chosen_service( $order );
		$has_nfe  = WC_Frenet_Labels_Nfe::parse( (string) $order->get_meta( WC_Frenet_Labels_Nfe::META ) )['ok'];
		$services = WC_Frenet_Labels_Compare::mark_nfe( $services, self::nfe_carriers() );
		// Without an NF-e key, never propose by default a carrier that Frenet refuses without one.
		$usable = $has_nfe ? $services : WC_Frenet_Labels_Compare::usable_without_nfe( $services );
		return array(
			'services' => $services,
			'best'     => WC_Frenet_Labels_Compare::best( $services ),
			'chosen'   => $chosen,
			'default'  => WC_Frenet_Labels_Compare::default_choice( $usable, $chosen, WC_Frenet_Labels_Settings::on( 'auto_best' ), WC_Frenet_Labels_Settings::get( 'default_service' ) ),
		);
	}

	/**
	 * Service codes the store enabled in the Frenet panel (GET /carriers/services), cached for ten minutes per account.
	 * Empty when Frenet does not answer: the quote then shows every service instead of none.
	 *
	 * @return array<int, string>
	 */
	public static function enabled_services() {
		$key    = self::ENABLED . '_' . substr( md5( WC_Frenet_Labels_Settings::store_token() . '|' . WC_Frenet_Labels_Settings::partner_token() . '|' . WC_Frenet_Labels_Settings::api_url() ), 0, 12 );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$res = WC_Frenet_Labels_Api::configuration( 'GET', '/carriers/services' );
		if ( is_wp_error( $res ) ) {
			return array();
		}
		$codes = array();
		foreach ( (array) ( WC_Frenet_Labels_Api::field( $res, 'shippingServices' ) ?? array() ) as $s ) {
			if ( is_array( $s ) && true === WC_Frenet_Labels_Api::field( $s, 'enabled' ) && '' !== (string) WC_Frenet_Labels_Api::field( $s, 'serviceCode' ) ) {
				$codes[] = (string) WC_Frenet_Labels_Api::field( $s, 'serviceCode' );
			}
		}
		set_transient( $key, $codes, 10 * MINUTE_IN_SECONDS );
		return $codes;
	}

	/**
	 * Carrier codes that need an NF-e key.
	 *
	 * @return array<int, string>
	 */
	public static function nfe_carriers() {
		return array_values( array_filter( array_map( 'strval', (array) get_option( self::NFE_CARRIERS, array() ) ) ) );
	}

	/**
	 * Frenet refused a shipment of this carrier for lack of an NF-e key: remember it for the next quotes.
	 *
	 * @param string $carrier_code Carrier code.
	 * @return void
	 */
	public static function remember_nfe_carrier( $carrier_code ) {
		$carrier_code = strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '', (string) $carrier_code ) );
		$known        = self::nfe_carriers();
		if ( '' !== $carrier_code && ! in_array( $carrier_code, $known, true ) ) {
			$known[] = $carrier_code;
			update_option( self::NFE_CARRIERS, $known, false );
		}
	}

	/**
	 * Creates the Frenet shipment of the order with the chosen service.
	 *
	 * @param WC_Order $order        Order.
	 * @param string   $service_code Chosen ServiceCode.
	 * @param string   $journey      "here" or "panel".
	 * @return array<string, mixed>|WP_Error
	 */
	public static function create( WC_Order $order, $service_code, $journey ) {
		$res = self::create_shipment( $order, $service_code, $journey );
		if ( is_wp_error( $res ) ) {
			$data = (array) $res->get_error_data();
			if ( ! empty( $data['nfe_carrier'] ) ) {
				self::remember_nfe_carrier( $data['nfe_carrier'] );
			}
			if ( 'frenet_labels_exists' !== $res->get_error_code() ) {
				self::set_issue( $order, $res->get_error_message() );
			}
			return $res;
		}
		return self::create_result( $order, $res );
	}

	/**
	 * Keeps on the order why a created shipment was not paid (no balance, payment without answer), else clears it.
	 *
	 * @param WC_Order             $order Order.
	 * @param array<string, mixed> $res   Result of the creation.
	 * @return array<string, mixed> The same result.
	 */
	private static function create_result( WC_Order $order, array $res ) {
		if ( 'here' === $res['journey'] && WC_Frenet_Labels_Settings::on( 'wallet_payment' ) && ! $res['paid'] && '' !== (string) ( $res['message'] ?? '' ) ) {
			self::set_issue( $order, (string) $res['message'] );
		} else {
			self::clear_issue( $order );
		}
		return $res;
	}

	/**
	 * Last label error of the order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return array{message: string, at: string}|null
	 */
	public static function issue( WC_Order $order ) {
		$raw = json_decode( (string) $order->get_meta( self::ISSUE ), true );
		if ( ! is_array( $raw ) || '' === (string) ( $raw['message'] ?? '' ) ) {
			return null;
		}
		return array(
			'message' => (string) $raw['message'],
			'at'      => (string) ( $raw['at'] ?? '' ),
		);
	}

	/**
	 * When the issue happened, in the store's date and time format.
	 *
	 * @param array{message: string, at: string} $issue Issue.
	 * @return string
	 */
	public static function issue_when( array $issue ) {
		return '' === $issue['at'] ? '' : (string) mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $issue['at'] );
	}

	/**
	 * Keeps why the label of the order failed, so the shopkeeper sees it in the lists.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $message Human message.
	 * @return void
	 */
	public static function set_issue( WC_Order $order, $message ) {
		$order->update_meta_data(
			self::ISSUE,
			wp_json_encode(
				array(
					'message' => wp_strip_all_tags( (string) $message ),
					'at'      => current_time( 'mysql' ),
				)
			)
		);
		$order->save();
	}

	/**
	 * The label went through: forget the previous error.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function clear_issue( WC_Order $order ) {
		if ( '' !== (string) $order->get_meta( self::ISSUE ) ) {
			$order->delete_meta_data( self::ISSUE );
			$order->save();
		}
	}

	/**
	 * Creates the shipment (see create()).
	 *
	 * @param WC_Order $order        Order.
	 * @param string   $service_code Chosen ServiceCode.
	 * @param string   $journey      "here" or "panel".
	 * @return array<string, mixed>|WP_Error
	 */
	private static function create_shipment( WC_Order $order, $service_code, $journey ) {
		if ( self::has_shipment( $order ) ) {
			return new WP_Error( 'frenet_labels_exists', __( 'This order already has a Frenet shipment. Cancel it first.', 'woo-shipping-gateway' ) );
		}
		if ( '' !== (string) $order->get_meta( self::RECOVER ) && time() - (int) $order->get_meta( self::RECOVER_AT ) > self::RECOVER_WINDOW ) {
			self::recover( $order->get_id(), self::RECOVER_MAX );
			$order = wc_get_order( $order->get_id() );
			if ( self::has_shipment( $order ) ) {
				return new WP_Error( 'frenet_labels_exists', __( 'This order already has a Frenet shipment. Cancel it first.', 'woo-shipping-gateway' ) );
			}
		}
		if ( '' !== (string) $order->get_meta( self::RECOVER ) ) {
			return new WP_Error( 'frenet_labels_exists', __( 'Frenet did not answer the last attempt of this order and the store is still checking whether it created the shipment. Wait a few minutes before creating it again.', 'woo-shipping-gateway' ) );
		}
		if ( ! WC_Frenet_Labels_Payload::sender_ready() ) {
			return new WP_Error( 'frenet_labels_sender', __( 'Fill in the sender address (street, city and CEP) in Frenet > Settings > Sender: Frenet requires it. Nothing was charged.', 'woo-shipping-gateway' ) );
		}
		// Re-quote now: Frenet needs the current carrier, price and delivery time.
		$cmp = self::compare( $order );
		if ( is_wp_error( $cmp ) ) {
			return $cmp;
		}
		$service = null;
		foreach ( $cmp['services'] as $s ) {
			if ( $s['code'] === (string) $service_code ) {
				$service = $s;
			}
		}
		if ( ! $service ) {
			return new WP_Error( 'frenet_labels_service_gone', __( 'This carrier service is no longer available for this order. Calculate the freight again and choose another one.', 'woo-shipping-gateway' ) );
		}
		$journey = 'panel' === $journey ? 'panel' : 'here';
		$problem = self::recipient_problem( WC_Frenet_Labels_Payload::recipient( $order ) );
		if ( '' !== $problem ) {
			return new WP_Error( 'frenet_labels_recipient', $problem );
		}
		// A previous shipment of this order was cancelled or deleted: Frenet keeps its order id, so use a new one.
		if ( '' !== (string) $order->get_meta( '_frenet_shipment_id' ) ) {
			$order->update_meta_data( '_frenet_order_attempt', (string) ( max( 1, (int) $order->get_meta( '_frenet_order_attempt' ) ) + 1 ) );
			$order->save();
		}
		// 1) Create WITHOUT charging; store the id at once so a later failure never loses a shipment.
		$frenet_id = WC_Frenet_Labels_Payload::frenet_order_id( $order->get_id(), (int) $order->get_meta( '_frenet_order_attempt' ) );
		$res       = WC_Frenet_Labels_Api::whitelabel( 'POST', 'panel' === $journey ? '/orders' : '/shipments', array( WC_Frenet_Labels_Payload::build( $order, $service ) ) );
		if ( is_wp_error( $res ) ) {
			if ( ! self::unknown_outcome( $res ) ) {
				return $res;
			}
			// No answer is not "not created": Frenet answered 504 after 60 s and still created the shipment (J&T, validated
			// live 2026-10-28). Look for it now and again from the cron, so it never stays unknown to the store.
			$id = self::find_created( $frenet_id );
			if ( '' === $id ) {
				$order->update_meta_data( self::RECOVER, $frenet_id );
				$order->update_meta_data( self::RECOVER_SERVICE, wp_json_encode( array( $service, $journey ) ) );
				$order->update_meta_data( self::RECOVER_AT, (string) time() );
				$order->save();
				self::schedule_recover( $order->get_id(), 1 );
				return new WP_Error( 'frenet_labels_no_answer', __( 'Frenet did not answer in time and nothing has been charged yet. If Frenet created the shipment anyway, the store finds it within a few minutes and goes on as usual: do not create it again.', 'woo-shipping-gateway' ) );
			}
			return self::remember_created( $order, $id, $service, $journey );
		}
		$item   = (array) ( WC_Frenet_Labels_Api::field( (array) ( WC_Frenet_Labels_Api::field( $res, 'items' ) ?? array() ), 0 ) ?? array() );
		$errors = (array) ( WC_Frenet_Labels_Api::field( $item, 'errors' ) ?? array() );
		if ( $errors ) {
			$message = WC_Frenet_Labels_Api::clean_error( (string) ( WC_Frenet_Labels_Api::field( (array) $errors[0], 'message' ) ?? '' ) );
			$data    = array();
			if ( WC_Frenet_Labels_Nfe::is_invoice_error( $message ) ) {
				$has_key = (bool) $order->get_meta( WC_Frenet_Labels_Nfe::META );
				$message = $has_key
					? __( 'Frenet did not accept the NF-e key of this order. Check that it is the invoice of this order. Nothing was charged.', 'woo-shipping-gateway' )
					: __( 'This carrier requires an invoice. Paste the NF-e key of the order and try again, or choose another carrier. Nothing was charged.', 'woo-shipping-gateway' );
				if ( ! $has_key ) {
					$data['nfe_carrier'] = $service['carrier_code'];
				}
			}
			return new WP_Error( 'frenet_labels_refused', $message, $data );
		}
		$id = (string) ( WC_Frenet_Labels_Api::field( $item, 'shipmentId' ) ?? '' );
		if ( '' === $id ) {
			return new WP_Error( 'frenet_labels_no_id', __( 'Frenet did not return a shipment. Nothing was charged.', 'woo-shipping-gateway' ) );
		}
		return self::remember_created( $order, $id, $service, $journey );
	}

	/**
	 * Stores a shipment Frenet created on the order, then pays it with the wallet (journey "here", wallet payment on).
	 *
	 * @param WC_Order             $order   Order.
	 * @param string               $id      Frenet shipment id.
	 * @param array<string, mixed> $service Compared service.
	 * @param string               $journey "here" or "panel".
	 * @return array<string, mixed>
	 */
	private static function remember_created( WC_Order $order, $id, array $service, $journey ) {
		$order->delete_meta_data( self::RECOVER );
		$order->delete_meta_data( self::RECOVER_SERVICE );
		$order->delete_meta_data( self::RECOVER_AT );
		$order->update_meta_data( '_frenet_shipment_id', $id );
		$order->update_meta_data( '_frenet_shipment_status', (string) self::STATUS_CREATED );
		$order->update_meta_data( '_frenet_label_journey', $journey );
		$order->update_meta_data( '_frenet_service_code', $service['code'] );
		$order->update_meta_data( '_frenet_shipment_price', (string) $service['price'] );
		$order->add_order_note(
			'panel' === $journey
				/* translators: 1: shipment id, 2: carrier service */
				? sprintf( __( 'Frenet shipment %1$s (%2$s) sent to the Frenet panel, waiting for payment there.', 'woo-shipping-gateway' ), $id, $service['name'] )
				/* translators: 1: shipment id, 2: carrier service */
				: sprintf( __( 'Frenet shipment %1$s (%2$s) created, not paid yet.', 'woo-shipping-gateway' ), $id, $service['name'] )
		);
		$order->save();
		$out = array(
			'shipment_id' => $id,
			'status'      => self::STATUS_CREATED,
			'price'       => $service['price'],
			'service'     => $service['name'],
			'journey'     => $journey,
			'paid'        => false,
		);
		if ( 'here' !== $journey || ! WC_Frenet_Labels_Settings::on( 'wallet_payment' ) ) {
			return $out;
		}
		// 2) Pay with the wallet.
		$pay              = self::pay( array( $id ) );
		$out['status']    = $pay['statuses'][ $id ] ?? self::STATUS_CREATED;
		$out['paid']      = in_array( $out['status'], self::PAID_STATUSES, true );
		$out['message']   = $pay['message'];
		$out['label_url'] = '';
		return $out;
	}

	/**
	 * Pays shipments with the wallet (the "cart"). The real status of each one decides.
	 *
	 * Labels Frenet already paid or cancelled are never sent again; the price of each one is Frenet's own. One payment
	 * runs at a time, so the automatic shipments and "Pay selected" never pass the balance check together.
	 *
	 * @param array<int, string> $ids Shipment ids.
	 * @return array{statuses: array<string, int>, total: float, message: string, unknown: bool}
	 */
	public static function pay( array $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), array( __CLASS__, 'is_shipment_id' ) ) ) );
		if ( ! self::lock_payment() ) {
			return self::pay_result( array(), 0.0, __( 'Another wallet payment is running right now, so this one was not sent. Nothing was charged: try again in a moment in Labels.', 'woo-shipping-gateway' ), false );
		}
		try {
			return self::pay_now( $ids );
		} finally {
			self::unlock_payment();
		}
	}

	/**
	 * Pays shipments while holding the payment lock (see pay()).
	 *
	 * @param array<int, string> $ids Valid shipment ids.
	 * @return array{statuses: array<string, int>, total: float, message: string, unknown: bool}
	 */
	private static function pay_now( array $ids ) {
		$statuses = array();
		$todo     = array();
		$prices   = array();
		$known    = array();
		foreach ( $ids as $id ) {
			$state = self::shipment_state( $id );
			if ( $state && self::settled( $state['status'] ) ) {
				$statuses[ $id ] = self::settle( $id, $state['status'] );
				continue;
			}
			$todo[]        = $id;
			$prices[ $id ] = self::price_of( $id, $state );
			$known[ $id ]  = $state && null !== $state['status'] ? $state['status'] : self::STATUS_CREATED;
		}
		if ( ! $todo ) {
			return self::pay_result( $statuses, 0.0, $statuses ? __( 'These labels are already paid or cancelled at Frenet. Nothing was charged.', 'woo-shipping-gateway' ) : '', false );
		}
		$wallet = self::wallet( true );
		$short  = array();
		if ( ! is_wp_error( $wallet ) ) {
			list( $todo, $short ) = self::fit( $prices, (float) $wallet['balance'] );
		}
		$no_balance = __( 'Not enough balance in the Frenet wallet. The shipments stay unpaid: add balance and pay them in Labels.', 'woo-shipping-gateway' );
		$statuses  += self::keep_unpaid( $short, $no_balance, $known );
		if ( ! $todo ) {
			return self::pay_result( $statuses, 0.0, $no_balance, false );
		}
		$res = WC_Frenet_Labels_Api::whitelabel( 'POST', '/shipments/checkout', array_map( 'intval', $todo ) );
		self::forget_wallet();
		$failed  = is_wp_error( $res );
		$unknown = $failed && self::unknown_outcome( $res );
		$message = $failed && ! $unknown ? $res->get_error_message() : '';
		$unpaid  = array();
		$total   = 0.0;
		if ( ! $failed ) {
			$errors = (array) ( WC_Frenet_Labels_Api::field( $res, 'errors' ) ?? array() );
			if ( $errors && is_array( $errors[0] ) ) {
				$message = WC_Frenet_Labels_Api::clean_error( (string) ( WC_Frenet_Labels_Api::field( $errors[0], 'message' ) ?? '' ) );
			}
		}
		foreach ( $todo as $id ) {
			$status = self::real_status( $id );
			if ( null === $status ) {
				$status = ( ! $failed && 1 === (int) ( WC_Frenet_Labels_Api::field( $res, 'status' ) ?? 0 ) ) ? self::STATUS_PAID : $known[ $id ];
			}
			$statuses[ $id ] = $status;
			$paid            = in_array( $status, self::PAID_STATUSES, true );
			$total          += $paid ? $prices[ $id ] : 0.0;
			$order           = self::order_for( $id );
			if ( ! $order ) {
				continue;
			}
			$order->update_meta_data( '_frenet_shipment_status', (string) $status );
			if ( $paid ) {
				$order->delete_meta_data( self::ISSUE );
				/* translators: 1: shipment id, 2: amount */
				$order->add_order_note( sprintf( __( 'Frenet label %1$s paid (%2$s).', 'woo-shipping-gateway' ), $id, self::money( $prices[ $id ] ) ) );
				$order->save();
				if ( ! self::fetch_label( $order ) ) {
					self::schedule_poll( $order->get_id(), 1 );
				}
			} elseif ( $unknown ) {
				// Unknown outcome (timeout): the poll reads the real status and fetches the label if Frenet charged.
				$order->save();
				self::schedule_poll( $order->get_id(), 1 );
			} else {
				$order->save();
				$unpaid[] = $order;
			}
		}
		if ( $unknown ) {
			/* translators: %s: error */
			$message = sprintf( __( 'The payment did not answer (%s). The store checks again every minute; do not pay twice.', 'woo-shipping-gateway' ), $res->get_error_message() );
		} elseif ( '' === $message && $unpaid ) {
			$message = $no_balance;
		}
		foreach ( $unpaid as $order ) {
			self::set_issue( $order, '' !== $message ? $message : __( 'The label was not paid.', 'woo-shipping-gateway' ) );
		}
		if ( $short ) {
			/* translators: %d: number of labels */
			$message = trim( $message . ' ' . sprintf( _n( '%d label did not fit in the wallet balance and stays unpaid: add balance and pay it in Labels.', '%d labels did not fit in the wallet balance and stay unpaid: add balance and pay them in Labels.', count( $short ), 'woo-shipping-gateway' ), count( $short ) ) );
		}
		return self::pay_result( $statuses, $total, $message, $unknown );
	}

	/**
	 * Takes the payment lock; a lock older than PAY_LOCK_TTL was left by a request that died and is taken over.
	 *
	 * @return bool Whether this request holds the lock.
	 */
	private static function lock_payment() {
		global $wpdb;
		$now = (string) time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic lock, like WP_Upgrader::create_lock().
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", self::PAY_LOCK, $now ) ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$since = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PAY_LOCK ) );
		if ( (int) $since > (int) $now - self::PAY_LOCK_TTL ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $now, self::PAY_LOCK, $since ) );
	}

	/**
	 * Releases the payment lock.
	 *
	 * @return void
	 */
	private static function unlock_payment() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see lock_payment().
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::PAY_LOCK ) );
	}

	/**
	 * Result of pay().
	 *
	 * @param array<string, int> $statuses Status of each shipment id.
	 * @param float              $total    Amount paid now.
	 * @param string             $message  Message for the shopkeeper.
	 * @param bool               $unknown  Whether the payment went unanswered.
	 * @return array{statuses: array<string, int>, total: float, message: string, unknown: bool}
	 */
	private static function pay_result( array $statuses, $total, $message, $unknown ) {
		return array(
			'statuses' => $statuses,
			'total'    => (float) $total,
			'message'  => (string) $message,
			'unknown'  => (bool) $unknown,
		);
	}

	/**
	 * Whether a status needs no payment any more: paid, posted or gone. Pure.
	 *
	 * @param int|null $status ShipmentStatus.
	 * @return bool
	 */
	public static function settled( $status ) {
		return null !== $status && ( in_array( (int) $status, self::PAID_STATUSES, true ) || in_array( (int) $status, self::GONE_STATUSES, true ) );
	}

	/**
	 * Brings the order of a shipment that needs no payment up to date with Frenet, without a new note.
	 *
	 * @param string $id     Shipment id.
	 * @param int    $status Real status.
	 * @return int The status.
	 */
	private static function settle( $id, $status ) {
		$order = self::order_for( $id );
		if ( ! $order ) {
			return $status;
		}
		$paid = in_array( $status, self::PAID_STATUSES, true );
		$order->update_meta_data( '_frenet_shipment_status', (string) $status );
		if ( $paid ) {
			$order->delete_meta_data( self::ISSUE );
		}
		$order->save();
		if ( $paid && ! $order->get_meta( '_frenet_label_ready' ) && ! self::fetch_label( $order ) ) {
			self::schedule_poll( $order->get_id(), 1 );
		}
		return $status;
	}

	/**
	 * Whether a value is a Frenet shipment id: only digits and not zero. Pure.
	 *
	 * @param mixed $id Value.
	 * @return bool
	 */
	public static function is_shipment_id( $id ) {
		$id = (string) $id;
		return ctype_digit( $id ) && '' !== ltrim( $id, '0' );
	}

	/**
	 * Splits shipments, in the given order, into those the balance pays and those left for later. Pure.
	 *
	 * Frenet holds the whole balance on a checkout it cannot finish and the shipment can no longer be deleted
	 * (validated live 2026-11-11), so a payment the wallet cannot cover is never sent.
	 *
	 * @param array<string, float> $prices  Price of each shipment id, in the order to pay.
	 * @param float                $balance Wallet balance.
	 * @return array{0: array<int, string>, 1: array<int, string>} Ids to pay and ids left unpaid.
	 */
	public static function fit( array $prices, $balance ) {
		$left  = round( (float) $balance, 2 );
		$pay   = array();
		$short = array();
		foreach ( $prices as $id => $price ) {
			$price = round( (float) $price, 2 );
			if ( $price <= $left ) {
				$pay[] = (string) $id;
				$left  = round( $left - $price, 2 );
			} else {
				$short[] = (string) $id;
			}
		}
		return array( $pay, $short );
	}

	/**
	 * Price of a shipment: the quotation Frenet returns, else the one kept on its order; 0 when unknown.
	 *
	 * @param string $id Shipment id.
	 * @return float
	 */
	public static function shipment_price( $id ) {
		return self::price_of( (string) $id, self::shipment_state( $id ) );
	}

	/**
	 * Price of a shipment from its state already read: Frenet's quotation, else the one kept on its order.
	 *
	 * @param string                                     $id    Shipment id.
	 * @param array{status: int|null, price: float}|null $state shipment_state() result.
	 * @return float
	 */
	private static function price_of( $id, $state ) {
		if ( $state && $state['price'] > 0 ) {
			return $state['price'];
		}
		$order = self::order_for( (string) $id );
		return $order ? (float) $order->get_meta( '_frenet_shipment_price' ) : 0.0;
	}

	/**
	 * Real status and price of a shipment at Frenet (GET /shipments/{id}); null when Frenet does not answer.
	 *
	 * @param string $id Shipment id.
	 * @return array{status: int|null, price: float}|null
	 */
	public static function shipment_state( $id ) {
		$res = WC_Frenet_Labels_Api::whitelabel( 'GET', '/shipments/' . rawurlencode( (string) $id ) );
		if ( is_wp_error( $res ) ) {
			return null;
		}
		$status = WC_Frenet_Labels_Api::field( $res, 'shipmentStatus' );
		$quote  = (array) ( WC_Frenet_Labels_Api::field( $res, 'quotation' ) ?? array() );
		return array(
			'status' => is_numeric( $status ) ? (int) $status : null,
			'price'  => WC_Frenet_Labels_Compare::to_float( WC_Frenet_Labels_Api::field( $quote, 'shippingPrice' ) ?? ( WC_Frenet_Labels_Api::field( $quote, 'platformShippingPrice' ) ?? 0 ) ),
		);
	}

	/**
	 * Leaves shipments unpaid without calling Frenet, with the reason on their orders.
	 *
	 * @param array<int, string> $ids     Shipment ids.
	 * @param string             $message Reason.
	 * @param array<string, int> $known   Status of each shipment id.
	 * @return array<string, int> Status of each shipment id.
	 */
	private static function keep_unpaid( array $ids, $message, array $known ) {
		$statuses = array();
		foreach ( $ids as $id ) {
			$statuses[ $id ] = $known[ $id ] ?? self::STATUS_CREATED;
			$order           = self::order_for( $id );
			if ( $order ) {
				self::set_issue( $order, $message );
			}
		}
		return $statuses;
	}

	/**
	 * GET /shipments/{id}/label.
	 *
	 * @param string $id Shipment id.
	 * @return array{status: int|null, label_url: string, declaration_url: string, tracking_url: string, tracking: string}|WP_Error
	 */
	public static function label( $id ) {
		$res = WC_Frenet_Labels_Api::whitelabel( 'GET', '/shipments/' . rawurlencode( (string) $id ) . '/label' );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$status   = WC_Frenet_Labels_Api::field( $res, 'shipmentStatus' );
		$tracking = (string) ( WC_Frenet_Labels_Api::field( $res, 'trackingUrl' ) ?? '' );
		return array(
			'status'          => is_numeric( $status ) ? (int) $status : null,
			'label_url'       => (string) ( WC_Frenet_Labels_Api::field( $res, 'labelUrl' ) ?? '' ),
			'declaration_url' => (string) ( WC_Frenet_Labels_Api::field( $res, 'declarationUrl' ) ?? '' ),
			'tracking_url'    => $tracking,
			'tracking'        => preg_match( '#/([A-Za-z0-9]{8,})/?$#', $tracking, $m ) ? $m[1] : '',
		);
	}

	/**
	 * Reads the label of an order; stores status and tracking code (label URLs are NOT stored: they carry
	 * the store token and expire, so they are fetched again when printing).
	 *
	 * @param WC_Order $order Order.
	 * @return bool Whether the label is ready.
	 */
	public static function fetch_label( WC_Order $order ) {
		$id = (string) $order->get_meta( '_frenet_shipment_id' );
		if ( '' === $id ) {
			return false;
		}
		$label = self::label( $id );
		if ( is_wp_error( $label ) ) {
			return false;
		}
		if ( null !== $label['status'] ) {
			$order->update_meta_data( '_frenet_shipment_status', (string) $label['status'] );
		}
		$new_code = '' !== $label['tracking'] && (string) $order->get_meta( '_frenet_tracking_code' ) !== $label['tracking'];
		if ( $new_code ) {
			$order->delete_meta_data( '_frenet_tracking_events' );
			$order->delete_meta_data( '_frenet_tracking_url' );
			$order->delete_meta_data( WC_Frenet_Tracking::DONE );
			$order->delete_meta_data( WC_Frenet_Order_Statuses::LAST_MILE );
		}
		if ( '' !== $label['tracking'] ) {
			$order->update_meta_data( '_frenet_tracking_code', $label['tracking'] );
			// Remembers which code came from the label, so cancelling it never removes a code typed by hand.
			$order->update_meta_data( '_frenet_label_tracking', $label['tracking'] );
			// Public tracking page from Frenet: the tracking e-mail and the order show it as "Track my order".
			if ( '' !== $label['tracking_url'] ) {
				$order->update_meta_data( '_frenet_tracking_url', esc_url_raw( $label['tracking_url'] ) );
			}
		}
		$ready = '' !== $label['label_url'];
		if ( $ready && ! $order->get_meta( '_frenet_label_ready' ) ) {
			$order->update_meta_data( '_frenet_label_ready', '1' );
			$order->add_order_note( __( 'Frenet label ready to print.', 'woo-shipping-gateway' ) );
		}
		if ( $new_code ) {
			/* translators: %s: tracking code */
			$order->add_order_note( sprintf( __( 'Tracking code added: %s', 'woo-shipping-gateway' ), $label['tracking'] ) );
		}
		$order->save();
		// Tells the customer the code, like a code typed in the order. The status is left to the tracking events: a
		// label just bought is not posted yet ("Etiqueta emitida"), and it may still be cancelled.
		if ( $new_code && WC_Frenet_Labels_Settings::on( 'tracking_email' ) ) {
			WC()->mailer();
			/**
			 * Sends the tracking code e-mail of an order (WC_Frenet_Email_Tracking).
			 *
			 * @since 3.0.0
			 * @param int $order_id Order id.
			 */
			do_action( 'wc_frenet_tracking_email', $order->get_id() );
		}
		return $ready;
	}

	/**
	 * After cancelling, removes the tracking code that came from that label, so automatic tracking and the customer
	 * e-mails stop following a shipment that will never move. A code typed by hand is kept.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $id    Cancelled shipment id.
	 * @return void
	 */
	private static function forget_label_tracking( WC_Order $order, $id ) {
		$code  = (string) $order->get_meta( '_frenet_tracking_code' );
		$label = (string) $order->get_meta( '_frenet_label_tracking' );
		// Orders bought before "_frenet_label_tracking" existed: the code belongs to the cancelled label of this order.
		$from_label = '' !== $label ? $code === $label : (string) $order->get_meta( '_frenet_shipment_id' ) === (string) $id;
		if ( '' === $code || ! $from_label ) {
			return;
		}
		foreach ( array( '_frenet_tracking_code', '_frenet_tracking_events', '_frenet_tracking_url', '_frenet_tracking_synced', '_frenet_label_tracking', WC_Frenet_Tracking::DONE, WC_Frenet_Order_Statuses::LAST_MILE ) as $key ) {
			$order->delete_meta_data( $key );
		}
		/* translators: %s: tracking code */
		$order->add_order_note( sprintf( __( 'Tracking code %s removed: its Frenet label was cancelled.', 'woo-shipping-gateway' ), $code ) );
	}

	/**
	 * Schedules a label check in one minute.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  1-based attempt.
	 * @return void
	 */
	public static function schedule_poll( $order_id, $attempt ) {
		if ( $attempt <= self::POLL_MAX ) {
			self::schedule_job( self::POLL_HOOK, MINUTE_IN_SECONDS, $order_id, $attempt );
		}
	}

	/**
	 * Removes the pending checks of one order (they carry the order id and the attempt).
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function unschedule_poll( $order_id ) {
		for ( $attempt = 1; $attempt <= self::POLL_MAX; $attempt++ ) {
			$args = self::job_args( $order_id, $attempt );
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::POLL_HOOK, $args, self::JOB_GROUP );
			}
			wp_clear_scheduled_hook( self::POLL_HOOK, array_values( $args ) );
		}
	}

	/**
	 * Schedules one run of a hook for an order, once: Action Scheduler when WooCommerce has it, else WP-Cron.
	 *
	 * @param string $hook     Hook.
	 * @param int    $delay    Seconds from now.
	 * @param int    $order_id Order id.
	 * @param int    $attempt  1-based attempt.
	 * @return void
	 */
	private static function schedule_job( $hook, $delay, $order_id, $attempt ) {
		$args = self::job_args( $order_id, $attempt );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			$queued = function_exists( 'as_has_scheduled_action' )
				? as_has_scheduled_action( $hook, $args, self::JOB_GROUP )
				: false !== as_next_scheduled_action( $hook, $args, self::JOB_GROUP );
			if ( ! $queued ) {
				as_schedule_single_action( time() + $delay, $hook, $args, self::JOB_GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( $hook, array_values( $args ) ) ) {
			wp_schedule_single_event( time() + $delay, $hook, array_values( $args ) );
		}
	}

	/**
	 * Arguments of a poll or recover job, as Action Scheduler keeps them. Pure.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  1-based attempt.
	 * @return array{order_id: int, attempt: int}
	 */
	public static function job_args( $order_id, $attempt ) {
		return array(
			'order_id' => (int) $order_id,
			'attempt'  => (int) $attempt,
		);
	}

	/**
	 * Order id and attempt of a job, whether they come as two values (WP-Cron, Action Scheduler) or one array. Pure.
	 *
	 * @param mixed $order_id Order id, or the job arguments.
	 * @param mixed $attempt  Attempt.
	 * @return array{0: int, 1: int}
	 */
	public static function from_job( $order_id, $attempt ) {
		if ( is_array( $order_id ) ) {
			$attempt  = $order_id['attempt'] ?? ( $order_id[1] ?? $attempt );
			$order_id = $order_id['order_id'] ?? ( $order_id[0] ?? 0 );
		}
		return array( (int) $order_id, max( 1, (int) $attempt ) );
	}

	/**
	 * Cron: retries the label; after POLL_MAX attempts leaves a note.
	 *
	 * @param int|array<string, int> $order_id Order id, or the job arguments.
	 * @param int                    $attempt  Attempt.
	 * @return void
	 */
	public static function poll( $order_id, $attempt = 1 ) {
		list( $order_id, $attempt ) = self::from_job( $order_id, $attempt );
		$order                      = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! self::has_shipment( $order ) || $order->get_meta( '_frenet_label_ready' ) ) {
			return;
		}
		if ( self::fetch_label( $order ) ) {
			// Paid after all (payment without answer): the Notes column has nothing to say any more.
			self::clear_issue( $order );
			return;
		}
		if ( $attempt >= self::POLL_MAX ) {
			$status = self::real_status( (string) $order->get_meta( '_frenet_shipment_id' ) );
			if ( null !== $status ) {
				$order->update_meta_data( '_frenet_shipment_status', (string) $status );
			}
			if ( in_array( null !== $status ? $status : (int) $order->get_meta( '_frenet_shipment_status' ), self::UNPAID_STATUSES, true ) ) {
				$unpaid = __( 'The Frenet label was not paid: Frenet did not charge it. Check the wallet balance and pay it in Labels.', 'woo-shipping-gateway' );
				$order->add_order_note( $unpaid );
				self::set_issue( $order, $unpaid );
				return;
			}
			$order->add_order_note( __( 'Frenet has not released the label after 10 minutes. Check the shipment in the Frenet panel.', 'woo-shipping-gateway' ) );
			$order->save();
			return;
		}
		self::schedule_poll( $order_id, $attempt + 1 );
	}

	/**
	 * Whether a failed call may still have reached Frenet: no answer (timeout) or a gateway error. Pure: unit tested.
	 *
	 * @param WP_Error $error Error of WC_Frenet_Labels_Api.
	 * @return bool
	 */
	public static function unknown_outcome( WP_Error $error ) {
		return in_array( $error->get_error_code(), array( 'http_request_failed', 'frenet_labels_http_502', 'frenet_labels_http_503', 'frenet_labels_http_504' ), true );
	}

	/**
	 * Id of a live shipment Frenet created for a Frenet order id ("156-3"), among the newest FIND_PAGES pages of 50;
	 * '' when there is none.
	 *
	 * @param string $frenet_id Order.Id sent to Frenet.
	 * @return string
	 */
	public static function find_created( $frenet_id ) {
		for ( $page = 0; $page < self::FIND_PAGES; $page++ ) {
			$list = self::shipments( $page, 50 );
			if ( is_wp_error( $list ) ) {
				return '';
			}
			foreach ( $list['shipments'] as $s ) {
				$s = (array) $s;
				if ( (string) ( WC_Frenet_Labels_Api::field( $s, 'orderId' ) ?? '' ) === (string) $frenet_id
					&& ! in_array( (int) ( WC_Frenet_Labels_Api::field( $s, 'shipmentStatus' ) ?? 0 ), self::GONE_STATUSES, true ) ) {
					return (string) ( WC_Frenet_Labels_Api::field( $s, 'shipmentId' ) ?? '' );
				}
			}
			if ( count( $list['shipments'] ) < 50 ) {
				return '';
			}
		}
		return '';
	}

	/**
	 * Schedules the search of an unanswered creation in two minutes.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  1-based attempt.
	 * @return void
	 */
	public static function schedule_recover( $order_id, $attempt ) {
		self::schedule_job( self::RECOVER_HOOK, 2 * MINUTE_IN_SECONDS, $order_id, $attempt );
	}

	/**
	 * Cron: looks for the shipment of an unanswered creation. Found → stored on the order and paid like any other;
	 * not found after RECOVER_MAX tries → the order can be created again.
	 *
	 * @param int|array<string, int> $order_id Order id, or the job arguments.
	 * @param int                    $attempt  Attempt.
	 * @return void
	 */
	public static function recover( $order_id, $attempt = 1 ) {
		list( $order_id, $attempt ) = self::from_job( $order_id, $attempt );
		$order                      = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || '' === (string) $order->get_meta( self::RECOVER ) ) {
			return;
		}
		$id = self::find_created( (string) $order->get_meta( self::RECOVER ) );
		if ( '' !== $id ) {
			list( $service, $journey ) = array_pad( (array) json_decode( (string) $order->get_meta( self::RECOVER_SERVICE ), true ), 2, '' );
			/* translators: %s: shipment id */
			$order->add_order_note( sprintf( __( 'Frenet created shipment %s although it did not answer at the time.', 'woo-shipping-gateway' ), $id ) );
			self::create_result( $order, self::remember_created( $order, $id, (array) $service, (string) $journey ) );
			return;
		}
		if ( $attempt >= self::RECOVER_MAX ) {
			$gone = __( 'Frenet did not create the shipment that went unanswered. Nothing was charged; the label can be created again.', 'woo-shipping-gateway' );
			$order->delete_meta_data( self::RECOVER );
			$order->delete_meta_data( self::RECOVER_SERVICE );
			$order->delete_meta_data( self::RECOVER_AT );
			$order->add_order_note( $gone );
			self::set_issue( $order, $gone );
			return;
		}
		self::schedule_recover( $order_id, $attempt + 1 );
	}

	/**
	 * Why Frenet will refuse this recipient, said before calling it ('' when nothing is missing). Pure: unit tested.
	 *
	 * @param array<string, string> $to WC_Frenet_Labels_Payload::recipient().
	 * @return string
	 */
	public static function recipient_problem( array $to ) {
		if ( ! WC_Frenet_Br_Document::is_valid( (string) ( $to['document'] ?? '' ) ) ) {
			return __( 'The order has no valid CPF or CNPJ, and Frenet requires it on the label. Click the recipient under the destination and complete it. If the checkout asks for it under another name, choose that field in Frenet > Settings > Checkout fields. Nothing was charged.', 'woo-shipping-gateway' );
		}
		list( , $number ) = WC_Frenet_Labels_Payload::street_parts( (string) ( $to['address_1'] ?? '' ), (string) ( $to['number'] ?? '' ), (string) ( $to['neighborhood'] ?? '' ) );
		if ( '' === $number ) {
			return __( 'The shipping address has no house number, and Frenet requires it. Click the recipient under the destination and complete it ("S/N" when there is none). Nothing was charged.', 'woo-shipping-gateway' );
		}
		return '';
	}

	/**
	 * Real status at Frenet (GET /shipments/{id}); null when Frenet does not answer.
	 *
	 * @param string $id Shipment id.
	 * @return int|null
	 */
	public static function real_status( $id ) {
		$state = self::shipment_state( $id );
		return $state ? $state['status'] : null;
	}

	/**
	 * Cancels a shipment: paid → POST /cancel (Frenet refunds the wallet), unpaid → DELETE.
	 * Frenet may answer an error and still schedule the cancellation, so the status read afterwards decides.
	 *
	 * @param string $id Shipment id.
	 * @return array{status: int, refunded: bool}|WP_Error
	 */
	public static function cancel( $id ) {
		$id     = (string) $id;
		$order  = self::order_for( $id );
		$status = self::real_status( $id );
		if ( null === $status ) {
			$status = $order ? (int) $order->get_meta( '_frenet_shipment_status' ) : 0;
		}
		$paid = false;
		if ( ! in_array( $status, self::GONE_STATUSES, true ) ) {
			$paid = ! in_array( $status, self::UNPAID_STATUSES, true );
			$paid
				? WC_Frenet_Labels_Api::whitelabel( 'POST', '/shipments/' . rawurlencode( $id ) . '/cancel' )
				: WC_Frenet_Labels_Api::whitelabel( 'DELETE', '/shipments/' . rawurlencode( $id ) );
			$after = self::real_status( $id );
			if ( null === $after ) {
				/* translators: %s: shipment id */
				return new WP_Error( 'frenet_labels_cancel_unknown', sprintf( __( 'Frenet did not confirm whether shipment %s was cancelled. Nothing changed in the store: try again in a moment.', 'woo-shipping-gateway' ), $id ) );
			}
			if ( self::STATUS_PENDING_PAYMENT === $after && ( ! $order || 'panel' !== (string) $order->get_meta( '_frenet_label_journey' ) ) ) {
				/* translators: %s: shipment id */
				return new WP_Error( 'frenet_labels_cancel_held', sprintf( __( 'Frenet holds the wallet balance for shipment %s, whose payment did not go through, and it cannot be cancelled or deleted now. Pay it in Labels after adding balance, or contact Frenet support to release it.', 'woo-shipping-gateway' ), $id ) );
			}
			if ( ! in_array( $after, self::GONE_STATUSES, true ) ) {
				/* translators: 1: shipment id, 2: status name */
				return new WP_Error( 'frenet_labels_cancel', sprintf( __( 'Frenet did not cancel shipment %1$s (%2$s). Cancel it in the Frenet panel.', 'woo-shipping-gateway' ), $id, self::status_label( $after ) ) );
			}
			$status = $after;
		}
		self::forget_wallet();
		if ( $order ) {
			$order->update_meta_data( '_frenet_shipment_status', (string) $status );
			$order->delete_meta_data( '_frenet_label_ready' );
			// The shopkeeper acted on the failed label: the order starts over without the old note.
			$order->delete_meta_data( self::ISSUE );
			self::unschedule_poll( $order->get_id() );
			self::forget_label_tracking( $order, $id );
			$order->add_order_note(
				$paid
					/* translators: %s: shipment id */
					? sprintf( __( 'Frenet label %s cancelled. Frenet returns the amount to the wallet (usually overnight).', 'woo-shipping-gateway' ), $id )
					/* translators: %s: shipment id */
					: sprintf( __( 'Unpaid Frenet shipment %s deleted.', 'woo-shipping-gateway' ), $id )
			);
			$order->save();
		}
		return array(
			'status'   => $status,
			'refunded' => $paid,
		);
	}

	/**
	 * Mercado Pago checkout of a wallet deposit (POST /wallet/deposit → PreferenceId).
	 * Frenet credits the wallet when Mercado Pago confirms; NotificationUrl only tells this store to refresh the balance.
	 *
	 * @param float  $value   Amount in BRL.
	 * @param string $back    Admin URL Mercado Pago returns to (gets deposit=success|failure|pending).
	 * @param string $notify  URL Frenet calls when the deposit changes.
	 * @return string|WP_Error Checkout URL.
	 */
	public static function deposit( $value, $back, $notify ) {
		$value = round( (float) $value, 2 );
		if ( $value < self::DEPOSIT_MIN ) {
			/* translators: %s: minimum amount, e.g. R$ 5,00 */
			return new WP_Error( 'frenet_labels_deposit_value', sprintf( __( 'Type an amount of at least %s.', 'woo-shipping-gateway' ), self::money( self::DEPOSIT_MIN ) ) );
		}
		// The wallet has a limit: Frenet tells how much more it takes (availableBalanceForDeposit).
		$wallet = self::wallet();
		if ( ! is_wp_error( $wallet ) && ( $wallet['room'] ?? 0 ) > 0 && $value > $wallet['room'] ) {
			/* translators: %s: maximum amount, e.g. R$ 11.800,00 */
			return new WP_Error( 'frenet_labels_deposit_value', sprintf( __( 'Your Frenet wallet takes up to %s more right now.', 'woo-shipping-gateway' ), self::money( $wallet['room'] ) ) );
		}
		// Mercado Pago only returns to https pages ("back_url.success must be defined" otherwise, validated live 2026-10-27):
		// an admin on http comes back through the Frenet panel, which shows the same wallet.
		$https = 'https' === wp_parse_url( (string) $back, PHP_URL_SCHEME );
		$to    = static function ( $result ) use ( $https, $back ) {
			return $https ? add_query_arg( 'deposit', $result, $back ) : WC_Frenet_Labels_Admin::PANEL;
		};
		$res   = WC_Frenet_Labels_Api::whitelabel(
			'POST',
			'/wallet/deposit',
			array(
				'Value'           => $value,
				'NotificationUrl' => add_query_arg( 'k', WC_Frenet_Labels_Settings::deposit_key(), $notify ),
				'CallbackUrls'    => array(
					'SuccessUrl' => $to( 'success' ),
					'FailureUrl' => $to( 'failure' ),
					'PendingUrl' => $to( 'pending' ),
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$preference = (string) ( WC_Frenet_Labels_Api::field( $res, 'preferenceId' ) ?? '' );
		if ( '' === $preference ) {
			// A refused token comes back as HTTP 200 with only a "message": say which one (validated live 2026-10-27).
			$raw = (string) ( WC_Frenet_Labels_Api::field( $res, 'message' ) ?? '' );
			return new WP_Error( 'frenet_labels_deposit', '' !== WC_Frenet_Labels_Api::refused( $raw ) ? WC_Frenet_Labels_Api::clean_error( $raw ) : __( 'Frenet did not start the payment. Nothing was charged; try again or add balance in the Frenet panel.', 'woo-shipping-gateway' ) );
		}
		self::forget_wallet();
		$init_point = (string) ( WC_Frenet_Labels_Api::field( $res, 'initPoint' ) ?? '' );
		return self::allowed_checkout( $init_point ) ? $init_point : self::checkout_url( $preference );
	}

	/**
	 * Whether a payment link Frenet returned can be opened: only Mercado Pago over https. Pure.
	 *
	 * @param string $url Link.
	 * @return bool
	 */
	public static function allowed_checkout( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return false;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		return 0 === strpos( $url, 'https://' ) && (bool) preg_match( '/(^|\.)mercadopago\.com(\.[a-z]{2})?$/', $host );
	}

	/**
	 * Whether a label URL Frenet returned can be opened: only Frenet's own hosts over https. Pure.
	 *
	 * @param string $url Link.
	 * @return bool
	 */
	public static function allowed_label_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return false;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return 0 === strpos( $url, 'https://' ) && (bool) preg_match( '/(^|\.)frenet\.com\.br$/', $host );
	}

	/**
	 * Mercado Pago Checkout Pro URL of a preference. Pure.
	 *
	 * @param string $preference PreferenceId.
	 * @return string
	 */
	public static function checkout_url( $preference ) {
		return 'https://www.mercadopago.com.br/checkout/v1/redirect?pref_id=' . rawurlencode( (string) $preference );
	}

	/**
	 * Wallet (GET /wallet), cached five minutes; a failed read is cached one minute, so an outage does not make every
	 * Frenet page wait for the timeout.
	 *
	 * @param bool $fresh Skip the cache.
	 * @return array{balance: float, labels: int, room: float}|WP_Error
	 */
	public static function wallet( $fresh = false ) {
		if ( ! $fresh ) {
			$cached = get_transient( self::wallet_key() );
			if ( is_array( $cached ) ) {
				return $cached;
			}
			$failed = get_transient( self::wallet_key() . '_error' );
			if ( is_array( $failed ) ) {
				return new WP_Error( (string) ( $failed['code'] ?? 'frenet_labels_wallet' ), (string) ( $failed['message'] ?? '' ) );
			}
		}
		$res = WC_Frenet_Labels_Api::whitelabel( 'GET', '/wallet' );
		// A refused token comes back as HTTP 200 with only a "message" (validated live 2026-10-27): not a R$ 0,00 wallet.
		if ( ! is_wp_error( $res ) && null === WC_Frenet_Labels_Api::field( $res, 'balance' ) ) {
			$raw     = (string) ( WC_Frenet_Labels_Api::field( $res, 'message' ) ?? '' );
			$msg     = WC_Frenet_Labels_Api::clean_error( $raw );
			$refused = WC_Frenet_Labels_Api::refused( $raw );
			$res     = new WP_Error( '' !== $refused ? 'frenet_labels_' . $refused . '_token' : 'frenet_labels_wallet', '' !== $msg ? $msg : __( 'Frenet did not return the wallet balance.', 'woo-shipping-gateway' ) );
		}
		if ( is_wp_error( $res ) ) {
			set_transient(
				self::wallet_key() . '_error',
				array(
					'code'    => $res->get_error_code(),
					'message' => $res->get_error_message(),
				),
				MINUTE_IN_SECONDS
			);
			return $res;
		}
		delete_transient( self::wallet_key() . '_error' );
		$wallet = array(
			'balance' => (float) ( WC_Frenet_Labels_Api::field( $res, 'balance' ) ?? 0 ),
			'labels'  => (int) ( WC_Frenet_Labels_Api::field( $res, 'labelLimit' ) ?? 0 ),
			// What the wallet still takes before its limit (walletLimit - balance): the most one deposit can add.
			'room'    => (float) ( WC_Frenet_Labels_Api::field( $res, 'availableBalanceForDeposit' ) ?? 0 ),
		);
		set_transient( self::wallet_key(), $wallet, 5 * MINUTE_IN_SECONDS );
		return $wallet;
	}

	/**
	 * Cache key of the wallet of the tokens in use: changing or removing a token never shows the old account's balance.
	 *
	 * @return string
	 */
	public static function wallet_key() {
		$account = WC_Frenet_Labels_Settings::store_token() . '|' . WC_Frenet_Labels_Settings::partner_token() . '|' . WC_Frenet_Labels_Settings::api_url();
		return self::WALLET . '_' . substr( md5( $account ), 0, 12 );
	}

	/**
	 * Forgets the cached balance (after buying, cancelling, depositing or saving the settings).
	 *
	 * @return void
	 */
	public static function forget_wallet() {
		delete_transient( self::wallet_key() );
		delete_transient( self::wallet_key() . '_error' );
		// Key used up to 2.1.25: dropped so it never comes back.
		delete_transient( self::WALLET );
	}

	/**
	 * One page of the wallet statement (GET /wallet/demonstrative, page starts at 0), newest first.
	 *
	 * Frenet sends every value as a positive number and the balance after the operation (validated live 2026-11-04),
	 * so the sign comes from how the balance moved: up is money in, down is money out, equal is only informative.
	 *
	 * @param int $page     Page.
	 * @param int $per_page Rows.
	 * @return array{total: int, operations: array<int, array{date: string, type: string, description: string, value: float, balance: float, sign: int}>}|WP_Error
	 */
	public static function statement( $page, $per_page ) {
		$res = WC_Frenet_Labels_Api::whitelabel( 'GET', '/wallet/demonstrative?page=' . max( 0, (int) $page ) . '&perPage=' . max( 1, (int) $per_page ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$rows = WC_Frenet_Labels_Api::field( $res, 'operations' );
		if ( ! is_array( $rows ) ) {
			$raw = (string) ( WC_Frenet_Labels_Api::field( $res, 'message' ) ?? '' );
			$msg = WC_Frenet_Labels_Api::clean_error( $raw );
			return new WP_Error( 'frenet_labels_statement', '' !== $msg ? $msg : __( 'Frenet did not return the wallet statement.', 'woo-shipping-gateway' ) );
		}
		return array(
			'total'      => (int) ( WC_Frenet_Labels_Api::field( $res, 'total' ) ?? count( $rows ) ),
			'operations' => self::statement_rows( $rows ),
		);
	}

	/**
	 * Normalised statement rows with the sign of each operation. Pure.
	 *
	 * @param array<int, mixed> $rows Operations as Frenet sends them, newest first.
	 * @return array<int, array{date: string, type: string, description: string, value: float, balance: float, sign: int}>
	 */
	public static function statement_rows( array $rows ) {
		$out  = array();
		$rows = array_values( $rows );
		foreach ( $rows as $i => $row ) {
			$row     = (array) $row;
			$type    = (string) ( $row['operationType'] ?? ( $row['OperationType'] ?? '' ) );
			$text    = (string) ( $row['description'] ?? ( $row['Description'] ?? '' ) );
			$value   = WC_Frenet_Labels_Compare::to_float( $row['operationValue'] ?? ( $row['OperationValue'] ?? 0 ) );
			$balance = WC_Frenet_Labels_Compare::to_float( $row['balance'] ?? ( $row['Balance'] ?? 0 ) );
			$older   = isset( $rows[ $i + 1 ] ) ? (array) $rows[ $i + 1 ] : null;
			if ( null !== $older ) {
				$delta = round( $balance - WC_Frenet_Labels_Compare::to_float( $older['balance'] ?? ( $older['Balance'] ?? 0 ) ), 2 );
				$sign  = $delta > 0 ? 1 : ( $delta < 0 ? -1 : 0 );
			} else {
				// The oldest row of the page has nothing to compare with: go by the kind of operation.
				$sign = in_array( $type, array( 'Aprovado', 'Credito ao cliente' ), true ) ? 1 : ( in_array( $type, array( 'Liberado', 'Bloqueado' ), true ) && false !== stripos( $text, 'pagamento' ) ? -1 : 0 );
			}
			$out[] = array(
				'date'        => (string) ( $row['eventDateTime'] ?? ( $row['EventDateTime'] ?? '' ) ),
				'type'        => $type,
				'description' => $text,
				'value'       => $value,
				'balance'     => $balance,
				'sign'        => 0.0 === $value ? 0 : $sign,
			);
		}
		return $out;
	}

	/**
	 * One page of the account's shipments (page starts at 0).
	 *
	 * @param int $page     Page.
	 * @param int $per_page Rows.
	 * @return array{total: int, shipments: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function shipments( $page, $per_page ) {
		$res = WC_Frenet_Labels_Api::whitelabel( 'GET', '/shipments?page=' . max( 0, (int) $page ) . '&per_page=' . max( 1, (int) $per_page ) );
		if ( is_wp_error( $res ) ) {
			// An account without shipments yet answers 404 ("not found") instead of an empty list: that is not an error.
			// A refused partner token is a 404 too, with "acesso negado para o parceiro" (validated live 2026-10-27).
			$data = (array) $res->get_error_data();
			if ( 404 === (int) ( $data['status'] ?? 0 ) && '' === ( $data['refused'] ?? '' ) ) {
				return array(
					'total'     => 0,
					'shipments' => array(),
				);
			}
			return $res;
		}
		return array(
			'total'     => (int) ( WC_Frenet_Labels_Api::field( $res, 'total' ) ?? 0 ),
			'shipments' => array_values( (array) ( WC_Frenet_Labels_Api::field( $res, 'shipments' ) ?? array() ) ),
		);
	}

	/**
	 * One PDF with every label (POST /shipments/batch/label/generate, "document" in base64).
	 *
	 * @param array<int, string> $ids Shipment ids.
	 * @return array{pdf: string, failed: array<int, string>}|WP_Error
	 */
	public static function batch_pdf( array $ids ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return new WP_Error( 'frenet_labels_none', __( 'Select at least one paid label.', 'woo-shipping-gateway' ) );
		}
		$res = WC_Frenet_Labels_Api::whitelabel( 'POST', '/shipments/batch/label/generate', $ids );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$pdf    = base64_decode( (string) ( WC_Frenet_Labels_Api::field( $res, 'document' ) ?? '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the Frenet API returns the PDF in base64.
		$failed = array();
		foreach ( (array) ( WC_Frenet_Labels_Api::field( $res, 'items' ) ?? array() ) as $item ) {
			if ( is_array( $item ) && ! empty( WC_Frenet_Labels_Api::field( $item, 'errors' ) ) ) {
				$failed[] = (string) WC_Frenet_Labels_Api::field( $item, 'shipmentId' );
			}
		}
		if ( ! is_string( $pdf ) || 0 !== strpos( $pdf, '%PDF' ) ) {
			return new WP_Error( 'frenet_labels_pdf', __( 'Frenet did not generate the PDF. Only paid labels can be printed; try again in a minute.', 'woo-shipping-gateway' ) );
		}
		return array(
			'pdf'    => $pdf,
			'failed' => array_values( array_unique( $failed ) ), // Frenet repeats the item of a label it cannot print.
		);
	}

	/**
	 * Local order of a Frenet shipment, or null.
	 *
	 * @param string $id Shipment id.
	 * @return WC_Order|null
	 */
	public static function order_for( $id ) {
		$orders = wc_get_orders(
			array(
				'limit'      => 1,
				'meta_key'   => '_frenet_shipment_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup by shipment id.
				'meta_value' => (string) $id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);
		return $orders && $orders[0] instanceof WC_Order ? $orders[0] : null;
	}

	/**
	 * Status name for the shopkeeper.
	 *
	 * @param int $status ShipmentStatus.
	 * @return string
	 */
	public static function status_label( $status ) {
		$names = self::status_names();
		/* translators: %d: status number */
		return $names[ (int) $status ] ?? sprintf( __( 'Status %d', 'woo-shipping-gateway' ), (int) $status );
	}

	/**
	 * All status names.
	 *
	 * @return array<int, string>
	 */
	public static function status_names() {
		return array(
			self::STATUS_CREATED          => __( 'Created', 'woo-shipping-gateway' ),
			self::STATUS_PENDING_PAYMENT  => __( 'Awaiting payment', 'woo-shipping-gateway' ),
			self::STATUS_PAYMENT_FAILED   => __( 'Payment not completed', 'woo-shipping-gateway' ),
			self::STATUS_PAID             => __( 'Paid', 'woo-shipping-gateway' ),
			self::STATUS_POSTED           => __( 'Posted', 'woo-shipping-gateway' ),
			self::STATUS_CANCEL_SCHEDULED => __( 'Cancellation scheduled', 'woo-shipping-gateway' ),
			self::STATUS_CANCELLED        => __( 'Cancelled', 'woo-shipping-gateway' ),
			self::STATUS_DELETED          => __( 'Deleted', 'woo-shipping-gateway' ),
			self::STATUS_AT_DROP_OFF      => __( 'Delivered at the drop-off point', 'woo-shipping-gateway' ),
		);
	}

	/**
	 * Pill tone: ok, wait, bad, off.
	 *
	 * @param int $status ShipmentStatus.
	 * @return string
	 */
	public static function status_tone( $status ) {
		$status = (int) $status;
		if ( in_array( $status, self::PAID_STATUSES, true ) ) {
			return 'ok';
		}
		if ( self::STATUS_PAYMENT_FAILED === $status ) {
			return 'bad';
		}
		return in_array( $status, self::GONE_STATUSES, true ) ? 'off' : 'wait';
	}

	/**
	 * "R$ 1.234,50".
	 *
	 * @param float $value Amount.
	 * @return string
	 */
	public static function money( $value ) {
		return 'R$ ' . number_format( (float) $value, 2, ',', '.' );
	}
}
