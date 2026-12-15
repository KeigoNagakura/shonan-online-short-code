<?php
// Run with wp eval-file in the isolated local WordPress DB. All fixture writes roll back.
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
global $wpdb;
$table = \ShonanOnline\ShortCode\Packing\Database::table( 'orders' );
$now = \ShonanOnline\ShortCode\Packing\Database::now();
$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status=%s AND expires_at IS NOT NULL AND expires_at < %s", 'temporary', $now ) );
if ( 0 !== $existing ) {
	throw new RuntimeException( 'Existing expired temporary orders prevent an isolated maintenance test.' );
}
if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
	throw new RuntimeException( 'Could not start fixture transaction.' );
}
try {
	$expired = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
	$ids = array();
	foreach ( array( 'temporary' => '{}', 'confirmed' => '{}' ) as $status => $snapshot ) {
		$inserted = $wpdb->insert( $table, array(
			'pre_order_id' => 'sosc-maintenance-' . wp_generate_uuid4(),
			'status' => $status,
			'snapshot' => $snapshot,
			'expires_at' => $expired,
			'created_at' => $expired,
			'updated_at' => $expired,
			'history' => '[]',
		) );
		if ( 1 !== $inserted ) {
			throw new RuntimeException( 'Could not create maintenance fixture.' );
		}
		$ids[ $status ] = (int) $wpdb->insert_id;
	}
	if ( is_wp_error( sosc_set_value( 'packing_feature_is_check', '0' ) ) ) {
		throw new RuntimeException( 'Could not disable packing in the fixture transaction.' );
	}
	$mock_reserved = true;
	$clears = 0;
	$schedules = 0;
	$hook = \ShonanOnline\ShortCode\Packing\Plugin::DAILY_HOOK;
	add_filter( 'pre_get_scheduled_event', static function ( $event, $event_hook ) use ( $hook, &$mock_reserved ) {
		return $hook === $event_hook ? ( $mock_reserved ? (object) array( 'timestamp' => time() + HOUR_IN_SECONDS ) : false ) : $event;
	}, 10, 2 );
	add_filter( 'pre_clear_scheduled_hook', static function ( $result, $event_hook ) use ( $hook, &$clears, &$mock_reserved ) {
		if ( $hook !== $event_hook ) {
			return $result;
		}
		++$clears;
		$mock_reserved = false;
		return 1;
	}, 10, 2 );
	add_filter( 'pre_schedule_event', static function ( $result, $event ) use ( $hook, &$schedules ) {
		if ( $hook !== $event->hook ) {
			return $result;
		}
		++$schedules;
		return true;
	}, 10, 2 );
	\ShonanOnline\ShortCode\Packing\Plugin::schedule();
	\ShonanOnline\ShortCode\Packing\Plugin::schedule();
	if ( 1 !== $clears || 0 !== $schedules ) {
		throw new RuntimeException( 'Disabled packing did not remove its reservation once and keep it removed.' );
	}
	$disabled = \ShonanOnline\ShortCode\Packing\Maintenance::run();
	$temporary = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id=%d", $ids['temporary'] ) );
	if ( ! is_wp_error( $disabled ) || 'maintenance_order_lookup_unavailable' !== $disabled->get_error_code() || 'temporary' !== $temporary ) {
		throw new RuntimeException( 'Disabled packing ran maintenance or modified a temporary order.' );
	}
	if ( is_wp_error( sosc_set_value( 'packing_feature_is_check', '1' ) ) ) {
		throw new RuntimeException( 'Could not re-enable packing in the fixture transaction.' );
	}
	\ShonanOnline\ShortCode\Packing\Plugin::schedule();
	if ( 1 !== $schedules ) {
		throw new RuntimeException( 'Re-enabled packing did not restore the daily reservation.' );
	}
	$original_usces = $GLOBALS['usces'] ?? null;
	$GLOBALS['usces'] = new stdClass();
	try {
		$unavailable = \ShonanOnline\ShortCode\Packing\Maintenance::run();
		if ( ! is_wp_error( $unavailable ) || 'maintenance_order_lookup_unavailable' !== $unavailable->get_error_code() || (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id=%d", $ids['temporary'] ) ) !== 1 ) {
			throw new RuntimeException( 'Maintenance removed a temporary order without Welcart lookup.' );
		}
	} finally {
		$GLOBALS['usces'] = $original_usces;
	}
	$GLOBALS['usces'] = new class {
		public function get_order_id_by_pre_order_id( $pre_order_id ) {
			global $wpdb;
			$wpdb->last_error = 'fixture lookup failure';
			return null;
		}
	};
	try {
		$failed = \ShonanOnline\ShortCode\Packing\Maintenance::run();
		if ( ! is_wp_error( $failed ) || 'maintenance_order_lookup_failed' !== $failed->get_error_code() || (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id=%d", $ids['temporary'] ) ) !== 1 ) {
			throw new RuntimeException( 'Maintenance removed an order after a Welcart lookup error.' );
		}
	} finally {
		$GLOBALS['usces'] = $original_usces;
	}
	$result = \ShonanOnline\ShortCode\Packing\Maintenance::run();
	if ( is_wp_error( $result ) || true !== $result ) {
		throw new RuntimeException( 'Maintenance failed on isolated fixture.' );
	}
	$temporary = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id=%d", $ids['temporary'] ) );
	$confirmed = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id=%d", $ids['confirmed'] ) );
	if ( null !== $temporary || 'confirmed' !== $confirmed ) {
		throw new RuntimeException( 'Maintenance did not preserve confirmed orders while removing expired temporary orders.' );
	}
	echo "Packing maintenance guarded cleanup: OK\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
}
