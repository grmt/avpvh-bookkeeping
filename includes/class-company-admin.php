<?php
defined('ABSPATH') || exit;
require_once __DIR__ . '/class-exceptions.php';

/** The same company portal can be used in wp-admin or on a private front-end page. */
class AVBK_Company_Admin implements AVBK_Component {
    public function register(): void {
        add_action('admin_menu', [$this, 'menus']);
        add_action('admin_post_avbk_company', [$this, 'handle']);
        add_action('admin_post_avbk_company_document', [$this, 'download_document']);
        add_action('admin_post_avbk_company_workbook', [$this, 'download_workbook']);
        add_action(AVBK_Company_Invoice_Inbox::CRON_HOOK, [AVBK_Company_Invoice_Inbox::class, 'process']);
        add_shortcode('avbk_company_bookkeeping', [$this, 'shortcode']);
        add_shortcode('avbk_company_payroll', [$this, 'payroll_shortcode']);
        add_shortcode('avbk_company_ledger', [$this, 'ledger_shortcode']);
        add_action('admin_enqueue_scripts', function ($hook) {
            if (str_contains($hook, 'avbk-companies')) {
                $this->assets();
            }
        });
        add_action('wp_enqueue_scripts', function () {
            global $post;
            if ($post && (has_shortcode($post->post_content, 'avbk_company_bookkeeping') || has_shortcode($post->post_content, 'avbk_company_payroll') || has_shortcode($post->post_content, 'avbk_company_ledger'))) {
                $this->assets();
            }
        });
    }

    private function assets(): void {
        wp_enqueue_style('avbk-company', AVBK_PLUGIN_URL . 'assets/company.css', [], avbk_asset_version('assets/company.css'));
        wp_enqueue_script('avbk-import', AVBK_PLUGIN_URL . 'assets/import.js', [], avbk_asset_version('assets/import.js'), true);
        wp_enqueue_script('avbk-company', AVBK_PLUGIN_URL . 'assets/company.js', [], avbk_asset_version('assets/company.js'), true);
    }

    public function menus(): void {
        if (!current_user_can('manage_options') && !AVBK_Companies::accessible()) {
            return;
        }
        add_menu_page('Bedrijfsboekhouding', 'Bedrijfsboekhouding', 'read', 'avbk-companies', [$this, 'render'], 'dashicons-building', 32);
        add_submenu_page('avbk-companies', 'Salaris', 'Salaris', 'read', 'avbk-companies-payroll', [$this, 'render_payroll']);
        add_submenu_page('avbk-companies', 'Grootboek', 'Grootboek', 'read', 'avbk-companies-ledger', [$this, 'render_ledger']);
    }

    public function payroll_shortcode(): string {
        if (!is_user_logged_in()) {
            return '<p><a href="' . esc_url(wp_login_url(get_permalink())) . '">Log in voor de salarisadministratie</a>.</p>';
        }
        ob_start(); $this->render_payroll(); return ob_get_clean();
    }

    public function render_payroll(): void {
        if (!is_user_logged_in()) {
            return;
        }
        $companies = array_values(array_filter(AVBK_Companies::accessible(), fn($item) => AVBK_Company_Payroll::enabled((int) $item->id)));
        $company_id = (int) ($_GET['company_id'] ?? ($companies[0]->id ?? 0));
        $company = null;
        foreach ($companies as $item) {
            if ((int) $item->id === $company_id) {
                $company = $item;
            }
        }
        if (!$company) { echo '<p>Geen salarisadministratie beschikbaar voor deze administratie.</p>'; return; }
        $year = (int) ($_GET['book_year'] ?? wp_date('Y')); $quarter = 1;
        try { AVBK_Companies::period($year, 1); }
        catch (\RuntimeException $e) { echo '<p>Ongeldig boekjaar.</p>'; return; }
        $return_to = is_admin() ? admin_url('admin.php?page=avbk-companies-payroll') : get_permalink();
        $form_start = $this->form_renderer($company_id, $year, $quarter, $return_to);
        $notice = get_transient('avbk_company_notice_' . get_current_user_id());
        delete_transient('avbk_company_notice_' . get_current_user_id());
        require_once AVBK_PLUGIN_DIR . 'admin/company-salary.php';
        avbk_render_company_salary(compact('companies', 'company', 'company_id', 'form_start', 'notice', 'return_to', 'year'));
    }

    public function ledger_shortcode(): string {
        if (!is_user_logged_in()) {
            return '<p><a href="' . esc_url(wp_login_url(get_permalink())) . '">Log in voor het grootboek</a>.</p>';
        }
        ob_start(); $this->render_ledger(); return ob_get_clean();
    }

    public function render_ledger(): void {
        if (!is_user_logged_in()) {
            return;
        }
        $companies = array_values(array_filter(AVBK_Companies::accessible(), fn($item) => AVBK_Company_Features::enabled((int) $item->id, 'ledger')));
        $company_id = (int) ($_GET['company_id'] ?? ($companies[0]->id ?? 0));
        $company = null;
        foreach ($companies as $item) {
            if ((int) $item->id === $company_id) {
                $company = $item;
            }
        }
        if (!$company) { echo '<p>Geen grootboek beschikbaar voor deze administratie.</p>'; return; }
        $return_to = is_admin() ? admin_url('admin.php?page=avbk-companies-ledger') : get_permalink();
        $form_start = $this->form_renderer($company_id, (int) wp_date('Y'), 1, $return_to);
        $notice = get_transient('avbk_company_notice_' . get_current_user_id());
        delete_transient('avbk_company_notice_' . get_current_user_id());
        $accounts = AVBK_Company_Ledger::accounts($company_id);
        $entries = AVBK_Company_Ledger::entries($company_id);
        require_once AVBK_PLUGIN_DIR . 'admin/company-ledger.php';
        avbk_render_company_ledger(compact('accounts', 'companies', 'company', 'company_id', 'entries', 'form_start', 'notice', 'return_to'));
    }

    public function shortcode(): string {
        if (!is_user_logged_in()) {
            return '<p><a href="' . esc_url(wp_login_url(get_permalink())) . '">Log in voor de bedrijfsboekhouding</a>.</p>';
        }
        ob_start(); $this->render(); return ob_get_clean();
    }

    public function render(): void {
        if (!is_user_logged_in()) {
            return;
        }
        $companies = AVBK_Companies::accessible();
        $company_id = isset($_GET['company_id']) ? (int) $_GET['company_id'] : (int) ($companies[0]->id ?? 0);
        $company = null;
        foreach ($companies as $candidate) {
            if ((int) $candidate->id === $company_id) {
                $company = $candidate;
            }
        }
        if ($company_id && !$company) { echo '<p>Geen toegang tot deze administratie.</p>'; return; }
        $year = (int) ($_GET['book_year'] ?? wp_date('Y'));
        $quarter = (int) ($_GET['quarter'] ?? max(1, (int) ceil((int) wp_date('n') / 3) - 1));
        try { AVBK_Companies::period($year, $quarter); }
        catch (\RuntimeException $e) { echo '<p>Ongeldig boekjaar of kwartaal.</p>'; return; }
        $return_to = is_admin() ? admin_url('admin.php?page=avbk-companies') : get_permalink();
        $notice = get_transient('avbk_company_notice_' . get_current_user_id());
        delete_transient('avbk_company_notice_' . get_current_user_id());
        $transactions = $company ? AVBK_Companies::transactions($company_id, $year, $quarter) : [];
        $card_transactions = $company ? AVBK_Company_Cards::transactions($company_id, $year, $quarter) : [];
        $report = $company ? AVBK_Company_Report::get($company_id, $year, $quarter) : null;
        $report_stale = $report && ($report['transactions_hash'] !== AVBK_Company_Report::fingerprint($transactions)
            || ($report['cards_hash'] ?? '') !== AVBK_Company_Report::fingerprint($card_transactions));
        $form_start = $this->form_renderer($company_id, $year, $quarter, $return_to);
        require_once AVBK_PLUGIN_DIR . 'admin/companies.php';
        avbk_render_companies(compact('companies', 'company', 'company_id', 'form_start', 'notice', 'quarter', 'return_to', 'transactions', 'year', 'card_transactions', 'report', 'report_stale'));
    }

    private function form_renderer(int $company_id, int $year, int $quarter, string $return_to): \Closure {
        return function (string $operation, bool $upload = false, string $class = '') use ($company_id, $year, $quarter, $return_to) {
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="<?php echo esc_attr($class); ?>" <?php if ($upload) { echo 'enctype="multipart/form-data"';} ?>>
                <?php wp_nonce_field('avbk_company'); ?>
                <input type="hidden" name="action" value="avbk_company">
                <input type="hidden" name="operation" value="<?php echo esc_attr($operation); ?>">
                <input type="hidden" name="company_id" value="<?php echo esc_attr($company_id); ?>">
                <input type="hidden" name="book_year" value="<?php echo esc_attr($year); ?>">
                <input type="hidden" name="quarter" value="<?php echo esc_attr($quarter); ?>">
                <input type="hidden" name="return_to" value="<?php echo esc_url($return_to); ?>">
            <?php
        };
    }

    private function report_html(array $report, string $return_to): string {
        $company_id = $report['company_id']; $year = $report['year']; $quarter = $report['quarter'];
        $company = AVBK_Companies::company($company_id);
        $transactions = AVBK_Companies::transactions($company_id, $year, $quarter);
        $card_transactions = AVBK_Company_Cards::transactions($company_id, $year, $quarter);
        $report_stale = $report['transactions_hash'] !== AVBK_Company_Report::fingerprint($transactions)
            || $report['cards_hash'] !== AVBK_Company_Report::fingerprint($card_transactions);
        $form_start = $this->form_renderer($company_id, $year, $quarter, $return_to);
        ob_start();
        require_once AVBK_PLUGIN_DIR . 'admin/company-report.php';
        try { avbk_render_company_report(compact('card_transactions', 'company', 'company_id', 'form_start', 'quarter', 'report', 'report_stale', 'transactions', 'year')); return ob_get_contents(); }
        finally { ob_end_clean(); }
    }

    private function uploaded(string $field, array $extensions): array {
        return $this->validate_upload($_FILES[$field] ?? [], $extensions);
    }

    /**
     * Many invoices at once, each stored as an unlinked invoice and queued
     * for OCR. Every file is handled on its own: one bad file doesn't stop
     * the rest.
     *
     * @return array{0: string, 1: bool} the message and whether something failed
     */
    private function upload_invoice_batch(int $company_id): array {
        AVBK_Companies::company($company_id, 'import');
        $limits = AVBK_Company_Invoice_Inbox::limits();
        $files = self::statement_uploads($_FILES['invoices'] ?? [], $limits['files'], $limits['bytes']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- each file is validated by statement_uploads() and validate_upload(); handle() checked the nonce.
        $messages = []; $processed = 0; $failed = 0;
        $reference = 'Bulkupload ' . wp_date('Y-m-d') . ' · nog te koppelen';
        foreach ($files as $file) {
            $filename = sanitize_file_name($file['name']);
            try {
                [$path, $filename] = $this->validate_upload($file, ['pdf', 'jpg', 'jpeg', 'png', 'webp']);
                $document_id = AVBK_Company_Documents::add($company_id, 0, $reference, $path, $filename, true);
                AVBK_Company_Invoice_Inbox::queue($company_id, $document_id);
                $processed++;
            } catch (\Throwable $e) {
                $failed++;
                $messages[] = $filename . ': ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'Dit bestand kon niet worden opgeslagen.');
            }
        }
        $summary = sprintf('%d facturen opgeslagen; %d mislukt. Ze worden op de achtergrond gelezen; vernieuw de pagina over een paar minuten voor de koppelsuggesties.', $processed, $failed);
        if (count($files) >= (int) ini_get('max_file_uploads')) {
            $messages[] = sprintf('Let op: de server neemt maximaal %d bestanden per keer aan. Had je er meer gekozen, upload de rest dan opnieuw.', (int) ini_get('max_file_uploads'));
        }
        return [$messages ? $summary . "\n" . implode("\n", $messages) : $summary, $failed > 0];
    }

    /** Normalize PHP's single or multiple upload shape before reading any files. */
    /**
     * Stores the uploaded year-end documents of one kind and financial year.
     *
     * @return array{0: string, 1: bool} the notice and whether any file failed
     */
    private function upload_annual(int $company_id): array {
        AVBK_Companies::company($company_id, 'import');
        $kind = sanitize_key(wp_unslash($_POST['annual_kind'] ?? ''));
        if (!isset(AVBK_Company_Annual::KINDS[$kind])) {
            throw new AVBK_Company_Exception('Kies een geldige soort jaarstuk.');
        }
        $period = sanitize_text_field(wp_unslash($_POST['annual_year'] ?? ''));
        AVBK_Company_Annual::period($period);
        $reference = sanitize_text_field(wp_unslash($_POST['annual_reference'] ?? ''));
        if (mb_strlen($reference) > 1500) {
            throw new AVBK_Company_Exception('Gebruik maximaal 1500 tekens voor de herkomst.');
        }
        $messages = []; $processed = 0; $failed = 0;
        foreach (self::statement_uploads($_FILES['annual_documents'] ?? []) as $file) {
            $filename = sanitize_file_name($file['name']);
            try {
                [$path, $filename] = $this->validate_upload($file, ['pdf', 'jpg', 'jpeg', 'png', 'webp']);
                AVBK_Company_Documents::add($company_id, 0, $reference, $path, $filename, true, ['kind' => $kind, 'period' => $period]);
                $messages[] = $filename . ': privé opgeslagen of al aanwezig.';
                $processed++;
            } catch (\Throwable $e) {
                $failed++;
                avbk_log_failure('company annual upload', get_class($e), ['company' => $company_id, 'kind' => $kind]);
                $messages[] = $filename . ': ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'Dit bestand kon niet worden opgeslagen.');
            }
        }
        return [sprintf('%d jaarstukken verwerkt; %d mislukt.', $processed, $failed) . "\n" . implode("\n", $messages), $failed > 0];
    }

    public static function statement_uploads(array $input, int $max_files = 20, int $max_bytes = 20 * 1024 * 1024): array {
        if (!isset($input['name'])) {
            throw new AVBK_Company_Exception('Kies één of meer creditcardbestanden.');
        }
        $files = is_array($input['name']) ? self::upload_list($input) : [$input];
        if (!$files || count($files) > $max_files) {
            throw new AVBK_Company_Exception(esc_html(sprintf('Kies maximaal %d bestanden per upload.', $max_files)));
        }
        $total = 0;
        foreach ($files as $file) {
            if (!is_string($file['name'] ?? null) || !is_string($file['tmp_name'] ?? null) || !is_int($file['size'] ?? null)
                || $file['size'] < 0 || !is_int($file['error'] ?? null)) {
                throw new AVBK_Company_Exception('Ongeldige bestandsupload.');
            }
            $total += $file['size'];
        }
        if ($total > $max_bytes) {
            throw new AVBK_Company_Exception(esc_html(sprintf('Kies samen maximaal %d MB per upload.', (int) ($max_bytes / 1024 / 1024))));
        }
        return $files;
    }

    /** PHP's name[]/tmp_name[]/... arrays of a multiple upload as one array per file. */
    private static function upload_list(array $input): array {
        $files = [];
        foreach (array_keys($input['name']) as $index) {
            $file = [];
            foreach (['name', 'tmp_name', 'error', 'size'] as $key) {
                if (!isset($input[$key]) || !is_array($input[$key]) || !array_key_exists($index, $input[$key])) {
                    throw new AVBK_Company_Exception('De bestandsupload is onvolledig. Kies de bestanden opnieuw.');
                }
                $file[$key] = $input[$key][$index];
            }
            $files[] = $file;
        }
        return $files;
    }

    private function validate_upload(array $file, array $extensions): array {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name']) || ($file['size'] ?? 0) > 20 * 1024 * 1024) {
            throw new AVBK_Company_Exception('Kies een bestand van maximaal 20 MB.');
        }
        $name = sanitize_file_name(wp_unslash($file['name']));
        if (!in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $extensions, true)) {
            throw new AVBK_Company_Exception('Ongeldig bestandstype.');
        }
        return [avbk_uploaded_file_path($file['tmp_name']), $name];
    }

    public function download_document(): void {
        check_admin_referer('avbk_company_document');
        try {
            $doc = AVBK_Company_Documents::document((int) ($_GET['company_id'] ?? 0), (int) ($_GET['document_id'] ?? 0));
            $bytes = $doc->document_data ? base64_decode($doc->document_data, true) : false;
            if ($bytes === false) {
                throw new AVBK_Company_Exception('Deze factuur is een verwijzing zonder geüpload bestand.');
            }
        } catch (\RuntimeException $e) { wp_die(esc_html($e->getMessage()), '', ['response' => 403]); }
        nocache_headers();
        header('Content-Type: ' . $doc->mime_type);
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($doc->filename) . '"');
        header('X-Content-Type-Options: nosniff');
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- private binary download, after company access and nonce checks
        exit;
    }

    public function download_workbook(): void {
        check_admin_referer('avbk_company_workbook');
        try {
            $company_id = (int) ($_GET['company_id'] ?? 0); $year = (int) ($_GET['book_year'] ?? 0); $quarter = (int) ($_GET['quarter'] ?? 0);
            AVBK_Companies::company($company_id, 'export');
            $report = AVBK_Company_Report::get($company_id, $year, $quarter);
            if (!$report || empty($report['workbook_data'])) {
                throw new AVBK_Company_Exception('Werk de BTW-werkmap opnieuw bij om een download te maken.');
            }
            if ($report['transactions_hash'] !== AVBK_Company_Report::fingerprint(AVBK_Companies::transactions($company_id, $year, $quarter))
                || $report['cards_hash'] !== AVBK_Company_Report::fingerprint(AVBK_Company_Cards::transactions($company_id, $year, $quarter))) {
                throw new AVBK_Company_Exception('De bank- of creditcardgegevens zijn gewijzigd. Werk de werkmap eerst opnieuw bij.');
            }
            $bytes = base64_decode($report['workbook_data'], true);
            if ($bytes === false || strlen($bytes) > 3 * 1024 * 1024 || hash('sha256', $bytes) !== $report['workbook_hash']) {
                throw new AVBK_Company_Exception('De opgeslagen werkmap kon niet worden gecontroleerd.');
            }
        } catch (\RuntimeException $e) { wp_die(esc_html($e->getMessage()), '', ['response' => 403]); }
        nocache_headers();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($report['filename']) . '"');
        header('X-Content-Type-Options: nosniff');
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- verified private workbook after company access, freshness and nonce checks
        exit;
    }

    /** What a bank import did, for the notice after the upload. */
    public static function import_message(array $result): string {
        $message = sprintf('%d transacties toegevoegd; %d al aanwezig. ', $result['added'], $result['duplicates']);
        if ($result['outside_period']) {
            $message .= sprintf('%d transacties buiten het gekozen kwartaal overgeslagen. ', $result['outside_period']);
        }
        if ($result['payroll_linked']) {
            $message .= sprintf('%d loonheffingsbetalingen op betalingskenmerk aan hun belastingopgave gekoppeld. ', $result['payroll_linked']);
        }
        return $message . 'Werk nu het kwartaalwerkblad bij en controleer de BTW per factuur.';
    }

    public function handle(): void {
        check_admin_referer('avbk_company');
        if (!is_user_logged_in()) {
            wp_die('Geen toegang.', 403);
        }
        $company_id = (int) ($_POST['company_id'] ?? 0);
        $year = (int) ($_POST['book_year'] ?? 0); $quarter = (int) ($_POST['quarter'] ?? 0);
        $operation = sanitize_key(wp_unslash($_POST['operation'] ?? ''));
        $output = null; $notice_error = false;
        try {
            if ($operation === 'create') {
                $company_id = AVBK_Companies::create(sanitize_text_field(wp_unslash($_POST['company_name'] ?? '')), sanitize_text_field(wp_unslash($_POST['iban'] ?? '')), sanitize_text_field(wp_unslash($_POST['sheet_prefix'] ?? '')));
                $message = 'Administratie toegevoegd. Wijs hieronder de gebruikers toe.';
            } elseif ($operation === 'access') {
                AVBK_Companies::company($company_id, 'access');
                $user = get_user_by('email', sanitize_email(wp_unslash($_POST['email'] ?? '')));
                if (!$user) {
                    throw new AVBK_Company_Exception('Geen WordPress-account met dit e-mailadres. Laat de sitebeheerder eerst een account aanmaken.');
                }
                AVBK_Companies::set_access($company_id, (int) $user->ID, sanitize_key(wp_unslash($_POST['role'] ?? '')));
                $message = 'Bedrijfstoegang bijgewerkt.';
            } elseif ($operation === 'payroll_automation') {
                AVBK_Companies::company($company_id, 'access');
                $settings = AVBK_Company_Payroll_Automation::settings($company_id);
                if (!$settings) {
                    throw new AVBK_Company_Exception('De maandelijkse verwerking is nog niet ingesteld.');
                }
                $settings['enabled'] = ($_POST['automation_enabled'] ?? '') === '1';
                update_option('avbk_payroll_automation_' . $company_id, $settings, false);
                $message = $settings['enabled'] ? 'Maandelijkse salarisverwerking geactiveerd.' : 'Maandelijkse salarisverwerking gepauzeerd.';
            } elseif ($operation === 'company_features') {
                AVBK_Company_Features::save($company_id, ['creditcard' => ($_POST['feature_creditcard'] ?? '') === '1', 'payroll' => ($_POST['feature_payroll'] ?? '') === '1', 'loans' => ($_POST['feature_loans'] ?? '') === '1', 'ledger' => ($_POST['feature_ledger'] ?? '') === '1']);
                $message = 'Bedrijfsinstellingen opgeslagen.';
            } elseif ($operation === 'payroll_settings') {
                AVBK_Company_Payroll::configure($company_id, ($_POST['payroll_enabled'] ?? '') === '1');
                $message = 'Instelling loonadministratie opgeslagen.';
            } elseif ($operation === 'payroll_upload') {
                AVBK_Companies::company($company_id, 'import');
                if (!AVBK_Company_Payroll::enabled($company_id)) {
                    throw new AVBK_Company_Exception('Loonadministratie is niet ingeschakeld voor dit bedrijf.');
                }
                $kind = sanitize_key(wp_unslash($_POST['payroll_kind'] ?? ''));
                if (!isset(AVBK_Company_Payroll::KINDS[$kind])) {
                    throw new AVBK_Company_Exception('Kies een geldige documentsoort.');
                }
                $period = sanitize_text_field(wp_unslash($_POST['payroll_period'] ?? ''));
                AVBK_Company_Payroll::period($period);
                if (substr($period, 0, 4) !== (string) $year) {
                    throw new AVBK_Company_Exception('Kies een maand uit het geselecteerde boekjaar.');
                }
                $reference = sanitize_text_field(wp_unslash($_POST['payroll_reference'] ?? ''));
                if (mb_strlen($reference) > 1500) {
                    throw new AVBK_Company_Exception('Gebruik maximaal 1500 tekens voor de toelichting.');
                }
                $files = self::statement_uploads($_FILES['payroll_documents'] ?? []);
                $messages = []; $processed = 0; $failed = 0;
                foreach ($files as $file) {
                    $filename = sanitize_file_name($file['name']);
                    try {
                        [$path, $filename] = $this->validate_upload($file, ['pdf', 'jpg', 'jpeg', 'png', 'webp']);
                        AVBK_Company_Documents::add($company_id, 0, $reference, $path, $filename, true, ['kind' => $kind, 'period' => $period]);
                        $messages[] = $filename . ': privé opgeslagen of al aanwezig.';
                        $processed++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $messages[] = $filename . ': ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'Dit bestand kon niet worden opgeslagen.');
                    }
                }
                $notice_error = $failed > 0;
                $message = sprintf('%d loondocumenten verwerkt; %d mislukt.', $processed, $failed) . "\n" . implode("\n", $messages);
            } elseif ($operation === 'annual_upload') {
                [$message, $notice_error] = $this->upload_annual($company_id);
            } elseif ($operation === 'payroll_tax_reference') {
                AVBK_Company_Payroll::set_tax_details($company_id, (int) ($_POST['document_id'] ?? 0), sanitize_text_field(wp_unslash($_POST['payment_reference'] ?? '')));
                $message = 'Betalingskenmerk opgeslagen.';
            } elseif ($operation === 'card_account') {
                AVBK_Company_Cards::link($company_id, sanitize_text_field(wp_unslash($_POST['card_account'] ?? '')));
                $message = 'Creditcardaccount gekoppeld aan deze administratie.';
            } elseif ($operation === 'card_import') {
                AVBK_Companies::company($company_id, 'import');
                if (!AVBK_Company_Features::enabled($company_id, 'creditcard')) {
                    throw new AVBK_Company_Exception('Creditcard is uitgeschakeld voor deze administratie.');
                }
                $files = self::statement_uploads($_FILES['card_statement'] ?? []);
                $messages = []; $processed = 0; $failed = 0;
                foreach ($files as $file) {
                    $filename = sanitize_file_name($file['name']);
                    try {
                        [$path, $filename] = $this->validate_upload($file, ['pdf', 'csv', 'xlsx']);
                        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf') {
                            AVBK_Company_Documents::add($company_id, 0, 'Creditcardafschrift ' . $year . ' Q' . $quarter . ' — nog uit te werken; geen transacties geïmporteerd', $path, $filename, true);
                            $messages[] = $filename . ': PDF privé opgeslagen of al aanwezig. Aankoopregels en BTW nog uit te werken.';
                        } else {
                            $result = AVBK_Company_Cards::import($company_id, $path, $filename, $year, $quarter);
                            $messages[] = $filename . ': ' . sprintf('%d transacties toegevoegd; %d al aanwezig; %d buiten dit kwartaal en %d van andere accounts overgeslagen.', $result['added'], $result['duplicates'], $result['outside_period'], $result['outside_account']);
                        }
                        $processed++;
                    } catch (\Throwable $e) {
                        $failed++;
                        $messages[] = $filename . ': ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'Dit bestand kon niet worden verwerkt.');
                    }
                }
                $notice_error = $failed > 0;
                $message = sprintf('%d bestanden verwerkt; %d mislukt. Elk bestand wordt afzonderlijk verwerkt.', $processed, $failed) . "\n" . implode("\n", $messages);
            } elseif ($operation === 'invoice') {
                AVBK_Companies::company($company_id, 'import');
                $path = ''; $filename = '';
                if (isset($_FILES['invoice']) && ($_FILES['invoice']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    [$path, $filename] = $this->uploaded('invoice', ['pdf', 'jpg', 'jpeg', 'png', 'webp']);
                }
                AVBK_Company_Documents::add($company_id, (int) ($_POST['transaction_id'] ?? 0), sanitize_text_field(wp_unslash($_POST['invoice_reference'] ?? '')), $path, $filename, false, [], [
                    'invoice_date' => sanitize_text_field(wp_unslash($_POST['invoice_date'] ?? '')),
                    'due_date' => sanitize_text_field(wp_unslash($_POST['due_date'] ?? '')),
                    'amount_total' => sanitize_text_field(wp_unslash($_POST['amount_total'] ?? '')),
                ]);
                $message = 'Factuur toegevoegd. De BTW-behandeling moet nog worden gecontroleerd.';
            } elseif ($operation === 'invoice_mark_paid') {
                AVBK_Company_Documents::mark_paid($company_id, (int) ($_POST['document_id'] ?? 0), sanitize_text_field(wp_unslash($_POST['paid_date'] ?? '')));
                $message = 'Factuur gemarkeerd als betaald.';
            } elseif ($operation === 'invoice_mark_unpaid') {
                AVBK_Company_Documents::mark_unpaid($company_id, (int) ($_POST['document_id'] ?? 0));
                $message = 'Factuur weer als openstaand gemarkeerd.';
            } elseif ($operation === 'invoice_link') {
                AVBK_Company_Documents::link($company_id, (int) ($_POST['document_id'] ?? 0), (int) ($_POST['transaction_id'] ?? 0));
                $message = 'Factuur gekoppeld aan de banktransactie.';
            } elseif ($operation === 'invoice_batch') {
                [$message, $notice_error] = $this->upload_invoice_batch($company_id);
            } elseif ($operation === 'invoice_inbox_link') {
                AVBK_Company_Invoice_Inbox::link($company_id, (int) ($_POST['document_id'] ?? 0), (int) ($_POST['transaction_id'] ?? 0));
                $message = 'Factuur gekoppeld aan de banktransactie.';
            } elseif ($operation === 'invoice_inbox_details') {
                AVBK_Company_Invoice_Inbox::update_details($company_id, (int) ($_POST['document_id'] ?? 0), sanitize_text_field(wp_unslash($_POST['invoice_date'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['amount_total'] ?? '')), sanitize_text_field(wp_unslash($_POST['supplier'] ?? '')));
                $message = 'Factuurgegevens opgeslagen; de koppelsuggestie is opnieuw gezocht.';
            } elseif ($operation === 'invoice_inbox_retry') {
                AVBK_Company_Invoice_Inbox::retry($company_id, (int) ($_POST['document_id'] ?? 0));
                $message = 'De factuur wordt opnieuw gelezen.';
            } elseif ($operation === 'ledger_seed_accounts') {
                $added = AVBK_Company_Ledger::seed_default_accounts($company_id);
                $message = sprintf('%d standaardrekeningen toegevoegd.', $added);
            } elseif ($operation === 'ledger_add_account') {
                AVBK_Company_Ledger::add_account($company_id,
                    sanitize_text_field(wp_unslash($_POST['account_code'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['account_name'] ?? '')),
                    sanitize_key(wp_unslash($_POST['account_type'] ?? '')));
                $message = 'Grootboekrekening toegevoegd.';
            } elseif ($operation === 'ledger_deactivate_account') {
                AVBK_Company_Ledger::deactivate_account($company_id, (int) ($_POST['account_id'] ?? 0));
                $message = 'Grootboekrekening gedeactiveerd.';
            } elseif ($operation === 'ledger_entry') {
                $account_ids = (array) ($_POST['line_account_id'] ?? []);
                $debits = (array) ($_POST['line_debit'] ?? []);
                $credits = (array) ($_POST['line_credit'] ?? []);
                $notes = (array) ($_POST['line_note'] ?? []);
                $lines = [];
                foreach ($account_ids as $i => $account_id) {
                    $debit = sanitize_text_field(wp_unslash($debits[$i] ?? ''));
                    $credit = sanitize_text_field(wp_unslash($credits[$i] ?? ''));
                    if ((string) $account_id === '' && $debit === '' && $credit === '') {
                        continue;
                    }
                    $lines[] = ['account_id' => (int) $account_id, 'debit' => $debit, 'credit' => $credit, 'note' => sanitize_text_field(wp_unslash($notes[$i] ?? ''))];
                }
                AVBK_Company_Ledger::add_entry($company_id,
                    sanitize_text_field(wp_unslash($_POST['entry_date'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['entry_description'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['entry_reference'] ?? '')),
                    $lines);
                $message = 'Boeking opgeslagen.';
            } elseif ($operation === 'ledger_void') {
                AVBK_Company_Ledger::void_entry($company_id, (int) ($_POST['entry_id'] ?? 0), sanitize_text_field(wp_unslash($_POST['void_reason'] ?? '')));
                $message = 'Boeking teruggedraaid.';
            } elseif ($operation === 'import') {
                AVBK_Companies::company($company_id, 'import');
                [$path, $filename] = $this->uploaded('bank_export', ['csv', 'xlsx']);
                $message = self::import_message(AVBK_Companies::import($company_id, $path, $filename, $year, $quarter));
            } elseif ($operation === 'review') {
                $report = AVBK_Company_Review::save($company_id, $year, $quarter,
                    sanitize_text_field(wp_unslash($_POST['workbook_hash'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['review_key'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['vat_code'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['fixed_vat'] ?? '')),
                    sanitize_key(wp_unslash($_POST['review_state'] ?? '')),
                    sanitize_text_field(wp_unslash($_POST['review_note'] ?? '')));
                $message = 'BTW-controle opgeslagen. De totalen en download zijn bijgewerkt.';
                if (($_SERVER['HTTP_X_AVBK_REVIEW'] ?? '') === '1') {
                    $return_to = wp_validate_redirect(esc_url_raw(wp_unslash($_POST['return_to'] ?? '')), admin_url('admin.php?page=avbk-companies'));
                    wp_send_json_success(['html' => $this->report_html($report, $return_to)]);
                }
            } elseif ($operation === 'export') {
                AVBK_Companies::company($company_id, 'import');
                $company = AVBK_Companies::company($company_id, 'export');
                $previous = AVBK_Company_Report::get($company_id, $year, $quarter);
                [$path] = $this->uploaded('workbook', ['xlsx']);
                $output = wp_tempnam('avbk-company-workbook.xlsx');
                if (!$output) {
                    throw new AVBK_Company_Exception('Kan geen tijdelijke werkmap maken.');
                }
                $transactions = AVBK_Companies::transactions($company_id, $year, $quarter);
                $cards = AVBK_Company_Cards::transactions($company_id, $year, $quarter);
                AVBK_Company_Workbook::update($path, $output, $company, $transactions, $year, $quarter, $cards, $previous['reviews'] ?? []);
                $report = AVBK_Company_Report::build($output, $company, $transactions, $year, $quarter, $year . ' BTW-' . $company->sheet_prefix . '-Q' . $quarter . '.xlsx', $cards);
                $report['reviews'] = $previous['reviews'] ?? [];
                $report['review_log'] = $previous['review_log'] ?? [];
                AVBK_Company_Report::save($report, $previous, $previous === null);
                nocache_headers();
                header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
                header('Content-Disposition: attachment; filename="' . sanitize_file_name($year . ' BTW-' . $company->sheet_prefix . '-Q' . $quarter . '.xlsx') . '"');
                header('X-Content-Type-Options: nosniff');
                readfile($output); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- stream a private generated download
                wp_delete_file($output); exit;
            } else {
                throw new AVBK_Company_Exception('Onbekende actie.');
            }
            set_transient('avbk_company_notice_' . get_current_user_id(), ['error' => $notice_error, 'message' => $message], 120);
        } catch (\Throwable $e) {
            if ($output) {
                wp_delete_file($output);
            }
            $message = $e instanceof \RuntimeException ? $e->getMessage() : 'De bewerking is mislukt. Controleer het bestand en probeer opnieuw.';
            if ($operation === 'export' && ($_SERVER['HTTP_X_AVBK_DOWNLOAD'] ?? '') === '1') {
                avbk_send_json_error(['message' => $message], 400);
            }
            if ($operation === 'review' && ($_SERVER['HTTP_X_AVBK_REVIEW'] ?? '') === '1') {
                avbk_send_json_error(['message' => $message], 400);
            }
            set_transient('avbk_company_notice_' . get_current_user_id(), ['error' => true, 'message' => $message], 120);
        }
        $return_to = wp_validate_redirect(esc_url_raw(wp_unslash($_POST['return_to'] ?? '')), admin_url('admin.php?page=avbk-companies'));
        $args = ['company_id' => $company_id];
        if ($year >= 2000 && $year <= 2100 && $quarter >= 1 && $quarter <= 4) {
            $args += ['book_year' => $year, 'quarter' => $quarter];
        }
        $anchor = in_array($operation, ['review', 'invoice_link'], true) ? '#avbk-company-result' : (str_starts_with($operation, 'payroll_') ? '#avbk-company-payroll' : '');
        wp_safe_redirect(add_query_arg($args, $return_to) . $anchor); exit;
    }
}
