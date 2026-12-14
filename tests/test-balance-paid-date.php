<?php
/**
 * The payment date under the status on the member page
 * (AVBK_Balance_Shortcode::paid_on_label()), and the column names the
 * phone layout uses. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');

function wp_date($format, $ts) { return gmdate($format, $ts); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function avpvh_format_name($member) { return (string) $member->first_name; }

require_once dirname(__DIR__) . '/includes/interface-component.php';
require_once dirname(__DIR__) . '/includes/class-balance-shortcode.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failed = $failed || !$ok;
}

$item = static fn(float $paid, float $remaining, ?string $date) => (object) ['paid' => $paid, 'remaining' => $remaining, 'paid_date' => $date];

check(AVBK_Balance_Shortcode::paid_on_label($item(25.0, 0.0, '2026-12-12 00:00:00')) === 'betaald op 12-12-2026', 'Fully paid: the date of the payment');
check(AVBK_Balance_Shortcode::paid_on_label($item(10.0, 15.0, '2026-11-03')) === 'deels betaald, laatst op 03-11-2026', 'Partly paid: the date of the latest payment');
check(AVBK_Balance_Shortcode::paid_on_label($item(0.0, 25.0, null)) === '', 'Nothing paid: no date');
check(AVBK_Balance_Shortcode::paid_on_label($item(0.0, 0.0, '2026-12-12')) === '', 'Allocations that net to zero: no date');
check(AVBK_Balance_Shortcode::paid_on_label((object) ['remaining' => 5.0]) === '', 'An item without payment fields (the credit row): no date');

check(AVBK_Balance_Shortcode::status_cell_html('Betaald', $item(25.0, 0.0, '2026-12-12')) === '<span class="avbk-status-badge">Betaald</span><br><small class="avbk-paid-date">betaald op 12-12-2026</small>', 'Status cell: badge with the date below');
check(AVBK_Balance_Shortcode::status_cell_html('Open', $item(0.0, 25.0, null)) === '<span class="avbk-status-badge">Open</span>', 'Status cell: only the badge when nothing is paid');

// "Tegoed terugbetaald" lines: every cell names its column, and the line is
// marked so the phone layout shows the refunded amount as its amount.
$rows = new ReflectionMethod(AVBK_Balance_Shortcode::class, 'render_credit_refund_rows');
ob_start();
$rows->invoke(null, ['1-7' => (object) ['member_id' => 7, 'transaction_date' => '2026-11-20', 'amount' => 12.5]], true, true, [7 => (object) ['first_name' => 'Anna']], (object) ['first_name' => 'Bram']);
$html = ob_get_clean();
check(str_contains($html, '<tr class="avbk-status-paid avbk-refund-row">'), 'Refund line is marked as such');
check(str_contains($html, '<td data-col="betaald" class="avbk-cell-nowrap">&minus;&euro; 12,50</td>'), 'Refunded amount sits in the betaald column');
check(str_contains($html, '<td data-col="lid" class="avbk-cell-wrap-words">Anna</td>') && str_contains($html, 'Tegoed terugbetaald (20-11-2026)'), 'Refund line names the member and the date');
check(substr_count($html, '<td data-col=') === 9, 'Every cell names its column');

exit($failed ? 1 : 0);
