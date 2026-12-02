<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-exceptions.php';
require_once __DIR__ . '/functions-mail.php';

/**
 * Email-in intake for receipt photos and PDFs.
 *
 * A host script (bin/process-receipt-mail.py) polls the configured mailbox
 * over read-only IMAP and hands each message's sender and attachments to
 * ingest_from_cli(). Matched members get their attachments added to their
 * draft declaration via AVBK_Reimbursements::add_file_to_draft() and receive
 * one Dutch confirmation email with a link to review and submit on the site.
 *
 * Unknown senders never receive an automated reply (prevents backscatter).
 */
class AVBK_Receipt_Inbox {

    public const MAIL_KIND = 'receipt_inbox';
    public const ADDRESS_OPTION = 'avbk_receipt_inbox_email';
    public const STATUS_OPTION = 'avbk_receipt_inbox_status';

    public static function address(): string {
        return trim(sanitize_email((string) get_option(self::ADDRESS_OPTION, '')));
    }

    /**
     * WP-CLI entry point called by bin/process-receipt-mail.py.
     *
     * @param array{sender?: string, attachments?: array<int, array{filename?: string, encoded?: string}>} $payload
     * @return array{status: string, member_id?: int, added: int, duplicate: int, invalid: int}
     */
    public static function ingest_from_cli(array $payload): array {
        if (!defined('WP_CLI') || !WP_CLI) {
            throw new AVBK_Import_Exception('Gemailde bonnetjes worden alleen via WP-CLI verwerkt.');
        }
        $sender = (string) ($payload['sender'] ?? '');
        $attachments = [];
        foreach ((array) ($payload['attachments'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $encoded = (string) ($item['encoded'] ?? '');
            $decoded = $encoded !== '' ? base64_decode($encoded, true) : false;
            $attachments[] = [
                'filename' => (string) ($item['filename'] ?? ''),
                'data'     => $decoded === false ? '' : $decoded,
            ];
        }
        return self::ingest_email($sender, $attachments);
    }

    /**
     * Matches the sender to a club member, puts valid attachments into their
     * draft declaration, and sends one confirmation email.
     *
     * @param array<int, array{filename: string, data: string}> $attachments
     * @return array{status: string, member_id?: int, added: int, duplicate: int, invalid: int}
     */
    public static function ingest_email(string $sender_email, array $attachments): array {
        $sender = trim(sanitize_email($sender_email));
        $counts = ['added' => 0, 'duplicate' => 0, 'invalid' => 0];
        $member = $sender !== '' ? AVBK_DB::find_member_by_email($sender) : null;
        if (!$member) {
            return ['status' => 'unknown_sender'] + $counts;
        }

        $member_id = (int) $member->id;
        if (empty($attachments)) {
            self::send_member_reply($member, $sender, $counts, true);
            return ['status' => 'no_attachments', 'member_id' => $member_id] + $counts;
        }

        foreach ($attachments as $attachment) {
            $outcome = self::ingest_single_attachment(
                $member_id,
                (string) ($attachment['filename'] ?? ''),
                (string) ($attachment['data'] ?? '')
            );
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
        }

        self::send_member_reply($member, $sender, $counts, false);

        return ['status' => 'processed', 'member_id' => $member_id] + $counts;
    }

    /** @return 'added'|'duplicate'|'invalid' */
    private static function ingest_single_attachment(int $member_id, string $filename, string $data): string {
        $len = strlen($data);
        if ($len === 0 || $len > AVBK_Reimbursements::MAX_BYTES) {
            return 'invalid';
        }
        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $ext = strtolower(pathinfo(sanitize_file_name($filename), PATHINFO_EXTENSION));
        $prefix = preg_match('/^[a-z0-9]{2,5}$/', $ext) ? 'avbk-mail-receipt.' . $ext : 'avbk-mail-receipt';
        $tmp = wp_tempnam($prefix);
        if (!$tmp) {
            return 'invalid';
        }
        $outcome = 'invalid';
        try {
            if (file_put_contents($tmp, $data) === $len) {
                $result = AVBK_Reimbursements::add_file_to_draft($member_id, $tmp, $filename);
                $outcome = in_array($result, ['added', 'duplicate', 'invalid'], true) ? $result : 'invalid';
            }
        } finally {
            if (file_exists($tmp)) {
                wp_delete_file($tmp);
            }
        }
        return $outcome;
    }

    /**
     * Builds the Dutch confirmation subject and body for the member.
     *
     * @param array{added: int, duplicate: int, invalid: int} $counts
     * @return array{0: string, 1: string}
     */
    public static function format_member_reply(object $member, array $counts, bool $no_attachments = false): array {
        $first_name = trim((string) ($member->first_name ?? ''));
        $greeting = $first_name !== '' ? "Hallo {$first_name}," : 'Hallo,';
        $url = AVBK_Reimbursements::page_url() . '#declareren';

        if ($no_attachments) {
            return [
                'Geen bonnetje gevonden in je e-mail',
                "{$greeting}\n\n"
                . "We hebben je e-mail ontvangen, maar er zat geen foto of pdf van een bonnetje bij.\n\n"
                . "Stuur de foto of pdf als bijlage mee, of upload je bonnetje direct op de website:\n{$url}",
            ];
        }

        $added = (int) ($counts['added'] ?? 0);
        $duplicate = (int) ($counts['duplicate'] ?? 0);
        $invalid = (int) ($counts['invalid'] ?? 0);

        if ($added > 0) {
            return self::format_added_reply($greeting, $added, $duplicate, $invalid, $url);
        }

        return $duplicate > 0
            ? self::format_duplicate_reply($greeting, $duplicate, $invalid, $url)
            : self::format_invalid_reply($greeting, $url);
    }

    /** @return array{0: string, 1: string} */
    private static function format_added_reply(string $greeting, int $added, int $duplicate, int $invalid, string $url): array {
        $subject = $added === 1 ? 'Bonnetje ontvangen als concept' : 'Bonnetjes ontvangen als concept';
        $lines = [
            $greeting,
            '',
            $added === 1
                ? 'We hebben 1 bonnetje in je concept-declaratie gezet.'
                : sprintf('We hebben %d bonnetjes in je concept-declaratie gezet.', $added),
        ];
        if ($duplicate > 0) {
            $lines[] = $duplicate === 1
                ? '1 bijlage is overgeslagen omdat dit bonnetje al in je concept staat of eerder is gedeclareerd.'
                : sprintf('%d bijlagen zijn overgeslagen omdat deze bonnetjes al in je concept staan of eerder zijn gedeclareerd.', $duplicate);
        }
        if ($invalid > 0) {
            $lines[] = self::invalid_attachment_line($invalid, false);
        }
        $lines[] = '';
        $lines[] = 'Controleer het bedrag, de omschrijving en je rekeningnummer op de website en klik op Declareren om je declaratie in te dienen:';
        $lines[] = $url;
        return [$subject, implode("\n", $lines)];
    }

    /** @return array{0: string, 1: string} */
    private static function format_duplicate_reply(string $greeting, int $duplicate, int $invalid, string $url): array {
        $lines = [
            $greeting,
            '',
            $duplicate === 1
                ? 'Het bonnetje uit je e-mail staat al in je concept-declaratie of is eerder gedeclareerd.'
                : sprintf('De %d bonnetjes uit je e-mail staan al in je concept-declaratie of zijn eerder gedeclareerd.', $duplicate),
        ];
        if ($invalid > 0) {
            $lines[] = self::invalid_attachment_line($invalid, true);
        }
        $lines[] = '';
        $lines[] = 'Je kunt je declaraties hier bekijken:';
        $lines[] = $url;
        return ['Bonnetje al eerder ontvangen', implode("\n", $lines)];
    }

    /** @return array{0: string, 1: string} */
    private static function format_invalid_reply(string $greeting, string $url): array {
        return [
            'Bijlage niet verwerkt als bonnetje',
            "{$greeting}\n\n"
            . "De bijlage uit je e-mail kon niet worden verwerkt. Stuur een foto (JPG, PNG, WebP of HEIC) of een pdf van het bonnetje.\n\n"
            . "Je kunt je bonnetje ook direct op de website toevoegen:\n{$url}",
        ];
    }

    private static function invalid_attachment_line(int $count, bool $other): string {
        $word = $other ? 'andere bijlage' : 'bijlage';
        $plural = $other ? 'andere bijlagen' : 'bijlagen';
        return $count === 1
            ? "1 {$word} kon niet worden verwerkt (alleen foto's en pdf's worden ondersteund)."
            : sprintf("%d %s konden niet worden verwerkt (alleen foto's en pdf's worden ondersteund).", $count, $plural);
    }

    /** @param array{added: int, duplicate: int, invalid: int} $counts */
    private static function send_member_reply(object $member, string $sender, array $counts, bool $no_attachments): void {
        $to = $sender !== '' ? $sender : trim(sanitize_email((string) ($member->email ?? '')));
        if ($to === '') {
            return;
        }
        [$subject, $body] = self::format_member_reply($member, $counts, $no_attachments);
        avbk_mail(self::MAIL_KIND, (int) $member->id, $to, $subject, $body);
    }

    /** Stores the latest non-PII run summary from the host mail processor. */
    public static function save_status(array $status): void {
        update_option(self::STATUS_OPTION, [
            'last_check'         => sanitize_text_field((string) ($status['last_check'] ?? '')),
            'messages_processed' => (int) ($status['messages_processed'] ?? 0),
            'receipts_added'     => (int) ($status['receipts_added'] ?? 0),
            'issues'             => array_values(array_map(
                static fn($item) => sanitize_text_field((string) $item),
                (array) ($status['issues'] ?? [])
            )),
        ], false);
    }
}
