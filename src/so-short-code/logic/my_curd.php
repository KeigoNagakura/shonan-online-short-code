<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * =======================================
 * プラグイン用テーブル読み書き機能
 * =======================================
 */
/**
 * 読み込み処理
 */
function sosc_get_value( $param_name, $default = null ) {
	global $wpdb;
	$table = $wpdb->prefix . 'so_short_code';

	$param_name = sanitize_key( $param_name ); // 英数_ハイフン想定（より自由なら sanitize_text_field に）
	if ( '' === $param_name ) {
		return $default;
	}

	$sql = "SELECT param_value FROM {$table} WHERE param_name = %s ORDER BY id DESC LIMIT 1";
	$val = $wpdb->get_var( $wpdb->prepare( $sql, $param_name ) );

	// null のとき default
	return ( null === $val ) ? $default : $val;
}

/** Strict reads return WP_Error instead of treating failure or conflicting rows as defaults. */
function sosc_get_values( $param_names, $strict = false ) {
	global $wpdb;
	$names = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $param_names ) ) ) );
	if ( ! $names ) {
		return array();
	}
	$table = $wpdb->prefix . 'so_short_code';
	$placeholders = implode( ', ', array_fill( 0, count( $names ), '%s' ) );
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT param_name, param_value FROM {$table} WHERE param_name IN ({$placeholders}) ORDER BY id ASC", $names ), ARRAY_A );
	if ( $strict && ( ! is_array( $rows ) || $wpdb->last_error ) ) {
		return new WP_Error( 'settings_read_failed', '設定を読み取れませんでした。データベースの状態を確認してください。' );
	}
	$values = array();
	foreach ( (array) $rows as $row ) {
		$key = $row['param_name'];
		if ( $strict && ( ! in_array( $key, $names, true ) || ( array_key_exists( $key, $values ) && $values[ $key ] !== $row['param_value'] ) ) ) {
			return new WP_Error( 'settings_conflict', '設定名または設定値に不整合があります。重複設定を確認してください。' );
		}
		$values[ $key ] = $row['param_value'];
	}
	return $values;
}

/**
 * upsert処理
 * ※あれば更新・なければ追加
 */
function sosc_set_value( $param_name, $param_value ) {
	global $wpdb;
	$table = $wpdb->prefix . 'so_short_code';

	$param_name = sanitize_key( $param_name );
	if ( '' === $param_name ) {
		return new WP_Error( 'invalid_param_name', 'param_name が不正です' );
	}

	// param_value は text 想定。HTML を許容するなら wp_kses_post() にする
	if ( is_array( $param_value ) || is_object( $param_value ) ) {
		// 配列/オブジェクトなら JSON で保存する運用に（必要なければ削ってOK）
		$param_value = wp_json_encode( $param_value, JSON_UNESCAPED_UNICODE );
		if ( false === $param_value ) {
			return new WP_Error( 'invalid_param_value', __( 'The setting could not be encoded as JSON.', 'so-short-code' ) );
		}
	} else {
		$param_value = (string) $param_value;
	}

	// 既存チェック（同名が複数あり得る設計なので "最新1件" を想定）
	$exists = $wpdb->get_var(
		$wpdb->prepare( "SELECT id FROM {$table} WHERE param_name = %s ORDER BY id DESC LIMIT 1", $param_name )
	);
	if ( $wpdb->last_error ) {
		return new WP_Error( 'settings_lookup_failed', '既存設定を確認できなかったため、保存を中止しました。' );
	}

	if ( $exists ) {
		$ok = $wpdb->update(
			$table,
			array( 'param_value' => $param_value ),
			array( 'id' => (int) $exists ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $ok ) {
			return new WP_Error( 'db_update_failed', '設定を更新できませんでした。' );
		}
		return 'updated';
	} else {
		$ok = $wpdb->insert(
			$table,
			array(
				'param_name'  => $param_name,
				'param_value' => $param_value,
			),
			array( '%s', '%s' )
		);
		if ( false === $ok ) {
			return new WP_Error( 'db_insert_failed', '設定を登録できませんでした。' );
		}
		return 'inserted';
	}
}
/**
 * 削除処理
 */
function sosc_delete_by_name( $param_name ) {
	global $wpdb;
	$table = $wpdb->prefix . 'so_short_code';

	$param_name = sanitize_key( $param_name );
	if ( '' === $param_name ) {
		return new WP_Error( 'invalid_param_name', 'param_name が不正です' );
	}

	// 同名が複数ある可能性があるので、全部消すならこれでOK
	$ok = $wpdb->delete( $table, array( 'param_name' => $param_name ), array( '%s' ) );

	if ( false === $ok ) {
		return new WP_Error( 'db_delete_failed', '設定を削除できませんでした。' );
	}
	return (int) $ok; // 削除件数
}
