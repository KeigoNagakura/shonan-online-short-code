<?php
// Run via local wp eval-file. Only connection-local temporary tables receive test data.
use ShonanOnline\ShortCode\Packing\Admin;
use ShonanOnline\ShortCode\Packing\Settings;

global $wpdb;
if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() ) {
	throw new RuntimeException( 'Requires local WP-CLI without persistent cache.' );
}
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admins[0] );
$original = $wpdb->prefix;
$prefix   = 'packing_test_' . bin2hex( random_bytes( 5 ) ) . '_';
$request  = $_POST;
$id       = 1900000001;
if ( get_post( $id ) ) {
	throw new RuntimeException( 'Fixture ID already in use.' );
}
foreach ( array( 'so_short_code', 'sosc_packing_products', 'sosc_packing_skus', 'sosc_packing_logs' ) as $table ) {
	if ( false === $wpdb->query( "CREATE TEMPORARY TABLE {$prefix}{$table} LIKE {$original}{$table}" ) ) {
		throw new RuntimeException( 'Cannot isolate packing tables.' );
	}
}
if ( false === $wpdb->query( "CREATE TEMPORARY TABLE {$prefix}usces_skus (meta_id INT, post_id INT, code TEXT, name TEXT, weight INT, sort INT)" )
	|| ! $wpdb->query( "INSERT INTO {$prefix}usces_skus VALUES (7, $id, 'TEST', 'Small', 100, 1)" ) ) {
	throw new RuntimeException( 'Cannot create SKU fixture.' );
}
$item = new WP_Post( (object) array( 'ID' => $id, 'post_type' => 'post', 'post_mime_type' => 'item', 'post_author' => get_current_user_id(), 'post_status' => 'draft' ) );
wp_cache_add( $id, $item, 'posts' );
try {
	$wpdb->prefix = $prefix;
	$features = array( 'use_weight' => '重量', 'use_cool' => 'クール便必須', 'use_keep_flat' => '天地固定', 'use_margin' => 'マージン' );
	for ( $mask = 0; $mask < 16; ++$mask ) {
		$bit = 1;
		foreach ( $features as $key => $label ) {
			sosc_set_value( Settings::key( $key ), $mask & $bit ? '1' : '0' );
			$bit <<= 1;
		}
		ob_start();
		Admin::product_box( $item );
		$view = ob_get_clean();
		$bit = 1;
		foreach ( $features as $label ) {
			if ( (bool) ( $mask & $bit ) !== str_contains( $view, $label ) ) {
				throw new RuntimeException( "Visibility mismatch for $label at mask $mask" );
			}
			$bit <<= 1;
		}
		$columns = 4 + ( $mask & 1 ? 1 : 0 ) + ( $mask & 8 ? 2 : 0 );
		if ( $columns !== substr_count( $view, '<th ' ) || $columns !== substr_count( $view, '<td>' ) ) {
			throw new RuntimeException( "Column mismatch at mask $mask" );
		}
	}
	$_POST = array(
		'sosc_packing_product_nonce' => wp_create_nonce( 'sosc_packing_product_' . $id ),
		'sosc_packing_cool' => '1',
		'sosc_packing_flat' => '1',
		'sosc_packing_skus' => array( 7 => array( 'width' => '123', 'length' => '45', 'depth' => '67', 'margin_required' => '1', 'margin' => '8' ) ),
	);
	Admin::save_product_box( $id, $item );
	ob_start();
	Admin::product_box( $item );
	$html = ob_get_clean();
	foreach ( array( 'width' => 123, 'length' => 45, 'depth' => 67, 'margin' => 8 ) as $key => $value ) {
		if ( ! str_contains( $html, 'name="sosc_packing_skus[7][' . $key . ']" value="' . $value . '"' ) ) {
			throw new RuntimeException( 'Missing saved ' . $key );
		}
	}
	if ( str_contains( $html, 'sosc_packing_change_reason' ) || 3 !== substr_count( $html, 'checked=' ) ) {
		throw new RuntimeException( 'Unexpected product controls.' );
	}
	Admin::save_product_box( $id, $item );
	if ( 2 !== Settings::revision() || 1 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}sosc_packing_logs" ) ) {
		throw new RuntimeException( 'Unexpected revision or log count.' );
	}
	$_POST['sosc_packing_skus'][7]['width'] = '321';
	Admin::save_product_box( $id, $item );
	if ( 321 !== (int) $wpdb->get_var( "SELECT width FROM {$prefix}sosc_packing_skus" ) ) {
		throw new RuntimeException( 'SKU update failed.' );
	}
	unset( $_POST['sosc_packing_flat'] );
	Admin::save_product_box( $id, $item );
	if ( '0' !== $wpdb->get_var( "SELECT keep_flat FROM {$prefix}sosc_packing_products" ) || 4 !== Settings::revision() ) {
		throw new RuntimeException( 'Product update failed.' );
	}
	if ( preg_match( '/<input[^>]*id="sosc-packing-sku-7-margin"[^>]*disabled/', $html ) ) {
		throw new RuntimeException( 'Required margin was disabled.' );
	}
	sosc_set_value( Settings::key( 'use_margin' ), '0' );
	ob_start();
	Admin::product_box( $item );
	$hidden = ob_get_clean();
	if ( str_contains( $hidden, 'マージン' ) || str_contains( $hidden, 'margin' )
		|| ! str_contains( $hidden, '重量(g)' ) || ! str_contains( $hidden, 'sosc_packing_skus[7][width]' ) ) {
		throw new RuntimeException( 'Unexpected columns with global margin off.' );
	}
	// A page opened before the global switch changed must not overwrite stored margins.
	$_POST['sosc_packing_skus'][7]['margin'] = '99';
	Admin::save_product_box( $id, $item );
	unset( $_POST['sosc_packing_skus'][7]['margin_required'], $_POST['sosc_packing_skus'][7]['margin'] );
	$_POST['sosc_packing_skus'][7]['width'] = '9999';
	Admin::save_product_box( $id, $item );
	sosc_set_value( Settings::key( 'use_margin' ), '1' );
	ob_start();
	Admin::product_box( $item );
	$restored = ob_get_clean();
	if ( ! str_contains( $restored, 'name="sosc_packing_skus[7][margin]" value="8"' )
		|| ! str_contains( $restored, 'name="sosc_packing_skus[7][width]" value="9999"' )
		|| ! preg_match( '/<input[^>]*name="sosc_packing_skus\[7\]\[margin_required\]"[^>]*checked/', $restored )
		|| 5 !== Settings::revision() ) {
		throw new RuntimeException( 'Hidden margin or updated dimension was lost.' );
	}
	// Disabled number fields and unchecked checkboxes are omitted by browsers.
	unset( $_POST['sosc_packing_skus'][7]['margin_required'], $_POST['sosc_packing_skus'][7]['margin'] );
	Admin::save_product_box( $id, $item );
	ob_start();
	Admin::product_box( $item );
	$html = ob_get_clean();
	if ( ! preg_match( '/<input[^>]*id="sosc-packing-sku-7-margin"[^>]*value="0"[^>]*disabled/', $html )
		|| '0' !== $wpdb->get_var( "SELECT margin_required FROM {$prefix}sosc_packing_skus" ) || 6 !== Settings::revision() ) {
		throw new RuntimeException( 'Disabling margin failed.' );
	}
	$_POST['sosc_packing_flat'] = '1';
	Admin::save_product_box( $id, $item );
	foreach ( $features as $key => $label ) {
		sosc_set_value( Settings::key( $key ), '0' );
	}
	unset( $_POST['sosc_packing_flat'], $_POST['sosc_packing_cool'] );
	$_POST['sosc_packing_skus'][7]['width'] = '135';
	Admin::save_product_box( $id, $item );
	foreach ( $features as $key => $label ) {
		sosc_set_value( Settings::key( $key ), '1' );
	}
	// An old tab still lacks all checkboxes even though a second tab enabled them.
	$_POST['sosc_packing_controls'] = '';
	Admin::save_product_box( $id, $item );
	ob_start();
	Admin::product_box( $item );
	$visible = ob_get_clean();
	if ( 2 !== substr_count( $visible, 'checked=' ) || ! str_contains( $visible, '[width]" value="135"' ) || ! str_contains( $visible, '[weight]" value="100"' ) ) {
		throw new RuntimeException( 'Hidden product settings were lost.' );
	}
	echo "Packing product save and redisplay: passed\n";
} finally {
	$wpdb->prefix = $original;
	$_POST = $request;
	wp_cache_delete( $id, 'posts' );
}
