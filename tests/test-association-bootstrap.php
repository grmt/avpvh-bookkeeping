<?php
/** Association bootstrap: with avpvh-members present, all association components load and register cleanly. */
define('ABSPATH', __DIR__ . '/');
// WordPress stand-ins avbk_role_email() needs, when this test has none of its own.
if (!function_exists('sanitize_email')) { function sanitize_email($v) { return trim((string) $v); } }
if (!function_exists('is_email')) { function is_email($v) { return filter_var($v, FILTER_VALIDATE_EMAIL) !== false; } }
if (!function_exists('wp_parse_url')) { function wp_parse_url($url) { return parse_url($url); } }
if (!function_exists('home_url')) { function home_url($path = '') { return 'https://example.test' . $path; } }
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
$GLOBALS['hooks'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['shortcodes'] = [];
$GLOBALS['options'] = [
    'avbk_company_schema' => '8',
    'avbk_db_version'     => '999',
];

function plugin_dir_path(string $path): string { return dirname($path) . '/'; }
function plugin_dir_url(string $path): string { return 'https://example.test/wp-content/plugins/avpvh-bookkeeping/'; }
function register_activation_hook(string $file, callable $handler): void { $GLOBALS['activate'] = $handler; }
function register_deactivation_hook(string $file, callable $handler): void { $GLOBALS['deactivate'] = $handler; }
function add_action(string $hook, callable $handler, ...$args): void { $GLOBALS['hooks'][$hook][] = $handler; }
function add_filter(string $hook, callable $handler, ...$args): void { $GLOBALS['filters'][$hook][] = $handler; }
function add_shortcode(string $tag, callable $handler): void { $GLOBALS['shortcodes'][$tag] = $handler; }
function get_option(string $name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function update_option(string $name, $value, $autoload = null): bool { $GLOBALS['options'][$name] = $value; return true; }
function wp_next_scheduled(string $hook) { return time() + 3600; }
function wp_schedule_event(int $ts, string $rec, string $hook): bool { return true; }
function wp_clear_scheduled_hook(string $hook): void {}
function checked($checked, $current = true, $display = true): string {
    $res = (string) $checked === (string) $current ? 'checked="checked"' : '';
    if ($display) echo $res;
    return $res;
}
function esc_attr($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_textarea($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function sanitize_email($email): string { return filter_var(trim((string) $email), FILTER_SANITIZE_EMAIL) ?: ''; }
function sanitize_text_field($v): string { return trim((string) $v); }
function sanitize_textarea_field($v): string { return trim((string) $v); }
function wp_unslash($v) { return $v; }
function check_admin_referer($action): bool { return true; }
function current_user_can($cap): bool { return true; }
function admin_url($path = ''): string { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url): string { return $url . '?' . http_build_query($args); }
function wp_safe_redirect($url): void { throw new RuntimeException('redirect:' . $url); }

final class AVPVH_DB {}
final class AVPVH_Roles {}

$wpdb = new class {
    public string $prefix = 'wp_';
    public function get_var($sql) { return 1; }
    public function query($sql) { return 1; }
    public function prepare($sql, ...$args) { return $sql; }
};

require dirname(__DIR__) . '/avpvh-bookkeeping.php';

if (avbk_dependencies_missing()) {
    echo "FAIL: association dependencies should be detected\n";
    exit(1);
}

foreach ($GLOBALS['hooks']['plugins_loaded'] as $handler) {
    $handler();
}

if (!class_exists('AVBK_Receipt_Share_Target') || !class_exists('AVBK_Receipt_Inbox')) {
    echo "FAIL: receipt share target and inbox classes not loaded\n";
    exit(1);
}
if (!isset($GLOBALS['shortcodes']['avpvh_bk_reimbursement']) || !isset($GLOBALS['hooks']['template_redirect'])) {
    echo "FAIL: declaration shortcode or share target hooks not registered\n";
    exit(1);
}

try {
    AVBK_Receipt_Inbox::ingest_from_cli([]);
    echo "FAIL: ingest_from_cli must reject non-WP_CLI calls\n";
    exit(1);
} catch (AVBK_Import_Exception $e) {
    // Expected outside WP-CLI.
}

// Settings input escapes evil values on render and sanitizes on save.
require_once dirname(__DIR__) . '/admin/rates.php';
$GLOBALS['options']['avbk_receipt_inbox_email'] = 'evil"><script>alert(1)</script>@example.test';
ob_start();
avbk_render_rates_settings_table();
$settings_html = ob_get_clean();
if (!str_contains($settings_html, 'name="receipt_inbox_email"') || str_contains($settings_html, '<script>alert(1)</script>')) {
    echo "FAIL: receipt_inbox_email input did not escape evil value\n";
    exit(1);
}

$_POST = [
    'receipt_inbox_email' => '"><script>alert(1)</script>',
];
try {
    (new AVBK_Admin())->handle_save_settings();
} catch (RuntimeException $e) {
    if (!str_starts_with($e->getMessage(), 'redirect:')) {
        throw $e;
    }
}
if (str_contains((string) get_option('avbk_receipt_inbox_email'), '<') || str_contains((string) get_option('avbk_receipt_inbox_email'), '"')) {
    echo "FAIL: handle_save_settings did not sanitize evil receipt_inbox_email\n";
    exit(1);
}

echo "PASS: association bootstrap loads and registers all components\n";
