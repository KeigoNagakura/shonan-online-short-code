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
			'post_name'      => $slug . '-' . $index,
			'post_excerpt'   => 0 === $index ? '0' : '',
			'post_content'   => '<p>Body ' . $index . '</p>',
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
	$failures = array();
	foreach ( array( '', '   ', 'javascript:void(0)' ) as $link ) {
		if ( '' !== sosc_blog_card01( array( 'slug' => $slug . '-0', 'link' => $link ) ) ) {
			$failures[] = 'invalid link';
		}
	}
	$card = sosc_blog_card01( array( 'slug' => $slug . '-0', 'link' => '/example/' ) );
	if ( ! str_contains( $card, 'href="/example/"' ) || ! str_contains( $card, '>0</div>' ) || str_contains( $card, 'Body 0' ) ) {
		$failures[] = 'zero excerpt';
	}
	$list = sosc_info_list04( array( 'slug' => $slug, 'list' => 2 ) );
	if ( ! str_contains( $list, 'Body 1' ) || ! str_contains( $list, '>0</div>' ) || str_contains( $list, 'Body 2' ) ) {
		$failures[] = 'card list';
	}
	if ( $failures ) {
		throw new RuntimeException( implode( ', ', $failures ) );
	}
	echo "Blog card links and excerpts: passed.\n";
	$items = SoScGetItemsPostOfCategory( $slug, 2 );
	if ( 2 !== count( $items ) || array_filter( $items, static function ( $item ) { return '' !== $item['post_password']; } ) ) {
		throw new RuntimeException( 'Item list count or password filter is wrong.' );
	}
	$news = get_posts( array( 'category_name' => $slug, 'posts_per_page' => 2, 'orderby' => 'date', 'order' => 'DESC', 'has_password' => false ) );
	if ( 2 !== count( $news ) || array_filter( $news, static function ( $post ) { return '' !== $post->post_password; } ) ) {
		throw new RuntimeException( 'News list count or password filter is wrong.' );
	}
	// WP_Query ignores category_name="0". Check the actual shortcodes with an unrelated post.
	if ( ! get_category_by_slug( '0' ) ) {
		$zero = wp_insert_term( '0', 'category', array( 'slug' => '0' ) );
		if ( is_wp_error( $zero ) ) {
			throw new RuntimeException( 'Could not create category zero.' );
		}
		$target = wp_insert_post( array(
			'post_title'    => 'Zero category fixture',
			'post_status'   => 'publish',
			'post_category' => array( $zero['term_id'] ),
		), true );
		if ( is_wp_error( $target ) ) {
			throw new RuntimeException( 'Could not create category zero post.' );
		}
		foreach ( range( 1, 5 ) as $number ) {
			$html = do_shortcode( '[sosc_info_list0' . $number . ' slug="0" list="10"]' );
			if ( false === strpos( $html, 'Zero category fixture' ) || false !== strpos( $html, 'Fixture ' ) ) {
				throw new RuntimeException( 'Wrong category in info list ' . $number );
			}
		}
		echo "Zero category: all five news lists passed.\n";
	}
	echo "List password count: passed\n";
} finally {
	$wpdb->query( 'ROLLBACK' );
}
