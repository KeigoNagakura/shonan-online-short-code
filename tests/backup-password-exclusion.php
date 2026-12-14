<?php
/** Ensure migration snapshots cannot put the stored backup password into an archive. */
$plugin_root = $argv[1] ?? dirname( __DIR__ ) . '/src/so-short-code';
require $plugin_root . '/backup/src/Manager.php';
require $plugin_root . '/backup/src/DatabaseDumper.php';

$wpdb = (object) array( 'prefix' => 'wp_', 'options' => 'wp_options' );
$exclude = new ReflectionMethod( \ShonanOnline\ShortCode\Backup\DatabaseDumper::class, 'row_is_excluded' );
$cases = array(
	array( 'wp_so_short_code', 'monthly_backup_password', true ),
	array( 'wp_so_short_code_backup_20261214120000', 'monthly_backup_password', true ),
	array( 'wp_so_short_code_backup_20261214120000', 'other_setting', false ),
	array( 'wp_so_short_code_backup_invalid', 'monthly_backup_password', false ),
	array( 'other_so_short_code_backup_20261214120000', 'monthly_backup_password', false ),
);
foreach ( $cases as $case ) {
	$actual = $exclude->invoke( null, $case[0], array( 'param_name' => $case[1] ) );
	if ( $actual !== $case[2] ) {
		throw new RuntimeException( 'Unexpected exclusion result for ' . $case[0] . ':' . $case[1] );
	}
}
echo "Backup password row exclusion: passed\n";
