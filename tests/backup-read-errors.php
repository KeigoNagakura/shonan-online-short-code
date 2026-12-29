<?php
/** Simulate a settings outage without creating any archives. */
use ShonanOnline\ShortCode\Backup\Manager;

define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error {
	public function __construct( public $code, public $message ) {}
	public function get_error_message() { return $this->message; }
}
function current_user_can() { return true; }
function get_current_user_id() { return 1; }
function get_transient() { return false; }
function esc_html( $text ) { return htmlspecialchars( $text ); }
function __( $text ) { return $text; }
function sanitize_key( $key ) { return strtolower( $key ); }
function is_wp_error( $result ) { return $result instanceof WP_Error; }
require dirname( __DIR__ ) . '/src/so-short-code/logic/my_curd.php';
require dirname( __DIR__ ) . '/src/so-short-code/backup/src/Manager.php';
$wpdb = new class {
	public $prefix = 'fixture_';
	public $last_error = '';
	public $rows = array();
	public $writes = 0;
	public function prepare( $sql, ...$args ) { return $args[0]; }
	public function get_results( $query, $format ) { return $this->rows; }
	public function get_var( $key ) {
		$values = array_column( $this->rows, 'param_value', 'param_name' );
		return $values[ $key ] ?? null;
	}
	public function insert() { ++$this->writes; return 1; }
};
$failures = array();
$mode = 'monthly_backup_encryption';
$row = static fn( $value ) => array( 'param_name' => $mode, 'param_value' => $value );
foreach ( array(
	'new' => array( array(), false ),
	'off' => array( array( $row( 'none' ) ), false ),
	'restored' => array( array( $row( 'aes256' ) ), true ),
	'invalid' => array( array( $row( 'unrecognized' ) ), true ),
	'conflict' => array( array( $row( 'aes256' ), $row( 'none' ) ), true ),
	'outage' => array( array(), true ),
) as $name => [ $rows, $stop ] ) {
	$wpdb->rows = $rows;
	$wpdb->last_error = 'outage' === $name ? 'fixture' : '';
	$result = Manager::encryption_password();
	if ( $stop ? ! is_wp_error( $result ) : '' !== $result ) {
		$failures[] = $name;
	}
}
if ( ! is_wp_error( sosc_set_value( 'test', '1' ) ) || $wpdb->writes ) {
	$failures[] = 'write after failed lookup';
}
$sosc_welcart_available = true;
ob_start();
require dirname( __DIR__ ) . '/src/so-short-code/view/panel/other_view.php';
$html = ob_get_clean();
if ( str_contains( $html, '<form' ) || ! str_contains( $html, 'notice-error' ) ) {
	$failures[] = 'settings form shown on failed read';
}
if ( $failures ) {
	throw new RuntimeException( implode( ', ', $failures ) );
}
echo "Settings reads and backup policy: 8 cases passed.\n";
