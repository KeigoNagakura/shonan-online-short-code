<?php
// Local WP-CLI only. All writes use connection-local tables.
use ShonanOnline\ShortCode\Packing\{Admin,Settings,Readiness};
global $wpdb, $usces;
if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() || wp_using_ext_object_cache() ) {
	throw new RuntimeException( 'Local WP-CLI without persistent cache required.' );
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'dashboard' );
$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) );
wp_set_current_user( (int) $admins[0] );
$old = array( $wpdb->prefix, $wpdb->posts, $usces, $_REQUEST, $_POST );
$prefix = 'setup_' . bin2hex( random_bytes( 5 ) ) . '_';
$check = static function ( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$sql = static function ( $query ) use ( $wpdb, $check ) {
	$check( false !== $wpdb->query( $query ), 'Temporary fixture failed.' );
};
foreach ( array( 'posts', 'so_short_code', 'sosc_packing_boxes', 'sosc_packing_skus', 'sosc_packing_products', 'sosc_packing_logs' ) as $table ) {
	$sql( "CREATE TEMPORARY TABLE {$prefix}{$table} LIKE {$wpdb->prefix}{$table}" );
}
$sql( "CREATE TEMPORARY TABLE {$prefix}usces_skus LIKE {$wpdb->prefix}usces_skus" );
$capture = static function ( $url ) {
	throw new UnexpectedValueException( $url );
};
add_filter( 'wp_redirect', $capture, -999 );
$id = 1900000123;
try {
	$wpdb->prefix = $prefix;
	$wpdb->posts = $prefix . 'posts';
	$usces = new class {
		public $options = array(
			'delivery_method' => array( array( 'id' => 0, 'name' => 'Delivery' ) ),
			'shipping_charge' => array( array( 'id' => 0, 'name' => 'Fee', 'JP' => array( 'Test' => 500 ) ) ),
		);
		public function get_delivery_method_index( $id ) { return 0 === (int) $id ? 0 : -1; }
		public function get_shipping_charge_index( $id ) { return 0 === (int) $id ? 0 : -1; }
		public function getItemDivision( $id ) { return 'shipped'; }
	};
	$sql( "INSERT INTO {$prefix}posts (ID,post_type,post_status,post_mime_type,post_title,post_content,post_excerpt,to_ping,pinged,post_content_filtered) VALUES ($id,'post','publish','item','Sample','','','','','')" );
	for ( $i = 1; $i <= 68; ++$i ) {
		$sql( "INSERT INTO {$prefix}usces_skus (meta_id,post_id,code,name,weight,sort,price,stocknum) VALUES ($i,$id,'TEST-$i','Test',0,$i,1234,42)" );
	}
	sosc_set_value( 'packing_feature_is_check', '1' );
	$input = array( 'quantity_limit' => '100', 'use_weight' => '1', 'weight_limit' => '4567', 'use_cool' => '1', 'use_margin' => '1', 'use_keep_flat' => '1' );
	$_POST = $_REQUEST = array( 'sosc_packing_action' => 'save_settings', '_wpnonce' => wp_create_nonce( 'sosc_packing_admin' ), 'packing' => $input );
	try {
		Admin::handle_actions();
		throw new RuntimeException( 'No redirect.' );
	} catch ( UnexpectedValueException $redirect ) {
		parse_str( wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
		$check( '0' === $query['sosc_error'] && str_contains( $query['sosc_notice'], '下書き' ), 'Not saved as draft.' );
	}
	$check( ! Settings::enabled() && '0' === Settings::get( 'use_weight' ) && '1' === Settings::editing()['use_weight'], 'Draft leaked into checkout.' );
	$errors = Readiness::check( Settings::draft(), $issues );
	$check( 68 === count( $issues[ $id ] ) && str_contains( $errors->get_error_message( 'sku_settings_missing' ), '68件' ), 'Missing SKU count.' );
	ob_start();
	Admin::dashboard();
	$dashboard = ob_get_clean();
	$check( str_contains( $dashboard, 'TEST-68' ) && str_contains( $dashboard, '4567' ) && ! str_contains( $dashboard, '<select required' ), 'Incomplete setup UI.' );
	ob_start();
	Admin::product_box( get_post( $id ) );
	$html = ob_get_clean();
	foreach ( array( '重量(g)', 'マージン必要', 'クール便必須', '天地固定' ) as $label ) {
		$check( str_contains( $html, $label ), 'Missing draft control ' . $label );
	}
	$check( is_wp_error( Settings::save( array( 'quantity_limit' => '201' ), true ) ), 'Invalid quantity accepted.' );
	$check( 'draft' === Settings::save( array(), true ) && '4567' === Settings::editing()['weight_limit'], 'Hidden weight limit lost.' );
	$input += array( 'individual_delivery_id' => '0', 'individual_shipping_id' => '0' );
	$sql( "INSERT INTO {$prefix}sosc_packing_boxes (name,name_key,inner_width,inner_length,inner_depth,delivery_method_id,shipping_charge_id,enabled,created_at,updated_at) VALUES ('A','A',100,100,100,0,0,1,NOW(),NOW())" );
	$strict = Settings::save( $input );
	$check( is_wp_error( $strict ) && str_contains( $strict->get_error_message(), '68件' ), 'Incomplete setup was applied.' );
	$check( 'draft' === Settings::save( $input, true ), 'SKU-only shortage blocked setup.' );
	$sql( "INSERT INTO {$prefix}sosc_packing_skus (post_id,sku_meta_id,width,length,depth,created_at,updated_at) SELECT post_id,meta_id,10,10,10,NOW(),NOW() FROM {$prefix}usces_skus" );
	$check( 'draft' === Settings::save( $input, true ), 'Weight-only shortage not detected.' );
	$check( str_contains( $dashboard, 'page=usces_itemedit' ) && str_contains( $html, '[weight]"' ), 'No path to enter weight.' );
	$_POST = array( 'sosc_packing_product_nonce' => wp_create_nonce( 'sosc_packing_product_' . $id ) );
	for ( $i = 1; $i <= 68; ++$i ) {
		$_POST['sosc_packing_skus'][ $i ] = array( 'width' => '10', 'length' => '10', 'depth' => '10', 'weight' => '100' );
	}
	Admin::save_product_box( $id, get_post( $id ) );
	$check( 68 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}usces_skus WHERE weight=100" ), 'Weight update failed.' );
	$check( 68 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}usces_skus WHERE price=1234 AND stocknum=42" ), 'Other SKU fields changed.' );
	// Avoid writing WordPress transients for a deliberately invalid submission.
	$options_table = $wpdb->options;
	$wpdb->options = $prefix . 'options';
	try {
		$sql( "CREATE TEMPORARY TABLE {$prefix}options LIKE {$options_table}" );
		$_POST['sosc_packing_skus'][1]['weight'] = '500';
		$_POST['sosc_packing_skus'][2]['weight'] = '1000001';
		Admin::save_product_box( $id, get_post( $id ) );
		$check( 68 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}usces_skus WHERE weight=100" ), 'Invalid weight left a partial update.' );
	} finally {
		$wpdb->options = $options_table;
	}
	$_POST = array( 'action' => 'item_sku_ajax', 'ID' => (string) $id, 'skumetaid' => '1' );
	$sku = Admin::retain_sku_weight( array( 'price' => '999' ) );
	$check( '100' === $sku['weight'] && '999' === $sku['price'], 'SKU edit lost weight.' );
	$check( ! Settings::enabled(), 'Setup automatically activated.' );
	$check( true === Settings::save( $input, true ) && Settings::enabled() && null === Settings::draft(), 'Explicit activation failed.' );
	require_once WP_PLUGIN_DIR . '/so-short-code/vendor/autoload.php';
	$_POST = $_REQUEST = array(
		'_wpnonce' => wp_create_nonce( 'sosc_packing_reference' ),
		'sosc_reference_calculate' => '1',
		'reference_items' => $id . ',TEST-1,1',
		'reference_delivery' => '0',
		'reference_country' => 'JP',
		'reference_pref' => 'Test',
	);
	ob_start();
	Admin::reference();
	$reference = ob_get_clean();
	$check( str_contains( $reference, '参考計算が完了' ) && str_contains( $reference, 'packed' ), 'Reference ID zero failed.' );
	$check( 'draft' === Settings::save( array(), true ) && Settings::enabled() && '1' === Settings::get( 'use_weight' ), 'Draft replaced live settings.' );
	$sql( "UPDATE {$prefix}sosc_packing_boxes SET delivery_method_id=99" );
	$check( is_wp_error( Settings::save( $input ) ), 'Unknown delivery method accepted.' );
	echo "Packing setup: 68 SKUs, draft, activation, live isolation passed\n";
} finally {
	remove_filter( 'wp_redirect', $capture, -999 );
	list( $wpdb->prefix, $wpdb->posts, $usces, $_REQUEST, $_POST ) = $old;
	wp_cache_delete( $id, 'posts' );
}
