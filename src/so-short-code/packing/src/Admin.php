<?php
/**
 * Packing administration screens.
 *
 * @package ShonanOnlineShortCode
 */

namespace ShonanOnline\ShortCode\Packing;

final class Admin {
	public static function register_menu() {
		if ( ! sosc_welcart_is_available() ) {
			return;
		}
		if ( current_user_can( 'wel_manage_order' ) ) {
			add_submenu_page( 'usces_orderlist', '箱詰め個別対応', '箱詰め個別対応', 'wel_manage_order', 'sosc_packing_individual', array( __CLASS__, 'individual_orders_page' ) );
		}
		if ( ! Settings::feature_selected() ) {
			return;
		}
		add_submenu_page( 'sosc_menu', '箱詰め設定', '箱詰め設定', 'manage_options', 'sosc_packing', array( __CLASS__, 'page' ) );
	}

	public static function page() {
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';

		if ( ! isset( $tabs[ $tab ] ) || ! current_user_can( $tabs[ $tab ]['capability'] ) ) {
			$tab = current_user_can( 'manage_options' ) ? 'dashboard' : 'individual';
		}

		call_user_func( array( __CLASS__, $tabs[ $tab ]['callback'] ) );
	}

	public static function register_product_hooks() {
		add_filter( 'usces_filter_up_item_sku_meta_value', array( __CLASS__, 'retain_sku_weight' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_product_box' ) );
		add_action( 'save_post', array( __CLASS__, 'save_product_box' ), 20, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'product_save_notice' ) );
	}

	/** Welcart replaces the entire row on a standard SKU edit, omitting weight. */
	public static function retain_sku_weight( $values ) {
		global $wpdb;
		if ( array_key_exists( 'weight', $values ) || 'item_sku_ajax' !== ( $_POST['action'] ?? '' ) ) {
			return $values;
		}
		$post_id = self::csv_identifier( $_POST['ID'] ?? '' );
		$meta_id = self::csv_identifier( $_POST['skumetaid'] ?? '' );
		if ( $post_id && $meta_id && current_user_can( 'wel_publish_products', $post_id ) ) {
			$values['weight'] = $wpdb->get_var( $wpdb->prepare( "SELECT weight FROM {$wpdb->prefix}usces_skus WHERE post_id=%d AND meta_id=%d", $post_id, $meta_id ) );
		}
		return $values;
	}

	private static function product_edit_url( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'wel_publish_products', $post_id ) ) {
			return '';
		}
		return add_query_arg( array( 'page' => 'usces_itemedit', 'action' => 'edit', 'post' => $post_id ), admin_url( 'admin.php' ) );
	}

	public static function add_product_box() {
		if ( ! sosc_welcart_is_available() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		add_meta_box( 'sosc-packing-product', '箱詰め設定', array( __CLASS__, 'product_box' ), 'post', 'normal', 'default' );
	}

	private static function is_welcart_item( $post_id ) {
		return 'item' === get_post_mime_type( $post_id );
	}

	public static function product_box( $post ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::is_welcart_item( $post->ID ) ) {
			echo '<p>Welcart商品でのみ使用できます。</p>';
			return;
		}
		global $wpdb;
		$product    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'products' ) . ' WHERE post_id = %d', $post->ID ), ARRAY_A );
		$rows       = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, code, name, weight FROM {$wpdb->prefix}usces_skus WHERE post_id = %d ORDER BY sort, meta_id", $post->ID ), ARRAY_A );
		$saved_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'skus' ) . ' WHERE post_id = %d', $post->ID ), ARRAY_A );
		$saved      = array();
		foreach ( $saved_rows as $saved_row ) {
			$saved[ (int) $saved_row['sku_meta_id'] ] = $saved_row;
		}
		wp_nonce_field( 'sosc_packing_product_' . $post->ID, 'sosc_packing_product_nonce' );
		$editing = Settings::product_controls();
		if ( ! $rows ) {
			echo '<p>WelcartでSKUを登録し、商品画面を開き直すと、SKUごとの箱詰め設定を入力できます。</p>';
		}
		$use_weight = '1' === (string) $editing['use_weight'];
		$use_cool   = '1' === (string) $editing['use_cool'];
		$use_flat   = '1' === (string) $editing['use_keep_flat'];
		$use_margin = '1' === (string) $editing['use_margin'];
		// A product tab can remain open while another tab changes the basic settings.
		echo '<input type="hidden" name="sosc_packing_controls" value="' . esc_attr( implode( ',', array_keys( array_filter( array( 'cool' => $use_cool, 'flat' => $use_flat, 'padding' => $use_margin ) ) ) ) ) . '">';
		if ( $use_cool || $use_flat ) {
			echo '<p>';
			if ( $use_cool ) {
				echo '<label><input type="checkbox" name="sosc_packing_cool" value="1" ' . checked( ! empty( $product['cool_required'] ), true, false ) . '> クール便必須</label>';
			}
			if ( $use_flat ) {
				echo $use_cool ? '　' : '';
				echo '<label><input type="checkbox" name="sosc_packing_flat" value="1" ' . checked( ! empty( $product['keep_flat'] ), true, false ) . '> 天地固定</label>';
			}
			echo '</p>';
		}
		echo '<div style="position:relative;overflow-x:auto" tabindex="0" role="region" aria-label="SKU別の箱詰め設定"><table class="widefat striped"><thead><tr><th scope="col">SKU</th><th scope="col">幅(mm)</th><th scope="col">奥行(mm)</th><th scope="col">高さ(mm)</th>';
		if ( $use_margin ) {
			echo '<th scope="col">マージン必要</th><th scope="col">マージン(mm)</th>';
		}
		if ( $use_weight ) {
			echo '<th scope="col">重量(g)</th>';
		}
		echo '</tr></thead><tbody>';
		$dimension_labels = array(
			'width'  => '幅',
			'length' => '奥行',
			'depth'  => '高さ',
		);
		foreach ( $rows as $row ) {
			$id  = (int) $row['meta_id'];
			$sku = isset( $saved[ $id ] ) ? $saved[ $id ] : null;
			echo '<tr><td>' . esc_html( $row['code'] . ' ' . $row['name'] ) . '<input type="hidden" name="sosc_packing_skus[' . esc_attr( $id ) . '][meta_id]" value="' . esc_attr( $id ) . '"></td>';
			foreach ( array( 'width', 'length', 'depth' ) as $field ) {
				$input_id = 'sosc-packing-sku-' . $id . '-' . $field;
				echo '<td><label class="screen-reader-text" for="' . esc_attr( $input_id ) . '">' . esc_html( $row['code'] . ' ' . $dimension_labels[ $field ] ) . '</label><input id="' . esc_attr( $input_id ) . '" class="small-text" type="number" min="1" max="10000" name="sosc_packing_skus[' . esc_attr( $id ) . '][' . esc_attr( $field ) . ']" value="' . esc_attr( $sku ? $sku[ $field ] : '' ) . '"></td>';
			}
			if ( $use_margin ) {
				$margin_id = 'sosc-packing-sku-' . $id . '-margin';
				$required  = ! empty( $sku['margin_required'] );
				echo '<td><label><span class="screen-reader-text">' . esc_html( $row['code'] . ' マージン必要' ) . '</span><input type="checkbox" class="sosc-margin-toggle" aria-controls="' . esc_attr( $margin_id ) . '" name="sosc_packing_skus[' . esc_attr( $id ) . '][margin_required]" value="1" ' . checked( $required, true, false ) . '></label></td>';
				echo '<td><label class="screen-reader-text" for="' . esc_attr( $margin_id ) . '">' . esc_html( $row['code'] . ' マージン' ) . '</label><input id="' . esc_attr( $margin_id ) . '" class="small-text" type="number" min="0" max="1000" name="sosc_packing_skus[' . esc_attr( $id ) . '][margin]" value="' . esc_attr( $sku ? $sku['margin'] : '0' ) . '" ' . disabled( ! $required, true, false ) . '></td>';
			}
			if ( $use_weight ) {
				$weight = Settings::sku_weight( $row['weight'] );
				echo '<td><label><span class="screen-reader-text">' . esc_html( $row['code'] . ' 重量(g)' ) . '</span><input type="number" min="1" max="1000000" step="1" placeholder="未設定" name="sosc_packing_skus[' . esc_attr( $id ) . '][weight]" value="' . esc_attr( false === $weight ? '' : $weight ) . '" ' . disabled( ! current_user_can( 'wel_publish_products', $post->ID ), true, false ) . '></label></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><p class="description">';
		if ( $use_weight ) {
			echo '重量は1～1,000,000gの整数で入力します。空欄のSKUは重量を変更しません。';
		}
		echo '寸法は箱詰め対象SKUで必須です。</p>';
		if ( ! $use_margin ) {
			return;
		}
		wp_print_inline_script_tag(
			'document.querySelectorAll(".sosc-margin-toggle").forEach(function (toggle) {
				const field = document.getElementById(toggle.getAttribute("aria-controls"));
				if (!field) return;
				function syncMargin() {
					field.disabled = !toggle.checked;
				}
				toggle.addEventListener("change", syncMargin);
				window.addEventListener("pageshow", syncMargin);
				syncMargin();
			});'
		);
	}

	public static function save_product_box( $post_id, $post ) {
		if ( ! isset( $_POST['sosc_packing_product_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sosc_packing_product_nonce'] ) ), 'sosc_packing_product_' . $post_id ) ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $post_id ) || ! self::is_welcart_item( $post_id ) ) {
			return;
		}
		global $wpdb;
		$before = array(
			'product' => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'products' ) . ' WHERE post_id=%d', $post_id ), ARRAY_A ),
			'skus'    => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'skus' ) . ' WHERE post_id=%d ORDER BY sku_meta_id', $post_id ), ARRAY_A ),
		);
		$now    = Database::now();
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			self::set_product_save_error( 'データベースのトランザクションを開始できませんでした。' );
			return;
		}
		$old_cool = (int) ( $before['product']['cool_required'] ?? 0 );
		$old_flat = (int) ( $before['product']['keep_flat'] ?? 0 );
		$editing = Settings::product_controls();
		$controls = isset( $_POST['sosc_packing_controls'] ) && is_string( $_POST['sosc_packing_controls'] )
			? explode( ',', sanitize_text_field( wp_unslash( $_POST['sosc_packing_controls'] ) ) )
			: array( 'cool', 'flat', 'padding' );
		$cool = '1' === $editing['use_cool'] && in_array( 'cool', $controls, true ) ? (int) ! empty( $_POST['sosc_packing_cool'] ) : $old_cool;
		$flat = '1' === $editing['use_keep_flat'] && in_array( 'flat', $controls, true ) ? (int) ! empty( $_POST['sosc_packing_flat'] ) : $old_flat;
		$changed  = $cool !== $old_cool || $flat !== $old_flat;
		$saved   = array_column( $before['skus'], null, 'sku_meta_id' );
		$use_margin = '1' === $editing['use_margin'] && in_array( 'padding', $controls, true );
		// Values are validated field-by-field below.
		$rows = isset( $_POST['sosc_packing_skus'] ) && is_array( $_POST['sosc_packing_skus'] ) ? wp_unslash( $_POST['sosc_packing_skus'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		foreach ( $rows as $meta_id => $row ) {
			$meta_id = self::csv_identifier( (string) $meta_id );
			if ( false === $meta_id || ! is_array( $row ) || ! isset( $row['width'], $row['length'], $row['depth'] ) || ( $use_margin && ! empty( $row['margin_required'] ) && ! isset( $row['margin'] ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( 'SKUの入力形式が不正です。' );
				return;
			}
			$sku = $wpdb->get_row( $wpdb->prepare( "SELECT code,weight FROM {$wpdb->prefix}usces_skus WHERE meta_id = %d AND post_id = %d FOR UPDATE", $meta_id, $post_id ) );
			if ( ! $sku ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( 'SKUを確認できませんでした。商品画面を開き直してください。' );
				return;
			}
			if ( '1' === $editing['use_weight'] && isset( $row['weight'] ) && '' !== $row['weight'] ) {
				$weight = Settings::sku_weight( $row['weight'] );
				if ( false === $weight || ! current_user_can( 'wel_publish_products', $post_id ) ) {
					$wpdb->query( 'ROLLBACK' );
					self::set_product_save_error( 'SKU ' . $sku->code . ' の重量を保存できません。商品編集権限と1～1,000,000gの整数入力を確認してください。' );
					return;
				}
				if ( $weight !== Settings::sku_weight( $sku->weight ) ) {
					// Welcart's full-row replacement can reset price or stock. Only change weight.
					$updated = $wpdb->update( $wpdb->prefix . 'usces_skus', array( 'weight' => $weight ), array( 'post_id' => $post_id, 'meta_id' => $meta_id ), array( '%d' ), array( '%d', '%d' ) );
					if ( 1 !== $updated ) {
						$wpdb->query( 'ROLLBACK' );
						self::set_product_save_error( 'SKU ' . $sku->code . ' の重量を保存できませんでした。' );
						return;
					}
					$before['weights'][ $meta_id ] = $sku->weight;
					$weights[ $meta_id ] = $weight;
					$changed = true;
				}
			}
			$width  = isset( $row['width'] ) && '' !== $row['width'] ? self::csv_integer( $row['width'], 0, 10000 ) : 0;
			$length = isset( $row['length'] ) && '' !== $row['length'] ? self::csv_integer( $row['length'], 0, 10000 ) : 0;
			$depth  = isset( $row['depth'] ) && '' !== $row['depth'] ? self::csv_integer( $row['depth'], 0, 10000 ) : 0;
			if ( false === $width || false === $length || false === $depth ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( 'SKU寸法は0～10000mmの整数で入力してください。設定は保存していません。' );
				return;
			}
			if ( 0 === $width && 0 === $length && 0 === $depth ) {
				if ( ! isset( $saved[ $meta_id ] ) ) {
					continue;
				}
				$changed = true;
				$result = $wpdb->delete(
					Database::table( 'skus' ),
					array(
						'post_id'     => $post_id,
						'sku_meta_id' => $meta_id,
					),
					array( '%d', '%d' )
				);
				if ( false === $result ) {
					$wpdb->query( 'ROLLBACK' );
					self::set_product_save_error( 'SKU設定の解除に失敗しました。' );
					return;
				}
				continue;
			}
			if ( $width < 1 || $width > 10000 || $length < 1 || $length > 10000 || $depth < 1 || $depth > 10000 ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( 'SKU寸法は3辺すべてを1～10000mmで入力してください。設定は保存していません。' );
				return;
			}
			// Hidden controls are not submitted. Keep stored margins for later reactivation.
			$margin_required = (int) ( $saved[ $meta_id ]['margin_required'] ?? 0 );
			$margin          = (int) ( $saved[ $meta_id ]['margin'] ?? 0 );
			if ( $use_margin ) {
				$margin_required = empty( $row['margin_required'] ) ? 0 : 1;
				$margin          = isset( $row['margin'] ) && '' !== $row['margin'] ? self::csv_integer( $row['margin'], 0, 1000 ) : 0;
			}
			if ( false === $margin ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( '梱包マージンは0～1000mmの整数で入力してください。設定は保存していません。' );
				return;
			}
			if ( $use_margin && $margin_required && ( $margin < 1 || $margin > 1000 || $width + 2 * $margin > 10000 || $length + 2 * $margin > 10000 || $depth + 2 * $margin > 10000 ) ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( '梱包マージンは1～1000mmで、加算後の各辺が10000mm以下になるよう入力してください。設定は保存していません。' );
				return;
			}
			$values = array(
				'post_id'         => $post_id,
				'sku_meta_id'     => $meta_id,
				'width'           => $width,
				'length'          => $length,
				'depth'           => $depth,
				'margin_required' => $margin_required,
				'margin'          => $margin_required ? $margin : 0,
			);
			if ( isset( $saved[ $meta_id ] ) && ! array_diff_assoc( $values, $saved[ $meta_id ] ) ) {
				continue;
			}
			$changed = true;
			$result = $wpdb->replace(
				Database::table( 'skus' ),
				$values + array( 'created_at' => $now, 'updated_at' => $now ),
				array( '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s' )
			);
			if ( false === $result ) {
				$wpdb->query( 'ROLLBACK' );
				self::set_product_save_error( 'SKUの箱詰め設定を保存できませんでした。' );
				return;
			}
		}
		if ( ! $changed ) {
			$wpdb->query( 'ROLLBACK' );
			return;
		}
		$result = $wpdb->replace(
			Database::table( 'products' ),
			array(
				'post_id'       => $post_id,
				'cool_required' => $cool,
				'keep_flat'     => $flat,
				'created_at'    => $before['product']['created_at'] ?? $now,
				'updated_at'    => $now,
			),
			array( '%d', '%d', '%d', '%s', '%s' )
		);
		if ( false === $result ) {
			$wpdb->query( 'ROLLBACK' );
			self::set_product_save_error( '商品共通の箱詰め設定を保存できませんでした。' );
			return;
		}
		$result = Settings::bump_revision();
		if ( is_wp_error( $result ) || false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			self::set_product_save_error( '箱詰め設定を確定できませんでした。設定は保存していません。' );
			return;
		}
		$after = array(
			'product' => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'products' ) . ' WHERE post_id=%d', $post_id ), ARRAY_A ),
			'skus'    => $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'skus' ) . ' WHERE post_id=%d ORDER BY sku_meta_id', $post_id ), ARRAY_A ),
		);
		if ( ! empty( $weights ) ) {
			$after['weights'] = $weights;
		}
		Database::log(
			'product_skus_changed',
			array(
				'post_id'  => $post_id,
				'before'   => $before,
				'after'    => $after,
				'reason'   => '商品編集画面から箱詰め設定を変更',
				'user_id'  => get_current_user_id(),
				'revision' => Settings::revision(),
			),
			'info',
			null,
			null,
			365
		);
	}

	public static function handle_actions() {
		if ( ! is_admin() || empty( $_POST['sosc_packing_action'] ) ) {
			return;
		}
		$action = sanitize_key( wp_unslash( $_POST['sosc_packing_action'] ) );
		if ( 'update_individual' === $action ) {
			if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'wel_manage_order' ) ) {
				wp_die( esc_html__( 'You are not allowed to perform this action.', 'so-short-code' ) );
			}
			check_admin_referer( 'sosc_packing_individual' );
			$result = self::update_individual();
			$tab = isset( $_GET['page'] ) && 'sosc_packing_individual' === $_GET['page'] ? 'order_list' : 'individual';
			self::redirect_notice( is_wp_error( $result ) ? $result->get_error_message() : '個別対応を更新しました。', is_wp_error( $result ), $tab );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( 'sosc_packing_admin' );
		if ( 'save_settings' === $action ) {
			$before = Settings::editing();
			if ( ! isset( $_POST['packing']['quantity_limit'] ) || ! is_array( $_POST['packing'] ) ) {
				self::redirect_notice( '基本設定を受け取れませんでした。画面を開き直してください。', true, 'dashboard' );
			}
			// Settings::validate() sanitizes and range-checks every supported key.
			$result = Settings::save( wp_unslash( $_POST['packing'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( ! is_wp_error( $result ) ) {
				Database::log(
					'draft' === $result ? 'settings_draft_saved' : 'settings_changed',
					array(
						'before'   => $before,
						'after'    => Settings::editing(),
						'reason'   => '基本設定画面から更新',
						'user_id'  => get_current_user_id(),
						'revision' => Settings::revision(),
					),
					'info',
					null,
					null,
					365
				);
			}
			$message = 'draft' === $result ? '基本設定を下書き保存しました。商品編集画面に反映しました。' : '基本設定を保存し、送料計算に反映しました。';
			self::redirect_notice( is_wp_error( $result ) ? $result->get_error_message() : $message, is_wp_error( $result ), 'dashboard' );
		}
		if ( 'save_box' === $action ) {
			global $wpdb;
			$box_id = isset( $_POST['box_id'] ) && is_scalar( $_POST['box_id'] ) && '' !== (string) $_POST['box_id'] ? self::csv_identifier( (string) $_POST['box_id'] ) : 0;
			$before = $box_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' WHERE id=%d', $box_id ), ARRAY_A ) : null;
			$result = self::save_box();
			if ( ! is_wp_error( $result ) ) {
				$saved_id = $box_id ? $box_id : (int) $result;
				$after    = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' WHERE id=%d', $saved_id ), ARRAY_A );
				Database::log(
					'box_changed',
					array(
						'before'   => $before,
						'after'    => $after,
						'reason'   => $box_id ? '外箱を更新' : '外箱を追加',
						'user_id'  => get_current_user_id(),
						'revision' => Settings::revision(),
					),
					'info',
					null,
					null,
					365
				);
			}
			self::redirect_notice( is_wp_error( $result ) ? $result->get_error_message() : '外箱を保存しました。', is_wp_error( $result ), 'boxes' );
		}
		if ( 'delete_box' === $action ) {
			global $wpdb;
			$box_id = isset( $_POST['box_id'] ) && is_scalar( $_POST['box_id'] ) ? self::csv_identifier( (string) $_POST['box_id'] ) : false;
			if ( false === $box_id ) {
				self::redirect_notice( '削除対象の外箱IDが不正です。', true, 'boxes' );
			}
			$before = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' WHERE id=%d', $box_id ), ARRAY_A );
			$result = $wpdb->delete( Database::table( 'boxes' ), array( 'id' => $box_id ), array( '%d' ) );
			if ( 1 !== $result ) {
				self::redirect_notice( '削除対象の外箱が見つからないか、削除に失敗しました。', true, 'boxes' );
			}
			if ( is_wp_error( Settings::bump_revision() ) ) {
				self::redirect_notice( '外箱を削除しましたが、送料計算の設定を更新できませんでした。基本設定を再保存してください。', true, 'boxes' );
			}
			Database::log(
				'box_deleted',
				array(
					'before'   => $before,
					'reason'   => '外箱を削除',
					'user_id'  => get_current_user_id(),
					'revision' => Settings::revision(),
				),
				'info',
				null,
				null,
				365
			);
			self::redirect_notice( '外箱を削除しました。', false, 'boxes' );
		}
		if ( 'duplicate_box' === $action ) {
			$box_id = isset( $_POST['box_id'] ) && is_scalar( $_POST['box_id'] ) ? self::csv_identifier( (string) $_POST['box_id'] ) : false;
			$result = false === $box_id ? new \WP_Error( 'invalid_box_id', '複製対象の外箱IDが不正です。' ) : self::duplicate_box( $box_id );
			if ( ! is_wp_error( $result ) ) {
				Database::log(
					'box_duplicated',
					array(
						'source_id' => $box_id,
						'new_id'    => (int) $result,
						'reason'    => '外箱を複製',
						'user_id'   => get_current_user_id(),
						'revision'  => Settings::revision(),
					),
					'info',
					null,
					null,
					365
				);
			}
			self::redirect_notice( is_wp_error( $result ) ? $result->get_error_message() : '外箱を複製しました。複製した箱は無効状態です。', is_wp_error( $result ), 'boxes' );
		}
		if ( 'run_maintenance' === $action ) {
			$result = Maintenance::run();
			self::redirect_notice( is_wp_error( $result ) ? $result->get_error_message() : '保守処理を実行しました。', is_wp_error( $result ), 'system' );
		}
		if ( 'resolve_settings_duplicate' === $action ) {
			$result = self::resolve_settings_duplicate();
			self::redirect_notice( is_wp_error( $result ) ? $result->get_error_message() : '重複設定を解決しました。', is_wp_error( $result ), 'system' );
		}
	}

	private static function resolve_settings_duplicate() {
		global $wpdb;
		$name    = isset( $_POST['param_name'] ) ? sanitize_key( wp_unslash( $_POST['param_name'] ) ) : '';
		$id      = isset( $_POST['keep_id'] ) && is_scalar( $_POST['keep_id'] ) ? self::csv_identifier( (string) $_POST['keep_id'] ) : false;
		$blocked = get_option( 'sosc_settings_migration_blocked', array() );
		$backup  = get_option( 'sosc_settings_migration_backup', '' );
		if ( ! is_array( $blocked ) || ! in_array( $name, $blocked, true ) || ! $backup || ! $id ) {
			return new \WP_Error( 'invalid_resolution', '重複設定の解決対象が不正です。' );
		}
		$table  = $wpdb->prefix . 'so_short_code';
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE id=%d AND param_name=%s", $id, $name ) );
		if ( ! $exists ) {
			return new \WP_Error( 'invalid_resolution', '保持する設定値が見つかりません。' );
		}
		$removed = $wpdb->query( $wpdb->prepare(
			"DELETE stale FROM {$table} AS stale
			 JOIN {$table} AS kept ON kept.param_name = stale.param_name AND kept.id = %d
			 WHERE stale.param_name = %s AND stale.id <> kept.id",
			$id, $name
		) );
		if ( false === $removed || (string) $id !== (string) $wpdb->get_var( $wpdb->prepare(
			"SELECT MIN(id) FROM {$table} WHERE param_name=%s HAVING COUNT(*) = 1", $name
		) ) ) {
			return new \WP_Error( 'resolution_failed', '重複設定を解決できませんでした。再読み込みして設定値を確認してください。' );
		}
		$blocked = array_values( array_diff( $blocked, array( $name ) ) );
		if ( $blocked ) {
			update_option( 'sosc_settings_migration_blocked', $blocked, false );
			if ( $blocked !== get_option( 'sosc_settings_migration_blocked' ) ) {
				return new \WP_Error( 'resolution_status_failed', '重複設定の解決状況を保存できませんでした。' );
			}
		} else {
			delete_option( 'sosc_settings_migration_blocked' );
			delete_option( 'sosc_settings_unique_migration_version' );
			sosc_migrate_settings_uniqueness();
			if ( '1' !== get_option( 'sosc_settings_unique_migration_version', '' ) ) {
				return new \WP_Error( 'migration_incomplete', '設定テーブルの移行が完了していません。移行状況を確認してください。' );
			}
		}
		return true;
	}

	private static function update_individual() {
		global $wpdb;
		$id       = isset( $_POST['record_id'] ) && is_scalar( $_POST['record_id'] ) ? self::csv_identifier( (string) $_POST['record_id'] ) : false;
		$revision = isset( $_POST['business_revision'] ) && is_scalar( $_POST['business_revision'] ) ? self::csv_integer( (string) $_POST['business_revision'], 0, PHP_INT_MAX - 1 ) : false;
		if ( false === $id || false === $revision ) {
			return new \WP_Error( 'invalid_individual_target', '更新対象または版番号が不正です。' );
		}
		$row      = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'orders' ) . ' WHERE id=%d', $id ) );
		if ( ! $row || (int) $row->business_revision !== $revision ) {
			return new \WP_Error( 'individual_conflict', '別の担当者が先に更新しました。画面を再読み込みして確認してください。' );
		}
		if ( ! self::can_manage_order( (int) $row->order_id, 'edit' ) ) {
			return new \WP_Error( 'individual_forbidden', 'この受注を更新する権限がありません。' );
		}
		$state = isset( $_POST['individual_state'] ) ? sanitize_key( wp_unslash( $_POST['individual_state'] ) ) : 'pending';
		if ( ! in_array( $state, array( 'pending', 'working', 'done' ), true ) ) {
			return new \WP_Error( 'invalid_state', '対応状態が不正です。' );
		}
		$outcome = isset( $_POST['outcome'] ) ? sanitize_key( wp_unslash( $_POST['outcome'] ) ) : '';
		$method  = isset( $_POST['actual_shipping_method'] ) ? sanitize_text_field( wp_unslash( $_POST['actual_shipping_method'] ) ) : '';
		$diff    = isset( $_POST['price_difference_state'] ) ? sanitize_key( wp_unslash( $_POST['price_difference_state'] ) ) : '';
		if ( ! in_array( $outcome, array( '', 'shipped', 'cancelled', 'not_required' ), true ) || ! in_array( $diff, array( '', 'none', 'store_absorbed', 'charged', 'refunded' ), true ) ) {
			return new \WP_Error( 'invalid_individual_result', '対応結果または送料差額状況が不正です。' );
		}
		$contacted            = empty( $_POST['contacted'] ) ? null : ( $row->contacted_at ?: Database::now() );
		$consented            = empty( $_POST['consented'] ) ? null : ( $row->consented_at ?: Database::now() );
		$adjustment_completed = empty( $_POST['adjustment_completed'] ) ? null : ( $row->adjustment_completed_at ?: Database::now() );
		if ( 'charged' === $diff ) {
			$snapshot     = json_decode( (string) $row->snapshot, true );
			$price_policy = $snapshot['price_policy'] ?? null;
			if ( 'fixed' === $price_policy ) {
				return new \WP_Error( 'fixed_policy_charge', '確定送料方式では追加請求完了を選択できません。店舗負担等を選択してください。' );
			}
			if ( 'adjust' !== $price_policy ) {
				return new \WP_Error( 'order_price_policy_missing', '注文時の送料方針を確認できないため、追加請求完了を記録できません。' );
			}
			if ( 'done' === $state && ( ! $contacted || ! $consented || ! $adjustment_completed ) ) {
				return new \WP_Error( 'adjustment_incomplete', '追加請求で対応済みにするには、購入者への連絡、同意、決済手続完了をすべて確認してください。' );
			}
		}
		if ( 'done' === $state && 'refunded' === $diff && ! $adjustment_completed ) {
			return new \WP_Error( 'refund_incomplete', '返金で対応済みにするには、差額決済・返金手続完了を確認してください。' );
		}
		if ( 'done' === $state && ( '' === $outcome || ( 'shipped' === $outcome && ( '' === $method || '' === $diff ) ) ) ) {
			return new \WP_Error( 'incomplete_individual', '対応済みにするには対応結果、実発送方法、送料差額状況を入力してください。' );
		}
		$assignee = isset( $_POST['assignee_user_id'] ) && is_scalar( $_POST['assignee_user_id'] ) ? self::csv_integer( (string) $_POST['assignee_user_id'], 0, PHP_INT_MAX ) : 0;
		if ( false === $assignee ) {
			return new \WP_Error( 'invalid_assignee', '担当者IDが不正です。' );
		}
		if ( 'working' === $state && ! $assignee ) {
			$assignee = get_current_user_id();
		}
		if ( $assignee ) {
			$user = get_user_by( 'id', $assignee );
			if ( ! $user || ! user_can( $user, 'wel_manage_order' ) ) {
				return new \WP_Error( 'invalid_assignee', '担当者には受注管理権限を持つ有効なユーザーを指定してください。' );
			}
		}
		$reason = isset( $_POST['change_reason'] ) && is_string( $_POST['change_reason'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['change_reason'] ) ), 0, 500 ) : '';
		if ( '' === $reason ) {
			return new \WP_Error( 'individual_reason_missing', '変更理由を入力してください。' );
		}
		$history = null === $row->history || '' === $row->history ? array() : json_decode( $row->history, true );
		if ( ! is_array( $history ) || array_values( $history ) !== $history ) {
			return new \WP_Error( 'individual_history_invalid', '対応履歴を読み取れません。更新を停止しました。' );
		}
		$now = Database::now();
		$data   = array(
			'individual_state'        => $state,
			'assignee_user_id'        => $assignee ? $assignee : null,
			'actual_shipping_method'  => $method,
			'outcome'                 => $outcome,
			'price_difference_state'  => $diff,
			'contacted_at'            => $contacted,
			'consented_at'            => $consented,
			'adjustment_completed_at' => $adjustment_completed,
			'operation_note'          => isset( $_POST['operation_note'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['operation_note'] ) ), 0, 1000 ) : '',
			'completed_at'            => 'done' === $state ? ( $row->completed_at ?: $now ) : null,
			'business_revision'       => $revision + 1,
			'updated_at'              => $now,
		);
		$tracked = array( 'individual_state', 'assignee_user_id', 'actual_shipping_method', 'outcome', 'price_difference_state', 'contacted_at', 'consented_at', 'adjustment_completed_at', 'operation_note', 'completed_at' );
		$before = array();
		$after = array();
		foreach ( $tracked as $field ) {
			$before[ $field ] = $row->$field;
			$after[ $field ] = $data[ $field ];
		}
		$history[] = array( 'at' => $now, 'user_id' => get_current_user_id(), 'reason' => $reason, 'before' => $before, 'after' => $after );
		$encoded_history = Database::encode_json( $history );
		if ( is_wp_error( $encoded_history ) ) {
			return $encoded_history;
		}
		$data['history'] = $encoded_history;
		$result = $wpdb->update(
			Database::table( 'orders' ),
			$data,
			array(
				'id'                => $id,
				'business_revision' => $revision,
			)
		);
		if ( 1 !== $result ) {
			return new \WP_Error( 'individual_conflict', '更新が競合しました。画面を再読み込みしてください。' );
		}
		return true;
	}

	private static function redirect_notice( $message, $error, $tab = '' ) {
		$url = 'order_list' === $tab ? admin_url( 'admin.php?page=sosc_packing_individual' ) : ( '' !== $tab ? self::tab_url( $tab ) : wp_get_referer() );
		$url = $url ? $url : self::tab_url( 'dashboard' );
		wp_safe_redirect(
			add_query_arg(
				array(
					'sosc_notice' => rawurlencode( $message ),
					'sosc_error'  => $error ? '1' : '0',
				),
				$url
			)
		);
		exit;
	}

	private static function set_product_save_error( $message ) {
		set_transient( 'sosc_packing_product_error_' . get_current_user_id(), sanitize_text_field( $message ), MINUTE_IN_SECONDS );
	}

	public static function product_save_notice() {
		$key     = 'sosc_packing_product_error_' . get_current_user_id();
		$message = get_transient( $key );
		if ( ! is_string( $message ) || '' === $message ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-error"><p><strong>箱詰め設定は保存されませんでした。</strong> ' . esc_html( $message ) . '</p></div>';
	}

	private static function save_box() {
		global $wpdb, $usces;
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			return new \WP_Error( 'invalid_name', '箱名を1～100文字で入力してください。' );
		}
		$fields = array(
			'inner_width' => 10000, 'inner_length' => 10000, 'inner_depth' => 10000,
			'priority' => 999,
		);
		$values = array();
		foreach ( $fields as $field => $maximum ) {
			$values[ $field ] = self::csv_integer( $_POST[ $field ] ?? null, 1, $maximum );
			if ( false === $values[ $field ] ) {
				return new \WP_Error( 'invalid_box', '寸法は1～10,000mm、優先順位は1～999の整数で入力してください。' );
			}
		}
		// Welcart IDs can be zero. An empty selection is distinct from "0".
		foreach ( array( 'delivery_method_id' => '配送方法', 'shipping_charge_id' => '送料' ) as $field => $label ) {
			$raw = $_POST[ $field ] ?? null;
			$values[ $field ] = Settings::welcart_id( $raw );
			if ( false === $values[ $field ] || ! isset( $usces ) ) {
				return new \WP_Error( 'invalid_shipping', 'Welcartの' . $label . 'を選択してください。' );
			}
			$index = 'delivery_method_id' === $field
				? $usces->get_delivery_method_index( $values[ $field ] )
				: $usces->get_shipping_charge_index( $values[ $field ] );
			if ( false === $index || $index < 0 ) {
				return new \WP_Error( 'invalid_shipping', 'Welcartに登録されている' . $label . 'を選択してください。' );
			}
		}
		$data = array(
			'name'               => $name,
			'name_key'           => $name,
			'inner_width'        => $values['inner_width'],
			'inner_length'       => $values['inner_length'],
			'inner_depth'        => $values['inner_depth'],
			'delivery_method_id' => $values['delivery_method_id'],
			'shipping_charge_id' => $values['shipping_charge_id'],
			'priority'           => $values['priority'],
			'enabled'            => empty( $_POST['enabled'] ) ? 0 : 1,
			'updated_at'         => Database::now(),
		);
		$id = empty( $_POST['box_id'] ) ? 0 : ( is_scalar( $_POST['box_id'] ) ? self::csv_identifier( (string) $_POST['box_id'] ) : false );
		if ( false === $id ) {
			return new \WP_Error( 'invalid_box_id', '更新対象の外箱IDが不正です。' );
		}
		if ( $id ) {
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Database::table( 'boxes' ) . ' WHERE id=%d', $id ) ) ) {
				return new \WP_Error( 'box_not_found', '更新対象の外箱が見つかりません。' );
			}
			$result = $wpdb->update( Database::table( 'boxes' ), $data, array( 'id' => $id ) );
		} else {
			$data['created_at'] = Database::now();
			$result             = $wpdb->insert( Database::table( 'boxes' ), $data );
		}
		if ( false === $result ) {
			return new \WP_Error( 'box_save', '外箱を保存できませんでした。' );
		}
		$saved_id = $id ?: (int) $wpdb->insert_id;
		$revision = Settings::bump_revision();
		return is_wp_error( $revision ) ? new \WP_Error( 'box_revision', '外箱は保存しましたが、送料計算の設定を更新できませんでした。基本設定を再保存してください。' ) : $saved_id;
	}

	private static function duplicate_box( $id ) {
		global $wpdb;
		$source = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' WHERE id=%d', $id ), ARRAY_A );
		if ( ! $source ) {
			return new \WP_Error( 'box_not_found', '複製元の外箱が見つかりません。' );
		}
		$number = 1;
		do {
			$suffix = 1 === $number ? '（コピー）' : '（コピー' . $number . '）';
			$name   = mb_substr( $source['name'], 0, max( 0, 100 - mb_strlen( $suffix ) ) ) . $suffix;
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Database::table( 'boxes' ) . ' WHERE name_key=%s', $name ) );
			++$number;
		} while ( $exists && $number < 10000 );
		if ( $exists ) {
			return new \WP_Error( 'box_duplicate_name', '複製用の箱名を作成できませんでした。' );
		}
		unset( $source['id'] );
		$source['name']       = $name;
		$source['name_key']   = $name;
		$source['enabled']    = 0;
		$source['created_at'] = Database::now();
		$source['updated_at'] = Database::now();
		if ( false === $wpdb->insert( Database::table( 'boxes' ), $source ) ) {
			return new \WP_Error( 'box_duplicate_failed', '外箱を複製できませんでした。' );
		}
		$new_id = (int) $wpdb->insert_id;
		if ( is_wp_error( Settings::bump_revision() ) ) {
			return new \WP_Error( 'box_revision', '外箱を複製しましたが、送料計算の設定を更新できませんでした。基本設定を再保存してください。' );
		}
		return $new_id;
	}

	private static function notice() {
		if ( empty( $_GET['sosc_notice'] ) ) {
			return;
		}
		$class = empty( $_GET['sosc_error'] ) ? 'notice notice-success' : 'notice notice-error';
		echo '<div class="' . esc_attr( $class ) . '"><p>' . esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['sosc_notice'] ) ) ) ) . '</p></div>';
	}

	public static function dashboard() {
		self::header( '' );
		$draft = Settings::draft();
		$readiness = Readiness::check( $draft, $issues );
		$active = Settings::enabled();
		$status = $active ? '箱詰め送料計算は稼働中です。' : '箱詰め送料計算は開始していません。';
		if ( $draft ) {
			$status .= ' 表示中の基本設定は下書きです。' . ( $active ? '購入画面では適用済みの基本設定を使用します。' : '' );
		}
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html( $status ) . '</strong></p>';
		if ( $readiness->has_errors() ) {
			echo '<p>不足があっても基本設定を保存できます。保存後、<a href="' . esc_url( self::tab_url( 'boxes' ) ) . '">外箱設定</a>と<a href="' . esc_url( self::tab_url( 'products' ) ) . '">商品設定状況</a>で不足を解消し、ここでもう一度保存してください。</p>';
		} elseif ( $draft || ! $active ) {
			echo '<p>必須設定は揃っています。「設定を保存」で送料計算に反映できます。</p>';
		}
		echo '</div>';
		foreach ( $readiness->get_error_codes() as $code ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $readiness->get_error_message( $code ) ) . '</p>';
			$posts = $readiness->get_error_data( $code );
			if ( is_array( $posts ) && $posts ) {
				echo '<details><summary>対象商品を確認（' . count( $posts ) . '商品）</summary><ul>';
				foreach ( $posts as $post_id ) {
					$url = self::product_edit_url( (int) $post_id );
					if ( $url ) {
						$reason = implode( '、', array_unique( $issues[ $post_id ] ?? array() ) );
						echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( get_the_title( (int) $post_id ) ) . '</a> ' . esc_html( $reason ) . '</li>';
					}
				}
				echo '</ul></details>';
			}
			echo '</div>';
		}
		self::settings_form();
		self::footer();
	}

	public static function settings_form() {
		$v = Settings::editing();
		echo '<form method="post">';
		wp_nonce_field( 'sosc_packing_admin' );
		echo '<input type="hidden" name="sosc_packing_action" value="save_settings"><table class="form-table">';
		foreach ( array(
			'use_weight'    => '重量判定を利用する',
			'use_cool'      => 'クール必須判定を利用する',
			'use_margin'    => '梱包マージンを利用する',
			'use_keep_flat' => '天地固定を利用する',
		) as $key => $label ) {
			echo '<tr><th><label for="packing-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><label><input id="packing-' . esc_attr( $key ) . '" type="checkbox" name="packing[' . esc_attr( $key ) . ']" value="1" ' . checked( '1', $v[ $key ], false ) . '> 有効</label></td></tr>';
		}
		foreach ( array(
			'quantity_limit' => '同時購入数上限',
		) as $key => $label ) {
			echo '<tr><th><label for="packing-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td><input id="packing-' . esc_attr( $key ) . '" type="number" min="1" max="200" required name="packing[' . esc_attr( $key ) . ']" value="' . esc_attr( $v[ $key ] ) . '"></td></tr>';
		}
		echo '<tr id="packing-weight-row"><th><label for="packing-weight_limit">重量上限(g)</label></th><td><input id="packing-weight_limit" type="number" min="1" max="1000000" required name="packing[weight_limit]" value="' . esc_attr( $v['weight_limit'] ) . '"><p class="description">各SKUの重量は商品編集画面の「箱詰め設定」で入力してください。</p></td></tr>';
		wp_print_inline_script_tag(
			'(function () {
				const toggle = document.getElementById("packing-use_weight");
				const field = document.getElementById("packing-weight_limit");
				function syncWeight() {
					field.disabled = !toggle.checked;
					document.getElementById("packing-weight-row").style.display = toggle.checked ? "" : "none";
				}
				toggle.addEventListener("change", syncWeight);
				window.addEventListener("pageshow", syncWeight);
				syncWeight();
			})();'
		);
		echo '<tr><th><label for="sosc-packing-individual-delivery-id">個別対応配送方法</label></th><td>' . wp_kses( self::delivery_select( 'packing[individual_delivery_id]', $v['individual_delivery_id'], 'sosc-packing-individual-delivery-id', false ), self::select_allowed_html() ) . '</td></tr>';
		echo '<tr><th><label for="sosc-packing-individual-shipping-id">個別対応送料</label></th><td>' . wp_kses( self::shipping_select( 'packing[individual_shipping_id]', $v['individual_shipping_id'], 'sosc-packing-individual-shipping-id', false ), self::select_allowed_html() ) . '</td></tr>';
		echo '<tr><th><label for="sosc-packing-individual-price-policy">個別対応送料方針</label></th><td><select id="sosc-packing-individual-price-policy" name="packing[individual_price_policy]"><option value="fixed" ' . selected( 'fixed', $v['individual_price_policy'], false ) . '>表示送料を確定額とする</option><option value="adjust" ' . selected( 'adjust', $v['individual_price_policy'], false ) . '>注文後に差額確認を行う</option></select></td></tr>';
		echo '</table>';
		echo '<p class="description">必須設定が揃っていれば送料計算に反映します。不足があれば基本設定を下書きとして保存し、商品編集画面の表示に反映します。</p>';
		echo '<p class="submit"><button class="button button-primary" type="submit">設定を保存</button></p>';
		echo '</form>';
	}

	public static function boxes() {
		global $wpdb;
		self::header( '外箱設定' );
		$rows    = $wpdb->get_results( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' ORDER BY priority,id' );
		$edit_id = isset( $_GET['edit_box'] ) ? absint( $_GET['edit_box'] ) : 0;
		$editing = $edit_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'boxes' ) . ' WHERE id=%d', $edit_id ) ) : null;
		echo '<table class="widefat striped"><thead><tr><th>箱名</th><th>内寸</th><th>配送方法ID</th><th>送料ID</th><th>優先</th><th>状態</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr><td>' . esc_html( $row->name ) . '</td><td>' . esc_html( $row->inner_width . '×' . $row->inner_length . '×' . $row->inner_depth ) . '</td><td>' . esc_html( $row->delivery_method_id ) . '</td><td>' . esc_html( $row->shipping_charge_id ) . '</td><td>' . esc_html( $row->priority ) . '</td><td>' . ( $row->enabled ? '有効' : '無効' ) . '</td><td>';
			echo '<a class="button button-small" href="' . esc_url(
				add_query_arg(
					array(
						'page'     => 'sosc_packing',
						'tab'      => 'boxes',
						'edit_box' => $row->id,
					),
					admin_url( 'admin.php' )
				)
			) . '">編集</a> <form method="post" style="display:inline">';
			wp_nonce_field( 'sosc_packing_admin' );
			echo '<input type="hidden" name="sosc_packing_action" value="duplicate_box"><input type="hidden" name="box_id" value="' . esc_attr( $row->id ) . '"><button class="button button-small">複製</button></form> <form method="post" style="display:inline">';
			wp_nonce_field( 'sosc_packing_admin' );
			echo '<input type="hidden" name="sosc_packing_action" value="delete_box"><input type="hidden" name="box_id" value="' . esc_attr( $row->id ) . '"><button class="button-link-delete" type="submit" data-sosc-confirm="' . esc_attr( '外箱「' . $row->name . '」を削除しますか？' ) . '">削除</button></form></td></tr>';
		}
		echo '</tbody></table><h2>' . ( $editing ? '外箱を編集' : '外箱を追加' ) . '</h2><form method="post"><input type="hidden" name="sosc_packing_action" value="save_box"><input type="hidden" name="box_id" value="' . esc_attr( $editing ? $editing->id : 0 ) . '">';
		wp_nonce_field( 'sosc_packing_admin' );
		echo '<table class="form-table"><tr><th><label for="sosc-box-name">箱名</label></th><td><input id="sosc-box-name" required maxlength="100" name="name" value="' . esc_attr( $editing ? $editing->name : '' ) . '"><p class="description">購入者の確認画面に表示されます。倉庫内コード等を含めないでください。</p></td></tr><tr><th>内寸(mm)</th><td><label for="sosc-box-width">幅</label> <input id="sosc-box-width" required type="number" min="1" max="10000" name="inner_width" value="' . esc_attr( $editing ? $editing->inner_width : '' ) . '"> × <label for="sosc-box-length">奥行</label> <input id="sosc-box-length" required type="number" min="1" max="10000" name="inner_length" value="' . esc_attr( $editing ? $editing->inner_length : '' ) . '"> × <label for="sosc-box-depth">高さ</label> <input id="sosc-box-depth" required type="number" min="1" max="10000" name="inner_depth" value="' . esc_attr( $editing ? $editing->inner_depth : '' ) . '"></td></tr><tr><th><label for="sosc-box-delivery">Welcart配送方法</label></th><td>' . wp_kses( self::delivery_select( 'delivery_method_id', $editing ? $editing->delivery_method_id : '', 'sosc-box-delivery' ), self::select_allowed_html() ) . '</td></tr><tr><th><label for="sosc-box-shipping">Welcart送料</label></th><td>' . wp_kses( self::shipping_select( 'shipping_charge_id', $editing ? $editing->shipping_charge_id : '', 'sosc-box-shipping' ), self::select_allowed_html() ) . '</td></tr><tr><th><label for="sosc-box-priority">優先順位</label></th><td><input id="sosc-box-priority" required type="number" min="1" max="999" value="' . esc_attr( $editing ? $editing->priority : 1 ) . '" name="priority"></td></tr><tr><th>状態</th><td><label><input type="checkbox" name="enabled" value="1" ' . checked( $editing && $editing->enabled, true, false ) . '> 有効</label></td></tr></table>';
		echo '<p class="submit"><button class="button button-primary" type="submit">' . ( $editing ? '外箱を更新' : '外箱を追加' ) . '</button></p>';
		echo '</form>';
		self::footer();
	}

	public static function products() {
		global $wpdb;
		self::header( '商品設定状況' );
		$readiness = Readiness::check( Settings::draft(), $issues );
		echo '<p>不足を解消したら<a href="' . esc_url( self::tab_url( 'dashboard' ) ) . '">基本設定に戻って保存</a>してください。重量は商品編集画面の「箱詰め設定」で入力します。</p>';
		$invalid_posts = array();
		$global_problem = false;
		foreach ( $readiness->get_error_codes() as $code ) {
			$affected = $readiness->get_error_data( $code );
			if ( is_array( $affected ) && $affected ) {
				foreach ( $affected as $post_id ) {
					$invalid_posts[ (int) $post_id ] = true;
				}
			} else {
				$global_problem = true;
			}
		}
		$page_number  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page     = 50;
		$offset       = ( $page_number - 1 ) * $per_page;
		$budget_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Database::table( 'logs' ) . ' WHERE reason_code=%s AND created_at >= %s', 'calculation_budget', gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ) );
		echo '<div class="notice notice-info inline"><p>直近30日の計算予算超過による個別対応配送: <strong>' . esc_html( $budget_count ) . '件</strong>。継続する場合は登録外箱数、SKU行数、購入数量を確認してください。</p></div>';
		$total_items = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_mime_type='item' AND post_status IN ('publish','draft','pending','private')" );
		$items       = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID,p.post_title,p.post_status,COUNT(s.meta_id) sku_count,COUNT(ps.id) configured FROM {$wpdb->posts} p LEFT JOIN {$wpdb->prefix}usces_skus s ON s.post_id=p.ID LEFT JOIN " . Database::table( 'skus' ) . " ps ON ps.sku_meta_id=s.meta_id WHERE p.post_mime_type='item' AND p.post_status IN ('publish','draft','pending','private') GROUP BY p.ID ORDER BY p.post_title LIMIT %d OFFSET %d", $per_page, $offset ) );
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=sosc_packing_export_skus' ), 'sosc_packing_export_skus' ) ) . '">SKU設定CSVを出力</a></p>';
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post" enctype="multipart/form-data"><input type="hidden" name="action" value="sosc_packing_import_skus">';
		wp_nonce_field( 'sosc_packing_import_skus' );
		echo '<label>SKU設定CSV（UTF-8、5MiB・5,000行以下） <input required type="file" name="sku_csv" accept=".csv,text/csv"></label> <button class="button">CSVを事前チェック</button></form>';
		$token = isset( $_GET['import_token'] ) ? sanitize_key( wp_unslash( $_GET['import_token'] ) ) : '';
		if ( $token ) {
			$job = get_transient( 'sosc_packing_import_' . get_current_user_id() . '_' . $token );
			if ( is_array( $job ) ) {
				echo '<div class="notice notice-info inline"><p>CSVの事前チェックが完了しました: ' . esc_html( count( $job['rows'] ) ) . '件。内容を保存する場合は確定してください。</p><form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post"><input type="hidden" name="action" value="sosc_packing_commit_skus"><input type="hidden" name="token" value="' . esc_attr( $token ) . '">';
				wp_nonce_field( 'sosc_packing_commit_skus_' . $token );
				echo '<label>変更理由 <input required maxlength="500" name="change_reason"></label> <button class="button button-primary">CSV取込を確定</button></form></div>';
			}
		}
		echo '<table class="widefat striped"><thead><tr><th>商品</th><th>SKU設定</th><th>状態</th><th></th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$sku_rows_complete = (int) $item->sku_count > 0 && (int) $item->sku_count === (int) $item->configured;
			$reasons = array_unique( $issues[ (int) $item->ID ] ?? array() );
			if ( $reasons ) {
				$status = implode( '、', array_slice( $reasons, 0, 3 ) );
				if ( count( $reasons ) > 3 ) {
					$status .= sprintf( '（ほか%d件。基本設定で全件確認）', count( $reasons ) - 3 );
				}
			} elseif ( isset( $invalid_posts[ (int) $item->ID ] ) ) {
				$status = '外箱・配送先の送料を確認';
			} elseif ( 'publish' !== $item->post_status ) {
				$status = $sku_rows_complete ? 'SKU登録済み（公開時に要確認）' : '公開時に要確認';
			} else {
				$status = ! (int) $item->sku_count ? 'SKU未登録' : ( $global_problem ? '共通設定不足' : '商品設定の不足なし' );
			}
			echo '<tr><td>' . esc_html( $item->post_title ) . '</td><td>' . esc_html( $item->configured . '/' . $item->sku_count ) . '</td><td>' . esc_html( $status ) . '</td><td><a href="' . esc_url( self::product_edit_url( (int) $item->ID ) ) . '">編集</a></td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $page_number, (int) ceil( $total_items / $per_page ) );
		self::footer();
	}

	public static function export_skus() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'so-short-code' ) );
		}
		check_admin_referer( 'sosc_packing_export_skus' );
		global $wpdb;
		$out = fopen( 'php://temp/maxmemory:5242880', 'w+' );
		if ( false === $out || false === fwrite( $out, "\xEF\xBB\xBF" ) || false === fputcsv( $out, array( 'post_id', 'sku_meta_id', 'product_name', 'sku_code', 'sku_name', 'width', 'length', 'depth', 'margin_required', 'margin', 'welcart_weight' ) ) ) {
			wp_die( esc_html__( 'CSV出力を開始できませんでした。', 'so-short-code' ) );
		}
		$offset = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT s.post_id,s.meta_id,s.code AS sku_code,s.name AS sku_name,s.weight,p.post_title AS product_name,c.width,c.length,c.depth,c.margin_required,c.margin FROM {$wpdb->prefix}usces_skus s INNER JOIN {$wpdb->posts} p ON p.ID=s.post_id LEFT JOIN " . Database::table( 'skus' ) . ' c ON c.post_id=s.post_id AND c.sku_meta_id=s.meta_id ORDER BY s.post_id,s.sort,s.meta_id LIMIT %d OFFSET %d', 500, $offset ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
				fclose( $out );
				wp_die( esc_html__( 'SKUデータを取得できなかったため、CSVを出力しませんでした。', 'so-short-code' ) );
			}
			foreach ( $rows as $row ) {
				foreach ( array( 'product_name', 'sku_code', 'sku_name' ) as $field ) {
					if ( isset( $row[ $field ] ) && preg_match( '/^[\x00-\x20]*[=+\-@]/u', $row[ $field ] ) ) {
						$row[ $field ] = "'" . $row[ $field ];
					}
				}
				if ( false === fputcsv( $out, array( $row['post_id'], $row['meta_id'], $row['product_name'], $row['sku_code'], $row['sku_name'], $row['width'], $row['length'], $row['depth'], $row['margin_required'], $row['margin'], $row['weight'] ) ) ) {
					fclose( $out );
					wp_die( esc_html__( 'CSVデータを書き込めませんでした。', 'so-short-code' ) );
				}
			}
			$row_count = count( $rows );
			$offset   += 500;
		} while ( 500 === $row_count );
		rewind( $out );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="packing-skus-' . gmdate( 'Ymd-His' ) . '.csv"' );
		if ( false === fpassthru( $out ) ) {
			fclose( $out );
			wp_die( esc_html__( 'CSVデータを送信できませんでした。', 'so-short-code' ) );
		}
		fclose( $out );
		exit;
	}

	public static function import_skus() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'so-short-code' ) );
		}
		check_admin_referer( 'sosc_packing_import_skus' );
		$file = isset( $_FILES['sku_csv'] ) && is_array( $_FILES['sku_csv'] ) ? array(
			'error'    => isset( $_FILES['sku_csv']['error'] ) ? absint( $_FILES['sku_csv']['error'] ) : UPLOAD_ERR_NO_FILE,
			'size'     => isset( $_FILES['sku_csv']['size'] ) ? absint( $_FILES['sku_csv']['size'] ) : 0,
			'tmp_name' => isset( $_FILES['sku_csv']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['sku_csv']['tmp_name'] ) ) : '',
		) : null;
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== $file['error'] || $file['size'] > 5 * MB_IN_BYTES || ! is_uploaded_file( $file['tmp_name'] ) ) {
			self::import_error( 'CSVファイルを読み込めません。5MiB以下のファイルを選択してください。' );
		}
		$handle = fopen( $file['tmp_name'], 'r' );
		$header = fgetcsv( $handle );
		if ( isset( $header[0] ) ) {
			$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $header[0] );
		}
		$expected = array( 'post_id', 'sku_meta_id', 'product_name', 'sku_code', 'sku_name', 'width', 'length', 'depth', 'margin_required', 'margin', 'welcart_weight' );
		if ( $header !== $expected ) {
			fclose( $handle );
			self::import_error( 'CSVヘッダーが指定形式と一致しません。' );
		}
		global $wpdb;
		$rows = array();
		$seen = array();
		while ( true ) {
			$values = fgetcsv( $handle );
			if ( false === $values ) {
				break;
			}
			if ( 1 === count( $values ) && '' === trim( $values[0] ) ) {
				continue;
			}
			if ( count( $rows ) >= 5000 || count( $values ) !== count( $expected ) ) {
				fclose( $handle );
				self::import_error( 'CSVの行数または列数が上限・指定形式に一致しません。' );
			}
			$row     = array_combine( $expected, $values );
			$post_id = self::csv_identifier( $row['post_id'] );
			$meta_id = self::csv_identifier( $row['sku_meta_id'] );
			if ( false === $post_id || false === $meta_id ) {
				fclose( $handle );
				self::import_error( 'Post IDまたはSKU meta_idが正の整数ではありません。' );
			}
			$key     = $post_id . ':' . $meta_id;
			if ( isset( $seen[ $key ] ) ) {
				fclose( $handle );
				self::import_error( '同じPost IDとSKU meta_idが複数行あります。' );
			}
			$seen[ $key ] = true;
			$width        = self::csv_integer( $row['width'], 1, 10000 );
			$length       = self::csv_integer( $row['length'], 1, 10000 );
			$depth        = self::csv_integer( $row['depth'], 1, 10000 );
			$margin       = self::csv_integer( '' === $row['margin'] ? '0' : $row['margin'], 0, 1000 );
			if ( false === $width || false === $length || false === $depth || false === $margin || ! in_array( (string) $row['margin_required'], array( '0', '1' ), true ) || ( '1' === (string) $row['margin_required'] && ( $margin < 1 || $width + 2 * $margin > 10000 || $length + 2 * $margin > 10000 || $depth + 2 * $margin > 10000 ) ) ) {
				fclose( $handle );
				self::import_error( 'CSVに存在しないSKUまたは範囲外の値があります。' );
			}
			$rows[] = array(
				'post_id'         => $post_id,
				'sku_meta_id'     => $meta_id,
				'width'           => $width,
				'length'          => $length,
				'depth'           => $depth,
				'margin_required' => (int) $row['margin_required'],
				'margin'          => $margin,
			);
		}
		fclose( $handle );
		$skus = self::load_import_skus( $rows );
		if ( is_wp_error( $skus ) ) {
			self::import_error( 'SKUデータを取得できませんでした。' );
		}
		foreach ( $rows as &$row ) {
			$key = $row['post_id'] . ':' . $row['sku_meta_id'];
			if ( ! isset( $skus[ $key ] ) ) {
				self::import_error( 'CSVに存在しないSKUがあります。' );
			}
			$row['sku_signature'] = self::sku_signature( $skus[ $key ] );
		}
		unset( $row );
		$token = wp_generate_password( 20, false, false );
		set_transient(
			'sosc_packing_import_' . get_current_user_id() . '_' . $token,
			array(
				'rows'     => $rows,
				'revision' => Settings::revision(),
				'hash'     => hash_file( 'sha256', $file['tmp_name'] ),
			),
			15 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'sosc_packing',
					'tab'          => 'products',
					'import_token' => $token,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function commit_skus() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'so-short-code' ) );
		}
		$token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		check_admin_referer( 'sosc_packing_commit_skus_' . $token );
		$key = 'sosc_packing_import_' . get_current_user_id() . '_' . $token;
		$job = get_transient( $key );
		if ( ! is_array( $job ) || Settings::revision() !== (int) $job['revision'] ) {
			self::import_error( 'CSVの事前チェック結果が期限切れ、または設定が変更されました。もう一度事前チェックしてください。' );
		}
		$reason = isset( $_POST['change_reason'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['change_reason'] ) ), 0, 500 ) : '';
		if ( '' === $reason ) {
			self::import_error( 'CSV取込の変更理由を入力してください。' );
		}
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			self::import_error( 'データベースのトランザクションを開始できませんでした。' );
		}
		$now = Database::now();
		$skus = self::load_import_skus( $job['rows'], true );
		if ( is_wp_error( $skus ) ) {
			$wpdb->query( 'ROLLBACK' );
			self::import_error( 'SKUデータを取得できませんでした。保存していません。' );
		}
		foreach ( $job['rows'] as $row ) {
			$sku = isset( $skus[ $row['post_id'] . ':' . $row['sku_meta_id'] ] ) ? $skus[ $row['post_id'] . ':' . $row['sku_meta_id'] ] : null;
			if ( ! $sku || empty( $row['sku_signature'] ) || ! hash_equals( (string) $row['sku_signature'], self::sku_signature( $sku ) ) ) {
				$wpdb->query( 'ROLLBACK' );
				self::import_error( 'CSVの事前チェック後にSKUが変更されました。保存していません。もう一度事前チェックしてください。' );
			}
			unset( $row['sku_signature'] );
			$data               = $row;
			$data['created_at'] = $now;
			$data['updated_at'] = $now;
			if ( false === $wpdb->replace( Database::table( 'skus' ), $data ) ) {
				$wpdb->query( 'ROLLBACK' );
				self::import_error( 'CSV保存中にエラーが発生しました。保存していません。' );
			}
		}
		$result = Settings::bump_revision();
		if ( is_wp_error( $result ) || false === $wpdb->query( 'COMMIT' ) ) {
			$wpdb->query( 'ROLLBACK' );
			self::import_error( 'CSV保存の確定に失敗しました。保存前の状態を維持しています。' );
		}
		delete_transient( $key );
		Database::log(
			'sku_csv_imported',
			array(
				'row_count' => count( $job['rows'] ),
				'file_hash' => $job['hash'],
				'reason'    => $reason,
				'user_id'   => get_current_user_id(),
				'revision'  => Settings::revision(),
			),
			'info',
			null,
			null,
			365
		);
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'sosc_packing',
					'tab'         => 'products',
					'sosc_notice' => rawurlencode( 'CSV設定を保存しました。' ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Fetch SKU identities in bounded batches. Commit uses row locks until the transaction ends.
	 *
	 * @param array $rows Imported rows.
	 * @param bool  $lock Lock matching SKU rows for commit.
	 * @return array|\WP_Error
	 */
	private static function load_import_skus( $rows, $lock = false ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( static function ( $row ) {
			return (int) $row['sku_meta_id'];
		}, $rows ) ) );
		$found = array();
		foreach ( array_chunk( $ids, 250 ) as $chunk ) {
			$placeholders = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			$sql = "SELECT meta_id,post_id,code,name,weight FROM {$wpdb->prefix}usces_skus WHERE meta_id IN ({$placeholders})";
			if ( $lock ) {
				$sql .= ' FOR UPDATE';
			}
			$records = $wpdb->get_results( $wpdb->prepare( $sql, $chunk ), ARRAY_A );
			if ( ! is_array( $records ) || '' !== $wpdb->last_error ) {
				return new \WP_Error( 'sosc_sku_lookup_failed', 'SKUデータを取得できませんでした。' );
			}
			foreach ( $records as $record ) {
				$found[ (int) $record['post_id'] . ':' . (int) $record['meta_id'] ] = $record;
			}
		}
		return $found;
	}

	private static function csv_integer( $value, $min, $max ) {
		if ( ! is_scalar( $value ) || ! preg_match( '/^[0-9]+$/D', (string) $value ) ) {
			return false;
		}
		$text = ltrim( (string) $value, '0' );
		$text = '' === $text ? '0' : $text;
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $text ) > strlen( $maximum ) || ( strlen( $text ) === strlen( $maximum ) && strcmp( $text, $maximum ) > 0 ) ) {
			return false;
		}
		$value = (int) $text;
		return $value >= $min && $value <= $max ? $value : false;
	}

	private static function csv_identifier( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) {
			return false;
		}
		$maximum = (string) PHP_INT_MAX;
		if ( strlen( $value ) > strlen( $maximum ) || ( strlen( $value ) === strlen( $maximum ) && strcmp( $value, $maximum ) > 0 ) ) {
			return false;
		}
		return (int) $value;
	}

	private static function sku_signature( $sku ) {
		return hash(
			'sha256',
			wp_json_encode(
				array(
					'post_id' => (int) $sku['post_id'],
					'meta_id' => (int) $sku['meta_id'],
					'code'    => (string) $sku['code'],
					'name'    => (string) $sku['name'],
					'weight'  => (string) $sku['weight'],
				),
				JSON_UNESCAPED_UNICODE
			)
		);
	}

	private static function import_error( $message ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => 'sosc_packing',
					'tab'         => 'products',
					'sosc_notice' => rawurlencode( $message ),
					'sosc_error'  => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public static function individual() {
		self::header( '個別対応配送' );
		self::individual_table();
		self::footer();
	}

	public static function individual_orders_page() {
		if ( ! current_user_can( 'wel_manage_order' ) ) {
			wp_die( esc_html__( 'You are not allowed to perform this action.', 'so-short-code' ) );
		}
		echo '<div class="wrap"><h1>箱詰め個別対応</h1>';
		self::notice();
		self::individual_table();
		echo '</div>';
	}

	private static function individual_table() {
		global $wpdb;
		$page_number = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page    = 50;
		$offset      = ( $page_number - 1 ) * $per_page;
		$unassigned = isset( $_GET['unassigned'] ) && '1' === $_GET['unassigned'];
		$where = " WHERE individual_state IS NOT NULL";
		if ( $unassigned ) {
			$where .= " AND individual_state IN ('pending','working') AND (assignee_user_id IS NULL OR assignee_user_id=0)";
		}
		$sort = " ORDER BY (individual_state='done'),created_at,id";
		if ( current_user_can( 'manage_options' ) ) {
			$total_rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table( 'orders' ) . $where );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'orders' ) . $where . $sort . ' LIMIT %d OFFSET %d', $per_page, $offset ) );
		} else {
			$all_rows = $wpdb->get_results( 'SELECT id,order_id FROM ' . Database::table( 'orders' ) . $where . $sort );
			$visible = array_values( array_filter( (array) $all_rows, static function ( $row ) {
				return self::can_manage_order( (int) $row->order_id, 'read' );
			} ) );
			$total_rows = count( $visible );
			$page_ids = array_map( 'intval', wp_list_pluck( array_slice( $visible, $offset, $per_page ), 'id' ) );
			$rows = array();
			if ( $page_ids ) {
				$placeholders = implode( ',', array_fill( 0, count( $page_ids ), '%d' ) );
				$loaded = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Database::table( 'orders' ) . " WHERE id IN ({$placeholders})", $page_ids ) );
				$by_id = array();
				foreach ( (array) $loaded as $loaded_row ) {
					$by_id[ (int) $loaded_row->id ] = $loaded_row;
				}
				foreach ( $page_ids as $page_id ) {
					if ( isset( $by_id[ $page_id ] ) ) {
						$rows[] = $by_id[ $page_id ];
					}
				}
			}
		}
		$users       = get_users( array( 'fields' => array( 'ID', 'display_name' ) ) );
		$filter_url = $unassigned ? remove_query_arg( array( 'unassigned', 'paged' ) ) : add_query_arg( 'unassigned', '1', remove_query_arg( 'paged' ) );
		echo '<p><a class="button" href="' . esc_url( $filter_url ) . '">' . ( $unassigned ? 'すべて表示' : '担当者未設定の未処理だけ表示' ) . '</a></p>';
		$export_url = add_query_arg( 'unassigned', $unassigned ? '1' : '0', admin_url( 'admin-post.php?action=sosc_packing_export_individual' ) );
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( $export_url, 'sosc_packing_export_individual' ) ) . '">未処理の一覧をCSV出力</a></p>';
		echo '<table class="widefat striped"><thead><tr><th>受注ID</th><th>理由・送料</th><th>対応内容</th><th>更新日時</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$hours = self::individual_elapsed_hours( $row->created_at );
			$alert = 'done' === $row->individual_state ? '' : ( $hours >= 48 ? '⚠ 長期滞留' : ( $hours >= 24 ? '⚠ 注意' : '' ) );
			echo '<tr><td>' . esc_html( $row->order_id ) . ( '' === $alert ? '' : '<br><strong>' . esc_html( $alert . '（' . $hours . '時間）' ) . '</strong>' ) . '</td><td>' . esc_html( $row->reason_code ) . '<br>請求送料: ' . esc_html( $row->shipping_total ) . '</td><td><form method="post">';
			wp_nonce_field( 'sosc_packing_individual' );
			echo '<input type="hidden" name="sosc_packing_action" value="update_individual"><input type="hidden" name="record_id" value="' . esc_attr( $row->id ) . '"><input type="hidden" name="business_revision" value="' . esc_attr( $row->business_revision ) . '">';
			echo '<label>状態 <select name="individual_state"><option value="pending" ' . selected( 'pending', $row->individual_state, false ) . '>未対応</option><option value="working" ' . selected( 'working', $row->individual_state, false ) . '>対応中</option><option value="done" ' . selected( 'done', $row->individual_state, false ) . '>対応済み</option></select></label> ';
			echo '<label>担当者 <select name="assignee_user_id"><option value="0">未設定</option>';
			foreach ( $users as $user ) {
				echo '<option value="' . esc_attr( $user->ID ) . '" ' . selected( (int) $row->assignee_user_id, (int) $user->ID, false ) . '>' . esc_html( $user->display_name ) . '</option>';
			}
			echo '</select></label><br><label>対応結果 <select name="outcome"><option value="">選択</option><option value="shipped" ' . selected( 'shipped', $row->outcome, false ) . '>通常発送</option><option value="cancelled" ' . selected( 'cancelled', $row->outcome, false ) . '>キャンセル</option><option value="not_required" ' . selected( 'not_required', $row->outcome, false ) . '>発送不要</option></select></label> ';
			echo '<label>実発送方法 <input name="actual_shipping_method" value="' . esc_attr( $row->actual_shipping_method ) . '"></label><br><label>送料差額 <select name="price_difference_state"><option value="">選択</option><option value="none" ' . selected( 'none', $row->price_difference_state, false ) . '>差額なし</option><option value="store_absorbed" ' . selected( 'store_absorbed', $row->price_difference_state, false ) . '>店舗負担</option><option value="charged" ' . selected( 'charged', $row->price_difference_state, false ) . '>追加請求完了</option><option value="refunded" ' . selected( 'refunded', $row->price_difference_state, false ) . '>返金完了</option></select></label><br>';
			echo '<label><input type="checkbox" name="contacted" value="1" ' . checked( ! empty( $row->contacted_at ), true, false ) . '> 購入者へ連絡済み</label>　<label><input type="checkbox" name="consented" value="1" ' . checked( ! empty( $row->consented_at ), true, false ) . '> 購入者同意済み</label>　<label><input type="checkbox" name="adjustment_completed" value="1" ' . checked( ! empty( $row->adjustment_completed_at ), true, false ) . '> 差額決済・返金手続完了</label><br>';
			echo '<label>運用メモ<br><textarea name="operation_note" maxlength="1000" rows="3" cols="50">' . esc_textarea( $row->operation_note ) . '</textarea></label><br><label>変更理由 <input name="change_reason" maxlength="500" required></label><br><button class="button button-primary">更新</button></form></td><td>' . esc_html( get_date_from_gmt( $row->updated_at ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::pagination( $page_number, (int) ceil( $total_rows / $per_page ) );
	}

	public static function export_individual() {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'wel_manage_order' ) ) {
			wp_die( '受注管理権限が必要です。', '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'sosc_packing_export_individual' );
		global $wpdb;
		$where = " WHERE individual_state IN ('pending','working') AND id > %d";
		if ( isset( $_GET['unassigned'] ) && '1' === $_GET['unassigned'] ) {
			$where .= ' AND (assignee_user_id IS NULL OR assignee_user_id=0)';
		}
		$sql = 'SELECT id,order_id,individual_state,reason_code,created_at,assignee_user_id,updated_at FROM ' . Database::table( 'orders' ) . $where . ' ORDER BY id LIMIT 250';
		$out = fopen( 'php://output', 'wb' );
		if ( false === $out ) {
			wp_die( 'CSVを出力できませんでした。' );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="packing-individual.csv"' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( '受注ID', '状態', '理由', '経過時間', '担当者ID', '更新日時', '管理画面URL' ), ',', '"', '' );
		$cursor = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $cursor ) );
			foreach ( (array) $rows as $row ) {
				$cursor = (int) $row->id;
				$order_id = (int) $row->order_id;
				if ( $order_id < 1 || ! self::can_manage_order( $order_id, 'read' ) ) {
					continue;
				}
				$url = add_query_arg( array( 'page' => 'usces_orderlist', 'order_action' => 'edit', 'order_id' => $order_id, 'wc_nonce' => wp_create_nonce( 'order_edit' ) ), admin_url( 'admin.php' ) );
				fputcsv( $out, array( $order_id, sanitize_key( $row->individual_state ), ltrim( sanitize_key( $row->reason_code ), '-' ), self::individual_elapsed_hours( $row->created_at ), (int) $row->assignee_user_id, get_date_from_gmt( $row->updated_at, 'Y-m-d H:i:s' ), $url ), ',', '"', '' );
			}
		} while ( count( (array) $rows ) === 250 );
		fclose( $out );
		exit;
	}

	private static function individual_elapsed_hours( $created_at ) {
		$created = strtotime( $created_at . ' UTC' );
		return false === $created ? 0 : intdiv( max( 0, time() - $created ), HOUR_IN_SECONDS );
	}

	private static function can_manage_order( $order_id, $action ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( $order_id < 1 || ! current_user_can( 'wel_manage_order', $order_id ) ) {
			return false;
		}
		return (bool) apply_filters( 'sosc_packing_can_manage_order', true, $order_id, $action );
	}

	private static function pagination( $current, $total ) {
		if ( $total < 2 ) {
			return;
		}
		$base = str_replace( '999999999', '%#%', esc_url( add_query_arg( 'paged', 999999999 ) ) );
		echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
			paginate_links(
				array(
					'base'      => $base,
					'current'   => $current,
					'total'     => $total,
					'prev_text' => '‹',
					'next_text' => '›',
				)
			)
		) . '</div></div>';
	}

	public static function reference() {
		self::header( '箱詰め参考計算' );
		if ( Settings::draft() ) {
			echo '<p>参考計算には適用済みの基本設定を使用します。下書きは反映されません。</p>';
		}
		$result = null;
		$lines  = isset( $_POST['reference_items'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reference_items'] ) ) : '';
		if ( isset( $_POST['sosc_reference_calculate'] ) ) {
			check_admin_referer( 'sosc_packing_reference' );
			if ( ! Settings::enabled() ) {
				$result = new \WP_Error( 'packing_disabled', '箱詰め送料計算が停止中のため、参考計算は実行できません。' );
			} else {
				$cart = array();
				foreach ( preg_split( '/\r\n|\r|\n/', $lines ) as $line ) {
					$parts = array_map( 'trim', str_getcsv( $line ) );
					if ( 3 !== count( $parts ) || false === self::csv_identifier( $parts[0] ) || false === self::csv_identifier( $parts[2] ) ) {
						$result = new \WP_Error( 'invalid_reference_items', '商品は1行につき「post_id,SKUコード,数量」で入力してください。' );
						break;
					}
					$cart[] = array(
						'post_id'  => self::csv_identifier( $parts[0] ),
						'sku'      => rawurlencode( $parts[1] ),
						'quantity' => self::csv_identifier( $parts[2] ),
					);
				}
				if ( ! is_wp_error( $result ) ) {
					$pref     = isset( $_POST['reference_pref'] ) ? sanitize_text_field( wp_unslash( $_POST['reference_pref'] ) ) : '';
					$country  = isset( $_POST['reference_country'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['reference_country'] ) ) ) : 'JP';
					$delivery = Settings::welcart_id( $_POST['reference_delivery'] ?? null );
					if ( false === $delivery ) {
						$result = new \WP_Error( 'invalid_reference_delivery', '配送方法のIDが不正です。' );
					}
					$entry    = array(
						'customer' => array(
							'country' => $country,
							'pref'    => $pref,
						),
						'delivery' => array(
							'country' => $country,
							'pref'    => $pref,
						),
						'order'    => array( 'delivery_method' => $delivery ),
					);
					if ( ! is_wp_error( $result ) ) {
						$result = ( new Calculator() )->calculate( $cart, $entry );
					}
				}
			}
		}
		if ( is_wp_error( $result ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
		} elseif ( is_array( $result ) ) {
			echo '<div class="notice notice-success inline"><p>参考計算が完了しました。この結果はWelcart受注の送料を変更しません。</p><pre>' . esc_html( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) ) . '</pre></div>';
		}
		echo '<form method="post">';
		wp_nonce_field( 'sosc_packing_reference' );
		echo '<table class="form-table"><tr><th><label for="sosc-reference-items">商品</label></th><td><textarea id="sosc-reference-items" required class="large-text code" rows="8" name="reference_items" placeholder="123,SKU-001,2">' . esc_textarea( $lines ) . '</textarea><p class="description">1行につき post_id,SKUコード,数量</p></td></tr><tr><th><label for="sosc-reference-delivery">配送方法</label></th><td>' . wp_kses( self::delivery_select( 'reference_delivery', isset( $_POST['reference_delivery'] ) ? absint( $_POST['reference_delivery'] ) : '', 'sosc-reference-delivery' ), self::select_allowed_html() ) . '</td></tr><tr><th><label for="sosc-reference-country">国コード</label></th><td><input id="sosc-reference-country" required maxlength="2" name="reference_country" value="' . esc_attr( isset( $_POST['reference_country'] ) ? sanitize_text_field( wp_unslash( $_POST['reference_country'] ) ) : 'JP' ) . '"></td></tr><tr><th><label for="sosc-reference-pref">都道府県</label></th><td><input id="sosc-reference-pref" required name="reference_pref" value="' . esc_attr( isset( $_POST['reference_pref'] ) ? sanitize_text_field( wp_unslash( $_POST['reference_pref'] ) ) : '' ) . '"></td></tr></table><p><button class="button button-primary" name="sosc_reference_calculate" value="1">参考計算</button></p></form>';
		self::footer();
	}

	public static function system() {
		global $wpdb;
		self::header( '箱詰めシステム状態' );
		$schedule_error = get_option( 'sosc_packing_schedule_error', '' );
		if ( $schedule_error ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( '日次保守処理を予約できませんでした: ' . $schedule_error ) . '</p></div>';
		}
		$log_count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Database::table( 'logs' ) );
		$library = Settings::enabled() ? '読込エラー（配布ファイルを確認してください）' : '待機中（送料計算の開始時に読み込みます）';
		if ( class_exists( '\\DVDoug\\BoxPacker\\Packer' ) ) {
			$library = '読込済み';
		}
		echo '<table class="widefat striped"><tbody><tr><th>DBスキーマ</th><td>' . esc_html( get_option( 'sosc_packing_db_version', '未作成' ) ) . '</td></tr><tr><th>BoxPacker</th><td>' . esc_html( $library ) . '</td></tr><tr><th>Welcart</th><td>' . ( defined( 'USCES_VERSION' ) ? esc_html( USCES_VERSION ) : '未検出' ) . '</td></tr><tr><th>最終Cron成功</th><td>' . esc_html( get_option( 'sosc_packing_last_cron_success', '未実行' ) ) . '</td></tr><tr><th>ログ件数</th><td>' . esc_html( $log_count ) . '</td></tr></tbody></table>';
		$logs = $wpdb->get_results( 'SELECT * FROM ' . Database::table( 'logs' ) . ' ORDER BY created_at DESC,id DESC LIMIT 100' );
		echo '<h2>直近の計算・運用ログ</h2><table class="widefat striped"><thead><tr><th>日時</th><th>レベル</th><th>理由</th><th>受注</th><th>内容</th></tr></thead><tbody>';
		foreach ( $logs as $log ) {
			echo '<tr><td>' . esc_html( get_date_from_gmt( $log->created_at ) ) . '</td><td>' . esc_html( $log->level ) . '</td><td>' . esc_html( $log->reason_code ) . '</td><td>' . esc_html( $log->order_id ) . '</td><td><code>' . esc_html( $log->context ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
		self::settings_migration_panel();
		echo '<form method="post">';
		wp_nonce_field( 'sosc_packing_admin' );
		echo '<input type="hidden" name="sosc_packing_action" value="run_maintenance">';
		echo '<p class="submit"><button class="button button-secondary" type="submit">保守処理を今すぐ実行</button></p>';
		echo '</form>';
		self::footer();
	}

	public static function explanation() {
		self::header( '箱詰め設定の説明' );
		echo '<p>箱詰め送料計算で使用する用語、変更できる設定、固定設定をまとめています。</p>';
		echo '<h2>用語解説</h2>';
		echo '<table class="widefat striped"><thead><tr><th>用語</th><th>説明</th></tr></thead><tbody>';
		echo '<tr><td>SKU</td><td>同じ商品内のサイズや色などを区別する販売単位です。箱詰めではSKUごとに寸法、重量、梱包条件を使用します。</td></tr>';
		echo '<tr><td>内寸</td><td>外箱の内側で実際に商品を入れられる幅・長さ・深さです。外箱の外寸ではありません。</td></tr>';
		echo '<tr><td>梱包マージン</td><td>緩衝材などに必要な余裕を商品寸法へ加算する値です。有効時は実寸にマージンを加えた大きさで判定します。</td></tr>';
		echo '<tr><td>天地固定</td><td>商品を横倒しにせず、指定した上下方向を保ったまま箱へ入れる条件です。</td></tr>';
		echo '<tr><td>クール必須</td><td>冷蔵・冷凍など、クール便対応の外箱と配送方法を必要とする商品条件です。</td></tr>';
		echo '<tr><td>個別対応配送</td><td>数量・重量上限超過、計算不能など、自動箱詰めできない注文に適用する配送方法です。</td></tr>';
		echo '<tr><td>参考計算</td><td>入力した商品・SKUと数量で箱詰め結果を確認する管理者向け試算です。実際の受注結果は変更しません。</td></tr>';
		echo '<tr><td>設定リビジョン</td><td>箱詰め条件の変更世代を表す内部番号です。設定変更後に古い計算結果を再利用しないために使用します。</td></tr>';
		echo '</tbody></table>';
		echo '<h2>基本設定</h2>';
		echo '<table class="widefat striped"><thead><tr><th>設定</th><th>説明</th></tr></thead><tbody>';
		echo '<tr><td>重量判定を利用する</td><td>SKU重量を使って注文全体の重量上限を判定します。有効にした場合だけ「重量上限(g)」が表示され、対象SKUの重量設定が必要になります。</td></tr>';
		echo '<tr><td>重量上限(g)</td><td>自動箱詰めできる注文全体の商品重量の上限です。超過した注文は個別対応配送へ切り替えます。外箱の重量は含みません。</td></tr>';
		echo '<tr><td>クール必須判定を利用する</td><td>クール必須の商品を判定し、対象注文ではクール便用として有効な外箱だけを使用します。</td></tr>';
		echo '<tr><td>梱包マージンを利用する</td><td>SKUに設定したマージンを商品寸法へ加えて箱詰めします。無効時は商品の実寸だけを使用します。</td></tr>';
		echo '<tr><td>天地固定を利用する</td><td>SKUの天地固定設定を箱詰め時の向きへ反映します。無効時は箱へ収まるよう商品の向きを変えられます。</td></tr>';
		echo '<tr><td>同時購入数上限</td><td>1注文で自動箱詰めする対象商品の合計数量です。上限を超えた注文は個別対応配送へ切り替えます。</td></tr>';
		echo '<tr><td>個別対応配送方法</td><td>自動箱詰めできない注文へ適用するWelcartの配送方法です。</td></tr>';
		echo '<tr><td>個別対応送料</td><td>個別対応配送へ切り替えた注文に使用するWelcartの送料設定です。</td></tr>';
		echo '<tr><td>個別対応送料方針</td><td>「表示送料を確定額とする」は注文時の表示額を確定送料にします。「注文後に差額確認を行う」は注文後に実送料との差額を確認する運用です。</td></tr>';
		echo '</tbody></table>';
		echo '<h2>外箱設定</h2>';
		echo '<table class="widefat striped"><thead><tr><th>設定</th><th>説明</th></tr></thead><tbody>';
		echo '<tr><td>箱名</td><td>管理画面と購入者の確認画面に表示する名称です。購入者に見せられない倉庫内コードなどは含めません。</td></tr>';
		echo '<tr><td>内寸(mm)</td><td>箱の内側の幅・長さ・深さです。容量が小さい有効な箱から順に調べ、商品がすべて入る箱を採用します。</td></tr>';
		echo '<tr><td>Welcart配送方法・送料</td><td>その箱を使用したときに適用する配送方法と送料です。</td></tr>';
		echo '<tr><td>優先順位</td><td>同じ内寸容量の箱が複数ある場合の判定順です。数値が小さい箱を先に使用します。</td></tr>';
		echo '<tr><td>状態</td><td>有効な箱だけを新しい箱詰め計算の候補にします。無効にしても過去の受注結果は変更しません。</td></tr>';
		echo '</tbody></table>';
		echo '<h2>商品・SKU設定</h2>';
		echo '<table class="widefat striped"><thead><tr><th>設定・操作</th><th>説明</th></tr></thead><tbody>';
		echo '<tr><td>商品共通設定</td><td>商品が箱詰め対象か、クール必須かなど、商品内のSKUに共通する条件です。</td></tr>';
		echo '<tr><td>SKU寸法</td><td>商品の幅・長さ・高さです。箱詰め対象SKUでは必須で、梱包マージンが有効な場合は加算後の寸法を使用します。</td></tr>';
		echo '<tr><td>SKU重量</td><td>商品編集画面の「箱詰め設定」で入力し、WelcartのSKU重量に保存します。重量判定が有効な場合に必須です。</td></tr>';
		echo '<tr><td>CSVを事前チェック</td><td>CSVを保存する前に全行の形式と設定内容を検証します。エラーが1件でもある場合は保存できません。</td></tr>';
		echo '<tr><td>CSV取込の確定</td><td>事前チェックした同じファイルを一括保存します。事前チェック後にファイル、SKU、箱詰め設定が変わった場合は、もう一度事前チェックが必要です。</td></tr>';
		echo '</tbody></table>';
		echo '<h2>固定設定</h2>';
		echo '<p>次の値は安全性と運用基準を統一するため変更できません。</p>';
		echo '<table class="widefat striped"><thead><tr><th>項目</th><th>固定値</th><th>説明</th></tr></thead><tbody>';
		echo '<tr><td>箱詰め送料計算</td><td>準備完了後は常時利用</td><td>「その他」でWelcart箱詰め設定を有効にし、基本設定を保存します。不足があれば下書きとなります。外箱・商品設定を整えた後、基本設定を再保存して反映します。</td></tr>';
		echo '<tr><td>SKU行数上限</td><td>' . esc_html( Settings::FIXED_SKU_LIMIT ) . '行</td><td>1回の計算で扱うSKU行数の上限です。超過時は個別対応配送へ切り替えます。</td></tr>';
		echo '<tr><td>注意時間</td><td>' . esc_html( Settings::FIXED_ATTENTION_HOURS ) . '時間</td><td>個別対応が未処理のまま経過した場合に注意対象とする時間です。</td></tr>';
		echo '<tr><td>長期滞留時間</td><td>' . esc_html( Settings::FIXED_OVERDUE_HOURS ) . '時間</td><td>個別対応を長期滞留として扱う時間です。</td></tr>';
		echo '<tr><td>ログ保持日数</td><td>' . esc_html( Settings::FIXED_LOG_RETENTION_DAYS ) . '日</td><td>通常の計算・運用ログを保持する期間です。</td></tr>';
		echo '<tr><td>自動箱詰め数量の目安</td><td>' . esc_html( Settings::FIXED_PACKING_QUANTITY_GUIDE ) . '点</td><td>運用上の目安です。実際の計算結果は商品寸法、外箱、配送先などにより変わります。</td></tr>';
		echo '<tr><td>確認画面の案内文</td><td>' . esc_html( Settings::FIXED_CUSTOMER_MESSAGE ) . '</td><td>購入者の確認画面へ表示する固定案内です。</td></tr>';
		echo '</tbody></table>';
		self::footer();
	}

	private static function settings_migration_panel() {
		global $wpdb;
		$blocked = get_option( 'sosc_settings_migration_blocked', false );
		if ( is_string( $blocked ) && '' !== $blocked ) {
			echo '<div class="notice notice-error inline"><h2>設定テーブルの移行に失敗しました</h2><p>エラー: ' . esc_html( $blocked ) . '</p><p>データベースの権限と空き容量を確認し、問題を解消してから再読み込みしてください。</p></div>';
			return;
		}
		if ( ! is_array( $blocked ) || ! $blocked ) {
			return;
		}
		$table = $wpdb->prefix . 'so_short_code';
		echo '<div class="notice notice-error inline"><h2>既存設定の重複を解決してください</h2><p>バックアップ: ' . esc_html( get_option( 'sosc_settings_migration_backup', '' ) ) . '</p>';
		foreach ( $blocked as $name ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,param_value FROM {$table} WHERE param_name=%s ORDER BY id", $name ) );
			echo '<form method="post"><p><strong>' . esc_html( $name ) . '</strong></p>';
			wp_nonce_field( 'sosc_packing_admin' );
			echo '<input type="hidden" name="sosc_packing_action" value="resolve_settings_duplicate"><input type="hidden" name="param_name" value="' . esc_attr( $name ) . '">';
			foreach ( $rows as $row ) {
				echo '<label><input required type="radio" name="keep_id" value="' . esc_attr( $row->id ) . '"> ID ' . esc_html( $row->id ) . ': ' . esc_html( $row->param_value ) . '</label><br>';
			}
			echo '<button class="button">この値を保持</button></form>';
		}
		echo '</div>';
	}

	private static function header( $title ) {
		echo '<div class="wrap"><h1>箱詰め設定</h1><nav class="nav-tab-wrapper" aria-label="箱詰め設定">';
		$current_tab = self::current_tab();
		foreach ( self::tabs() as $tab => $details ) {
			if ( ! current_user_can( $details['capability'] ) ) {
				continue;
			}
			$class = 'nav-tab' . ( $current_tab === $tab ? ' nav-tab-active' : '' );
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( self::tab_url( $tab ) ) . '">' . esc_html( $details['label'] ) . '</a>';
		}
		echo '</nav>';
		if ( '' !== $title ) {
			echo '<h2>' . esc_html( $title ) . '</h2>';
		}
		self::notice();
	}

	private static function tabs() {
		return array(
			'dashboard'   => array(
				'label'      => '基本設定',
				'callback'   => 'dashboard',
				'capability' => 'manage_options',
			),
			'boxes'       => array(
				'label'      => '外箱設定',
				'callback'   => 'boxes',
				'capability' => 'manage_options',
			),
			'products'    => array(
				'label'      => '商品設定状況',
				'callback'   => 'products',
				'capability' => 'manage_options',
			),
			'individual'  => array(
				'label'      => '個別対応配送',
				'callback'   => 'individual',
				'capability' => 'manage_options',
			),
			'reference'   => array(
				'label'      => '参考計算',
				'callback'   => 'reference',
				'capability' => 'manage_options',
			),
			'system'      => array(
				'label'      => 'システム状態',
				'callback'   => 'system',
				'capability' => 'manage_options',
			),
			'explanation' => array(
				'label'      => '説明',
				'callback'   => 'explanation',
				'capability' => 'manage_options',
			),
		);
	}

	private static function current_tab() {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		$tabs = self::tabs();
		if ( isset( $tabs[ $tab ] ) ) {
			return $tab;
		}
		return current_user_can( 'manage_options' ) ? 'dashboard' : 'individual';
	}

	private static function tab_url( $tab ) {
		return add_query_arg(
			array(
				'page' => 'sosc_packing',
				'tab'  => $tab,
			),
			admin_url( 'admin.php' )
		);
	}

	private static function footer() {
		echo '</div>';
	}

	private static function select_allowed_html() {
		return array(
			'select' => array(
				'id'       => true,
				'name'     => true,
				'required' => true,
			),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
		);
	}

	private static function delivery_select( $name, $selected_value, $id = '', $required = true ) {
		global $usces;
		$html = '<select' . ( $required ? ' required' : '' ) . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' name="' . esc_attr( $name ) . '"><option value="">選択してください</option>';
		$rows = isset( $usces->options['delivery_method'] ) ? (array) $usces->options['delivery_method'] : array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['id'] ) ) {
				continue;
			}
			$html .= '<option value="' . esc_attr( $row['id'] ) . '" ' . selected( (string) $selected_value, (string) $row['id'], false ) . '>' . esc_html( $row['name'] . ' (ID:' . $row['id'] . ')' ) . '</option>';
		}
		return $html . '</select>';
	}

	private static function shipping_select( $name, $selected_value, $id = '', $required = true ) {
		global $usces;
		$html = '<select' . ( $required ? ' required' : '' ) . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' name="' . esc_attr( $name ) . '"><option value="">選択してください</option>';
		$rows = isset( $usces->options['shipping_charge'] ) ? (array) $usces->options['shipping_charge'] : array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['id'] ) ) {
				continue;
			}
			$html .= '<option value="' . esc_attr( $row['id'] ) . '" ' . selected( (string) $selected_value, (string) $row['id'], false ) . '>' . esc_html( $row['name'] . ' (ID:' . $row['id'] . ')' ) . '</option>';
		}
		return $html . '</select>';
	}
}
