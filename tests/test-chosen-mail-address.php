<?php
/**
 * AVBK_Reminder_Rules::mail_recipient() and addressed_member(): which
 * address a mail to a member goes to, with and without avpvh-members'
 * address functions, and the line a mail to a partner or parent opens
 * with. Fictional data only.
 */
define('ABSPATH', __DIR__ . '/');
function is_email($email) { return filter_var($email, FILTER_VALIDATE_EMAIL) !== false; }
function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
final class AVPVH_DB {
    public static function get_member(int $id): ?object { return $GLOBALS['members'][$id] ?? null; }
}

require_once dirname(__DIR__) . '/includes/class-reminder-rules.php';

$failed = false;
function check(bool $ok, string $label): void {
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failed = $failed || !$ok;
}

$anna = (object) ['id' => 7, 'first_name' => 'Anna', 'last_name' => 'Jansen', 'email' => 'anna@example.org'];
$GLOBALS['members'] = [7 => $anna];

// Without avpvh-members: the member's own address, unless it is a placeholder.
check(AVBK_Reminder_Rules::mail_recipient($anna) === ['email' => 'anna@example.org', 'via' => 'self', 'member_id' => 7, 'name' => ''], 'without avpvh-members: the own address');
check(AVBK_Reminder_Rules::mail_recipient((object) ['id' => 8, 'email' => 'lid8@avpvh.local']) === null, 'a placeholder address reaches nobody');
check(AVBK_Reminder_Rules::mail_recipient(null) === null && AVBK_Mail_Recipient::addressed_member(null) === null, 'no member, nobody');
$addressed = AVBK_Mail_Recipient::addressed_member($anna);
check($addressed !== $anna && $addressed->email === 'anna@example.org' && $addressed->mail_forward_note === '', 'the addressed copy: own address, no forward note');
check(AVBK_Mail_Recipient::with_forward_note($addressed, 'Dag Anna') === 'Dag Anna', 'without a forward note the body stays as it is');

// avpvh-members 1.0.171+: its recipient, a partner's or parent's when the member has none.
if (true) {
    function avpvh_member_mail_recipient(int $member_id): ?array {
        return ['email' => 'oud@example.org', 'via' => 'partner', 'member_id' => 9, 'name' => 'Bram Visser'];
    }
}
check(AVBK_Reminder_Rules::mail_recipient($anna)['email'] === 'oud@example.org', 'with avpvh-members 1.0.171: its recipient');

// avpvh-members 1.0.199+: the address chosen for club mail wins.
if (true) {
    function avpvh_mbrs_mail_address(int $member_id, string $purpose = 'club'): ?array {
        $GLOBALS['purposes'][] = $purpose;
        return $GLOBALS['chosen'];
    }
}
$GLOBALS['chosen'] = ['email' => 'anna.werk@example.org', 'via' => 'self', 'member_id' => 7, 'name' => 'Anna Jansen'];
check(AVBK_Reminder_Rules::mail_recipient($anna) === ['email' => 'anna.werk@example.org', 'via' => 'self', 'member_id' => 7, 'name' => 'Anna Jansen'], 'with avpvh-members 1.0.199: the chosen address, before the older function');
check($GLOBALS['purposes'] === ['club'], 'asked for club mail');
$GLOBALS['chosen'] = null;
check(AVBK_Reminder_Rules::mail_recipient($anna) === null, 'nobody reachable: null, no fall back to the primary address');
$GLOBALS['chosen'] = ['email' => 'geen-adres', 'via' => 'self', 'member_id' => 7, 'name' => ''];
check(AVBK_Reminder_Rules::mail_recipient($anna) === null, 'an invalid address reaches nobody');
$GLOBALS['chosen'] = ['email' => 'x@example.org', 'via' => 'iets anders'];
check(AVBK_Reminder_Rules::mail_recipient($anna) === ['email' => 'x@example.org', 'via' => 'self', 'member_id' => 7, 'name' => ''], 'an unknown via counts as the member\'s own; a missing owner is the member');

// Via a parent: the copy is addressed to the parent and says whom it is for.
$GLOBALS['chosen'] = ['email' => 'piet@example.org', 'via' => 'ouder', 'member_id' => 9, 'name' => 'Piet Jansen'];
$addressed = AVBK_Mail_Recipient::addressed_member($anna);
$note = 'Deze mail is voor Anna Jansen. We sturen hem naar jou als ouder, omdat we van Anna geen bruikbaar e-mailadres hebben.';
check($addressed->email === 'piet@example.org' && $addressed->mail_forward_note === $note && $anna->email === 'anna@example.org', 'via a parent: the copy goes to the parent, the member is untouched');
check(AVBK_Mail_Recipient::with_forward_note($addressed, "Dag Anna,") === $note . "\n\nDag Anna,", 'plain text: the note comes first');
check(AVBK_Mail_Recipient::with_forward_note($addressed, '<!doctype html><html><body style="x"><p>Dag Anna,</p></body></html>') === '<!doctype html><html><body style="x"><p><em>' . $note . '</em></p><p>Dag Anna,</p></body></html>', 'HTML: the note right after <body>');
check(str_contains(AVBK_Mail_Recipient::forward_note($anna, ['via' => 'partner']), 'als partner'), 'via a partner says so');

echo $failed ? "FAIL\n" : "All chosen mail address checks passed\n";
