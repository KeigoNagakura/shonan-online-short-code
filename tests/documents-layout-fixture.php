<?php
/** Local render-only fixture. Run with wp eval-file and pass a case and writable PDF path. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
$case = $args[0] ?? '';
if ( 'engine_error' === $case && ! defined( 'K_TCPDF_THROW_EXCEPTION_ERROR' ) ) {
	define( 'K_TCPDF_THROW_EXCEPTION_ERROR', false );
}
require_once USCES_PLUGIN_DIR . '/pdf/tcpdf/tcpdf.php';
require_once WP_PLUGIN_DIR . '/so-short-code/documents/PdfTemplate.php';

if ( 'engine_error' === $case ) {
	$create_engine = new ReflectionMethod( ShonanOnline\ShortCode\Documents\PdfTemplate::class, 'new_pdf' );
	$create_engine->setAccessible( true );
	$engine = $create_engine->invoke( null );
	try {
		$engine->Error( 'Fixture renderer failure' );
	} catch ( RuntimeException $error ) {
		if ( 'Fixture renderer failure' !== $error->getMessage() ) {
			throw $error;
		}
		echo "PDF engine error returned to caller.\n";
		return;
	}
	throw new RuntimeException( 'Expected the rendering failure to reach the caller.' );
}

$path = $args[1] ?? '';
$tax_cases = array( 'tax_snapshot', 'tax_snapshot_missing', 'tax_snapshot_conflict' );
$delivery_cases = array( 'delivery', 'delivery_separate', 'delivery_international', 'delivery_address_only', 'delivery_custom_recipient' );
if ( ! in_array( $case, array_merge( $tax_cases, $delivery_cases, array( 'estimate', 'receipt', 'long', 'blank_lines', 'nested', 'inclusive', 'many', 'adjusted_tax', 'legacy_condition', 'legacy_rate', 'partial_details' ) ), true )
	|| ! $path || '.pdf' !== substr( $path, -4 ) || file_exists( $path ) ) {
	throw new RuntimeException( 'Expected a supported case and an unused PDF output path.' );
}
global $usces;
$usces->options['system']['pdf_delivery'] = 'delivery_separate' === $case ? 0 : 1;
$usces->options['system']['addressform'] = 'delivery_international' === $case ? 'US' : 'JP';
$usces->options['address1'] = '販売者専用住所';
$usces->options['tel_number'] = '0466-00-3333';
$data = (object) array(
	'customer'  => array( 'name1' => 'テスト購入者', 'address1' => '購入者専用住所', 'tel' => '0466-00-1111' ),
	'deliveri'  => array( 'name1' => '', 'name2' => 'テスト受取人', 'zipcode' => '251-0052', 'address1' => '配送先専用住所', 'tel' => '0466-00-2222' ),
	'cart'      => array( array(
		'cart_id'   => 0,
		'post_id'   => 0,
		'quantity'  => 1,
		'price'     => 1100,
		'cprice'    => 1100,
		'item_name' => '検証用標準明細',
		'sku_code'  => 'TEST-101',
		'sku_name'  => '通常商品',
		'options'   => array(),
	) ),
	'condition' => array(
		'tax_display' => 'activate', 'tax_target' => 'all', 'tax_mode' => 'include',
		'tax_rate' => 10, 'tax_rate_reduced' => 8, 'tax_method' => 'floor', 'display_mode' => 'Normal', 'applicable_taxrate' => 'standard',
	),
	'order'     => array(
		'ID' => 0, 'date' => '2026-12-14', 'item_total_price' => 1100, 'discount' => 0,
		'shipping_charge' => 0, 'cod_fee' => 0, 'usedpoint' => 0, 'tax' => 0,
		'total_full_price' => 1100, 'payment_name' => '銀行振込',
	),
);
if ( 'long' === $case ) {
	$lines = array();
	for ( $line = 1; $line <= 150; ++$line ) {
		$lines[] = sprintf( 'LINE%03d ', $line ) . str_repeat( '検証', 22 );
	}
	$data->cart[0]['options'] = array( '商品メッセージ' => implode( "\n", $lines ) );
} elseif ( 'nested' === $case ) {
	$data->cart[0]['options'] = array( '配送メモ' => serialize( array( '通常', array( '追加', '最終' ) ) ) );
} elseif ( 'blank_lines' === $case ) {
	$data->cart[0]['options'] = array( '商品メッセージ' => "一行目\r\n二行目\n三行目" );
} elseif ( 'many' === $case ) {
	$base = $data->cart[0];
	$data->cart = array();
	for ( $line = 1; $line <= 81; ++$line ) {
		$data->cart[] = array_replace( $base, array( 'item_name' => sprintf( '検証明細%03d', $line ) ) );
	}
	$data->order['item_total_price'] = 89100;
	$data->order['total_full_price'] = 89100;
} elseif ( 'adjusted_tax' === $case ) {
	$data->condition['tax_mode'] = 'exclude';
	$data->cart[0]['price'] = 1000;
	$data->order = array_replace( $data->order, array(
		'item_total_price' => 1000, 'discount' => -200, 'tax' => 80, 'total_full_price' => 880,
	) );
} elseif ( 'legacy_condition' === $case ) {
	unset( $data->condition['display_mode'] );
} elseif ( 'legacy_rate' === $case ) {
	unset( $data->condition['tax_rate'] );
} elseif ( 'partial_details' === $case ) {
	$data->order['item_total_price'] = 2200;
	$data->order['total_full_price'] = 2200;
} elseif ( 'delivery_international' === $case ) {
	$data->deliveri = array(
		'name1' => 'Taylor', 'name2' => 'Alex', 'zipcode' => 'A1A 1A1',
		'address1' => 'Test City', 'address2' => '12 Sample Street', 'pref' => '-- Select --', 'country' => 'Canada',
	);
} elseif ( 'delivery_address_only' === $case ) {
	unset( $data->deliveri['name2'] );
} elseif ( in_array( $case, $tax_cases, true ) ) {
	$data->condition['applicable_taxrate'] = 'reduced';
	$data->cart[0]['price'] = 1080;
	$data->order['item_total_price'] = 1080;
	$data->order['total_full_price'] = 1080;
}
$case_types = array( 'estimate' => 'mitumori', 'receipt' => 'receipt' );
$type = in_array( $case, $delivery_cases, true ) ? 'nohin' : ( $case_types[ $case ] ?? 'bill' );
set_error_handler( static function ( $severity, $message, $file, $line ) {
	if ( E_WARNING === $severity && 'tax.class.php' === basename( $file ) ) {
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
	return false;
} );
$transaction = false;
try {
	if ( in_array( $case, $tax_cases, true ) ) {
		global $wpdb;
		$table = $wpdb->prefix . 'usces_ordercart_meta';
		$sku_table = $wpdb->prefix . 'usces_skus';
		$cart_id = random_int( 1500000000, 1900000000 );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE cart_id=%d LIMIT 1", $cart_id ) )
			|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$sku_table} WHERE post_id=%d LIMIT 1", $cart_id ) )
			|| false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw new RuntimeException( 'Could not isolate tax snapshot fixture.' );
		}
		$transaction = true;
		$current_tax = 'tax_snapshot' === $case ? 'standard' : 'reduced';
		if ( 1 !== $wpdb->insert( $sku_table, array( 'post_id' => $cart_id, 'code' => 'TEST-101', 'name' => 'Tax fixture', 'price' => 1080, 'taxrate' => $current_tax ) ) ) {
			throw new RuntimeException( 'Could not create a current SKU tax configuration.' );
		}
		$current_skus = $usces->get_skus( $cart_id, 'code' );
		if ( $current_tax !== ( $current_skus['TEST-101']['taxrate'] ?? null ) ) {
			throw new RuntimeException( 'Welcart could not read the current SKU fixture.' );
		}
		$saved_rate = 'tax_snapshot_conflict' === $case ? '5' : '8';
		if ( 'tax_snapshot_missing' !== $case && 1 !== $wpdb->insert( $table, array( 'cart_id' => $cart_id, 'meta_type' => 'taxrate', 'meta_key' => 'reduced', 'meta_value' => $saved_rate ) ) ) {
			throw new RuntimeException( 'Could not create saved tax category.' );
		}
		$data->cart[0]['cart_id'] = $cart_id;
		$data->cart[0]['post_id'] = $cart_id;
	}
	$company = 'delivery_custom_recipient' === $case ? '指定会社' : '';
	$name = 'delivery_custom_recipient' === $case ? '指定名' : '';
	$pdf = ShonanOnline\ShortCode\Documents\PdfTemplate::render( $data, $type, $company, $name, null, '00000000' );
} finally {
	if ( $transaction ) {
		$wpdb->query( 'ROLLBACK' );
	}
	restore_error_handler();
}
if ( 0 !== strpos( $pdf, '%PDF-' ) || false === file_put_contents( $path, $pdf ) ) {
	throw new RuntimeException( 'Could not write fixture PDF.' );
}
