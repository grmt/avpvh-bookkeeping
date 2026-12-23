<?php
/** Exercise the real company handler with the existing synthetic company fixtures. */
require __DIR__ . '/test-companies.php';
function check_admin_referer($action): void {}
function is_user_logged_in(): bool { return get_current_user_id() > 0; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($value): string { return trim(strip_tags((string) $value)); }
function sanitize_key($value): string { return strtolower(preg_replace('/[^a-z0-9_-]/i', '', $value)); }
function esc_url_raw($url): string { return $url; }
function wp_validate_redirect($url, $fallback): string { return $url ?: $fallback; }
function set_transient($key, $value, $ttl = 0): bool { $GLOBALS['security_notices'][$key] = $value; return true; }
function wp_safe_redirect($url): void { throw new RuntimeException('redirect'); }
$GLOBALS['test_user'] = 12; // Read-only accountant in company 1.
$_POST = ['operation' => 'export', 'company_id' => 1, 'book_year' => 2026, 'quarter' => 3];
try { (new AVBK_Company_Admin())->handle(); }
catch (RuntimeException $e) { if ($e->getMessage() !== 'redirect') throw $e; }
$notice = $GLOBALS['security_notices']['avbk_company_notice_12'] ?? [];
company_check(($notice['error'] ?? false) && ($notice['message'] ?? '') === 'Geen toegang tot deze administratie.', 'Accountant workbook upload is rejected before reading or saving a report');
company_check(AVBK_Companies::can(1, 'export'), 'Accountant retains access to existing workbook downloads');

$GLOBALS['test_user'] = 11; // Bookkeeper in company 1: records a wage-tax payment reference.
$_POST = ['operation' => 'payroll_tax_reference', 'company_id' => 1, 'book_year' => 2026, 'quarter' => 3, 'document_id' => $tax_nov_id, 'payment_reference' => '1111 2222 3333 4445'];
try { (new AVBK_Company_Admin())->handle(); }
catch (RuntimeException $e) { if ($e->getMessage() !== 'redirect') throw $e; }
$notice = $GLOBALS['security_notices']['avbk_company_notice_11'] ?? [];
company_check(!($notice['error'] ?? true) && ($notice['message'] ?? '') === 'Betalingskenmerk opgeslagen.', 'the payroll page records a wage-tax payment reference');
company_check(AVBK_Company_Documents::document(1, $tax_nov_id)->payment_reference === '1111222233334445', 'the recorded reference replaces the earlier one');
$GLOBALS['test_user'] = 12;

require_once AVBK_PLUGIN_DIR . 'admin/companies.php';
function disabled($disabled): void { if ($disabled) echo 'disabled'; }
foreach ([12 => false, 11 => true] as $user => $can_upload) {
    $GLOBALS['test_user'] = $user;
    ob_start();
    avbk_render_company_export(1, $wpdb->companies[1], 2026, 3, static function () {}, [(object) ['id' => 1]]);
    $html = ob_get_clean();
    company_check(str_contains($html, 'name="workbook"') === $can_upload, 'Workbook upload control matches the assigned role');
}
$GLOBALS['test_user'] = 12;
company_reject(fn() => AVBK_Company_Report::save(['company_id' => 1, 'year' => 2026, 'quarter' => 3]), 'Accountant cannot save a report directly through the storage service');
company_check(AVBK_Company_Admin::import_message(['added' => 3, 'duplicates' => 1, 'outside_period' => 2, 'payroll_linked' => 2]) === '3 transacties toegevoegd; 1 al aanwezig. 2 transacties buiten het gekozen kwartaal overgeslagen. 2 loonheffingsbetalingen op betalingskenmerk aan hun belastingopgave gekoppeld. Werk nu het kwartaalwerkblad bij en controleer de BTW per factuur.', 'the import notice counts skipped rows and linked wage-tax payments');
company_check(AVBK_Company_Admin::import_message(['added' => 0, 'duplicates' => 4, 'outside_period' => 0, 'payroll_linked' => 0]) === '0 transacties toegevoegd; 4 al aanwezig. Werk nu het kwartaalwerkblad bij en controleer de BTW per factuur.', 'the import notice leaves out what did not happen');
