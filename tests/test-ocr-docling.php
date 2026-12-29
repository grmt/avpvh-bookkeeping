<?php
/** Tests for the docling route in AVBK_OCR, with WordPress functions stubbed. Fictional data only. */
define('ABSPATH', __DIR__ . '/');

$options = [];
$requests = [];
$reply = null;
function get_option($name, $default = false) { global $options; return $options[$name] ?? $default; }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
class WP_Error {}
function wp_remote_post($url, $args) { global $requests, $reply; $requests[] = [$url, $args]; return $reply; }
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function get_transient($name) { return $GLOBALS['token'] ?? false; }
function wp_json_encode($data) { return json_encode($data); }

require_once dirname(__DIR__) . '/includes/class-ocr.php';

$failures = 0;
function check(bool $ok, string $label): void { global $failures; echo ($ok ? 'PASS' : 'FAIL') . ": $label\n"; if (!$ok) $failures++; }

check(AVBK_OCR::docling_url() === null && !AVBK_OCR::available(), 'nothing configured: OCR not available');
$options['avbk_docling_url'] = 'not a url';
check(AVBK_OCR::docling_url() === null, 'an invalid docling URL is ignored');
$options['avbk_docling_url'] = ' http://docling-serve:5001/ ';
check(AVBK_OCR::docling_url() === 'http://docling-serve:5001' && AVBK_OCR::available(), 'docling URL trimmed, trailing slash removed, OCR available');

$file = tempnam(sys_get_temp_dir(), 'avbk-ocr');
file_put_contents($file, "%PDF-1.4 fictional");
$reply = ['code' => 200, 'body' => json_encode(['document' => ['text_content' => "Voorbeeld B.V.\nTotaal 12,00"], 'status' => 'success'])];
$text = AVBK_OCR::extract_text($file, 77);
[$url, $args] = end($requests);
check($text === "Voorbeeld B.V.\nTotaal 12,00", 'text_content from the docling reply');
check($url === 'http://docling-serve:5001/v1/convert/file' && $args['timeout'] === 77, 'posted to /v1/convert/file with the given timeout');
check(str_contains($args['body'], 'name="files"; filename="' . basename($file) . '"') && str_contains($args['body'], '%PDF-1.4 fictional') && str_contains($args['body'], "name=\"to_formats\"\r\n\r\ntext\r\n"), 'multipart body holds the file and asks for text');
$langs = preg_match_all('/name="ocr_lang"\r\n\r\n(\w+)\r\n/', $args['body'], $lm) ? $lm[1] : [];
check($langs === ['nl', 'en', 'fr', 'de'], 'docling reads Dutch, English, French and German');
check(preg_match('/boundary=(\S+)/', $args['headers']['Content-Type'], $m) === 1 && str_ends_with($args['body'], "--{$m[1]}--\r\n"), 'body closes with the boundary from the header');

$reply = ['code' => 500, 'body' => 'error'];
check(AVBK_OCR::extract_text($file) === null, 'a docling error gives null, not an exception');
$reply = new WP_Error();
check(AVBK_OCR::extract_text($file) === null, 'a connection failure gives null');
check(AVBK_OCR::extract_text($file . '-missing') === null, 'a missing file gives null without a request');

// Choosing an engine for one receipt.
check(AVBK_OCR::engines() === ['docling' => 'Docling (eigen server)'], 'only docling configured: one engine');
$before = count($requests);
check(AVBK_OCR::extract_text($file, 30, 'google') === null && count($requests) === $before, 'an engine that is not configured is not tried, and docling is not used instead');
$options['avbk_gcp_service_account_json'] = json_encode(['private_key' => 'fictional', 'client_email' => 'ocr@example.test']);
check(array_keys(AVBK_OCR::engines()) === ['docling', 'google'], 'both configured: docling first, then Google');
$reply = ['code' => 200, 'body' => json_encode(['document' => ['text_content' => 'Docling text']])];
check(AVBK_OCR::extract_text($file, 30, 'docling') === 'Docling text', 'docling chosen: docling reads it');
$GLOBALS['token'] = 'fictional-token';
$reply = ['code' => 200, 'body' => json_encode(['document' => ['text' => 'Google text']])];
check(AVBK_OCR::extract_text($file, 30, 'google') === 'Google text' && str_contains((string) end($requests)[0], 'documentai.googleapis.com'), 'Google chosen: Google reads it, docling is skipped');
unset($GLOBALS['token']);
$GLOBALS['token'] = 'fictional-token';
$reply = new WP_Error();
check(AVBK_OCR::extract_text($file, 30, 'google') === null, 'Google unreachable: null');
unset($GLOBALS['token']);
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($key, $pem);
$options['avbk_gcp_service_account_json'] = json_encode(['private_key' => $pem, 'client_email' => 'ocr@example.test']);
$reply = ['code' => 200, 'body' => '{}'];
$before = count($requests);
check(AVBK_OCR::extract_text($file, 30, 'google') === null && count($requests) === $before + 1 && str_contains((string) end($requests)[0], 'oauth2.googleapis.com'), 'no Google token: null, after only the token request');
unset($options['avbk_gcp_service_account_json']);

// Suggestions to pick from.
$candidates = AVBK_OCR::candidates("Bakkerij Voorbeeld\nDorpsstraat 1\n01-08-2026 10:12\nBrood 3,50\nTaart 8,30\nTotaal 11,80\nBetaald 11,80\n02-08-2026");
check($candidates['amounts'] === [11.8, 8.3, 3.5], 'amounts largest first, each once');
check($candidates['dates'] === ['2026-08-01', '2026-08-02'], 'dates in order of appearance');
check($candidates['stores'] === ['Bakkerij Voorbeeld', 'Dorpsstraat 1', 'Brood 3,50', 'Taart 8,30', 'Totaal 11,80'], 'the first five text lines as shop candidates');
check(AVBK_OCR::candidates('') === ['amounts' => [], 'dates' => [], 'stores' => []], 'no text: no suggestions');

// The best guesses that pre-fill a row.
$receipt = "Bakkerij Voorbeeld\nDorpsstraat 1\n01-08-2026 10:12\nBrood 3,50\nTaart 8,30\nTotaal 11,80";
check(AVBK_OCR::guess_total($receipt) === 11.8 && AVBK_OCR::guess_total("Brood 3,50\nTaart 8,30") === 8.3 && AVBK_OCR::guess_total('geen bedrag') === null, 'total: the Totaal line, else the largest amount');
// Receipts from abroad (fictional shops), and totals that aren't the amount paid.
$fr = "Boulangerie Exemple\nRue de la Gare 1, Luxembourg\n29/12/2026 09:41\nPain 3,20\nCroissant x2 2,60\nTotal HT 4,96\nTVA 17% 0,84\nTotal TTC 5,80\nEspèces 10,00\nRendu 4,20";
check(AVBK_OCR::guess_total($fr) === 5.8 && AVBK_OCR::guess_date($fr) === '2026-12-29' && AVBK_OCR::guess_store($fr) === 'Boulangerie Exemple', 'French receipt: Total TTC, not Total HT or the cash handed over; date and shop');
check(AVBK_OCR::guess_total("Sous-total 12,00\nRemise -2,00\nNet à payer 10,00") === 10.0, 'French: net à payer, not the sous-total before the discount');
$de = "Bäckerei Beispiel\n29.12.2026\nBrötchen 1,20\nKuchen 4,50\nZwischensumme 5,70\nRabatt -0,70\nSUMME EUR 5,00\nGegeben BAR 20,00\nRückgeld 15,00\nMwSt 7% 0,33";
check(AVBK_OCR::guess_total($de) === 5.0 && AVBK_OCR::guess_date($de) === '2026-12-29', 'German receipt: Summe, not the Zwischensumme or the cash given; date');
check(AVBK_OCR::guess_total("Subtotaal 15,00\nKorting 3,00\nTotaal 12,00\nTotaal BTW 1,00\nPin 12,00") === 12.0, 'Dutch: subtotal skipped, and the total with VAT, not the VAT total');
check(AVBK_OCR::guess_total("Totaal excl. BTW 10,00\nBTW 21% 2,10\nTe betalen 12,10") === 12.1, 'Dutch: te betalen, not the total without VAT');
// Layouts from real receipts (receipt-ocr-benchmark), with fictional shops and amounts.
check(AVBK_OCR::guess_total("Marché Exemple\nLU 123.456.78\nPain 2,50\nA payer\nCarte Paiement/Karten\n12,40\nMontant EUR 12,40") === 12.4, 'label and amount on separate lines; the 456.78 in a VAT number is no amount');
check(AVBK_OCR::guess_total("Pommes 3,00\nPoires 9,00\nTOTAL 12,00\nREDUCTION -1,50\nTOTAL 10,50\nCARTE BANCAIRE 10,50\nTotal-EFT EUR: 10,50") === 10.5, 'a total before the discount loses to the amount on the total, the card slip and the EFT line');
check(AVBK_OCR::guess_total("Réduction de prix total 2,60\nA payer 20,00\nAvec Plus 2,60 € épargné\n2,60") === 20.0, 'a discount line naming the total is no candidate, however often its amount repeats');
check(AVBK_OCR::guess_store($receipt) === 'Bakkerij Voorbeeld' && AVBK_OCR::guess_store("12\n--") === null, 'shop: the first line with text');
check(AVBK_OCR::guess_date($receipt) === '2026-08-01' && AVBK_OCR::guess_date('03.08.26') === '2026-08-03' && AVBK_OCR::guess_date('2026-08-03') === '2026-08-03' && AVBK_OCR::guess_date('03.08 2026 07:29') === '2026-08-03' && AVBK_OCR::guess_date('Tel. 26 10 35 35') === null && AVBK_OCR::guess_date('31-02-2026') === null, 'date: the first valid date, also two-digit years and when OCR drops a separator before a 4-digit year');

unlink($file);
exit($failures ? 1 : 0);
