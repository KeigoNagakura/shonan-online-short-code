<?php
if (!defined('ABSPATH')) exit;

/**
 * Validate update metadata before WordPress is allowed to consume it.
 *
 * Update packages must be release assets of the configured public repository.
 */
function sosc_validate_update_meta($meta)
{
    if (!is_array($meta) || empty($meta['version']) || empty($meta['download_url']) || empty($meta['sha256'])) {
        return false;
    }
    foreach (['version', 'download_url', 'sha256', 'name', 'author', 'homepage', 'author_profile', 'tested', 'requires', 'requires_php', 'last_updated'] as $field) {
        if (isset($meta[$field]) && !is_string($meta[$field])) {
            return false;
        }
    }
    if (!preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', (string) $meta['version'])) {
        return false;
    }
    if (!preg_match('/^[a-f0-9]{64}$/i', (string) $meta['sha256'])) {
        return false;
    }
    return sosc_is_managed_update_package($meta['download_url'], $meta['version']);
}

/**
 * Return a display URL only when it uses HTTPS.
 */
function sosc_update_display_url($value)
{
    if (!is_string($value)) return '';
    $url = esc_url_raw((string) $value, ['https']);
    return 'https' === strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) ? $url : '';
}

/**
 * Determine whether a package URL belongs to this plugin's update channel.
 */
function sosc_is_managed_update_package($package, $version = null)
{
    $asset_version = sosc_update_package_version($package);
    return $asset_version !== null && ($version === null || $asset_version === $version);
}

function sosc_update_package_version($package)
{
    if (!is_string($package)) return null;
    $package_url = wp_parse_url((string) $package);
    if (!is_array($package_url)) {
        return null;
    }
    if ('https' !== strtolower($package_url['scheme'] ?? '') || 'github.com' !== strtolower($package_url['host'] ?? '') || isset($package_url['user']) || isset($package_url['pass']) || isset($package_url['port']) || isset($package_url['query']) || isset($package_url['fragment'])) {
        return null;
    }
    $pattern = '#^/KeigoNagakura/shonan-online-short-code/releases/download/v([0-9]+\.[0-9]+\.[0-9]+)/so-short-code-([0-9]{2,})\.([0-9]{2,})\.([0-9]{2,})\.zip$#';
    if (!preg_match($pattern, $package_url['path'] ?? '', $matches)) return null;
    $asset_version = implode('.', array_map('intval', array_slice($matches, 2, 3)));
    return $matches[1] === $asset_version ? $asset_version : null;
}

/** Convert GitHub's latest release response into our verified update metadata. */
function sosc_release_to_update_meta($release)
{
    if (!is_array($release) || !empty($release['draft']) || !empty($release['prerelease']) || !is_string($release['tag_name'] ?? null)) return null;
    if (!preg_match('/^v([0-9]+\.[0-9]+\.[0-9]+)$/', $release['tag_name'], $match)) return null;
    $version = $match[1];
    $assets = $release['assets'] ?? null;
    if (!is_array($assets)) return null;
    $published_at = $release['published_at'] ?? '';
    foreach ($assets as $asset) {
        if (!is_array($asset) || ($asset['state'] ?? '') !== 'uploaded') continue;
        $url = $asset['browser_download_url'] ?? '';
        $digest = $asset['digest'] ?? '';
        if (!is_string($url) || !sosc_is_managed_update_package($url, $version) || !is_string($digest) || !preg_match('/^sha256:([a-f0-9]{64})$/i', $digest, $hash)) continue;
        $meta = [
            'name' => 'ShonanOnlineShortCode', 'version' => $version,
            'download_url' => $url, 'sha256' => strtolower($hash[1]),
            'homepage' => 'https://github.com/KeigoNagakura/shonan-online-short-code',
            'author' => 'ShonanOnline Keigo Nagakura',
            'author_profile' => 'https://shonan-online.co.jp',
            'requires' => '6.0', 'requires_php' => '8.2',
            'last_updated' => is_string($published_at) ? substr($published_at, 0, 10) : '',
        ];
        return sosc_validate_update_meta($meta) ? $meta : null;
    }
    return null;
}

/**
 * Download this plugin's package and reject it unless its SHA-256 matches metadata.
 */
function sosc_verify_update_package($reply, $package)
{
    if (is_wp_error($reply)) {
        return $reply;
    }
    $version = sosc_update_package_version($package);
    if ($version === null) {
        return $reply;
    }
    $meta = sosc_fetch_update_meta();
    if ((!$meta || !hash_equals($meta['download_url'], $package))
        && version_compare($version, SOSC_VERSION, '>')
        && str_ends_with(SOSC_UPDATE_META_URL, '/latest')) {
        // WordPress may have selected an offer before a newer release was published.
        $tag_endpoint = substr(SOSC_UPDATE_META_URL, 0, -strlen('/latest')) . '/tags/v' . $version;
        $meta = sosc_request_update_meta($tag_endpoint);
    }
    if (!$meta) {
        return new WP_Error('sosc_update_metadata_unavailable', __('Update package metadata could not be verified.', 'so-short-code'));
    }
    if (!hash_equals($meta['download_url'], $package)) {
        return new WP_Error('sosc_update_package_mismatch', __('The update package URL does not match its metadata.', 'so-short-code'));
    }
    if (!function_exists('download_url')) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    $temporary_file = download_url($package, 300, true);
    if (is_wp_error($temporary_file)) {
        return $temporary_file;
    }
    $actual_hash = hash_file('sha256', $temporary_file);
    if (!$actual_hash || !hash_equals(strtolower((string) $meta['sha256']), strtolower($actual_hash))) {
        wp_delete_file($temporary_file);
        return new WP_Error('sosc_update_hash_mismatch', __('更新パッケージの整合性を確認できませんでした。', 'so-short-code'));
    }
    return $temporary_file;
}
add_filter('upgrader_pre_download', 'sosc_verify_update_package', 10, 2);

/** Move the previous default into WordPress's native preference exactly once. */
function sosc_initialize_auto_update_preference()
{
    if (get_site_option('sosc_auto_update_preference_initialized')
        || !add_site_option('sosc_auto_update_preference_initialized', 1)) {
        return;
    }
    $enabled = (array) get_site_option('auto_update_plugins', []);
    if (!in_array(SOSC_PLUGIN_BASENAME, $enabled, true)) {
        $enabled[] = SOSC_PLUGIN_BASENAME;
        if (!update_site_option('auto_update_plugins', $enabled)
            && !in_array(SOSC_PLUGIN_BASENAME, (array) get_site_option('auto_update_plugins', []), true)) {
            delete_site_option('sosc_auto_update_preference_initialized');
        }
    }
}
// The next request after a background upgrade may be WP-Cron, before any admin visit.
add_action('init', 'sosc_initialize_auto_update_preference', 1);
/** ================================
 * 更新用データ
 ==================================*/
/**
 * メタ情報を取得（キャッシュあり）
 */
function sosc_update_cache_key()
{
    return 'sosc_update_meta_' . md5(SOSC_UPDATE_META_URL);
}

function sosc_cached_update_meta()
{
    $cached = get_site_transient(sosc_update_cache_key());
    return sosc_validate_update_meta($cached) ? $cached : null;
}

function sosc_fetch_update_meta($refresh = false)
{
    $cache_key = sosc_update_cache_key();
    if (!$refresh) {
        $cached = get_site_transient($cache_key);
        if ($cached !== false) return sosc_validate_update_meta($cached) ? $cached : null;
    }
    $meta = sosc_request_update_meta(SOSC_UPDATE_META_URL);
    set_site_transient($cache_key, $meta, ($meta ? 30 : 10) * MINUTE_IN_SECONDS);
    return $meta;
}

function sosc_request_update_meta($endpoint)
{
    $args = [
        'timeout' => 10,
        'headers' => [
            'Accept' => 'application/vnd.github+json',
            'User-Agent' => 'so-short-code WordPress updater',
        ],
    ];
    $res = wp_remote_get($endpoint, $args);
    if (is_wp_error($res)) {
        return null;
    }
    $code = wp_remote_retrieve_response_code($res);
    if ($code < 200 || $code >= 300) {
        return null;
    }
    $body = wp_remote_retrieve_body($res);
    return sosc_release_to_update_meta(json_decode($body, true));
}

/** Refresh this plugin's metadata and make it available to the native upgrader. */
function sosc_refresh_plugin_update()
{
    $meta = sosc_fetch_update_meta(true);
    if (!$meta || sosc_cached_update_meta() !== $meta) {
        return false;
    }
    $updates = get_site_transient('update_plugins');
    if (!is_object($updates)) {
        $updates = new stdClass();
    }
    $checked = (array) ($updates->checked ?? []);
    if (!isset($checked[SOSC_PLUGIN_BASENAME])) {
        $checked[SOSC_PLUGIN_BASENAME] = SOSC_VERSION;
        $updates = clone $updates;
        $updates->checked = $checked;
        if (!set_site_transient('update_plugins', $updates)) {
            $current = get_site_transient('update_plugins');
            return is_object($current) && isset($current->checked[SOSC_PLUGIN_BASENAME]);
        }
    }
    return true;
}

/**
 * 更新通知（プラグイン一覧の「更新があります」）
 */
add_filter('site_transient_update_plugins', function ($transient) {
    // WordPressが更新チェックをしていない状態なら何もしない
    if (!is_object($transient) || empty($transient->checked)) {
        return $transient;
    }
    // 自分の情報
    $plugin_file = SOSC_PLUGIN_BASENAME;    // 自分のパス
    $current_ver = SOSC_VERSION;            // 自分のバージョン情報
    // 更新メタ取得
    $meta = sosc_fetch_update_meta();
    // Keep the native toggle available without overwriting a known update during an outage.
    if (!$meta && (isset($transient->response[$plugin_file]) || isset($transient->no_update[$plugin_file]))) {
        return $transient;
    }
    // 更新サーバが返してきた最新バージョン
    $new_ver = $meta['version'] ?? $current_ver;
    // バージョン比較
    if (version_compare($current_ver, $new_ver, '<')) {
        $update = (object) [
            'id'          => 'https://github.com/KeigoNagakura/shonan-online-short-code',
            'slug'        => SOSC_UPDATE_SLUG,              // プラグインスラッグ
            'plugin'      => $plugin_file,                  // pluginsディレクトリから見たファイルパス
            'new_version' => $new_ver,                      // 更新後最新バージョン
            'package'     => $meta['download_url'],         // ダウンロードURL
            'url'         => sosc_update_display_url($meta['homepage'] ?? ''), // プラグインの説明ページURL。
            'tested'      => $meta['tested'] ?? '',         // 動作確認済みWPバージョン
            'requires'    => $meta['requires'] ?? '',       // 最低WPバージョン
            'requires_php' => $meta['requires_php'] ?? '',  // 最低PHPバージョン
        ];
        // このプラグインに「更新あり」を差し込む
        $transient->response[$plugin_file] = $update;
        unset($transient->no_update[$plugin_file]);
    } else {
        // 更新不要なら「なし」にしておく（任意）
        $item = (object) [
            'id'          => 'https://github.com/KeigoNagakura/shonan-online-short-code',
            'slug'        => SOSC_UPDATE_SLUG,
            'plugin'      => $plugin_file,
            'new_version' => $current_ver,            // 更新なしなので現在のバージョン
            'url'         => sosc_update_display_url($meta['homepage'] ?? ''),
            'package'     => '',                      // 更新なしなので空
            'icons'       => $meta['icons'] ?? [],
            'banners'     => $meta['banners'] ?? [],
            'tested'      => $meta['tested'] ?? '',
            'requires'    => $meta['requires'] ?? '',
            'requires_php' => $meta['requires_php'] ?? '',
        ];

        // 「更新なし」リストに入れる
        $transient->no_update[$plugin_file] = $item;

        // 念のため「更新あり」側に残ってたら消す
        if (isset($transient->response[$plugin_file])) {
            unset($transient->response[$plugin_file]);
        }
    }
    return $transient;
});

/**
 * プラグイン詳細（「詳細を表示」リンクの画面）
 */
add_filter('plugins_api', function ($result, $action, $args) {
    // 「プラグイン情報取得」以外のアクションは無視
    if ($action !== 'plugin_information') return $result;
    // うちのプラグイン以外は無視
    if (empty($args->slug) || $args->slug !== SOSC_UPDATE_SLUG) return $result;
    // 自前更新メタ取得（失敗なら既定の挙動に任せる）
    $meta = sosc_fetch_update_meta();
    if (!$meta) return $result;
    // WordPressプラグイン情報オブジェクト
    $info = (object) [
        'name'          => $meta['name'] ?? 'ShonanOnlineShortCode',    // プラグインタイトル
        'slug'          => SOSC_UPDATE_SLUG,                            // プラグインスラッグ
        'version'       => $meta['version'],                            // 最新バージョン番号
        // 表示用情報
        'author'        => $meta['author'] ?? '',           // 作者名
        'author_profile' => sosc_update_display_url($meta['author_profile'] ?? ''), // 作者プロフィールURL(なしでもOK)
        'homepage'      => sosc_update_display_url($meta['homepage'] ?? ''), // プラグイン公式ページURL
        // 互換性情報（表示・判断用）
        'requires'      => $meta['requires'] ?? '',         // 最低WPバージョン
        'tested'        => $meta['tested'] ?? '',           // 動作確認済みWPバージョン
        'requires_php'  => $meta['requires_php'] ?? '',     // 最低PHPバージョン
        'download_link' => $meta['download_url'],           // ダウンロードURL
        'last_updated'  => $meta['last_updated'] ?? '',     // 更新日時（表示用）
        // 詳細画面のタブ内容(settings.phpから取得) 
        'sections'      => [
            'description'  => SOSC_DESCRIPTION, // 説明文
            'installation' => INSTALLATION,     // インストール
            'changelog'    => CHANGELOG,        // 更新ログ
        ],
        // 上部のバナー画像
        'banners' => [
            'low' => SOSC_BANNER,
            'high'=> SOSC_BANNER
        ],  
        // プラグイン一覧のアイコン
        'icons'   => [
            '1x' => SOSC_ICON,
            '2x' => SOSC_ICON
        ],
    ];
    return $info;
}, 10, 3);
