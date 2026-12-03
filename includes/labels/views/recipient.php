<?php
/**
 * Recipient of an order on the shipment screen: summary and the fields to complete it.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

$frenet_fields = WC_Frenet_Labels_Admin::recipient_fields( (array) $to );
$frenet_inputs = array(
	'document'     => array( __( 'CPF or CNPJ', 'woo-shipping-gateway' ), 18 ),
	'number'       => array( __( 'Number', 'woo-shipping-gateway' ), 20 ),
	'neighborhood' => array( __( 'Neighborhood', 'woo-shipping-gateway' ), 60 ),
	'complement'   => array( __( 'Complement', 'woo-shipping-gateway' ), 60 ),
);
?>
<details class="frenet-to<?php echo '' !== $frenet_fields['problem'] ? ' is-missing' : ''; ?>" data-frenet-to>
	<summary>
		<span data-frenet-to-summary><?php echo esc_html( $frenet_fields['summary'] ); ?></span>
		<span class="frenet-to__action"><?php echo esc_html( '' !== $frenet_fields['problem'] ? __( 'Complete', 'woo-shipping-gateway' ) : __( 'Edit', 'woo-shipping-gateway' ) ); ?></span>
	</summary>
	<div class="frenet-to__fields">
		<?php foreach ( $frenet_inputs as $frenet_key => $frenet_input ) : ?>
			<label>
				<span><?php echo esc_html( $frenet_input[0] ); ?></span>
				<input type="text" maxlength="<?php echo esc_attr( (string) $frenet_input[1] ); ?>" autocomplete="off" spellcheck="false" data-frenet-to-field="<?php echo esc_attr( $frenet_key ); ?>" value="<?php echo esc_attr( $frenet_fields[ $frenet_key ] ); ?>">
			</label>
		<?php endforeach; ?>
	</div>
	<button type="button" class="button button-small" data-frenet-to-save><?php esc_html_e( 'Save', 'woo-shipping-gateway' ); ?></button>
	<span class="frenet-field-msg" role="status" aria-live="polite" data-frenet-to-msg></span>
</details>
