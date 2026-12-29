<?php
/**
 * Backup module coordinator.
 *
 * @package ShonanOnlineShortCode
 */

namespace ShonanOnline\ShortCode\Backup;

final class Plugin {
	const CRON_HOOK   = 'sosc_monthly_backup';
	const RETRY_HOOK  = 'sosc_monthly_backup_retry';
	const RETRY_KEY   = 'sosc_backup_retry_count';
	const DEFERRED_MONTHLY_KEY = 'sosc_backup_deferred_monthly_at';
	const MAX_RETRIES = 3;

	private static $booted = false;

	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( 'init', array( __CLASS__, 'reconcile_schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled_backup' ) );
		add_action( self::RETRY_HOOK, array( __CLASS__, 'run_retry_backup' ) );
		add_action( 'admin_post_sosc_backup_run', array( Admin::class, 'run_now' ) );
		add_action( 'admin_post_sosc_backup_download', array( Admin::class, 'download' ) );
	}

	public static function enabled() {
		return '1' === sosc_get_value( 'monthly_backup_is_check', '0' );
	}

	/** A failed read must not cancel a schedule or consume a one-shot event. */
	private static function schedule_enabled( $hook = '' ) {
		$settings = sosc_get_values( array( 'monthly_backup_is_check' ), true );
		if ( is_wp_error( $settings ) ) {
			if ( $hook && ! wp_next_scheduled( $hook ) ) {
				$deferred = time() + HOUR_IN_SECONDS;
				// Unlike the retry hook, a consumed monthly event has no retry_at.
				if ( self::CRON_HOOK === $hook ) {
					update_option( self::DEFERRED_MONTHLY_KEY, $deferred, false );
				}
				self::schedule_event( $deferred, $hook );
			}
			return false;
		}
		if ( '1' !== ( $settings['monthly_backup_is_check'] ?? '0' ) ) {
			self::unschedule();
			return false;
		}
		return true;
	}

	public static function reconcile_schedule() {
		if ( ! self::schedule_enabled() ) {
			return;
		}

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			$deferred = (int) get_option( self::DEFERRED_MONTHLY_KEY, 0 );
			self::schedule_event( $deferred > 0 ? $deferred : self::next_timestamp(), self::CRON_HOOK );
		}
		$retry = get_option( self::RETRY_KEY, array() );
		if ( ! empty( $retry['retry_at'] ) && ! wp_next_scheduled( self::RETRY_HOOK ) ) {
			self::schedule_event( (int) $retry['retry_at'], self::RETRY_HOOK );
		}
	}

	public static function reschedule() {
		// Settings are shared with other features. Keep pending and overdue jobs intact.
		self::reconcile_schedule();
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::RETRY_HOOK );
		delete_option( self::RETRY_KEY );
		delete_option( self::DEFERRED_MONTHLY_KEY );
		delete_option( 'sosc_backup_schedule_error' );
	}

	public static function run_scheduled_backup() {
		if ( ! self::schedule_enabled( self::CRON_HOOK ) ) {
			return;
		}

		// Register both the next month and a retry watchdog before starting.
		// A hard PHP timeout cannot otherwise schedule a retry after failure.
		delete_option( self::DEFERRED_MONTHLY_KEY );
		wp_clear_scheduled_hook( self::CRON_HOOK );
		self::schedule_event( self::next_timestamp(), self::CRON_HOOK );
		self::schedule_retry( 0 );
		$result = Manager::create( 'cron' );
		if ( ! is_wp_error( $result ) ) {
			self::clear_retry();
			return;
		}
	}

	public static function run_retry_backup() {
		if ( ! self::schedule_enabled( self::RETRY_HOOK ) ) {
			return;
		}
		$retry_state = get_option( self::RETRY_KEY, array() );
		// Only the monthly job starts a new sequence. A delayed retry can cross a month boundary.
		if ( ! is_array( $retry_state ) || ! isset( $retry_state['count'] ) || ( $retry_state['retry_at'] ?? 0 ) > time() ) {
			return;
		}
		$retry_count = (int) $retry_state['count'];
		if ( $retry_count >= self::MAX_RETRIES ) {
			self::clear_retry();
			return;
		}

		++$retry_count;
		if ( $retry_count < self::MAX_RETRIES ) {
			self::schedule_retry( $retry_count );
		} else {
			update_option(
				self::RETRY_KEY,
				array(
					'month' => wp_date( 'Y-m' ),
					'count' => $retry_count,
				),
				false
			);
		}
		$result = Manager::create( 'cron-retry' );
		if ( ! is_wp_error( $result ) ) {
			self::clear_retry();
		}
	}

	private static function schedule_retry( $retry_count ) {
		wp_clear_scheduled_hook( self::RETRY_HOOK );
		$retry_at = time() + DAY_IN_SECONDS;
		update_option(
			self::RETRY_KEY,
			array(
				'month'    => wp_date( 'Y-m' ),
				'count'    => (int) $retry_count,
				'retry_at' => $retry_at,
			),
			false
		);
		self::schedule_event( $retry_at, self::RETRY_HOOK );
	}

	private static function schedule_event( $timestamp, $hook ) {
		$result = wp_schedule_single_event( $timestamp, $hook, array(), true );
		if ( is_wp_error( $result ) || ! $result ) {
			$message = is_wp_error( $result ) ? $result->get_error_message() : __( '不明なエラー', 'so-short-code' );
			update_option( 'sosc_backup_schedule_error', sanitize_text_field( $message ), false );
			return false;
		}
		self::clear_resolved_schedule_error();
		return true;
	}

	private static function clear_resolved_schedule_error() {
		$retry = get_option( self::RETRY_KEY, array() );
		if ( wp_next_scheduled( self::CRON_HOOK ) && ( empty( $retry['retry_at'] ) || wp_next_scheduled( self::RETRY_HOOK ) ) ) {
			delete_option( 'sosc_backup_schedule_error' );
		}
	}

	private static function clear_retry() {
		wp_clear_scheduled_hook( self::RETRY_HOOK );
		delete_option( self::RETRY_KEY );
		self::clear_resolved_schedule_error();
	}

	public static function next_timestamp() {
		$timezone = wp_timezone();
		$now      = new \DateTimeImmutable( 'now', $timezone );
		$target   = $now->modify( 'last day of this month' )->setTime( 3, 0, 0 );
		if ( $target <= $now ) {
			$target = $now->modify( 'first day of next month' )->modify( 'last day of this month' )->setTime( 3, 0, 0 );
		}

		return $target->getTimestamp();
	}

	public static function deactivate() {
		self::unschedule();
		delete_option( Manager::LOCK_KEY );
	}
}
