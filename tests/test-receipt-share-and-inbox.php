<?php
/** Tests for AVBK_Reimbursements::add_file_to_draft, AVBK_Receipt_Share_Target, and AVBK_Receipt_Inbox. Fictional data only. */
$avbk_test_root = sys_get_temp_dir() . '/avbk-share-inbox-wp-' . getmypid();
mkdir($avbk_test_root . '/wp-admin/includes', 0700, true);
file_put_contents($avbk_test_root . '/wp-admin/includes/file.php', <<<'PHP'
<?php
function wp_tempnam($prefix = '') {
    if (!empty($GLOBALS['tempnam_fail'])) {
        return false;
    }
    $ext = pathinfo($prefix, PATHINFO_EXTENSION);
    $path = sys_get_temp_dir() . '/avbk-tmp-' . getmypid() . '-' . (++$GLOBALS['next_id']) . ($ext ? '.' . $ext : '.tmp');
    touch($path);
    return $path;
}
PHP);
define('ABSPATH', $avbk_test_root . '/');
// WordPress stand-ins avbk_role_email() needs, when this test has none of its own.
if (!function_exists('sanitize_email')) { function sanitize_email($v) { return trim((string) $v); } }
if (!function_exists('is_email')) { function is_email($v) { return filter_var($v, FILTER_VALIDATE_EMAIL) !== false; } }
if (!function_exists('wp_parse_url')) { function wp_parse_url($url) { return parse_url($url); } }
define('AVBK_PLUGIN_DIR', dirname(__DIR__) . '/');
define('AVBK_PLUGIN_URL', 'https://example.test/wp-content/plugins/avpvh-bookkeeping/');
define('AVBK_RECEIPTS_DIR', sys_get_temp_dir() . '/avbk-share-inbox-test-' . getmypid());
define('WP_CLI', true);

$GLOBALS['options'] = [];
$GLOBALS['query_vars'] = [];
$GLOBALS['site_icon_192'] = 'http://example.test/icon-512.png';
$GLOBALS['site_icon_512'] = 'http://example.test/icon-512.png';
$GLOBALS['blog_name'] = 'AV Testvereniging';
$GLOBALS['home_url'] = 'https://example.test';
$GLOBALS['headers'] = [];
$GLOBALS['status_code'] = null;
$GLOBALS['redirect'] = null;
$GLOBALS['mails'] = [];
$GLOBALS['mail_log'] = [];
$GLOBALS['drafts'] = [];
$GLOBALS['receipts'] = [];
$GLOBALS['next_id'] = 200;
$GLOBALS['duplicate_hashes'] = [];
$GLOBALS['ocr_text'] = "Bakkerij Voorbeeld\n04.08 2026\nTotaal 14,50";
$GLOBALS['members_by_email'] = [
    'anna@example.test' => (object) ['id' => 12, 'first_name' => 'Anna', 'last_name' => 'Voorbeeld', 'email' => 'anna@example.test'],
];
$GLOBALS['logged_in'] = true;
$GLOBALS['current_user'] = 12;

function is_user_logged_in() { return $GLOBALS['logged_in']; }
function get_current_user_id() { return $GLOBALS['current_user']; }
function avpvh_get_member_by_wp_user($uid) { return $uid === 12 ? $GLOBALS['members_by_email']['anna@example.test'] : null; }
function get_option($name, $default = false) { return array_key_exists($name, $GLOBALS['options']) ? $GLOBALS['options'][$name] : $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['options'][$name] = $value; return true; }
function get_bloginfo($show = '') { return $show === 'name' ? $GLOBALS['blog_name'] : ''; }
function home_url($path = '') { return rtrim($GLOBALS['home_url'], '/') . $path; }
function admin_url($path = '') { return rtrim($GLOBALS['home_url'], '/') . '/wp-admin/' . $path; }
function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
function trailingslashit($string) { return rtrim($string, '/\\') . '/'; }
function add_query_arg($arg1, $arg2 = null, $arg3 = null) {
    if (is_array($arg1)) {
        return $arg2 . '?' . http_build_query($arg1);
    }
    return $arg3 . '?' . http_build_query([$arg1 => $arg2]);
}
function get_site_icon_url($size = 512) { return $size === 192 ? $GLOBALS['site_icon_192'] : $GLOBALS['site_icon_512']; }
function get_query_var($var, $default = '') { return $GLOBALS['query_vars'][$var] ?? $default; }
function status_header($code) { $GLOBALS['status_code'] = $code; }
function wp_safe_redirect($url) { $GLOBALS['redirect'] = $url; }
function wp_json_encode($data) { return json_encode($data); }
function esc_url($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function esc_textarea($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
function wp_nonce_field($action) { echo '<input type="hidden" name="_wpnonce" value="' . esc_attr($action) . '">'; }
function wp_create_nonce($action) { return 'nonce-' . $action; }
function selected($a, $b) { if ((string) $a === (string) $b) echo 'selected="selected"'; }
function wp_date($format, $timestamp = null) { return date($format, $timestamp ?? time()); }
function sanitize_email($email) { return filter_var(trim((string) $email), FILTER_SANITIZE_EMAIL) ?: ''; }
function sanitize_file_name($name) { return basename(str_replace('\\', '/', (string) $name)); }
function sanitize_text_field($v) { return trim((string) $v); }
function wp_get_image_mime($file) { $info = @getimagesize($file); return $info['mime'] ?? false; }
function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
function wp_generate_password($len = 12) { return 'stored' . (++$GLOBALS['next_id']); }
$GLOBALS['tempnam_fail'] = false;
function wp_delete_file($file) { if (file_exists($file)) unlink($file); }
function wp_mail($to, $subject, $body, $headers = []) { $GLOBALS['mails'][] = compact('to', 'subject', 'body'); return true; }
$GLOBALS['actions'] = [];
$GLOBALS['filters'] = [];
$GLOBALS['enqueued_scripts'] = [];
$GLOBALS['move_should_fail'] = false;

function add_action($hook, $cb, $prio = 10) { $GLOBALS['actions'][] = $hook; }
function remove_action($hook, $cb) {}
function add_filter($hook, $cb, $prio = 10) { $GLOBALS['filters'][] = $hook; }
function add_shortcode($tag, $cb) {}
function wp_enqueue_script(...$args) { $GLOBALS['enqueued_scripts'][] = $args; }
function avbk_asset_version($p) { return '1'; }

$GLOBALS['wp_filesystem'] = new class {
    public function put_contents(string $path, string $contents): bool { return file_put_contents($path, $contents) !== false; }
    public function move(string $src, string $dst): bool { return $GLOBALS['move_should_fail'] ? false : rename($src, $dst); }
    public function delete(string $path): bool { return file_exists($path) ? unlink($path) : false; }
};

final class AVPVH_DB {
    public static function get_activities(): array { return []; }
}

final class AVBK_OCR {
    public static function engines(): array { return ['google' => 'Google']; }
    public static function extract_text(string $path, int $timeout = 30, ?string $engine = null): ?string { return $GLOBALS['ocr_text']; }
    public static function guess_total(string $text): ?float { return preg_match('/(\d+),(\d{2})/', $text, $m) ? (float) ($m[1] . '.' . $m[2]) : null; }
    public static function guess_date(string $text): ?string { return str_contains($text, '04.08 2026') ? '2026-08-04' : null; }
    public static function guess_store(string $text): ?string { return strtok($text, "\n") ?: null; }
    public static function candidates(string $text): array { return ['amounts' => [14.5], 'dates' => ['2026-08-04'], 'stores' => ['Bakkerij Voorbeeld']]; }
}

final class AVBK_DB {
    public static function find_member_by_email(string $email): ?object {
        return $GLOBALS['members_by_email'][strtolower(trim($email))] ?? null;
    }
    public static function get_known_ibans_for_member(int $member_id): array {
        return [(object) ['iban' => 'NL00TEST0000000012', 'account_name' => 'A. Voorbeeld']];
    }
    public static function get_draft_reimbursement(int $member_id): ?object {
        foreach ($GLOBALS['drafts'] as $d) {
            if ((int) $d->member_id === $member_id && $d->status === 'draft') return $d;
        }
        return null;
    }
    public static function get_or_create_draft_reimbursement(int $member_id, string $default_iban = ''): int {
        $existing = self::get_draft_reimbursement($member_id);
        if ($existing) return (int) $existing->id;
        $id = ++$GLOBALS['next_id'];
        $GLOBALS['drafts'][$id] = (object) [
            'id' => $id, 'member_id' => $member_id, 'activity_id' => null, 'description' => '',
            'member_note' => '', 'amount' => 0.0, 'iban' => $default_iban, 'status' => 'draft',
            'created_at' => '2026-12-02 10:00:00',
        ];
        return $id;
    }
    public static function add_reimbursement_receipt(int $reimbursement_id, array $data): int {
        $id = ++$GLOBALS['next_id'];
        $GLOBALS['receipts'][$id] = (object) (['id' => $id, 'reimbursement_id' => $reimbursement_id] + $data);
        $GLOBALS['duplicate_hashes'][] = $data['receipt_hash'];
        return $id;
    }
    public static function get_reimbursement_receipts(int $reimbursement_id): array {
        return array_values(array_filter($GLOBALS['receipts'], fn($r) => (int) $r->reimbursement_id === $reimbursement_id));
    }
    public static function get_reimbursements_for_member(int $member_id): array { return []; }
    public static function get_unseen_reimbursement_decisions(int $member_id): array { return $GLOBALS['unseen_decisions'] ?? []; }
    public static function mark_reimbursement_decisions_seen(int $member_id): void {}
    public static function find_duplicate_receipt(int $member_id, string $receipt_hash, ?string $ocr_date, ?string $ocr_store): ?object {
        return in_array($receipt_hash, $GLOBALS['duplicate_hashes'], true) ? (object) ['id' => 1] : null;
    }
    public static function log_mail(array $row): void {
        $GLOBALS['mail_log'][] = $row;
    }
}

require_once AVBK_PLUGIN_DIR . 'includes/interface-component.php';
require_once AVBK_PLUGIN_DIR . 'includes/functions-mail.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-reimbursements.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-receipt-share-target.php';
require_once AVBK_PLUGIN_DIR . 'includes/class-receipt-inbox.php';

function assert_true(bool $cond, string $msg): void {
    if (!$cond) {
        echo "FAIL: $msg\n";
        exit(1);
    }
}

function make_png_bytes(): string {
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
}

// 1. AVBK_Reimbursements::add_file_to_draft()
$png_file = sys_get_temp_dir() . '/avbk-valid-' . getmypid() . '.png';
file_put_contents($png_file, make_png_bytes());
$res = AVBK_Reimbursements::add_file_to_draft(12, $png_file, 'bonnetje.png');
assert_true($res === 'added', 'valid PNG is added to draft');
assert_true(!file_exists($png_file), 'added file is moved into receipts dir');
$draft = AVBK_DB::get_draft_reimbursement(12);
assert_true($draft !== null && $draft->iban === 'NL00TEST0000000012', 'draft created with known IBAN');
$recs = AVBK_DB::get_reimbursement_receipts((int) $draft->id);
assert_true(count($recs) === 1 && $recs[0]->amount === 14.5 && $recs[0]->store === 'Bakkerij Voorbeeld', 'OCR fields saved on draft receipt');

// Duplicate stays on disk for caller
$dup_file = sys_get_temp_dir() . '/avbk-dup-' . getmypid() . '.png';
file_put_contents($dup_file, make_png_bytes());
$res_dup = AVBK_Reimbursements::add_file_to_draft(12, $dup_file, 'bonnetje.png');
assert_true($res_dup === 'duplicate', 'identical file detected as duplicate');
assert_true(file_exists($dup_file), 'duplicate file stays on disk for caller');
unlink($dup_file);

// Invalid file rejected and stays on disk
$bad_file = sys_get_temp_dir() . '/avbk-bad-' . getmypid() . '.jpg';
file_put_contents($bad_file, '<html>not a photo</html>');
$res_bad = AVBK_Reimbursements::add_file_to_draft(12, $bad_file, 'nep.jpg');
assert_true($res_bad === 'invalid', 'non-image rejected as invalid');
assert_true(file_exists($bad_file), 'invalid file stays on disk for caller');
unlink($bad_file);

// Move failure returns invalid without adding a DB row
$GLOBALS['move_should_fail'] = true;
$move_fail_pdf = sys_get_temp_dir() . '/avbk-movefail-' . getmypid() . '.pdf';
file_put_contents($move_fail_pdf, '%PDF-1.4 move-fail-unique');
$count_before = count($GLOBALS['receipts']);
assert_true(AVBK_Reimbursements::add_file_to_draft(12, $move_fail_pdf, 'bon.pdf') === 'invalid', 'move failure returns invalid');
assert_true(count($GLOBALS['receipts']) === $count_before, 'move failure creates no DB row');
$GLOBALS['move_should_fail'] = false;
unlink($move_fail_pdf);

// 2. AVBK_Receipt_Share_Target manifest & endpoints
$manifest = AVBK_Receipt_Share_Target::manifest_data();
assert_true($manifest['name'] === 'AV Testvereniging', 'manifest uses site name');
assert_true($manifest['start_url'] === '/leden/beheer/declareren/', 'manifest start_url points to declaration page');
assert_true($manifest['share_target']['action'] === '/leden/beheer/declareren/?avbk_share_target=1', 'share_target action points to declaration page');
assert_true($manifest['share_target']['method'] === 'POST', 'share_target uses POST');
assert_true(in_array('image/jpeg', $manifest['share_target']['params']['files'][0]['accept'], true), 'share_target accepts JPEG');
assert_true(in_array('application/pdf', $manifest['share_target']['params']['files'][0]['accept'], true), 'share_target accepts PDF');
assert_true(count($manifest['icons']) === 1 && $manifest['icons'][0]['src'] === 'https://example.test/icon-512.png' && $manifest['icons'][0]['sizes'] === '512x512', 'identical site icons deduplicated and upgraded to https');

$GLOBALS['site_icon_192'] = 'https://example.test/icon-192.png';
$manifest2 = AVBK_Receipt_Share_Target::manifest_data();
assert_true(count($manifest2['icons']) === 2 && $manifest2['icons'][0]['sizes'] === '192x192' && $manifest2['icons'][1]['sizes'] === '512x512', 'distinct 192 and 512 site icons both included');

$GLOBALS['site_icon_512'] = '';
$GLOBALS['site_icon_192'] = 'https://example.test/icon-192.webp';
$manifest3 = AVBK_Receipt_Share_Target::manifest_data();
assert_true(count($manifest3['icons']) === 1 && $manifest3['icons'][0]['type'] === 'image/webp' && $manifest3['icons'][0]['sizes'] === '192x192', 'only-192 webp site icon supported');

$GLOBALS['site_icon_192'] = '';
assert_true(AVBK_Receipt_Share_Target::manifest_data()['icons'] === [], 'missing site icon produces empty icons array');

$target = new class extends AVBK_Receipt_Share_Target {
    public bool $terminated = false;
    protected function send_header(string $header): void {
        $GLOBALS['headers'][] = $header;
        if (!headers_sent()) {
            parent::send_header($header);
        }
    }
    protected function terminate(): void { $this->terminated = true; }
};

$target->register();
assert_true(in_array('query_vars', $GLOBALS['filters'], true) && in_array('template_redirect', $GLOBALS['actions'], true), 'register() hooks query_vars and template_redirect');
$qvars = $target->register_query_vars(['existing']);
assert_true(count($qvars) === 4 && in_array(AVBK_Receipt_Share_Target::MANIFEST_QUERY_VAR, $qvars, true), 'register_query_vars() appends all three query vars');

// Anonymous visitors do not get the manifest link or service worker script
$GLOBALS['logged_in'] = false;
$GLOBALS['enqueued_scripts'] = [];
ob_start();
$target->render_manifest_link();
assert_true(ob_get_clean() === '', 'anonymous visitor gets no manifest link');
$target->enqueue_assets();
assert_true($GLOBALS['enqueued_scripts'] === [], 'anonymous visitor does not register service worker');

$GLOBALS['logged_in'] = true;
$target->enqueue_assets();
assert_true(count($GLOBALS['enqueued_scripts']) === 1 && $GLOBALS['enqueued_scripts'][0][0] === 'avbk-receipt-share-register', 'enqueue_assets() enqueues register script for logged-in members');

ob_start();
$target->render_manifest_link();
$link_html = ob_get_clean();
assert_true(str_contains($link_html, 'rel="manifest"') && str_contains($link_html, 'avbk_receipt_manifest=1') && str_contains($link_html, 'avbk_receipt_sw=1') && str_contains($link_html, 'data-avbk-share-page="https://example.test/leden/beheer/declareren/"'), 'manifest link emits manifest, sw and share page URLs');

$GLOBALS['query_vars'] = [];
$target->handle_endpoints();
assert_true(!$target->terminated, 'handle_endpoints() does nothing for ordinary requests');

$GLOBALS['query_vars'] = ['avbk_receipt_manifest' => '1'];
$GLOBALS['headers'] = [];
ob_start();
$target->handle_endpoints();
$manifest_body = ob_get_clean();
assert_true($target->terminated && in_array('Content-Type: application/manifest+json; charset=utf-8', $GLOBALS['headers'], true) && in_array('X-Content-Type-Options: nosniff', $GLOBALS['headers'], true), 'manifest endpoint sets content type and nosniff');
assert_true(json_decode($manifest_body, true)['display'] === 'standalone', 'manifest endpoint outputs valid JSON');

$target->terminated = false;
$GLOBALS['query_vars'] = ['avbk_receipt_sw' => '1'];
$GLOBALS['headers'] = [];
ob_start();
$target->handle_endpoints();
$sw_body = ob_get_clean();
assert_true($target->terminated && in_array('Service-Worker-Allowed: /', $GLOBALS['headers'], true) && in_array('X-Content-Type-Options: nosniff', $GLOBALS['headers'], true), 'SW endpoint sends Service-Worker-Allowed and nosniff');
assert_true(str_contains($sw_body, 'avbk-shared-receipts-v1'), 'SW endpoint serves receipt-share-sw.js');

$target->terminated = false;
$GLOBALS['query_vars'] = ['avbk_share_target' => '1'];
$GLOBALS['redirect'] = null;
$target->handle_endpoints();
assert_true($target->terminated && $GLOBALS['redirect'] === 'https://example.test/leden/beheer/declareren/', 'share_target fallback redirects safely');

// 3. AVBK_Receipt_Inbox
// Empty & unknown senders get no reply (no backscatter)
$empty_sender = AVBK_Receipt_Inbox::ingest_email('', [['filename' => 'bon.pdf', 'data' => '%PDF-1.4 test']]);
assert_true($empty_sender['status'] === 'unknown_sender' && count($GLOBALS['mails']) === 0, 'empty sender rejected silently');
$unknown = AVBK_Receipt_Inbox::ingest_email('stranger@example.test', [['filename' => 'bon.pdf', 'data' => '%PDF-1.4 test']]);
assert_true($unknown['status'] === 'unknown_sender' && count($GLOBALS['mails']) === 0, 'unknown sender gets no reply');

// Known member with valid PDF + duplicate PNG + invalid TXT + malformed base64 + non-array item
$cli_res = AVBK_Receipt_Inbox::ingest_from_cli([
    'sender'      => 'anna@example.test',
    'attachments' => [
        'not-an-array',
        ['filename' => 'factuur.pdf', 'encoded' => base64_encode('%PDF-1.4 receipt content')],
        ['filename' => 'bonnetje.png', 'encoded' => base64_encode(make_png_bytes())],
        ['filename' => 'readme.txt', 'encoded' => base64_encode('plain text')],
        ['filename' => 'corrupt.jpg', 'encoded' => '!!!not-base64!!!'],
    ],
]);
assert_true($cli_res['status'] === 'processed' && $cli_res['added'] === 1 && $cli_res['duplicate'] === 1 && $cli_res['invalid'] === 2, 'mixed attachments tallied accurately');
assert_true(count($GLOBALS['mails']) === 1, 'member receives one combined confirmation email');
assert_true($GLOBALS['mail_log'][0]['kind'] === 'receipt_inbox', 'confirmation email logged with receipt_inbox kind');
assert_true(str_contains($GLOBALS['mails'][0]['body'], 'Hallo Anna,') && str_contains($GLOBALS['mails'][0]['body'], '1 bonnetje in je concept-declaratie') && str_contains($GLOBALS['mails'][0]['body'], 'overgeslagen') && str_contains($GLOBALS['mails'][0]['body'], '2 bijlagen konden niet worden verwerkt'), 'confirmation email mentions added, duplicate and invalid');

// Plural reply wording and nameless greeting
[$sub_plural, $body_plural] = AVBK_Receipt_Inbox::format_member_reply((object) ['first_name' => ''], ['added' => 2, 'duplicate' => 2, 'invalid' => 1, 'oversized' => 1]);
assert_true($sub_plural === 'Bonnetjes ontvangen als concept' && str_contains($body_plural, "Hallo,\n") && str_contains($body_plural, '2 bonnetjes') && str_contains($body_plural, '2 bijlagen zijn overgeslagen') && str_contains($body_plural, '1 bijlage was te groot') && str_contains($body_plural, '1 bijlage kon niet'), 'plural added reply formats cleanly');

[$sub_dup_pl, $body_dup_pl] = AVBK_Receipt_Inbox::format_member_reply((object) ['first_name' => 'Bram'], ['added' => 0, 'duplicate' => 2, 'invalid' => 2, 'oversized' => 2]);
assert_true($sub_dup_pl === 'Bonnetje al eerder ontvangen' && str_contains($body_dup_pl, 'De 2 bonnetjes') && str_contains($body_dup_pl, '2 andere bijlagen waren te groot') && str_contains($body_dup_pl, '2 andere bijlagen'), 'plural duplicate + oversized + invalid reply formats cleanly');

[$sub_dup_one_inv, $body_dup_one_inv] = AVBK_Receipt_Inbox::format_member_reply((object) ['first_name' => 'Bram'], ['added' => 0, 'duplicate' => 1, 'invalid' => 1, 'oversized' => 0]);
assert_true(str_contains($body_dup_one_inv, '1 andere bijlage kon niet'), 'singular duplicate + invalid reply formats cleanly');

// Oversized-only mail reports size limit instead of "no attachment"
$GLOBALS['mails'] = [];
$over_only = AVBK_Receipt_Inbox::ingest_from_cli(['sender' => 'anna@example.test', 'attachments' => [], 'oversized' => 1]);
assert_true($over_only['status'] === 'processed' && $over_only['oversized'] === 1 && str_contains($GLOBALS['mails'][0]['subject'], 'te groot'), 'oversized-only email gets size-limit reply');

// Mixed oversized + invalid reply
[$sub_mix_rej, $body_mix_rej] = AVBK_Receipt_Inbox::format_member_reply((object) ['first_name' => 'Bram'], ['added' => 0, 'duplicate' => 0, 'invalid' => 1, 'oversized' => 1]);
assert_true($sub_mix_rej === 'Bijlage niet verwerkt als bonnetje' && str_contains($body_mix_rej, '1 bijlage was te groot') && str_contains($body_mix_rej, '1 bijlage kon niet'), 'mixed oversized and invalid rejected reply formats cleanly');

// Direct oversized buffer in ingest_email counted as oversized
$GLOBALS['mails'] = [];
$big_res = AVBK_Receipt_Inbox::ingest_email('anna@example.test', [['filename' => 'huge.pdf', 'data' => str_repeat('x', AVBK_Reimbursements::MAX_BYTES + 1)]]);
assert_true($big_res['oversized'] === 1 && $big_res['added'] === 0, 'buffer exceeding MAX_BYTES is counted as oversized');

// Status persistence
AVBK_Receipt_Inbox::save_status(['last_check' => '2026-12-02T11:00:00+01:00', 'messages_processed' => 3, 'receipts_added' => 2, 'issues' => ['test issue']]);
$saved_status = get_option(AVBK_Receipt_Inbox::STATUS_OPTION);
assert_true($saved_status['messages_processed'] === 3 && $saved_status['receipts_added'] === 2 && $saved_status['issues'] === ['test issue'], 'save_status persists sanitized run summary');

// wp_tempnam failure counts as invalid
$GLOBALS['tempnam_fail'] = true;
$GLOBALS['mails'] = [];
$tmp_fail = AVBK_Receipt_Inbox::ingest_email('anna@example.test', [['filename' => 'bon.pdf', 'data' => '%PDF-1.4 x']]);
$GLOBALS['tempnam_fail'] = false;
assert_true($tmp_fail['invalid'] === 1, 'tempnam failure treated as invalid');

// Member decision notice uses page_url()
$GLOBALS['unseen_decisions'] = [(object) ['status' => 'paid', 'amount' => 14.5, 'description' => 'Bakkerij']];
ob_start();
AVBK_Reimbursements::render_member_notices($GLOBALS['members_by_email']['anna@example.test'], $GLOBALS['members_by_email']['anna@example.test'], 'https://example.test/profiel/');
$notice_html = ob_get_clean();
assert_true(str_contains($notice_html, '/leden/beheer/declareren/'), 'member notice links to declaration page');

// Known member with no attachments
$GLOBALS['mails'] = [];
$empty_res = AVBK_Receipt_Inbox::ingest_email('anna@example.test', []);
assert_true($empty_res['status'] === 'no_attachments' && count($GLOBALS['mails']) === 1 && str_contains($GLOBALS['mails'][0]['subject'], 'Geen bonnetje'), 'no-attachments mail gets helpful reply');

// Known member with only duplicate
$GLOBALS['mails'] = [];
$dup_only = AVBK_Receipt_Inbox::ingest_email('anna@example.test', [['filename' => 'bonnetje.png', 'data' => make_png_bytes()]]);
assert_true($dup_only['duplicate'] === 1 && count($GLOBALS['mails']) === 1 && str_contains($GLOBALS['mails'][0]['subject'], 'al eerder'), 'duplicate-only mail gets duplicate notice');

// Known member with only invalid
$GLOBALS['mails'] = [];
$inv_only = AVBK_Receipt_Inbox::ingest_email('anna@example.test', [['filename' => 'notes.txt', 'data' => 'hello']]);
assert_true($inv_only['invalid'] === 1 && count($GLOBALS['mails']) === 1 && str_contains($GLOBALS['mails'][0]['subject'], 'niet verwerkt'), 'invalid-only mail gets invalid notice');

// Declaration form tip visibility depends on option
$reimb = new AVBK_Reimbursements();
$allowed_ajax = $reimb->allow_frontend_ajax_actions(['existing']);
assert_true(in_array('avbk_draft_add_receipt', $allowed_ajax, true) && in_array('existing', $allowed_ajax, true), 'member draft receipt AJAX actions allowed on 1FA sessions');
$allowed_post = $reimb->allow_frontend_admin_post_actions(['existing']);
assert_true(in_array('avbk_submit_reimbursement', $allowed_post, true) && !in_array('avbk_mark_reimbursement_paid', $allowed_post, true), 'member declaration admin-post actions allowed on 1FA while payout stays 2FA-only');
$GLOBALS['options'][AVBK_Receipt_Inbox::ADDRESS_OPTION] = '';
assert_true(!str_contains($reimb->render(), 'avbk-reimbursement-tip'), 'tip hidden when inbox email is not configured');
$GLOBALS['options'][AVBK_Receipt_Inbox::ADDRESS_OPTION] = 'declaraties@example.test';
$rendered = $reimb->render();
assert_true(str_contains($rendered, 'avbk-reimbursement-tip') && str_contains($rendered, 'declaraties@example.test'), 'tip shown when inbox email is configured');

// Clean up temp receipts dir and fake ABSPATH
foreach (glob(AVBK_RECEIPTS_DIR . '/*') ?: [] as $f) {
    @unlink($f);
}
@unlink(AVBK_RECEIPTS_DIR . '/.htaccess');
@rmdir(AVBK_RECEIPTS_DIR);
@unlink($avbk_test_root . '/wp-admin/includes/file.php');
@rmdir($avbk_test_root . '/wp-admin/includes');
@rmdir($avbk_test_root . '/wp-admin');
@rmdir($avbk_test_root);

echo "OK\n";
