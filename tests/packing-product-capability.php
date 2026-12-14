<?php
/** Local read-only check that product packing controls require an administrator. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
$administrators = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $administrators ) {
	throw new RuntimeException( 'Administrator fixture missing.' );
}
wp_set_current_user( (int) $administrators[0] );
$deny = static function ( $caps ) {
	$caps['manage_options'] = false;
	return $caps;
};
add_filter( 'user_has_cap', $deny );
try {
	ob_start();
	\ShonanOnline\ShortCode\Packing\Admin::product_box( (object) array( 'ID' => 1 ) );
	$output = ob_get_clean();
	if ( '' !== $output ) {
		throw new RuntimeException( 'Packing box was visible without administrator capability.' );
	}
	if ( current_user_can( 'manage_options' ) ) {
		throw new RuntimeException( 'Capability filter did not take effect.' );
	}
} finally {
	remove_filter( 'user_has_cap', $deny );
}
echo "Packing product capability: passed\n";
