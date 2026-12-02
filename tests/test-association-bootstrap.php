<?php
/** Association bootstrap: with avpvh-members present, all association components load and register cleanly. */
define('ABSPATH', __DIR__ . '/');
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

echo "PASS: association bootstrap loads and registers all components\n";
