<?php
/** avbk_role_email(): role addresses from avpvh-members, the filter, the old settings, then the site's own domain. Fictional data only. */
define('ABSPATH', __DIR__ . '/');

$GLOBALS['options'] = [];
$GLOBALS['filter'] = null;
$GLOBALS['home'] = 'https://www.example.org';

function get_option($name, $default = false) { return $GLOBALS['options'][$name] ?? $default; }
function home_url($path = '') { return $GLOBALS['home'] . $path; }
function wp_parse_url($url) { return parse_url($url); }
function sanitize_email($email) { return filter_var(trim((string) $email), FILTER_SANITIZE_EMAIL) ?: ''; }
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function apply_filters($hook, $value, ...$args) {
    return $hook === 'avpvh_role_email' && $GLOBALS['filter'] ? ($GLOBALS['filter'])($value, ...$args) : $value;
}

require_once __DIR__ . '/../includes/functions-mail.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failed = true;
    }
}

// Nothing configured: every role ends at info@ on the site's domain, without "www.".
check(avbk_role_email('info') === 'info@example.org', 'info defaults to info@<site domain>');
check(avbk_role_email('penningmeester') === 'info@example.org', 'penningmeester falls back to info');
check(avbk_role_email('declaraties') === 'info@example.org', 'declaraties falls back to penningmeester, then info');
check(avbk_role_email('declaraties', false) === '', 'without fallback, a role with no address of its own is empty');

$GLOBALS['home'] = 'https://leden.example.net/vereniging';
check(avbk_role_email('info') === 'info@leden.example.net', 'the default follows the host of home_url()');
$GLOBALS['home'] = 'https://www.example.org';

// The old bookkeeping settings still count until avpvh-members has the role.
$GLOBALS['options']['avbk_penningmeester_email'] = 'kas@example.org';
check(avbk_role_email('penningmeester') === 'kas@example.org', 'the treasurer setting is used');
check(avbk_role_email('declaraties') === 'kas@example.org', 'declaraties falls back to the treasurer setting');
$GLOBALS['options']['avbk_receipt_inbox_email'] = 'bonnen@example.org';
check(avbk_role_email('declaraties', false) === 'bonnen@example.org', 'the receipt inbox setting is the declaraties address');
$GLOBALS['options']['avbk_penningmeester_email'] = 'not an address';
check(avbk_role_email('penningmeester') === 'info@example.org', 'an invalid setting falls back');

// The filter wins over the old settings.
$GLOBALS['filter'] = static fn($value, $role) => ['info' => 'contact@example.org', 'penningmeester' => 'penningmeester@example.org'][$role] ?? $value;
check(avbk_role_email('info') === 'contact@example.org', 'the avpvh_role_email filter supplies info');
check(avbk_role_email('penningmeester') === 'penningmeester@example.org', 'the filter wins over the treasurer setting');
check(avbk_role_email('declaraties') === 'bonnen@example.org', 'a role the filter leaves empty uses its setting');
unset($GLOBALS['options']['avbk_receipt_inbox_email']);
check(avbk_role_email('declaraties') === 'penningmeester@example.org', 'declaraties falls back to the filtered treasurer');

// avpvh-members' role catalogue wins over everything (declared here, not hoisted to the top).
if (!class_exists('AVPVH_Roles')) {
    final class AVPVH_Roles {
        public static array $fallbacks = [];
        public static function role_email(string $slug, bool $fallback = true): string {
            self::$fallbacks[] = $fallback;
            return $slug === 'declaraties' ? 'declaraties@example.org' : '';
        }
    }
}
check(avbk_role_email('declaraties', false) === 'declaraties@example.org', 'avpvh-members supplies the role address');
check(avbk_role_email('penningmeester') === 'penningmeester@example.org', 'a role avpvh-members leaves empty goes to the filter');

check(AVPVH_Roles::$fallbacks !== [] && !in_array(true, AVPVH_Roles::$fallbacks, true), 'avpvh-members is asked for the address of the role itself, without its fallback');

echo $failed ? "FAIL\n" : "All role e-mail checks passed\n";
