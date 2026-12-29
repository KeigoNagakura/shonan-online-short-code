<?php
/** Exercises front-end hook registration and asset conditions using WordPress stubs. */

define( 'ABSPATH', __DIR__ );
define( 'SOSC_CSS_PATH', '/css/' );
define( 'SOSC_JS_PATH', '/js/' );
define( 'SOSC_CSS_JS_TIME', 'test' );
define( 'USCES_CART_NUMBER', '42' );

function add_action( $hook, $callback, $priority = 10 ) {
	$GLOBALS['hooks'][ $hook ][ $priority ][] = $callback;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['test_filters'][ $hook ][] = array( $callback, $priority, $accepted_args );
}
function apply_filters( $hook, $value ) { return $value; }
function did_action( $hook ) { return 0; }
function is_singular() { return $GLOBALS['singular'] ?? false; }
function get_queried_object_id() { return 12; }
function get_permalink( $id ) { return '/page/' . $id; }
function get_template() { return 'swell'; }
function wp_get_nav_menu_items( $name ) { return $GLOBALS['menus'][ $name ] ?? false; }
function is_page( $page_id ) { return $page_id === $GLOBALS['page_id']; }
function sosc_welcart_is_available() { return $GLOBALS['welcart']; }
function sosc_get_values( $keys ) { return array_intersect_key( $GLOBALS['settings'], array_flip( $keys ) ); }
function sosc_get_value( $key, $default ) { return $GLOBALS['settings'][ $key ] ?? $default; }
function wp_enqueue_style( $handle, ...$args ) { $GLOBALS['assets'][] = $handle; }
function wp_enqueue_script( $handle, ...$args ) { $GLOBALS['assets'][] = $handle; }

require dirname( __DIR__ ) . '/src/so-short-code/logic/actions.php';
require dirname( __DIR__ ) . '/src/so-short-code/logic/FrontDisplay.php';
require dirname( __DIR__ ) . '/src/so-short-code/logic/other_function.php';

$pickup = 'welcart_pick_up_in_store_is_check';
$service = 'welcart_service_item_store_is_check';
$pickup_assets = array( 'sosc-wc-pick-up-in-store-css', 'sosc-wc-pick-up-in-store-js' );
$service_assets = array( 'sosc-wc-service-item-store-js' );
$cases = array(
	'ordinary page'    => array( 12, true, array( $pickup => '1', $service => '1' ), array() ),
	'Welcart inactive' => array( 42, false, array( $pickup => '1', $service => '1' ), array() ),
	'features off'     => array( 42, true, array(), array() ),
	'pickup only'      => array( 42, true, array( $pickup => '1' ), $pickup_assets ),
	'service only'     => array( 42, true, array( $service => '1' ), $service_assets ),
	'both features'    => array( 42, true, array( $pickup => '1', $service => '1' ), array_merge( $pickup_assets, $service_assets ) ),
);

foreach ( $cases as $label => list( $page_id, $welcart, $settings, $expected ) ) {
	$assets = array();
	unset( $test_filters['usces_filter_the_payment_method_row'] );
	foreach ( $hooks['wp_enqueue_scripts'] as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$callback();
		}
	}
	if ( $assets !== $expected ) {
		throw new RuntimeException( $label . ' assets: ' . implode( ', ', $assets ) );
	}
	if ( (bool) $expected !== isset( $test_filters['usces_filter_the_payment_method_row'] ) ) {
		throw new RuntimeException( $label . ' registered an incorrect payment markup scope.' );
	}
}

$assets = array();
$page_id = 12;
sosc_enqueue_dynamic_shortcode_assets( false, 'sosc_info_list01' );
if ( array_intersect( $assets, array_merge( $pickup_assets, $service_assets ) ) ) {
	throw new RuntimeException( 'A regular shortcode loaded checkout assets.' );
}

$legacy_callbacks = array( 'sosc_none_h1', 'sosc_none_contents_tm', 'sosc_none_contents_bm' );
if ( array_intersect( $hooks['wp_footer'][10], $legacy_callbacks ) ) {
	throw new RuntimeException( 'A footer callback can override the queried-page display settings.' );
}

echo "Front-end feature boundaries: 8 cases passed.\n";

$row = '<dt><label><input name="offer[payment_name]" type="radio" value="店舗独自名">店舗独自名</label></dt>';
if ( false === strpos( sosc_mark_welcart_payment_type( $row, 1, array( 'settlement' => 'COD' ) ), 'data-sosc-payment-type="cod"' )
	|| false === strpos( sosc_mark_welcart_payment_type( $row, 1, array( 'settlement' => 'transferAdvance' ) ), 'data-sosc-payment-type="other"' )
	|| $row !== sosc_mark_welcart_payment_type( $row, 1, array() ) ) {
	throw new RuntimeException( 'Welcart payment metadata was not marked correctly.' );
}
echo "Welcart payment type markup: 3 cases passed.\n";

$singular = true;
$settings = array_fill_keys( array( 'h1_is_check', 'contents_tm_is_check', 'contents_bm_is_check' ), '1' );
$menus = array(
	'none_contents_top_margin' => array( (object) array( 'url' => '/page/12' ) ),
	'none_contents_bottom_margin' => array( (object) array( 'url' => '/page/13' ) ),
);
set_error_handler( static function ( $level, $message ) { throw new RuntimeException( $message ); } );
try {
	$classes = \ShonanOnline\ShortCode\FrontDisplay::body_classes( array( 'page' ) );
	if ( array( 'page', 'none_contents_tm' ) !== $classes ) {
		throw new RuntimeException( 'Missing or unrelated menus changed the page classes.' );
	}
} finally {
	restore_error_handler();
}
echo "Display menus: missing, matching and unrelated menus passed.\n";
