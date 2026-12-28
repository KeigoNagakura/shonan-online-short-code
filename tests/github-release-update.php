<?php
// Isolated contract check for the public GitHub release response.
define('ABSPATH', __DIR__ . '/');
define('SOSC_UPDATE_META_URL', 'https://api.github.com/repos/KeigoNagakura/shonan-online-short-code/releases/latest');
define('SOSC_PLUGIN_BASENAME', 'so-short-code/so_short_code.php');
define('SOSC_VERSION', '3.8.5');
define('SOSC_UPDATE_SLUG', 'so-short-code');
define('MINUTE_IN_SECONDS', 60);
function add_filter($name, $callback, $priority = 10, $arguments = 1) {
    $GLOBALS['filters'][$name] = $callback;
}
function add_action($name, $callback, $priority = 10, $arguments = 1) {
    $GLOBALS['actions'][$name] = $callback;
}
function add_site_option($name, $value) {
    if (isset($GLOBALS['site_options'][$name])) return false;
    $GLOBALS['site_options'][$name] = $value;
    return true;
}
function get_site_option($name, $default = false) {
    return $GLOBALS['site_options'][$name] ?? $default;
}
function update_site_option($name, $value) {
    if (!empty($GLOBALS['fail_site_option_update'])) return false;
    $GLOBALS['site_options'][$name] = $value;
    return true;
}
function delete_site_option($name) {
    unset($GLOBALS['site_options'][$name]);
}
function wp_parse_url($url, $component = -1) {
    return parse_url($url, $component);
}
function get_site_transient($name) {
    return $GLOBALS['transients'][$name] ?? false;
}
function set_site_transient($name, $value, $expiration = 0) {
    if ($name === ($GLOBALS['fail_transient_write'] ?? null)) return false;
    $GLOBALS['transients'][$name] = $value;
    return true;
}
function wp_remote_get($url, $args) {
    $GLOBALS['release_gets'] = ($GLOBALS['release_gets'] ?? 0) + 1;
    $response = $GLOBALS['tag_responses'][$url] ?? $GLOBALS['release_response'];
    return ['code' => $GLOBALS['release_status'] ?? 200, 'body' => json_encode($response)];
}
function wp_remote_retrieve_response_code($response) {
    return $response['code'];
}
function wp_remote_retrieve_body($response) {
    return $response['body'];
}
function is_wp_error($value) {
    return $value instanceof WP_Error;
}
class WP_Error {
    public function __construct(public string $code, public string $message) {}
}
function __($text, $domain = '') {
    return $text;
}
function download_url($url, $timeout, $check_signatures) {
    $GLOBALS['package_downloads'] = ($GLOBALS['package_downloads'] ?? 0) + 1;
    $file = tempnam(sys_get_temp_dir(), 'sosc-update-test-');
    file_put_contents($file, $GLOBALS['test_package_body']);
    return $file;
}
function wp_delete_file($file) {
    unlink($file);
}
function esc_url_raw($url, $protocols = []) {
    return $url;
}
require dirname(__DIR__) . '/src/so-short-code/update/update.php';
$header = file_get_contents(dirname(__DIR__) . '/src/so-short-code/so_short_code.php');
if (strpos($header, 'Update URI: https://github.com/KeigoNagakura/shonan-online-short-code') === false) {
    throw new RuntimeException('The plugin does not declare its update source');
}

$url = 'https://github.com/KeigoNagakura/shonan-online-short-code/releases/download/v3.8.6/so-short-code-03.08.06.zip';
$release = [
    'tag_name' => 'v3.8.6',
    'draft' => false,
    'prerelease' => false,
    'published_at' => '2026-11-10T09:00:00Z',
    'assets' => [[
        'state' => 'uploaded',
        'browser_download_url' => $url,
        'digest' => 'sha256:' . str_repeat('a', 64),
    ]],
];
$meta = sosc_release_to_update_meta($release);
if (!$meta || $meta['version'] !== '3.8.6' || $meta['download_url'] !== $url || $meta['requires_php'] !== '8.2' || strpos($header, 'Requires PHP: 8.2') === false) {
    throw new RuntimeException('Valid release was rejected');
}
set_error_handler(static function ($severity, $message) {
    throw new ErrorException($message, 0, $severity);
});
try {
    if (sosc_release_to_update_meta(array_replace($release, ['assets' => 'unavailable'])) !== null) {
        throw new RuntimeException('Invalid assets collection was accepted');
    }
    $without_date = sosc_release_to_update_meta(array_replace($release, ['published_at' => []]));
    if (!$without_date || $without_date['last_updated'] !== '') {
        throw new RuntimeException('Invalid optional publication date was not discarded');
    }
} finally {
    restore_error_handler();
}
foreach ([
    str_replace('github.com', 'example.com', $url),
    str_replace('/v3.8.6/', '/v3.8.7/', $url),
    str_replace('/so-short-code-03.08.06.zip', '/so-short-code-03.08.07.zip', $url),
    str_replace('github.com', 'user@github.com', $url),
    str_replace('github.com', 'github.com:443', $url),
] as $bad) {
    $release['assets'][0]['browser_download_url'] = $bad;
    if (sosc_release_to_update_meta($release)) throw new RuntimeException('Invalid asset was accepted');
}
$release['assets'][0]['browser_download_url'] = $url;
$release['assets'][0]['digest'] = null;
if (sosc_release_to_update_meta($release)) throw new RuntimeException('Missing digest was accepted');
if (isset($GLOBALS['filters']['auto_update_plugin'])) {
    throw new RuntimeException('Native auto update preference is overridden');
}
$GLOBALS['site_options']['auto_update_plugins'] = ['other/plugin.php'];
$GLOBALS['fail_site_option_update'] = true;
$GLOBALS['actions']['init']();
if (get_site_option('sosc_auto_update_preference_initialized')) {
    throw new RuntimeException('Failed preference migration cannot be retried');
}
$GLOBALS['fail_site_option_update'] = false;
$GLOBALS['actions']['init']();
if (get_site_option('auto_update_plugins') !== ['other/plugin.php', SOSC_PLUGIN_BASENAME]) {
    throw new RuntimeException('The previous auto update default was not migrated correctly');
}
update_site_option('auto_update_plugins', ['other/plugin.php']);
$GLOBALS['actions']['init']();
if (get_site_option('auto_update_plugins') !== ['other/plugin.php']) {
    throw new RuntimeException('An explicit native opt-out was not preserved');
}
$GLOBALS['release_response'] = [
    'tag_name' => 'v3.8.6', 'draft' => false, 'prerelease' => false,
    'published_at' => '2026-11-10T09:00:00Z',
    'assets' => [[
        'state' => 'uploaded', 'browser_download_url' => $url,
        'digest' => 'sha256:' . str_repeat('a', 64),
    ]],
];
$transient = (object) ['checked' => [SOSC_PLUGIN_BASENAME => SOSC_VERSION], 'response' => [], 'no_update' => []];
$checked = $GLOBALS['filters']['site_transient_update_plugins']($transient);
if (($checked->response[SOSC_PLUGIN_BASENAME]->new_version ?? null) !== '3.8.6') {
    throw new RuntimeException('WordPress update offer was not created');
}
if (($checked->response[SOSC_PLUGIN_BASENAME]->id ?? null) !== 'https://github.com/KeigoNagakura/shonan-online-short-code') {
    throw new RuntimeException('Update identity is incorrect');
}
if (isset($checked->response['other/plugin.php'])) {
    throw new RuntimeException('Unrelated plugin update changed');
}
$GLOBALS['release_response']['tag_name'] = 'v3.8.7';
$GLOBALS['release_response']['assets'][0]['browser_download_url'] = 'https://github.com/KeigoNagakura/shonan-online-short-code/releases/download/v3.8.7/so-short-code-03.08.07.zip';
$gets = $GLOBALS['release_gets'];
if (sosc_fetch_update_meta()['version'] !== '3.8.6' || $GLOBALS['release_gets'] !== $gets) {
    throw new RuntimeException('Normal checks should use the metadata cache');
}
$other = (object) ['new_version' => '1.2.3'];
$GLOBALS['fail_transient_write'] = sosc_update_cache_key();
if (sosc_refresh_plugin_update()) {
    throw new RuntimeException('Manual check reported success while serving stale release metadata');
}
unset($GLOBALS['fail_transient_write']);
$GLOBALS['transients']['update_plugins'] = (object) ['checked' => ['other/plugin.php' => '1.2.2'], 'response' => ['other/plugin.php' => $other]];
$GLOBALS['fail_transient_write'] = 'update_plugins';
if (sosc_refresh_plugin_update()) {
    throw new RuntimeException('Manual check reported success without a stored native update offer');
}
unset($GLOBALS['fail_transient_write']);
$gets = $GLOBALS['release_gets'];
if (!sosc_refresh_plugin_update() || $GLOBALS['release_gets'] !== $gets + 1 || sosc_cached_update_meta()['version'] !== '3.8.7') {
    throw new RuntimeException('Manual update check did not bypass the metadata cache');
}
$GLOBALS['fail_transient_write'] = sosc_update_cache_key();
if (!sosc_refresh_plugin_update()) {
    throw new RuntimeException('A manual check with identical cached metadata should succeed');
}
unset($GLOBALS['fail_transient_write']);
$checked = $GLOBALS['filters']['site_transient_update_plugins'](get_site_transient('update_plugins'));
if (($checked->response[SOSC_PLUGIN_BASENAME]->new_version ?? null) !== '3.8.7' || $checked->response['other/plugin.php'] !== $other) {
    throw new RuntimeException('Manual check did not offer the new version or changed another plugin');
}
$GLOBALS['release_status'] = 503;
if (sosc_refresh_plugin_update() || sosc_cached_update_meta() !== null) {
    throw new RuntimeException('Failed manual check was reported as successful');
}
$checked_without_offer = $GLOBALS['filters']['site_transient_update_plugins']((object) [
    'checked' => [SOSC_PLUGIN_BASENAME => SOSC_VERSION], 'response' => [], 'no_update' => [],
]);
if (($checked_without_offer->no_update[SOSC_PLUGIN_BASENAME]->new_version ?? null) !== SOSC_VERSION
    || !empty($checked_without_offer->response[SOSC_PLUGIN_BASENAME])) {
    throw new RuntimeException('The native toggle should remain available without a package during a GitHub outage');
}

$GLOBALS['release_status'] = 200;
$GLOBALS['test_package_body'] = 'verified test package';
$previous_release = $GLOBALS['release_response'];
$previous_release['tag_name'] = 'v3.8.6';
$previous_release['assets'][0]['browser_download_url'] = $url;
$previous_release['assets'][0]['digest'] = 'sha256:' . hash('sha256', $GLOBALS['test_package_body']);
$tag_endpoint = 'https://api.github.com/repos/KeigoNagakura/shonan-online-short-code/releases/tags/v3.8.6';
$GLOBALS['tag_responses'][$tag_endpoint] = $previous_release;
if (!sosc_refresh_plugin_update() || sosc_cached_update_meta()['version'] !== '3.8.7') {
    throw new RuntimeException('Could not simulate a new release after selecting an earlier offer');
}
$verified = sosc_verify_update_package(false, $url);
if (!is_string($verified) || !is_file($verified)) {
    throw new RuntimeException('Selected release could not be verified after a newer release appeared');
}
wp_delete_file($verified);
$GLOBALS['tag_responses'][$tag_endpoint]['assets'][0]['digest'] = 'sha256:' . str_repeat('0', 64);
$rejected = sosc_verify_update_package(false, $url);
if (!is_wp_error($rejected) || $rejected->code !== 'sosc_update_hash_mismatch') {
    throw new RuntimeException('Selected release with a mismatched digest was not rejected');
}
$downloads = $GLOBALS['package_downloads'];
$GLOBALS['release_status'] = 503;
$unavailable = sosc_verify_update_package(false, $url);
if (!is_wp_error($unavailable) || $unavailable->code !== 'sosc_update_metadata_unavailable') {
    throw new RuntimeException('Selected package was accepted without available release metadata');
}
$GLOBALS['release_status'] = 200;
$GLOBALS['tag_responses'][$tag_endpoint] = $GLOBALS['release_response'];
$wrong_release = sosc_verify_update_package(false, $url);
if (!is_wp_error($wrong_release) || $wrong_release->code !== 'sosc_update_package_mismatch') {
    throw new RuntimeException('Metadata for a different release was accepted');
}
if ($GLOBALS['package_downloads'] !== $downloads || sosc_cached_update_meta()['version'] !== '3.8.7') {
    throw new RuntimeException('Failed verification downloaded a package or changed the latest metadata cache');
}
$pre_download_error = new WP_Error('previous_hook', 'Already rejected');
$gets = $GLOBALS['release_gets'];
if (sosc_verify_update_package($pre_download_error, $url) !== $pre_download_error
    || sosc_verify_update_package(false, 'https://downloads.wordpress.org/plugin/another-plugin.zip') !== false
    || $GLOBALS['release_gets'] !== $gets) {
    throw new RuntimeException('Verification interfered with a previous rejection or another plugin');
}
if (!empty($argv[1])) {
    $live = json_decode(file_get_contents($argv[1]), true);
    $live_meta = sosc_release_to_update_meta($live);
    if (!$live_meta || $live_meta['version'] !== substr((string) ($live['tag_name'] ?? ''), 1)) {
        throw new RuntimeException('Actual GitHub release response was rejected');
    }
}
echo "GitHub release update contract: OK\n";
