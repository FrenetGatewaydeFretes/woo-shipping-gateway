<?php
/**
 * CPF and CNPJ check digits.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Validates a CPF or a CNPJ (numeric or alphanumeric, the format of July 2026) by its check digits. Pure.
 */
class WC_Frenet_Br_Document {

	/**
	 * Whether the typed value is a CPF or a CNPJ with valid check digits.
	 *
	 * @param string $raw Typed document, with or without punctuation.
	 * @return bool
	 */
	public static function is_valid( $raw ) {
		$document = WC_Frenet_Labels_Payload::document( $raw );
		if ( preg_match( '/^\d{11}$/', $document ) ) {
			return self::cpf( $document );
		}
		if ( preg_match( '/^[0-9A-Z]{12}\d{2}$/', $document ) ) {
			return self::cnpj( $document );
		}
		return false;
	}

	/**
	 * Whether the typed value has the size of a CNPJ.
	 *
	 * @param string $raw Typed document.
	 * @return bool
	 */
	public static function is_company( $raw ) {
		return 14 === strlen( WC_Frenet_Labels_Payload::document( $raw ) );
	}

	/**
	 * CPF check digits.
	 *
	 * @param string $cpf 11 digits.
	 * @return bool
	 */
	private static function cpf( $cpf ) {
		if ( preg_match( '/^(\d)\1{10}$/', $cpf ) ) {
			return false;
		}
		for ( $size = 9; $size < 11; $size++ ) {
			$sum = 0;
			for ( $i = 0; $i < $size; $i++ ) {
				$sum += (int) $cpf[ $i ] * ( $size + 1 - $i );
			}
			if ( (int) $cpf[ $size ] !== ( 10 * $sum ) % 11 % 10 ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * CNPJ check digits; letters count as their ASCII code minus 48.
	 *
	 * @param string $cnpj 12 letters or digits and 2 digits.
	 * @return bool
	 */
	private static function cnpj( $cnpj ) {
		if ( preg_match( '/^(\d)\1{13}$/', $cnpj ) ) {
			return false;
		}
		for ( $size = 12; $size < 14; $size++ ) {
			$sum    = 0;
			$weight = 2;
			for ( $i = $size - 1; $i >= 0; $i-- ) {
				$sum   += ( ord( $cnpj[ $i ] ) - 48 ) * $weight;
				$weight = 9 === $weight ? 2 : $weight + 1;
			}
			$rest = $sum % 11;
			if ( (int) $cnpj[ $size ] !== ( $rest < 2 ? 0 : 11 - $rest ) ) {
				return false;
			}
		}
		return true;
	}
}
