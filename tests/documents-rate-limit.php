<?php
/** Local WP-CLI test. Invoke several workers with the same unique fixture ID, then verify. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() || ! preg_match( '/\A[a-f0-9]{32}\z/', $args[1] ?? '' ) ) {
	throw new RuntimeException( 'Expected a local WordPress fixture ID.' );
}

use ShonanOnline\ShortCode\Documents\Download;

global $wpdb;
$identity = 'test:' . $args[1];
$window = 1;
$key = '_transient_sosc_doc_' . hash_hmac( 'sha256', $identity . '|' . $window, wp_salt( 'nonce' ) );
$timeout = str_replace( '_transient_', '_transient_timeout_', $key );
$consume = new ReflectionMethod( Download::class, 'consume_attempt' );
$consume->setAccessible( true );

if ( 'worker' === $args[0] ) {
	$accepted = 0;
	for ( $i = 0; $i < 5; ++$i ) {
		$result = $consume->invoke( null, $identity, 10, $window );
		if ( null === $result ) {
			throw new RuntimeException( 'A concurrent claim failed in the database.' );
		}
		$accepted += (int) $result;
	}
	echo $accepted . PHP_EOL;
	return;
}

if ( 'verify' !== $args[0] ) {
	throw new RuntimeException( 'Expected worker or verify.' );
}

try {
	$count = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	if ( '10' !== (string) $count || false !== $consume->invoke( null, $identity, 10, $window ) ) {
		throw new RuntimeException( 'The counter did not stop at exactly ten claims.' );
	}
	delete_option( $key );
	$break_write = static function ( $sql ) use ( $wpdb ) {
		return strpos( $sql, "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1" ) === 0 ? 'INVALID FIXTURE STATEMENT' : $sql;
	};
	add_filter( 'query', $break_write );
	$previous = $wpdb->suppress_errors( true );
	try {
		if ( null !== $consume->invoke( null, $identity, 10, $window ) ) {
			throw new RuntimeException( 'A database error was treated as a limit rejection.' );
		}
	} finally {
		$wpdb->suppress_errors( $previous );
		remove_filter( 'query', $break_write );
	}
	delete_option( $key );
	$limit_cleanup = static function ( $sql ) use ( $wpdb, $timeout ) {
		return strpos( $sql, "DELETE counter, expiry FROM {$wpdb->options}" ) === 0
			? $sql . $wpdb->prepare( ' AND expiry.option_name = %s', $timeout ) : $sql;
	};
	add_filter( 'query', $limit_cleanup );
	try {
		Download::cleanup();
	} finally {
		remove_filter( 'query', $limit_cleanup );
	}
	if ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $timeout ) ) ) {
		throw new RuntimeException( 'Cleanup did not remove an orphaned expiration.' );
	}
	echo "Counter cap, database failure and orphan cleanup passed.\n";
} finally {
	delete_option( $key );
	delete_option( $timeout );
}
