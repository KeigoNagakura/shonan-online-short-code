<?php
/** Reject shared-database objects before starting a backup. */
class WP_Error {
	public function __construct( public $code, public $message ) {}
}
function __( $message, $domain = '' ) { return $message; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
class FakeWpdb {
	public $prefix = 'wp_';
	public $last_error = '';
	public $routine_names = array();
	public $event_names = array();
	public function get_col( $sql ) { return str_contains( $sql, 'information_schema.routines' ) ? $this->routine_names : $this->event_names; }
}
$wpdb = new FakeWpdb();
require $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/backup/src/DatabaseDumper.php';
$validate = new ReflectionMethod( \ShonanOnline\ShortCode\Backup\DatabaseDumper::class, 'validate_site_boundary' );
$own = array( 'tables' => array( 'wp_posts', 'wp_so_short_code_backup_20261214120000' ), 'views' => array( 'wp_summary' ) );
if ( true !== $validate->invoke( null, $own ) ) { throw new RuntimeException( 'Own tables were rejected.' ); }
foreach ( array( 'other_orders', 'wp_2_posts' ) as $foreign ) {
	$result = $validate->invoke( null, array( 'tables' => array( 'wp_posts', $foreign ), 'views' => array() ) );
	if ( ! is_wp_error( $result ) || 'backup_shared_database' !== $result->code ) { throw new RuntimeException( 'Foreign table was accepted.' ); }
}
$wpdb->routine_names = array( 'foreign_procedure' );
$result = $validate->invoke( null, $own );
if ( ! is_wp_error( $result ) || 'backup_shared_database' !== $result->code ) { throw new RuntimeException( 'Foreign routine was accepted.' ); }
echo "Backup database boundary: passed\n";
