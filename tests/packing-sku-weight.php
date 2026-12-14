<?php
// Isolated SKU weight validation contract.
require $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/packing/src/Settings.php';

use ShonanOnline\ShortCode\Packing\Settings;

foreach ( array( '1' => 1, '1000000' => 1000000, 50 => 50 ) as $input => $expected ) {
    if ( $expected !== Settings::sku_weight( $input ) ) {
        throw new RuntimeException( 'Valid SKU weight rejected: ' . $input );
    }
}
foreach ( array( '', '0', '-1', '1.5', '1000001', '01', ' 1', '1e3', 'abc', null, 1.5 ) as $input ) {
    if ( false !== Settings::sku_weight( $input ) ) {
        throw new RuntimeException( 'Invalid SKU weight accepted.' );
    }
}
echo "SKU weight validation: OK\n";
