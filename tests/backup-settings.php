<?php
// Run the main settings handler with isolated storage and no real credentials.
define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
class BackupSettingsFixture {
	public static $available;
	public static $operation;
	public static function encryption_available() { return self::$available; }
	public static function has_encryption_password( $report_error = false ) {
		return $report_error && ! empty( $GLOBALS['outage'] ) ? new WP_Error( 'read', 'fixture' ) : true;
	}
	public static function set_encryption_password( $value ) { self::$operation = 'set'; return true; }
	public static function clear_encryption_password() { self::$operation = 'clear'; return true; }
	public static function reschedule() {}
}
class_alias( BackupSettingsFixture::class, 'ShonanOnline\ShortCode\Backup\Manager' );
class_alias( BackupSettingsFixture::class, 'ShonanOnline\ShortCode\Backup\Plugin' );
class WP_Error {
	public function __construct( $code, private $message ) {}
	public function get_error_message() { return $this->message; }
}
class SettingsRedirect extends RuntimeException {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function add_action() {}
function add_filter() {}
function current_user_can() { return true; }
function check_admin_referer() {}
function sosc_welcart_is_available() { return false; }
function wp_unslash( $value ) { return $value; }
function sosc_set_value() { return true; }
function get_current_user_id() { return 1; }
function sanitize_text_field( $text ) { return $text; }
function set_transient( $key, $notice ) { throw new SettingsRedirect( '', (int) $notice['error'] ); }
$wpdb = new class {
	public $committed;
	public function query( $sql ) {
		$this->committed = 'COMMIT' === $sql;
		return true;
	}
};
require dirname( __DIR__ ) . '/src/so-short-code/logic/actions.php';

$failures = array();
foreach ( array(
	// Characters, enabled, available, remove, expected operation.
	array( 11, true, true, false, 'reject' ),
	array( 12, true, true, false, 'set' ),
	array( 128, true, true, false, 'set' ),
	array( 129, true, true, false, 'reject' ),
	array( 12, true, false, false, 'reject' ),
	array( 0, true, true, false, 'keep' ),
	array( 0, true, true, true, 'clear' ),
	array( 0, false, true, true, 'keep' ),
	array( 12, true, true, true, 'reject' ),
	array( 0, true, false, true, 'reject' ),
	array( 0, true, true, false, 'reject', true ),
) as $index => $case ) {
	[ $length, $enabled, $available, $remove, $expected ] = $case;
	$outage = $case[5] ?? false;
	$_POST = array( 'monthly_backup_password' => str_repeat( '検', $length ) );
	if ( $enabled ) {
		$_POST['monthly_backup_is_check'] = '1';
	}
	if ( $remove ) {
		$_POST['monthly_backup_password_remove'] = '1';
	}
	BackupSettingsFixture::$available = $available;
	BackupSettingsFixture::$operation = 'keep';
	$wpdb->committed = false;
	try {
		sosc_handle_save_settings();
		throw new RuntimeException( 'Expected a settings notice' );
	} catch ( SettingsRedirect $notice ) {
		$actual = $notice->getCode() ? 'reject' : BackupSettingsFixture::$operation;
		if ( $expected !== $actual || $wpdb->committed !== ( 'reject' !== $expected ) ) {
			$failures[] = $index;
		}
	}
}
if ( $failures ) {
	throw new RuntimeException( 'Backup settings cases failed: ' . implode( ', ', $failures ) );
}
echo "Backup settings: 11 cases passed\n";
