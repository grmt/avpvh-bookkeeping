<?php
/**
 * Te controleren card: amount and payer first, the bank text in its own
 * box, help text, labels for the phone layout, a notice when the chosen
 * post is already paid, and the other handling folded away. Fictional
 * data only.
 */
define('ABSPATH', __DIR__ . '/');
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');

function add_action(...$args): void {}
function get_option($name, $default = false) { return $default; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg($args, $url) { return $url . '?' . http_build_query($args); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_url($v) { return (string) $v; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . $action . '">'; }
function submit_button($text, ...$args) { echo '<button type="submit">' . $text . '</button>'; }
function selected($a, $b) { echo (string) $a === (string) $b ? ' selected="selected"' : ''; }
function wp_list_pluck($list, $field) { return array_map(static fn($i) => $i->$field ?? null, $list); }
function avpvh_format_name($m, $style = '') { return $m->name; }

final class AVPVH_DB {
    public static function get_extended_household(int $id): array { return []; }
}
final class AVBK_Matcher {
    public static function strip_name_field(string $d): string { return $d; }
    public static function format_description_html(string $d): string { return esc_html($d); }
    public static function extract_beneficiary_text(string $d): string { return $d; }
}
final class AVBK_Import {
    public static function get_exact_reference_review(string $d): array { return ['ids' => [], 'rows' => [], 'remaining' => 0.0, 'warnings' => []]; }
}
final class AVBK_Duplicate_Candidates {
    public static function relatives(array $ids, callable $household_of): array { return $ids; }
    public static function preferred(array $candidates, array $involved, array $family, int $id, float $amount): array { return []; }
}
final class AVBK_DB {
    public static ?array $draft = null;
    public static string $fragments = '';
    public static float $share = 0.0;
    public static function get_transaction_draft(int $id): ?array { return self::$draft; }
    public static function get_payable_fee_items_for_member(int $id): array { return []; }
    public static function member_edit_url(int $id): string { return 'https://example.test/edit/' . $id; }
    public static function get_member_fee_detail_for_activity(int $member_id, int $activity_id): array {
        return ['share' => self::$share, 'found' => true, 'fragments_html' => self::$fragments, 'estimated_text' => '', 'estimated_warning' => false];
    }
    public static function get_member_ids_by_iban(string $iban): array { return []; }
    public static function get_outgoing_return_candidates(object $tx): array { return []; }
}

require AVBK_PLUGIN_DIR . 'admin/review-queue.php';

$failures = 0;
function check(bool $ok, string $label): void {
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL') . ": $label\n";
    $failures += $ok ? 0 : 1;
}
function card(object $tx): string {
    $context = [
        'confirm_failed_tx_id' => 0, 'confirm_errors' => [],
        'all_members' => [(object) ['id' => 4, 'name' => 'Jansen, Anna']],
        'recent_activities' => [(object) ['id' => 9, 'name' => 'Zomerkamp', 'year' => 2026]],
        'other_activity_type_names' => ['Drank'],
        'duplicate_candidates' => [], 'duplicate_involved' => [],
    ];
    ob_start();
    avbk_render_review_card($tx, $context);
    return (string) ob_get_clean();
}

$tx = (object) ['id' => 322, 'transaction_date' => '2026-12-15', 'amount' => '80.00', 'counterparty_name' => 'P Jansen', 'counterparty_iban' => 'NL00TEST0000000001',
    'description' => 'Kamp 2026', 'suggested_member_ids' => '4', 'suggested_type' => 'Kamp', 'import_batch_id' => 28, 'import_filename' => 'export.csv', 'source_row' => 6];

// A post that is already paid by another transaction.
AVBK_DB::$draft = [['member_id' => 4, 'activity' => 'a9', 'amount' => 0.0, 'description' => '']];
AVBK_DB::$fragments = '<strong>al betaald</strong> via <a href="#">transactie #321</a>';
$html = card($tx);
check(strpos($html, 'avbk-review-amount">&euro; 80,00') < strpos($html, 'avbk-review-payer">P Jansen') && str_contains($html, 'avbk-review-date">Tue 15 Dec 2026'), 'Amount, payer and date lead the card');
check(str_contains($html, 'avbk-review-source">') && str_contains($html, 'Import #28 · export.csv') && str_contains($html, ' · regel 6'), 'The import source on its own line');
check(str_contains($html, 'Omschrijving bij de bank</span>') && str_contains($html, 'Kamp 2026'), 'The bank text in its own box');
check(str_contains($html, 'Waar hoort deze betaling bij?') && str_contains($html, 'samen moeten de regels de hele betaling dekken'), 'What to fill in');
check(str_contains($html, 'data-label="Persoon"') && str_contains($html, 'data-label="Activiteit / bestelling"') && str_contains($html, 'data-label="Bedrag"'), 'Labels for the phone layout');
check(substr_count($html, 'data-label="Persoon"') === 2, 'on the row and on its template');
check(str_contains($html, 'Deze post is al betaald') && str_contains($html, '<em>Dubbele betaling</em>'), 'An already paid post points to Dubbele betaling');
check(str_contains($html, '<details class="avbk-review-other" open>'), 'and opens the other handling');
check(strpos($html, 'Bevestigen</button>') < strpos($html, 'Opslaan als concept</button>'), 'Bevestigen first, then the concept');
check(str_contains($html, 'Verdeeld: <span class="avbk-review-total-sum">'), 'The total reads Verdeeld');
$amount_at = strpos($html, 'name="amount[]"');
$balance_link_at = strpos($html, 'avbk-detail-member-balance-link', $amount_at);
check($balance_link_at !== false && $balance_link_at < strpos($html, 'avbk-detail-fragments', $amount_at), '"bedrag bewerken" sits right behind the amount');
check(strpos($html, 'avbk-detail-member-balance-link') > strpos($html, 'data-label="Bedrag"'), 'and not next to the member');
check(str_contains($html, 'page=avbk-members&member_id=4" target="_blank" class="avbk-detail-member-balance-link">bedrag bewerken</a>'), 'linking to the member\'s balance');

// A post with something still open.
AVBK_DB::$draft = [['member_id' => 4, 'activity' => 'a9', 'amount' => 80.0, 'description' => '']];
AVBK_DB::$fragments = 'tariefcategorie: Overige deelnemers';
AVBK_DB::$share = 80.0;
$html = card($tx);
check(!str_contains($html, 'Deze post is al betaald'), 'Something open: no notice');
check(str_contains($html, '<details class="avbk-review-other">') && str_contains($html, 'Hoort niet bij een bijdrage, dubbel betaald of al teruggestort?'), 'and the other handling folded');
check(str_contains($html, 'Negeren (geen bijdrage)') && str_contains($html, 'Markeer als dubbele betaling'), 'with its forms inside');

// No payer name, no import.
$tx->counterparty_name = '';
$tx->import_batch_id = 0;
$tx->source_row = 0;
$html = card($tx);
check(str_contains($html, 'avbk-review-payer">Onbekende betaler') && !str_contains($html, 'avbk-review-source'), 'No name: says so; no import: no source line');

// The notice for a payment with an exact reference.
$exact = static function (float $received, float $open, array $warnings = [], ?array $draft = null): string {
    ob_start();
    avbk_render_review_exact_notice(['ids' => [7], 'remaining' => $open, 'warnings' => $warnings], (object) ['amount' => $received], $draft);
    return (string) ob_get_clean();
};
ob_start();
avbk_render_review_exact_notice(['ids' => [], 'remaining' => 0.0, 'warnings' => []], (object) ['amount' => 5.0], null);
check(ob_get_clean() === '', 'No reference: no notice');
$less = $exact(42.0, 62.0);
check(str_contains($less, 'Betaald met het kenmerk van een betaalverzoek.') && str_contains($less, 'precies de posten uit dat verzoek.'), 'Says what was recognised');
check(str_contains($less, 'Er kwam € 42,00 binnen, maar op deze posten staat € 62,00 open: € 20,00 te weinig.'), 'Too little: how much');
check(str_contains($less, 'Verlaag het bedrag bij de post die nog niet (helemaal) betaald is'), 'and what to do');
$more = $exact(70.0, 62.0);
check(str_contains($more, 'Er kwam € 70,00 binnen, € 8,00 meer dan er op deze posten openstaat (€ 62,00).') && str_contains($more, 'als schenking markeren'), 'Too much: how much, and what to do');
$fits = $exact(62.0, 62.0, ['Post #7 is al volledig betaald.'], []);
check(str_contains($fits, 'Het bedrag klopt precies met wat er op deze posten openstaat (€ 62,00).'), 'Fits: says so');
check(str_contains($fits, '<li>Post #7 is al volledig betaald.</li>') && str_contains($fits, 'zoals je ze als concept hebt opgeslagen'), 'with warnings as a list, and the concept');

// The source line on its own.
check(avbk_review_source_line((object) ['import_batch_id' => 0, 'source_row' => 9]) === 'regel 9', 'Source: only a line');
check(avbk_review_source_line((object) ['import_batch_id' => 3, 'import_filename' => '', 'source_row' => 0]) === 'Import #3', 'Source: only an import');

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
