<?php
/** Run with PHP CLI to check public document eligibility without WordPress. */
define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/src/so-short-code/documents/Download.php';

use ShonanOnline\ShortCode\Documents\Download;

// Exercise the unavailable page before any output makes headers_sent() true.
function add_shortcode( $tag, $callback ) {
	$GLOBALS['test_shortcode'][ $tag ] = $callback;
}
function esc_html__( $text ) {
	return $text;
}
function nocache_headers() {
	$GLOBALS['test_nocache_calls'] = ( $GLOBALS['test_nocache_calls'] ?? 0 ) + 1;
}
function esc_html_e( $text ) { echo esc_attr( $text ); }
function __( $text ) { return $text; }
function esc_attr( $text ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return esc_attr( $url ); }
function admin_url( $path ) { return '/wp-admin/' . $path; }
function wp_unique_id( $prefix ) {
	static $id = 0;
	return $prefix . ++$id;
}
function wp_create_nonce( $action ) { return 'fixture-' . $action; }
function usces_get_deco_order_id() {
	++$GLOBALS['test_number_calls'];
	return 'DISPLAY-0042';
}
function get_option( $key, $default = false ) { return $GLOBALS['test_options'][ $key ] ?? $default; }
function usces_is_reduced_taxrate() {}
Download::register_shortcode();
$unavailable = Download::form();
if ( ! isset( $GLOBALS['test_shortcode']['sosc_wc_documents'] ) || false === strpos( $unavailable, '現在、帳票のダウンロードは利用できません。' ) || ! defined( 'DONOTCACHEPAGE' ) || ! DONOTCACHEPAGE || 1 !== ( $GLOBALS['test_nocache_calls'] ?? 0 ) ) {
	fwrite( STDERR, "Unavailable shortcode/cache fallback failed\n" );
	exit( 1 );
}
echo "Welcart unavailable shortcode/cache: passed\n";

define( 'USCES_PLUGIN_DIR', __DIR__ );
$GLOBALS['usces'] = new stdClass();
$ids = array();
foreach ( array( Download::form(), Download::form() ) as $form ) {
	preg_match_all( '/\bid="([^"]+)"/', $form, $form_ids );
	preg_match_all( '/(?:for|aria-describedby)="([^"]+)"/', $form, $references );
	if ( 2 !== count( $form_ids[1] ) || 3 !== count( $references[1] )
		|| array_intersect( $form_ids[1], $ids ) || array_diff( $references[1], $form_ids[1] )
		|| false === strpos( $form, 'name="sosc_nonce" value="fixture-sosc_wc_documents"' ) ) {
		throw new RuntimeException( 'Document forms do not have separate label and description references.' );
	}
	$ids = array_merge( $ids, $form_ids[1] );
}
echo "Two document forms: unique field references and compatible nonce passed\n";

$cases = array(
	array( 'ordering', 'mitumori', true ),
	array( 'ordering', 'bill', true ),
	array( 'ordering', 'nohin', true ),
	array( 'ordering', 'receipt', false ),
	array( 'estimate', 'mitumori', true ),
	array( 'estimate', 'bill', false ),
	array( 'estimate', 'nohin', false ),
	array( 'estimate,receipted', 'receipt', false ),
	array( 'receipted', 'receipt', true ),
	array( 'receipted,pending', 'receipt', false ),
	array( 'receipted,noreceipt', 'receipt', false ),
	array( 'cancel,receipted', 'receipt', false ),
	array( '', 'mitumori', false ),
	array( ' ', 'bill', false ),
	array( '', 'nohin', false ),
	array( ',', 'mitumori', false ),
	array( ', ,', 'bill', false ),
	array( ',,', 'nohin', false ),
	array( ', ,', 'receipt', false ),
	array( ', ordering, ', 'bill', true ),
	array( ', cancel, receipted, ', 'receipt', false ),
	array( 'ordering', 'unknown', false ),
);

foreach ( $cases as $case ) {
	$actual = Download::allowed( array( 'order_status' => $case[0] ), $case[1] );
	if ( $actual !== $case[2] ) {
		fwrite( STDERR, "Unexpected eligibility: {$case[0]} / {$case[1]}\n" );
		exit( 1 );
	}
}
echo "Document eligibility: " . count( $cases ) . " cases passed\n";

$valid_pdf = new ReflectionMethod( Download::class, 'valid_pdf' );
$pdf_cases = array(
	array( "%PDF-1.7\n%%EOF\n", true ),
	array( "%PDF-1.7\n%%EOF\nWarning: leaked diagnostic", false ),
	array( "%PDF-1.7\npartial", false ),
	array( "Warning\n%PDF-1.7\n%%EOF", false ),
);
foreach ( $pdf_cases as $case ) {
	if ( $valid_pdf->invoke( null, $case[0] ) !== $case[1] ) {
		fwrite( STDERR, "Unexpected PDF boundary result\n" );
		exit( 1 );
	}
}
echo "PDF boundary: " . count( $pdf_cases ) . " cases passed\n";

$same_order = new ReflectionMethod( Download::class, 'same_order' );
$order_cases = array(
	array( (object) array( 'order' => array( 'ID' => 42 ) ), 42, true ),
	array( (object) array( 'order' => array( 'ID' => 43 ) ), 42, false ),
	array( (object) array( 'order' => array( 'ID' => '42junk' ) ), 42, false ),
	array( (object) array( 'order' => array( 'ID' => '42' ) ), 42, true ),
	array( (object) array( 'order' => array() ), 42, false ),
	array( (object) array( 'order' => 'not-an-order' ), 42, false ),
);
foreach ( $order_cases as $case ) {
	if ( $same_order->invoke( null, $case[0], $case[1] ) !== $case[2] ) {
		fwrite( STDERR, "Unexpected PDF order identity result\n" );
		exit( 1 );
	}
}
echo "PDF order identity: " . count( $order_cases ) . " cases passed\n";

$GLOBALS['usces'] = new class {
	public $stored = '';
	public function get_order_meta_value() { return $this->stored; }
};
$matches_number = new ReflectionMethod( Download::class, 'matches_order_number' );
$matches_number->setAccessible( true );
$number_cases = array(
	array( 'DISPLAY-0042', '1', 'DISPLAY-0042', true, 0 ),
	array( 'DISPLAY-0042', '0', 'display-0042', false, 0 ),
	array( 'UPDATED-0042', '0', 'DISPLAY-0042', false, 0 ),
	array( '', '0', 'DISPLAY-0042', true, 1 ),
	array( '', '0', '42', false, 1 ),
	array( '', '1', 'DISPLAY-0042', false, 0 ),
	array( '', null, 'DISPLAY-0042', false, 0 ),
);
foreach ( $number_cases as list( $stored, $mode, $number, $expected, $calls ) ) {
	$GLOBALS['usces']->stored = $stored;
	$GLOBALS['test_options']['usces']['system']['dec_orderID_flag'] = $mode;
	$GLOBALS['test_number_calls'] = 0;
	if ( $matches_number->invoke( null, 42, $number ) !== $expected || $GLOBALS['test_number_calls'] !== $calls ) {
		throw new RuntimeException( 'Incorrect customer-visible order number check.' );
	}
}
echo "PDF displayed order number: 7 cases passed\n";

$has_details = new ReflectionMethod( Download::class, 'has_order_details' );
foreach ( array(
	array( array(), '1000', false ),
	array( array(), '-1000', false ),
	array( null, '0', false ),
	array( array(), 'invalid', false ),
	array( array(), '0.00', true ),
	array( array( array( 'cart_id' => 42, 'price' => '500.00', 'quantity' => '2' ) ), '1000', true ),
	array( array( array( 'price' => '500.00' ) ), '1000', false ),
	array( array( array( 'price' => 'broken', 'quantity' => 2 ) ), '1000', false ),
	array( array( array( 'price' => '0.00', 'quantity' => '1' ) ), '0.00', true ),
) as list( $cart, $subtotal, $expected ) ) {
	$data = (object) array( 'cart' => $cart, 'order' => array( 'item_total_price' => $subtotal ) );
	if ( $has_details->invoke( null, $data ) !== $expected ) {
		throw new RuntimeException( 'Incorrect PDF order-detail eligibility.' );
	}
}
echo "PDF order details: 9 cases passed\n";

require dirname( __DIR__ ) . '/src/so-short-code/documents/PdfTemplate.php';
$calendar_date = new ReflectionMethod( ShonanOnline\ShortCode\Documents\PdfTemplate::class, 'calendar_date' );
$date_cases = array(
	array( '', '' ),
	array( null, '' ),
	array( '0000-00-00 00:00:00', '' ),
	array( '2026-02-30', '' ),
	array( '2026-12-14junk', '' ),
	array( '2026-12-14 invalid', '' ),
	array( '2026-12-14 25:00:00', '' ),
	array( '2026-12-14', '2026-12-14' ),
	array( '2026-12-14 09:30:00', '2026-12-14' ),
);
foreach ( $date_cases as list( $input, $expected ) ) {
	if ( $calendar_date->invoke( null, $input ) !== $expected ) {
		throw new RuntimeException( 'Unexpected result for an order or payment date.' );
	}
}
echo "PDF calendar dates: " . count( $date_cases ) . " cases passed\n";

$address_text = new ReflectionMethod( ShonanOnline\ShortCode\Documents\PdfTemplate::class, 'address' );
$address_text->setAccessible( true );
$address_cases = array(
	array( array( 'zipcode' => '251-0052', 'zip' => '', 'address1' => '藤沢市', 'country_code' => 'JP', 'country' => 'Japan' ), true, '251-0052 藤沢市' ),
	array( array( 'zip' => 'A1A 1A1', 'pref' => '-- Select --', 'address1' => 'Test City', 'country' => 'Canada' ), false, 'Test City A1A 1A1 Canada' ),
	array( array( 'address1' => 'Test City', 'country_code' => 'CA' ), true, 'Test City CA' ),
);
foreach ( $address_cases as list( $address, $japanese, $expected ) ) {
	if ( $address_text->invoke( null, $address, $japanese ) !== $expected ) {
		throw new RuntimeException( 'Unexpected result for a PDF recipient address.' );
	}
}
echo "PDF recipient addresses: 3 cases passed\n";

$option_text = new ReflectionMethod( ShonanOnline\ShortCode\Documents\PdfTemplate::class, 'option_text' );
$option_cases = array(
	array( 'one%0Atwo', "one\ntwo" ),
	array( array( 'first%20value', array( 'second', 'third%2Bvalue' ) ), 'first value, second, third+value' ),
	array( array( null, new stdClass(), '0' ), '0' ),
);
foreach ( $option_cases as list( $input, $expected ) ) {
	if ( $option_text->invoke( null, $input ) !== $expected ) {
		throw new RuntimeException( 'Unexpected PDF item option value.' );
	}
}
echo "PDF item options: " . count( $option_cases ) . " cases passed\n";
