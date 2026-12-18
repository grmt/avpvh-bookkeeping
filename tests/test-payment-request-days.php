<?php
/**
 * Test suite for AVBK_DB::get_payment_request_days() and the day filter of
 * the mail log: Eerdere rondes lists the days payment requests went out,
 * each linking to that day's mails. No real names (AGENTS.md).
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

function get_option(string $key, $default = false) { return $default; }

class Mock_Payment_Request_Days_WPDB {
    public string $prefix = 'wp_';
    /** @var string[] */
    public array $queries = [];

    public function prepare(string $query, ...$args): string {
        $args = array_map(fn($a) => is_int($a) ? (string) $a : "'" . $a . "'", $args);
        return vsprintf(str_replace(['%s', '%d', '%%'], ['%s', '%s', '%%'], $query), $args);
    }

    public function esc_like(string $text): string { return $text; }

    public function get_results(string $query): array {
        $this->queries[] = $query;
        return [(object) ['day' => '2026-12-11', 'sent' => '12', 'failed' => '1']];
    }

    public function get_var(string $query) {
        $this->queries[] = $query;
        return '3';
    }
}

require_once AVBK_PLUGIN_DIR . 'includes/class-db.php';

function assert_test(bool $cond, string $msg): void {
    if (!$cond) {
        echo "FAIL: $msg\n";
        exit(1);
    }
    echo "PASS: $msg\n";
}

global $wpdb;
$wpdb = new Mock_Payment_Request_Days_WPDB();

$days = AVBK_DB::get_payment_request_days(5);
$q = $wpdb->queries[0];
assert_test(str_contains($q, "kind = 'payment_request'"), 'only payment requests');
assert_test(str_contains($q, 'GROUP BY DATE(sent_at)') && str_contains($q, 'ORDER BY day DESC'), 'per day, newest first');
assert_test(str_contains($q, 'LIMIT 5'), 'the limit is bound');
assert_test($days[0]->day === '2026-12-11', 'returns the rows');

$wpdb->queries = [];
AVBK_DB::count_mail_log(['kind' => 'payment_request', 'day' => '2026-12-11']);
assert_test(str_contains($wpdb->queries[0], "DATE(sent_at) = '2026-12-11'"), 'the day filter narrows the mail log');

$wpdb->queries = [];
AVBK_DB::count_mail_log(['day' => '11-12-2026']);
assert_test(!str_contains($wpdb->queries[0], 'DATE(sent_at)'), 'a malformed day is ignored');
