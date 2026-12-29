<?php
/** Standalone fault injection. No connection to a WordPress database. */
define( 'ABSPATH', __DIR__ );
define( 'ARRAY_A', 'ARRAY_A' );
class WP_Error {
	public function __construct( public $code, public $message ) {}
}
function get_option( $key, $fallback = false ) { return $GLOBALS['options'][ $key ] ?? $fallback; }
function update_option( $key, $value ) { $GLOBALS['options'][ $key ] = $value; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
function sanitize_key( $value ) { return $value; }
function esc_sql( $value ) { return $value; }
function wp_unslash( $value ) { return $value; }
require dirname( __DIR__ ) . '/src/so-short-code/logic/init_plugin_table.php';
require dirname( __DIR__ ) . '/src/so-short-code/packing/src/Admin.php';

class MigrationFixture {
	public $prefix = 'test_';
	public $last_error = '';
	public $deletes = 0;
	public function __construct( public $mode ) {}
	public function prepare( $sql, ...$args ) { return vsprintf( str_replace( '%s', "'%s'", $sql ), $args ); }
	public function get_results( $sql ) {
		if ( 'scan' === $this->mode ) {
			$this->last_error = 'fixture';
			return array();
		}
		return array( array( 'param_name' => 'flag', 'row_count' => '2', 'value_count' => 'conflict' === $this->mode ? '2' : '1' ) );
	}
	public function get_var( $sql ) {
		if ( str_contains( $sql, 'information_schema' ) ) {
			return match ( $this->mode ) { 'index' => null, 'alter' => '0', default => '1' };
		}
		return 'missing' === $this->mode ? null : '2';
	}
	public function query( $sql ) {
		if ( str_starts_with( $sql, 'INSERT' ) && 'copy' === $this->mode ) {
			return 0;
		}
		if ( str_starts_with( $sql, 'ALTER' ) && 'alter' === $this->mode ) {
			return false;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			++$this->deletes;
			if ( getenv( 'SHOW_FIXTURE_SQL' ) ) { echo $sql . ";\n"; }
			return match ( $this->mode ) {
				'failed', 'manual' => false, 'changed' => 0, default => 1,
			};
		}
		return 1;
	}
}
$failures = array();
foreach ( array( 'scan', 'missing', 'failed', 'changed', 'conflict', 'index', 'ok', 'manual', 'copy', 'alter', 'resolved' ) as $mode ) {
	$wpdb = new MigrationFixture( $mode );
	$options = array();
	if ( in_array( $mode, array( 'manual', 'resolved' ), true ) ) {
		$options['sosc_settings_migration_blocked'] = array( 'flag', 'next' );
		$options['sosc_settings_migration_backup'] = 'fixture';
		$_POST = array( 'param_name' => 'flag', 'keep_id' => '2' );
		$method = new ReflectionMethod( \ShonanOnline\ShortCode\Packing\Admin::class, 'resolve_settings_duplicate' );
		$result = $method->invoke( null );
		$remaining = 'manual' === $mode ? array( 'flag', 'next' ) : array( 'next' );
		if ( ( 'manual' === $mode ) !== ( $result instanceof WP_Error ) || $remaining !== get_option( 'sosc_settings_migration_blocked' ) ) {
			$failures[] = $mode;
		}
		continue;
	}
	sosc_migrate_settings_uniqueness();
	$success = 'ok' === $mode;
	$expected = in_array( $mode, array( 'scan', 'missing', 'conflict', 'copy' ), true ) ? 0 : 1;
	if ( $expected !== $wpdb->deletes || $success !== ( '1' === get_option( 'sosc_settings_unique_migration_version' ) )
		|| $success === (bool) get_option( 'sosc_settings_migration_blocked' ) ) {
		$failures[] = $mode;
	}
}
if ( $failures ) {
	throw new RuntimeException( 'Migration failed: ' . implode( ', ', $failures ) );
}
echo "Settings migration: 11 cases passed.\n";
