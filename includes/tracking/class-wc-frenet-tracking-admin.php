<?php
/**
 * Tracking in the admin: order box, update now and bulk import.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin of the tracking: AJAX for "update now", saving a code by hand and the bulk import (preview
 * then apply). Needs manage_woocommerce, the "frenet_labels" nonce and only the store token: the
 * partner token is not required to track.
 */
class WC_Frenet_Tracking_Admin {

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		foreach ( array( 'sync', 'sync_all', 'save', 'preview', 'import' ) as $action ) {
			add_action( 'wp_ajax_frenet_tracking_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ), 20 ); // After admin-labels.js (priority 10).
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'flow_state' ) );
	}

	/**
	 * Under the order status: whether the Frenet automatic status still moves this order, with the reminder that a
	 * change by hand stops it.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public static function flow_state( $order ) {
		if ( ! $order instanceof WC_Order || ! WC_Frenet_Status_Flow::on() ) {
			return;
		}
		$manual = WC_Frenet_Status_Flow::manual( $order );
		if ( ! $manual && ! WC_Frenet_Status_Flow::in_flow( $order ) ) {
			return;
		}
		$text = $manual
			? __( 'Frenet automatic status: paused, the status was changed outside the Frenet flow.', 'woo-shipping-gateway' )
			: __( 'Frenet automatic status: on.', 'woo-shipping-gateway' );
		$tip  = __( 'Changing the status of an order by hand, or with a rule of another plugin, stops the automation on that order: from then on, every status change of that order is made by hand.', 'woo-shipping-gateway' );
		echo '<p class="form-field form-field-wide frenet-flow-state">' . esc_html( $text ) . ' ' . wc_help_tip( $tip ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wc_help_tip() escapes the tip.
	}

	/**
	 * Script of the tracking page and of the order box (after admin-labels.js, which defines frenetLabels).
	 *
	 * @return void
	 */
	public static function assets() {
		if ( ! wp_script_is( 'frenet-labels', 'enqueued' ) ) {
			return;
		}
		$base   = plugins_url( '/', WOO_FRENET_PATH . 'woo-shipping-gateway.php' );
		$plural = static function ( array $noop ) {
			return array(
				'one'   => translate_nooped_plural( $noop, 1, 'woo-shipping-gateway' ),
				'other' => translate_nooped_plural( $noop, 2, 'woo-shipping-gateway' ),
			);
		};
		wp_enqueue_script( 'frenet-tracking', $base . 'assets/js/admin-tracking.js', array( 'frenet-labels' ), WC_Frenet_Main::VERSION . '.' . filemtime( WOO_FRENET_PATH . 'assets/js/admin-tracking.js' ), true );
		wp_localize_script(
			'frenet-tracking',
			'frenetTracking',
			array(
				'i18n' => array(
					'updating'    => __( 'Checking with Frenet…', 'woo-shipping-gateway' ),
					/* translators: 1: orders checked so far, 2: orders to check */
					'progress'    => __( 'Checking with Frenet… %1$d of %2$d', 'woo-shipping-gateway' ),
					'saving'      => __( 'Saving…', 'woo-shipping-gateway' ),
					'updated'     => __( 'Updated', 'woo-shipping-gateway' ),
					'noMovement'  => __( 'No movement yet', 'woo-shipping-gateway' ),
					'checkedNone' => __( 'Checked: no movement yet. Events appear once the carrier scans the package.', 'woo-shipping-gateway' ),
					/* translators: %s: message from Frenet */
					'checkedNote' => __( 'Checked. Frenet answered: %s', 'woo-shipping-gateway' ),
					'saved'       => __( 'Code saved', 'woo-shipping-gateway' ),
					'removed'     => __( 'Code removed', 'woo-shipping-gateway' ),
					'paste'       => __( 'Paste at least one line "order;code".', 'woo-shipping-gateway' ),
					/* translators: %d: number of orders */
					'apply'       => $plural( _n_noop( 'Apply to %d order', 'Apply to %d orders', 'woo-shipping-gateway' ) ),
					'nothing'     => __( 'Nothing to apply: check the lines marked below.', 'woo-shipping-gateway' ),
					/* translators: %d: codes applied */
					'applied'     => $plural( _n_noop( '%d code applied.', '%d codes applied.', 'woo-shipping-gateway' ) ),
					/* translators: %d: lines skipped */
					'skipped'     => $plural( _n_noop( '%d line skipped.', '%d lines skipped.', 'woo-shipping-gateway' ) ),
					/* translators: %s: line numbers */
					'invalid'     => __( 'Lines not understood (expected "order;code"): %s', 'woo-shipping-gateway' ),
					'resultAdd'   => __( 'New code', 'woo-shipping-gateway' ),
					'resultRep'   => __( 'Replaces the current code', 'woo-shipping-gateway' ),
					'resultSame'  => __( 'Already has this code', 'woo-shipping-gateway' ),
					'resultNone'  => __( 'Order not found', 'woo-shipping-gateway' ),
					'resultDup'   => __( 'Repeated order: only the first line counts', 'woo-shipping-gateway' ),
					/* translators: %d: orders checked */
					'synced'      => $plural( _n_noop( '%d order checked.', '%d orders checked.', 'woo-shipping-gateway' ) ),
					/* translators: %d: status changes */
					'changed'     => $plural( _n_noop( '%d status change.', '%d status changes.', 'woo-shipping-gateway' ) ),
					/* translators: %d: orders without tracking events yet */
					'pending'     => $plural( _n_noop( '%d order without movement yet.', '%d orders without movement yet.', 'woo-shipping-gateway' ) ),
					/* translators: %d: errors */
					'errors'      => $plural( _n_noop( '%d error.', '%d errors.', 'woo-shipping-gateway' ) ),
				),
			)
		);
	}

	/**
	 * Common guard: capability, nonce and the store token.
	 *
	 * @return void
	 */
	private static function guard() {
		if ( ! current_user_can( WC_Frenet_Labels_Admin::CAP ) || ! check_ajax_referer( WC_Frenet_Labels_Admin::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page.', 'woo-shipping-gateway' ) ), 403 );
		}
		if ( '' === WC_Frenet_Labels_Settings::store_token() ) {
			wp_send_json_error( array( 'message' => __( 'Frenet token not configured in the Frenet shipping method.', 'woo-shipping-gateway' ) ), 400 );
		}
	}

	/**
	 * Order of the request.
	 *
	 * @return WC_Order
	 */
	private static function order() {
		$order = wc_get_order( absint( $_POST['order'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		if ( ! $order instanceof WC_Order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'woo-shipping-gateway' ) ), 404 );
		}
		return $order;
	}

	/**
	 * Tracking summary for the screens ("url": Rastreio Frenet page, only for the code of a Frenet label).
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	public static function summary( WC_Order $order ) {
		$t    = WC_Frenet_Tracking::get( $order );
		$last = $t['events'] ? end( $t['events'] ) : null;
		return array(
			'code'        => $t['code'],
			'url'         => WC_Frenet_Tracking::link( $order ),
			'description' => $last ? $last['description'] : '',
			'when'        => $last ? trim( $last['date'] . ' · ' . $last['location'], ' ·' ) : '',
			'events'      => count( $t['events'] ),
			'status'      => wc_get_order_status_name( $order->get_status() ),
			'synced'      => $t['synced'] ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $t['synced'] ) : '',
		);
	}

	/**
	 * Updates one order now.
	 *
	 * @return void
	 */
	public static function ajax_sync() {
		self::guard();
		$order = self::order();
		$r     = WC_Frenet_Tracking::sync( $order );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		$order = wc_get_order( $order->get_id() );
		wp_send_json_success(
			self::summary( $order ) + array(
				'pending' => ! empty( $r['pending'] ),
				'note'    => (string) ( $r['note'] ?? '' ),
			)
		);
	}

	/**
	 * Updates the next few open orders now ("offset" from the previous answer; "done" false means call again).
	 *
	 * @return void
	 */
	public static function ajax_sync_all() {
		self::guard();
		$offset = absint( $_POST['offset'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		wp_send_json_success( WC_Frenet_Tracking::sync_now( $offset ) );
	}

	/**
	 * Saves (or removes) a code typed on the order screen.
	 *
	 * @return void
	 */
	public static function ajax_save() {
		self::guard();
		$order  = self::order();
		$code   = sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$notify = ! empty( $_POST['notify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$clean  = WC_Frenet_Tracking::clean_code( $code );
		if ( '' !== $clean && ( strlen( $clean ) < 8 || strlen( $clean ) > 40 ) ) {
			wp_send_json_error( array( 'message' => __( 'This does not look like a tracking code: use letters and numbers, 8 to 40 characters.', 'woo-shipping-gateway' ) ) );
		}
		WC_Frenet_Tracking::set_code( $order, $clean, $notify );
		wp_send_json_success( self::summary( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * Pasted lines from the request.
	 *
	 * @return string
	 */
	private static function lines() {
		return sanitize_textarea_field( wp_unslash( $_POST['lines'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
	}

	/**
	 * Bulk import preview (changes nothing).
	 *
	 * @return void
	 */
	public static function ajax_preview() {
		self::guard();
		wp_send_json_success( WC_Frenet_Tracking::preview( self::lines() ) );
	}

	/**
	 * Applies the bulk import.
	 *
	 * @return void
	 */
	public static function ajax_import() {
		self::guard();
		$notify = ! empty( $_POST['notify'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		wp_send_json_success( WC_Frenet_Tracking::import( self::lines(), $notify ) );
	}
}
