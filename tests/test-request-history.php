<?php
/**
 * Test suite for AVBK_DB::get_request_history(): the first payment request
 * counts as a reminder too, so Herinneringen shows "1×" and not "nog niet"
 * for a member who got one payment request. No real names (AGENTS.md).
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

function get_option(string $key, $default = false) { return $default; }

class Mock_Request_History_WPDB {
    public string $prefix = 'wp_';
    /** @var string[] */
    public array $queries = [];

    public function get_results(string $query): array {
        $this->queries[] = $query;
        if (str_contains($query, 'COUNT(*)')) {
            // Only rows the query asks for: a payment request alone (member 1)
            // counts only when payment_request is in the kinds.
            $rows = [(object) ['member_id' => '2', 'n' => '1', 'last_sent' => '2026-11-01 10:00:00']];
            if (str_contains($query, "'payment_request'")) {
                $rows[] = (object) ['member_id' => '1', 'n' => '1', 'last_sent' => '2026-12-10 21:32:44'];
            }
            return $rows;
        }
        return [
            (object) ['member_id' => '1', 'last_sent' => '2026-12-10 21:32:44'],
            (object) ['member_id' => '2', 'last_sent' => '2026-11-01 10:00:00'],
            (object) ['member_id' => '3', 'last_sent' => '2026-09-01 12:00:00'],
        ];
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
$wpdb = new Mock_Request_History_WPDB();
$history = AVBK_DB::get_request_history();
foreach ($history as &$entry) {
    ksort($entry);
}
unset($entry);

assert_test(str_contains($wpdb->queries[0], "kind IN ('payment_request', 'reminder')"), 'the count takes payment requests and reminders');
assert_test($history[1] === ['last_reminder' => '2026-12-10 21:32:44', 'last_request' => '2026-12-10 21:32:44', 'reminders' => 1], 'one payment request counts as 1×, with its date');
assert_test($history[2]['reminders'] === 1 && $history[2]['last_reminder'] === '2026-11-01 10:00:00', 'a reminder round still counts');
assert_test($history[3] === ['last_reminder' => null, 'last_request' => '2026-09-01 12:00:00', 'reminders' => 0], 'an old per-activity request alone: asked, but not counted');
