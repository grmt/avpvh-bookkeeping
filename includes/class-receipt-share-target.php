<?php
defined('ABSPATH') || exit;

/**
 * Web Share Target for the declaration form (Android / Chrome PWA).
 *
 * Serves a Web App Manifest with a share_target pointing at the declaration
 * page and a small root-scoped service worker that catches shared receipt
 * photos/PDFs in Cache Storage before redirecting to the form. That way the
 * shared files survive a WordPress login redirect and reuse the form's normal
 * nonce-protected draft upload and OCR flow.
 */
class AVBK_Receipt_Share_Target implements AVBK_Component {

    public const MANIFEST_QUERY_VAR = 'avbk_receipt_manifest';
    public const SW_QUERY_VAR = 'avbk_receipt_sw';
    public const SHARE_QUERY_VAR = 'avbk_share_target';

    public function register(): void {
        add_filter('query_vars', [$this, 'register_query_vars']);
        add_action('wp_head', [$this, 'render_manifest_link']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('template_redirect', [$this, 'handle_endpoints'], 1);
    }

    /** @param string[] $vars */
    public function register_query_vars(array $vars): array {
        $vars[] = self::MANIFEST_QUERY_VAR;
        $vars[] = self::SW_QUERY_VAR;
        $vars[] = self::SHARE_QUERY_VAR;
        return $vars;
    }

    public static function manifest_url(): string {
        return add_query_arg(self::MANIFEST_QUERY_VAR, '1', home_url('/'));
    }

    public static function sw_url(): string {
        return add_query_arg(self::SW_QUERY_VAR, '1', home_url('/'));
    }

    public static function scope(): string {
        $path = (string) (wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/');
        return str_replace(["\r", "\n"], '', trailingslashit($path));
    }

    /** Accepted MIME types and extensions for share_target.params.files, mirroring AVBK_Reimbursements::ALLOWED_MIMES. */
    public static function accepted_types(): array {
        $accept = [];
        foreach (AVBK_Reimbursements::ALLOWED_MIMES as $mime => $exts) {
            $accept[] = $mime;
            foreach ($exts as $ext) {
                $accept[] = '.' . $ext;
            }
        }
        return $accept;
    }

    /** Builds the Web App Manifest structure. */
    public static function manifest_data(): array {
        $start_path = (string) (wp_parse_url(AVBK_Reimbursements::page_url(), PHP_URL_PATH) ?: AVBK_Reimbursements::PAGE_PATH);
        $action = add_query_arg(self::SHARE_QUERY_VAR, '1', $start_path);
        $site_name = trim((string) get_bloginfo('name'));

        return [
            'id'           => self::scope(),
            'name'         => $site_name !== '' ? $site_name : 'AV Philips van Horne',
            'short_name'   => 'AV-PvH',
            'start_url'    => $start_path,
            'scope'        => self::scope(),
            'display'      => 'standalone',
            'icons'        => self::manifest_icons(),
            'share_target' => [
                'action'  => $action,
                'method'  => 'POST',
                'enctype' => 'multipart/form-data',
                'params'  => [
                    'files' => [
                        [
                            'name'   => 'receipt',
                            'accept' => self::accepted_types(),
                        ],
                    ],
                ],
            ],
        ];
    }

    /** Normalizes the WordPress site icon into manifest icon entries with matching scheme. */
    private static function manifest_icons(): array {
        $scheme = (string) (wp_parse_url(home_url('/'), PHP_URL_SCHEME) ?: '');
        $icon_512 = self::normalize_icon_url((string) get_site_icon_url(512), $scheme);
        $icon_192 = self::normalize_icon_url((string) get_site_icon_url(192), $scheme);

        $icons = [];
        if ($icon_192 !== '' && $icon_192 !== $icon_512) {
            $icons[] = self::icon_entry($icon_192, '192x192');
        }
        if ($icon_512 !== '') {
            $icons[] = self::icon_entry($icon_512, '512x512');
        }
        return $icons;
    }

    private static function normalize_icon_url(string $url, string $scheme): string {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if ($scheme === 'https' && str_starts_with($url, 'http://')) {
            return 'https://' . substr($url, 7);
        }
        return $url;
    }

    private static function icon_entry(string $url, string $sizes): array {
        $ext = strtolower((string) pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        $types = [
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
        ];
        return [
            'src'     => $url,
            'sizes'   => $sizes,
            'type'    => $types[$ext] ?? 'image/png',
            'purpose' => 'any',
        ];
    }

    public function render_manifest_link(): void {
        if (!is_user_logged_in()) {
            return;
        }
        echo '<link rel="manifest" href="' . esc_url(self::manifest_url())
            . '" data-avbk-sw="' . esc_url(self::sw_url())
            . '" data-avbk-scope="' . esc_attr(self::scope())
            . '" data-avbk-share-page="' . esc_url(AVBK_Reimbursements::page_url()) . '">' . "\n";
    }

    public function enqueue_assets(): void {
        if (!is_user_logged_in()) {
            return;
        }
        wp_enqueue_script(
            'avbk-receipt-share-register',
            AVBK_PLUGIN_URL . 'assets/receipt-share-register.js',
            [],
            avbk_asset_version('assets/receipt-share-register.js'),
            true
        );
    }

    public function handle_endpoints(): void {
        if ((string) get_query_var(self::MANIFEST_QUERY_VAR) === '1') {
            status_header(200);
            $this->send_header('Content-Type: application/manifest+json; charset=utf-8');
            $this->send_header('X-Content-Type-Options: nosniff');
            $this->send_header('Cache-Control: public, max-age=3600');
            echo wp_json_encode(self::manifest_data()); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response for application/manifest+json endpoint.
            $this->terminate();
            return;
        }

        if ((string) get_query_var(self::SW_QUERY_VAR) === '1') {
            status_header(200);
            $this->send_header('Content-Type: application/javascript; charset=utf-8');
            $this->send_header('X-Content-Type-Options: nosniff');
            $this->send_header('Service-Worker-Allowed: ' . self::scope());
            $this->send_header('Cache-Control: no-cache');
            echo self::service_worker_source(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static service worker JS file shipped with the plugin.
            $this->terminate();
            return;
        }

        // Fallback if a share_target request ever reaches PHP without the SW:
        // redirect safely to the declaration page without mutating server state.
        if ((string) get_query_var(self::SHARE_QUERY_VAR) === '1') {
            wp_safe_redirect(AVBK_Reimbursements::page_url());
            $this->terminate();
        }
    }

    public static function service_worker_source(): string {
        $path = AVBK_PLUGIN_DIR . 'assets/receipt-share-sw.js';
        return file_exists($path) ? (string) file_get_contents($path) : '';
    }

    protected function send_header(string $header): void {
        header($header);
    }

    protected function terminate(): void {
        exit;
    }
}
