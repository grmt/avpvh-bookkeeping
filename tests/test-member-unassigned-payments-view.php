<?php
/**
 * The "Ontvangen, nog niet toegekend" section of the member page: payments
 * from known accounts still in Te controleren, each linking to its row
 * there. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function esc_url($url) { return (string) $url; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url = '') { return $url . '?' . http_build_query($args); }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }

final class AVBK_DB {
    public static array $ibans = [];
    public static array $asked = [];
    public static array $payments = [];
    public static function get_known_ibans_for_member(int $id): array { return self::$ibans; }
    public static function get_unassigned_incoming_from_ibans(array $ibans): array { self::$asked = $ibans; return self::$payments; }
}

require AVBK_PLUGIN_DIR . 'admin/members-balance.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
function render(int $member_id): string {
    ob_start();
    avbk_render_member_unassigned_payments($member_id);
    return (string) ob_get_clean();
}

check(render(5) === '', 'Nothing waiting: no section');

AVBK_DB::$ibans = [(object) ['iban' => 'NL00TEST0000000001'], (object) ['iban' => 'NL00TEST0000000002']];
AVBK_DB::$payments = [
    (object) ['id' => 322, 'transaction_date' => '2026-12-15', 'amount' => '80.00', 'counterparty_name' => 'P Jansen', 'description' => 'kamp Anna', 'status' => 'suggested', 'suggested_type' => 'Kamp,Drank'],
    (object) ['id' => 320, 'transaction_date' => '2026-12-14', 'amount' => '50.00', 'counterparty_name' => 'P Jansen', 'description' => '', 'status' => 'unmatched', 'suggested_type' => ''],
];
$html = render(5);
check(AVBK_DB::$asked === ['NL00TEST0000000001', 'NL00TEST0000000002'], 'Asks for the known accounts of the member and housemates');
check(str_contains($html, '<h3>Ontvangen, nog niet toegekend</h3>') && str_contains($html, 'Ze tellen pas mee in de rekening hierboven'), 'A heading, and that they are not in the balance yet');
check(str_contains($html, '<td>15-12-2026</td>') && str_contains($html, '&euro; 80,00') && str_contains($html, '<td>P Jansen</td>') && str_contains($html, '<td>kamp Anna</td>'), 'Date, amount, payer and description');
check(str_contains($html, '<td>Kamp, Drank</td>'), 'The suggestion, readable');
check(str_contains($html, '<td>—</td>'), 'No suggestion: a dash');
check(str_contains($html, 'page=avbk-review&show_all_years=1#tx-322">Toekennen in Te controleren</a>'), 'Links to its row in Te controleren, whatever its year');
check(str_contains($html, '<th>&euro; 130,00</th>'), 'A total for more than one');

AVBK_DB::$payments = [AVBK_DB::$payments[0]];
check(!str_contains(render(5), 'Totaal'), 'No total for one payment');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
