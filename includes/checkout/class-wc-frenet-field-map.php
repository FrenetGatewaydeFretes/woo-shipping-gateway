<?php
/**
 * Where the Brazilian address fields of an order come from.
 *
 * @package woo-shipping-gateway
 */

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;

defined( 'ABSPATH' ) || exit;

/**
 * CPF/CNPJ, house number, neighborhood and complement are not WooCommerce fields: each Brazilian checkout plugin
 * stores them under its own name. The merchant maps them in Frenet > Settings (a source per role), the shipment
 * screen can override them per order, and without either the known names are tried. A CPF or CNPJ only counts when
 * its check digits are valid; without one under the known names, any checkout field named like a document is tried.
 *
 * A source is "core:address_2" or "meta:<order meta key>", where "{group}" in the key stands for billing or shipping.
 */
class WC_Frenet_Field_Map {

	const ROLES     = array( 'document', 'document_company', 'number', 'neighborhood', 'complement' );
	const DOCUMENTS = array( 'document', 'document_company' );
	const OVERRIDE  = '_frenet_to_';
	const SEEN      = 'woocommerce_frenet_checkout_fields_seen';
	const CORE      = array( 'first_name', 'last_name', 'company', 'country', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone', 'email' );

	/**
	 * Words of a field name that say its document is someone else's: the seller, the card holder, the sender.
	 */
	const OTHER_PEOPLE = array( 'vendor', 'vendedor', 'seller', 'lojista', 'holder', 'cartao', 'card', 'remetente', 'sender', 'emitente', 'afiliado', 'affiliate', 'indicador', 'representante', 'motorista', 'entregador', 'driver', 'courier', 'transportadora', 'carrier' );

	/**
	 * Words of a field name that say its number is not the house number.
	 */
	const NOT_HOUSE_NUMBER = array( 'phone', 'telefone', 'fone', 'celular', 'cellphone', 'mobile', 'whatsapp', 'contato', 'card', 'cartao', 'pedido', 'order', 'nf', 'nfe', 'nota', 'fiscal', 'cupom', 'coupon', 'serie', 'protocolo', 'matricula', 'registro', 'pis', 'nis', 'cns', 'sus', 'cpf', 'cnpj', 'documento', 'document', 'invoice', 'fatura', 'tracking', 'rastreio', 'rastreamento', 'transaction', 'transacao', 'parcelas', 'installments', 'sequential', 'sku' );

	/**
	 * Field names tried, in this order, when a role is not mapped.
	 */
	const NAMES = array(
		'document'         => array( 'cpf', 'cpf_cnpj', 'cpfcnpj', 'taxvat', 'document', 'documento', 'doc_number' ),
		'document_company' => array( 'cnpj' ),
		'number'           => array( 'number', 'numero', 'address_number', 'street_number' ),
		'neighborhood'     => array( 'neighborhood', 'bairro', 'district' ),
		'complement'       => array( 'complement', 'complemento' ),
	);

	/**
	 * Sources of the fields Frenet adds to the checkout.
	 */
	const OWN = array(
		'meta:_billing_cpf',
		'meta:_{group}_number',
		'meta:_{group}_neighborhood',
		'meta:_wc_other/frenet/cpf',
		'meta:_wc_{group}/frenet/number',
		'meta:_wc_{group}/frenet/neighborhood',
	);

	/**
	 * Name of each role on the settings and shipment screens.
	 *
	 * @return array<string, string>
	 */
	public static function labels() {
		return array(
			'document'         => __( 'CPF or CPF/CNPJ', 'woo-shipping-gateway' ),
			'document_company' => __( 'CNPJ (separate field)', 'woo-shipping-gateway' ),
			'number'           => __( 'Number', 'woo-shipping-gateway' ),
			'neighborhood'     => __( 'Neighborhood', 'woo-shipping-gateway' ),
			'complement'       => __( 'Complement', 'woo-shipping-gateway' ),
		);
	}

	/**
	 * Role a checkout field most likely plays, from its key and label, or ''. Pure.
	 *
	 * @param string $key   Field key ("billing_cpf_cnpj", "br/numero").
	 * @param string $label Field label.
	 * @return string
	 */
	public static function guess_role( $key, $label ) {
		$text  = strtolower( remove_accents( $key . ' ' . wp_strip_all_tags( (string) $label ) ) );
		$words = array_filter( (array) preg_split( '/[^a-z0-9]+/', $text ) );
		$has   = static function ( array $list ) use ( $words ) {
			return (bool) array_intersect( $list, $words );
		};
		$brazilian      = $has( array( 'cpf', 'cnpj', 'cpfcnpj' ) );
		$other_document = $has( self::OTHER_PEOPLE ) || ( ! $brazilian && $has( array( 'rg', 'cnh', 'ie', 'inscricao', 'passaporte', 'passport', 'rne', 'estrangeiro', 'foreign', 'titulo' ) ) );
		if ( $has( array( 'cnpj' ) ) && ! $has( array( 'cpf', 'cpfcnpj', 'taxvat' ) ) && ! $other_document ) {
			return 'document_company';
		}
		if ( $has( array( 'cpf', 'cpfcnpj', 'taxvat', 'vat', 'document', 'documento', 'doc' ) ) && ! $other_document ) {
			return 'document';
		}
		if ( $brazilian ) {
			return '';
		}
		if ( $has( array( 'bairro', 'neighborhood', 'neighbourhood', 'district' ) ) ) {
			return 'neighborhood';
		}
		if ( $has( array( 'complemento', 'complement' ) ) || ( $has( array( 'numero', 'number', 'nro', 'num' ) ) && $has( array( 'apartamento', 'apto', 'ap', 'apt', 'bloco', 'sala', 'andar', 'unidade', 'conjunto' ) ) ) ) {
			return 'complement';
		}
		if ( $has( array( 'numero', 'number', 'nro', 'num' ) ) && ! $has( self::NOT_HOUSE_NUMBER ) && ! $other_document ) {
			return 'number';
		}
		return '';
	}

	/**
	 * Whether a source is one of the fields Frenet adds to the checkout.
	 *
	 * @param string $source Source.
	 * @return bool
	 */
	public static function is_own( $source ) {
		return in_array( (string) $source, self::OWN, true );
	}

	/**
	 * Source mapped to a role in Frenet > Settings ('' = automatic).
	 *
	 * @param string $role Role.
	 * @return string
	 */
	public static function mapped( $role ) {
		return self::valid_source( WC_Frenet_Labels_Settings::get( 'map_' . $role ) );
	}

	/**
	 * The source when it is well formed, else ''. Pure.
	 *
	 * @param string $source Source.
	 * @return string
	 */
	public static function valid_source( $source ) {
		$source = trim( (string) $source );
		return 'core:address_2' === $source || preg_match( '#^meta:_[A-Za-z0-9_\-/{}]+$#', $source ) ? $source : '';
	}

	/**
	 * Value of a source on an order: the first group that has it.
	 *
	 * @param WC_Order           $order  Order.
	 * @param string             $source Source.
	 * @param array<int, string> $groups billing, shipping and/or other, in order of preference.
	 * @param string             $role   Role the value must suit ('' = any non-empty value).
	 * @return string
	 */
	public static function value( WC_Order $order, $source, array $groups, $role = '' ) {
		$source = self::valid_source( $source );
		if ( 'core:address_2' === $source ) {
			foreach ( array_intersect( $groups, array( 'shipping', 'billing' ) ) as $group ) {
				$value = trim( (string) call_user_func( array( $order, "get_{$group}_address_2" ) ) );
				if ( self::accepts( $role, $value ) ) {
					return $value;
				}
			}
			return '';
		}
		if ( '' === $source ) {
			return '';
		}
		$key = substr( $source, 5 );
		if ( false === strpos( $key, '{group}' ) ) {
			$value = trim( (string) $order->get_meta( $key ) );
			return self::accepts( $role, $value ) ? $value : '';
		}
		foreach ( array_intersect( $groups, array( 'shipping', 'billing' ) ) as $group ) {
			$value = trim( (string) $order->get_meta( str_replace( '{group}', $group, $key ) ) );
			if ( self::accepts( $role, $value ) ) {
				return $value;
			}
		}
		return '';
	}

	/**
	 * Whether a value can fill a role: not empty; for a document, a valid CPF or CNPJ; for a house number, a number,
	 * S/N or a complement, never a phone, CEP or document (8 digits or more); for a neighborhood, words; for a
	 * complement, no document or phone. Pure.
	 *
	 * @param string $role  Role ('' = any).
	 * @param string $value Value.
	 * @return bool
	 */
	public static function accepts( $role, $value ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return false;
		}
		if ( in_array( $role, self::DOCUMENTS, true ) ) {
			return '' !== WC_Frenet_Br_Document::normalize( $value );
		}
		$long = strlen( (string) preg_replace( '/\D/', '', $value ) ) >= 8;
		if ( 'number' === $role ) {
			return ! $long && ( (bool) preg_match( '/\d/', $value ) || 'S/N' === WC_Frenet_Labels_Payload::house_number( $value )[0] || '' !== WC_Frenet_Labels_Payload::house_number( $value )[1] );
		}
		if ( 'neighborhood' === $role ) {
			return ! $long && (bool) preg_match( '/\p{L}/u', $value );
		}
		return 'complement' !== $role || ! $long;
	}

	/**
	 * Value as it goes on the label: a document as Frenet takes it ("52998224725"), anything else as plain text. Pure.
	 *
	 * @param string $role  Role.
	 * @param string $value Accepted value.
	 * @return string
	 */
	public static function clean( $role, $value ) {
		return in_array( $role, self::DOCUMENTS, true ) ? WC_Frenet_Br_Document::normalize( $value ) : trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $value ) ) );
	}

	/**
	 * Value of a role on an order: the one typed on the shipment screen, else the mapped source, else the checkout
	 * fields recognized by name or label, else the known names, else, for a document, any field named like one.
	 *
	 * @param WC_Order           $order    Order.
	 * @param string             $role     Role.
	 * @param array<int, string> $groups   billing, shipping and/or other, in order of preference.
	 * @param bool               $override Whether the value typed on the shipment screen counts.
	 * @return string
	 */
	public static function resolve( WC_Order $order, $role, array $groups, $override = true ) {
		return self::clean( $role, self::find( $order, $role, $groups, $override ) );
	}

	/**
	 * Raw value of a role on an order, as resolve() describes.
	 *
	 * @param WC_Order           $order    Order.
	 * @param string             $role     Role.
	 * @param array<int, string> $groups   billing, shipping and/or other, in order of preference.
	 * @param bool               $override Whether the value typed on the shipment screen counts.
	 * @return string
	 */
	private static function find( WC_Order $order, $role, array $groups, $override ) {
		if ( $override && 'document_company' !== $role ) {
			$typed = trim( (string) $order->get_meta( self::OVERRIDE . $role ) );
			if ( self::accepts( $role, $typed ) ) {
				return $typed;
			}
		}
		$mapped = self::mapped( $role );
		if ( '' !== $mapped ) {
			$value = self::value( $order, $mapped, $groups, $role );
			if ( '' !== $value ) {
				return $value;
			}
		}
		foreach ( self::detected( $role ) as $source ) {
			$value = self::value( $order, $source, $groups, $role );
			if ( '' !== $value ) {
				return $value;
			}
		}
		$meta   = WC_Frenet_Labels_Payload::meta_map( $order );
		$accept = static function ( $value ) use ( $role ) {
			return self::accepts( $role, $value );
		};
		foreach ( self::NAMES[ $role ] ?? array() as $name ) {
			$value = WC_Frenet_Labels_Payload::br_field( $meta, $name, $groups, $accept );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return self::scan( $meta, $role, $groups );
	}

	/**
	 * First usable value in a field named for the role, whatever plugin wrote it ("_billing_cpf_cliente",
	 * "_billing_rsbcf_number", "_wc_other/<namespace>/doc_comprador", the namespace left out), trying each group in
	 * order. A document is then looked for under any other key named like one ("cpf", "_meta_cpf",
	 * "_rm_pagbank_customer_document"), a number or neighborhood only under "_meta_" keys. Pure.
	 *
	 * @param array<string, string> $meta   Order meta (key => value).
	 * @param string                $role   Role.
	 * @param array<int, string>    $groups billing, shipping and/or other, in order of preference.
	 * @return string
	 */
	public static function scan( array $meta, $role, array $groups ) {
		if ( ! in_array( $role, array( 'document', 'document_company', 'number', 'neighborhood' ), true ) ) {
			return '';
		}
		$document = in_array( $role, self::DOCUMENTS, true );
		foreach ( array_merge( $groups, array( '' ) ) as $group ) {
			foreach ( $meta as $key => $value ) {
				$key = (string) $key;
				if ( 0 === strpos( $key, '_frenet' ) ) {
					continue;
				}
				if ( '' !== $group ) {
					if ( ! preg_match( '#^_?(?:wc_)?' . preg_quote( $group, '#' ) . '[_/](?:.*/)?([^/]+)$#', $key, $m ) ) {
						continue;
					}
					$name = $m[1];
				} elseif ( preg_match( '#^_?(?:wc_)?(?:billing|shipping|other)[_/]#', $key ) || ( ! $document && 0 !== strpos( $key, '_meta_' ) ) ) {
					continue;
				} else {
					$name = (string) preg_replace( '#^.*/#', '', $key );
				}
				if ( self::guess_role( $name, '' ) === $role && self::accepts( $role, $value ) ) {
					return trim( (string) $value );
				}
			}
		}
		return '';
	}

	/**
	 * CPF or CNPJ of the order: the one typed on the shipment screen, else the CPF field and then the CNPJ one (the
	 * CNPJ first when the order says the buyer is a company), else a document written in the company field.
	 *
	 * @param WC_Order $order    Order.
	 * @param bool     $override Whether the value typed on the shipment screen counts.
	 * @return string
	 */
	public static function document( WC_Order $order, $override = true ) {
		if ( $override ) {
			$typed = (string) $order->get_meta( self::OVERRIDE . 'document' );
			if ( self::accepts( 'document', $typed ) ) {
				return self::clean( 'document', $typed );
			}
		}
		$groups = array( 'billing', 'other', 'shipping' );
		$roles  = self::is_company( WC_Frenet_Labels_Payload::meta_map( $order ) ) ? array( 'document_company', 'document' ) : self::DOCUMENTS;
		foreach ( $roles as $role ) {
			$document = self::resolve( $order, $role, $groups, false );
			if ( '' !== $document ) {
				return $document;
			}
		}
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			$document = WC_Frenet_Br_Document::normalize( (string) call_user_func( array( $order, "get_{$group}_company" ) ) );
			if ( '' !== $document ) {
				return $document;
			}
		}
		return self::customer_document( (int) $order->get_customer_id() );
	}

	/**
	 * CPF or CNPJ saved on the customer's account, for payment plugins that keep it there and not on the order
	 * (Mercado Pago's "billing_document"); '' for a guest.
	 *
	 * @param int $customer_id Customer id.
	 * @return string
	 */
	private static function customer_document( $customer_id ) {
		if ( $customer_id <= 0 ) {
			return '';
		}
		$meta = array();
		foreach ( (array) get_user_meta( $customer_id ) as $key => $values ) {
			$value = is_array( $values ) ? reset( $values ) : $values;
			if ( is_scalar( $value ) ) {
				$meta[ (string) $key ] = (string) $value;
			}
		}
		foreach ( self::is_company( $meta ) ? array( 'document_company', 'document' ) : self::DOCUMENTS as $role ) {
			$document = self::scan( $meta, $role, array( 'billing', 'other', 'shipping' ) );
			if ( '' !== $document ) {
				return WC_Frenet_Br_Document::normalize( $document );
			}
		}
		return '';
	}

	/**
	 * Whether the order says the buyer is a company: a person type field ("persontype", "tipo_pessoa") set to 2, PJ,
	 * "jurídica", "company" or "legal". Pure.
	 *
	 * @param array<string, string> $meta Order meta (key => value).
	 * @return bool
	 */
	public static function is_company( array $meta ) {
		foreach ( $meta as $key => $value ) {
			if ( preg_match( '#(?:^|[_/-])(?:person[_-]?type|tipo[_-]?(?:de[_-]?)?pessoa)$#i', (string) $key ) && preg_match( '/^(?:2|pj|.*jur[ií]dica.*|company|legal|empresa|cnpj)$/iu', trim( (string) $value ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Checkout fields a role can be mapped to: the classic checkout fields, the checkout block additional fields and
	 * the address keys found on the latest orders.
	 *
	 * @return array<string, array{label: string, origin: string, guess: string}>
	 */
	public static function sources() {
		$out = array(
			'core:address_2' => array(
				'label'  => __( 'Address line 2 (WooCommerce)', 'woo-shipping-gateway' ),
				'origin' => 'core',
				'guess'  => '',
			),
		);
		foreach ( self::classic_fields() as $source => $label ) {
			$out[ $source ] = array(
				'label'  => $label,
				'origin' => 'classic',
				'guess'  => self::guess_role( self::field_name( $source ), $label ),
			);
		}
		foreach ( self::block_fields() as $source => $label ) {
			$out[ $source ] = array(
				'label'  => $label,
				'origin' => 'block',
				'guess'  => self::guess_role( self::field_name( $source ), $label ),
			);
		}
		foreach ( self::order_keys() as $key ) {
			$source = self::source_of( $key );
			$known  = array( $source, 'meta:' . $key );
			if ( ! array_intersect( $known, array_keys( $out ) ) ) {
				$out[ $source ] = array(
					'label'  => $key,
					'origin' => 'order',
					'guess'  => self::guess_role( self::field_name( $key ), '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Checkout fields of other plugins recognized as a role by their name or label, the checkout the store uses
	 * first, read once per request: an unmapped role still finds a field named "billing_wooccm7" labelled "CPF".
	 *
	 * @param string $role Role.
	 * @return array<int, string> Sources.
	 */
	private static function detected( $role ) {
		static $by_role = null;
		if ( null === $by_role ) {
			$by_role = array();
			$fields  = self::checkout_uses_blocks() ? self::block_fields() + self::classic_fields() : self::classic_fields() + self::block_fields();
			foreach ( array_diff_key( $fields, array_flip( self::OWN ) ) as $source => $label ) {
				$by_role[ self::guess_role( self::field_name( $source ), $label ) ][] = $source;
			}
		}
		return $by_role[ $role ] ?? array();
	}

	/**
	 * Name of the field a source reads, without the prefixes and the plugin namespace ("meta:_wc_other/br/cpf" is
	 * "cpf"), so a namespace never decides the role. Pure.
	 *
	 * @param string $source Source.
	 * @return string
	 */
	public static function field_name( $source ) {
		return (string) preg_replace( '#^(?:meta:)?_?(?:wc_)?(?:\{group\}|billing|shipping|other)?[_/]?(?:.*/)?#', '', (string) $source );
	}

	/**
	 * Field suggested for a role: the first one recognized by its name, looking first at the checkout the store uses
	 * (block or classic), then the other one, then the keys found on the orders.
	 *
	 * @param array<string, array{label: string, origin: string, guess: string}> $sources From sources().
	 * @param string                                                             $role    Role.
	 * @param array<int, string>                                                 $exclude Sources never suggested (the fields Frenet adds).
	 * @return string
	 */
	public static function suggestion( array $sources, $role, array $exclude = array() ) {
		$origins = self::checkout_uses_blocks() ? array( 'block', 'classic', 'order' ) : array( 'classic', 'block', 'order' );
		foreach ( $origins as $origin ) {
			foreach ( $sources as $source => $info ) {
				if ( $origin === $info['origin'] && $role === $info['guess'] && ! in_array( $source, $exclude, true ) ) {
					return $source;
				}
			}
		}
		return '';
	}

	/**
	 * Whether the store's checkout page is the checkout block.
	 *
	 * @return bool
	 */
	public static function checkout_uses_blocks() {
		if ( class_exists( CartCheckoutUtils::class ) && method_exists( CartCheckoutUtils::class, 'is_checkout_block_default' ) ) {
			return (bool) CartCheckoutUtils::is_checkout_block_default();
		}
		return has_block( 'woocommerce/checkout', wc_get_page_id( 'checkout' ) );
	}

	/**
	 * Source of an order meta key: billing and shipping keys become one "{group}" source. Pure.
	 *
	 * @param string $key Meta key ("_billing_numero", "_wc_shipping/br/numero", "_wc_other/br/cpf").
	 * @return string
	 */
	public static function source_of( $key ) {
		return 'meta:' . (string) preg_replace( '#^_(wc_)?(billing|shipping)([_/])#', '_$1{group}$3', (string) $key );
	}

	/**
	 * Extra fields of the classic checkout: the ones registered now, and the ones the last classic checkout had, since
	 * some plugins register theirs only on the storefront and never in the admin.
	 *
	 * @return array<string, string> Source => label.
	 */
	private static function classic_fields() {
		return self::live_classic_fields() + self::remembered_classic_fields();
	}

	/**
	 * Extra fields of the last storefront classic checkout that are not Frenet's.
	 *
	 * @return array<string, string> Source => label.
	 */
	public static function remembered_classic_fields() {
		return array_diff_key( array_filter( (array) get_option( self::SEEN, array() ), 'is_string' ), array_flip( self::OWN ) );
	}

	/**
	 * Keeps the extra fields of the classic checkout as the customer saw them, for the admin screens.
	 *
	 * @return void
	 */
	public static function remember_classic_fields() {
		$fields = self::live_classic_fields( true );
		if ( get_option( self::SEEN ) !== $fields ) {
			update_option( self::SEEN, $fields, false );
		}
	}

	/**
	 * Extra fields of the classic checkout registered in this request (WooCommerce's own address fields left out).
	 *
	 * @param bool $others_only Whether to leave out the fields Frenet adds.
	 * @return array<string, string> Source => label.
	 */
	private static function live_classic_fields( $others_only = false ) {
		if ( ! function_exists( 'WC' ) || ! WC()->checkout() ) {
			return array();
		}
		$fields = WC()->checkout()->get_checkout_fields();
		$names  = array();
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			foreach ( (array) ( $fields[ $group ] ?? array() ) as $key => $field ) {
				$name = substr( (string) $key, strlen( $group ) + 1 );
				if ( 0 !== strpos( (string) $key, $group . '_' ) || in_array( $name, self::CORE, true ) || ( $others_only && ! empty( $field['frenet'] ) ) ) {
					continue;
				}
				$names[ $name ][ $group ] = wp_strip_all_tags( (string) ( $field['label'] ?? $name ) );
			}
		}
		$out = array();
		foreach ( $names as $name => $groups ) {
			$key         = 2 === count( $groups ) ? "_{group}_{$name}" : '_' . key( $groups ) . "_{$name}";
			$out[ $key ] = reset( $groups );
		}
		return self::prefixed( $out );
	}

	/**
	 * Additional fields of the checkout block.
	 *
	 * @return array<string, string> Source => label.
	 */
	private static function block_fields() {
		$out = array();
		foreach ( self::registered_block_fields() as $id => $field ) {
			$key         = 'address' === ( $field['location'] ?? '' ) ? "_wc_{group}/{$id}" : "_wc_other/{$id}";
			$out[ $key ] = wp_strip_all_tags( (string) ( $field['label'] ?? $id ) );
		}
		return self::prefixed( $out );
	}

	/**
	 * Additional fields registered for the checkout block, by id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function registered_block_fields() {
		if ( ! class_exists( Package::class ) || ! class_exists( CheckoutFields::class ) ) {
			return array();
		}
		try {
			return (array) Package::container()->get( CheckoutFields::class )->get_additional_fields();
		} catch ( Throwable $error ) {
			unset( $error );
			return array();
		}
	}

	/**
	 * Address keys filled on the latest orders (WooCommerce's own address fields left out).
	 *
	 * @return array<int, string>
	 */
	private static function order_keys() {
		$out = array();
		foreach ( self::recent_orders() as $order ) {
			foreach ( WC_Frenet_Labels_Payload::meta_map( $order ) as $key => $value ) {
				if ( '' === trim( $value ) || ! preg_match( '#^_(?:wc_)?(?:billing|shipping|other)[_/](.+)$#', $key, $m ) || in_array( $m[1], array_merge( self::CORE, array( 'address_index', 'hash' ) ), true ) ) {
					continue;
				}
				$out[ $key ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Last value of each source on the latest orders, masked when it is a document.
	 *
	 * @param array<int, string> $sources Sources.
	 * @return array<string, string>
	 */
	public static function samples( array $sources ) {
		$out    = array();
		$orders = self::recent_orders();
		foreach ( $sources as $source ) {
			foreach ( $orders as $order ) {
				$value = self::value( $order, $source, array( 'shipping', 'billing' ) );
				if ( '' !== $value ) {
					$out[ $source ] = self::mask( $value );
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Hides the middle of a CPF or CNPJ ("123.***.***-09"); other values unchanged. Pure.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function mask( $value ) {
		$document = WC_Frenet_Labels_Payload::document( $value );
		if ( ! WC_Frenet_Labels_Payload::valid_document( $document ) ) {
			return (string) $value;
		}
		return substr( $document, 0, 3 ) . str_repeat( '*', strlen( $document ) - 5 ) . substr( $document, -2 );
	}

	/**
	 * Latest orders of the store, read once per request.
	 *
	 * @return array<int, WC_Order>
	 */
	private static function recent_orders() {
		static $orders = null;
		if ( null === $orders ) {
			$orders = array_filter(
				(array) wc_get_orders(
					array(
						'limit'   => 20,
						'orderby' => 'date',
						'order'   => 'DESC',
						'type'    => 'shop_order',
					)
				),
				static function ( $order ) {
					return $order instanceof WC_Order;
				}
			);
		}
		return $orders;
	}

	/**
	 * Keys turned into sources.
	 *
	 * @param array<string, string> $keys Meta key => label.
	 * @return array<string, string>
	 */
	private static function prefixed( array $keys ) {
		$out = array();
		foreach ( $keys as $key => $label ) {
			$out[ 'meta:' . $key ] = $label;
		}
		return $out;
	}
}
