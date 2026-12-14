<?php
// Run after documents-fixture.php create: wp eval-file /tmp/documents-multipage-fixture.php 81
// After expansion: wp eval-file /tmp/documents-multipage-fixture.php reduced
global $wpdb;
$mode = $args[0] ?? '';
$count = ctype_digit( (string) $mode ) ? (int) $mode : 0;
if ( 'reduced' !== $mode && ( $count < 2 || $count > 100 ) ) {
	WP_CLI::error( 'Expected 2..100 cart rows.' );
}
$marker = 'sosc-documents-fixture-20261020';
$email  = 'documents-fixture-20261020@example.invalid';
$orders = $wpdb->get_results( $wpdb->prepare( "SELECT ID FROM {$wpdb->prefix}usces_order WHERE order_email = %s AND order_note = %s", $email, $marker ) );
if ( 1 !== count( $orders ) ) {
	WP_CLI::error( 'Expected exactly one owned fixture order.' );
}
$order_id = (int) $orders[0]->ID;
$owner = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->prefix}usces_order_meta WHERE order_id = %d AND meta_key = %s", $order_id, '_sosc_documents_fixture' ) );
if ( $marker !== $owner ) {
	WP_CLI::error( 'Order ownership marker mismatch.' );
}
$table = $wpdb->prefix . 'usces_ordercart';
$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE order_id = %d ORDER BY row_index", $order_id ), ARRAY_A );
if ( 'reduced' === $mode ) {
	if ( count( $rows ) < 2 ) {
		WP_CLI::error( 'Expand the fixture before selecting reduced tax.' );
	}
	$meta = $wpdb->prefix . 'usces_ordercart_meta';
	foreach ( $rows as $row ) {
		$cart_id = (int) $row['cart_id'];
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $meta WHERE cart_id = %d AND meta_type = %s AND meta_key = %s", $cart_id, 'taxrate', 'reduced' ) );
		if ( ! $exists && false === $wpdb->insert( $meta, array( 'cart_id' => $cart_id, 'meta_type' => 'taxrate', 'meta_key' => 'reduced', 'meta_value' => '' ) ) ) {
			WP_CLI::error( 'Reduced tax marker failed at cart ' . $cart_id );
		}
	}
	$condition = array( 'tax_display' => 'activate', 'tax_target' => 'all', 'tax_mode' => 'exclude', 'tax_rate' => 10, 'tax_rate_reduced' => 8, 'applicable_taxrate' => 'reduced' );
	if ( false === $wpdb->update( $wpdb->prefix . 'usces_order', array( 'order_condition' => maybe_serialize( $condition ), 'order_tax' => 80 * count( $rows ) ), array( 'ID' => $order_id ) ) ) {
		WP_CLI::error( 'Reduced tax order update failed.' );
	}
	echo 'order=' . $order_id . ' reduced_rows=' . count( $rows ) . PHP_EOL;
	return;
}
if ( 1 !== count( $rows ) || 0 !== (int) $rows[0]['row_index'] ) {
	WP_CLI::error( 'Fixture is already expanded or modified.' );
}
$base = $rows[0];
unset( $base['cart_id'] );
for ( $index = 1; $index < $count; $index++ ) {
	$row = $base;
	$row['row_index'] = $index;
	$row['item_name'] = '帳票テスト商品' . $index;
	if ( ! $wpdb->insert( $table, $row ) ) {
		WP_CLI::error( 'Cart insertion failed at row ' . $index . ': ' . $wpdb->last_error );
	}
}
$total = 1000 * $count;
if ( false === $wpdb->update( $wpdb->prefix . 'usces_order', array( 'order_item_total_price' => $total, 'order_tax' => $total / 10 ), array( 'ID' => $order_id ) ) ) {
	WP_CLI::error( 'Order total update failed.' );
}
echo 'order=' . $order_id . ' rows=' . $count . ' total=' . $total . PHP_EOL;
