<?php
/**
 * Tracking code e-mail (HTML), on the layout of the WooCommerce order e-mails: the store's header, footer and colors,
 * the order details and the customer details, with the delivery timeline and the tracking on top. Can be overridden
 * in the theme: woocommerce/emails/frenet-tracking.php.
 *
 * @package woo-shipping-gateway
 * @version 3.2.0
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $tracking_code
 * @var string   $tracking_url
 * @var bool     $shipped
 * @var array    $timeline
 * @var array    $palette Colors: done, todo, alert, text, muted and tone (dark or white).
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var bool     $email_improvements
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

wc_get_template(
	'emails/frenet-status-timeline.php',
	array(
		'steps'   => $timeline,
		'palette' => $palette,
	),
	'',
	WOO_FRENET_PATH . 'templates/'
);

echo $email_improvements ? '<div class="email-introduction">' : '';
?>
<p>
<?php
if ( '' !== $order->get_billing_first_name() ) {
	/* translators: %s: customer first name */
	printf( esc_html__( 'Hi %s,', 'woo-shipping-gateway' ), esc_html( $order->get_billing_first_name() ) );
} else {
	esc_html_e( 'Hi,', 'woo-shipping-gateway' );
}
?>
</p>
<p>
<?php
if ( $shipped ) {
	/* translators: %s: order number */
	printf( esc_html__( 'Your order #%s has been shipped.', 'woo-shipping-gateway' ), esc_html( $order->get_order_number() ) );
} else {
	/* translators: %s: order number */
	printf( esc_html__( 'Your order #%s is being prepared for shipping and already has a tracking code.', 'woo-shipping-gateway' ), esc_html( $order->get_order_number() ) );
}
?>
</p>
<?php if ( $tracking_code ) : ?>
	<p><?php esc_html_e( 'Tracking code:', 'woo-shipping-gateway' ); ?> <strong><?php echo esc_html( $tracking_code ); ?></strong></p>
	<?php if ( $tracking_url ) : ?>
		<p style="margin: 24px 0;">
			<a href="<?php echo esc_url( $tracking_url ); ?>" style="display: inline-block; padding: 14px 28px; background-color: <?php echo esc_attr( $palette['done'] ); ?>; color: <?php echo esc_attr( 'dark' === $palette['tone'] ? '#000000' : '#ffffff' ); ?>; border-radius: 4px; font-weight: bold; font-size: 15px; text-decoration: none;"><?php esc_html_e( 'Track my order', 'woo-shipping-gateway' ); ?></a>
		</p>
	<?php endif; ?>
<?php endif; ?>
<?php
echo $email_improvements ? '</div>' : '';

do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

do_action( 'woocommerce_email_order_meta', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.

if ( ! empty( $additional_content ) ) {
	echo $email_improvements ? '<table border="0" cellpadding="0" cellspacing="0" width="100%" role="presentation"><tr><td class="email-additional-content">' : '';
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
	echo $email_improvements ? '</td></tr></table>' : '';
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core e-mail hook.
