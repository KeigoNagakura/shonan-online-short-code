<?php
// Exercise monthly scheduling without writing to the WordPress database or creating archives.
use ShonanOnline\ShortCode\Backup\Plugin;

require dirname( __DIR__ ) . '/src/so-short-code/backup/src/Plugin.php';

define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
$options = array();
$events = array();
$enabled = true;
$fail_hook = '';
$month = '2026-12';

class WP_Error {}
class BackupFixture {
	public static $calls = 0;
	public static $success = false;
	public static function create( $source ) {
		++self::$calls;
		return self::$success ? 'fixture.zip' : new WP_Error();
	}
}
class_alias( BackupFixture::class, 'ShonanOnline\ShortCode\Backup\Manager' );
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sosc_get_value( $key, $default ) { return null === $GLOBALS['enabled'] ? $default : ( $GLOBALS['enabled'] ? '1' : '0' ); }
function sosc_get_values( $keys, $strict = false ) {
	return null === $GLOBALS['enabled'] ? new WP_Error() : array( $keys[0] => sosc_get_value( $keys[0], '0' ) );
}
function wp_date( $format ) { return $GLOBALS['month']; }
function wp_timezone() { return new DateTimeZone( 'Asia/Tokyo' ); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value ) { $GLOBALS['options'][ $key ] = $value; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); }
function wp_next_scheduled( $hook ) { return $GLOBALS['events'][ $hook ] ?? false; }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['events'][ $hook ] ); }
function wp_schedule_single_event( $timestamp, $hook ) {
	if ( $hook === $GLOBALS['fail_hook'] || wp_next_scheduled( $hook ) ) {
		return false;
	}
	$GLOBALS['events'][ $hook ] = $timestamp;
	return true;
}
function __( $message ) { return $message; }
function sanitize_text_field( $message ) { return $message; }
function check_schedule( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

Plugin::run_scheduled_backup();
$retry = wp_next_scheduled( Plugin::RETRY_HOOK );
Plugin::reschedule();
check_schedule( $retry && $retry === wp_next_scheduled( Plugin::RETRY_HOOK ), 'Saving settings lost the retry.' );
$enabled = null;
$pending = $events;
$state = get_option( Plugin::RETRY_KEY );
Plugin::reconcile_schedule();
check_schedule( $pending === $events && $state === get_option( Plugin::RETRY_KEY ), 'Read failure erased pending jobs.' );
foreach ( array( Plugin::CRON_HOOK => 'run_scheduled_backup', Plugin::RETRY_HOOK => 'run_retry_backup' ) as $hook => $callback ) {
	wp_clear_scheduled_hook( $hook );
	Plugin::$callback();
	check_schedule( wp_next_scheduled( $hook ) > time() && 1 === BackupFixture::$calls && $state === get_option( Plugin::RETRY_KEY ), 'Read failure consumed a job.' );
}
$enabled = true;
Plugin::run_retry_backup();
check_schedule( 1 === BackupFixture::$calls, 'An early callback ran the backup.' );
foreach ( array( '2026-12', '2027-01', '2027-01' ) as $month ) {
	check_schedule( wp_next_scheduled( Plugin::RETRY_HOOK ), 'Retry missing.' );
	$options[ Plugin::RETRY_KEY ]['retry_at'] = time() - 1;
	wp_clear_scheduled_hook( Plugin::RETRY_HOOK );
	Plugin::run_retry_backup();
}
check_schedule( ! wp_next_scheduled( Plugin::RETRY_HOOK ) && 4 === BackupFixture::$calls, 'Retry limit reset across months.' );

$fail_hook = Plugin::CRON_HOOK;
Plugin::run_scheduled_backup();
check_schedule( get_option( 'sosc_backup_schedule_error' ), 'Monthly scheduling failure was hidden.' );
$fail_hook = '';
Plugin::reconcile_schedule();
check_schedule( wp_next_scheduled( Plugin::CRON_HOOK ) && ! get_option( 'sosc_backup_schedule_error' ), 'Monthly repair failed.' );

$fail_hook = Plugin::RETRY_HOOK;
Plugin::run_scheduled_backup();
check_schedule( get_option( 'sosc_backup_schedule_error' ), 'Retry failure was hidden.' );
$fail_hook = '';
Plugin::reconcile_schedule();
check_schedule( wp_next_scheduled( Plugin::RETRY_HOOK ) && ! get_option( 'sosc_backup_schedule_error' ), 'Retry repair failed.' );
BackupFixture::$success = true;
$options[ Plugin::RETRY_KEY ]['retry_at'] = time() - 1;
wp_clear_scheduled_hook( Plugin::RETRY_HOOK );
Plugin::run_retry_backup();
$calls = BackupFixture::$calls;
Plugin::run_retry_backup();
check_schedule( $calls === BackupFixture::$calls && ! get_option( Plugin::RETRY_KEY ), 'Stale callback repeated a successful backup.' );
$options[ Plugin::RETRY_KEY ] = array( 'month' => '2026-12', 'count' => 1 );
Plugin::run_retry_backup();
check_schedule( $calls + 1 === BackupFixture::$calls, 'Legacy retry was skipped.' );
// The one-shot monthly event was consumed just before a settings outage.
$enabled = null;
$fail_hook = Plugin::CRON_HOOK;
wp_clear_scheduled_hook( Plugin::CRON_HOOK );
$before = time();
Plugin::run_scheduled_backup();
check_schedule( ! wp_next_scheduled( Plugin::CRON_HOOK ) && get_option( 'sosc_backup_schedule_error' ), 'Failed deferral not reported.' );
$enabled = true;
$fail_hook = '';
Plugin::reconcile_schedule();
$deferred = wp_next_scheduled( Plugin::CRON_HOOK );
check_schedule( $deferred >= $before + HOUR_IN_SECONDS && $deferred <= time() + HOUR_IN_SECONDS, 'Monthly job slipped to next month after a failed deferral.' );
Plugin::reconcile_schedule();
check_schedule( $deferred === wp_next_scheduled( Plugin::CRON_HOOK ) && ! get_option( 'sosc_backup_schedule_error' ), 'Deferred event was not stable.' );
$enabled = false;
Plugin::reschedule();
check_schedule( ! $events, 'Disabling backups left scheduled events.' );
check_schedule( ! get_option( Plugin::DEFERRED_MONTHLY_KEY ), 'Disabled backup retained a deferred monthly event.' );
echo "Backup scheduling and recovery: passed\n";
