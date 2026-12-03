<?php
/**
 * CPF/CNPJ, number and neighborhood at checkout when no other plugin asks for them.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds the Brazilian fields Frenet needs on the label to the classic checkout, the checkout block and My Account,
 * only those that no other plugin already adds and no setting maps elsewhere. The classic fields use the keys of
 * Brazilian Market ("billing_cpf", "billing_number", "billing_neighborhood") and the block fields are mirrored to
 * them, so payment plugins that read those keys get the same data.
 */
class WC_Frenet_Checkout_Fields {

	const ROLES = array( 'document', 'number', 'neighborhood' );

	/**
	 * Roles added to the classic checkout in this request.
	 *
	 * @var array<string, bool>
	 */
	private static $added = array();

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'billing' ), 100, 2 );
		add_filter( 'woocommerce_shipping_fields', array( __CLASS__, 'shipping' ), 100, 2 );
		add_filter( 'woocommerce_get_script_data', array( __CLASS__, 'script_data' ), 10, 2 );
		add_filter( 'woocommerce_address_to_edit', array( __CLASS__, 'account_address' ), 20, 2 );
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'drop_covered' ), 100000 );
		add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'drop_covered_billing' ), 100000 );
		add_filter( 'woocommerce_shipping_fields', array( __CLASS__, 'drop_covered_shipping' ), 100000 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'mirror_classic' ) );
		add_action( 'woocommerce_checkout_order_processed', array( 'WC_Frenet_Field_Map', 'remember_classic_fields' ) );
		add_action( 'woocommerce_init', array( __CLASS__, 'register_blocks' ), 100 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'mirror' ) );
	}

	/**
	 * Whether Frenet may add fields: switched on, labels in use and Infixs Checkout Fields not active.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$on = 'no' !== WC_Frenet_Labels_Settings::get( 'checkout_fields' ) && WC_Frenet_Labels_Settings::ready() && ! self::other_plugin();
		/**
		 * Whether Frenet adds the CPF/CNPJ, number and neighborhood fields that the checkout lacks.
		 *
		 * @since 3.1.0
		 * @param bool $on True when switched on, labels are in use and Infixs Checkout Fields is not active.
		 */
		return (bool) apply_filters( 'wc_frenet_checkout_fields', $on );
	}

	/**
	 * Whether Infixs Checkout Fields is active: it adds these fields to both checkouts by its own means. Brazilian
	 * Market is not counted here: its classic fields are found like any other, and it adds none to the checkout block.
	 *
	 * @return bool
	 */
	public static function other_plugin() {
		return defined( 'INFIXS_CHECKOUT_FIELDS_PLUGIN_NAME' );
	}

	/**
	 * Roles a plugin asks for in the checkout block through its own scripts, which the block's field registry does not
	 * list: Campos Checkout Brasileiro (Link Nacional), as its settings switch each field on.
	 *
	 * @return array<int, string>
	 */
	public static function script_roles() {
		if ( ! defined( 'WC_BETTER_SHIPPING_CALCULATOR_FOR_BRAZIL_VERSION' ) ) {
			return array();
		}
		$roles = array();
		if ( 'none' !== get_option( 'woo_better_calc_person_type_select', 'none' ) ) {
			$roles[] = 'document';
		}
		if ( 'yes' === get_option( 'woo_better_calc_number_required', 'no' ) ) {
			$roles[] = 'number';
			if ( 'yes' === get_option( 'woo_better_calc_enable_neighborhood_field', 'no' ) ) {
				$roles[] = 'neighborhood';
			}
		}
		return $roles;
	}

	/**
	 * Roles Frenet is adding to the checkout the store uses now (classic checkout or checkout block).
	 *
	 * @return array<int, string>
	 */
	public static function active() {
		return array_values( array_intersect( self::ROLES, WC_Frenet_Field_Map::checkout_uses_blocks() ? self::active_block() : self::active_classic() ) );
	}

	/**
	 * Roles Frenet is adding to the classic checkout.
	 *
	 * @return array<int, string>
	 */
	private static function active_classic() {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->checkout() ) {
			return array();
		}
		WC()->checkout()->get_checkout_fields();
		return array_keys( array_filter( self::$added ) );
	}

	/**
	 * Roles Frenet is adding to the checkout block.
	 *
	 * @return array<int, string>
	 */
	private static function active_block() {
		$ids = array(
			'frenet/cpf'          => 'document',
			'frenet/number'       => 'number',
			'frenet/neighborhood' => 'neighborhood',
		);
		return self::enabled() ? array_values( array_intersect_key( $ids, WC_Frenet_Field_Map::registered_block_fields() ) ) : array();
	}

	/**
	 * Sources of the fields Frenet is adding now (a classic key counts only when Frenet, not another plugin, adds it).
	 *
	 * @return array<int, string>
	 */
	public static function own_sources() {
		$classic = array(
			'document'     => 'meta:_billing_cpf',
			'number'       => 'meta:_{group}_number',
			'neighborhood' => 'meta:_{group}_neighborhood',
		);
		$block   = array(
			'document'     => 'meta:_wc_other/frenet/cpf',
			'number'       => 'meta:_wc_{group}/frenet/number',
			'neighborhood' => 'meta:_wc_{group}/frenet/neighborhood',
		);
		return array_merge(
			array_values( array_intersect_key( $classic, array_flip( self::active_classic() ) ) ),
			array_values( array_intersect_key( $block, array_flip( self::active_block() ) ) )
		);
	}

	/**
	 * Name of a field Frenet adds.
	 *
	 * @param string $role document, number or neighborhood.
	 * @return string
	 */
	public static function name( $role ) {
		return (string) ( self::classic_field( $role )['label'] ?? $role );
	}

	/**
	 * Roles that a list of fields already covers, by key and label. Pure.
	 *
	 * @param array<string, string> $fields Key => label.
	 * @return array<int, string>
	 */
	public static function covered( array $fields ) {
		$out = array();
		foreach ( $fields as $key => $label ) {
			$role = WC_Frenet_Field_Map::guess_role( (string) $key, (string) $label );
			if ( 'document_company' === $role ) {
				$role = 'document';
			}
			if ( '' !== $role ) {
				$out[ $role ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Roles Frenet must add to a checkout, given the roles its fields already cover. A role mapped in Frenet > Settings
	 * counts as covered only while the mapped field is on that checkout: a mapping left behind by a plugin that was
	 * removed (or that belongs to the other checkout) does not stop Frenet from asking for the data.
	 *
	 * @param array<int, string> $covered Roles already covered.
	 * @param array<int, string> $roles   Roles that apply to the form.
	 * @param array<int, string> $present Sources of the fields on that checkout now.
	 * @return array<int, string>
	 */
	public static function missing( array $covered, array $roles, array $present = array() ) {
		if ( ! self::enabled() ) {
			return array();
		}
		$present[] = 'core:address_2';
		$out       = array();
		foreach ( $roles as $role ) {
			$mapped = WC_Frenet_Field_Map::mapped( $role );
			$maps   = '' !== $mapped && ! WC_Frenet_Field_Map::is_own( $mapped ) && in_array( $mapped, $present, true );
			if ( ! in_array( $role, $covered, true ) && ! $maps ) {
				$out[] = $role;
			}
		}
		return $out;
	}

	/**
	 * Sources a set of checkout fields stands for. Pure.
	 *
	 * @param array<int, string> $keys  Field keys ("billing_numero") or block field ids ("br/numero").
	 * @param string             $type  classic or block.
	 * @param string             $group billing or shipping (classic fields).
	 * @return array<int, string>
	 */
	public static function present( array $keys, $type, $group = 'billing' ) {
		$out = array();
		foreach ( $keys as $key ) {
			$key = (string) $key;
			if ( 'block' === $type ) {
				$out[] = "meta:_wc_{group}/{$key}";
				$out[] = "meta:_wc_other/{$key}";
			} elseif ( 0 === strpos( $key, $group . '_' ) ) {
				$out[] = "meta:_{$key}";
				$out[] = 'meta:_{group}_' . substr( $key, strlen( $group ) + 1 );
			}
		}
		return $out;
	}

	/**
	 * Billing fields of the classic checkout and My Account.
	 *
	 * @param array<string, array<string, mixed>> $fields  Fields.
	 * @param string                              $country Country of the address.
	 * @return array<string, array<string, mixed>>
	 */
	public static function billing( $fields, $country = '' ) {
		return self::add_classic( (array) $fields, 'billing', self::ROLES, (string) $country );
	}

	/**
	 * Shipping fields of the classic checkout and My Account.
	 *
	 * @param array<string, array<string, mixed>> $fields  Fields.
	 * @param string                              $country Country of the address.
	 * @return array<string, array<string, mixed>>
	 */
	public static function shipping( $fields, $country = '' ) {
		return self::add_classic( (array) $fields, 'shipping', array( 'number', 'neighborhood' ), (string) $country );
	}

	/**
	 * Whether an address country takes the Brazilian fields: Brazil, or not chosen yet. Pure.
	 *
	 * @param string $country Country code.
	 * @return bool
	 */
	public static function brazilian( $country ) {
		return in_array( (string) $country, array( '', 'BR' ), true );
	}

	/**
	 * Classic checkout and My Account: shows the fields Frenet adds only while Brazil is the chosen country, through the
	 * country settings WooCommerce hands to its address script. Only that script reads them, so neither the Store API
	 * nor the plugins that rewrite the country settings are affected.
	 *
	 * @param array<string, mixed> $params Script data.
	 * @param string               $handle Script handle.
	 * @return array<string, mixed>
	 */
	public static function script_data( $params, $handle ) {
		if ( 'wc-address-i18n' !== $handle || ! is_array( $params ) || ! self::enabled() ) {
			return $params;
		}
		$locale    = json_decode( (string) ( $params['locale'] ?? '' ), true );
		$selectors = json_decode( (string) ( $params['locale_fields'] ?? '' ), true );
		if ( ! is_array( $locale ) || ! is_array( $selectors ) ) {
			return $params;
		}
		$locale['default'] = array_merge( (array) ( $locale['default'] ?? array() ), self::locale_fields( false ) );
		$locale['BR']      = array_merge( (array) ( $locale['BR'] ?? array() ), self::locale_fields( true ) );
		foreach ( self::ROLES as $role ) {
			$selectors[ "frenet_{$role}" ] = ".frenet-{$role}";
		}
		$params['locale']        = wp_json_encode( $locale, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
		$params['locale_fields'] = wp_json_encode( $selectors, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES );
		return $params;
	}

	/**
	 * My Account with the checkout block: keeps the block's number and neighborhood in the address form whatever the
	 * saved country, so the address script shows them while Brazil is chosen, as in the classic forms. WooCommerce leaves
	 * out the ones hidden for the saved country and does not bring them back when the customer picks Brazil.
	 *
	 * @param array<string, array<string, mixed>> $address      Address fields.
	 * @param string                              $address_type billing or shipping.
	 * @return array<string, array<string, mixed>>
	 */
	public static function account_address( $address, $address_type ) {
		if ( ! is_array( $address ) || ! self::rules_supported() ) {
			return $address;
		}
		$registered = WC_Frenet_Field_Map::registered_block_fields();
		foreach ( array( 'number', 'neighborhood' ) as $role ) {
			$id  = "frenet/{$role}";
			$key = "_wc_{$address_type}/{$id}";
			if ( ! isset( $registered[ $id ] ) ) {
				continue;
			}
			if ( ! isset( $address[ $key ] ) ) {
				$address[ $key ] = array(
					'id'       => $id,
					'type'     => 'text',
					'label'    => (string) ( $registered[ $id ]['label'] ?? '' ),
					'required' => false,
					'value'    => (string) get_user_meta( get_current_user_id(), $key, true ),
				);
			}
			$address[ $key ]['class'] = array_merge( (array) ( $address[ $key ]['class'] ?? array() ), array( "frenet-{$role}" ) );
		}
		return $address;
	}

	/**
	 * Whether WooCommerce reads rules for when a checkout block field is required or hidden (9.9 or later).
	 *
	 * @return bool
	 */
	public static function rules_supported() {
		return function_exists( 'WC' ) && version_compare( WC()->version, '9.9.0', '>=' );
	}

	/**
	 * Locale settings of the fields Frenet adds.
	 *
	 * @param bool $brazil Settings for Brazil, or for the other countries.
	 * @return array<string, array<string, bool>>
	 */
	private static function locale_fields( $brazil ) {
		$out = array();
		foreach ( self::ROLES as $role ) {
			$out[ "frenet_{$role}" ] = array(
				'required' => $brazil && self::classic_field( $role )['required'],
				'hidden'   => ! $brazil,
			);
		}
		return $out;
	}

	/**
	 * Adds the missing fields to a classic address form. With the checkout block, My Account already shows the
	 * block's fields, so the classic ones are left out there.
	 *
	 * @param array<string, array<string, mixed>> $fields  Fields.
	 * @param string                              $group   billing or shipping.
	 * @param array<int, string>                  $roles   Roles that apply to the form.
	 * @param string                              $country Country of the address.
	 * @return array<string, array<string, mixed>>
	 */
	private static function add_classic( array $fields, $group, array $roles, $country = '' ) {
		if ( function_exists( 'is_account_page' ) && is_account_page() && WC_Frenet_Field_Map::checkout_uses_blocks() ) {
			return $fields;
		}
		$labels = array();
		foreach ( $fields as $key => $field ) {
			if ( ! in_array( substr( (string) $key, strlen( $group ) + 1 ), WC_Frenet_Field_Map::CORE, true ) ) {
				$labels[ (string) $key ] = (string) ( $field['label'] ?? '' );
			}
		}
		$own = array(
			"{$group}_cpf"          => 'document',
			"{$group}_number"       => 'number',
			"{$group}_neighborhood" => 'neighborhood',
		);
		foreach ( self::missing( self::covered( $labels ), $roles, self::present( array_keys( $labels ), 'classic', $group ) ) as $role ) {
			$field             = self::classic_field( $role ) + array( 'frenet' => $role );
			$field['class'][]  = "frenet-{$role}";
			$field['required'] = $field['required'] && self::brazilian( $country );
			$fields[ array_search( $role, $own, true ) ] = $field;
			if ( 'billing' === $group ) {
				self::$added[ $role ] = true;
			}
		}
		return $fields;
	}

	/**
	 * Takes back the classic fields Frenet added when a plugin that adds its own fields later in the checkout (such
	 * as Checkout Manager, at priority 999) asks for the same data, so the customer is not asked twice. In the admin,
	 * where such plugins register nothing, the fields of the last storefront checkout count.
	 *
	 * @param array<string, array<string, array<string, mixed>>> $fields Checkout fields by group.
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function drop_covered( $fields ) {
		$fields = (array) $fields;
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			$fields[ $group ] = self::drop_covered_group( (array) ( $fields[ $group ] ?? array() ), $group );
		}
		return $fields;
	}

	/**
	 * Same as drop_covered() for the billing form alone (My Account, where plugins add theirs to this filter).
	 *
	 * @param array<string, array<string, mixed>> $fields Billing fields.
	 * @return array<string, array<string, mixed>>
	 */
	public static function drop_covered_billing( $fields ) {
		return self::drop_covered_group( (array) $fields, 'billing' );
	}

	/**
	 * Same as drop_covered() for the shipping form alone.
	 *
	 * @param array<string, array<string, mixed>> $fields Shipping fields.
	 * @return array<string, array<string, mixed>>
	 */
	public static function drop_covered_shipping( $fields ) {
		return self::drop_covered_group( (array) $fields, 'shipping' );
	}

	/**
	 * Fields of one form without the ones Frenet added for data another field there already asks for.
	 *
	 * @param array<string, array<string, mixed>> $fields Fields.
	 * @param string                              $group  billing or shipping.
	 * @return array<string, array<string, mixed>>
	 */
	private static function drop_covered_group( array $fields, $group ) {
		$labels = array();
		foreach ( $fields as $key => $field ) {
			if ( empty( $field['frenet'] ) && ! in_array( substr( (string) $key, strlen( $group ) + 1 ), WC_Frenet_Field_Map::CORE, true ) ) {
				$labels[ (string) $key ] = (string) ( $field['label'] ?? '' );
			}
		}
		if ( is_admin() ) {
			foreach ( WC_Frenet_Field_Map::remembered_classic_fields() as $source => $label ) {
				if ( false !== strpos( $source, "_{$group}_" ) || false !== strpos( $source, '{group}' ) ) {
					$labels[ $source ] = $label;
				}
			}
		}
		$covered = self::covered( $labels );
		foreach ( $fields as $key => $field ) {
			if ( ! empty( $field['frenet'] ) && in_array( $field['frenet'], $covered, true ) ) {
				unset( $fields[ $key ] );
				if ( 'billing' === $group ) {
					unset( self::$added[ $field['frenet'] ] );
				}
			}
		}
		return $fields;
	}

	/**
	 * Whether Frenet added a role to the classic billing form in this request.
	 *
	 * @param string $role Role.
	 * @return bool
	 */
	private static function was_added( $role ) {
		return ! empty( self::$added[ $role ] );
	}

	/**
	 * Classic checkout field of a role.
	 *
	 * @param string $role document, number or neighborhood.
	 * @return array<string, mixed>
	 */
	private static function classic_field( $role ) {
		$fields = array(
			'document'     => array(
				'label'             => __( 'CPF or CNPJ', 'woo-shipping-gateway' ),
				'required'          => true,
				'class'             => array( 'form-row-wide' ),
				'priority'          => 25,
				'autocomplete'      => 'off',
				'custom_attributes' => array( 'maxlength' => '18' ),
			),
			'number'       => array(
				'label'       => __( 'Number', 'woo-shipping-gateway' ),
				'placeholder' => __( 'S/N if there is none', 'woo-shipping-gateway' ),
				'required'    => true,
				'class'       => array( 'form-row-first' ),
				'priority'    => 55,
			),
			'neighborhood' => array(
				'label'    => __( 'Neighborhood', 'woo-shipping-gateway' ),
				'required' => false,
				'class'    => array( 'form-row-last' ),
				'priority' => 56,
			),
		);
		return $fields[ $role ];
	}

	/**
	 * Classic checkout: refuses a CPF or CNPJ with wrong check digits.
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param WP_Error             $errors Errors.
	 * @return void
	 */
	public static function validate_classic( $data, $errors ) {
		$document = trim( (string) ( $data['billing_cpf'] ?? '' ) );
		if ( self::was_added( 'document' ) && '' !== $document && ! WC_Frenet_Br_Document::is_valid( $document ) ) {
			$errors->add( 'validation', self::invalid_document() );
		}
	}

	/**
	 * Checkout block: adds the missing fields (after the other plugins, which register theirs on woocommerce_init), only
	 * while the store uses the checkout block, since My Account shows these fields too.
	 *
	 * @return void
	 */
	public static function register_blocks() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! WC_Frenet_Field_Map::checkout_uses_blocks() ) {
			return;
		}
		$labels = array();
		foreach ( WC_Frenet_Field_Map::registered_block_fields() as $id => $field ) {
			$labels[ (string) $id ] = (string) ( $field['label'] ?? '' );
		}
		$fields = array(
			'document'     => array(
				'id'                => 'frenet/cpf',
				'label'             => __( 'CPF or CNPJ', 'woo-shipping-gateway' ),
				'location'          => 'contact',
				'attributes'        => array(
					'autocomplete' => 'off',
					'maxLength'    => 18,
				),
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'validate_callback' => array( __CLASS__, 'validate_block' ),
			),
			'number'       => array(
				'id'                => 'frenet/number',
				'label'             => __( 'Number', 'woo-shipping-gateway' ),
				'location'          => 'address',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			),
			'neighborhood' => array(
				'id'                => 'frenet/neighborhood',
				'label'             => __( 'Neighborhood', 'woo-shipping-gateway' ),
				'location'          => 'address',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
			),
		);
		foreach ( self::missing( array_merge( self::covered( $labels ), self::script_roles() ), self::ROLES, self::present( array_keys( $labels ), 'block' ) ) as $role ) {
			woocommerce_register_additional_checkout_field( $fields[ $role ] + self::block_rules( 'neighborhood' !== $role, 'contact' === $fields[ $role ]['location'] ? 'billing_address' : 'address' ) );
		}
	}

	/**
	 * Checkout block: required for a Brazilian address and hidden for the others, where WooCommerce reads such rules
	 * (9.9 or later); before that, required everywhere. Without an address to read, the field stays shown and required.
	 *
	 * @param bool   $required Whether a Brazilian address needs the field.
	 * @param string $address  Address the country comes from: "address" (the form the field is in) or "billing_address".
	 * @return array<string, mixed>
	 */
	public static function block_rules( $required, $address ) {
		if ( ! self::rules_supported() ) {
			return array( 'required' => $required );
		}
		$country = static function ( array $rule, $strict ) use ( $address ) {
			$keys = static function ( $key ) use ( $strict ) {
				return $strict ? array( 'required' => array( $key ) ) : array();
			};
			return array( 'type' => 'object' ) + $keys( 'customer' ) + array(
				'properties' => array(
					'customer' => array( 'type' => 'object' ) + $keys( $address ) + array(
						'properties' => array(
							$address => array( 'type' => 'object' ) + $keys( 'country' ) + array(
								'properties' => array( 'country' => $rule ),
							),
						),
					),
				),
			);
		};
		return array(
			'required' => $required ? $country( array( 'const' => 'BR' ), false ) : false,
			'hidden'   => $country( array( 'not' => array( 'enum' => array( '', 'BR' ) ) ), true ),
		);
	}

	/**
	 * Checkout block: trims a typed value.
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function sanitize( $value ) {
		return trim( sanitize_text_field( (string) $value ) );
	}

	/**
	 * Checkout block: refuses a CPF or CNPJ with wrong check digits.
	 *
	 * @param mixed $value Value.
	 * @return true|WP_Error
	 */
	public static function validate_block( $value ) {
		$value = trim( (string) $value );
		if ( '' === $value || WC_Frenet_Br_Document::is_valid( $value ) ) {
			return true;
		}
		return new WP_Error( 'frenet_invalid_document', self::invalid_document() );
	}

	/**
	 * Message of an invalid CPF or CNPJ.
	 *
	 * @return string
	 */
	private static function invalid_document() {
		return __( 'Enter a valid CPF or CNPJ.', 'woo-shipping-gateway' );
	}

	/**
	 * Classic checkout: mirrors the fields Frenet added once the order is created.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public static function mirror_classic( $order_id ) {
		if ( self::was_added( 'document' ) ) {
			self::mirror( wc_get_order( $order_id ) );
		}
	}

	/**
	 * Copies the fields Frenet added to the keys Brazilian Market uses, without overwriting a filled one: a CNPJ goes
	 * to "_billing_cnpj" with the person type 2, a CPF stays in "_billing_cpf" with the person type 1. Only Brazilian
	 * addresses are copied.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	public static function mirror( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$changed = false;
		$set     = static function ( $key, $value ) use ( $order, &$changed ) {
			if ( '' !== $value && '' === trim( (string) $order->get_meta( $key ) ) ) {
				$order->update_meta_data( $key, $value );
				$changed = true;
			}
		};
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			if ( self::brazilian( (string) $order->{"get_{$group}_country"}() ) ) {
				$set( "_{$group}_number", trim( (string) $order->get_meta( "_wc_{$group}/frenet/number" ) ) );
				$set( "_{$group}_neighborhood", trim( (string) $order->get_meta( "_wc_{$group}/frenet/neighborhood" ) ) );
			}
		}
		$block    = trim( (string) $order->get_meta( '_wc_other/frenet/cpf' ) );
		$document = '' !== $block ? $block : trim( (string) $order->get_meta( '_billing_cpf' ) );
		$document = self::brazilian( $order->get_billing_country() ) ? $document : '';
		if ( '' !== $document && '' === trim( (string) $order->get_meta( '_billing_persontype' ) ) ) {
			$company = WC_Frenet_Br_Document::is_company( $document );
			if ( $company && $document === trim( (string) $order->get_meta( '_billing_cpf' ) ) ) {
				$order->delete_meta_data( '_billing_cpf' );
			}
			$set( $company ? '_billing_cnpj' : '_billing_cpf', $document );
			$set( '_billing_persontype', $company ? '2' : '1' );
		}
		if ( $changed ) {
			$order->save();
		}
	}
}
