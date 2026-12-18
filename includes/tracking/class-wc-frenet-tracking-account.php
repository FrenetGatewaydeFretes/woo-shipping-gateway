<?php
/**
 * Tracking link for the customer in My Account.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * My Account: the tracking code under the order status in Orders and a tracking block on the order page, each linked
 * to its Rastreio Frenet page. Only orders whose code came from a Frenet label get the link, and only while Frenet labels
 * are on (WC_Frenet_Tracking::link()); a code typed by hand or imported shows nothing here. No new column: an extra
 * column overflows themes with a sidebar.
 */
class WC_Frenet_Tracking_Account {

	const STATUS_HOOK = 'woocommerce_my_account_my_orders_column_order-status';
	const STYLE       = 'wc-frenet-tracking-account';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_before_account_orders', array( __CLASS__, 'claim_status' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'details' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'style' ) );
	}

	/**
	 * Draws the Status cell of Orders while Frenet labels are on, unless another plugin already draws it (two
	 * renderers would print the status twice).
	 *
	 * @return void
	 */
	public static function claim_status() {
		$mine = array( __CLASS__, 'status' );
		if ( WC_Frenet_Labels_Settings::on( 'enabled' ) && false === has_action( self::STATUS_HOOK, $mine ) && ! has_action( self::STATUS_HOOK ) ) {
			add_action( self::STATUS_HOOK, $mine );
		}
	}

	/**
	 * Status cell: the status name, as WooCommerce prints it, and the linked tracking code under it.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function status( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		echo esc_html( wc_get_order_status_name( $order->get_status() ) );
		$link = WC_Frenet_Tracking::link( $order );
		if ( '' !== $link ) {
			echo '<span class="woocommerce-frenet-tracking__code">';
			self::anchor( $order, $link );
			echo '</span>';
		}
	}

	/**
	 * Tracking block under the order table (order page in My Account, order received and order tracking pages).
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function details( $order ) {
		$link = $order instanceof WC_Order ? WC_Frenet_Tracking::link( $order ) : '';
		if ( '' === $link ) {
			return;
		}
		echo '<section class="woocommerce-frenet-tracking"><h2 class="woocommerce-frenet-tracking__title">' . esc_html__( 'Order tracking', 'woo-shipping-gateway' ) . '</h2><p>' . esc_html__( 'Tracking code', 'woo-shipping-gateway' ) . ': ';
		self::anchor( $order, $link );
		echo '</p></section>';
	}

	/**
	 * Spacing of the code under the status, on the My Account pages only and while Frenet labels are on (inline: no
	 * file to load).
	 *
	 * @return void
	 */
	public static function style() {
		if ( ! WC_Frenet_Labels_Settings::on( 'enabled' ) || ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
			return;
		}
		wp_register_style( self::STYLE, false, array(), WC_Frenet_Main::VERSION );
		wp_enqueue_style( self::STYLE );
		wp_add_inline_style(
			self::STYLE,
			'.woocommerce-orders-table__cell-order-status:has(.woocommerce-frenet-tracking__code){vertical-align:middle}'
			. '.woocommerce-frenet-tracking__code{display:block;margin-top:.6em;font-size:.8em;line-height:1.4;white-space:nowrap}'
		);
	}

	/**
	 * Tracking code linked to its Rastreio Frenet page, opened in a new tab (said in the accessible name, so it does not
	 * depend on the theme hiding screen-reader text).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $link  Rastreio Frenet page.
	 * @return void
	 */
	private static function anchor( WC_Order $order, $link ) {
		$code = (string) $order->get_meta( '_frenet_tracking_code' );
		printf(
			'<a class="woocommerce-frenet-tracking__link" href="%1$s" target="_blank" rel="noopener noreferrer" aria-label="%2$s">%3$s</a>',
			esc_url( $link ),
			esc_attr( $code . ' ' . __( '(opens Rastreio Frenet in a new tab)', 'woo-shipping-gateway' ) ),
			esc_html( $code )
		);
	}
}
