<?php
/**
 * Frenet order statuses: one per step of the label and of the tracking.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Order statuses that mirror the Frenet label (ShipmentStatus) and tracking (EventType) steps. Slugs stay ≤ 20
 * characters with "wc-". They exist only after the merchant imports them in Frenet > Settings (labels on), or on stores
 * that already used the automatic status; then each one can be turned off there. A status turned off keeps showing
 * while orders are still in it, so they never disappear from the order list. "Delivered" only shows when it is the
 * exit status of the flow (or still has orders).
 */
class WC_Frenet_Order_Statuses {

	const LABEL      = 'wc-frenet-label';
	const AWAITING   = 'wc-frenet-awaiting';
	const POSTED     = 'wc-frenet-posted';
	const TRANSIT    = 'wc-frenet-transit';
	const DELAYED    = 'wc-frenet-delayed';
	const DELIVERING = 'wc-frenet-delivering';
	const PICKUP     = 'wc-frenet-pickup';
	const DELIVERED  = 'wc-frenet-delivered';
	const RETURNING  = 'wc-frenet-returning';
	const LOST       = 'wc-frenet-lost';
	const KEPT       = 'woocommerce_frenet_statuses_kept';
	const IMPORTED   = 'woocommerce_frenet_statuses_used';

	/**
	 * How far each status is in the flow: the automation never moves an order to a lower step.
	 *
	 * @var array<string, int>
	 */
	const STEPS = array(
		self::LABEL      => 1,
		self::AWAITING   => 2,
		self::POSTED     => 3,
		self::TRANSIT    => 4,
		self::DELAYED    => 4,
		self::DELIVERING => 5,
		self::PICKUP     => 5,
		self::RETURNING  => 6,
		self::LOST       => 6,
		self::DELIVERED  => 7,
	);

	/**
	 * Statuses that are not a sale any more (reports and paid statuses leave them out).
	 *
	 * @var array<int, string>
	 */
	const NOT_PAID = array( self::RETURNING, self::LOST );

	/**
	 * Listed statuses of this request, by the settings they come from.
	 *
	 * @var array<string, array<int, string>>
	 */
	private static $listed = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		if ( ! self::imported() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_to_list' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'name_apart' ), 999 );
		add_action( 'init', array( __CLASS__, 'name_apart_counts' ), 999 );
		add_filter( 'woocommerce_order_is_paid_statuses', array( __CLASS__, 'paid' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( __CLASS__, 'reports' ) );
		add_filter( 'woocommerce_analytics_excluded_order_statuses', array( __CLASS__, 'analytics_excluded' ) );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'bulk_actions' ), 20 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'bulk_actions' ), 20 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'left' ), 10, 2 );
	}

	/**
	 * Whether the Frenet statuses exist on this store: imported by the merchant, or used by the automatic status before.
	 *
	 * @return bool
	 */
	public static function imported() {
		return (bool) get_option( self::IMPORTED ) || WC_Frenet_Labels_Settings::on( 'tracking_status' );
	}

	/**
	 * Imports the Frenet statuses into the store: from the next request on they are registered and listed, all of them
	 * on (the flow settings are saved first, so the store is not taken for one that used the statuses before the flow).
	 *
	 * @return void
	 */
	public static function import() {
		if ( ! self::imported() ) {
			WC_Frenet_Labels_Settings::update( array( 'flow_disabled' => WC_Frenet_Labels_Settings::get( 'flow_disabled' ) ) );
		}
		update_option( self::IMPORTED, 1, true );
	}

	/**
	 * Every status slug (with "wc-"), in the order of the flow, without translating anything: safe before "init".
	 *
	 * @return array<int, string>
	 */
	public static function slugs() {
		return array_keys( self::STEPS );
	}

	/**
	 * Statuses the merchant turns on or off ("Delivered" follows the exit status instead).
	 *
	 * @return array<int, string>
	 */
	public static function optional() {
		return array_values( array_diff( self::slugs(), array( self::DELIVERED ) ) );
	}

	/**
	 * Whether a slug (with or without "wc-") is one of the Frenet statuses.
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function is_frenet( $status ) {
		return isset( self::STEPS[ self::with_prefix( $status ) ] );
	}

	/**
	 * Status with "wc-".
	 *
	 * @param string $status Status with or without "wc-".
	 * @return string
	 */
	public static function with_prefix( $status ) {
		$status = (string) $status;
		return 0 === strpos( $status, 'wc-' ) ? $status : 'wc-' . $status;
	}

	/**
	 * Status without "wc-".
	 *
	 * @param string $status Status with or without "wc-".
	 * @return string
	 */
	public static function without_prefix( $status ) {
		$status = (string) $status;
		return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
	}

	/**
	 * Slug (with "wc-") → label shown in the admin.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			self::LABEL      => _x( 'Label created', 'Order status', 'woo-shipping-gateway' ),
			self::AWAITING   => _x( 'Awaiting posting', 'Order status', 'woo-shipping-gateway' ),
			self::POSTED     => _x( 'Posted', 'Order status', 'woo-shipping-gateway' ),
			self::TRANSIT    => _x( 'In transit', 'Order status', 'woo-shipping-gateway' ),
			self::DELAYED    => _x( 'Delayed', 'Order status', 'woo-shipping-gateway' ),
			self::DELIVERING => _x( 'Out for delivery', 'Order status', 'woo-shipping-gateway' ),
			self::PICKUP     => _x( 'Awaiting pickup', 'Order status', 'woo-shipping-gateway' ),
			self::DELIVERED  => _x( 'Delivered', 'Order status', 'woo-shipping-gateway' ),
			self::RETURNING  => _x( 'Returning', 'Order status', 'woo-shipping-gateway' ),
			self::LOST       => _x( 'Lost', 'Order status', 'woo-shipping-gateway' ),
		);
	}

	/**
	 * Slug (with "wc-") → the Frenet label status or tracking event it comes from.
	 *
	 * @return array<string, string>
	 */
	public static function sources() {
		return array(
			self::LABEL      => __( 'Label created or awaiting payment', 'woo-shipping-gateway' ),
			self::AWAITING   => __( 'Label paid', 'woo-shipping-gateway' ),
			self::POSTED     => __( 'Label posted, or the "Posted" tracking event', 'woo-shipping-gateway' ),
			self::TRANSIT    => __( 'Tracking event "In transit"', 'woo-shipping-gateway' ),
			self::DELAYED    => __( 'Tracking event "Delay"', 'woo-shipping-gateway' ),
			self::DELIVERING => __( 'Tracking event "Out for delivery"', 'woo-shipping-gateway' ),
			self::PICKUP     => __( 'Carrier event "Awaiting pickup"', 'woo-shipping-gateway' ),
			self::DELIVERED  => __( 'Tracking event "Delivered"', 'woo-shipping-gateway' ),
			self::RETURNING  => __( 'Tracking event "Returned to sender"', 'woo-shipping-gateway' ),
			self::LOST       => __( 'Tracking event "Lost"', 'woo-shipping-gateway' ),
		);
	}

	/**
	 * Whether the customer sees a status as it is; "Delayed" shows to them as "In transit".
	 *
	 * @param string $status Status with or without "wc-".
	 * @return bool
	 */
	public static function customer_sees( $status ) {
		return self::DELAYED !== self::with_prefix( $status );
	}

	/**
	 * Statuses turned off in the settings (with "wc-").
	 *
	 * @return array<int, string>
	 */
	public static function disabled() {
		$saved = array_filter( array_map( 'trim', explode( ',', WC_Frenet_Labels_Settings::get( 'flow_disabled' ) ) ) );
		return array_values( array_intersect( self::optional(), array_map( array( __CLASS__, 'with_prefix' ), $saved ) ) );
	}

	/**
	 * Whether the flow may move orders to a status: imported, on in the settings, and "Delivered" only as the exit
	 * status.
	 *
	 * @param string $status Status with or without "wc-".
	 * @return bool
	 */
	public static function enabled( $status ) {
		if ( ! self::imported() ) {
			return false;
		}
		$status = self::with_prefix( $status );
		if ( self::DELIVERED === $status ) {
			return self::DELIVERED === self::with_prefix( WC_Frenet_Status_Flow::exit_status() );
		}
		return isset( self::STEPS[ $status ] ) && ! in_array( $status, self::disabled(), true );
	}

	/**
	 * Statuses turned off that still had orders the last time they were counted.
	 *
	 * @return array<int, string>
	 */
	public static function kept() {
		$kept = get_option( self::KEPT, array() );
		return is_array( $kept ) ? array_values( array_intersect( self::slugs(), $kept ) ) : array();
	}

	/**
	 * Statuses listed in WooCommerce: the ones on, plus the ones off that still have orders. Worked out once per
	 * request for the same settings (WooCommerce asks for its statuses many times on each screen).
	 *
	 * @return array<int, string>
	 */
	public static function listed() {
		if ( ! self::imported() ) {
			return array();
		}
		$kept = self::kept();
		$key  = implode( '|', array( WC_Frenet_Labels_Settings::get( 'flow_disabled' ), WC_Frenet_Labels_Settings::get( 'flow_entry' ), WC_Frenet_Labels_Settings::get( 'flow_exit' ), WC_Frenet_Labels_Settings::get( 'tracking_status' ), implode( ',', $kept ) ) );
		if ( ! isset( self::$listed[ $key ] ) ) {
			self::$listed[ $key ] = array_values(
				array_filter(
					self::slugs(),
					function ( $slug ) use ( $kept ) {
						return self::enabled( $slug ) || in_array( $slug, $kept, true );
					}
				)
			);
		}
		return self::$listed[ $key ];
	}

	/**
	 * Counts again the orders of the statuses that are not on and keeps the ones that still have orders.
	 *
	 * @return array<int, string> Statuses kept.
	 */
	public static function refresh_kept() {
		if ( ! self::imported() ) {
			return array();
		}
		$kept = array();
		foreach ( self::slugs() as $slug ) {
			if ( ! self::enabled( $slug ) && self::count( $slug ) > 0 ) {
				$kept[] = $slug;
			}
		}
		update_option( self::KEPT, $kept, true );
		return $kept;
	}

	/**
	 * Orders in a status.
	 *
	 * @param string $slug Status with "wc-".
	 * @return int
	 */
	public static function count( $slug ) {
		$found = wc_get_orders(
			array(
				'status'   => array( $slug ),
				'limit'    => 1,
				'return'   => 'ids',
				'paginate' => true,
				'type'     => 'shop_order',
			)
		);
		return is_object( $found ) ? (int) $found->total : 0;
	}

	/**
	 * When an order leaves a status kept only for its orders, counts that status again.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Previous status without "wc-".
	 * @return void
	 */
	public static function left( $order_id, $from ) {
		$from = self::with_prefix( $from );
		if ( in_array( $from, self::kept(), true ) && 0 === self::count( $from ) ) {
			update_option( self::KEPT, array_values( array_diff( self::kept(), array( $from ) ) ), true );
		}
	}

	/**
	 * "Change status to …" bulk actions of the order lists for the statuses on; WooCommerce runs every mark_<status>
	 * it knows.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public static function bulk_actions( $actions ) {
		if ( ! isset( $actions['mark_completed'] ) ) {
			return $actions;
		}
		$labels = self::labels();
		$ours   = array();
		foreach ( self::slugs() as $slug ) {
			if ( self::enabled( $slug ) ) {
				/* translators: %s: order status */
				$ours[ 'mark_' . self::without_prefix( $slug ) ] = sprintf( __( 'Change status to %s', 'woo-shipping-gateway' ), function_exists( 'mb_strtolower' ) ? mb_strtolower( $labels[ $slug ] ) : strtolower( $labels[ $slug ] ) );
			}
		}
		$out = array();
		foreach ( $actions as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'mark_completed' === $key ) {
				$out = array_merge( $out, $ours );
			}
		}
		return $out;
	}

	/**
	 * Registers every post status (also used by HPOS for the list counts), so orders can be counted and found in any
	 * of them; only the listed ones reach the WooCommerce screens.
	 *
	 * @return void
	 */
	public static function register() {
		foreach ( self::labels() as $slug => $label ) {
			register_post_status(
				$slug,
				array(
					'label'                     => $label,
					'public'                    => false,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => array(
						0          => $label . ' <span class="count">(%s)</span>',
						1          => $label . ' <span class="count">(%s)</span>',
						'singular' => $label . ' <span class="count">(%s)</span>',
						'plural'   => $label . ' <span class="count">(%s)</span>',
						'context'  => null,
						'domain'   => null,
					),
				)
			);
		}
	}

	/**
	 * Inserts the listed statuses right after the entry status of the flow (after "Processing" when it is missing).
	 * On the store's own pages "Delayed" is shown as "In transit".
	 *
	 * @param array<string, string> $statuses WooCommerce statuses.
	 * @return array<string, string>
	 */
	public static function add_to_list( $statuses ) {
		$labels = self::labels();
		$ours   = array();
		foreach ( self::listed() as $slug ) {
			$ours[ $slug ] = $labels[ $slug ];
		}
		if ( isset( $ours[ self::DELAYED ] ) && self::customer_screen() ) {
			$ours[ self::DELAYED ] = $labels[ self::TRANSIT ];
		}
		$after = self::with_prefix( WC_Frenet_Status_Flow::entry() );
		if ( ! isset( $statuses[ $after ] ) ) {
			$after = 'wc-processing';
		}
		$out = array();
		foreach ( $statuses as $key => $label ) {
			if ( isset( $ours[ $key ] ) ) {
				continue;
			}
			$out[ $key ] = $label;
			if ( $after === $key ) {
				$out = array_merge( $out, $ours );
			}
		}
		return $out + $ours;
	}

	/**
	 * In the admin, adds "(Frenet)" to a Frenet status whose name another plugin also uses for its own status (e.g.
	 * "Returning"), so the two are told apart in the lists and filters. Customers keep seeing the plain name.
	 *
	 * @param array<string, string> $statuses WooCommerce statuses.
	 * @return array<string, string>
	 */
	public static function name_apart( $statuses ) {
		if ( ! is_array( $statuses ) || self::customer_screen() ) {
			return $statuses;
		}
		$others = array();
		foreach ( $statuses as $slug => $label ) {
			if ( ! self::is_frenet( $slug ) ) {
				$others[ self::name_key( $label ) ] = true;
			}
		}
		foreach ( $statuses as $slug => $label ) {
			if ( self::is_frenet( $slug ) && isset( $others[ self::name_key( $label ) ] ) ) {
				$statuses[ $slug ] = self::apart( $label );
			}
		}
		return $statuses;
	}

	/**
	 * Same as name_apart() for the counts of the order list without HPOS, which read the registered post statuses.
	 *
	 * @return void
	 */
	public static function name_apart_counts() {
		if ( ! is_admin() || self::customer_screen() ) {
			return;
		}
		$others = array();
		foreach ( get_post_stati( array(), 'objects' ) as $slug => $object ) {
			if ( ! self::is_frenet( $slug ) && 0 === strpos( $slug, 'wc-' ) ) {
				$others[ self::name_key( $object->label ) ] = true;
			}
		}
		foreach ( self::labels() as $slug => $label ) {
			$object = get_post_status_object( $slug );
			if ( $object && isset( $others[ self::name_key( $label ) ] ) ) {
				$name                = self::apart( $label );
				$object->label       = $name;
				$object->label_count = array(
					0          => $name . ' <span class="count">(%s)</span>',
					1          => $name . ' <span class="count">(%s)</span>',
					'singular' => $name . ' <span class="count">(%s)</span>',
					'plural'   => $name . ' <span class="count">(%s)</span>',
					'context'  => null,
					'domain'   => null,
				);
			}
		}
	}

	/**
	 * Status name as compared between plugins: no tags, no spaces around, lower case.
	 *
	 * @param string $label Status name.
	 * @return string
	 */
	private static function name_key( $label ) {
		$label = trim( wp_strip_all_tags( (string) $label ) );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $label ) : strtolower( $label );
	}

	/**
	 * Frenet status name told apart from another plugin's status with the same name.
	 *
	 * @param string $label Status name.
	 * @return string
	 */
	private static function apart( $label ) {
		/* translators: %s: order status name, e.g. "Returning" */
		return sprintf( _x( '%s (Frenet)', 'Order status whose name another plugin also uses', 'woo-shipping-gateway' ), $label );
	}

	/**
	 * Whether the request renders the store for a customer: a store page, or an AJAX call of someone who cannot manage
	 * orders (never the admin screens, cron, the REST API or WP-CLI).
	 *
	 * @return bool
	 */
	private static function customer_screen() {
		if ( wp_doing_ajax() ) {
			return ! current_user_can( 'edit_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability of who manages orders.
		}
		return ! is_admin() && ! wp_doing_cron() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST ) && ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Paid statuses (without "wc-") for reports; "Returning" and "Lost" are not counted as a sale.
	 *
	 * @param array<int, string> $statuses Statuses.
	 * @return array<int, string>
	 */
	public static function paid( $statuses ) {
		foreach ( self::listed() as $slug ) {
			if ( ! in_array( $slug, self::NOT_PAID, true ) ) {
				$statuses[] = self::without_prefix( $slug );
			}
		}
		return array_values( array_unique( $statuses ) );
	}

	/**
	 * Statuses WooCommerce Analytics leaves out of its reports: "Returning" and "Lost" are not counted as a sale there
	 * either.
	 *
	 * @param mixed $statuses Statuses without "wc-".
	 * @return mixed
	 */
	public static function analytics_excluded( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		return array_values( array_unique( array_merge( $statuses, array_map( array( __CLASS__, 'without_prefix' ), self::NOT_PAID ) ) ) );
	}

	/**
	 * Statuses of a legacy report query: ours join only the sales queries (processing or completed), never the
	 * refunds query nor a query without a status filter.
	 *
	 * @param mixed $statuses Statuses, or false for every status.
	 * @return mixed
	 */
	public static function reports( $statuses ) {
		if ( ! is_array( $statuses ) || in_array( 'refunded', $statuses, true ) || ! array_intersect( array( 'processing', 'completed' ), $statuses ) ) {
			return $statuses;
		}
		return self::paid( $statuses );
	}
}
