<?php
/**
 * T-shirt order form: the e-mail check, the single sign-on reset link and
 * whom to contact when there is no QR code. Fictional data only.
 */
require __DIR__ . '/fixtures/order-forms.php';

reset_test_env();
$tshirt = new AVBK_Tshirt_Order();
$tshirt->register();

// The e-mail check result on the form: an active account gets the single sign-on reset link.
$_GET = ['email_check' => 'already_active', 'checked_email' => 'anna@example.test'];
$html = $tshirt->render();
$_GET = [];
check(str_contains($html, 'Dit e-mailadres is bekend en je account is al actief.'), 'Active account notice on the T-shirt form');
check(str_contains($html, 'https://auth.example.test/reset-password/step1?username=anna'), 'Active account: reset link on the single sign-on site');
check(str_contains($html, 'data-auth-origin="https://auth.example.test"'), 'The form passes the single sign-on site to the link check');

// The e-mail check itself, for a member who has logged in before.
$GLOBALS['members'][1]->wp_user_id = 99;
$_POST = [
    'action'      => 'avbk_check_tshirt_email',
    '_wpnonce'    => 'test-nonce',
    'check_email' => 'anna@example.test',
    'page_url'    => 'https://example.test/tshirt/',
];
try {
    $tshirt->handle_check_email();
    check(false, 'Expected a redirect after the e-mail check');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'email_check=already_active'), 'Active member redirects with email_check=already_active');
}
$_POST = [];

// A confirmed order without a QR code: whom to contact to pay.
$created = AVBK_DB::create_order([
    'order_type'   => 'tshirt',
    'first_name'   => 'Anna',
    'last_name'    => 'Dijk',
    'email'        => 'anna@example.test',
    'quantity'     => 1,
    'unit_price'   => 20.0,
    'total_amount' => 20.0,
]);
$GLOBALS['qr_unavailable'] = true;
$_GET = ['tshirt_token' => $created['token']];
$html = $tshirt->render();
$_GET = [];
$GLOBALS['qr_unavailable'] = false;
check(str_contains($html, 'Bedrag: &euro; 20,00'), 'The confirmation shows the amount');
check(preg_match('/Neem contact op met de penningmeester \([^)]+@[^)]+\) voor betalingsinstructies\./', $html) === 1, 'Without a QR code the confirmation names the penningmeester to contact');

echo "\nAll T-shirt order tests passed cleanly!\n";
