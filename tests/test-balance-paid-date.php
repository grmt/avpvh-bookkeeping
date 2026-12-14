<?php
/**
 * The payment date under the status on the member page
 * (AVBK_Balance_Shortcode::paid_on_label()). Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');

function wp_date($format, $ts) { return gmdate($format, $ts); }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }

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

exit($failed ? 1 : 0);
