<?php
/** Check readiness geometry without a live order or database mutation. */
require $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/packing/src/Readiness.php';

$fits = new ReflectionMethod( \ShonanOnline\ShortCode\Packing\Readiness::class, 'fits_box' );
$box = (object) array( 'inner_width' => 100, 'inner_length' => 200, 'inner_depth' => 300 );
$cases = array(
	array( 300, 100, 200, false, true ),
	array( 300, 100, 200, true, false ),
	array( 200, 100, 300, true, true ),
	array( 301, 100, 200, false, false ),
	array( 100, 201, 300, true, false ),
);
foreach ( $cases as $case ) {
	if ( $fits->invoke( null, $case[0], $case[1], $case[2], $box, $case[3] ) !== $case[4] ) {
		throw new RuntimeException( 'Unexpected box fit result.' );
	}
}
$shipping = new ReflectionMethod( \ShonanOnline\ShortCode\Packing\Readiness::class, 'has_shipping_destination' );
if ( true !== $shipping->invoke( null, array( 'JP' => array( '東京都' => 0 ) ) )
	|| false !== $shipping->invoke( null, array( 'JP' => array() ) )
	|| false !== $shipping->invoke( null, array( 'JP' => array( '東京都' => -1 ) ) ) ) {
	throw new RuntimeException( 'Shipping destination check failed.' );
}
$box->delivery_method_id = 10;
$box->shipping_charge_id = 20;
$usces = new class {
	public $options = array( 'delivery_method' => array( array( 'cool_category' => 0 ) ), 'shipping_charge' => array( array( 'JP' => array( '東京都' => 880 ) ) ) );
	public function get_delivery_method_index( $id ) { return 10 === $id ? 0 : false; }
	public function get_shipping_charge_index( $id ) { return 20 === $id ? 0 : false; }
};
$config = (object) array( 'width' => 100, 'length' => 200, 'depth' => 300, 'margin_required' => 0, 'margin' => 0 );
$product = (object) array( 'cool_required' => 1, 'keep_flat' => 0 );
$settings = array( 'use_margin' => '0', 'use_keep_flat' => '0', 'use_cool' => '1' );
if ( \ShonanOnline\ShortCode\Packing\Readiness::sku_fits_any_box( $config, $product, $settings, array( $box ), $usces ) ) {
	throw new RuntimeException( 'Cool SKU was accepted in a normal box.' );
}
$usces->options['delivery_method'][0]['cool_category'] = 1;
if ( ! \ShonanOnline\ShortCode\Packing\Readiness::sku_fits_any_box( $config, $product, $settings, array( $box ), $usces ) ) {
	throw new RuntimeException( 'Cool SKU was rejected in a cool box.' );
}
if ( ! \ShonanOnline\ShortCode\Packing\Readiness::sku_fits_any_box( $config, $product, $settings, array( $box ), $usces, array( 'JP', '東京都' ) )
	|| \ShonanOnline\ShortCode\Packing\Readiness::sku_fits_any_box( $config, $product, $settings, array( $box ), $usces, array( 'JP', '北海道' ) ) ) {
	throw new RuntimeException( 'Destination-specific shipping check failed.' );
}
echo "Packing box fit: passed\n";
