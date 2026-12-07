<?php
/**
 * Stackable products: units of the same product that nest or stack go to Frenet as one taller package, keeping
 * the product's length and width and adding a height and a weight per extra unit.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product settings and the stack math shared by the checkout quote, the simulator and the labels.
 */
class WC_Frenet_Stacking {

	const META_ENABLED       = '_frenet_stackable';
	const META_HEIGHT        = '_frenet_stack_height';
	const META_WEIGHT        = '_frenet_stack_weight';
	const META_MAX           = '_frenet_stack_max';
	const OPTION_MAX_HEIGHT  = 'stack_max_height';
	const DEFAULT_MAX_HEIGHT = '70';

	/**
	 * Hooks of the product and variation forms.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_product_options_shipping', array( __CLASS__, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'save_product' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variation_fields' ), 10, 3 );
		add_action( 'woocommerce_admin_process_variation_object', array( __CLASS__, 'save_variation' ), 10, 2 );
	}

	/**
	 * Fields of the product's Shipping tab.
	 *
	 * @return void
	 */
	public static function product_fields() {
		global $thepostid;
		$enabled = get_post_meta( (int) $thepostid, self::META_ENABLED, true );
		echo '<div class="options_group frenet-stacking">';
		woocommerce_wp_checkbox(
			array(
				'id'          => self::META_ENABLED,
				'value'       => is_scalar( $enabled ) && wc_string_to_bool( (string) $enabled ) ? 'yes' : 'no',
				'label'       => __( 'Stackable (Frenet)', 'woo-shipping-gateway' ),
				'description' => __( 'Units of this product nest or stack in one package: Frenet quotes one package with the length and width of one unit, adding the height and weight below for each extra unit.', 'woo-shipping-gateway' ),
			)
		);
		foreach ( self::field_specs() as $key => $spec ) {
			woocommerce_wp_text_input(
				array(
					'id'                => $key,
					'value'             => self::shown( $key, get_post_meta( (int) $thepostid, $key, true ) ),
					'label'             => $spec['label'],
					'type'              => 'max' === $spec['kind'] ? 'number' : 'text',
					'custom_attributes' => self::attributes( $spec['kind'] ),
					'desc_tip'          => true,
					'description'       => $spec['description'],
				)
			);
		}
		echo '</div>';
	}

	/**
	 * Fields of each variation, empty to use the parent product's values.
	 *
	 * @param int     $loop           Variation index.
	 * @param array   $variation_data Variation data.
	 * @param WP_Post $variation      Variation post.
	 * @return void
	 */
	public static function variation_fields( $loop, $variation_data, $variation ) {
		$product = wc_get_product( $variation->ID );
		if ( ! $product ) {
			return;
		}
		echo '<div class="frenet-stacking-variation">';
		foreach ( self::field_specs() as $key => $spec ) {
			woocommerce_wp_text_input(
				array(
					'id'                => "{$key}_{$loop}",
					'name'              => "variable{$key}[{$loop}]",
					'value'             => self::shown( $key, $product->get_meta( $key ) ),
					'label'             => $spec['label'],
					'placeholder'       => __( 'Same as parent', 'woo-shipping-gateway' ),
					'type'              => 'max' === $spec['kind'] ? 'number' : 'text',
					'custom_attributes' => self::attributes( $spec['kind'] ),
					'desc_tip'          => true,
					'description'       => $spec['description'] . ' ' . __( 'Only used when the parent product is stackable.', 'woo-shipping-gateway' ),
					'wrapper_class'     => 'form-row form-row-full',
				)
			);
		}
		echo '</div>';
	}

	/**
	 * A stored field as shown in the form: decimals with the store's separator.
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Stored value.
	 * @return string
	 */
	private static function shown( $key, $value ) {
		$text = is_scalar( $value ) ? (string) $value : '';
		return self::META_MAX === $key ? $text : wc_format_localized_decimal( $text );
	}

	/**
	 * Input attributes of a field: whole numbers for the maximum, a decimal keyboard for height and weight. Height and
	 * weight do not use WooCommerce's decimal input, whose script drops the other separator: "1.5" would become 15.
	 *
	 * @param string $kind Field kind.
	 * @return array<string, string>
	 */
	private static function attributes( $kind ) {
		return 'max' === $kind ? array( 'min' => '0', 'step' => '1' ) : array( 'inputmode' => 'decimal' );
	}

	/**
	 * Saves the Shipping tab fields.
	 *
	 * @param WC_Product $product Product being saved.
	 * @return void
	 */
	public static function save_product( $product ) {
		if ( ! isset( $_POST[ self::META_HEIGHT ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product form.
			return;
		}
		$changed = self::store( $product, self::META_ENABLED, isset( $_POST[ self::META_ENABLED ] ) ? 'yes' : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product form.
		foreach ( array_keys( self::field_specs() ) as $key ) {
			$raw     = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product form.
			$changed = self::store( $product, $key, $raw ) || $changed;
		}
		self::refresh_rates( $changed );
	}

	/**
	 * Saves the fields of one variation.
	 *
	 * @param WC_Product_Variation $variation Variation being saved.
	 * @param int                  $i         Variation index in the form.
	 * @return void
	 */
	public static function save_variation( $variation, $i ) {
		$changed = false;
		foreach ( array_keys( self::field_specs() ) as $key ) {
			$group  = $_POST[ 'variable' . $key ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- WooCommerce verified the variations form; sanitized below.
			$posted = is_array( $group ) ? ( $group[ $i ] ?? null ) : null;
			if ( ! is_string( $posted ) ) {
				continue;
			}
			$changed = self::store( $variation, $key, sanitize_text_field( wp_unslash( $posted ) ) ) || $changed;
		}
		self::refresh_rates( $changed );
	}

	/**
	 * Makes WooCommerce quote open carts again after a stack setting changed: it keeps the rates of each cart in the
	 * session and only quotes again when the cart or the shipping settings change, not the products.
	 *
	 * @param bool $changed Whether a stack setting changed.
	 * @return void
	 */
	private static function refresh_rates( $changed ) {
		if ( $changed ) {
			WC_Cache_Helper::get_transient_version( 'shipping', true );
		}
	}

	/**
	 * Stack settings of a product in kg and cm, or null when it does not stack. A variation follows its parent's
	 * checkbox and uses the parent's value for each of its empty fields. Height and weight are null when not set, and
	 * so is a weight of 0: every unit weighs something.
	 *
	 * @param WC_Product|null $product Product or variation.
	 * @return array{height: float|null, weight: float|null, max: int}|null
	 */
	public static function config( $product ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
		$owner  = $parent instanceof WC_Product ? $parent : $product;
		$enabled = $owner->get_meta( self::META_ENABLED );
		if ( ! is_scalar( $enabled ) || ! wc_string_to_bool( (string) $enabled ) ) {
			return null;
		}
		$value  = static function ( $key ) use ( $product, $parent ) {
			$own = self::number( $product->get_meta( $key ) );
			return null === $own && $parent instanceof WC_Product ? self::number( $parent->get_meta( $key ) ) : $own;
		};
		$height = $value( self::META_HEIGHT );
		$weight = $value( self::META_WEIGHT );
		return array(
			'height' => null === $height ? null : (float) wc_get_dimension( $height, 'cm' ),
			'weight' => null === $weight || $weight <= 0 ? null : (float) wc_get_weight( $weight, 'kg' ),
			'max'    => (int) $value( self::META_MAX ),
		);
	}

	/**
	 * A stack field as saved by the product form, a CSV import or the REST API: a number of 0 or more, with a dot or
	 * a comma.
	 *
	 * @param mixed $raw Stored value.
	 * @return float|null Null when empty, negative or not a number.
	 */
	private static function number( $raw ) {
		$text = is_scalar( $raw ) ? str_replace( ',', '.', trim( (string) $raw ) ) : '';
		return is_numeric( $text ) && (float) $text >= 0 ? (float) $text : null;
	}

	/**
	 * Packages that carry $qty units of a product: one row per distinct package, with how many of it.
	 * A product that does not stack, units that do not nest (no height added, or as much as a unit's height) and a
	 * fractional quantity are one row with the unit sizes and $qty as given.
	 *
	 * @param WC_Product|null $product    Product or variation.
	 * @param float           $height     Height of one unit, in cm.
	 * @param float           $weight     Weight of one unit, in kg.
	 * @param int|float       $qty        Units.
	 * @param float           $max_height Tallest stack in cm, 0 for no limit.
	 * @return array<int, array{height: float, weight: float, units: int, count: int|float}>
	 */
	public static function pieces( $product, $height, $weight, $qty, $max_height ) {
		$config = $qty < 2 || floor( (float) $qty ) !== (float) $qty ? null : self::config( $product );
		if ( null === $config || null === $config['height'] || $config['height'] >= (float) $height ) {
			return array(
				array(
					'height' => (float) $height,
					'weight' => (float) $weight,
					'units'  => 1,
					'count'  => $qty,
				),
			);
		}
		return self::stacks( (float) $height, (float) $weight, (int) $qty, $config, (float) $max_height );
	}

	/**
	 * Whether pieces() stacked any unit, rather than sending every unit on its own.
	 *
	 * @param array<int, array<string, int|float>> $pieces pieces() result.
	 * @return bool
	 */
	public static function stacked( array $pieces ) {
		return max( array_merge( array( 1 ), array_column( $pieces, 'units' ) ) ) > 1;
	}

	/**
	 * Splits $qty units into stacks: full stacks first, then one with the remaining units.
	 *
	 * @param float $height     Height of one unit, in cm.
	 * @param float $weight     Weight of one unit, in kg.
	 * @param int   $qty        Units.
	 * @param array $config     config() result.
	 * @param float $max_height Tallest stack in cm, 0 for no limit.
	 * @return array<int, array{height: float, weight: float, units: int, count: int}>
	 */
	public static function stacks( $height, $weight, $qty, array $config, $max_height ) {
		$per = self::units_per_stack( $height, $qty, $config, $max_height );
		$out = array();
		foreach ( array( array( $per, intdiv( $qty, $per ) ), array( $qty % $per, 1 ) ) as list( $units, $count ) ) {
			if ( $units < 1 || $count < 1 ) {
				continue;
			}
			$out[] = array(
				'height' => round( $height + ( $units - 1 ) * $config['height'], 2 ),
				'weight' => round( $weight + ( $units - 1 ) * ( null === $config['weight'] ? $weight : $config['weight'] ), 3 ),
				'units'  => $units,
				'count'  => $count,
			);
		}
		return $out;
	}

	/**
	 * Box that holds the stacks of one product standing side by side, in a grid as square as possible: as tall as the
	 * tallest stack, and as many units long and wide as the grid has rows and columns.
	 *
	 * @param array<string, float>                $unit   Length and width of one unit, in cm.
	 * @param array<int, array<string, int|float>> $pieces pieces() result.
	 * @return array{length: float, width: float, height: float, weight: float}
	 */
	public static function block( array $unit, array $pieces ) {
		$stacks = max( 1, (int) ceil( (float) array_sum( array_column( $pieces, 'count' ) ) ) );
		$cols   = (int) ceil( sqrt( $stacks ) );
		$rows   = (int) ceil( $stacks / $cols );
		$weight = 0.0;
		foreach ( $pieces as $piece ) {
			$weight += $piece['weight'] * $piece['count'];
		}
		return array(
			'length' => round( (float) $unit['length'] * $rows, 2 ),
			'width'  => round( (float) $unit['width'] * $cols, 2 ),
			'height' => (float) max( array_column( $pieces, 'height' ) ),
			'weight' => $weight,
		);
	}

	/**
	 * Most units in one stack: the product's maximum, and as many as fit under the maximum stack height.
	 *
	 * @param float $height     Height of one unit, in cm.
	 * @param int   $qty        Units.
	 * @param array $config     config() result.
	 * @param float $max_height Tallest stack in cm, 0 for no limit.
	 * @return int
	 */
	public static function units_per_stack( $height, $qty, array $config, $max_height ) {
		$per = $config['max'] > 0 ? min( $qty, $config['max'] ) : $qty;
		if ( $max_height > 0 && $config['height'] > 0 ) {
			$fit = $height >= $max_height ? 1 : (int) floor( ( $max_height - $height ) / $config['height'] + 1e-9 ) + 1;
			$per = min( $per, $fit );
		}
		return max( 1, $per );
	}

	/**
	 * Maximum stack height of a Frenet method instance, in cm (0: no limit), with the field's default when never saved.
	 *
	 * @param array<string, mixed> $settings Method instance settings.
	 * @return float
	 */
	public static function max_height( array $settings ) {
		return max( 0.0, (float) str_replace( ',', '.', (string) ( $settings[ self::OPTION_MAX_HEIGHT ] ?? self::DEFAULT_MAX_HEIGHT ) ) );
	}

	/**
	 * Height, weight and maximum fields, labelled in the store's units.
	 *
	 * @return array<string, array{label: string, description: string, kind: string}>
	 */
	private static function field_specs() {
		$dim = get_option( 'woocommerce_dimension_unit', 'cm' );
		$wei = get_option( 'woocommerce_weight_unit', 'kg' );
		return array(
			self::META_HEIGHT => array(
				/* translators: %s: dimension unit, such as cm */
				'label'       => sprintf( __( 'Height added per stacked unit (%s)', 'woo-shipping-gateway' ), $dim ),
				'description' => __( 'How much the package grows in height for each unit after the first. Example: a 15 cm vase that fits inside the one below and sticks out 3 cm adds 3. Empty, or as much as the product height: the units go to Frenet as usual, since stacking them without nesting saves no space.', 'woo-shipping-gateway' ),
				'kind'        => 'height',
			),
			self::META_WEIGHT => array(
				/* translators: %s: weight unit, such as kg */
				'label'       => sprintf( __( 'Weight added per stacked unit (%s)', 'woo-shipping-gateway' ), $wei ),
				'description' => __( 'Weight added for each unit after the first. Empty or 0: the product weight.', 'woo-shipping-gateway' ),
				'kind'        => 'weight',
			),
			self::META_MAX    => array(
				'label'       => __( 'Maximum units per stack', 'woo-shipping-gateway' ),
				'description' => __( 'Units above this start a new stack in the same order. Empty: no limit, besides the maximum stack height of the Frenet shipping method.', 'woo-shipping-gateway' ),
				'kind'        => 'max',
			),
		);
	}

	/**
	 * Writes one field, deleting it when empty, negative or not a number.
	 *
	 * @param WC_Product $product Product or variation.
	 * @param string     $key     Meta key.
	 * @param string     $raw     Posted value.
	 * @return bool Whether the stored value changed.
	 */
	private static function store( $product, $key, $raw ) {
		$value = self::clean( $key, trim( $raw ) );
		if ( (string) $product->get_meta( $key ) === $value ) {
			return false;
		}
		if ( '' === $value ) {
			$product->delete_meta_data( $key );
		} else {
			$product->update_meta_data( $key, $value );
		}
		return true;
	}

	/**
	 * Value to store for a field: "yes" for the checkbox, a whole number above 0 for the maximum, a decimal of 0 or
	 * more for the height, above 0 for the weight, typed with a dot or a comma, or '' to delete it.
	 *
	 * @param string $key Meta key.
	 * @param string $raw Posted value.
	 * @return string
	 */
	private static function clean( $key, $raw ) {
		if ( '' === $raw ) {
			return '';
		}
		if ( self::META_ENABLED === $key ) {
			return 'yes';
		}
		if ( self::META_MAX === $key ) {
			return is_numeric( $raw ) && (int) $raw > 0 ? (string) (int) $raw : '';
		}
		$number = str_replace( ',', '.', $raw );
		if ( ! is_numeric( $number ) ) {
			return '';
		}
		$least = self::META_WEIGHT === $key ? (float) $number > 0 : (float) $number >= 0;
		return $least ? wc_format_decimal( (float) $number ) : '';
	}
}
