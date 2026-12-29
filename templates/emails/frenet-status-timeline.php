<?php
/**
 * Delivery timeline of the shipping status e-mails (HTML). Can be overridden in the theme:
 * woocommerce/emails/frenet-status-timeline.php.
 *
 * @package woo-shipping-gateway
 * @version 3.2.0
 * @var array $steps   Steps: label, icon (address) and state (done, todo or alert); none before the order is posted.
 * @var array $palette Colors: done, todo, alert, text and muted, and tone (dark or white: the icons on the done color).
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $steps ) ) {
	return;
}

$frenet_last_step = count( $steps ) - 1;
?>
<table class="frenet-timeline" role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width: 100%; table-layout: fixed; border-collapse: collapse; margin: 0 0 24px;">
	<tr>
		<?php foreach ( $steps as $frenet_i => $frenet_step ) : ?>
			<?php
			$frenet_color = $palette[ $frenet_step['state'] ];
			$frenet_left  = 0 === $frenet_i ? 'transparent' : $frenet_color;
			$frenet_right = $frenet_last_step === $frenet_i ? 'transparent' : $palette[ $steps[ $frenet_i + 1 ]['state'] ];
			?>
			<td valign="top" align="center" style="padding: 0; text-align: center; vertical-align: top;">
				<div style="height: 20px; line-height: 20px; font-size: 15px; font-weight: bold; color: <?php echo esc_attr( $palette['text'] ); ?>;"><?php echo 'done' === $frenet_step['state'] ? '&#10003;' : '&nbsp;'; ?></div>
				<table role="presentation" width="100%" border="0" cellpadding="0" cellspacing="0" style="width: 100%; border-collapse: separate; border-spacing: 0;">
					<tr>
						<td style="padding: 0;"><div style="height: 4px; line-height: 4px; font-size: 0; background-color: <?php echo esc_attr( $frenet_left ); ?>;">&nbsp;</div></td>
						<td width="44" height="44" align="center" valign="middle" style="padding: 0; width: 44px; height: 44px; border-radius: 22px; background-color: <?php echo esc_attr( $frenet_color ); ?>; text-align: center; vertical-align: middle; line-height: 0; font-size: 0;"><img src="<?php echo esc_url( $frenet_step['icon'] ); ?>" width="24" height="24" alt="" style="display: block; width: 24px; height: 24px; margin: 0 auto; border: 0;"></td>
						<td style="padding: 0;"><div style="height: 4px; line-height: 4px; font-size: 0; background-color: <?php echo esc_attr( $frenet_right ); ?>;">&nbsp;</div></td>
					</tr>
				</table>
				<div style="padding: 8px 3px 0; font-size: 11px; line-height: 1.3; color: <?php echo esc_attr( 'todo' === $frenet_step['state'] ? $palette['muted'] : $palette['text'] ); ?>;"><?php echo esc_html( $frenet_step['label'] ); ?></div>
			</td>
		<?php endforeach; ?>
	</tr>
</table>
