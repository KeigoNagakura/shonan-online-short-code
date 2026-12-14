<?php
/** Local read-only test for batched setting lookup. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
global $wpdb;
$names = array( 'h1_is_check', 'contents_tm_is_check', 'contents_bm_is_check', 'contact_form_is_check', 'welcart_pick_up_in_store_is_check', 'welcart_service_item_store_is_check', 'font_change_select' );
$before = $wpdb->num_queries;
$values = sosc_get_values( $names );
if ( 1 !== $wpdb->num_queries - $before ) {
	throw new RuntimeException( 'Batched lookup used more than one SQL query.' );
}
foreach ( $names as $name ) {
	if ( ( $values[ $name ] ?? null ) !== sosc_get_value( $name ) ) {
		throw new RuntimeException( 'Batched lookup differs from the current setting.' );
	}
}
$before = $wpdb->num_queries;
sosc_front_assets_required();
if ( 1 !== $wpdb->num_queries - $before ) {
	throw new RuntimeException( 'Front asset decision used more than one SQL query on a non-singular request.' );
}
echo "Settings bulk read: passed\n";
