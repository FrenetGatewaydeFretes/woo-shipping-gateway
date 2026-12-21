<?php
/**
 * Settings of the Frenet labels.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings of the Frenet labels screens, in their own option so the shipping method settings
 * (woocommerce_frenet_<instance>_settings, a contract with live stores) are never touched.
 */
class WC_Frenet_Labels_Settings {

	const OPTION      = 'woocommerce_frenet_labels_settings';
	const DEFAULT_URL = 'https://whitelabel.frenet.com.br/v1';

	/**
	 * Partner token of the stores without one of their own.
	 *
	 * @var string
	 */
	private const PARTNER = 'CE157DE1P95E8P4D9BP93F9PF6A4C191F096';

	/**
	 * Frenet statuses that start off on stores that already used the Frenet statuses before the status flow (3.1.0 and
	 * older, with the tracking status on or off): they keep only In transit, Awaiting pickup, Returning and Delivered
	 * until they choose.
	 *
	 * @var string
	 */
	const LEGACY_FLOW_OFF = 'frenet-label,frenet-awaiting,frenet-posted,frenet-delayed,frenet-delivering,frenet-lost';

	/**
	 * Exit status of those stores: their orders already end in Delivered.
	 *
	 * @var string
	 */
	const LEGACY_FLOW_EXIT = 'frenet-delivered';

	/**
	 * Settings of this request (the option is not autoloaded), until the option changes.
	 *
	 * @var array<string, string>|null
	 */
	private static $cache = null;

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $hook ) {
			add_action( $hook . self::OPTION, array( __CLASS__, 'flush' ) );
		}
		add_action( 'switch_blog', array( __CLASS__, 'flush' ) );
	}

	/**
	 * Forgets the settings read in this request.
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Defaults: everything off and the safest choices.
	 *
	 * The address-by-CEP and the tracking sync start off: other Brazilian checkout plugins may
	 * already fill the address, and the sync calls the Frenet API every hour. The status e-mails
	 * start on because they only fire when the automatic status (off by default) changes an order.
	 *
	 * @return array<string, string>
	 */
	public static function defaults() {
		return array(
			'enabled'               => 'no',
			'token'                 => '',
			'partner_token'         => '',
			'api_url'               => self::DEFAULT_URL,
			'default_service'       => WC_Frenet_Labels_Compare::BEST_PRICE,
			'auto_best'             => 'no',
			'batch_print'           => 'yes',
			'wallet_payment'        => 'yes',
			'auto_create'           => 'no',
			'auto_create_rule'      => 'customer',
			'auto_create_consent'   => 'no',
			'auto_create_status'    => '',
			'auto_carrier_fallback' => 'best_price',
			'journey'               => 'here',
			'label_format'          => 'A4',
			'sender_name'           => '',
			'sender_postcode'       => '',
			'sender_address_1'      => '',
			'sender_number'         => '',
			'sender_address_2'      => '',
			'sender_neighborhood'   => '',
			'sender_city'           => '',
			'sender_state'          => '',
			'sender_email'          => '',
			'sender_document'       => '',
			'autofill'              => 'no',
			'checkout_fields'       => 'auto',
			'map_document'          => '',
			'map_document_company'  => '',
			'map_number'            => '',
			'map_neighborhood'      => '',
			'map_complement'        => '',
			'tracking_sync'         => 'no',
			'tracking_status'       => 'no',
			'tracking_email'        => 'yes',
			'flow_entry'            => '',
			'flow_exit'             => '',
			'flow_completion'       => '',
			'flow_completion_days'  => '0',
			'flow_return_days'      => '7',
			'flow_disabled'         => '',
			'flow_manual'           => '',
			'flow_names'            => '',
			// First steps (WC_Frenet_Labels_Setup): each one is "yes" once the merchant confirmed it.
			'setup_account'         => 'no',
			'setup_sender'          => 'no',
		);
	}

	/**
	 * All settings merged with the defaults (the stores that used the Frenet statuses before the flow keep their four
	 * statuses and Delivered as the exit).
	 *
	 * @return array<string, string>
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$saved = get_option( self::OPTION, array() );
			$saved = is_array( $saved ) ? array_map( 'strval', $saved ) : array();
			if ( ! isset( $saved['flow_disabled'] ) && ( 'yes' === ( $saved['tracking_status'] ?? '' ) || get_option( WC_Frenet_Order_Statuses::IMPORTED ) ) ) {
				$saved['flow_disabled'] = self::LEGACY_FLOW_OFF;
				$saved['flow_exit']     = $saved['flow_exit'] ?? self::LEGACY_FLOW_EXIT;
			}
			self::$cache = array_merge( self::defaults(), $saved );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? trim( (string) $all[ $key ] ) : '';
	}

	/**
	 * Whether a yes/no setting is on.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function on( $key ) {
		return 'yes' === self::get( $key );
	}

	/**
	 * Saves only the known keys, sanitized. An empty token field keeps the saved token
	 * (the tokens are never printed back into the page).
	 *
	 * @param array<string, mixed> $input Raw form values.
	 * @return void
	 */
	public static function save( array $input ) {
		$current = self::all();
		$out     = $current;
		foreach ( array( 'enabled', 'auto_best', 'batch_print', 'wallet_payment', 'auto_create', 'auto_create_consent', 'autofill', 'tracking_sync', 'tracking_status', 'tracking_email' ) as $flag ) {
			$out[ $flag ] = ! empty( $input[ $flag ] ) ? 'yes' : 'no';
		}
		$token                  = sanitize_text_field( (string) ( $input['token'] ?? '' ) );
		$out['token']           = '' !== $token ? $token : $current['token'];
		$partner                = sanitize_text_field( (string) ( $input['partner_token'] ?? '' ) );
		$out['partner_token']   = '' !== $partner ? $partner : $current['partner_token'];
		$out['api_url']         = isset( $input['api_url'] ) ? self::clean_api_url( $input['api_url'] ) : $current['api_url'];
		$out['default_service'] = WC_Frenet_Labels_Compare::BEST_TIME === ( $input['default_service'] ?? '' ) ? WC_Frenet_Labels_Compare::BEST_TIME : WC_Frenet_Labels_Compare::BEST_PRICE;
		// The labels are always bought from the store (the "send to the Frenet panel" choice was dropped on 2026-10-20).
		$out['journey']          = 'here';
		$out['label_format']     = '10x15' === ( $input['label_format'] ?? '' ) ? '10x15' : 'A4';
		$rule                    = (string) ( $input['auto_create_rule'] ?? '' );
		$out['auto_create_rule'] = in_array( $rule, array( 'customer', 'best_price', 'best_time' ), true ) ? $rule : 'customer';
		// Without Frenet quoting at checkout the customer never chooses: that rule cannot be saved.
		if ( 'customer' === $out['auto_create_rule'] && ! self::quotes_at_checkout() ) {
			$out['auto_create_rule'] = 'best_price';
		}
		$out['auto_carrier_fallback'] = 'skip' === ( $input['auto_carrier_fallback'] ?? '' ) ? 'skip' : 'best_price';
		$trigger                      = WC_Frenet_Status_Flow::bare( (string) ( $input['auto_create_status'] ?? '' ) );
		if ( isset( WC_Frenet_Labels_Auto::status_options()[ 'wc-' . $trigger ] ) || ( '' !== $trigger && $trigger === $current['auto_create_status'] ) ) {
			$out['auto_create_status'] = $trigger;
		}
		// The automation needs the merchant's explicit authorisation to debit the wallet without confirming each order.
		if ( 'yes' !== $out['auto_create_consent'] ) {
			$out['auto_create'] = 'no';
		}
		$out = array_merge( $out, self::sender_input( $input ) );
		if ( isset( $input['checkout_fields'] ) ) {
			$out['checkout_fields'] = 'no' === $input['checkout_fields'] ? 'no' : 'auto';
		}
		foreach ( WC_Frenet_Field_Map::ROLES as $role ) {
			if ( isset( $input[ 'map_' . $role ] ) ) {
				$out[ 'map_' . $role ] = WC_Frenet_Field_Map::valid_source( sanitize_text_field( (string) $input[ 'map_' . $role ] ) );
			}
		}
		$out = array_merge( $out, self::flow_input( $input, $out ) );
		if ( ! empty( $input['clear_token'] ) ) {
			$out['token'] = '';
		}
		if ( ! empty( $input['clear_partner_token'] ) ) {
			$out['partner_token'] = '';
		}
		update_option( self::OPTION, $out, false );
		self::flush();
		if ( isset( $input['flow'] ) ) {
			WC_Frenet_Order_Statuses::save_mails( (array) ( $input['flow_mail'] ?? array() ) );
			WC_Frenet_Order_Statuses::refresh_kept();
		}
	}

	/**
	 * Status flow fields of the settings form: entry, exit and completion statuses among the ones offered, the days
	 * before the completion and of the return period, the Frenet statuses turned off (the ones not ticked), the ones set
	 * to "Manual" and the names given to them. Without the flow fields in the form nothing changes.
	 *
	 * @param array<string, mixed>  $input   Raw form values.
	 * @param array<string, string> $current Settings being saved.
	 * @return array<string, string>
	 */
	public static function flow_input( array $input, array $current ) {
		if ( ! isset( $input['flow'] ) ) {
			return array();
		}
		$entry = 'wc-' . WC_Frenet_Status_Flow::bare( (string) ( $input['flow_entry'] ?? '' ) );
		$entry = isset( WC_Frenet_Status_Flow::entry_options()[ $entry ] ) ? WC_Frenet_Order_Statuses::without_prefix( $entry ) : $current['flow_entry'];
		$exit  = 'wc-' . WC_Frenet_Status_Flow::bare( (string) ( $input['flow_exit'] ?? '' ) );
		$exit  = isset( WC_Frenet_Status_Flow::exit_options()[ $exit ] ) && 'wc-' . $entry !== $exit ? WC_Frenet_Order_Statuses::without_prefix( $exit ) : $current['flow_exit'];
		$done  = 'wc-' . WC_Frenet_Status_Flow::bare( (string) ( $input['flow_completion'] ?? '' ) );
		$done  = isset( WC_Frenet_Status_Flow::completion_options()[ $done ] ) && ! in_array( $done, array( 'wc-' . $entry, 'wc-' . $exit ), true ) ? WC_Frenet_Order_Statuses::without_prefix( $done ) : '';
		$on    = array_map( array( 'WC_Frenet_Order_Statuses', 'with_prefix' ), array_map( 'sanitize_key', array_keys( array_filter( (array) ( $input['flow_on'] ?? array() ) ) ) ) );
		$off   = array_diff( WC_Frenet_Order_Statuses::optional(), $on );
		$modes = (array) ( $input['flow_mode'] ?? array() );
		$hand  = array();
		foreach ( WC_Frenet_Order_Statuses::optional() as $slug ) {
			if ( 'manual' === ( $modes[ WC_Frenet_Order_Statuses::without_prefix( $slug ) ] ?? '' ) ) {
				$hand[] = WC_Frenet_Status_Flow::bare( $slug );
			}
		}
		return array(
			'flow_entry'           => $entry,
			'flow_exit'            => $exit,
			'flow_completion'      => $done,
			'flow_completion_days' => (string) WC_Frenet_After_Delivery::days( $input['flow_completion_days'] ?? $current['flow_completion_days'] ),
			'flow_return_days'     => (string) WC_Frenet_After_Delivery::days( $input['flow_return_days'] ?? $current['flow_return_days'] ),
			'flow_disabled'        => implode( ',', array_map( array( 'WC_Frenet_Status_Flow', 'bare' ), $off ) ),
			'flow_manual'          => implode( ',', $hand ),
			'flow_names'           => self::flow_names_input( (array) ( $input['flow_name'] ?? array() ) ),
		);
	}

	/**
	 * Names given to the Frenet statuses in the settings, as saved: only the ones that differ from the default name,
	 * without "(Frenet)" (the admin adds it) and at most 40 characters.
	 *
	 * @param array<string, mixed> $input Status without "wc-" → name typed.
	 * @return string
	 */
	public static function flow_names_input( array $input ) {
		$defaults = WC_Frenet_Order_Statuses::default_labels();
		$out      = array();
		foreach ( WC_Frenet_Order_Statuses::slugs() as $slug ) {
			$key  = WC_Frenet_Order_Statuses::without_prefix( $slug );
			$name = trim( preg_replace( '/\s*\(Frenet\)$/i', '', sanitize_text_field( (string) ( $input[ $key ] ?? '' ) ) ) );
			$name = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 40 ) : substr( $name, 0, 40 );
			if ( '' !== $name && $name !== $defaults[ $slug ] ) {
				$out[ $key ] = $name;
			}
		}
		return $out ? (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE ) : '';
	}

	/**
	 * Saves some keys and keeps the rest (the first steps save one step at a time).
	 *
	 * @param array<string, string> $values Already sanitized values.
	 * @return void
	 */
	public static function update( array $values ) {
		$out = array_merge( self::all(), array_intersect_key( $values, self::defaults() ) );
		update_option( self::OPTION, array_map( 'strval', $out ), false );
		self::flush();
	}

	/**
	 * Sender fields of a form, sanitized, as "sender_<key>" settings.
	 * A value equal to the store's is saved empty, so it keeps following WooCommerce > Settings > General.
	 *
	 * @param array<string, mixed> $input Raw form values.
	 * @return array<string, string>
	 */
	public static function sender_input( array $input ) {
		$store = WC_Frenet_Labels_Payload::store_sender();
		$out   = array();
		foreach ( WC_Frenet_Labels_Payload::SENDER_FIELDS as $key ) {
			$value = sanitize_text_field( (string) ( $input[ 'sender_' . $key ] ?? '' ) );
			if ( 'postcode' === $key ) {
				$value = (string) preg_replace( '/\D/', '', $value );
			} elseif ( 'document' === $key ) {
				// Letters stay: the CNPJ is alphanumeric since July 2026.
				$value = strtoupper( (string) preg_replace( '/[^0-9A-Za-z]/', '', $value ) );
			} elseif ( 'state' === $key ) {
				$value = strtoupper( substr( $value, 0, 2 ) );
			} elseif ( 'email' === $key ) {
				$value = sanitize_email( $value );
			}
			$out[ 'sender_' . $key ] = trim( (string) $store[ $key ] ) === $value ? '' : $value;
		}
		return $out;
	}

	/**
	 * Sender values set by the merchant, keyed like WC_Frenet_Labels_Payload::SENDER_FIELDS ('' = the store's).
	 *
	 * @return array<string, string>
	 */
	public static function sender_overrides() {
		$out = array();
		foreach ( WC_Frenet_Labels_Payload::SENDER_FIELDS as $key ) {
			$out[ $key ] = self::get( 'sender_' . $key );
		}
		return $out;
	}

	/**
	 * Store (client) token: the one set here, otherwise the one of the Frenet shipping method.
	 *
	 * @return string
	 */
	public static function store_token() {
		$own = self::get( 'token' );
		if ( '' !== $own ) {
			return $own;
		}
		$opts = self::shipping_options();
		return trim( (string) ( $opts['token'] ?? '' ) );
	}

	/**
	 * Partner token sent to the WhiteLabel API: the store's own one, otherwise Frenet's.
	 *
	 * @return string
	 */
	public static function partner_token() {
		$own = self::get( 'partner_token' );
		return '' !== $own ? $own : self::PARTNER;
	}

	/**
	 * WhiteLabel API address: the FRENET_LABELS_API_URL constant of wp-config.php when defined, otherwise the saved
	 * one when it is still a Frenet address, otherwise the default.
	 *
	 * @return string
	 */
	public static function api_url() {
		if ( self::api_url_locked() ) {
			return untrailingslashit( esc_url_raw( trim( FRENET_LABELS_API_URL ) ) );
		}
		return self::clean_api_url( self::get( 'api_url' ) );
	}

	/**
	 * Whether the API address is set in wp-config.php (FRENET_LABELS_API_URL) instead of the settings screen.
	 *
	 * @return bool
	 */
	public static function api_url_locked() {
		return defined( 'FRENET_LABELS_API_URL' ) && is_string( FRENET_LABELS_API_URL ) && '' !== trim( FRENET_LABELS_API_URL );
	}

	/**
	 * API address typed on the settings screen: only https on frenet.com.br or one of its subdomains, because the
	 * store and partner tokens are sent to it; anything else falls back to the default.
	 *
	 * @param mixed $url Typed address.
	 * @return string
	 */
	public static function clean_api_url( $url ) {
		$url   = esc_url_raw( trim( (string) $url ), array( 'https' ) );
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || 'https' !== strtolower( $parts['scheme'] ?? '' ) || array_intersect_key( $parts, array_flip( array( 'user', 'pass', 'query', 'fragment' ) ) ) ) {
			return self::DEFAULT_URL;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( 'frenet.com.br' !== $host && '.frenet.com.br' !== substr( $host, -14 ) ) {
			return self::DEFAULT_URL;
		}
		return untrailingslashit( $url );
	}

	/**
	 * Key of the deposit NotificationUrl: the route answers only to the address the store gave Frenet.
	 *
	 * @return string
	 */
	public static function deposit_key() {
		return substr( wp_hash( 'frenet_deposit' ), 0, 16 );
	}

	/**
	 * Origin CEP of the Frenet shipping method, else the store postcode.
	 *
	 * @return string
	 */
	public static function origin_cep() {
		$opts = self::shipping_options();
		$cep  = (string) ( $opts['zip_origin'] ?? '' );
		if ( '' === preg_replace( '/\D/', '', $cep ) ) {
			$cep = (string) get_option( 'woocommerce_store_postcode' );
		}
		return (string) preg_replace( '/\D/', '', $cep );
	}

	/**
	 * Options of the first enabled Frenet shipping method (through the plugin's own helper).
	 *
	 * @return array<string, mixed>
	 */
	public static function shipping_options() {
		if ( ! class_exists( 'WC_Frenet_Helper' ) ) {
			return array();
		}
		$helper = new WC_Frenet_Helper();
		$opts   = $helper->get_options(); // The option may be missing (false) on a store without a Frenet zone.
		return $opts ? (array) $opts : array();
	}

	/**
	 * Labels can be used: switched on and store token present.
	 *
	 * @return bool
	 */
	public static function ready() {
		return self::on( 'enabled' ) && '' !== self::store_token();
	}

	/**
	 * How far the account goes: "labels" (both tokens: everything), "basic" (store token only: quotes, simulator,
	 * tracking, address by CEP and the wallet balance) or "none" (no token yet).
	 *
	 * @return string
	 */
	public static function mode() {
		if ( self::ready() ) {
			return 'labels';
		}
		return '' !== self::store_token() ? 'basic' : 'none';
	}

	/**
	 * Whether customers see Frenet carriers at checkout: the Frenet shipping method is enabled in some zone.
	 * When it is not, they pay another method (flat rate, free shipping) and the store decides the carrier.
	 *
	 * @return bool
	 */
	public static function quotes_at_checkout() {
		if ( ! class_exists( 'WC_Frenet_Helper' ) ) {
			return false;
		}
		return (bool) ( new WC_Frenet_Helper() )->get_instance_ids();
	}
}
