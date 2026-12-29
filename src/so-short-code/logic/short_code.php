<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** Fetch news posts, including the valid slug "0" that WP_Query treats as empty. */
function sosc_get_info_posts( $slug, $limit, $exclude_protected = false ) {
	$args = array(
		'posts_per_page' => $limit,
		'orderby'        => 'date',
		'order'          => 'DESC',
	);
	if ( '0' === trim( (string) $slug ) ) {
		$category = get_category_by_slug( '0' );
		if ( ! $category ) {
			return array();
		}
		$args['cat'] = $category->term_id;
	} else {
		$args['category_name'] = $slug;
	}
	if ( $exclude_protected ) {
		$args['has_password'] = false;
	}
	return get_posts( $args );
}

/**
 * お知らせ系
 */
require_once 'short-code/list/info_list01.php';
require_once 'short-code/list/info_list02.php';
require_once 'short-code/list/info_list03.php';
require_once 'short-code/list/info_list04.php';    // blog_card01とセット
require_once 'short-code/list/info_list05.php';
require_once 'short-code/list/wc_item_list01.php'; // wc_item_card01とセット
require_once 'short-code/list/wc_item_list02.php'; // wc_item_card02とセット
require_once 'short-code/list/wc_item_list03.php'; // wc_item_card03とセット

/**
 * タグ表示
 */
require_once 'short-code/tag/tag_view01.php';

/**
 * ブログカード
 */
require_once 'short-code/card/blog_card01.php';
require_once 'short-code/card/wc_item_card01.php';
require_once 'short-code/card/wc_item_card02.php';
require_once 'short-code/card/wc_item_card03.php';

/**
 * その他
 */
require_once 'short-code/other/target_content.php';
