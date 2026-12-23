<?php
/**
 * The profile page (Financiële zaken) says which payments were received
 * but not processed yet, with only date and amount, so a member does not
 * pay twice. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }

require dirname(__DIR__) . '/includes/class-balance-shortcode.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
function notice(array $payments, bool $own): string {
    ob_start();
    AVBK_Balance_Shortcode::render_received_unassigned($payments, $own);
    return (string) ob_get_clean();
}
$tx = static fn(string $date, string $amount) => (object) ['transaction_date' => $date, 'amount' => $amount, 'description' => 'NL00TEST0000000001 kamp', 'suggested_type' => 'Kamp'];

check(notice([], true) === '', 'Nothing received: no notice');

$one = notice([$tx('2026-12-15', '80.00')], true);
check(str_contains($one, 'We hebben € 80,00 (15-12-2026) van je ontvangen. Die betaling is nog niet verwerkt'), 'One payment, to the member');
check(str_contains($one, 'Je hoeft niet opnieuw te betalen.'), 'and no need to pay again');
check(!str_contains($one, 'NL00TEST') && !str_contains($one, 'Kamp'), 'No bank description, no suggestion');

$two = notice([$tx('2026-12-15', '80.00'), $tx('2026-12-14', '50.00')], true);
check(str_contains($two, '€ 80,00 (15-12-2026) en € 50,00 (14-12-2026)') && str_contains($two, 'Die betalingen zijn'), 'Two payments, joined with "en"');
$three = notice([$tx('2026-12-15', '80.00'), $tx('2026-12-14', '50.00'), $tx('2026-12-01', '7.00')], true);
check(str_contains($three, '€ 80,00 (15-12-2026), € 50,00 (14-12-2026) en € 7,00 (01-12-2026)'), 'Three, with commas');

$other = notice([$tx('2026-12-15', '80.00')], false);
check(str_contains($other, 'Er is € 80,00 (15-12-2026) ontvangen.') && !str_contains($other, 'opnieuw te betalen'), 'Someone else\'s page: neutral wording');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
