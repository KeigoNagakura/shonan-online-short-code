<?php
/** Local transaction test for public list counts with protected posts. */
if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
global $wpdb;
if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
	throw new RuntimeException( 'Could not start transaction.' );
}
try {
	$slug = 'sosc-list-fixture-' . substr( wp_generate_uuid4(), 0, 8 );
	$term = wp_insert_term( $slug, 'category', array( 'slug' => $slug ) );
	if ( is_wp_error( $term ) ) {
		throw new RuntimeException( 'Could not create category.' );
	}
	foreach ( array( '', '', 'fixture-password' ) as $index => $password ) {
		$id = wp_insert_post( array(
			'post_title'     => 'Fixture ' . $index,
			'post_status'    => 'publish',
			'post_type'      => 'post',
			'post_mime_type' => 'item',
			'post_password'  => $password,
			'post_date'      => gmdate( 'Y-m-d H:i:s', time() - ( 2 - $index ) * 60 ),
		), true );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( 'Could not create post.' );
		}
		wp_set_post_categories( $id, array( (int) $term['term_id'] ) );
	}
	$items = SoScGetItemsPostOfCategory( $slug, 2 );
	if ( 2 !== count( $items ) || array_filter( $items, static function ( $item ) { return '' !== $item['post_password']; } ) ) {
		throw new RuntimeException( 'Item list count or password filter is wrong.' );
	}
	$news = get_posts( array( 'category_name' => $slug, 'posts_per_page' => 2, 'orderby' => 'date', 'order' => 'DESC', 'has_password' => false ) );
	if ( 2 !== count( $news ) || array_filter( $news, static function ( $post ) { return '' !== $post->post_password; } ) ) {
		throw new RuntimeException( 'News list count or password filter is wrong.' );
	}
	echo "List password count: passed\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
}
