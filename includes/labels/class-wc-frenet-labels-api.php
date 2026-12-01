<?php
/**
 * HTTP client of the Frenet public and WhiteLabel APIs.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * HTTP client for the Frenet APIs used by the labels screens.
 *
 * - WhiteLabel (quote, labels, wallet, list): base URL from the settings, headers token + x-partner-token.
 *   Validated live (2026-09-30/10-01): both tokens are required together; responses are camelCase;
 *   errors carry .NET stack traces; label URLs carry the store token in base64 (p=) and are never logged.
 * - Public API (tracking, address by CEP): api.frenet.com.br with the store token.
 */
class WC_Frenet_Labels_Api {

	const PUBLIC_BASE = 'https://api.frenet.com.br';
	// Carriers, drop-off points and the store profile live on their own host (same two tokens).
	const CONFIGURATION_BASE = 'https://whitelabel-configuration.frenet.com.br/v1';

	/**
	 * Label format for this request only ('' = the one in the settings). Set by the print screen.
	 *
	 * @var string
	 */
	public static $format = '';

	/**
	 * WhiteLabel call.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path after /v1.
	 * @param mixed|null $body   JSON body.
	 * @return array<int|string, mixed>|WP_Error
	 */
	public static function whitelabel( $method, $path, $body = null ) {
		$token   = WC_Frenet_Labels_Settings::store_token();
		$partner = WC_Frenet_Labels_Settings::partner_token();
		if ( '' === $token ) {
			return new WP_Error( 'frenet_labels_tokens', __( 'Frenet labels need the store token. Check the Frenet settings.', 'woo-shipping-gateway' ) );
		}
		$format = '' !== self::$format ? self::$format : WC_Frenet_Labels_Settings::get( 'label_format' );
		return self::send(
			WC_Frenet_Labels_Settings::api_url() . $path,
			$method,
			array(
				'token'             => $token,
				'x-partner-token'   => $partner,
				// Frenet ignores "10x15" and prints A4; "A6" (105x148 mm) is its thermal 10x15 label.
				'x-printing-format' => '10x15' === $format ? 'A6' : 'A4',
			),
			$body,
			'GET' === $method ? 20 : 45
		);
	}

	/**
	 * WhiteLabel configuration call (carriers, drop-off points, default point). Validated live 2026-10-14:
	 * GET /carriers/services, GET /carriers/{code}/zipcode/{cep}/branches (404 "not found" when the carrier has
	 * no drop-off points, e.g. Correios), GET and PUT /profile/{code}/defaultbranch (404 "Unidade não encontrada"
	 * when there is none yet).
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path after /v1.
	 * @param mixed|null $body   JSON body.
	 * @return array<int|string, mixed>|WP_Error
	 */
	public static function configuration( $method, $path, $body = null ) {
		$token   = WC_Frenet_Labels_Settings::store_token();
		$partner = WC_Frenet_Labels_Settings::partner_token();
		if ( '' === $token ) {
			return new WP_Error( 'frenet_labels_tokens', __( 'Frenet labels need the store token. Check the Frenet settings.', 'woo-shipping-gateway' ) );
		}
		return self::send(
			self::CONFIGURATION_BASE . $path,
			$method,
			array(
				'token'           => $token,
				'x-partner-token' => $partner,
			),
			$body,
			20
		);
	}

	/**
	 * Every carrier service of the account for a package at Frenet's contract price, what a label costs (POST /quotes).
	 * Validated live (2026-11-20): Volumes must be a list (an object gives HTTP 400); the account's freight rules are not
	 * applied (platformShippingPrice equals shippingPrice) and disabled services come too.
	 *
	 * @param string               $to_cep Recipient CEP.
	 * @param float                $value  Declared value.
	 * @param array<string, mixed> $volume Volume with Weight, Length, Height and Width.
	 * @return array<int, array<string, mixed>>|WP_Error Services, see quote_services().
	 */
	public static function quote( $to_cep, $value, array $volume ) {
		$data = self::whitelabel(
			'POST',
			'/quotes',
			array(
				'SenderZipCode'     => (string) preg_replace( '/\D/', '', WC_Frenet_Labels_Settings::origin_cep() ),
				'RecipientZipCode'  => (string) preg_replace( '/\D/', '', (string) $to_cep ),
				'RecipientCountry'  => 'BR',
				'ShipmentItemValue' => round( (float) $value, 2 ),
				'Volumes'           => array( $volume + array( 'IsFragile' => false ) ),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		return self::quote_services( $data );
	}

	/**
	 * Services of a POST /quotes answer. Pure.
	 *
	 * @param array<int|string, mixed> $data Answer of POST /quotes.
	 * @return array<int, array{ServiceCode: string, ServiceDescription: string, Carrier: string, CarrierCode: string, ShippingPrice: mixed, DeliveryTime: int, Error: bool, Msg: string}>
	 */
	public static function quote_services( array $data ) {
		$out = array();
		foreach ( (array) ( self::field( $data, 'quotations' ) ?? array() ) as $q ) {
			if ( ! is_array( $q ) ) {
				continue;
			}
			$out[] = array(
				'ServiceCode'        => (string) ( self::field( $q, 'shippingServiceCode' ) ?? '' ),
				'ServiceDescription' => (string) ( self::field( $q, 'shippingServiceName' ) ?? '' ),
				'Carrier'            => (string) ( self::field( $q, 'carrier' ) ?? '' ),
				'CarrierCode'        => (string) ( self::field( $q, 'carrierCode' ) ?? '' ),
				'ShippingPrice'      => self::field( $q, 'shippingPrice' ) ?? self::field( $q, 'platformShippingPrice' ) ?? 0,
				'DeliveryTime'       => (int) ( self::field( $q, 'deliveryTime' ) ?? 0 ),
				'Error'              => ! empty( self::field( $q, 'error' ) ),
				'Msg'                => (string) ( self::field( $q, 'msg' ) ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * POST /tracking/trackinginfo ("ServiceDescrition" is the server's typo).
	 *
	 * @param string $service_code Frenet ServiceCode.
	 * @param string $number       Tracking number.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function tracking( $service_code, $number ) {
		return self::send(
			self::PUBLIC_BASE . '/tracking/trackinginfo',
			'POST',
			array( 'token' => WC_Frenet_Labels_Settings::store_token() ),
			array(
				'ShippingServiceCode' => (string) $service_code,
				'TrackingNumber'      => (string) $number,
			),
			10
		);
	}

	/**
	 * GET /CEP/Address/{cep}: street, district, city and state of a Brazilian postcode.
	 *
	 * @param string $cep Postcode, digits only.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function address( $cep ) {
		$token = WC_Frenet_Labels_Settings::store_token();
		if ( '' === $token ) {
			return new WP_Error( 'frenet_labels_token', __( 'Frenet token not configured in the Frenet shipping method.', 'woo-shipping-gateway' ) );
		}
		return self::send( self::PUBLIC_BASE . '/CEP/Address/' . rawurlencode( (string) $cep ), 'GET', array( 'token' => $token ), null, 5 );
	}

	/**
	 * Reads $key from a Frenet response in camelCase or PascalCase.
	 *
	 * @param array<int|string, mixed> $data Response fragment.
	 * @param int|string               $key  Key.
	 * @return mixed
	 */
	public static function field( array $data, $key ) {
		if ( array_key_exists( $key, $data ) ) {
			return $data[ $key ];
		}
		if ( is_string( $key ) && array_key_exists( ucfirst( $key ), $data ) ) {
			return $data[ ucfirst( $key ) ];
		}
		return null;
	}

	/**
	 * Which token a Frenet message refuses: 'store', 'partner' or ''. Pure.
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	public static function refused( $message ) {
		if ( false !== stripos( (string) $message, 'negado para o parceiro' ) ) {
			return 'partner';
		}
		return false !== stripos( (string) $message, 'negado para o cliente' ) ? 'store' : '';
	}

	/**
	 * Flattens a validation problem response (title + errors per field) into one line. Pure.
	 *
	 * @param array<int|string, mixed> $data Response body.
	 * @return string
	 */
	public static function validation_errors( array $data ) {
		$lines  = array();
		$errors = self::field( $data, 'errors' );
		if ( is_array( $errors ) ) {
			foreach ( $errors as $field => $messages ) {
				$text  = trim( implode( ' ', array_filter( (array) $messages, 'is_string' ) ) );
				$field = (string) preg_replace( '/^\$(\[\d+\])?\.?/', '', (string) $field );
				if ( '' !== $text ) {
					$lines[] = '' !== $field ? "{$field}: {$text}" : $text;
				}
			}
		}
		if ( $lines ) {
			return implode( ' ', $lines );
		}
		$title = self::field( $data, 'title' );
		return is_string( $title ) ? trim( $title ) : '';
	}

	/**
	 * Keeps the human part of a Frenet error and explains the known ones.
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	public static function clean_error( $message ) {
		if ( false !== stripos( $message, 'acesso negado para o parceiro' ) ) {
			return __( 'Frenet refused the partner token. Check it in the Frenet settings. Nothing was charged.', 'woo-shipping-gateway' );
		}
		if ( false !== stripos( $message, 'acesso negado para o cliente' ) ) {
			// Name the token actually in use: the one in Frenet > Settings, or else the one of the shipping method.
			return '' !== WC_Frenet_Labels_Settings::get( 'token' )
				? __( 'Frenet refused the store token. Check the client token in Frenet > Settings. Nothing was charged.', 'woo-shipping-gateway' )
				: __( 'Frenet refused the store token. Check the token of the Frenet shipping method. Nothing was charged.', 'woo-shipping-gateway' );
		}
		$message = (string) preg_replace( '/\s*-->.*$/s', '', $message );
		$message = (string) preg_replace( '/(Detalhes\s+)?identificador:\s*[0-9a-f-]{36}\s*/i', '', $message );
		return trim( $message );
	}

	/**
	 * Hides the store token Frenet embeds in label and declaration URLs (?p=...).
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function redact( $text ) {
		return (string) preg_replace( '/([?&]p=)[^&"\s]+/', '$1***', (string) $text );
	}

	/**
	 * Writes to the WooCommerce log (source "frenet-labels"), always redacted.
	 *
	 * @param string $message Message.
	 * @param string $level   WooCommerce log level (error, warning, info, debug...).
	 * @return void
	 */
	public static function log( $message, $level = 'error' ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( (string) $level, self::redact( $message ), array( 'source' => 'frenet-labels' ) );
		}
	}

	/**
	 * HTTP request with JSON in and out.
	 *
	 * @param string                $url     URL.
	 * @param string                $method  Method.
	 * @param array<string, string> $headers Extra headers.
	 * @param mixed|null            $body    JSON body.
	 * @param int                   $timeout Seconds.
	 * @return array<int|string, mixed>|WP_Error
	 */
	private static function send( $url, $method, array $headers, $body, $timeout ) {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $headers + array(
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		$res  = wp_remote_request( $url, $args );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( is_wp_error( $res ) ) {
			self::log( "Frenet {$method} {$path}: " . $res->get_error_message() );
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$raw  = (string) wp_remote_retrieve_body( $res );
		$data = json_decode( $raw, true );
		if ( $code < 200 || $code >= 300 ) {
			$msg = '';
			if ( is_array( $data ) ) {
				$msg     = (string) ( self::field( $data, 'message' ) ?? '' );
				$details = (array) ( self::field( $data, 'details' ) ?? array() );
				if ( '' === $msg && $details && is_array( $details[0] ) ) {
					$msg = (string) ( self::field( $details[0], 'message' ) ?? '' );
				}
				if ( '' === $msg ) {
					$msg = self::validation_errors( $data );
				}
			}
			$refused = self::refused( $msg );
			$msg     = '' !== $msg ? self::clean_error( $msg ) : sprintf( /* translators: %d: HTTP status */ __( 'Frenet answered HTTP %d.', 'woo-shipping-gateway' ), $code );
			self::log( "Frenet {$method} {$path} HTTP {$code}: {$msg}" );
			return new WP_Error(
				'frenet_labels_http_' . $code,
				$msg,
				array(
					'status'  => $code,
					'refused' => $refused,
				)
			);
		}
		return is_array( $data ) ? $data : array();
	}
}
