<?php
/**
 * Configuração (Figma: Geral, Envio, Pagamento).
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

$frenet_s       = WC_Frenet_Labels_Settings::all();
$frenet_store   = WC_Frenet_Labels_Settings::store_token();
$frenet_saved   = isset( $_GET['saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only.
$frenet_partner = '' !== $frenet_s['partner_token'];
$frenet_import  = isset( $_GET['imported'] ) ? (string) sanitize_key( wp_unslash( $_GET['imported'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only.
?>
<?php if ( $frenet_saved ) : ?>
	<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'woo-shipping-gateway' ); ?></p></div>
<?php endif; ?>
<?php if ( isset( $_GET['flow_same'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display flag only. ?>
	<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The entry and exit statuses must be different: the exit status was not changed.', 'woo-shipping-gateway' ); ?></p></div>
<?php endif; ?>
<?php if ( WC_Frenet_Status_Flow::autocompleted() && ( WC_Frenet_Status_Flow::on() || WC_Frenet_Labels_Settings::on( 'tracking_sync' ) ) ) : ?>
	<div class="notice notice-warning"><p><?php esc_html_e( 'The Autocomplete WooCommerce Orders plugin completes every paid order right away ("All Orders" mode). Completed orders skip the Frenet statuses and the hourly tracking check, and the customer gets the "Completed" e-mail before the package ships. For physical products, set that plugin to "Virtual Orders" or "Virtual & Downloadable Orders".', 'woo-shipping-gateway' ); ?></p></div>
<?php endif; ?>
<?php if ( '1' === $frenet_import ) : ?>
	<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Frenet statuses imported. In "Order status", choose which ones to use, the entry and exit statuses, and turn on the automatic status.', 'woo-shipping-gateway' ); ?></p></div>
<?php elseif ( '0' === $frenet_import ) : ?>
	<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The Frenet statuses were not imported: turn on the Frenet labels and connect your account first.', 'woo-shipping-gateway' ); ?></p></div>
<?php endif; ?>
<?php
$frenet_left = WC_Frenet_Labels_Setup::remaining();
if ( $frenet_left ) :
	?>
	<div class="frenet-setup-banner">
		<p>
			<strong><?php esc_html_e( 'Finish the first steps', 'woo-shipping-gateway' ); ?></strong>
			<?php
			$frenet_todo   = array();
			$frenet_titles = WC_Frenet_Labels_Setup::titles();
			foreach ( WC_Frenet_Labels_Setup::steps() as $frenet_key ) {
				if ( ! WC_Frenet_Labels_Setup::done( $frenet_key ) ) {
					$frenet_todo[] = $frenet_titles[ $frenet_key ][0];
				}
			}
			/* translators: %s: list of steps, e.g. "Connect your account, Confirm the sender" */
			echo esc_html( sprintf( __( 'Still to do: %s.', 'woo-shipping-gateway' ), implode( ', ', $frenet_todo ) ) );
			?>
		</p>
		<a class="button button-primary" href="<?php echo esc_url( WC_Frenet_Labels_Setup::url() ); ?>"><?php esc_html_e( 'Continue setup', 'woo-shipping-gateway' ); ?></a>
	</div>
<?php elseif ( 'basic' === WC_Frenet_Labels_Settings::mode() ) : ?>
	<div class="frenet-setup-banner">
		<p>
			<strong><?php esc_html_e( 'Frenet labels are turned off', 'woo-shipping-gateway' ); ?></strong>
			<?php esc_html_e( 'Quotes, simulator, tracking, address by CEP and the balance work. Turn on "Enable Frenet labels" below to buy labels from the store.', 'woo-shipping-gateway' ); ?>
		</p>
	</div>
<?php endif; ?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="frenet-form">
	<input type="hidden" name="action" value="frenet_labels_save">
	<?php wp_nonce_field( WC_Frenet_Labels_Admin::NONCE_SETTINGS ); ?>
	<?php // Two columns on wide screens: the whole form fits with less scrolling, and Save stays in the bar below. ?>
	<div class="frenet-grid">
	<section class="frenet-card">
		<h2><?php esc_html_e( 'General', 'woo-shipping-gateway' ); ?></h2>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[enabled]" value="1" <?php checked( 'yes', $frenet_s['enabled'] ); ?>> <span><?php esc_html_e( 'Enable Frenet labels', 'woo-shipping-gateway' ); ?></span></label>

		<label class="frenet-field" for="frenet-token"><?php esc_html_e( 'Client token', 'woo-shipping-gateway' ); ?></label>
		<input id="frenet-token" class="regular-text" type="password" name="frenet_labels[token]" value="" autocomplete="new-password" spellcheck="false"
			placeholder="<?php echo esc_attr( '' !== $frenet_s['token'] ? __( 'Saved. Type a new one to replace it.', 'woo-shipping-gateway' ) : '' ); ?>" aria-describedby="frenet-token-help">
		<p id="frenet-token-help" class="description">
			<?php
			if ( '' !== $frenet_s['token'] ) {
				esc_html_e( 'Leave empty to keep the saved token. Remove it to use the token of the Frenet shipping method.', 'woo-shipping-gateway' );
			} else {
				echo esc_html(
					'' === $frenet_store
						? __( 'Leave empty to use the token of the Frenet shipping method.', 'woo-shipping-gateway' )
						: __( 'Empty: the token of the Frenet shipping method is used (found).', 'woo-shipping-gateway' )
				);
			}
			?>
		</p>
		<?php if ( '' !== $frenet_s['token'] ) : ?>
			<label class="frenet-inline"><input type="checkbox" name="frenet_labels[clear_token]" value="1"> <?php esc_html_e( 'Remove the saved client token', 'woo-shipping-gateway' ); ?></label>
		<?php endif; ?>

		<label class="frenet-field" for="frenet-partner"><?php esc_html_e( 'Partner token (optional)', 'woo-shipping-gateway' ); ?></label>
		<input id="frenet-partner" class="regular-text" type="password" name="frenet_labels[partner_token]" value="" autocomplete="new-password" spellcheck="false"
			placeholder="<?php echo esc_attr( $frenet_partner ? __( 'Saved. Type a new one to replace it.', 'woo-shipping-gateway' ) : '' ); ?>" aria-describedby="frenet-partner-help">
		<p id="frenet-partner-help" class="description"><?php esc_html_e( 'Only if Frenet gave your store a partner token of its own (whitelabel service). Empty: the store uses the Frenet one. Keep it secret like a password.', 'woo-shipping-gateway' ); ?></p>
		<?php if ( $frenet_partner ) : ?>
			<label class="frenet-inline"><input type="checkbox" name="frenet_labels[clear_partner_token]" value="1"> <?php esc_html_e( 'Remove the saved partner token', 'woo-shipping-gateway' ); ?></label>
		<?php endif; ?>

		<label class="frenet-field" for="frenet-url"><?php esc_html_e( 'API URL', 'woo-shipping-gateway' ); ?></label>
		<?php if ( WC_Frenet_Labels_Settings::api_url_locked() ) : ?>
			<input id="frenet-url" class="regular-text code" type="url" value="<?php echo esc_attr( WC_Frenet_Labels_Settings::api_url() ); ?>" disabled aria-describedby="frenet-url-help">
			<p id="frenet-url-help" class="description"><?php esc_html_e( 'Set by FRENET_LABELS_API_URL in wp-config.php.', 'woo-shipping-gateway' ); ?></p>
		<?php else : ?>
			<input id="frenet-url" class="regular-text code" type="url" name="frenet_labels[api_url]" value="<?php echo esc_attr( WC_Frenet_Labels_Settings::api_url() ); ?>" aria-describedby="frenet-url-help">
			<p id="frenet-url-help" class="description"><?php esc_html_e( 'Default: https://whitelabel.frenet.com.br/v1. Only https addresses on frenet.com.br are accepted. Change it only for tests.', 'woo-shipping-gateway' ); ?></p>
		<?php endif; ?>
	</section>

	<section class="frenet-card">
		<h2><?php esc_html_e( 'Shipping', 'woo-shipping-gateway' ); ?></h2>
		<fieldset>
			<legend class="frenet-field"><?php esc_html_e( 'Default service', 'woo-shipping-gateway' ); ?></legend>
			<label class="frenet-inline"><input type="radio" name="frenet_labels[default_service]" value="best_price" <?php checked( 'best_price', $frenet_s['default_service'] ); ?>> <?php esc_html_e( 'Best price', 'woo-shipping-gateway' ); ?></label>
			<label class="frenet-inline"><input type="radio" name="frenet_labels[default_service]" value="best_time" <?php checked( 'best_time', $frenet_s['default_service'] ); ?>> <?php esc_html_e( 'Fastest', 'woo-shipping-gateway' ); ?></label>
		</fieldset>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[auto_best]" value="1" <?php checked( 'yes', $frenet_s['auto_best'] ); ?>> <span><?php esc_html_e( 'Select the best option automatically', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'Off: each order starts with the carrier the customer chose at checkout. On: it starts with the best one by the default service. You can always change it before creating.', 'woo-shipping-gateway' ); ?></p>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[batch_print]" value="1" <?php checked( 'yes', $frenet_s['batch_print'] ); ?>> <span><?php esc_html_e( 'Batch label printing', 'woo-shipping-gateway' ); ?></span></label>
		<label class="frenet-field" for="frenet-format"><?php esc_html_e( 'Label format', 'woo-shipping-gateway' ); ?></label>
		<select id="frenet-format" name="frenet_labels[label_format]">
			<option value="A4" <?php selected( 'A4', $frenet_s['label_format'] ); ?>>A4</option>
			<option value="10x15" <?php selected( '10x15', $frenet_s['label_format'] ); ?>>10x15</option>
		</select>
	</section>

	<section class="frenet-card" id="frenet-sender-settings">
		<h2><?php esc_html_e( 'Sender', 'woo-shipping-gateway' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Filled in from the store settings (WooCommerce > Settings > General and the Frenet shipping method). Change only what is different on the labels; empty a field to use the store value again.', 'woo-shipping-gateway' ); ?></p>
		<div class="frenet-sender">
			<?php
			$frenet_sender = WC_Frenet_Labels_Payload::sender();
			$frenet_fields = array(
				'name'         => array( __( 'Name', 'woo-shipping-gateway' ), 'text', 'organization', 'frenet-sender__wide' ),
				'document'     => array( __( 'CPF/CNPJ', 'woo-shipping-gateway' ), 'numeric', 'off', '' ),
				'email'        => array( __( 'E-mail', 'woo-shipping-gateway' ), 'email', 'email', '' ),
				'postcode'     => array( __( 'CEP', 'woo-shipping-gateway' ), 'numeric', 'postal-code', '' ),
				'address_1'    => array( __( 'Street', 'woo-shipping-gateway' ), 'text', 'address-line1', 'frenet-sender__wide' ),
				'number'       => array( __( 'Number', 'woo-shipping-gateway' ), 'text', 'off', '' ),
				'address_2'    => array( __( 'Complement', 'woo-shipping-gateway' ), 'text', 'address-line2', '' ),
				'neighborhood' => array( __( 'Neighborhood', 'woo-shipping-gateway' ), 'text', 'address-level3', '' ),
				'city'         => array( __( 'City', 'woo-shipping-gateway' ), 'text', 'address-level2', '' ),
				'state'        => array( __( 'State (UF)', 'woo-shipping-gateway' ), 'text', 'address-level1', '' ),
			);
			foreach ( $frenet_fields as $frenet_key => $frenet_field ) :
				?>
				<p class="<?php echo esc_attr( $frenet_field[3] ); ?>">
					<label class="frenet-field" for="frenet-sender-<?php echo esc_attr( $frenet_key ); ?>"><?php echo esc_html( $frenet_field[0] ); ?></label>
					<input id="frenet-sender-<?php echo esc_attr( $frenet_key ); ?>" class="widefat" name="frenet_labels[sender_<?php echo esc_attr( $frenet_key ); ?>]"
						type="<?php echo 'email' === $frenet_field[1] ? 'email' : 'text'; ?>"<?php echo 'numeric' === $frenet_field[1] ? ' inputmode="numeric"' : ''; ?><?php echo 'state' === $frenet_key ? ' maxlength="2"' : ''; ?>
						autocomplete="<?php echo esc_attr( $frenet_field[2] ); ?>" value="<?php echo esc_attr( $frenet_sender[ $frenet_key ] ); ?>">
				</p>
			<?php endforeach; ?>
		</div>
	</section>

	<section class="frenet-card">
		<h2><?php esc_html_e( 'Payment', 'woo-shipping-gateway' ); ?></h2>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[wallet_payment]" value="1" <?php checked( 'yes', $frenet_s['wallet_payment'] ); ?>> <span><?php esc_html_e( 'Pay with the wallet when creating', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'Off: labels bought here are created unpaid and wait in Labels until you pay them.', 'woo-shipping-gateway' ); ?></p>
	</section>

	<section class="frenet-card" id="frenet-auto-settings">
		<h2><?php esc_html_e( 'Automation', 'woo-shipping-gateway' ); ?></h2>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[auto_create]" value="1" <?php checked( 'yes', $frenet_s['auto_create'] ); ?> data-frenet-auto-on> <span><?php esc_html_e( 'Create the shipment automatically', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'A minute after an order with delivery in Brazil reaches the status chosen below, the store quotes it, picks the service by the rule below, creates the shipment and pays it with the wallet (when wallet payment is on). The result goes to the order history and to Create shipment > Notes.', 'woo-shipping-gateway' ); ?></p>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[auto_create_consent]" value="1" <?php checked( 'yes', $frenet_s['auto_create_consent'] ); ?> data-frenet-auto-consent> <span><?php esc_html_e( 'I authorise the store to buy labels and debit my Frenet wallet automatically, without confirming each order.', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'Without this authorisation the automation stays off. Orders without an NF-e key only go with carriers that accept the DC-e; when none does, nothing is created and the reason stays in Notes.', 'woo-shipping-gateway' ); ?></p>
		<?php
		$frenet_auto_status  = 'wc-' . WC_Frenet_Labels_Auto::status();
		$frenet_auto_options = WC_Frenet_Labels_Auto::status_options();
		$frenet_auto_missing = ! isset( $frenet_auto_options[ $frenet_auto_status ] );
		?>
		<label class="frenet-field" for="frenet-auto-status"><?php esc_html_e( 'Status that creates the shipment', 'woo-shipping-gateway' ); ?></label>
		<select id="frenet-auto-status" name="frenet_labels[auto_create_status]" aria-describedby="<?php echo esc_attr( $frenet_auto_missing ? 'frenet-auto-status-note frenet-auto-status-help' : 'frenet-auto-status-help' ); ?>">
			<?php if ( $frenet_auto_missing ) : ?>
				<?php /* translators: %s: slug of an order status that is no longer registered */ ?>
				<option value="<?php echo esc_attr( $frenet_auto_status ); ?>" selected><?php echo esc_html( sprintf( __( '%s (no longer exists)', 'woo-shipping-gateway' ), WC_Frenet_Status_Flow::bare( $frenet_auto_status ) ) ); ?></option>
			<?php endif; ?>
			<?php foreach ( $frenet_auto_options as $frenet_slug => $frenet_name ) : ?>
				<option value="<?php echo esc_attr( $frenet_slug ); ?>" <?php selected( $frenet_auto_status, $frenet_slug ); ?>><?php echo esc_html( $frenet_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php if ( $frenet_auto_missing ) : ?>
			<p id="frenet-auto-status-note" class="frenet-note" role="note"><?php esc_html_e( 'The status saved here no longer exists in the store (the plugin that added it may be off), so no shipment is created automatically. Pick another status and save.', 'woo-shipping-gateway' ); ?></p>
		<?php endif; ?>
		<p id="frenet-auto-status-help" class="description"><?php esc_html_e( 'Every status of the store is listed, including the ones other plugins add. The order does not need to be paid: reaching this status is enough. Unpaid, cancelled and refunded statuses, "On hold" (the payment has not arrived yet) and the Frenet statuses are not offered. With the Frenet statuses on, the shipment created here also moves the order through them.', 'woo-shipping-gateway' ); ?></p>
		<?php $frenet_quotes = WC_Frenet_Labels_Settings::quotes_at_checkout(); ?>
		<fieldset>
			<legend class="frenet-field"><?php esc_html_e( 'Which service', 'woo-shipping-gateway' ); ?></legend>
			<?php foreach ( WC_Frenet_Labels_Auto::rule_options() as $frenet_rule => $frenet_rule_label ) : ?>
				<label class="frenet-inline"><input type="radio" name="frenet_labels[auto_create_rule]" value="<?php echo esc_attr( $frenet_rule ); ?>" <?php checked( $frenet_rule, isset( WC_Frenet_Labels_Auto::rule_options()[ $frenet_s['auto_create_rule'] ] ) ? $frenet_s['auto_create_rule'] : 'best_price' ); ?>> <?php echo esc_html( $frenet_rule_label ); ?></label>
			<?php endforeach; ?>
		</fieldset>
		<p class="description">
		<?php
		echo esc_html(
			$frenet_quotes
			? __( 'Who decides, in this order: 1) the customer, when the rule is "the carrier the customer chose" and they paid for a Frenet service; 2) the products (Frenet > Products); 3) this rule.', 'woo-shipping-gateway' )
			: __( 'Frenet is not offered at checkout (no shipping zone has the Frenet method), so the customer never chooses. Who decides, in this order: 1) the products (Frenet > Products); 2) this rule.', 'woo-shipping-gateway' )
		);
		?>
			<a href="<?php echo esc_url( WC_Frenet_Labels_Admin::url( WC_Frenet_Labels_Admin::SLUG . '-products' ) ); ?>"><?php esc_html_e( 'Products', 'woo-shipping-gateway' ); ?></a></p>
		<label class="frenet-field" for="frenet-fallback"><?php esc_html_e( 'If the carrier a product asks for does not quote', 'woo-shipping-gateway' ); ?></label>
		<select id="frenet-fallback" name="frenet_labels[auto_carrier_fallback]">
			<option value="best_price" <?php selected( 'best_price', $frenet_s['auto_carrier_fallback'] ); ?>><?php esc_html_e( 'Use the best price instead', 'woo-shipping-gateway' ); ?></option>
			<option value="skip" <?php selected( 'skip', $frenet_s['auto_carrier_fallback'] ); ?>><?php esc_html_e( 'Do not create the shipment (leave the reason in Notes)', 'woo-shipping-gateway' ); ?></option>
		</select>
	</section>

	<section class="frenet-card">
		<h2><?php esc_html_e( 'Checkout', 'woo-shipping-gateway' ); ?></h2>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[autofill]" value="1" <?php checked( 'yes', $frenet_s['autofill'] ); ?>> <span><?php esc_html_e( 'Fill the address from the CEP', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'Street, neighborhood, city and state appear when the customer types the CEP, in the classic checkout, the checkout block and My Account. Number and complement are never changed. Leave it off if another plugin already does this.', 'woo-shipping-gateway' ); ?></p>
		<?php if ( WC_Frenet_Helper::other_cep_autofill() ) : ?>
			<p class="description"><?php esc_html_e( 'Infixs Checkout Fields already fills the address from the CEP at checkout and in My Account, so the Frenet one stays off on those pages and works only in the cart.', 'woo-shipping-gateway' ); ?></p>
		<?php endif; ?>
	</section>

	<?php
	$frenet_sources = WC_Frenet_Field_Map::sources();
	$frenet_samples = WC_Frenet_Field_Map::samples( array_keys( $frenet_sources ) );
	$frenet_added   = WC_Frenet_Checkout_Fields::active();
	$frenet_own     = WC_Frenet_Checkout_Fields::own_sources();
	$frenet_roles   = WC_Frenet_Field_Map::labels();
	$frenet_origins = array(
		'core'    => __( 'WooCommerce', 'woo-shipping-gateway' ),
		'classic' => __( 'Classic checkout', 'woo-shipping-gateway' ),
		'block'   => __( 'Checkout block', 'woo-shipping-gateway' ),
		'order'   => __( 'Found on recent orders', 'woo-shipping-gateway' ),
	);
	$frenet_suggested = false;
	?>
	<section class="frenet-card" id="frenet-fields-settings">
		<h2><?php esc_html_e( 'Checkout fields', 'woo-shipping-gateway' ); ?></h2>
		<p class="description"><?php esc_html_e( 'CPF/CNPJ, number, neighborhood and complement are not WooCommerce fields: each Brazilian checkout plugin saves them under its own name. Tell Frenet which field holds each one, so the labels get them right.', 'woo-shipping-gateway' ); ?></p>
		<input type="hidden" name="frenet_labels[checkout_fields]" value="no">
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[checkout_fields]" value="auto" <?php checked( 'no' !== $frenet_s['checkout_fields'] ); ?>> <span><?php esc_html_e( 'Add the missing fields to the checkout', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description">
			<?php
			if ( 'no' === $frenet_s['checkout_fields'] ) {
				esc_html_e( 'Turned off: Frenet adds no field to the checkout.', 'woo-shipping-gateway' );
			} elseif ( WC_Frenet_Checkout_Fields::other_plugin() ) {
				esc_html_e( 'A Brazilian checkout plugin is active and asks for these fields, so Frenet adds none.', 'woo-shipping-gateway' );
			} elseif ( ! WC_Frenet_Labels_Settings::ready() ) {
				esc_html_e( 'Only while Frenet labels are enabled. Frenet adds CPF or CNPJ (required), number (required) and neighborhood, only those the checkout does not have yet, in the classic checkout, the checkout block and My Account.', 'woo-shipping-gateway' );
			} elseif ( $frenet_added ) {
				/* translators: %s: list of fields, e.g. "CPF or CNPJ, Number" */
				echo esc_html( sprintf( __( 'Frenet is adding to the checkout: %s.', 'woo-shipping-gateway' ), implode( ', ', array_map( array( 'WC_Frenet_Checkout_Fields', 'name' ), $frenet_added ) ) ) );
			} else {
				esc_html_e( 'The checkout already has these fields, so Frenet adds none.', 'woo-shipping-gateway' );
			}
			?>
		</p>
		<div class="frenet-table-wrap">
			<table class="frenet-table frenet-map">
				<thead><tr>
					<th scope="col"><?php esc_html_e( 'On the label', 'woo-shipping-gateway' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Checkout field', 'woo-shipping-gateway' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last order', 'woo-shipping-gateway' ); ?></th>
				</tr></thead>
				<tbody>
				<?php
				foreach ( $frenet_roles as $frenet_role => $frenet_role_label ) :
					$frenet_current = WC_Frenet_Field_Map::valid_source( $frenet_s[ 'map_' . $frenet_role ] );
					$frenet_adds    = in_array( 'document_company' === $frenet_role ? 'document' : $frenet_role, $frenet_added, true );
					$frenet_guess   = $frenet_adds ? '' : WC_Frenet_Field_Map::suggestion( $frenet_sources, $frenet_role, $frenet_own );
					$frenet_pick = '' !== $frenet_current ? $frenet_current : $frenet_guess;
					if ( '' === $frenet_current && '' !== $frenet_guess ) {
						$frenet_suggested = true;
					}
					?>
					<tr>
						<th scope="row"><label for="frenet-map-<?php echo esc_attr( $frenet_role ); ?>"><?php echo esc_html( $frenet_role_label ); ?></label></th>
						<td>
							<select id="frenet-map-<?php echo esc_attr( $frenet_role ); ?>" name="frenet_labels[map_<?php echo esc_attr( $frenet_role ); ?>]" data-frenet-map>
								<option value="" data-sample=""><?php echo esc_html( 'complement' === $frenet_role ? __( 'Automatic (address line 2)', 'woo-shipping-gateway' ) : __( 'Automatic (usual names)', 'woo-shipping-gateway' ) ); ?></option>
								<?php
								foreach ( $frenet_origins as $frenet_origin => $frenet_origin_label ) :
									$frenet_options = wp_list_filter( $frenet_sources, array( 'origin' => $frenet_origin ) );
									if ( ! $frenet_options ) {
										continue;
									}
									?>
									<optgroup label="<?php echo esc_attr( $frenet_origin_label ); ?>">
										<?php foreach ( $frenet_options as $frenet_source => $frenet_info ) : ?>
											<option value="<?php echo esc_attr( $frenet_source ); ?>" data-sample="<?php echo esc_attr( $frenet_samples[ $frenet_source ] ?? '' ); ?>" <?php selected( $frenet_pick, $frenet_source ); ?>>
												<?php
												$frenet_path = str_replace( '{group}', '…', (string) substr( $frenet_source, 5 ) );
												$frenet_name = 'order' === $frenet_info['origin'] ? $frenet_info['label'] : $frenet_info['label'] . ' (' . $frenet_path . ')';
												if ( in_array( $frenet_source, $frenet_own, true ) ) {
													$frenet_name .= ' · Frenet';
												} elseif ( $frenet_source === $frenet_guess && '' === $frenet_current ) {
													$frenet_name .= ' · ' . __( 'suggested', 'woo-shipping-gateway' );
												}
												echo esc_html( $frenet_name );
												?>
											</option>
										<?php endforeach; ?>
									</optgroup>
								<?php endforeach; ?>
							</select>
						</td>
						<td class="frenet-muted" data-frenet-map-sample><?php echo esc_html( '' !== $frenet_pick ? ( $frenet_samples[ $frenet_pick ] ?? '—' ) : '—' ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php if ( $frenet_suggested ) : ?>
			<p class="frenet-note" role="note"><?php esc_html_e( 'The fields marked "suggested" were recognized by their names. Check the last order column and save to confirm them.', 'woo-shipping-gateway' ); ?></p>
		<?php endif; ?>
		<p class="description"><?php esc_html_e( 'Automatic tries the names used by Brazilian Market and the most common plugins (cpf, cnpj, cpf_cnpj, taxvat, number, numero, neighborhood, bairro). Without a neighborhood field, address line 2 is the neighborhood unless it reads like a complement ("Apto 12", "Bloco B"). On the Create shipment screen you can still complete the recipient of each order.', 'woo-shipping-gateway' ); ?></p>
	</section>

	<section class="frenet-card" id="frenet-tracking-settings">
		<h2><?php esc_html_e( 'Tracking', 'woo-shipping-gateway' ); ?></h2>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[tracking_sync]" value="1" <?php checked( 'yes', $frenet_s['tracking_sync'] ); ?>> <span><?php esc_html_e( 'Check the tracking automatically every hour', 'woo-shipping-gateway' ); ?></span></label>
		<p class="description"><?php esc_html_e( 'Orders with a tracking code (bought here or added by hand) are checked with Frenet until they are delivered.', 'woo-shipping-gateway' ); ?></p>
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[tracking_email]" value="1" <?php checked( 'yes', $frenet_s['tracking_email'] ); ?>> <span><?php esc_html_e( 'E-mail the tracking code to the customer', 'woo-shipping-gateway' ); ?></span></label>
	</section>

	<?php
	$frenet_flow_labels = WC_Frenet_Order_Statuses::labels();
	$frenet_flow_from   = WC_Frenet_Order_Statuses::sources();
	$frenet_flow_entry  = 'wc-' . WC_Frenet_Status_Flow::entry();
	$frenet_flow_exit   = 'wc-' . WC_Frenet_Status_Flow::exit_status();
	$frenet_flow_done   = WC_Frenet_Status_Flow::completion();
	$frenet_flow_done   = '' === $frenet_flow_done ? '' : 'wc-' . $frenet_flow_done;
	$frenet_flow_manual = __( 'Changing the status of an order by hand, or with a rule of another plugin, stops the automation on that order: from then on, every status change of that order is made by hand.', 'woo-shipping-gateway' );
	?>
	<?php if ( ! WC_Frenet_Order_Statuses::imported() ) : ?>
	<section class="frenet-card" id="frenet-flow-settings">
		<h2><?php esc_html_e( 'Order status', 'woo-shipping-gateway' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Frenet can add its label and tracking statuses to the WooCommerce orders (Label created, Awaiting posting, Posted, In transit, Out for delivery, Delivered and others) and move each order through them. Import them only if you want to use them: without them, the orders keep your own statuses and nothing changes them automatically.', 'woo-shipping-gateway' ); ?></p>
		<?php if ( WC_Frenet_Labels_Settings::ready() ) : ?>
			<p><button type="submit" form="frenet-import-statuses" class="button"><?php esc_html_e( 'Import Frenet statuses', 'woo-shipping-gateway' ); ?></button></p>
			<p class="description"><?php esc_html_e( 'This is done once. Then you choose which statuses to use and where the flow starts and ends.', 'woo-shipping-gateway' ); ?></p>
		<?php else : ?>
			<p class="frenet-note" role="note"><?php esc_html_e( 'Available once the Frenet labels are on: turn on "Enable Frenet labels" above and connect your account.', 'woo-shipping-gateway' ); ?></p>
		<?php endif; ?>
	</section>
	<?php else : ?>
	<section class="frenet-card" id="frenet-flow-settings">
		<h2><?php esc_html_e( 'Order status', 'woo-shipping-gateway' ); ?></h2>
		<input type="hidden" name="frenet_labels[flow]" value="1">
		<label class="frenet-switch"><input type="checkbox" name="frenet_labels[tracking_status]" value="1" <?php checked( 'yes', $frenet_s['tracking_status'] ); ?>> <span><?php esc_html_e( 'Move the order through the Frenet statuses automatically', 'woo-shipping-gateway' ); ?></span>
			<span class="frenet-tip" tabindex="0" role="img" data-tip="<?php echo esc_attr( $frenet_flow_manual ); ?>" aria-label="<?php echo esc_attr( $frenet_flow_manual ); ?>">?</span></label>
		<p class="description"><?php esc_html_e( 'The order follows the label (created, paid, posted) and the tracking events, which need the hourly tracking check above. It never goes back to an earlier step, and orders outside the flow (cancelled, refunded, on other statuses) are never changed.', 'woo-shipping-gateway' ); ?></p>

		<label class="frenet-field" for="frenet-flow-entry"><?php esc_html_e( 'Entry status', 'woo-shipping-gateway' ); ?></label>
		<select id="frenet-flow-entry" name="frenet_labels[flow_entry]" aria-describedby="frenet-flow-entry-help">
			<?php foreach ( WC_Frenet_Status_Flow::entry_options() as $frenet_slug => $frenet_name ) : ?>
				<option value="<?php echo esc_attr( $frenet_slug ); ?>" <?php selected( $frenet_flow_entry, $frenet_slug ); ?>><?php echo esc_html( $frenet_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<p id="frenet-flow-entry-help" class="description"><?php esc_html_e( 'The flow starts when a paid order reaches this status. The Frenet statuses are listed right after it. "On hold" (the payment has not arrived yet) and "Completed" (the end of the order) are not offered.', 'woo-shipping-gateway' ); ?></p>

		<label class="frenet-field" for="frenet-flow-exit"><?php esc_html_e( 'Exit status', 'woo-shipping-gateway' ); ?></label>
		<select id="frenet-flow-exit" name="frenet_labels[flow_exit]" aria-describedby="frenet-flow-exit-help">
			<?php foreach ( WC_Frenet_Status_Flow::exit_options() as $frenet_slug => $frenet_name ) : ?>
				<option value="<?php echo esc_attr( $frenet_slug ); ?>" <?php selected( $frenet_flow_exit, $frenet_slug ); ?>><?php echo esc_html( $frenet_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<p id="frenet-flow-exit-help" class="description"><?php esc_html_e( 'When Frenet reports the delivery, the order goes to this status and leaves the flow. It must differ from the entry status. "On hold" and "Processing" are not offered: the order is not finished there.', 'woo-shipping-gateway' ); ?></p>

		<label class="frenet-field" for="frenet-flow-completion"><?php esc_html_e( 'Completion status', 'woo-shipping-gateway' ); ?></label>
		<select id="frenet-flow-completion" name="frenet_labels[flow_completion]" aria-describedby="frenet-flow-completion-help">
			<option value=""><?php esc_html_e( 'None: the order ends in the exit status', 'woo-shipping-gateway' ); ?></option>
			<?php foreach ( WC_Frenet_Status_Flow::completion_options() as $frenet_slug => $frenet_name ) : ?>
				<option value="<?php echo esc_attr( $frenet_slug ); ?>" <?php selected( $frenet_flow_done, $frenet_slug ); ?> <?php disabled( $frenet_flow_exit, $frenet_slug ); ?>><?php echo esc_html( $frenet_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<p id="frenet-flow-completion-help" class="description"><?php esc_html_e( 'After the exit status, the order goes on to this status. Use it when the exit is not the end of the order, for example exit "Delivered" and completion "Completed": the customer gets the e-mail of each one.', 'woo-shipping-gateway' ); ?></p>

		<label class="frenet-field" for="frenet-flow-completion-days"><?php esc_html_e( 'Complete after (days)', 'woo-shipping-gateway' ); ?></label>
		<input type="number" id="frenet-flow-completion-days" class="small-text" name="frenet_labels[flow_completion_days]" value="<?php echo esc_attr( (string) WC_Frenet_After_Delivery::completion_days() ); ?>" min="0" max="<?php echo esc_attr( (string) WC_Frenet_After_Delivery::MAX_DAYS ); ?>" step="1" inputmode="numeric" aria-describedby="frenet-flow-completion-days-help">
		<p id="frenet-flow-completion-days-help" class="description"><?php esc_html_e( 'Days counted from the delivery. 0 completes the order right away; with more days, the order is completed within the hour after the days are over, even with the hourly tracking check off.', 'woo-shipping-gateway' ); ?></p>

		<label class="frenet-field" for="frenet-flow-return-days"><?php esc_html_e( 'Return period (days)', 'woo-shipping-gateway' ); ?></label>
		<input type="number" id="frenet-flow-return-days" class="small-text" name="frenet_labels[flow_return_days]" value="<?php echo esc_attr( (string) WC_Frenet_After_Delivery::return_days() ); ?>" min="0" max="<?php echo esc_attr( (string) WC_Frenet_After_Delivery::MAX_DAYS ); ?>" step="1" inputmode="numeric" aria-describedby="frenet-flow-return-days-help">
		<p id="frenet-flow-return-days-help" class="description"><?php esc_html_e( 'For these days after the delivery the tracking is still checked. When the carrier reports a return on the same tracking code, the order goes to "Returning", even if it was already completed, and is no longer completed by Frenet. The Brazilian Consumer Defense Code (art. 49) gives 7 days to withdraw from an online purchase, counted from the receipt. 0 turns it off.', 'woo-shipping-gateway' ); ?></p>

		<p class="frenet-field"><?php esc_html_e( 'Frenet statuses', 'woo-shipping-gateway' ); ?></p>
		<?php
		$frenet_flow_defaults  = WC_Frenet_Order_Statuses::default_labels();
		$frenet_flow_manual_on = WC_Frenet_Order_Statuses::manual();
		$frenet_flow_mode_tip  = __( 'Automatic: Frenet moves the order to this status. Manual: the status stays in the store for you to pick on the order, and Frenet never moves an order to it.', 'woo-shipping-gateway' );
		$frenet_flow_mail_tip  = __( 'Sent when the order reaches this status, moved by Frenet or by hand.', 'woo-shipping-gateway' );
		$frenet_flow_slug_tip  = __( 'Under each name, the slug: the WooCommerce API, webhooks and integrations (ERPs, marketing e-mails) find the status by it, with "wc-" in front in the database. It never changes, even when the name is changed.', 'woo-shipping-gateway' );
		?>
		<div class="frenet-table-wrap frenet-flow-wrap">
			<table class="frenet-table frenet-flow-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Enabled', 'woo-shipping-gateway' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status name', 'woo-shipping-gateway' ); ?> <span class="frenet-tip" tabindex="0" role="img" data-tip="<?php echo esc_attr( $frenet_flow_slug_tip ); ?>" aria-label="<?php echo esc_attr( $frenet_flow_slug_tip ); ?>">?</span></th>
						<th scope="col"><?php esc_html_e( 'Change status', 'woo-shipping-gateway' ); ?> <span class="frenet-tip" tabindex="0" role="img" data-tip="<?php echo esc_attr( $frenet_flow_mode_tip ); ?>" aria-label="<?php echo esc_attr( $frenet_flow_mode_tip ); ?>">?</span></th>
						<th scope="col"><?php esc_html_e( 'Notification', 'woo-shipping-gateway' ); ?> <span class="frenet-tip" tabindex="0" role="img" data-tip="<?php echo esc_attr( $frenet_flow_mail_tip ); ?>" aria-label="<?php echo esc_attr( $frenet_flow_mail_tip ); ?>">?</span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( array_merge( WC_Frenet_Order_Statuses::optional(), array( WC_Frenet_Order_Statuses::DELIVERED ) ) as $frenet_slug ) : ?>
						<?php
						$frenet_key      = WC_Frenet_Order_Statuses::without_prefix( $frenet_slug );
						$frenet_is_exit  = WC_Frenet_Order_Statuses::DELIVERED === $frenet_slug;
						$frenet_on       = WC_Frenet_Order_Statuses::enabled( $frenet_slug );
						$frenet_name_tip = sprintf(
							/* translators: %s: Frenet label status or tracking event */
							__( 'Comes from Frenet: %s.', 'woo-shipping-gateway' ),
							$frenet_flow_from[ $frenet_slug ]
						);
						if ( ! WC_Frenet_Order_Statuses::customer_sees( $frenet_slug ) ) {
							$frenet_name_tip .= ' ' . sprintf(
								/* translators: %s: name of the "In transit" status */
								__( 'Only the store sees it: the customer sees "%s".', 'woo-shipping-gateway' ),
								$frenet_flow_labels[ WC_Frenet_Order_Statuses::TRANSIT ]
							);
						}
						if ( $frenet_is_exit ) {
							$frenet_name_tip .= ' ' . __( 'It is in the store when it is the exit status.', 'woo-shipping-gateway' );
						}
						?>
						<tr class="frenet-flow-row<?php echo $frenet_on ? '' : ' is-off'; ?>" data-frenet-flow-row>
							<td>
								<label class="frenet-toggle">
									<?php if ( $frenet_is_exit ) : ?>
										<input type="checkbox" disabled <?php checked( $frenet_on ); ?> data-frenet-flow-exit-on="<?php echo esc_attr( $frenet_slug ); ?>" aria-label="<?php echo esc_attr( $frenet_flow_labels[ $frenet_slug ] ); ?>">
									<?php else : ?>
										<input type="checkbox" id="frenet-flow-<?php echo esc_attr( $frenet_key ); ?>" name="frenet_labels[flow_on][<?php echo esc_attr( $frenet_key ); ?>]" value="1" <?php checked( $frenet_on ); ?> data-frenet-flow-on aria-label="<?php echo esc_attr( $frenet_flow_labels[ $frenet_slug ] ); ?>">
									<?php endif; ?>
									<span class="frenet-toggle__track" aria-hidden="true"></span>
								</label>
							</td>
							<td>
								<div class="frenet-float">
									<span class="frenet-float__label"><label for="frenet-flow-name-<?php echo esc_attr( $frenet_key ); ?>"><?php echo esc_html( $frenet_flow_defaults[ $frenet_slug ] ); ?></label> <span class="frenet-tip" tabindex="0" role="img" data-tip="<?php echo esc_attr( $frenet_name_tip ); ?>" aria-label="<?php echo esc_attr( $frenet_name_tip ); ?>">?</span></span>
									<input type="text" id="frenet-flow-name-<?php echo esc_attr( $frenet_key ); ?>" name="frenet_labels[flow_name][<?php echo esc_attr( $frenet_key ); ?>]" value="<?php echo esc_attr( $frenet_flow_labels[ $frenet_slug ] ); ?>" placeholder="<?php echo esc_attr( $frenet_flow_defaults[ $frenet_slug ] ); ?>" maxlength="40">
								</div>
								<span class="frenet-small frenet-flow-slug"><?php esc_html_e( 'Slug:', 'woo-shipping-gateway' ); ?> <code><?php echo esc_html( $frenet_key ); ?></code> <button type="button" class="button-link" data-frenet-copy="<?php echo esc_attr( $frenet_key ); ?>" data-frenet-copied="<?php esc_attr_e( 'Copied', 'woo-shipping-gateway' ); ?>" data-frenet-copy-failed="<?php esc_attr_e( 'Press Ctrl+C', 'woo-shipping-gateway' ); ?>" data-frenet-copy-failed-mac="<?php esc_attr_e( 'Press Cmd+C', 'woo-shipping-gateway' ); ?>" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: status slug */ __( 'Copy the slug %s', 'woo-shipping-gateway' ), $frenet_key ) ); ?>"><?php esc_html_e( 'Copy', 'woo-shipping-gateway' ); ?></button></span>
							</td>
							<td>
								<?php if ( $frenet_is_exit ) : ?>
									<select disabled aria-label="<?php esc_attr_e( 'Change status', 'woo-shipping-gateway' ); ?>"><option><?php esc_html_e( 'Automatic', 'woo-shipping-gateway' ); ?></option></select>
									<span class="frenet-small frenet-flow-exit-note">
										<?php
										echo esc_html(
											sprintf(
												/* translators: %s: name of the "Delivered" status */
												__( 'On when "%s" is the exit status.', 'woo-shipping-gateway' ),
												$frenet_flow_labels[ $frenet_slug ]
											)
										);
										?>
									</span>
								<?php else : ?>
									<select name="frenet_labels[flow_mode][<?php echo esc_attr( $frenet_key ); ?>]" aria-label="<?php esc_attr_e( 'Change status', 'woo-shipping-gateway' ); ?>">
										<option value="auto"><?php esc_html_e( 'Automatic', 'woo-shipping-gateway' ); ?></option>
										<option value="manual" <?php selected( in_array( $frenet_slug, $frenet_flow_manual_on, true ) ); ?>><?php esc_html_e( 'Manual', 'woo-shipping-gateway' ); ?></option>
									</select>
								<?php endif; ?>
							</td>
							<td>
								<label class="frenet-check"><input type="checkbox" name="frenet_labels[flow_mail][<?php echo esc_attr( $frenet_key ); ?>]" value="1" <?php checked( WC_Frenet_Order_Statuses::mail_on( $frenet_slug ) ); ?>> <?php echo esc_html( WC_Frenet_Order_Statuses::customer_sees( $frenet_slug ) ? __( 'Send e-mail to the customer', 'woo-shipping-gateway' ) : __( 'Send e-mail to the store', 'woo-shipping-gateway' ) ); ?></label>
								<a class="frenet-small" href="<?php echo esc_url( WC_Frenet_Order_Statuses::mail_url( $frenet_slug ) ); ?>"><?php esc_html_e( 'Customize e-mail', 'woo-shipping-gateway' ); ?></a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p class="description"><?php esc_html_e( 'A status turned off is skipped: the order stays where it is until a status that is on arrives. It leaves the order lists once no order is in it. A failed or cancelled label takes the order back to the entry status, and a package left at the drop-off point stays in "Awaiting posting" until the carrier posts it.', 'woo-shipping-gateway' ); ?></p>
		<p class="description"><?php esc_html_e( 'A new name is used in the store, for the customer and in the e-mails; in the admin it shows with "(Frenet)" after it. Clear it to go back to the default name.', 'woo-shipping-gateway' ); ?></p>
	</section>
	<?php endif; ?>

	</div>
	<div class="frenet-bar">
		<span class="frenet-muted frenet-small"><?php esc_html_e( 'Changes apply to the next labels and quotes.', 'woo-shipping-gateway' ); ?></span>
		<div class="frenet-bar__actions">
			<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Save changes', 'woo-shipping-gateway' ); ?></button>
		</div>
	</div>
</form>
<?php if ( ! WC_Frenet_Order_Statuses::imported() && WC_Frenet_Labels_Settings::ready() ) : ?>
<form id="frenet-import-statuses" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
	<input type="hidden" name="action" value="frenet_labels_import_statuses">
	<?php wp_nonce_field( WC_Frenet_Labels_Admin::NONCE_IMPORT, WC_Frenet_Labels_Admin::NONCE_IMPORT, false ); ?>
</form>
<?php endif; ?>
<dialog class="frenet-dialog frenet-dialog--auto" data-frenet-auto-dialog aria-labelledby="frenet-auto-title">
	<form method="dialog">
		<h2 id="frenet-auto-title"><?php esc_html_e( 'Turn on automatic shipments?', 'woo-shipping-gateway' ); ?></h2>
		<div class="frenet-note frenet-note--warn" role="alert">
			<strong><?php esc_html_e( 'The store will spend your Frenet balance on its own.', 'woo-shipping-gateway' ); ?></strong>
			<p><?php esc_html_e( 'A minute after each order with delivery in Brazil reaches the status chosen, it quotes the freight, creates the shipment and pays it with the wallet, without asking anyone. Each label is charged exactly like one you create by hand.', 'woo-shipping-gateway' ); ?></p>
		</div>
		<ul class="frenet-list">
			<li><?php esc_html_e( 'Status that creates the shipment:', 'woo-shipping-gateway' ); ?> <strong data-frenet-auto-status-name></strong></li>
			<li><?php esc_html_e( 'Service:', 'woo-shipping-gateway' ); ?> <strong data-frenet-auto-rule></strong></li>
			<li><?php esc_html_e( 'Orders without an NF-e key only go with carriers that accept the DC-e; when none does, nothing is created and the reason stays in Notes.', 'woo-shipping-gateway' ); ?></li>
			<li><?php esc_html_e( 'A label that should not go out: cancel it in Labels and Frenet returns the amount to the wallet.', 'woo-shipping-gateway' ); ?></li>
			<li><?php esc_html_e( 'You can turn it off here at any time.', 'woo-shipping-gateway' ); ?></li>
		</ul>
		<div class="frenet-actions">
			<button value="cancel" class="button"><?php esc_html_e( 'Not now', 'woo-shipping-gateway' ); ?></button>
			<button value="confirm" class="button button-primary"><?php esc_html_e( 'I understand, turn it on', 'woo-shipping-gateway' ); ?></button>
		</div>
	</form>
</dialog>

