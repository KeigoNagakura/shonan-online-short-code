<?php
// Standalone regression: a stale maintenance file must not be removed while its owner lives.
$root = sys_get_temp_dir() . '/sosc-maintenance-' . bin2hex( random_bytes( 6 ) ) . '/';
if ( ! mkdir( $root, 0700 ) ) {
    throw new RuntimeException( 'Could not prepare fixture directory.' );
}
define( 'ABSPATH', $root );
define( 'MINUTE_IN_SECONDS', 60 );
class WP_Error {
    public function __construct( public $code, public $message ) {}
}
function __( $text, $domain = '' ) { return $text; }
function wp_delete_file( $path ) { return unlink( $path ); }
function wp_mkdir_p( $path ) { return is_dir( $path ) || mkdir( $path, 0700, true ); }
function wp_is_writable( $path ) { return is_writable( $path ); }
require $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code/backup/src/Manager.php';

foreach ( array( 'sosc-20261212-120000.zip.php', 'sosc-20261212-120000-0123456789abcdef.zip.php' ) as $name ) {
    if ( ! \ShonanOnline\ShortCode\Backup\Manager::is_backup_file_name( $name ) ) {
        throw new RuntimeException( 'Existing or current backup name was rejected.' );
    }
}
foreach ( array( 'sosc-20261212-120000-xyz.zip.php', 'sosc-20261212-120000-0123456789abcdef.zip', '../sosc-20261212-120000.zip.php' ) as $name ) {
    if ( \ShonanOnline\ShortCode\Backup\Manager::is_backup_file_name( $name ) ) {
        throw new RuntimeException( 'Malformed backup name was accepted.' );
    }
}

$file = $root . '.maintenance';
$marker = "<?php // Created temporarily by Shonan Online monthly backup.\n";
file_put_contents( $file, $marker );
touch( $file, time() - 3600 );
$child_code = '$f = fopen($argv[1], "rb"); flock($f, LOCK_EX); fwrite(STDOUT, "ready\n"); fflush(STDOUT); sleep(10);';
$process = proc_open( array( PHP_BINARY, '-r', $child_code, $file ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
if ( ! is_resource( $process ) || "ready\n" !== fgets( $pipes[1] ) ) {
    throw new RuntimeException( 'Could not hold fixture lock.' );
}
try {
    $begin = new ReflectionMethod( \ShonanOnline\ShortCode\Backup\Manager::class, 'begin_maintenance' );
    $blocked = $begin->invoke( null );
    if ( ! $blocked instanceof WP_Error || 'backup_maintenance_active' !== $blocked->code || ! file_exists( $file ) ) {
        throw new RuntimeException( 'Live maintenance file was removed.' );
    }
} finally {
    proc_terminate( $process );
    foreach ( $pipes as $pipe ) { fclose( $pipe ); }
    proc_close( $process );
}
$started = $begin->invoke( null );
if ( true !== $started ) {
    throw new RuntimeException( 'Unlocked stale maintenance file was not reclaimed.' );
}
( new ReflectionMethod( \ShonanOnline\ShortCode\Backup\Manager::class, 'end_maintenance' ) )->invoke( null );
if ( file_exists( $file ) ) {
    throw new RuntimeException( 'Maintenance file remained after completion.' );
}
$storage = $root . 'sosc-backups/private-test';
$prepare = new ReflectionMethod( \ShonanOnline\ShortCode\Backup\Manager::class, 'prepare_storage' );
if ( true !== $prepare->invoke( null, $storage ) ) {
    throw new RuntimeException( 'Protected storage could not be prepared.' );
}
file_put_contents( dirname( $storage ) . '/.htaccess', "Allow from all\n" );
$unsafe = $prepare->invoke( null, $storage );
if ( ! $unsafe instanceof WP_Error || 'backup_protection_invalid' !== $unsafe->code ) {
    throw new RuntimeException( 'Modified access protection was accepted.' );
}
file_put_contents( dirname( $storage ) . '/.htaccess', "Require all denied\nDeny from all\n" );
$web_config = dirname( $storage ) . '/web.config';
unlink( $web_config );
$outside = $root . 'outside.txt';
if ( ! symlink( $outside, $web_config ) ) {
    throw new RuntimeException( 'Could not create dangling-link fixture.' );
}
$linked = $prepare->invoke( null, $storage );
if ( ! $linked instanceof WP_Error || 'backup_protection_invalid' !== $linked->code || file_exists( $outside ) ) {
    throw new RuntimeException( 'Dangling protection link was followed.' );
}
foreach ( array( $storage . '/index.php', dirname( $storage ) . '/index.php', dirname( $storage ) . '/.htaccess', dirname( $storage ) . '/web.config' ) as $path ) {
    unlink( $path );
}
rmdir( $storage );
rmdir( dirname( $storage ) );
rmdir( $root );
echo "Backup maintenance lock: OK\n";
