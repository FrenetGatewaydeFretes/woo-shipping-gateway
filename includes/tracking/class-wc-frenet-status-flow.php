<?php
/**
 * Frenet status flow: moves the order through the Frenet statuses from the entry status to the exit status.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * The flow starts when a paid order reaches the entry status (Processing by default), follows the label (created,
 * paid, posted) and the tracking events, and ends at the exit status (Completed by default) when Frenet reports the
 * delivery. It only moves orders that are in the entry status or in a Frenet status, never back to an earlier step,
 * skips the statuses turned off, and stops for good on an order whose status someone changed by hand. After the exit
 * status the order can go on to a completion status (WC_Frenet_After_Delivery), and a return reported during the
 * return period takes it to "Returning".
 *
 * Order meta (HPOS-safe, always through WC_Order):
 *   _frenet_flow_manual         time the status was changed by hand: the automation leaves the order alone
 *   _frenet_flow_label_status   label status (ShipmentStatus) the flow already handled
 */
class WC_Frenet_Status_Flow {

	const MANUAL        = '_frenet_flow_manual';
	const LABEL_SEEN    = '_frenet_flow_label_status';
	const ENTRY         = 'entry';
	const DEFAULT_IN    = 'processing';
	const DEFAULT_OUT   = 'completed';
	const NEVER_IN      = array( 'pending', 'failed', 'cancelled', 'refunded', 'checkout-draft' );
	const NOT_ENTRY     = array( 'on-hold', 'completed' );
	const NOT_EXIT      = array( 'on-hold', 'processing' );
	const BACK_TO_ENTRY = 2;

	/**
	 * Modes of the Autocomplete WooCommerce Orders plugin that complete every paid order at once.
	 *
	 * @var array<int, string>
	 */
	const AUTOCOMPLETE_ALL = array( 'all', 'paid' );

	/**
	 * Whether a status change in progress comes from the flow itself.
	 *
	 * @var bool
	 */
	private static $moving = false;

	/**
	 * Status the flow is moving an order to (without "wc-"), while it does.
	 *
	 * @var string
	 */
	private static $target = '';

	/**
	 * Orders another plugin took out of the status the flow was moving them to, in the same change: order id → status.
	 *
	 * @var array<int, string>
	 */
	private static $taken = array();

	/**
	 * Whether the status change in progress must not e-mail the customer.
	 *
	 * @var bool
	 */
	private static $quiet = false;

	/**
	 * Label statuses (ShipmentStatus) waiting to move their order once it is saved: order object → [order id, status].
	 *
	 * @var array<int, array{0: int, 1: int}>
	 */
	private static $label_moves = array();

	/**
	 * Statuses picked in the settings checked in this request: status → whether WooCommerce still lists it.
	 *
	 * @var array<string, bool>
	 */
	private static $exists = array();

	/**
	 * Whether WooCommerce is building its status list for exists().
	 *
	 * @var bool
	 */
	private static $checking = false;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_before_order_object_save', array( __CLASS__, 'label_saving' ) );
		add_action( 'woocommerce_after_order_object_save', array( __CLASS__, 'label_saved' ) );
	}

	/**
	 * Whether the automatic status is on.
	 *
	 * @return bool
	 */
	public static function on() {
		return WC_Frenet_Labels_Settings::on( 'tracking_status' );
	}

	/**
	 * Whether Autocomplete WooCommerce Orders completes every paid order at once, so it skips the Frenet statuses.
	 *
	 * @return bool
	 */
	public static function autocompleted() {
		return defined( 'ACO_PLUGIN_FILE' ) && in_array( (string) get_option( 'wc_silkwave_aco_mode', '' ), self::AUTOCOMPLETE_ALL, true );
	}

	/**
	 * Whether the status e-mails must stay quiet for the change in progress.
	 *
	 * @return bool
	 */
	public static function quiet() {
		return self::$quiet;
	}

	/**
	 * Entry status (without "wc-"): where the flow and the automatic shipments start. Processing when the status saved
	 * can no longer be the entry or no longer exists.
	 *
	 * @return string
	 */
	public static function entry() {
		$entry = self::bare( WC_Frenet_Labels_Settings::get( 'flow_entry' ) );
		return self::can_enter( $entry ) && self::exists( $entry ) ? $entry : self::DEFAULT_IN;
	}

	/**
	 * Whether WooCommerce still lists a status picked in the settings (the status of another plugin is gone once that
	 * plugin is off). Taken as listed until WordPress is loaded and while WooCommerce builds its list.
	 *
	 * @param string $status Status without "wc-".
	 * @return bool
	 */
	public static function exists( $status ) {
		if ( in_array( $status, array( self::DEFAULT_IN, self::DEFAULT_OUT ), true ) || WC_Frenet_Order_Statuses::is_frenet( $status ) || self::$checking || ! did_action( 'wp_loaded' ) ) {
			return true;
		}
		if ( ! isset( self::$exists[ $status ] ) ) {
			self::$checking = true;
			try {
				self::$exists[ $status ] = isset( wc_get_order_statuses()[ 'wc-' . $status ] );
			} finally {
				self::$checking = false;
			}
		}
		return self::$exists[ $status ];
	}

	/**
	 * Whether a status (without "wc-") can be the entry: never "On hold" (awaiting payment), "Completed" (the end of the
	 * order and the default exit), an unpaid or cancelled status, nor a Frenet one.
	 *
	 * @param string $status Status without "wc-".
	 * @return bool
	 */
	public static function can_enter( $status ) {
		return '' !== $status
			&& ! in_array( $status, self::NEVER_IN, true )
			&& ! in_array( $status, self::NOT_ENTRY, true )
			&& ! WC_Frenet_Order_Statuses::is_frenet( $status );
	}

	/**
	 * Exit status (without "wc-"): where the order goes when Frenet reports the delivery ("Delivered" while none
	 * was saved and the automatic status is on). Completed when the status saved can no longer be the exit or no longer
	 * exists (WooCommerce would put the order back to "Pending payment").
	 *
	 * @return string
	 */
	public static function exit_status() {
		$exit = self::bare( WC_Frenet_Labels_Settings::get( 'flow_exit' ) );
		if ( '' === $exit ) {
			return self::on() ? WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::DELIVERED ) : self::DEFAULT_OUT;
		}
		return ! self::can_exit( $exit ) || ! self::exists( $exit ) || self::entry() === $exit ? self::DEFAULT_OUT : $exit;
	}

	/**
	 * Whether a status (without "wc-") can be the exit: a status where the order is finished, never "On hold" nor
	 * "Processing", an unpaid or cancelled status, nor a Frenet one other than "Delivered".
	 *
	 * @param string $status Status without "wc-".
	 * @return bool
	 */
	public static function can_exit( $status ) {
		$frenet = WC_Frenet_Order_Statuses::is_frenet( $status );
		return '' !== $status
			&& ! in_array( $status, self::NEVER_IN, true )
			&& ! in_array( $status, self::NOT_EXIT, true )
			&& ( ! $frenet || WC_Frenet_Order_Statuses::DELIVERED === WC_Frenet_Order_Statuses::with_prefix( $status ) );
	}

	/**
	 * Completion status (without "wc-"): where the order goes after the exit status, or '' when it stays there. Only a
	 * store status where the order is finished, other than the entry and the exit, that WooCommerce still lists.
	 *
	 * @return string
	 */
	public static function completion() {
		$status = self::bare( WC_Frenet_Labels_Settings::get( 'flow_completion' ) );
		return self::can_complete( $status ) && self::exists( $status ) && self::exit_status() !== $status && self::entry() !== $status ? $status : '';
	}

	/**
	 * Whether a status (without "wc-") can be the completion: one that can be the exit, other than a Frenet one.
	 *
	 * @param string $status Status without "wc-".
	 * @return bool
	 */
	public static function can_complete( $status ) {
		return self::can_exit( $status ) && ! WC_Frenet_Order_Statuses::is_frenet( $status );
	}

	/**
	 * Status without "wc-".
	 *
	 * @param string $status Status.
	 * @return string
	 */
	public static function bare( $status ) {
		return WC_Frenet_Order_Statuses::without_prefix( sanitize_key( (string) $status ) );
	}

	/**
	 * WooCommerce statuses (with "wc-") the merchant can pick as entry.
	 *
	 * @return array<string, string>
	 */
	public static function entry_options() {
		$out = array();
		foreach ( self::store_options() as $slug => $label ) {
			if ( self::can_enter( self::bare( $slug ) ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Statuses (with "wc-") the merchant can pick as exit: the store ones where an order is finished, plus "Delivered".
	 *
	 * @return array<string, string>
	 */
	public static function exit_options() {
		$labels = WC_Frenet_Order_Statuses::labels();
		$out    = array();
		foreach ( WC_Frenet_Order_Statuses::admin_names( self::store_options() + array( WC_Frenet_Order_Statuses::DELIVERED => $labels[ WC_Frenet_Order_Statuses::DELIVERED ] ) ) as $slug => $label ) {
			if ( self::can_exit( self::bare( $slug ) ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Statuses (with "wc-") the merchant can pick as completion: the store ones where an order is finished.
	 *
	 * @return array<string, string>
	 */
	public static function completion_options() {
		$out = array();
		foreach ( self::store_options() as $slug => $label ) {
			if ( self::can_complete( self::bare( $slug ) ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	/**
	 * WooCommerce statuses (with "wc-") that are neither unpaid, cancelled nor a Frenet one.
	 *
	 * @return array<string, string>
	 */
	private static function store_options() {
		$out = array();
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			if ( ! WC_Frenet_Order_Statuses::is_frenet( $slug ) && ! in_array( self::bare( $slug ), self::NEVER_IN, true ) ) {
				$out[ $slug ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Whether the status of an order was changed by hand since it entered the flow.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function manual( WC_Order $order ) {
		return '' !== (string) $order->get_meta( self::MANUAL );
	}

	/**
	 * Whether the order is where the flow works: paid and in the entry status, in the status that queues the automatic
	 * shipment, or in one of the Frenet statuses.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function in_flow( WC_Order $order ) {
		$status = $order->get_status();
		if ( self::entry() === $status ) {
			return self::paid( $order );
		}
		if ( self::automation_status( $status ) ) {
			return true;
		}
		return WC_Frenet_Order_Statuses::is_frenet( $status ) && self::exit_status() !== $status;
	}

	/**
	 * Whether a status (without "wc-") is the one that queues the automatic shipment, with the automation on, so the
	 * label bought there moves the order through the Frenet statuses. Never "Completed", the exit nor the completion
	 * status.
	 *
	 * @param string $status Status without "wc-".
	 * @return bool
	 */
	public static function automation_status( $status ) {
		return WC_Frenet_Labels_Auto::enabled()
			&& WC_Frenet_Labels_Auto::status() === $status
			&& self::can_enter( $status )
			&& self::exit_status() !== $status
			&& self::completion() !== $status;
	}

	/**
	 * Whether WooCommerce counts the order as paid: it has a paid date or is in a paid status (Processing, Completed).
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function paid( WC_Order $order ) {
		return null !== $order->get_date_paid() || $order->is_paid();
	}

	/**
	 * Step of a status in the flow: 0 for the entry, the Frenet step, 99 for the exit.
	 *
	 * @param string $status Status without "wc-".
	 * @return int
	 */
	public static function step( $status ) {
		if ( self::exit_status() === $status ) {
			return 99;
		}
		return WC_Frenet_Order_Statuses::STEPS[ WC_Frenet_Order_Statuses::with_prefix( $status ) ] ?? 0;
	}

	/**
	 * Where a target status takes the order, or '' when the flow must not move it. Pure for the given state: unit
	 * tested.
	 *
	 * "frenet-delivered" means the exit status and "entry" the entry status (the label failed or was cancelled, only
	 * from a Frenet status before the label was posted). A Frenet status turned off or set to "Manual" is skipped, and the flow never goes back a step.
	 *
	 * @param string $current Current status without "wc-".
	 * @param string $target  Frenet status without "wc-", or "entry".
	 * @return string Status without "wc-", or ''.
	 */
	public static function destination( $current, $target ) {
		if ( self::ENTRY === $target ) {
			return WC_Frenet_Order_Statuses::is_frenet( $current ) && self::step( $current ) <= self::BACK_TO_ENTRY ? self::entry() : '';
		}
		if ( WC_Frenet_Order_Statuses::DELIVERED === WC_Frenet_Order_Statuses::with_prefix( $target ) ) {
			$target = self::exit_status();
		} elseif ( ! WC_Frenet_Order_Statuses::is_frenet( $target ) || ! WC_Frenet_Order_Statuses::automatic( $target ) ) {
			return '';
		}
		if ( $target === $current || self::step( $target ) < self::step( $current ) ) {
			return '';
		}
		return $target;
	}

	/**
	 * Moves the order one step of the flow, when the automatic status is on and nobody changed the order by hand. A
	 * return during the return period takes the order from the exit or completion status back to "Returning".
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $target Frenet status without "wc-", or "entry".
	 * @param string   $note   Order note.
	 * @param bool     $notify E-mail the customer.
	 * @return bool Whether the status changed.
	 */
	public static function move( WC_Order $order, $target, $note, $notify = true ) {
		if ( ! self::on() || self::manual( $order ) ) {
			return false;
		}
		$from     = $order->get_status();
		$returned = WC_Frenet_After_Delivery::returned( $order, $target );
		$to       = $returned ? WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::RETURNING ) : '';
		if ( ! $returned && self::in_flow( $order ) ) {
			$to = self::destination( $from, $target );
		}
		if ( '' === $to ) {
			return false;
		}
		self::$moving = true;
		self::$target = $to;
		self::$quiet  = ! $notify || self::delay_ended( $from, $to );
		try {
			$order->update_status( $to, $note );
		} finally {
			self::$moving = false;
			self::$target = '';
			self::$quiet  = false;
		}
		$order = self::reloaded( $order );
		if ( $returned ) {
			WC_Frenet_After_Delivery::stop( $order );
		} elseif ( self::exit_status() === $to ) {
			WC_Frenet_After_Delivery::delivered( $order );
		}
		return true;
	}

	/**
	 * The order as saved when another plugin changed its status during the move (the copy in memory still has the
	 * status the flow gave it), else the order itself.
	 *
	 * @param WC_Order $order Order.
	 * @return WC_Order
	 */
	private static function reloaded( WC_Order $order ) {
		$id = (int) $order->get_id();
		if ( ! isset( self::$taken[ $id ] ) ) {
			return $order;
		}
		unset( self::$taken[ $id ] );
		$saved = wc_get_order( $id );
		return $saved instanceof WC_Order ? $saved : $order;
	}

	/**
	 * Moves the order from the exit status to the completion status, when the automatic status is on and nobody changed
	 * the order by hand.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $note  Order note.
	 * @return bool Whether the status changed.
	 */
	public static function complete( WC_Order $order, $note ) {
		$to = self::completion();
		if ( '' === $to || ! self::on() || self::manual( $order ) || self::exit_status() !== $order->get_status() ) {
			return false;
		}
		self::$moving = true;
		try {
			$order->update_status( $to, $note );
		} finally {
			self::$moving = false;
		}
		return true;
	}

	/**
	 * Whether a move only ends a delay the customer never saw ("Delayed" back to "In transit"): no e-mail to them.
	 *
	 * @param string $from Status without "wc-".
	 * @param string $to   Status without "wc-".
	 * @return bool
	 */
	public static function delay_ended( $from, $to ) {
		return WC_Frenet_Order_Statuses::DELAYED === WC_Frenet_Order_Statuses::with_prefix( $from )
			&& WC_Frenet_Order_Statuses::TRANSIT === WC_Frenet_Order_Statuses::with_prefix( $to );
	}

	/**
	 * Frenet label status (ShipmentStatus) → flow target: created or awaiting payment, paid, posted; failed payment,
	 * cancelled or deleted go back to the entry status; at the drop-off point changes nothing. Pure: unit tested.
	 *
	 * @param int $status ShipmentStatus.
	 * @return string Frenet status without "wc-", "entry" or ''.
	 */
	public static function target_for_label( $status ) {
		switch ( (int) $status ) {
			case WC_Frenet_Labels_Service::STATUS_CREATED:
			case WC_Frenet_Labels_Service::STATUS_PENDING_PAYMENT:
				return WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::LABEL );
			case WC_Frenet_Labels_Service::STATUS_PAID:
				return WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::AWAITING );
			case WC_Frenet_Labels_Service::STATUS_POSTED:
				return WC_Frenet_Order_Statuses::without_prefix( WC_Frenet_Order_Statuses::POSTED );
			case WC_Frenet_Labels_Service::STATUS_PAYMENT_FAILED:
			case WC_Frenet_Labels_Service::STATUS_CANCEL_SCHEDULED:
			case WC_Frenet_Labels_Service::STATUS_CANCELLED:
			case WC_Frenet_Labels_Service::STATUS_DELETED:
				return self::ENTRY;
		}
		return '';
	}

	/**
	 * Before an order is saved: when the label status changed, notes it in the same save and, with the automatic status
	 * on, leaves the move for after the save. A label status seen while the automation was off is never replayed.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function label_saving( $order ) {
		if ( self::$moving || ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		$status = (string) $order->get_meta( '_frenet_shipment_status' );
		if ( $status === (string) $order->get_meta( self::LABEL_SEEN ) ) {
			return;
		}
		$order->update_meta_data( self::LABEL_SEEN, $status );
		if ( '' !== $status && self::on() ) {
			self::$label_moves[ spl_object_id( $order ) ] = array( (int) $order->get_id(), (int) $status );
		}
	}

	/**
	 * After an order is saved: moves it to the step of the label status noted before the save.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function label_saved( $order ) {
		$key = $order instanceof WC_Order ? spl_object_id( $order ) : 0;
		if ( ! isset( self::$label_moves[ $key ] ) ) {
			return;
		}
		list( $id, $status ) = self::$label_moves[ $key ];
		unset( self::$label_moves[ $key ] );
		if ( 0 !== $id && $id !== (int) $order->get_id() ) {
			return;
		}
		$target = self::target_for_label( $status );
		if ( '' !== $target ) {
			/* translators: %s: Frenet label status */
			self::move( $order, $target, sprintf( __( 'Frenet label: %s.', 'woo-shipping-gateway' ), WC_Frenet_Labels_Service::status_label( $status ) ) );
		}
	}

	/**
	 * A status change the flow did not make, to or from a Frenet status, is a change by hand: the automation stops on
	 * that order from now on. Cancelled, refunded, failed or unpaid orders left the flow anyway, and so did an order in
	 * the exit or completion status with nothing left to wait for after the delivery: no pause note. A change another
	 * plugin makes inside a move of the flow is only noted, so the move goes on with the order as saved.
	 *
	 * @param int      $order_id Order id.
	 * @param string   $from     Previous status without "wc-".
	 * @param string   $to       New status without "wc-".
	 * @param WC_Order $order    Order.
	 * @return void
	 */
	public static function status_changed( $order_id, $from, $to, $order = null ) {
		if ( self::$moving ) {
			if ( '' !== self::$target && self::$target === (string) $from ) {
				self::$taken[ (int) $order_id ] = (string) $to;
			}
			return;
		}
		if ( ! self::on() ) {
			return;
		}
		if ( ! WC_Frenet_Order_Statuses::is_frenet( (string) $from ) && ! WC_Frenet_Order_Statuses::is_frenet( (string) $to ) ) {
			return;
		}
		if ( in_array( (string) $to, self::NEVER_IN, true ) ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || self::manual( $order ) ) {
			return;
		}
		if ( in_array( (string) $from, array( self::exit_status(), self::completion() ), true ) && ! WC_Frenet_After_Delivery::pending( $order ) ) {
			return;
		}
		$order->update_meta_data( self::MANUAL, (string) time() );
		$order->add_order_note( __( 'Frenet automatic status paused on this order: its status was changed outside the Frenet flow (by hand or by another plugin). From now on, change it by hand.', 'woo-shipping-gateway' ) );
		$order->save();
	}

	/**
	 * Statuses (without "wc-") of the orders the tracking still follows: the entry, the status that queues the automatic
	 * shipment, the usual paid ones and the Frenet steps before the delivery (never the exit nor the completion status).
	 *
	 * @return array<int, string>
	 */
	public static function open_statuses() {
		$open = array( 'processing', 'on-hold', self::entry() );
		if ( '' !== WC_Frenet_Labels_Auto::open_status() ) {
			$open[] = WC_Frenet_Labels_Auto::open_status();
		}
		foreach ( WC_Frenet_Order_Statuses::slugs() as $slug ) {
			if ( ! in_array( $slug, array( WC_Frenet_Order_Statuses::DELIVERED, WC_Frenet_Order_Statuses::RETURNING ), true ) ) {
				$open[] = WC_Frenet_Order_Statuses::without_prefix( $slug );
			}
		}
		return array_values( array_unique( array_diff( $open, array( self::exit_status(), self::completion() ) ) ) );
	}
}
