<?php
// Local wp eval-file only. Capture the WordPress redirect before headers are sent.
use ShonanOnline\ShortCode\Packing\Admin;
use ShonanOnline\ShortCode\Packing\Calculator;
use ShonanOnline\ShortCode\Packing\Settings;

global $wpdb, $usces;
if ( ! defined( 'WP_CLI' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WP-CLI only.' );
}
require_once ABSPATH . 'wp-admin/includes/admin.php';
set_current_screen( 'dashboard' );
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
wp_set_current_user( (int) $admins[0] );
$original = $wpdb->prefix;
$prefix   = 'box_redirect_' . bin2hex( random_bytes( 5 ) ) . '_';
foreach ( array( 'so_short_code', 'sosc_packing_boxes', 'sosc_packing_logs', 'sosc_packing_products', 'sosc_packing_skus', 'usces_skus' ) as $table ) {
	if ( false === $wpdb->query( "CREATE TEMPORARY TABLE {$prefix}{$table} LIKE {$original}{$table}" ) ) {
		throw new RuntimeException( 'Cannot isolate box settings.' );
	}
}
$options = $usces->options;
$request = $_REQUEST;
$post_data = $_POST;
$capture = static function ( $location ) {
	throw new UnexpectedValueException( $location );
};
add_filter( 'wp_redirect', $capture, -999 );
try {
	$wpdb->prefix = $prefix;
	$usces->options['delivery_method'] = array( array( 'id' => 0 ) );
	$usces->options['shipping_charge'] = array( array( 'id' => 0, 'JP' => array( 'Test' => 650 ) ) );
	$usces->options['system']['target_market'] = array( 'JP' );
	$usces->options['province']['JP'] = array( '', 'Test' );
	$_POST = array(
		'sosc_packing_action' => 'save_box',
		'_wpnonce' => wp_create_nonce( 'sosc_packing_admin' ),
		'name' => 'Test box', 'enabled' => '1', 'inner_width' => '100', 'inner_length' => '200', 'inner_depth' => '300',
		'delivery_method_id' => '0', 'shipping_charge_id' => '0', 'priority' => '1',
	);
	foreach ( array( '0', '1' ) as $error ) {
		$_POST['priority'] = '1' === $error ? '0' : '1';
		$_REQUEST = $_POST;
		try {
			Admin::handle_actions();
			throw new RuntimeException( 'Missing redirect.' );
		} catch ( UnexpectedValueException $redirect ) {
			parse_str( wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
			if ( 'sosc_packing' !== $query['page'] || 'boxes' !== $query['tab'] || $error !== $query['sosc_error'] || empty( $query['sosc_notice'] ) ) {
				throw new RuntimeException( 'Incorrect redirect to ' . $query['tab'] );
			}
		}
	}
	if ( 1 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}sosc_packing_boxes" ) ) {
		throw new RuntimeException( 'Unexpected box count.' );
	}
	$first = (int) $wpdb->get_var( "SELECT id FROM {$prefix}sosc_packing_boxes" );
	$log = json_decode( $wpdb->get_var( "SELECT context FROM {$prefix}sosc_packing_logs WHERE reason_code='box_changed'" ), true );
	if ( $first !== (int) $log['after']['id'] ) {
		throw new RuntimeException( 'Wrong saved box in log.' );
	}
	foreach ( array( 'duplicate_box', 'delete_box' ) as $action ) {
		$_POST['sosc_packing_action'] = $action;
		$_POST['box_id'] = (string) $wpdb->get_var( "SELECT MAX(id) FROM {$prefix}sosc_packing_boxes" );
		$_REQUEST = $_POST;
		try {
			Admin::handle_actions();
			throw new RuntimeException( 'Missing box action redirect.' );
		} catch ( UnexpectedValueException $redirect ) {
			parse_str( wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
			if ( 'boxes' !== $query['tab'] || '0' !== $query['sosc_error'] ) {
				throw new RuntimeException( 'Wrong tab for ' . $action );
			}
		}
	}
	$input = array( 'individual_delivery_id' => '0', 'individual_shipping_id' => '0' );
	$result = Settings::save( $input );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_message() );
	}
	foreach ( $input as $key => $value ) {
		if ( '0' !== Settings::get( $key ) ) {
			throw new RuntimeException( "Lost zero in $key" );
		}
		foreach ( array( '', '99', '-1', '00', '0x', PHP_INT_MAX . '0' ) as $bad ) {
			if ( ! is_wp_error( Settings::save( array( $key => $bad ) + $input ) ) ) {
				throw new RuntimeException( "Accepted invalid $key" );
			}
		}
	}
	$individual = new ReflectionMethod( Calculator::class, 'individual' );
	$quote = $individual->invoke( new Calculator(), 'test', array(), array( 'delivery' => array( 'pref' => 'Test' ) ), 10 );
	if ( is_wp_error( $quote ) || 650.0 !== $quote['shipping'] ) {
		throw new RuntimeException( 'Shipping ID zero did not return the configured price.' );
	}
	echo "Packing box redirect and basic settings: passed\n";
} finally {
	remove_filter( 'wp_redirect', $capture, -999 );
	$wpdb->prefix = $original;
	$usces->options = $options;
	$_REQUEST = $request;
	$_POST = $post_data;
}
