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
$free_reduced_cases = array( 'tax_snapshot_free', 'tax_snapshot_free_missing_rate', 'tax_snapshot_free_no_store_rate' );
$saved_tax_cases = array( 'tax_saved_amounts', 'tax_saved_amounts_conflict' );
$saved_subtotal_cases = array_merge( array( 'tax_saved_subtotals', 'tax_saved_subtotals_conflict', 'tax_saved_inclusive_conflict', 'tax_saved_subtotal_malformed', 'tax_saved_discount_malformed' ), $saved_tax_cases );
$tax_cases = array_merge( array( 'tax_snapshot', 'tax_snapshot_missing', 'tax_snapshot_conflict', 'tax_snapshot_reduced_fractional' ), $free_reduced_cases, $saved_subtotal_cases );
$delivery_cases = array( 'delivery', 'delivery_separate', 'delivery_international', 'delivery_address_only', 'delivery_custom_recipient', 'delivery_literal_recipient', 'delivery_shipping_date', 'delivery_no_shipping_date', 'delivery_invalid_shipping_date' );
$stamp_cases = array( 'stamp_wide', 'stamp_exif', 'stamp_alpha' );
if ( ! in_array( $case, array_merge( $tax_cases, $delivery_cases, $stamp_cases, array( 'estimate', 'receipt', 'long', 'blank_lines', 'nested', 'literal_options', 'literal_sku', 'inclusive', 'column_limits', 'large_column_values', 'long_order_number', 'many', 'many_long_order_number', 'summary_page_break', 'literal_order_number', 'adjusted_tax', 'legacy_condition', 'legacy_rate', 'legacy_rate_fractional', 'legacy_rate_negative', 'legacy_rounding', 'legacy_target', 'partial_details', 'stamp_corrupt' ) ), true )
	|| ! $path || '.pdf' !== substr( $path, -4 ) || file_exists( $path ) ) {
	throw new RuntimeException( 'Expected a supported case and an unused PDF output path.' );
}
global $usces;
$usces->options['system']['pdf_delivery'] = 'delivery_separate' === $case ? 0 : 1;
$usces->options['system']['addressform'] = 'delivery_international' === $case ? 'US' : 'JP';
$usces->options['address1'] = '販売者専用住所';
$usces->options['tel_number'] = '0466-00-3333';
$order_number = '00000000';
if ( in_array( $case, array( 'long_order_number', 'many_long_order_number' ), true ) ) {
	$order_number = str_repeat( 'AB12345678', 10 );
	add_filter( 'pre_option_blogname', static function () { return '印字重複検証サイト名'; } );
} elseif ( 'literal_order_number' === $case ) {
	$order_number = 'WEB&amp;001';
}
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
		'tax_rate' => 10, 'tax_rate_reduced' => 8, 'tax_method' => 'cutting', 'display_mode' => 'Normal', 'applicable_taxrate' => 'standard',
	),
	'order'     => array(
		'ID' => 0, 'date' => '2026-12-14', 'item_total_price' => 1100, 'discount' => 0,
		'shipping_charge' => 0, 'cod_fee' => 0, 'usedpoint' => 0, 'tax' => 0,
		'total_full_price' => 1100, 'payment_name' => '銀行振込',
	),
);
if ( 'stamp_corrupt' === $case ) {
	$stamp = tempnam( sys_get_temp_dir(), 'sosc-layout-stamp-' );
	if ( false === $stamp ) {
		throw new RuntimeException( 'Could not create corrupt stamp fixture.' );
	}
	try {
		ob_start();
		imagepng( imagecreatetruecolor( 80, 80 ) );
		$png = ob_get_clean();
		$corrupt_cases = array(
			'The stamp image data is invalid or exceeds the document limits.' => "\x89PNG\r\n\x1a\ntruncated data",
			'The stamp image data could not be decoded.' => substr( $png, 0, 33 ),
		);
		foreach ( $corrupt_cases as $expected => $bytes ) {
			if ( false === file_put_contents( $stamp, $bytes ) ) {
				throw new RuntimeException( 'Could not write corrupt stamp fixture.' );
			}
			try {
				ShonanOnline\ShortCode\Documents\PdfTemplate::render( $data, 'bill', '', '', $stamp, '00000000' );
			} catch ( RuntimeException $error ) {
				if ( $expected !== $error->getMessage() || ! is_file( $stamp ) ) {
					throw $error;
				}
				continue;
			}
			throw new RuntimeException( 'Expected the corrupt stamp to prevent PDF generation.' );
		}
		echo "Corrupt stamps were rejected and their sources were preserved.\n";
		return;
	} finally {
		if ( is_file( $stamp ) ) {
			unlink( $stamp );
		}
	}
} elseif ( 'long' === $case ) {
	$lines = array();
	for ( $line = 1; $line <= 150; ++$line ) {
		$lines[] = sprintf( 'LINE%03d ', $line ) . str_repeat( '検証', 22 );
	}
	$data->cart[0]['options'] = array( '商品メッセージ' => implode( "\n", $lines ) );
} elseif ( 'nested' === $case ) {
	$data->cart[0]['options'] = array( '配送メモ' => serialize( array( '通常', array( '追加', '最終' ) ) ) );
} elseif ( 'literal_options' === $case ) {
	$data->cart[0]['options'] = array(
		'A+B' => 'CODE%20X',
		'割引メモ' => serialize( array( '10%25', 'C++' ) ),
		'文字メモ' => '&lt;TEST&gt; &amp; Co.',
	);
} elseif ( 'literal_sku' === $case ) {
	$data->cart[1] = array_replace( $data->cart[0], array( 'sku_code' => 'SKU&001', 'item_name' => '照合用商品 A&B', 'sku_name' => '仕様 X&Y' ) );
	$data->cart[0]['sku_code'] = 'SKU&amp;001';
	$data->cart[0]['item_name'] = '検証用標準明細 A&amp;B';
	$data->cart[0]['sku_name'] = '仕様 X&amp;Y';
	$data->order['item_total_price'] = 2200;
	$data->order['total_full_price'] = 2200;
} elseif ( 'blank_lines' === $case ) {
	$data->cart[0]['options'] = array( '商品メッセージ' => "一行目\r\n二行目\n三行目" );
} elseif ( in_array( $case, array( 'column_limits', 'large_column_values' ), true ) ) {
	$large_values = 'large_column_values' === $case;
	$data->cart[1] = array_replace( $data->cart[0], array(
		'item_name' => '金額桁数検証', 'sku_code' => 'TEST-102', 'price' => 41841, 'quantity' => $large_values ? 240 : 239,
	) );
	$data->cart[0]['price'] = $large_values ? 1000000 : 999999;
	$data->order['item_total_price'] = $data->cart[0]['price'] + $data->cart[1]['price'] * $data->cart[1]['quantity'];
	$data->order['total_full_price'] = $data->order['item_total_price'];
} elseif ( in_array( $case, array( 'many', 'many_long_order_number', 'summary_page_break', 'literal_order_number' ), true ) ) {
	$base = $data->cart[0];
	$data->cart = array();
	$line_count = in_array( $case, array( 'summary_page_break', 'literal_order_number' ), true ) ? 11 : 81;
	for ( $line = 1; $line <= $line_count; ++$line ) {
		$data->cart[] = array_replace( $base, array( 'item_name' => sprintf( '検証明細%03d', $line ) ) );
	}
	$data->order['item_total_price'] = $base['price'] * $line_count;
	$data->order['total_full_price'] = $data->order['item_total_price'];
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
} elseif ( 'legacy_rate_fractional' === $case ) {
	$data->condition['tax_rate'] = '10.5';
} elseif ( 'legacy_rate_negative' === $case ) {
	$data->condition['tax_rate'] = -100;
} elseif ( 'legacy_rounding' === $case ) {
	unset( $data->condition['tax_method'] );
	$usces->options['tax_method'] = 'bring';
	$data->cart[0]['price'] = 1000;
	$data->order['item_total_price'] = 1000;
	$data->order['total_full_price'] = 1000;
} elseif ( 'legacy_target' === $case ) {
	unset( $data->condition['tax_target'] );
	$usces->options['tax_target'] = 'all';
	$data->order['shipping_charge'] = 220;
	$data->order['total_full_price'] = 1320;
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
} elseif ( 'delivery_shipping_date' === $case ) {
	$data->order['delidue_date'] = '2026-12-30';
} elseif ( 'delivery_no_shipping_date' === $case ) {
	$data->order['delidue_date'] = '#none#';
} elseif ( 'delivery_invalid_shipping_date' === $case ) {
	$data->order['delidue_date'] = '2026-02-30';
} elseif ( in_array( $case, $tax_cases, true ) ) {
	$data->condition['applicable_taxrate'] = 'reduced';
	if ( 'tax_snapshot_reduced_fractional' === $case ) {
		$data->condition['tax_rate_reduced'] = '8.5';
	}
	$price = in_array( $case, $free_reduced_cases, true ) ? 0 : 1080;
	$data->cart[0]['price'] = $price;
	$data->order['item_total_price'] = $price;
	$data->order['total_full_price'] = $price;
	if ( in_array( $case, $saved_subtotal_cases, true ) ) {
		$data->order['shipping_charge'] = 550;
		$data->order['total_full_price'] += 550;
	}
	if ( in_array( $case, $saved_tax_cases, true ) ) {
		$data->condition['tax_mode'] = 'exclude';
		$data->order['tax'] = 141;
		$data->order['total_full_price'] += $data->order['tax'];
	}
	if ( 'tax_snapshot_free_missing_rate' === $case ) {
		unset( $data->condition['tax_rate_reduced'] );
		$usces->options['tax_rate_reduced'] = 7;
	} elseif ( 'tax_snapshot_free_no_store_rate' === $case ) {
		unset( $data->condition['tax_rate_reduced'], $usces->options['tax_rate_reduced'] );
	}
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
$stamp = null;
$webp_conversion = null;
$upload_rotation = null;
try {
	if ( in_array( $case, $stamp_cases, true ) ) {
		$usces->options['company_name'] = '印影検証株式会社';
		add_filter( 'pre_option_blogname', static function () {
			return str_repeat( '折り返す店舗名', 15 );
		} );
		$stamp = tempnam( sys_get_temp_dir(), 'sosc-layout-stamp-' );
		$image = 'stamp_wide' === $case ? imagecreatetruecolor( 2000, 1 ) : imagecreatetruecolor( 240, 120 );
		if ( false === $stamp ) {
			throw new RuntimeException( 'Could not create fixture stamp.' );
		}
		if ( 'stamp_alpha' === $case ) {
			imagealphablending( $image, false );
			imagesavealpha( $image, true );
			imagefill( $image, 0, 0, imagecolorallocatealpha( $image, 255, 255, 255, 127 ) );
			imagefilledrectangle( $image, 40, 20, 200, 100, imagecolorallocatealpha( $image, 180, 0, 0, 40 ) );
			$written = imagepng( $image, $stamp );
		} else {
			$written = imagejpeg( $image, $stamp );
		}
		if ( ! $written ) {
			throw new RuntimeException( 'Could not write fixture stamp.' );
		}
		if ( 'stamp_exif' === $case ) {
			// EXIF Orientation 6 rotates the stored landscape pixels into a portrait.
			$exif = "Exif\0\0II" . pack( 'vVv', 42, 8, 1 ) . pack( 'vvVvvV', 274, 3, 1, 6, 0, 0 );
			$jpeg = file_get_contents( $stamp );
			if ( false === file_put_contents( $stamp, substr( $jpeg, 0, 2 ) . "\xff\xe1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 ) ) ) {
				throw new RuntimeException( 'Could not write fixture orientation.' );
			}
			$webp_conversion = static function ( $formats ) {
				$formats['image/jpeg'] = 'image/webp';
				return $formats;
			};
			add_filter( 'image_editor_output_format', $webp_conversion );
			$upload_rotation = static function () {
				return 1;
			};
			add_filter( 'wp_image_maybe_exif_rotate', $upload_rotation );
		}
		$stamp_hash = hash_file( 'sha256', $stamp );
	}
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
		if ( 'tax_snapshot_reduced_fractional' === $case ) {
			$saved_rate = '8.5';
		}
		if ( in_array( $case, $free_reduced_cases, true ) ) {
			$saved_rate = '';
		}
		if ( 'tax_snapshot_missing' !== $case && 1 !== $wpdb->insert( $table, array( 'cart_id' => $cart_id, 'meta_type' => 'taxrate', 'meta_key' => 'reduced', 'meta_value' => $saved_rate ) ) ) {
			throw new RuntimeException( 'Could not create saved tax category.' );
		}
		$data->cart[0]['cart_id'] = $cart_id;
		$data->cart[0]['post_id'] = $cart_id;
		if ( in_array( $case, $saved_subtotal_cases, true ) ) {
			$order_meta = $wpdb->prefix . 'usces_order_meta';
			$order_table = $wpdb->prefix . 'usces_order';
			if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$order_table} WHERE ID=%d LIMIT 1", $cart_id ) )
				|| $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$order_meta} WHERE order_id=%d LIMIT 1", $cart_id ) ) ) {
				throw new RuntimeException( 'Could not isolate saved order subtotal fixture.' );
			}
			$data->order['ID'] = $cart_id;
			$standard_subtotal = 'tax_saved_subtotals_conflict' === $case ? 650 : 550;
			$metadata = array(
				'subtotal_standard' => 'tax_saved_subtotal_malformed' === $case ? '550円' : $standard_subtotal,
				'subtotal_reduced'  => 1630 - $standard_subtotal,
				'discount_standard' => 0,
				'discount_reduced'  => 'tax_saved_discount_malformed' === $case ? '不明' : 0,
			);
			if ( in_array( $case, $saved_tax_cases, true ) ) {
				$metadata['tax_standard'] = 'tax_saved_amounts_conflict' === $case ? 0 : 55;
				$metadata['tax_reduced'] = $data->order['tax'] - $metadata['tax_standard'];
			} else {
				$metadata['tax_standard'] = 'tax_saved_inclusive_conflict' === $case ? 55 : 0;
				$metadata['tax_reduced'] = 'tax_saved_inclusive_conflict' === $case ? 86 : 0;
			}
			foreach ( $metadata as $key => $value ) {
				if ( 1 !== $wpdb->insert( $order_meta, array( 'order_id' => $cart_id, 'meta_key' => $key, 'meta_value' => $value ) ) ) {
					throw new RuntimeException( 'Could not create saved order subtotal fixture.' );
				}
			}
		}
	}
	$company = 'delivery_custom_recipient' === $case ? '指定会社' : '';
	$name = 'delivery_custom_recipient' === $case ? '指定名' : '';
	if ( 'delivery_literal_recipient' === $case ) {
		$company = 'A &amp; B';
		$name = 'TEST &lt;X&gt;';
	}
	$pdf = ShonanOnline\ShortCode\Documents\PdfTemplate::render( $data, $type, $company, $name, $stamp, $order_number );
	if ( $stamp && ( ! is_file( $stamp ) || hash_file( 'sha256', $stamp ) !== $stamp_hash ) ) {
		throw new RuntimeException( 'Rendering changed or removed the source stamp.' );
	}
	if ( $webp_conversion && ( false === strpos( $pdf, '/DCTDecode' )
		|| 'image/webp' !== ( wp_get_image_editor_output_format( 'upload.jpg', 'image/jpeg' )['image/jpeg'] ?? null ) ) ) {
		throw new RuntimeException( 'The PDF stamp must stay JPEG without changing the media conversion policy.' );
	}
	if ( $upload_rotation && 1 !== apply_filters( 'wp_image_maybe_exif_rotate', 6, 'upload.jpg' ) ) {
		throw new RuntimeException( 'The PDF stamp must not change the upload rotation policy.' );
	}
} finally {
	if ( $upload_rotation ) {
		remove_filter( 'wp_image_maybe_exif_rotate', $upload_rotation );
	}
	if ( $webp_conversion ) {
		remove_filter( 'image_editor_output_format', $webp_conversion );
	}
	if ( $stamp && is_file( $stamp ) ) {
		unlink( $stamp );
	}
	if ( $transaction ) {
		$wpdb->query( 'ROLLBACK' );
	}
	restore_error_handler();
}
if ( 0 !== strpos( $pdf, '%PDF-' ) || false === file_put_contents( $path, $pdf ) ) {
	throw new RuntimeException( 'Could not write fixture PDF.' );
}
