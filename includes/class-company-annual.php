<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-exceptions.php';

/**
 * Year-end documents of a company: annual report, corporate-tax return,
 * Chamber of Commerce filing and shareholders' minutes, kept privately per
 * financial year with where each came from (for example the accountant's mail).
 */
class AVBK_Company_Annual {
    public const KINDS = [
        'annual_report' => 'Jaarrekening',
        'annual_tax' => 'Aangifte vennootschapsbelasting',
        'annual_filing' => 'KvK-deponering',
        'annual_minutes' => 'Notulen AVA',
        'annual_other' => 'Ander jaarstuk',
    ];

    /** The stored period of a financial year: its first day. */
    public static function period(string $year): string {
        if (!preg_match('/^(?:19|20)\d\d$/D', $year)) {
            throw new AVBK_Company_Exception('Kies een geldig boekjaar.');
        }
        return $year . '-01-01';
    }

    /** All year-end documents of the company, newest year first. */
    public static function documents(int $company_id): array {
        global $wpdb;
        AVBK_Companies::company($company_id);
        $kinds = "'" . implode("','", array_keys(self::KINDS)) . "'";
        return $wpdb->get_results($wpdb->prepare("SELECT id, source_reference, filename, document_kind, document_period, added_at FROM {$wpdb->prefix}avb_company_documents WHERE company_id = %d AND document_kind IN ($kinds) ORDER BY document_period DESC, document_kind, id LIMIT 500", $company_id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $kinds is built from the class constant
    }
}
