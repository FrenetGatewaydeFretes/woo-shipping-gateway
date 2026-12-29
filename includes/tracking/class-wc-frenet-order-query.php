<?php
/**
 * Order queries by meta that work with both order storages (HPOS and the legacy posts one).
 *
 * @package woo-shipping-gateway
 */

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

/**
 * The legacy order storage drops "meta_query" from wc_get_orders (only HPOS supports it): there the meta conditions go
 * through a query var of our own that the woocommerce_order_data_store_cpt_get_orders_query filter turns into the
 * WP_Query meta_query.
 */
class WC_Frenet_Order_Query {

	const VAR = 'frenet_meta_query';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', array( __CLASS__, 'legacy' ), 10, 2 );
	}

	/**
	 * Orders matching the query args and the meta conditions, whatever the order storage.
	 *
	 * @param array<string, mixed>     $args Query args of wc_get_orders, without "meta_query".
	 * @param array<int|string, mixed> $meta Meta conditions, as in "meta_query".
	 * @return mixed What wc_get_orders returns for these args.
	 */
	public static function find( array $args, array $meta ) {
		$args[ self::hpos() ? 'meta_query' : self::VAR ] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- callers keep the meta conditions on indexed keys and the pages small.
		return wc_get_orders( $args );
	}

	/**
	 * Whether the orders are stored in the HPOS tables.
	 *
	 * @return bool
	 */
	public static function hpos() {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Adds our meta conditions to the WP_Query args of the legacy order storage.
	 *
	 * @param array<string, mixed> $query WP_Query args.
	 * @param array<string, mixed> $vars  Query vars given to wc_get_orders.
	 * @return array<string, mixed>
	 */
	public static function legacy( $query, $vars ) {
		if ( ! is_array( $query ) || empty( $vars[ self::VAR ] ) || ! is_array( $vars[ self::VAR ] ) ) {
			return $query;
		}
		unset( $query[ self::VAR ] );
		$query['meta_query']   = isset( $query['meta_query'] ) ? (array) $query['meta_query'] : array(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- see find().
		$query['meta_query'][] = $vars[ self::VAR ];
		return $query;
	}
}
