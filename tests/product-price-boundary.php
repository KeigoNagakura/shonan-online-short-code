<?php
// Isolated regression check for product SKU price boundaries.
define( 'ABSPATH', __DIR__ . '/' );
function SoScGetItemSku( $post_id ) {
    return $GLOBALS['test_skus'];
}
$source = $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/logic/sql_list.php';
$code = file_get_contents( $source );
$start = strpos( $code, 'function SoScGetItemMinAndMaxPayment(' );
$end = strpos( $code, "\n// /*", $start );
if ( false === $start || false === $end ) {
    throw new RuntimeException( 'Price function boundary changed.' );
}
eval( substr( $code, $start, $end - $start ) );
foreach ( array(
    array( array(), array( 'min' => null, 'max' => null ) ),
    array( array( array( 'price' => '10000000000' ) ), array( 'min' => 10000000000, 'max' => 10000000000 ) ),
    array( array( array( 'price' => '12000000000' ), array( 'price' => '10000000000' ) ), array( 'min' => 10000000000, 'max' => 12000000000 ) ),
) as $case ) {
    $GLOBALS['test_skus'] = $case[0];
    if ( $case[1] !== SoScGetItemMinAndMaxPayment( 1 ) ) {
        throw new RuntimeException( 'SKU price range mismatch.' );
    }
}
echo "Product price boundary: OK\n";
