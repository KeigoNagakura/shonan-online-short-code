<?php
/** Read-only check of backup scope in the local WordPress database. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
$class = \ShonanOnline\ShortCode\Backup\DatabaseDumper::class;
$objects = ( new ReflectionMethod( $class, 'database_objects' ) )->invoke( null );
if ( is_wp_error( $objects ) ) { throw new RuntimeException( $objects->get_error_code() ); }
$result = ( new ReflectionMethod( $class, 'validate_site_boundary' ) )->invoke( null, $objects );
if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_code() ); }
echo 'Local backup boundary: passed; tables=' . count( $objects['tables'] ) . '; views=' . count( $objects['views'] ) . "\n";
