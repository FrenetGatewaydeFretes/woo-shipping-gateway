<?php
/**
 * Shipping status e-mail (plain text), on the layout of the WooCommerce order e-mails.
 *
 * @package woo-shipping-gateway
 * @version 3.2.0
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $status_label
 * @var string   $tracking_code
 * @var string   $tracking_url
 * @var array    $events
 * @var array    $timeline
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

echo "=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n";
echo esc_html( wp_strip_all_tags( $email_heading ) );
echo "\n=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=-=\n\n";

wc_get_template( 'emails/plain/frenet-status-timeline.php', array( 'steps' => $timeline ), '', WOO_FRENET_PATH . 'templates/' );

if ( empty( $sent_to_admin ) ) {
	if ( '' !== $order->get_billing_first_name() ) {
		/* translators: %s: customer first name */
		echo sprintf( esc_html__( 'Hi %s,', 'woo-shipping-gateway' ), esc_html( $order->get_billing_first_name() ) ) . "\n\n";
	} else {
		echo esc_html__( 'Hi,', 'woo-shipping-gateway' ) . "\n\n";
	}
}
/* translators: 1: order number, 2: order status */
printf( esc_html__( 'Order #%1$s: %2$s.', 'woo-shipping-gateway' ) . "\n\n", esc_html( $order->get_order_number() ), esc_html( $status_label ) );
$frenet_last = $events ? end( $events ) : null;
if ( $frenet_last ) {
	echo esc_html( trim( $frenet_last['description'] . ' · ' . WC_Frenet_Tracking::event_date( $frenet_last['date'] ) . ' ' . $frenet_last['location'], ' ·' ) ) . "\n\n";
}
if ( $tracking_code ) {
	echo esc_html__( 'Tracking code:', 'woo-shipping-gateway' ) . ' ' . esc_html( $tracking_code ) . "\n";
	if ( $tracking_url ) {
		echo esc_url_raw( $tracking_url ) . "\n";
	}
	echo "\n";
}

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

echo "\n----------------------------------------\n\n";

do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

echo "\n\n----------------------------------------\n\n";

if ( ! empty( $additional_content ) ) {
	echo esc_html( wp_strip_all_tags( wptexturize( $additional_content ) ) );
	echo "\n\n----------------------------------------\n\n";
}

echo wp_kses_post( apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.
