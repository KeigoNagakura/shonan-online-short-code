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
Download::register_shortcode();
$unavailable = Download::form();
if ( ! isset( $GLOBALS['test_shortcode']['sosc_wc_documents'] ) || false === strpos( $unavailable, '現在、帳票のダウンロードは利用できません。' ) || ! defined( 'DONOTCACHEPAGE' ) || ! DONOTCACHEPAGE || 1 !== ( $GLOBALS['test_nocache_calls'] ?? 0 ) ) {
	fwrite( STDERR, "Unavailable shortcode/cache fallback failed\n" );
	exit( 1 );
}
echo "Welcart unavailable shortcode/cache: passed\n";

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
