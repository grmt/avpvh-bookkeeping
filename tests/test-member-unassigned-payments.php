<?php
/**
 * The member page lists payments from a known account of the member or a
 * housemate that are still in Te controleren, so they show before they are
 * assigned. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

function get_option($name, $default = false) { return $default; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url = '') { return $url . '?' . http_build_query($args); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }

final class AVPVH_DB {
    public static function get_manageable_members(int $id): array { return []; }
    public static function get_relationships(int $id): array { return []; }
    public static function has_same_address(int $a, int $b): bool { return false; }
    public static function is_parent_of(int $a, int $b): bool { return false; }
}
function current_time($format) { return '2026-12-23'; }

class Mock_Unassigned_WPDB {
    public string $prefix = 'wp_';
    public array $queries = [];
    public function prepare(string $query, ...$args): string {
        $args = is_array($args[0] ?? null) ? $args[0] : $args;
        return vsprintf($query, array_map(static fn($a) => is_int($a) ? $a : "'" . $a . "'", $args));
    }
    public function get_results(string $query): array {
        $this->queries[] = $query;
        if (str_contains($query, 'avb_known_ibans')) {
            return [(object) ['iban' => 'NL00TEST0000000009', 'account_name' => 'P Jansen', 'created_at' => '2026-01-01', 'holder_ids' => '5']];
        }
        return [(object) ['id' => 7]];
    }
}

require AVBK_PLUGIN_DIR . 'includes/class-db.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}

// The query.
global $wpdb;
$wpdb = new Mock_Unassigned_WPDB();
check(AVBK_DB::get_unassigned_incoming_from_ibans([]) === [] && $wpdb->queries === [], 'No accounts: no query');
$rows = AVBK_DB::get_unassigned_incoming_from_ibans(['NL00TEST0000000001', 'NL00TEST0000000002', 'NL00TEST0000000001', '']);
$q = $wpdb->queries[0];
check($rows[0]->id === 7, 'Returns the rows');
check(str_contains($q, "counterparty_iban IN ('NL00TEST0000000001','NL00TEST0000000002')"), 'Each account once, empty ones dropped');
check(str_contains($q, "direction = 'in'") && str_contains($q, "status IN ('unmatched', 'suggested')"), 'Only incoming payments still in Te controleren');
check(str_contains($q, 'ORDER BY transaction_date DESC'), 'Newest first');

// Per member: their known accounts, then the payments from those.
$wpdb->queries = [];
AVBK_DB::get_unassigned_incoming_for_member(5);
check(str_contains($wpdb->queries[0], 'avb_known_ibans') && str_contains($wpdb->queries[0], 'member_id IN (5)'), 'Looks up the known accounts of the member');
check(str_contains($wpdb->queries[1], "counterparty_iban IN ('NL00TEST0000000009')"), 'then the payments from those accounts');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
