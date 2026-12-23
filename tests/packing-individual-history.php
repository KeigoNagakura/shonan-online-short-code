<?php
/** Isolated regression for individual-shipping history and event timestamps. */
namespace ShonanOnline\ShortCode\Packing {
	final class Settings {
		public static $price_policy = 'fixed';
		public static function get( $key ) { return self::$price_policy; }
	}
	final class Database {
		public static function table( $name ) { return 'test_' . $name; }
		public static function now() { return '2026-12-14 12:00:00'; }
		public static function encode_json( $value ) { return json_encode( $value ); }
	}
}
namespace {
	class WP_Error {
		public function __construct( public $code, public $message ) {}
	}
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function sanitize_key( $value ) { return strtolower( (string) $value ); }
	function sanitize_text_field( $value ) { return (string) $value; }
	function sanitize_textarea_field( $value ) { return (string) $value; }
	function wp_unslash( $value ) { return $value; }
	function get_current_user_id() { return 7; }
	function current_user_can( $capability, ...$args ) { return 'manage_options' === $capability; }
	class FakeWpdb {
		public $row;
		public function prepare( $sql, $id ) { return $sql; }
		public function get_row( $sql ) { return clone $this->row; }
		public function update( $table, $data, $where ) {
			if ( $where['business_revision'] !== $this->row->business_revision ) { return 0; }
			foreach ( $data as $key => $value ) { $this->row->$key = $value; }
			return 1;
		}
	}
	$wpdb = new FakeWpdb();
	$wpdb->row = (object) array(
		'id' => 1, 'order_id' => 12, 'business_revision' => 0, 'history' => null,
		'individual_state' => 'pending', 'assignee_user_id' => null,
		'actual_shipping_method' => '', 'outcome' => '', 'price_difference_state' => '',
		'contacted_at' => '2026-12-13 10:00:00', 'consented_at' => null,
		'adjustment_completed_at' => null, 'operation_note' => '', 'completed_at' => null,
		'snapshot' => null,
	);
	require $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/packing/src/Admin.php';
	$update = new \ReflectionMethod( \ShonanOnline\ShortCode\Packing\Admin::class, 'update_individual' );
	$_POST = array( 'record_id' => '1', 'business_revision' => '0', 'individual_state' => 'pending',
		'assignee_user_id' => '0', 'contacted' => '1', 'change_reason' => '担当者確認', 'operation_note' => '確認中' );
	if ( true !== $update->invoke( null ) ) { throw new \RuntimeException( 'First update failed.' ); }
	if ( '2026-12-13 10:00:00' !== $wpdb->row->contacted_at ) { throw new \RuntimeException( 'Contact timestamp changed.' ); }
	$history = json_decode( $wpdb->row->history, true );
	if ( 1 !== count( $history ) || 7 !== $history[0]['user_id'] || '確認中' !== $history[0]['after']['operation_note'] ) { throw new \RuntimeException( 'Audit history missing.' ); }
	$_POST['business_revision'] = '1';
	unset( $_POST['change_reason'] );
	$rejected = $update->invoke( null );
	if ( ! $rejected instanceof WP_Error || 'individual_reason_missing' !== $rejected->code || 1 !== $wpdb->row->business_revision ) { throw new \RuntimeException( 'Missing reason was accepted.' ); }
	$_POST['change_reason'] = '確認結果を反映';
	$_POST['operation_note'] = '確認済み';
	if ( true !== $update->invoke( null ) ) { throw new \RuntimeException( 'Second update failed.' ); }
	$updated = json_decode( $wpdb->row->history, true );
	if ( 2 !== count( $updated ) || $history[0] !== $updated[0] || '確認中' !== $updated[1]['before']['operation_note'] ) {
		throw new \RuntimeException( 'Existing history was overwritten.' );
	}
	$_POST['business_revision'] = '2';
	$_POST['individual_state'] = 'done';
	$_POST['outcome'] = 'shipped';
	$_POST['actual_shipping_method'] = 'test-method';
	$_POST['price_difference_state'] = 'charged';
	foreach ( array(
		array( '{"price_policy":"fixed"}', 'adjust', 'fixed_policy_charge' ),
		array( null, 'adjust', 'order_price_policy_missing' ),
		array( '{broken', 'adjust', 'order_price_policy_missing' ),
		array( '{"price_policy":"adjust"}', 'fixed', 'adjustment_incomplete' ),
	) as list( $snapshot, $current_policy, $expected ) ) {
		$wpdb->row->snapshot = $snapshot;
		\ShonanOnline\ShortCode\Packing\Settings::$price_policy = $current_policy;
		$rejected = $update->invoke( null );
		if ( ! $rejected instanceof WP_Error || $expected !== $rejected->code || 2 !== $wpdb->row->business_revision ) {
			throw new \RuntimeException( 'Wrong order-policy validation: ' . $expected );
		}
	}
	$_POST['consented'] = '1';
	$_POST['adjustment_completed'] = '1';
	if ( true !== $update->invoke( null ) || 'charged' !== $wpdb->row->price_difference_state || 3 !== $wpdb->row->business_revision ) {
		throw new \RuntimeException( 'A verified adjustment under the saved order policy could not be recorded.' );
	}
	echo "Individual shipping audit: passed\n";
}
