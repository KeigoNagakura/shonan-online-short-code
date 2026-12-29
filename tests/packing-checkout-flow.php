<?php
/** Local DB transaction smoke test: shipping, pre-order snapshot, and order confirmation. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
require_once WP_PLUGIN_DIR . '/so-short-code/vendor/autoload.php';
global $wpdb, $usces;
$original_usces = $usces;
$sku_table = $wpdb->prefix . 'usces_skus';
$packing_skus = \ShonanOnline\ShortCode\Packing\Database::table( 'skus' );
$boxes = \ShonanOnline\ShortCode\Packing\Database::table( 'boxes' );
$orders = \ShonanOnline\ShortCode\Packing\Database::table( 'orders' );
$post_id = random_int( 1500000000, 1900000000 );
$code = 'sosc-checkout-' . wp_generate_uuid4();
if ( $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$sku_table} WHERE post_id=%d", $post_id ) ) ) {
	throw new RuntimeException( 'Fixture post ID already exists.' );
}
if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
	throw new RuntimeException( 'Could not start checkout transaction.' );
}
try {
	$now = \ShonanOnline\ShortCode\Packing\Database::now();
	if ( 1 !== $wpdb->insert( $sku_table, array( 'post_id' => $post_id, 'code' => $code, 'name' => 'fixture', 'price' => 1000, 'weight' => '100' ) ) ) {
		throw new RuntimeException( 'Could not insert fixture SKU.' );
	}
	$meta_id = (int) $wpdb->insert_id;
	if ( 1 !== $wpdb->insert( $packing_skus, array( 'post_id' => $post_id, 'sku_meta_id' => $meta_id, 'width' => 10, 'length' => 10, 'depth' => 10, 'created_at' => $now, 'updated_at' => $now ) ) ) {
		throw new RuntimeException( 'Could not insert fixture packing dimensions.' );
	}
	if ( 1 !== $wpdb->insert( $boxes, array( 'name' => 'fixture', 'name_key' => random_bytes( 20 ), 'inner_width' => 30, 'inner_length' => 30, 'inner_depth' => 30, 'delivery_method_id' => 101, 'shipping_charge_id' => 201, 'priority' => 1, 'enabled' => 1, 'created_at' => $now, 'updated_at' => $now ) ) ) {
		throw new RuntimeException( 'Could not insert fixture box.' );
	}
	sosc_set_value( 'packing_feature_is_check', '1' );
	sosc_set_value( 'packing_runtime_ready', '1' );
	if ( ! \ShonanOnline\ShortCode\Packing\Settings::enabled() ) {
		throw new RuntimeException( 'Packing did not become ready inside transaction.' );
	}
	$usces = new class {
		public $cart;
		public $individual_post_id = 0;
		public $service_post_id = 0;
		public $options = array(
			'postage_privilege' => 0,
			'delivery_method' => array( array( 'id' => 101, 'name' => 'Fixture delivery', 'charge' => 201 ) ),
			'shipping_charge' => array( array( 'id' => 201, 'name' => 'Fixture charge', 'JP' => array( '東京都' => 880 ) ) ),
		);
		public $pre_id;
		public function get_delivery_method_index( $id ) { return 101 === (int) $id ? 0 : false; }
		public function get_shipping_charge_index( $id ) { return 201 === (int) $id ? 0 : false; }
		public function getItemDivision( $id ) { return $this->service_post_id === (int) $id ? 'service' : 'shipped'; }
		public function getItemIndividualSCharge( $id ) { return $this->individual_post_id === (int) $id; }
		public function get_current_pre_order_id() { return $this->pre_id; }
		public function getPayments( $name ) { return array( 'settlement' => $name ); }
	};
	$usces->cart = new class {
		public $entry;
		public $items = array();
		public function get_entry() { return $this->entry; }
		public function get_cart() { return $this->items; }
		public function set_order_entry( $values ) { $this->entry['order'] = array_merge( $this->entry['order'], $values ); }
	};
	$cart = array( array( 'post_id' => $post_id, 'quantity' => 1, 'sku' => $code ) );
	if ( true !== \ShonanOnline\ShortCode\Packing\WelcartIntegration::sku_is_purchasable( true, $post_id, $code, 0, 10 ) ) {
		throw new RuntimeException( 'Packable SKU was blocked.' );
	}
	$wpdb->update( $packing_skus, array( 'width' => 10000 ), array( 'post_id' => $post_id, 'sku_meta_id' => $meta_id ) );
	if ( false !== \ShonanOnline\ShortCode\Packing\WelcartIntegration::sku_is_purchasable( true, $post_id, $code, 0, 10 ) ) {
		throw new RuntimeException( 'Unpackable SKU remained purchasable.' );
	}
	$wpdb->update( $packing_skus, array( 'width' => 10 ), array( 'post_id' => $post_id, 'sku_meta_id' => $meta_id ) );
	foreach ( array( 'transferAdvance' => false, 'transferDeferred' => false, 'installment' => false, 'COD' => false, 'transfer' => false, 'test_gateway' => true ) as $payment => $external ) {
		$usces->pre_id = 'sosc-checkout-' . wp_generate_uuid4();
		$entry = array( 'delivery' => array( 'country' => 'JP', 'pref' => '東京都' ), 'order' => array( 'delivery_method' => 101, 'payment_name' => $payment ) );
		$usces->cart->entry = $entry;
		$charge = \ShonanOnline\ShortCode\Packing\WelcartIntegration::shipping( 880, $cart, $entry );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status,snapshot,shipping_total FROM {$orders} WHERE pre_order_id=%s", $usces->pre_id ), ARRAY_A );
		$snapshot = $row ? json_decode( $row['snapshot'], true ) : null;
		if ( 880.0 !== (float) $charge || ! $row || 'temporary' !== $row['status'] || ! is_array( $snapshot ) || 'packed' !== $snapshot['result']['status'] || $external !== $snapshot['external_payment'] ) {
			throw new RuntimeException( 'Checkout snapshot or payment classification failed: ' . $payment . ' charge=' . (string) $charge . ' row=' . wp_json_encode( $row ) . ' snapshot=' . wp_json_encode( $snapshot ) );
		}
		if ( 'transferDeferred' === $payment ) {
			$entry['order']['payment_name'] = 'test_gateway';
			$usces->cart->entry = $entry;
			\ShonanOnline\ShortCode\Packing\WelcartIntegration::shipping( 880, $cart, $entry );
			$updated = json_decode( $wpdb->get_var( $wpdb->prepare( "SELECT snapshot FROM {$orders} WHERE pre_order_id=%s", $usces->pre_id ) ), true );
			if ( true !== $updated['external_payment'] ) {
				throw new RuntimeException( 'External payment change was not saved.' );
			}
			$entry['order']['payment_name'] = 'installment';
			$usces->cart->entry = $entry;
			\ShonanOnline\ShortCode\Packing\WelcartIntegration::shipping( 880, $cart, $entry );
			$updated = json_decode( $wpdb->get_var( $wpdb->prepare( "SELECT snapshot FROM {$orders} WHERE pre_order_id=%s", $usces->pre_id ) ), true );
			if ( false !== $updated['external_payment'] || 'installment' !== $updated['payment_name'] ) {
				throw new RuntimeException( 'Payment change was not saved.' );
			}
		}
		$order_id = random_int( 1000000000, 1999999999 );
		$args = array( 'order_id' => $order_id, 'entry' => array( 'reserve' => array( 'pre_order_id' => $usces->pre_id ) ) );
		\ShonanOnline\ShortCode\Packing\WelcartIntegration::register_order( $args );
		\ShonanOnline\ShortCode\Packing\WelcartIntegration::register_order( $args );
		$confirmed = $wpdb->get_row( $wpdb->prepare( "SELECT order_id,status FROM {$orders} WHERE pre_order_id=%s", $usces->pre_id ), ARRAY_A );
		if ( ! $confirmed || (int) $confirmed['order_id'] !== $order_id || 'confirmed' !== $confirmed['status'] ) {
			throw new RuntimeException( 'Order registration failed: ' . $payment );
		}
	}
	$individual_post_id = $post_id + 1;
	$calculator = new \ShonanOnline\ShortCode\Packing\Calculator();
	foreach ( array( '', 'invalid', '-5', '1e400', null ) as $invalid_charge ) {
		$usces->options['shipping_charge'][0]['JP']['東京都'] = $invalid_charge;
		$result = $calculator->calculate( $cart, $entry );
		if ( ! is_wp_error( $result ) || 'no_available_box' !== $result->get_error_code() ) {
			throw new RuntimeException( 'Invalid destination charge was accepted.' );
		}
	}
	$usces->options['shipping_charge'][0]['JP']['東京都'] = '0';
	$result = $calculator->calculate( $cart, $entry );
	if ( ! is_array( $result ) || 0.0 !== (float) $result['shipping'] ) {
		throw new RuntimeException( 'A valid zero charge was rejected.' );
	}
	$usces->options['shipping_charge'][0]['JP']['東京都'] = 880;
	$individual_code = 'sosc-individual-' . wp_generate_uuid4();
	if ( 1 !== $wpdb->insert( $sku_table, array( 'post_id' => $individual_post_id, 'code' => $individual_code, 'name' => 'individual fixture', 'price' => 1000, 'weight' => '30000' ) ) ) {
		throw new RuntimeException( 'Could not insert individual-charge SKU.' );
	}
	$individual_sku_id = (int) $wpdb->insert_id;
	$usces->individual_post_id = $individual_post_id;
	sosc_set_value( 'packing_use_weight', '1' );
	sosc_set_value( 'packing_weight_limit', '30000' );
	sosc_set_value( 'packing_individual_shipping_id', '201' );
	$mixed_cart = array( $cart[0], array( 'post_id' => $individual_post_id, 'quantity' => 1, 'sku' => $individual_code ) );
	$mixed = ( new \ShonanOnline\ShortCode\Packing\Calculator() )->calculate( $mixed_cart, $entry );
	if ( ! is_array( $mixed ) || 'individual' !== $mixed['status'] || 'weight_over' !== $mixed['reason'] || 30100 !== $mixed['weight'] ) {
		throw new RuntimeException( 'Individual-charge SKU weight was excluded from order limit.' );
	}
	sosc_set_value( 'packing_individual_delivery_id', '0' );
	\ShonanOnline\ShortCode\Packing\WelcartIntegration::shipping( 880, $mixed_cart, $entry );
	if ( 0 !== $usces->cart->entry['order']['delivery_method'] ) {
		throw new RuntimeException( 'Individual delivery method zero was not applied.' );
	}
	$usces->cart->entry = $entry;
	$wpdb->update( $sku_table, array( 'weight' => '-1' ), array( 'meta_id' => $individual_sku_id ) );
	$invalid = ( new \ShonanOnline\ShortCode\Packing\Calculator() )->calculate( $mixed_cart, $entry );
	if ( ! is_wp_error( $invalid ) || 'sku_weight_missing' !== $invalid->get_error_code() ) {
		throw new RuntimeException( 'Invalid individual-charge SKU weight was accepted.' );
	}
	$wpdb->update( $sku_table, array( 'weight' => '100' ), array( 'meta_id' => $individual_sku_id ) );
	$packed_mixed = ( new \ShonanOnline\ShortCode\Packing\Calculator() )->calculate( $mixed_cart, $entry );
	if ( ! is_array( $packed_mixed ) || 'packed' !== $packed_mixed['status'] || 2 !== count( $packed_mixed['boxes'] ) || 0 !== $packed_mixed['boxes'][1]['id'] || 1760.0 !== (float) $packed_mixed['shipping'] ) {
		throw new RuntimeException( 'Individual-charge product was not recorded as a separate parcel.' );
	}
	$individual_only = ( new \ShonanOnline\ShortCode\Packing\Calculator() )->calculate( array( array( 'post_id' => $individual_post_id, 'quantity' => 2, 'sku' => $individual_code ) ), $entry );
	if ( ! is_array( $individual_only ) || 'packed' !== $individual_only['status'] || 2 !== count( $individual_only['boxes'] ) || 1760.0 !== (float) $individual_only['shipping'] ) {
		throw new RuntimeException( 'Individual-charge-only order lost parcel count or shipping.' );
	}
	$products = \ShonanOnline\ShortCode\Packing\Database::table( 'products' );
	if ( 1 !== $wpdb->insert( $products, array( 'post_id' => $individual_post_id, 'cool_required' => 1, 'created_at' => $now, 'updated_at' => $now ) ) ) {
		throw new RuntimeException( 'Could not insert cool individual-charge fixture.' );
	}
	sosc_set_value( 'packing_use_cool', '1' );
	$cool_individual = ( new \ShonanOnline\ShortCode\Packing\Calculator() )->calculate( array( array( 'post_id' => $individual_post_id, 'quantity' => 1, 'sku' => $individual_code ) ), $entry );
	if ( ! is_array( $cool_individual ) || empty( $cool_individual['cool'] ) ) {
		throw new RuntimeException( 'Cool individual-charge item was not marked.' );
	}
	$service_post_id = $post_id + 2;
	if ( 1 !== $wpdb->insert( $products, array( 'post_id' => $service_post_id, 'cool_required' => 1, 'created_at' => $now, 'updated_at' => $now ) ) ) {
		throw new RuntimeException( 'Could not insert service product.' );
	}
	$usces->service_post_id = $service_post_id;
	$usces->cart->items = array( array( 'post_id' => $service_post_id, 'quantity' => 1 ) );
	sosc_set_value( 'packing_use_cool', '1' );
	$methods = array( 101 );
	if ( $methods !== \ShonanOnline\ShortCode\Packing\WelcartIntegration::available_delivery_methods( $methods ) ) {
		throw new RuntimeException( 'Service-only cart incorrectly restricted delivery methods.' );
	}
	echo "Packing local checkout: transfer and external-payment snapshots OK\n";
} finally {
	$usces = $original_usces;
	$wpdb->query( 'ROLLBACK' );
}
