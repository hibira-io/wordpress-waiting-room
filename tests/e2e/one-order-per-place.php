<?php
/**
 * "Each place in line can check out once", against a real WooCommerce, for
 * both ways WooCommerce stores orders. Run it once with each:
 *
 *   wp option update woocommerce_custom_orders_table_enabled yes   # then no
 *   wp eval-file tests/e2e/one-order-per-place.php
 *
 * Needs this plugin active and cash on delivery turned on. Use a throwaway
 * site: it creates orders (and deletes them again).
 *
 * @package Hibira_Waiting_Room
 */

$hibira_wr_failed = 0;
$check            = function ( $what, $ok ) use ( &$hibira_wr_failed ) {
	echo ( $ok ? 'ok - ' : 'FAIL - ' ) . $what . "\n";
	$hibira_wr_failed += $ok ? 0 : 1;
};
foreach ( array(
	'app_id'        => 'wp-local',
	'key'           => 'wp-local-key',
	'secret'        => 'wp-local-secret-0123456789abcdef',
	'enabled'       => 'yes',
	'once_per_pass' => 'yes',
) as $name => $value ) {
	add_filter(
		'pre_option_hibira_wr_' . $name,
		function () use ( $value ) {
			return $value;
		}
	);
}
add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
add_filter( 'pre_wp_mail', '__return_true' );
wp_set_current_user( 0 );
wc_load_cart();

$orders  = array();
$address = array(
	'first_name' => 'Mei',
	'last_name'  => 'Lin',
	'address_1'  => '1 Market St',
	'city'       => 'Singapore',
	'postcode'   => '018989',
	'country'    => 'SG',
	'email'      => 'shopper@example.com',
	'phone'      => '61234567',
);
$order   = function ( $ticket, $status ) use ( &$orders, $address ) {
	$o   = wc_create_order();
	$fee = new WC_Order_Item_Fee();
	$fee->set_name( 'Drop' );
	$fee->set_total( '10' );
	$o->add_item( $fee );
	$o->set_address( $address );
	if ( '' !== $ticket ) {
		$o->update_meta_data( '_hibira_wr_ticket', $ticket );
	}
	$o->calculate_totals();
	$o->set_status( $status );
	$o->save();
	$orders[] = $o;
	return $o;
};
$pay     = function ( $o ) use ( $address ) {
	$req = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $o->get_id() );
	foreach ( array(
		'key'              => $o->get_order_key(),
		'billing_email'    => 'shopper@example.com',
		'billing_address'  => $address,
		'shipping_address' => array_diff_key( $address, array( 'email' => 1 ) ),
		'payment_method'   => 'cod',
	) as $k => $v ) {
		$req->set_param( $k, $v );
	}
	$res = rest_do_request( $req );
	return array( $res->get_status(), wp_json_encode( $res->get_data() ), wc_get_order( $o->get_id() )->get_status() );
};
$notices = function ( $o ) {
	wc_clear_notices();
	do_action( 'woocommerce_before_pay_action', $o ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
	$count = wc_notice_count( 'error' );
	wc_clear_notices();
	return $count;
};

echo 'High-Performance Order Storage: ' . esc_html( get_option( 'woocommerce_custom_orders_table_enabled' ) ) . "\n";
$mine   = 'place-' . uniqid();
$theirs = 'place-' . uniqid();
$order( '', 'processing' );
$order( $theirs, 'processing' );
$check( 'other paid orders do not use up this place', ! Hibira_WR_Checkout::ticket_used( $mine ) );
$check( 'a place with a paid order is used', Hibira_WR_Checkout::ticket_used( $theirs ) );

$first  = $order( $mine, 'pending' );
$second = $order( $mine, 'pending' );
$third  = $order( $mine, 'pending' );
$check( 'an unpaid order leaves the place free to retry', ! Hibira_WR_Checkout::ticket_used( $mine ) && 0 === $notices( $first ) );

$out = $pay( $first );
$check( 'the first order can be paid (' . $out[0] . ', ' . $out[2] . ')', 200 === $out[0] && 'processing' === $out[2] );
$out = $pay( $second );
$check( 'a second order with the same place cannot, Store API (' . $out[0] . ', ' . $out[2] . ')', 403 === $out[0] && 'pending' === $out[2] && false !== strpos( $out[1], 'hibira_waiting_room' ) );
$check( 'a third order with the same place cannot, order-pay page', 1 === $notices( $third ) );
$out = $pay( $order( '', 'pending' ) );
$check( 'an order without a place in line can still be paid (' . $out[0] . ', ' . $out[2] . ')', 200 === $out[0] && 'processing' === $out[2] );

foreach ( $orders as $o ) {
	wc_get_order( $o->get_id() )->delete( true );
}
echo $hibira_wr_failed ? "FAILED\n" : "all passed\n";
exit( $hibira_wr_failed ? 1 : 0 );
