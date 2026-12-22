<?php
/**
 * E-mail of the "Out for delivery" Frenet status.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * A class of its own, so the WooCommerce e-mail preview tells this e-mail apart from the other statuses.
 */
class WC_Frenet_Email_Status_Delivering extends WC_Frenet_Email_Status {}
