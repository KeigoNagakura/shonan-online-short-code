<?php
if (!defined('ABSPATH')) exit;
/**
 * フロント：CSS/JS読み込み
 * ※基本的に先読み込み(テンプレート優先)
 */
function sosc_enqueue_first_front_assets() {
    if (!sosc_front_assets_required()) {
        return;
    }
    sosc_enqueue_first_assets();
}
add_action('wp_enqueue_scripts', 'sosc_enqueue_first_front_assets', 0);

/**
 * 管理画面：特定ページだけCSS/JS読み込み
 * ※基本的に先読み込み(テンプレート優先)
 */
function sosc_enqueue_admin_first_assets($hook) {
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (!$page || !in_array($page, SOSC_ADMIN_PAGES, true)) {
        return;
    }
    sosc_enqueue_first_assets();
}
add_action('admin_enqueue_scripts', 'sosc_enqueue_admin_first_assets', 0);

/**
 * フロント：CSS/JS読み込み
 * ※後読み込み
 */
function sosc_enqueue_last_front_assets() {
    if (!sosc_front_assets_required()) {
        return;
    }
    // 基本読み込み
    sosc_enqueue_last_assets();
}
add_action('wp_enqueue_scripts', 'sosc_enqueue_last_front_assets', 10);

/**
 * Ensure assets are available for shortcodes rendered outside post content.
 *
 * @param mixed  $return Early shortcode return value.
 * @param string $tag    Shortcode tag.
 * @return mixed
 */
function sosc_enqueue_dynamic_shortcode_assets($return, $tag) {
    if (0 === strpos((string) $tag, 'sosc_')) {
        sosc_enqueue_first_assets();
        sosc_enqueue_last_assets();
        if (did_action('wp_head') && !did_action('wp_footer')) {
            wp_print_styles(['bootstrap-scoped', 'sosc-common-css', 'sosc-cf-add-css', 'sosc-cw-cus-css', 'sosc-code-css', 'sosc-other-css']);
        }
    }
    return $return;
}
add_filter('pre_do_shortcode_tag', 'sosc_enqueue_dynamic_shortcode_assets', 10, 2);

/**
 * 管理画面：特定ページだけCSS/JS読み込み
 * ※基本的に先読み込み(テンプレート優先)
 */
function sosc_enqueue_admin_last_assets($hook) {
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (!$page || !in_array($page, SOSC_ADMIN_PAGES, true)) {
        return;
    }
    if ('sosc_menu' === $page && sosc_welcart_is_available()) {
        wp_enqueue_media();
    }
    sosc_enqueue_last_assets();
    wp_enqueue_script('sosc-admin-tabs', SOSC_JS_PATH . 'admin-tabs.js', [], SOSC_CSS_JS_TIME . '.1', true);
}
add_action('admin_enqueue_scripts', 'sosc_enqueue_admin_last_assets', 10);

/**
 * Save the main plugin settings and redirect back to the settings tab.
 */
function sosc_handle_save_settings() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to perform this action.', 'so-short-code'));
    }
    check_admin_referer('sosc_save_settings', 'sosc_nonce');

    $welcart_available = sosc_welcart_is_available();
    $stamp_id = null;
    if ($welcart_available && isset($_POST['sosc_document_stamp_id'])) {
        $stamp_input = is_string($_POST['sosc_document_stamp_id']) ? wp_unslash($_POST['sosc_document_stamp_id']) : '';
        $stamp_id = ctype_digit($stamp_input) ? (int) $stamp_input : -1;
        if ($stamp_id < 0 || ($stamp_id && !\ShonanOnline\ShortCode\Documents\Download::stamp_path($stamp_id))) {
            sosc_redirect_settings_notice('帳票用ハンコには2MB以下・縦横1～2000pxのPNGまたはJPEG画像を選択してください。', true);
        }
    }

    $backup_enabled = isset($_POST['monthly_backup_is_check']);
    $password = $backup_enabled ? wp_unslash($_POST['monthly_backup_password'] ?? '') : '';
    $remove_password = $backup_enabled && isset($_POST['monthly_backup_password_remove']);
    if ($remove_password && ('' !== $password || '1' !== $_POST['monthly_backup_password_remove'])) {
        sosc_redirect_settings_notice('暗号化パスワードの変更と解除は別々に行ってください。', true);
    }
    if ('' !== $password) {
        if (!is_string($password) || !preg_match('/\A[^\x00-\x1F\x7F]{12,128}\z/u', $password)) {
            sosc_redirect_settings_notice('バックアップ暗号化パスワードは、制御文字を含まない12文字以上128文字以下で入力してください。', true);
        }
    }
    if (('' !== $password || $remove_password) && !\ShonanOnline\ShortCode\Backup\Manager::encryption_available()) {
        sosc_redirect_settings_notice('暗号化ZIPを利用できないため、設定を保存できませんでした。', true);
    }

    global $wpdb;
    if (false === $wpdb->query('START TRANSACTION')) {
        sosc_redirect_settings_notice('設定保存用のトランザクションを開始できませんでした。データベースの状態を確認してください。', true);
    }
    $results = [];
    $checkboxes = ['h1_is_check', 'contents_tm_is_check', 'contents_bm_is_check', 'contact_form_is_check', 'monthly_backup_is_check'];
    if ($welcart_available) {
        $checkboxes[] = 'welcart_pick_up_in_store_is_check';
        $checkboxes[] = 'welcart_service_item_store_is_check';
    }
    foreach ($checkboxes as $key) {
        $results[] = sosc_set_value($key, isset($_POST[$key]) ? '1' : '0');
    }
    $font = isset($_POST['font_change_select']) ? sanitize_key(wp_unslash($_POST['font_change_select'])) : 'default';
    $results[] = sosc_set_value('font_change_select', in_array($font, ['default', 'noto-serif-jp'], true) ? $font : 'default');

    if (null !== $stamp_id) {
        $current_stamp_id = (int) get_option('sosc_document_stamp_id', 0);
        $saved = $current_stamp_id === $stamp_id || update_option('sosc_document_stamp_id', $stamp_id, false);
        $results[] = $saved ? true : new WP_Error('document_stamp_save_failed', '帳票用ハンコの設定を保存できませんでした。');
    }

    if ($remove_password) {
        $results[] = \ShonanOnline\ShortCode\Backup\Manager::clear_encryption_password();
    } elseif ('' !== $password) {
        $results[] = \ShonanOnline\ShortCode\Backup\Manager::set_encryption_password($password);
    } else {
        $required = \ShonanOnline\ShortCode\Backup\Manager::has_encryption_password(true);
        if (is_wp_error($required)) {
            $results[] = $required;
        } elseif ($required) {
            // Restored backups omit the password but retain the encryption requirement.
            $results[] = sosc_set_value('monthly_backup_encryption', 'aes256');
        }
    }

    if ($welcart_available) {
        $packing_enabled = isset($_POST['packing_feature_is_check']) ? '1' : '0';
        $previous_packing = sosc_get_value('packing_feature_is_check', '0');
        $results[] = sosc_set_value('packing_feature_is_check', $packing_enabled);
        if ((string) $previous_packing !== $packing_enabled || '0' === $packing_enabled) {
            $results[] = \ShonanOnline\ShortCode\Packing\Settings::set_runtime_ready(false);
        }
    }

    $error = null;
    foreach ($results as $result) {
        if (is_wp_error($result)) {
            $error = $result;
            break;
        }
    }
    if ($error || false === $wpdb->query('COMMIT')) {
        $wpdb->query('ROLLBACK');
        if (null !== $stamp_id) {
            wp_cache_delete('sosc_document_stamp_id', 'options');
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete('alloptions', 'options');
        }
        $message = $error ? $error->get_error_message() : '設定を保存できませんでした。';
        sosc_redirect_settings_notice($message, true);
    }
    \ShonanOnline\ShortCode\Backup\Plugin::reschedule();
    sosc_redirect_settings_notice('設定を保存しました。', false);
}
add_action('admin_post_sosc_save_settings', 'sosc_handle_save_settings');

/**
 * Redirect to the settings tab with a one-time result notice.
 */
function sosc_redirect_settings_notice($message, $error) {
    $key = 'sosc_settings_notice_' . get_current_user_id();
    set_transient($key, ['message' => sanitize_text_field($message), 'error' => (bool) $error], MINUTE_IN_SECONDS);
    wp_safe_redirect(add_query_arg(['page' => 'sosc_menu', 'tab' => 'other'], admin_url('admin.php')));
    exit;
}

/**
 * 基本読み込み
 * ※基本的に先読み込み(テンプレート優先)
 */
function sosc_enqueue_first_assets() {
    // CSS読み込み
    wp_enqueue_style('bootstrap-scoped',    SOSC_CSS_PATH . 'bootstrap.scoped.min.css',                                     [],                     SOSC_CSS_JS_TIME, 'all');
}

/**
 * 基本読み込み
 */
function sosc_enqueue_last_assets() {
    // CSS読み込み
    wp_enqueue_style('sosc-common-css', SOSC_CSS_PATH . 'sosc-common.css', ['bootstrap-scoped'], SOSC_CSS_JS_TIME, 'all');
    wp_enqueue_style('sosc-code-css',       SOSC_CSS_PATH . 'short-code.css',                                               ['sosc-common-css'],    SOSC_CSS_JS_TIME, 'all');
    if ('1' === (string) sosc_get_value('contact_form_is_check', '0')) {
        wp_enqueue_style('sosc-cf-add-css', SOSC_CSS_PATH . 'contact-form-add.css', ['sosc-common-css'], SOSC_CSS_JS_TIME, 'all');
    }
    foreach (\ShonanOnline\ShortCode\FrontDisplay::MARKERS as $marker) {
        if (sosc_queried_content_contains($marker)) {
            \ShonanOnline\ShortCode\FrontDisplay::enqueue_swell();
            break;
        }
    }
    if (sosc_other_front_features_enabled()) {
        wp_enqueue_style('sosc-other-css', SOSC_CSS_PATH . 'other_function.css', ['sosc-common-css'], SOSC_CSS_JS_TIME, 'all');
        wp_enqueue_script('sosc-other-js', SOSC_JS_PATH . 'other_function.js', ['jquery'], SOSC_CSS_JS_TIME, true);
    }
}

/**
 * Check the current singular post content without rendering it.
 *
 * @param string $needle Content marker.
 * @return bool
 */
function sosc_queried_content_contains($needle) {
    if (!is_singular()) {
        return false;
    }
    $post = get_queried_object();
    return $post instanceof WP_Post && \ShonanOnline\ShortCode\FrontDisplay::contains((string) $post->post_content, $needle);
}

/**
 * Determine whether general front-end behavior is enabled.
 *
 * @return bool
 */
function sosc_other_front_features_enabled() {
    foreach (['h1_is_check', 'contents_tm_is_check', 'contents_bm_is_check', 'contact_form_is_check'] as $setting) {
        if ('1' === (string) sosc_get_value($setting, '0')) {
            return true;
        }
    }
    return 'default' !== (string) sosc_get_value('font_change_select', 'default');
}

/**
 * 機能用読み込み
 */
function sosc_function_assets() {
    if (!sosc_welcart_is_available() || !defined('USCES_CART_NUMBER') ||
        (int) USCES_CART_NUMBER < 1 || !is_page((int) USCES_CART_NUMBER)) {
        return;
    }
    // WelCart店頭受取機能状況取得
    $welcartPickUpInStore = sosc_get_value('welcart_pick_up_in_store_is_check', '0');
    $welcartServiceItemStore = sosc_get_value('welcart_service_item_store_is_check', '0');
    if ($welcartPickUpInStore == '1' || $welcartServiceItemStore == '1') {
        add_filter('usces_filter_the_payment_method_row', 'sosc_mark_welcart_payment_type', 10, 3);
    }
    if ($welcartPickUpInStore == '1') {
        $pickup_asset_version = SOSC_CSS_JS_TIME . '.3';
        wp_enqueue_style('sosc-wc-pick-up-in-store-css', SOSC_CSS_PATH . 'wc_pick_up_in_store.css', [], $pickup_asset_version, 'all');
        wp_enqueue_script('sosc-wc-pick-up-in-store-js', SOSC_JS_PATH . 'short-code/wc_pick_up_in_store.js', ['jquery'], SOSC_CSS_JS_TIME . '.10', true);
    }
    // WelCartサービス商品機能状況取得
    if ($welcartServiceItemStore == '1') {
        wp_enqueue_script('sosc-wc-service-item-store-js', SOSC_JS_PATH . 'short-code/wc_service_item_store.js', ['jquery'], SOSC_CSS_JS_TIME . '.7', true);
    }
}
add_action('wp_enqueue_scripts', 'sosc_function_assets', 10);

function sosc_mark_welcart_payment_type($row, $id, $payment) {
    if (!isset($payment['settlement'])) {
        return $row;
    }
    $type = 'COD' === $payment['settlement'] ? 'cod' : 'other';
    return preg_replace('/<input name="offer\[payment_name\]"/', '<input data-sosc-payment-type="' . $type . '" name="offer[payment_name]"', $row, 1);
}

/**
 * Determine whether the current front-end request needs plugin assets.
 */
function sosc_front_assets_required() {
    $required = false;
    if (is_singular()) {
        $post = get_queried_object();
        $content = $post instanceof WP_Post ? (string) $post->post_content : '';
        foreach (array_merge(['[sosc_'], \ShonanOnline\ShortCode\FrontDisplay::MARKERS) as $marker) {
            if (\ShonanOnline\ShortCode\FrontDisplay::contains($content, $marker)) {
                $required = true;
                break;
            }
        }
    }
    if (!$required) {
        $settings = [
            'h1_is_check',
            'contents_tm_is_check',
            'contents_bm_is_check',
            'contact_form_is_check',
        ];
        $values = sosc_get_values(array_merge($settings, ['font_change_select']));
        foreach ($settings as $setting) {
            if ('1' === (string) ($values[$setting] ?? '0')) {
                $required = true;
                break;
            }
        }
        $required = $required || 'default' !== (string) ($values['font_change_select'] ?? 'default');
    }
    return (bool) apply_filters('sosc_force_front_assets', $required);
}

// /**
//  * タイトルからカテゴリー:やタグ:を外す
//  */
// add_filter('get_the_archive_title', function ($title) {
//     if (is_category()) {
//         $title = single_cat_title('', false);
//     } elseif (is_tag()) {
//         $title = single_tag_title('', false);
//     } elseif (is_author()) {
//         $title = '<span class="vcard">' . get_the_author() . '</span>';
//     }
//     return $title;
// });
