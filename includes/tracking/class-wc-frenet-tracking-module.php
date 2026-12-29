<?php
/**
 * Bootstrap of the tracking module.
 *
 * @package woo-shipping-gateway
 */

defined( 'ABSPATH' ) || exit;

/**
 * Address by CEP, automatic tracking, the Frenet status flow, bulk tracking codes and the tracking link in My Account.
 * Loaded by the labels bootstrap; every piece is switched in Frenet > Settings and none touches the quote or the
 * product simulator.
 */
require_once __DIR__ . '/class-wc-frenet-autofill.php';
require_once __DIR__ . '/class-wc-frenet-order-query.php';
require_once __DIR__ . '/class-wc-frenet-order-statuses.php';
require_once __DIR__ . '/class-wc-frenet-status-flow.php';
require_once __DIR__ . '/class-wc-frenet-after-delivery.php';
require_once __DIR__ . '/class-wc-frenet-tracking.php';
require_once __DIR__ . '/class-wc-frenet-tracking-meta.php';
require_once __DIR__ . '/class-wc-frenet-tracking-admin.php';
require_once __DIR__ . '/class-wc-frenet-tracking-account.php';

WC_Frenet_Autofill::init();
WC_Frenet_Order_Query::init();
WC_Frenet_Order_Statuses::init();
WC_Frenet_Status_Flow::init();
WC_Frenet_After_Delivery::init();
WC_Frenet_Tracking::init();
WC_Frenet_Tracking_Meta::init();
WC_Frenet_Tracking_Account::init();
if ( is_admin() ) {
	WC_Frenet_Tracking_Admin::init();
}
