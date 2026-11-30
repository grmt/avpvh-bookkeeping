<?php
defined('ABSPATH') || exit;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Common\EccLevel;

/**
 * Builds a SEPA Credit Transfer QR code (the "EPC QR" / "BCD" payload,
 * EPC069-12) that any banking app can scan to prefill a manual bank
 * transfer — no payment-provider account needed, matching how the club
 * actually gets paid (bank transfers reconciled from a bank export), not
 * a live payment gateway.
 */
class AVBK_QR {

    /**
     * Not every Dutch banking app reads EPC QR codes: Rabobank, ABN AMRO and
     * Triodos don't (they use iDEAL QR instead). Shown wherever a member is
     * offered the QR code, so they fall back to the IBAN and omschrijving.
     */
    public const UNSUPPORTED_BANKS_NOTE = 'Let op: de bankieren-apps van Rabobank, ABN AMRO en Triodos kunnen die QR-code niet lezen. Andere banken, zoals ING, en de Belgische banken wel.';

    /** Deterministic short reference so future payments start auto-matching (see AVBK_Matcher). */
    public static function reference_code(int $member_id): string {
        $prefix = get_option('avbk_reference_prefix', 'PVH');
        return sprintf('%s-%d', $prefix, $member_id);
    }

    /**
     * A member reference extended with the exact fee-item ids this QR
     * pays. Enough simultaneously-selected items (a household "betaal ook
     * voor" combining several members' whole year, say) can make this
     * grow past what still leaves room for a summary within the 140-char
     * EPC remittance limit (see remittance_for_balance()) — worse,
     * without a cap here it could exceed 140 on its own, and
     * epc_payload_to()'s mb_substr(...,0,140) would then blindly chop
     * digits off the END of the id list, corrupting which item(s) it
     * names. Falls back to the bare member reference instead: still
     * auto-matches to the right member (AVBK_Matcher::match_reference_
     * code()), just FIFO-allocated across their open items rather than
     * named individually — exactly what already happens for any
     * unitemized payment, nothing new to depend on.
     */
    public static function fee_reference_code(int $member_id, array $fee_item_ids): string {
        // Sorted, so the mail, the member page and the QR code give the same
        // code for the same selection whatever order the items came in.
        $ids = array_values(array_unique(array_filter(array_map('intval', $fee_item_ids))));
        sort($ids);
        if (!$ids) {
            return self::reference_code($member_id);
        }
        $with_ids = self::reference_code($member_id) . '-F' . implode('.', $ids);
        return mb_strlen($with_ids) <= 100 ? $with_ids : self::reference_code($member_id);
    }

    /**
     * The short reference to type by hand: PVH-<member>-B<id>, where B<id>
     * stands for exactly these fee items (AVBK_DB::payment_reference_id()).
     * The matcher resolves it like the long F-form. Falls back to the long
     * form if the selection can't be stored. The QR codes carry it too, so
     * the mail, the page and a scanned payment all show the same code.
     */
    public static function short_reference_code(int $member_id, array $fee_item_ids): string {
        $reference_id = $fee_item_ids ? AVBK_DB::payment_reference_id($member_id, $fee_item_ids) : 0;
        return $reference_id ? self::reference_code($member_id) . '-B' . $reference_id : self::fee_reference_code($member_id, $fee_item_ids);
    }

    /** What to type as omschrijving for one fee item: the short reference, then what it is for. */
    public static function manual_reference(int $member_id, object $fee_item): string {
        return self::short_reference_code($member_id, [(int) $fee_item->id]) . ': ' . $fee_item->description;
    }

    /** The "Bij een handmatige overschrijving" paragraph under an order's QR code: IBAN, name and manual_reference(). */
    public static function manual_transfer_html(int $member_id, object $fee_item): string {
        return '<p class="avbk-book-qr-ref">Bij een handmatige overschrijving:<br>'
            . 'IBAN: <code>' . esc_html((string) get_option('avbk_club_iban', '')) . '</code>'
            . ' t.n.v. <code>' . esc_html((string) get_option('avbk_club_name', '')) . '</code><br>'
            . 'Referentie: <strong><code>' . esc_html(self::manual_reference($member_id, $fee_item)) . '</code></strong></p>';
    }

    /**
     * EPC069-12 "BCD" payload, one field per line. BIC (field 5) is left
     * blank — allowed for IBANs from SEPA countries, which covers every
     * transaction seen in the sample export (NL/BE).
     */
    public static function epc_payload(float $amount, string $remittance): ?string {
        $iban = trim((string) get_option('avbk_club_iban', ''));
        $name = trim((string) get_option('avbk_club_name', ''));
        return self::epc_payload_to($iban, $name, $amount, $remittance);
    }

    /**
     * Same EPC069-12 payload, but to an arbitrary beneficiary — used for
     * reimbursements (see AVBK_Reimbursements), where the penningmeester
     * pays a member back rather than the other way round.
     *
     * $structured puts the remittance in the structured-reference field
     * (10, max 35) instead of the free-text omschrijving (11), so a bank
     * app fills in the betalingskenmerk rather than the mededeling. The
     * EPC standard allows only one of the two.
     */
    public static function epc_payload_to(string $iban, string $name, float $amount, string $remittance, bool $structured = false): ?string {
        $iban = trim($iban);
        $name = trim($name);
        if ($iban === '' || $name === '' || $amount <= 0) {
            return null;
        }

        $lines = [
            'BCD',
            '002',
            '1',                                        // character set: UTF-8
            'SCT',
            '',                                          // BIC (optional)
            mb_substr($name, 0, 70),
            str_replace(' ', '', strtoupper($iban)),
            'EUR' . number_format($amount, 2, '.', ''),
            '',                                          // purpose
            $structured ? mb_substr(str_replace(' ', '', $remittance), 0, 35) : '', // structured reference
            $structured ? '' : mb_substr($remittance, 0, 140),                     // unstructured remittance
            '',                                          // beneficiary-to-originator info
        ];
        return implode("\n", $lines);
    }

    /** Inline <svg>...</svg> markup for a payload, or null if the QR library isn't installed / payload is empty. */
    public static function svg(string $payload): ?string {
        if (!class_exists(QRCode::class)) {
            return null;
        }
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'eccLevel'     => EccLevel::M,
            'outputBase64' => false,
            'addQuietzone' => true,
            'cssClass'     => 'avbk-qr',
        ]);
        return (new QRCode($options))->render($payload);
    }

    /** Binary PNG output for mail clients that strip inline SVG. */
    public static function png(string $payload): ?string {
        if (!class_exists(QRCode::class)) {
            return null;
        }
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel'     => EccLevel::M,
            'outputBase64' => false,
            'addQuietzone' => true,
            'scale'        => 6,
        ]);
        $png = (new QRCode($options))->render($payload);
        return is_string($png) && $png !== '' ? $png : null;
    }

    /**
     * The EPC remittance text: the auto-match reference code first — that's
     * what a member typing a manual transfer actually needs, and leading
     * with it means it survives even if a banking app's payment screen
     * truncates a long description — followed by a human summary of what's
     * actually being paid for (open items only — "PVH-91: Contributie
     * 2026, Kamp Zonneveld 2026 (6 nachten)"). Truncates the summary half,
     * never the reference half — that's what
     * AVBK_Matcher::match_reference_code() depends on for future
     * auto-matching, and EPC caps this whole field at 140 characters
     * (ISO 20022's unstructured remittance information field, same limit
     * that applies to a manual SEPA transfer's "omschrijving" field, not
     * just the QR).
     */
    public static function remittance_for_balance(array $items, int $member_id): string {
        $fragments = [];
        $fee_item_ids = [];
        foreach ($items as $item) {
            if ($item->status === 'waived' || $item->remaining <= 0.005) {
                continue;
            }
            $fee_item_ids[] = (int) $item->id;
            $parts = AVBK_DB::split_fee_description((string) $item->description);
            $qty = AVBK_DB::fee_item_quantity_label($item);
            $fragments[] = $qty ? "{$parts['base']} ({$qty})" : $parts['base'];
        }
        $reference = self::short_reference_code($member_id, $fee_item_ids);
        $summary = implode(', ', $fragments);
        if ($summary === '') {
            return $reference;
        }

        $prefix = $reference . ': ';
        $max_summary_len = 140 - mb_strlen($prefix);
        if (mb_strlen($summary) > $max_summary_len) {
            $summary = mb_substr($summary, 0, max(0, $max_summary_len - 1)) . '…';
        }
        return $prefix . $summary;
    }

    /** Convenience: the member's balance QR, or null if there's nothing to pay or settings are incomplete. $items (from AVBK_DB::get_member_balance()) makes the payment message describe what it's for instead of just the reference code — optional so existing callers that only have the total keep working. */
    public static function for_member_balance(int $member_id, float $balance, array $items = []): ?string {
        if ($balance <= 0) {
            return null;
        }
        $remittance = $items ? self::remittance_for_balance($items, $member_id) : self::reference_code($member_id);
        $payload = self::epc_payload($balance, $remittance);
        return $payload ? self::svg($payload) : null;
    }

    /**
     * "{reference}: {description}", the description's own book year
     * appended when it isn't in there already — an "other" fee item's
     * description (AVBK_DB::create_other_fee_item()) is free text set
     * once when the extra charge is configured, unlike a contribution/
     * camp item's own generated description, so it often has no year at
     * all. Shared by for_fee_item()/png_for_fee_item() and the "Vraag om
     * betaling" e-mail (AVBK_Admin::handle_request_payment()) so a
     * scanned QR and a manually-typed omschrijving read the same.
     */
    public static function remittance_for_fee_item(int $member_id, object $fee_item): string {
        $description = $fee_item->description;
        $year = AVBK_DB::fee_item_book_year($fee_item);
        if ($year && !str_contains($description, (string) $year)) {
            $description .= ' ' . $year;
        }
        $remittance = self::short_reference_code($member_id, [(int) $fee_item->id]) . ': ' . $description;
        return mb_strlen($remittance) > 140 ? mb_substr($remittance, 0, 139) . '…' : $remittance;
    }

    /** Convenience: a single fee item's own QR (e.g. a congress registration) rather than the member's whole balance — null if it's already fully paid or settings are incomplete. */
    public static function for_fee_item(int $member_id, object $fee_item): ?string {
        $remaining = AVBK_DB::get_fee_item_remaining($fee_item);
        if ($remaining <= 0) {
            return null;
        }
        $payload = self::epc_payload($remaining, self::remittance_for_fee_item($member_id, $fee_item));
        return $payload ? self::svg($payload) : null;
    }

    /** Same exact fee-item payload as for_fee_item(), encoded as PNG bytes for e-mail embedding. */
    public static function png_for_fee_item(int $member_id, object $fee_item): ?string {
        $remaining = AVBK_DB::get_fee_item_remaining($fee_item);
        if ($remaining <= 0) {
            return null;
        }
        $payload = self::epc_payload($remaining, self::remittance_for_fee_item($member_id, $fee_item));
        return $payload ? self::png($payload) : null;
    }

    /**
     * Like remittance_for_balance(), but for one payment covering more than
     * one household member at once (a parent paying for the whole family
     * in a single transfer — the "betaal ook voor" picker on the balance
     * shortcode). Each fragment is prefixed with the member's first name
     * since two people otherwise often produce an identical-looking
     * fragment (two "Contributie 2026 (Scholieren/Studenten)" lines are
     * meaningless without knowing whose is whose).
     * $entries: array of ['item' => object (from get_member_balance()), 'name' => string].
     */
    public static function remittance_for_combined(array $entries, int $reference_member_id): string {
        $fragments = [];
        $fee_item_ids = [];
        foreach ($entries as $entry) {
            $item = $entry['item'];
            if ($item->status === 'waived' || $item->remaining <= 0.005) {
                continue;
            }
            $fee_item_ids[] = (int) $item->id;
            $parts = AVBK_DB::split_fee_description((string) $item->description);
            $qty = AVBK_DB::fee_item_quantity_label($item);
            $base = $qty ? "{$parts['base']} ({$qty})" : $parts['base'];
            $fragments[] = "{$entry['name']}: {$base}";
        }
        $reference = self::short_reference_code($reference_member_id, $fee_item_ids);
        $summary = implode(', ', $fragments);
        if ($summary === '') {
            return $reference;
        }

        $prefix = $reference . ': ';
        $max_summary_len = 140 - mb_strlen($prefix);
        if (mb_strlen($summary) > $max_summary_len) {
            $summary = mb_substr($summary, 0, max(0, $max_summary_len - 1)) . '…';
        }
        return $prefix . $summary;
    }

    /** Convenience: the combined QR for remittance_for_combined() — null if there's nothing to pay or settings are incomplete. */
    public static function for_combined_balance(int $reference_member_id, float $balance, array $entries): ?string {
        if ($balance <= 0) {
            return null;
        }
        $remittance = $entries ? self::remittance_for_combined($entries, $reference_member_id) : self::reference_code($reference_member_id);
        $payload = self::epc_payload($balance, $remittance);
        return $payload ? self::svg($payload) : null;
    }

    /** QR for the penningmeester to pay a member back for a receipt — beneficiary is the member's own IBAN, not the club's. Null if there's no IBAN on file or settings are incomplete. */
    public static function for_reimbursement(string $iban, string $member_name, float $amount, string $description): ?string {
        $payload = self::epc_payload_to($iban, $member_name, $amount, mb_substr($description, 0, 140));
        return $payload ? self::svg($payload) : null;
    }
}
