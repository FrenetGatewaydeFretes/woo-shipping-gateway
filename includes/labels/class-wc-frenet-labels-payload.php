<?php
/**
 * Shipment payload sent to Frenet: sender, recipient, items and volumes.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds the Frenet shipment body (same body for POST /shipments and POST /orders).
 *
 * Rules validated live (2026-09-30): Volumes is ONE object, not a list; Order.Created is ISO 8601 UTC
 * with milliseconds; Quotation needs Carrier, CarrierCode, ShippingPrice and DeliveryTime (else HTTP 500);
 * Order.From needs a full address even with UseFrenetRegistration; To.Address.AddressNumber is required
 * ("Numero do destinatário inválido", 2026-10-02).
 */
class WC_Frenet_Labels_Payload {

	/** Sender fields the merchant can change in Frenet > Settings; empty means "use the store's". */
	const SENDER_FIELDS = array( 'name', 'postcode', 'address_1', 'number', 'address_2', 'neighborhood', 'city', 'state', 'email', 'document' );

	/** Words that start an address complement after the house number (regex alternation, case-insensitive). */
	const COMPLEMENT_WORDS = 'apartamento|apto|apt|ap|casa|bloco|bl|sala|sl|andar|lote|lt|quadra|qd|conjunto|conj|cj|torre|fundos|loja';

	/** Street types: what is left of "Rua 10" or "Avenida 3" when the 10 or the 3 is taken as the house number. */
	const STREET_TYPES = 'rua|r|avenida|av|travessa|tv|alameda|al|estrada|est|rodovia|rod|pra[çc]a|p[çc]a|quadra|qd|via|beco|largo|viela|setor|ladeira|servid[ãa]o|marginal';

	/** Directions written in an address line instead of a neighborhood ("Próximo ao mercado"). */
	const REFERENCE_WORDS = 'pr[óo]x(?:imo|\\.)?|perto|ao\\s+lado|em\\s+frente|frente\\s+(?:ao|a|à)|ref(?:er[êe]ncia)?\\.?|esquina|atr[áa]s|entre';

	/**
	 * Sender as the store is configured: WooCommerce > Settings > General, the origin CEP of the Frenet
	 * shipping method and the admin e-mail. It fills the Sender fields of the settings.
	 *
	 * @return array<string, string>
	 */
	public static function store_sender() {
		$country = explode( ':', (string) get_option( 'woocommerce_default_country', 'BR' ) );
		list( $street, $number, $complement ) = self::street_number( (string) get_option( 'woocommerce_store_address' ), '' );
		return array(
			'name'         => (string) get_bloginfo( 'name' ),
			'postcode'     => WC_Frenet_Labels_Settings::origin_cep(),
			'address_1'    => $street,
			'number'       => $number,
			'address_2'    => $complement,
			'neighborhood' => (string) get_option( 'woocommerce_store_address_2' ),
			'city'         => (string) get_option( 'woocommerce_store_city' ),
			'state'        => isset( $country[1] ) ? (string) $country[1] : '',
			'email'        => (string) get_option( 'admin_email' ),
			'document'     => '',
		);
	}

	/**
	 * Sender of the labels: each field set in Frenet > Settings, otherwise the store's.
	 *
	 * @return array<string, string>
	 */
	public static function sender() {
		return self::merge_sender( self::store_sender(), WC_Frenet_Labels_Settings::sender_overrides() );
	}

	/**
	 * Store sender with the non-empty overrides on top. Pure: unit tested.
	 *
	 * @param array<string, string> $store     Store sender.
	 * @param array<string, string> $overrides Values set by the merchant ('' = use the store's).
	 * @return array<string, string>
	 */
	public static function merge_sender( array $store, array $overrides ) {
		$out = array();
		foreach ( self::SENDER_FIELDS as $key ) {
			$own         = trim( (string) ( $overrides[ $key ] ?? '' ) );
			$out[ $key ] = '' !== $own ? $own : trim( (string) ( $store[ $key ] ?? '' ) );
		}
		return $out;
	}

	/**
	 * Whether the store address is complete enough for Frenet.
	 *
	 * @return bool
	 */
	public static function sender_ready() {
		$s = self::sender();
		return '' !== trim( $s['address_1'] ) && '' !== trim( $s['city'] ) && '' !== preg_replace( '/\D/', '', $s['postcode'] );
	}

	/**
	 * Recipient: shipping address, or billing when there is none. Brazilian fields (CPF/CNPJ, number, neighborhood,
	 * complement) come from WC_Frenet_Field_Map: typed on the shipment screen, mapped in Frenet > Settings or found
	 * under the known names. Address line 2 is the neighborhood only when there is no neighborhood field and it does
	 * not read like a complement.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, string>
	 */
	public static function recipient( WC_Order $order ) {
		$has_shipping = (bool) $order->get_shipping_address_1();
		$get          = static function ( $field ) use ( $order, $has_shipping ) {
			$m = ( $has_shipping ? 'get_shipping_' : 'get_billing_' ) . $field;
			return method_exists( $order, $m ) ? (string) $order->$m() : '';
		};
		$first        = static function ( $a, $b ) {
			$a = (string) $a;
			return '' !== trim( $a ) ? $a : (string) $b;
		};
		$group                     = $has_shipping ? array( 'shipping', 'billing' ) : array( 'billing' );
		$line2                     = trim( $get( 'address_2' ) );
		$neighborhood              = WC_Frenet_Field_Map::resolve( $order, 'neighborhood', $group );
		$complement                = WC_Frenet_Field_Map::resolve( $order, 'complement', $group );
		list( $quarter2, $more2 )  = self::line2_parts( $line2 );
		if ( '' === $neighborhood ) {
			$neighborhood = $quarter2;
		}
		if ( '' === $complement ) {
			$complement = '' !== $quarter2 && $quarter2 === $neighborhood ? $more2 : $line2;
		}
		return array(
			'name'         => $first( trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ), $order->get_formatted_billing_full_name() ),
			'address_1'    => $get( 'address_1' ),
			'number'       => WC_Frenet_Field_Map::resolve( $order, 'number', $group ),
			'address_2'    => $complement,
			'neighborhood' => $neighborhood,
			'city'         => $get( 'city' ),
			'state'        => $get( 'state' ),
			'postcode'     => $get( 'postcode' ),
			'phone'        => (string) $order->get_billing_phone(),
			'document'     => self::document( WC_Frenet_Field_Map::document( $order ) ),
		);
	}

	/**
	 * Whether an address line reads like a complement and not a neighborhood: a complement word followed by a number
	 * or a letter ("Apto 12", "Bloco B", "Casa 2", but not "Casa Verde"), a floor ("3º andar"), "Fundos" or a bare
	 * number ("12", "12B"). Pure.
	 *
	 * @param string $text Address line.
	 * @return bool
	 */
	public static function is_complement( $text ) {
		$text     = trim( (string) $text );
		$words    = self::COMPLEMENT_WORDS . '|unidade|su[ií]te';
		$patterns = array(
			'/^(?:' . $words . ')\.?\s*(?:n[º°o.]?\s*)?(?:\d|[a-z](?![\p{L}]))/iu',
			'/^\d+\s*[º°ª]?\s*(?:andar|piso|pavimento)(?!\p{L})/iu',
			'/^(?:fundos|frente|cobertura|t[ée]rreo)$/iu',
			'/^\d+\s*[a-z]?$/i',
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Neighborhood and complement written together in address line 2: "Jardim Paulista apto 5", "Ap 12 - Centro",
	 * "Centro (perto do mercado)", "Bairro: Centro", "Próximo ao mercado" (a direction, so a complement). Pure: unit
	 * tested.
	 *
	 * @param string $line Address line 2.
	 * @return array{0: string, 1: string} Neighborhood and complement.
	 */
	public static function line2_parts( $line ) {
		$quarter = array();
		$more    = array();
		$line = (string) preg_replace( '/\s*\(([^)]*)\)/u', ' - $1', trim( wp_strip_all_tags( (string) $line ) ) );
		foreach ( (array) preg_split( '/\s+[-\/]\s+|\s*;\s*/u', $line ) as $part ) {
			$part = trim( (string) preg_replace( '/^(?:bairro|b\.)\s*:?\s+(?=\p{L})/iu', '', trim( (string) $part, " \t," ) ) );
			if ( '' === $part ) {
				continue;
			}
			if ( self::is_complement( $part ) || preg_match( '/^(?:' . self::REFERENCE_WORDS . ')(?!\p{L})/iu', $part ) || preg_match( '/^(?:' . self::COMPLEMENT_WORDS . ')\.?$/iu', $part ) ) {
				$more[] = $part;
			} elseif ( preg_match( '/^(.*?\p{L}.*?)[\s,]+((?:' . self::COMPLEMENT_WORDS . ')\.?\s*(?:n[º°o.]?\s*)?(?:\d|[a-z](?!\p{L})).*)$/iu', $part, $m ) ) {
				$quarter[] = trim( $m[1], ' ,' );
				$more[]    = trim( $m[2] );
			} else {
				$quarter[] = $part;
			}
		}
		return array( implode( ' - ', $quarter ), implode( ', ', $more ) );
	}

	/**
	 * House number as the label takes it, and a complement typed after it: "nº 123" is 123, "1.500" is 1500, "sem
	 * número" and "0" are S/N, "123 apto 4" is 123 with "apto 4", a whole address yields its number, a complement
	 * alone ("Apto 12", "Lote 5 Quadra 2") is no number but a complement, and a phone or CEP (8 digits or more) is no
	 * number at all. Pure: unit tested.
	 *
	 * @param string $number Number field.
	 * @return array{0: string, 1: string} Number and complement.
	 */
	public static function house_number( $number ) {
		$number = trim( (string) preg_replace( '/^(?:nro\.?|nr\.?|num\.?|n[uú]mero|n\.?\s*[º°o]?\.?)\s*:?\s*(?=\d)/iu', '', trim( wp_strip_all_tags( (string) $number ) ) ) );
		if ( preg_match( '/^\d{1,3}(?:\.\d{3})+$/', $number ) ) {
			$number = str_replace( '.', '', $number );
		}
		if ( '' === $number || strlen( (string) preg_replace( '/\D/', '', $number ) ) >= 8 ) {
			return array( '', '' );
		}
		if ( preg_match( '/^(?:s\.?\s*\/?\s*n\.?[º°o]?|sem\s+n(?:[uú]mero|[º°o.])?|0+|-+|x)$/iu', $number ) ) {
			return array( 'S/N', '' );
		}
		if ( preg_match( '/^(\d+[A-Za-z]?)(?![\p{L}\d])[\s,]*(?:-\s*)?(.+)$/u', $number, $m ) && self::is_complement( $m[2] ) ) {
			return array( $m[1], trim( $m[2], ' ,-' ) );
		}
		if ( preg_match( '/^(?:' . self::STREET_TYPES . ')\.?\s/iu', $number ) ) {
			list( , $found, $more ) = self::street_number( $number, '' );
			if ( '' !== $found ) {
				return array( $found, $more );
			}
		}
		if ( ! preg_match( '/^\d/', $number ) && ( self::is_complement( $number ) || preg_match( '/^(?:' . self::COMPLEMENT_WORDS . ')\.?(?!\p{L})/iu', $number ) ) ) {
			return array( '', $number );
		}
		return array( $number, '' );
	}

	/**
	 * CPF or CNPJ as Frenet takes it: only digits, or upper-case letters and digits for an alphanumeric CNPJ. Pure.
	 *
	 * @param string $raw Typed document.
	 * @return string
	 */
	public static function document( $raw ) {
		$digits = (string) preg_replace( '/\D/', '', (string) $raw );
		if ( 11 === strlen( $digits ) || 14 === strlen( $digits ) ) {
			return $digits;
		}
		return (string) preg_replace( '/[^0-9A-Z]/', '', strtoupper( (string) $raw ) );
	}

	/**
	 * Whether a document from document() is shaped like a CPF (11 digits) or a CNPJ (14 characters, the last two
	 * digits, the first twelve letters or digits since July 2026). Pure.
	 *
	 * @param string $document Document.
	 * @return bool
	 */
	public static function valid_document( $document ) {
		return (bool) preg_match( '/^(\d{11}|[0-9A-Z]{12}\d{2})$/', (string) $document );
	}

	/**
	 * Order meta as key => string value.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, string>
	 */
	public static function meta_map( WC_Order $order ) {
		$out = array();
		foreach ( $order->get_meta_data() as $m ) {
			$d = $m->get_data();
			if ( is_scalar( $d['value'] ) ) {
				$out[ (string) $d['key'] ] = (string) $d['value'];
			}
		}
		return $out;
	}

	/**
	 * First non-empty Brazilian field, trying each group in order: block-checkout additional fields
	 * ("_wc_shipping/<namespace>/shipping_number" or ".../billing_number", "_wc_other/<namespace>/billing_cpf"), which
	 * WooCommerce keeps per group, and then Brazilian Market keys ("_shipping_number"), which some block plugins copy
	 * from the wrong group. A value $accept refuses is skipped. Pure: unit tested.
	 *
	 * @param array<string, string> $meta   Order meta (key => value).
	 * @param string                $name   cpf, cnpj, number or neighborhood.
	 * @param array<int, string>    $groups billing, shipping and/or other, in order of preference.
	 * @param callable|null         $accept Whether a trimmed value can be used (null = any).
	 * @return string
	 */
	public static function br_field( array $meta, $name, array $groups, $accept = null ) {
		$usable = static function ( $value ) use ( $accept ) {
			$value = trim( (string) $value );
			return '' !== $value && ( null === $accept || $accept( $value ) );
		};
		foreach ( $groups as $g ) {
			foreach ( $meta as $key => $value ) {
				if ( $usable( $value ) && preg_match( '#^_wc_' . preg_quote( $g, '#' ) . '/[^/]+/(?:(?:billing|shipping)_)?' . preg_quote( $name, '#' ) . '$#', $key ) ) {
					return trim( $value );
				}
			}
			$key = "_{$g}_{$name}";
			if ( isset( $meta[ $key ] ) && $usable( $meta[ $key ] ) ) {
				return trim( $meta[ $key ] );
			}
		}
		return '';
	}

	/**
	 * Street, house number and complement. Without the Brazilian Market number field, the number is split off the
	 * end of the street ("Rua X, 123", "Rua X nº 123"), or off the part before a complement that follows it
	 * ("Rua X, 123 apto 5", "Rua X, 123 - Bloco B"). Pure: unit tested.
	 *
	 * @param string $street Address line 1.
	 * @param string $number Number field ('' when absent).
	 * @return array{0: string, 1: string, 2: string}
	 */
	public static function street_number( $street, $number ) {
		$street                  = trim( wp_strip_all_tags( (string) $street ) );
		list( $number, $typed )  = self::house_number( $number );
		$complement              = '';
		if ( '' !== $number && preg_match( '/^(.+?)[\s,]+(?:n[º°o.]?\s*)?' . preg_quote( $number, '/' ) . '\s*$/iu', $street, $m ) && ! preg_match( '/^(?:' . self::STREET_TYPES . ')\.?$/iu', rtrim( $m[1], ' ,' ) ) ) {
			$street = rtrim( $m[1], ' ,' );
		}
		if ( '' === $number && preg_match( '/^(.*?(?:\d+[A-Za-z]?|\bs\/?n))[\s,]*(?:-\s*)?((?:\d+\s*[º°ª]\s*)?(?:' . self::COMPLEMENT_WORDS . ')(?!\p{L}).*?)((?:\s+-\s+[^-]+)?)$/iu', $street, $m ) ) {
			$street     = $m[1] . $m[3];
			$complement = trim( $m[2], ' ,-' );
		}
		if ( '' === $number && preg_match( '/^(.+?)[\s,]+(?:n[º°o.]?\s*)?((?:km\.?\s*)?\d{1,3}(?:\.\d{3})+|(?:km\.?\s*)?\d+(?:-?[A-Za-z])?|s\/?n)\s*$/iu', $street, $m ) && ! preg_match( '/^(?:' . self::STREET_TYPES . ')\.?$/iu', rtrim( $m[1], ' ,' ) ) ) {
			$found = preg_match( '/^s\/?n$/i', $m[2] ) ? 'S/N' : ( preg_match( '/^\d{1,3}(?:\.\d{3})+$/', $m[2] ) ? str_replace( '.', '', $m[2] ) : $m[2] );
			return array( rtrim( $m[1], ' ,' ), $found, trim( $complement . ' ' . $typed ) );
		}
		if ( '' === $number && '' !== $typed ) {
			$number = 'S/N';
		}
		return array( $street, $number, trim( $complement . ' ' . $typed ) );
	}

	/**
	 * Street, number and neighborhood. Without a neighborhood field the address autofill writes "Street - Neighborhood"
	 * in address line 1, and the number may come before or after it ("Rua X, 10 - Centro", "Rua X - Centro, 10"). Pure.
	 *
	 * @param string $street       Address line 1.
	 * @param string $number       Number field ('' when absent).
	 * @param string $neighborhood Neighborhood field ('' when absent).
	 * @return array{0: string, 1: string, 2: string, 3: string} Street, number, neighborhood and complement.
	 */
	public static function street_parts( $street, $number, $neighborhood ) {
		list( $street, $number, $complement ) = self::street_number( $street, $number );
		$neighborhood                         = trim( (string) $neighborhood );
		if ( '' === $neighborhood && preg_match( '/^(.+?)\s+-\s+([^-]+)$/u', $street, $m ) ) {
			list( $street, $neighborhood )  = array( trim( $m[1] ), trim( $m[2] ) );
			list( $street, $number, $more ) = self::street_number( $street, $number );
			$complement                     = trim( $complement . ' ' . $more );
		}
		return array( $street, $number, $neighborhood, $complement );
	}

	/**
	 * A positive number, or the default. Pure: unit tested.
	 *
	 * @param mixed $value    Value.
	 * @param float $fallback Used when the value is empty or zero.
	 * @return float
	 */
	public static function or_default( $value, $fallback ) {
		$value = (float) $value;
		return $value > 0 ? $value : (float) $fallback;
	}

	/**
	 * Minimum sizes (cm) of the Frenet shipping method the order used, as the checkout quote applies them.
	 * Falls back to the Frenet defaults (height 2, width 11, length 16).
	 *
	 * @param WC_Order $order Order.
	 * @return array{height: float, width: float, length: float}
	 */
	private static function minimums( WC_Order $order ) {
		$settings = self::method_settings( $order );
		return array(
			'height' => self::or_default( $settings['minimum_height'] ?? 0, 2 ),
			'width'  => self::or_default( $settings['minimum_width'] ?? 0, 11 ),
			'length' => self::or_default( $settings['minimum_length'] ?? 0, 16 ),
		);
	}

	/**
	 * Settings of the order's Frenet method instance, empty when the order did not ship with Frenet.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	private static function method_settings( WC_Order $order ) {
		foreach ( $order->get_shipping_methods() as $line ) {
			if ( 0 === strpos( (string) $line->get_method_id(), 'frenet' ) && $line->get_instance_id() ) {
				return (array) get_option( 'woocommerce_frenet_' . $line->get_instance_id() . '_settings', array() );
			}
		}
		return array();
	}

	/**
	 * Order id sent to Frenet. Frenet refuses a second shipment for an order id it already used ("Este pedido já
	 * está integrado na etiqueta ..."), even when that label was cancelled, so later attempts go as "175-2", "175-3".
	 * Pure: unit tested.
	 *
	 * @param int|string $order_id Order id.
	 * @param int        $attempt  1 (or 0) for the first shipment of the order.
	 * @return string
	 */
	public static function frenet_order_id( $order_id, $attempt ) {
		return (int) $attempt > 1 ? $order_id . '-' . (int) $attempt : (string) $order_id;
	}

	/**
	 * Shippable items in kg/cm (virtual products skipped).
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array<string, mixed>>
	 */
	public static function items( WC_Order $order ) {
		$out = array();
		$min = self::minimums( $order );
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$p = $item->get_product();
			if ( ! $p || $p->is_virtual() ) {
				continue;
			}
			$out[] = array(
				'item'    => $item,
				'product' => $p,
				// Same fallbacks as the checkout quote (WC_Frenet): 1 kg and the method's minimum sizes when empty,
				// so a product without weight that quoted at checkout can also get its label.
				'weight'  => self::or_default( wc_get_weight( (float) $p->get_weight(), 'kg' ), 1 ),
				'length'  => self::or_default( wc_get_dimension( (float) $p->get_length(), 'cm' ), $min['length'] ),
				'height'  => self::or_default( wc_get_dimension( (float) $p->get_height(), 'cm' ), $min['height'] ),
				'width'   => self::or_default( wc_get_dimension( (float) $p->get_width(), 'cm' ), $min['width'] ),
				'qty'     => (int) $item->get_quantity(),
				'sku'     => (string) $p->get_sku(),
				'id'      => (string) $p->get_id(),
			);
		}
		return $out;
	}

	/**
	 * Declared value of the package: line totals of the shippable items after discounts, like the checkout quote
	 * (cart contents total), so virtual items and coupons do not raise it.
	 *
	 * @param WC_Order $order Order.
	 * @return float
	 */
	public static function declared_value( WC_Order $order ) {
		$value = 0.0;
		foreach ( self::items( $order ) as $i ) {
			$value += (float) $i['item']->get_total();
		}
		return round( $value, 2 );
	}

	/**
	 * The single volume of the shipment: weights summed, items stacked by height, the longest length and width.
	 * The stacks of a stackable product, split as in the checkout quote, stand side by side in it.
	 *
	 * @param WC_Order $order Order.
	 * @return array{Weight: float, Length: float, Height: float, Width: float}
	 */
	public static function volume( WC_Order $order ) {
		$weight = 0.0;
		$len    = 0.0;
		$wid    = 0.0;
		$hei    = 0.0;
		$max    = WC_Frenet_Stacking::max_height( self::method_settings( $order ) );
		foreach ( self::items( $order ) as $i ) {
			$pieces  = WC_Frenet_Stacking::pieces( $i['product'], $i['height'], $i['weight'], $i['qty'], $max );
			$box     = WC_Frenet_Stacking::stacked( $pieces )
				? WC_Frenet_Stacking::block( $i, $pieces )
				: array(
					'length' => $i['length'],
					'width'  => $i['width'],
					'height' => $i['height'] * $i['qty'],
					'weight' => $i['weight'] * $i['qty'],
				);
			$len     = max( $len, $box['length'] );
			$wid     = max( $wid, $box['width'] );
			$hei    += $box['height'];
			$weight += $box['weight'];
		}
		return array(
			'Weight' => round( $weight, 3 ),
			'Length' => $len,
			'Height' => $hei,
			'Width'  => $wid,
		);
	}

	/**
	 * Shipment body for the chosen service.
	 *
	 * @param WC_Order             $order   Order.
	 * @param array<string, mixed> $service WC_Frenet_Labels_Compare::normalize() row.
	 * @return array<string, mixed>
	 */
	public static function build( WC_Order $order, array $service ) {
		$sender = self::sender();
		$to     = self::recipient( $order );
		$items  = array();
		foreach ( self::items( $order ) as $i ) {
			$items[] = array(
				'OrderId'     => (string) $order->get_id(),
				'ItemId'      => (string) $i['item']->get_id(),
				'ProductId'   => $i['id'],
				'ProductName' => $i['item']->get_name(),
				'SKU'         => $i['sku'],
				'Quantity'    => $i['qty'],
				'Price'       => round( (float) $order->get_item_total( $i['item'] ), 2 ),
				'Weight'      => $i['weight'],
				'Length'      => $i['length'],
				'Height'      => $i['height'],
				'Width'       => $i['width'],
				'IsFragile'   => false,
			);
		}
		$address  = static function ( array $a ) {
			list( $street, $number, $quarter, $complement ) = self::street_parts( $a['address_1'], $a['number'], $a['neighborhood'] );
			if ( '' === $quarter && class_exists( 'WC_Frenet_Autofill' ) ) {
				$found   = WC_Frenet_Autofill::lookup( $a['postcode'] );
				$quarter = is_wp_error( $found ) ? '' : $found['district'];
			}
			return array(
				'ZipCode'           => preg_replace( '/\D/', '', $a['postcode'] ),
				'City'              => $a['city'],
				'Street'            => $street,
				'AddressNumber'     => $number,
				'AddressComplement' => implode( ', ', array_filter( array( trim( $a['address_2'] ), $complement ), 'strlen' ) ),
				'AddressQuarter'    => '' !== $quarter ? $quarter : '-',
				'AddressState'      => $a['state'],
				'Country'           => 'BR',
			);
		};
		$created  = $order->get_date_created();
		$value    = self::declared_value( $order );
		$shipment = array(
			'Order'     => array(
				'Id'                    => self::frenet_order_id( $order->get_id(), (int) $order->get_meta( '_frenet_order_attempt' ) ),
				'Value'                 => $value,
				'Created'               => gmdate( 'Y-m-d\TH:i:s.000\Z', $created ? $created->getTimestamp() : time() ),
				'UseFrenetRegistration' => true,
				'Items'                 => $items,
				'From'                  => array(
					'Name'     => $sender['name'],
					'Document' => $sender['document'],
					'Email'    => $sender['email'],
					'Address'  => $address( $sender ),
				),
				'To'                    => array(
					'Name'     => $to['name'],
					'Document' => $to['document'],
					'Email'    => (string) $order->get_billing_email(),
					'Phone'    => $to['phone'],
					'Address'  => $address( $to ),
				),
			),
			'Volumes'   => self::volume( $order ) + array(
				'Price'         => $value,
				'DeclaredValue' => $value,
				'OrderItemsId'  => array_column( $items, 'ItemId' ),
			),
			'Quotation' => array(
				'ShippingServiceCode'   => (string) $service['code'],
				'ShippingServiceName'   => (string) $service['name'],
				'PlatformShippingPrice' => (float) $order->get_shipping_total(),
				'ShippingPrice'         => (float) $service['price'],
				'DeliveryTime'          => (int) $service['days'],
				'Carrier'               => (string) $service['carrier'],
				'CarrierCode'           => (string) $service['carrier_code'],
				'Services'              => array(
					'DeclaredValue'       => false,
					'ReceiptNotification' => false,
					'OwnHand'             => false,
				),
			),
		);
		$invoice  = self::invoice( $order );
		if ( $invoice ) {
			$shipment['Order']['Invoice'] = $invoice;
		}
		return $shipment;
	}

	/**
	 * Order.Invoice from the NF-e key saved on the order, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, mixed>|null
	 */
	public static function invoice( WC_Order $order ) {
		$parsed = WC_Frenet_Labels_Nfe::parse( (string) $order->get_meta( WC_Frenet_Labels_Nfe::META ) );
		if ( ! $parsed['ok'] ) {
			return null;
		}
		$date = $order->get_date_created();
		return array(
			'Key'    => $parsed['key'],
			'Number' => $parsed['number'],
			'Series' => $parsed['series'],
			'Value'  => round( (float) $order->get_total(), 2 ),
			'Date'   => gmdate( 'Y-m-d\TH:i:s.000\Z', $date ? $date->getTimestamp() : time() ),
		);
	}
}
