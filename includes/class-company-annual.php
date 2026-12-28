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

    /**
     * Stores uploaded year-end documents of one kind and financial year.
     * $validate checks one upload and returns its temporary path and name.
     *
     * @param array<string, mixed> $post  the unslashed form fields
     * @param array<string, mixed> $files the multipart files of annual_documents
     * @return array{0: string, 1: bool} the notice and whether any file failed
     */
    public static function upload(int $company_id, array $post, array $files, \Closure $validate): array {
        AVBK_Companies::company($company_id, 'import');
        $kind = sanitize_key((string) ($post['annual_kind'] ?? ''));
        if (!isset(self::KINDS[$kind])) {
            throw new AVBK_Company_Exception('Kies een geldige soort jaarstuk.');
        }
        $year = sanitize_text_field((string) ($post['annual_year'] ?? ''));
        self::period($year);
        $reference = sanitize_text_field((string) ($post['annual_reference'] ?? ''));
        if (mb_strlen($reference) > 1500) {
            throw new AVBK_Company_Exception('Gebruik maximaal 1500 tekens voor de herkomst.');
        }
        $messages = []; $processed = 0; $failed = 0;
        foreach (AVBK_Company_Admin::statement_uploads($files) as $file) {
            $filename = sanitize_file_name($file['name']);
            try {
                [$path, $filename] = $validate($file);
                AVBK_Company_Documents::add($company_id, 0, $reference, $path, $filename, true, ['kind' => $kind, 'period' => $year]);
                $messages[] = $filename . ': privé opgeslagen of al aanwezig.';
                $processed++;
            } catch (\Throwable $e) {
                $failed++;
                avbk_log_failure('company annual upload', get_class($e), ['company' => $company_id, 'kind' => $kind]);
                $messages[] = $filename . ': ' . ($e instanceof \RuntimeException ? $e->getMessage() : AVBK_Company_Admin::FILE_FAILED);
            }
        }
        return [sprintf('%d jaarstukken verwerkt; %d mislukt.', $processed, $failed) . "\n" . implode("\n", $messages), $failed > 0];
    }
}
