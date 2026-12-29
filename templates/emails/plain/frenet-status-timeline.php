<?php
/**
 * Delivery timeline of the shipping status e-mails (plain text).
 *
 * @package woo-shipping-gateway
 * @version 3.2.0
 * @var array $steps Steps: label, icon (address) and state (done, todo or alert); none before the order is posted.
 */

defined( 'ABSPATH' ) || exit;

if ( empty( $steps ) ) {
	return;
}

$frenet_mark = array(
	'done'  => '[x]',
	'alert' => '[!]',
);
foreach ( $steps as $frenet_step ) {
	echo esc_html( ( $frenet_mark[ $frenet_step['state'] ] ?? '[ ]' ) . ' ' . $frenet_step['label'] ) . "\n";
}
echo "\n";
