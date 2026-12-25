<?php
defined('ABSPATH') || exit; // @codeCoverageIgnore -- never reached in tests, which define ABSPATH.
require_once __DIR__ . '/class-reminder-rules.php';

/**
 * Where a mail to a member goes, and the line it opens with when it goes
 * to a partner or parent instead.
 */
final class AVBK_Mail_Recipient {

    /**
     * Where a mail to $member goes. With avpvh-members 1.0.199+ that is the
     * address the member chose for club mail, else their primary address
     * unless it is marked wrong, else a partner's or parent's; with
     * 1.0.171+ their own address or else a partner's or parent's; without
     * avpvh-members their own address. Null when nobody can be reached.
     *
     * @return ?array{email: string, via: string, member_id: int, name: string}
     */
    public static function for_member(?object $member): ?array {
        if (!$member) {
            return null;
        }
        $member_id = (int) ($member->id ?? 0);
        if (function_exists('avpvh_mbrs_mail_address')) {
            return self::normalize_recipient(avpvh_mbrs_mail_address($member_id, 'club'), $member_id);
        }
        if (function_exists('avpvh_member_mail_recipient')) {
            return self::normalize_recipient(avpvh_member_mail_recipient($member_id), $member_id);
        }
        return AVBK_Reminder_Rules::has_mail_address($member)
            ? ['email' => (string) $member->email, 'via' => 'self', 'member_id' => $member_id, 'name' => '']
            : null;
    }

    /** @return ?array{email: string, via: string, member_id: int, name: string} */
    private static function normalize_recipient(mixed $recipient, int $member_id): ?array {
        if (!is_array($recipient) || !AVBK_Reminder_Rules::has_mail_address((object) ['email' => $recipient['email'] ?? ''])) {
            return null;
        }
        return [
            'email'     => (string) $recipient['email'],
            'via'       => in_array($recipient['via'] ?? '', ['partner', 'ouder'], true) ? (string) $recipient['via'] : 'self',
            'member_id' => (int) ($recipient['member_id'] ?? $member_id),
            'name'      => (string) ($recipient['name'] ?? ''),
        ];
    }

    /**
     * $member as a single mail to them goes out: a copy with ->email set to
     * the address for_member() finds and ->mail_forward_note saying whom
     * the mail is for when it goes to a partner or parent (empty when it
     * goes to the member). Null when nobody can be reached.
     */
    public static function addressed_member(?object $member): ?object {
        $recipient = self::for_member($member);
        if (!$recipient) {
            return null;
        }
        $addressed = clone $member;
        $addressed->email = $recipient['email'];
        $addressed->mail_forward_note = self::forward_note($member, $recipient);
        return $addressed;
    }

    /** "Deze mail is voor Fien Jansen. We sturen hem naar jou als ouder, …"; empty for the member's own address. */
    public static function forward_note(object $member, array $recipient): string {
        if (($recipient['via'] ?? 'self') === 'self') {
            return '';
        }
        $first_name = trim((string) ($member->first_name ?? ''));
        $name = function_exists('avpvh_format_name')
            ? (string) avpvh_format_name($member)
            : trim($first_name . ' ' . (string) ($member->last_name ?? ''));
        $as = $recipient['via'] === 'ouder' ? 'als ouder' : 'als partner';
        return "Deze mail is voor {$name}. We sturen hem naar jou {$as}, omdat we van {$first_name} geen bruikbaar e-mailadres hebben.";
    }

    /** $body with the forward note in front (plain text) or after <body> (HTML); unchanged when there is no note. */
    public static function with_forward_note(object $member, string $body): string {
        $note = (string) ($member->mail_forward_note ?? '');
        if ($note === '') {
            return $body;
        }
        if (!preg_match('/<body[^>]*>/i', $body, $match, PREG_OFFSET_CAPTURE)) {
            return $note . "\n\n" . $body;
        }
        $at = $match[0][1] + strlen($match[0][0]);
        return substr($body, 0, $at) . '<p><em>' . esc_html($note) . '</em></p>' . substr($body, $at);
    }
}
