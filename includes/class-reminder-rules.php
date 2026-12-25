<?php
defined('ABSPATH') || exit;

/**
 * Who the Herinneringen page lists and ticks, and the text and subject of a
 * reminder. Apart from candidates() and the request/option readers, these
 * are pure functions of their arguments; AVBK_Reminders does the sending.
 */
class AVBK_Reminder_Rules {

    public const DEFAULT_INTRO = "Volgens onze administratie staat er nog een betaling open. Zou je die willen betalen?\n\nHeb je al betaald, of klopt er iets niet? Laat het ons weten via je ledenpagina.";

    /** Default filters: everyone with something open who was not reminded in the last two weeks. */
    public const DEFAULT_FILTERS = ['min_amount' => 0.01, 'older_than_days' => 0, 'not_reminded_days' => 14];

    /**
     * Why an amount is not certain, in words: no age known at all (the
     * adult rate was assumed), or only the birth year (the age bracket
     * may be off near a birthday).
     *
     * @param object[] $items
     * @return string[]
     */
    public static function estimate_warnings(array $items): array {
        $warnings = [];
        foreach ($items as $item) {
            if (empty($item->is_estimated)) {
                continue;
            }
            $warnings[] = str_starts_with((string) ($item->estimate_reason ?? ''), 'Alleen geboortejaar')
                ? 'alleen geboortejaar bekend'
                : 'leeftijd onbekend';
        }
        return array_values(array_unique($warnings));
    }

    /**
     * One row of the overview: what a member owes and how they were asked.
     *
     * @param object[] $items Open items with ->id, ->remaining, ->created_at, ->is_estimated.
     * @param array{reminders?: int, last_reminder?: ?string, last_request?: ?string} $history
     * @param array<int, object> $activities The items' activities by id, for item_label().
     * @return array{member_id: int, member: ?object, fee_item_ids: int[], amount: float, count: int, labels: string[], oldest: string, reminders: int, last_reminder: ?string, last_request: ?string, warnings: string[], via: string, via_kind: string, recipient: ?array, recipient_last_request: ?string}
     */
    public static function candidate(int $member_id, ?object $member, array $items, array $history, bool $disputed, array $activities = []): array {
        $warnings = [];
        $recipient = self::mail_recipient($member);
        if (!$recipient) {
            $warnings[] = 'geen geldig e-mailadres';
        }
        if ($disputed) {
            $warnings[] = 'open bericht';
        }
        $warnings = array_merge($warnings, self::estimate_warnings($items));
        $dates = array_filter(array_map(static fn($item) => substr((string) ($item->created_at ?? ''), 0, 10), $items));
        return [
            'member_id'     => $member_id,
            'member'        => $member,
            'via'           => self::via_label($recipient),
            'via_kind'      => $recipient && $recipient['via'] !== 'self' ? 'via ' . $recipient['via'] : '',
            'recipient'     => $recipient,
            // Filled in by candidates(): when the partner or parent who gets
            // the mail was last asked to pay themselves.
            'recipient_last_request' => null,
            'fee_item_ids'  => array_map(static fn($item) => (int) $item->id, $items),
            'amount'        => round(array_sum(array_map(static fn($item) => (float) $item->remaining, $items)), 2),
            'count'         => count($items),
            'labels'        => self::item_labels($items, $activities),
            'oldest'        => $dates ? min($dates) : '',
            'reminders'     => (int) ($history['reminders'] ?? 0),
            'last_reminder' => $history['last_reminder'] ?? null,
            'last_request'  => $history['last_request'] ?? null,
            'warnings'      => $warnings,
        ];
    }

    /**
     * What an open item is for, short enough to filter on: its activity
     * ("Contributie 2026", "Kamp Goeblange 2026"), the kind of order, or
     * else its category or description without the bracketed detail.
     */
    public static function item_label(object $item, ?object $activity): string {
        if ($activity) {
            $name = trim((string) $activity->name);
            $year = (int) ($activity->year ?? 0);
            if ($year && !str_contains($name, (string) $year)) {
                $name .= " $year";
            }
            return ($item->type ?? '') === 'camp' && stripos($name, 'kamp') !== 0 ? "Kamp $name" : $name;
        }
        $category = trim((string) ($item->category ?? ''));
        return match ($category) {
            'book'   => 'Boekbestelling',
            'tshirt' => 'Kledingbestelling',
            ''       => AVBK_DB::split_fee_description((string) ($item->description ?? ''))['base'],
            default  => $category,
        };
    }

    /**
     * @param object[] $items
     * @param array<int, object> $activities
     * @return string[] Each label once, sorted; an empty one is left out.
     */
    private static function item_labels(array $items, array $activities): array {
        $labels = array_unique(array_filter(array_map(static fn($item) => self::item_label($item, $activities[(int) ($item->activity_id ?? 0)] ?? null), $items)));
        sort($labels, SORT_NATURAL | SORT_FLAG_CASE);
        return $labels;
    }

    /**
     * Where a mail to $member goes. With avpvh-members 1.0.199+ that is the
     * address the member chose for club mail, else their primary address
     * unless it is marked wrong, else a partner's or parent's; with
     * 1.0.171+ their own address or else a partner's or parent's; without
     * avpvh-members their own address. Null when nobody can be reached.
     *
     * @return ?array{email: string, via: string, member_id: int, name: string}
     */
    public static function mail_recipient(?object $member): ?array {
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
        return self::has_mail_address($member)
            ? ['email' => (string) $member->email, 'via' => 'self', 'member_id' => $member_id, 'name' => '']
            : null;
    }

    /** @return ?array{email: string, via: string, member_id: int, name: string} */
    private static function normalize_recipient(mixed $recipient, int $member_id): ?array {
        if (!is_array($recipient) || !self::has_mail_address((object) ['email' => $recipient['email'] ?? ''])) {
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
     * the address mail_recipient() finds and ->mail_forward_note saying whom
     * the mail is for when it goes to a partner or parent (empty when it
     * goes to the member). Null when nobody can be reached.
     */
    public static function addressed_member(?object $member): ?object {
        $recipient = self::mail_recipient($member);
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

    /** "via partner: Bram Visser" for the Let op column; empty for the member's own address. */
    public static function via_label(?array $recipient): string {
        return $recipient && $recipient['via'] !== 'self' ? "via {$recipient['via']}: {$recipient['name']}" : '';
    }

    /**
     * The line a mail to a partner or parent opens with, so the reader
     * knows whom it is (also) about; empty when it is only about them.
     * ->mail_via lists those members: [['via' => 'ouder', 'first_name' =>
     * 'Fien', 'name' => 'Fien Jansen'], ...]; ->mail_own_items says whether
     * the reader's own items are in it too.
     */
    public static function via_note(object $member): string {
        $others = (array) ($member->mail_via ?? []);
        if (!$others) {
            return '';
        }
        $names = self::dutch_list(array_column($others, 'name'));
        $first_names = self::dutch_list(array_column($others, 'first_name'));
        $roles = array_unique(array_column($others, 'via'));
        $as = count($roles) === 1 ? ($roles[0] === 'ouder' ? 'als ouder' : 'als partner') : 'als partner of ouder';
        $about = !empty($member->mail_own_items) ? "Deze herinnering gaat ook over {$names}." : "Deze herinnering gaat over {$names}.";
        return "{$about} We sturen hem naar jou {$as}, omdat we van {$first_names} geen e-mailadres hebben.";
    }

    /** "Anna", "Anna en Bram", "Anna, Bram en Cas". */
    private static function dutch_list(array $names): string {
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ' en ' . $last : (string) $last;
    }

    /** Whether a member can be mailed: a valid address that isn't a placeholder. */
    public static function has_mail_address(?object $member): bool {
        $email = strtolower(trim((string) ($member->email ?? '')));
        return $email !== '' && is_email($email) && !str_ends_with($email, '@avpvh.local');
    }

    /**
     * Whether a row is shown with these filters.
     *
     * @param array{min_amount: float, older_than_days: int, not_reminded_days: int} $filters
     */
    public static function matches(array $row, array $filters, string $today): bool {
        if ($row['amount'] < $filters['min_amount'] - 0.005) {
            return false;
        }
        return $filters['older_than_days'] <= 0
            || ($row['oldest'] !== '' && self::days_between($row['oldest'], $today) >= $filters['older_than_days']);
    }

    /**
     * Whether a shown row is ticked to begin with: mailable, no warnings,
     * not asked for payment within the last not_reminded_days days, and,
     * for a mail via a partner or parent, that person not either (their
     * next reminder takes this member along in the same mail).
     *
     * @param array{min_amount: float, older_than_days: int, not_reminded_days: int} $filters
     */
    public static function selected_by_default(array $row, array $filters, string $today): bool {
        if ($row['warnings']) {
            return false;
        }
        return !self::asked_recently($row['last_request'], $filters, $today)
            && !self::asked_recently($row['recipient_last_request'] ?? null, $filters, $today);
    }

    /**
     * Under the member's name, for a mail via someone else: whom it goes to,
     * and that it waits when that person was asked to pay recently, e.g.
     * "mail gaat naar ouder Piet Jansen (kreeg 10-11-2026 zelf al een mail)".
     */
    public static function recipient_line(array $row, array $filters, string $today): string {
        $recipient = $row['recipient'] ?? null;
        if (!$recipient || $recipient['via'] === 'self') {
            return '';
        }
        $line = "mail gaat naar {$recipient['via']} {$recipient['name']}";
        $last = $row['recipient_last_request'] ?? null;
        if (self::asked_recently($last, $filters, $today)) {
            $line .= ' (kreeg ' . implode('-', array_reverse(explode('-', substr((string) $last, 0, 10)))) . ' zelf al een mail)';
        }
        return $line;
    }

    /** Whether $last_request (a datetime, or null) lies within the last not_reminded_days days. */
    public static function asked_recently(?string $last_request, array $filters, string $today): bool {
        return $last_request !== null && self::days_between(substr($last_request, 0, 10), $today) < $filters['not_reminded_days'];
    }

    private static function days_between(string $from, string $to): int {
        return (int) floor((strtotime($to) - strtotime($from)) / DAY_IN_SECONDS);
    }

    /** @return array{min_amount: float, older_than_days: int, not_reminded_days: int} */
    public static function filters_from_request(): array {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters of a list.
        $filters = self::DEFAULT_FILTERS;
        if (isset($_GET['min_amount'])) {
            $filters['min_amount'] = max(0.01, (float) str_replace(',', '.', sanitize_text_field(wp_unslash($_GET['min_amount']))));
        }
        foreach (['older_than_days', 'not_reminded_days'] as $key) {
            if (isset($_GET[$key])) {
                $filters[$key] = max(0, (int) $_GET[$key]);
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return $filters;
    }

    /**
     * Every member with something open, as overview rows, most owed first.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function candidates(): array {
        $history = AVBK_DB::get_request_history();
        $disputed = array_flip(AVBK_DB::get_open_dispute_member_ids());
        $open = AVBK_DB::get_open_items_by_member();
        $activities = [];
        foreach ($open as $items) {
            foreach ($items as $item) {
                $activity_id = (int) ($item->activity_id ?? 0);
                if ($activity_id && !array_key_exists($activity_id, $activities)) {
                    $activities[$activity_id] = AVPVH_DB::get_activity($activity_id);
                }
            }
        }
        $activities = array_filter($activities);
        $rows = [];
        foreach ($open as $member_id => $items) {
            $row = self::candidate($member_id, AVPVH_DB::get_member($member_id), $items, $history[$member_id] ?? [], isset($disputed[$member_id]), $activities);
            if ($row['recipient'] && $row['recipient']['via'] !== 'self') {
                $row['recipient_last_request'] = $history[$row['recipient']['member_id']]['last_request'] ?? null;
            }
            $rows[] = $row;
        }
        usort($rows, static fn($a, $b) => $b['amount'] <=> $a['amount']);
        return $rows;
    }

    public static function intro(): string {
        $saved = trim((string) get_option('avbk_reminder_intro', ''));
        return $saved !== '' ? $saved : self::DEFAULT_INTRO;
    }

    public static function subject(array $items): string {
        return count($items) === 1 ? 'Herinnering: openstaande betaling' : 'Herinnering: openstaande betalingen';
    }
}
