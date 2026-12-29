<?php
/** Local WordPress test. Supply an in-memory LP without changing existing posts. */
use ShonanOnline\ShortCode\FrontDisplay;

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Local WordPress only.' );
}
$ids = array();
$fixture = static function ( $posts, $query ) use ( &$ids ) {
	if ( 'lp' !== $query->get( 'post_type' ) ) {
		return $posts;
	}
	$query->set( 'cache_results', false );
	$slug = $query->get( 'name' );
	if ( ! in_array( $slug, array( '0', 'ordinary', 'protected' ), true ) ) {
		return array();
	}
	$post = new WP_Post( (object) array(
		'ID' => random_int( 1000000000, 2000000000 ), 'post_type' => 'lp', 'post_status' => 'publish',
		'post_name' => $slug, 'post_content' => 'sosc-reveal-media',
		'post_password' => 'protected' === $slug ? wp_generate_password() : '',
	) );
	if ( get_post( $post->ID ) || ! wp_cache_add( $post->ID, $post, 'posts' ) ) {
		throw new RuntimeException( 'Cannot isolate the LP fixture.' );
	}
	$ids[] = $post->ID;
	return array( $post );
};
add_filter( 'posts_pre_query', $fixture, 10, 2 );
try {
	foreach ( array( 'ordinary', 'protected', 'missing', '', '0' ) as $slug ) {
		$content = '[sosc_target_content slug="' . $slug . '"]';
		$expected = in_array( $slug, array( '0', 'ordinary' ), true );
		if ( FrontDisplay::contains( $content, 'sosc-reveal-media' ) !== $expected ) {
			throw new RuntimeException( 'Unexpected asset discovery for slug ' . $slug );
		}
	}
} finally {
	remove_filter( 'posts_pre_query', $fixture, 10 );
	foreach ( $ids as $id ) {
		wp_cache_delete( $id, 'posts' );
	}
}
echo "LP asset discovery: 5 cases passed.\n";
