<?php
/**
 * Standalone regression checks for the anniversary book ordering flow.
 * No real names in tests or test data (see AGENTS.md).
 */
require __DIR__ . '/fixtures/order-forms.php';

// -------------------------------------------------------------------------
// Test Suite
// -------------------------------------------------------------------------
reset_test_env();

// 1. Order creation
$created = AVBK_DB::create_book_order([
    'first_name' => 'Bram',
    'suffix' => '',
    'last_name' => 'Bakker',
    'email' => 'bram@example.test',
    'phone' => '0698765432',
    'street' => 'Kerkstraat',
    'house_number' => '10',
    'postal_code' => '1234 AB',
    'city' => 'Dorp',
    'country' => 'Nederland',
    'quantity' => 2,
    'unit_price' => 35.00,
    'total_amount' => 70.00,
    'attend_presentation' => 1,
    'keep_updated' => 1,
    'status' => 'pending_confirmation',
]);

check(!empty($created['id']), 'Order created with numeric ID');
check(strlen($created['token']) === 43, 'Order created with 43-character token');

$order = AVBK_DB::get_book_order($created['id']);
check($order !== null && $order->first_name === 'Bram', 'Order fetched by ID matches name');
check((int) $order->quantity === 2, 'Quantity stored accurately as 2');
check((float) $order->total_amount === 70.00, 'Total amount stored accurately as 70.00');
check((int) $order->attend_presentation === 1, 'Presentation interest flag stored');
check((int) $order->keep_updated === 1, 'Keep updated flag stored');
check($order->distribution_status === 'pending', 'Default distribution status is pending');

// 2. Lookup by token
$by_token = AVBK_DB::get_book_order_by_token($created['token']);
check($by_token !== null && (int) $by_token->id === $created['id'], 'Order fetched by unique token');

// 3. Confirm order
check($order->status === 'pending_confirmation', 'Initial status is pending_confirmation');
AVBK_DB::confirm_book_order($created['id']);
$confirmed = AVBK_DB::get_book_order($created['id']);
check($confirmed->status === 'confirmed', 'Order marked confirmed');
check(!empty($confirmed->confirmed_at), 'confirmed_at set upon confirmation');
$first_confirmed_at = $confirmed->confirmed_at;
AVBK_DB::confirm_book_order($created['id']);
$confirmed_again = AVBK_DB::get_book_order($created['id']);
check($confirmed_again->confirmed_at === $first_confirmed_at, 'confirm_book_order is idempotent');

// 4. Distribution status updates
check(AVBK_DB::update_book_order_distribution($created['id'], 'collected'), 'Valid distribution update succeeds');
$order_dist = AVBK_DB::get_book_order($created['id']);
check($order_dist->distribution_status === 'collected', 'Distribution status changed to collected');
check(!AVBK_DB::update_book_order_distribution($created['id'], 'invalid_status'), 'Invalid distribution status rejected');

// 5. Count pending distribution
$count_pending = AVBK_DB::count_pending_distribution_book_orders();
check($count_pending === 0, 'Collected order does not count as pending distribution');
AVBK_DB::update_book_order_distribution($created['id'], 'pending');
check(AVBK_DB::count_pending_distribution_book_orders() === 1, 'Pending order counts in pending distribution tally');

// 6. Address management
AVBK_DB::save_member_address(1, [
    'street' => 'Hoofdstraat',
    'house_number' => '42',
    'postal_code' => '5678 CD',
    'city' => 'Stad',
    'country' => 'Nederland',
]);
$addr1 = AVBK_DB::get_member_active_address(1);
check($addr1 !== null && $addr1->street === 'Hoofdstraat', 'Address saved for member');
check(empty($addr1->valid_until), 'Address is currently active (valid_until is null)');

// Saving the same address does not create duplicate rows
$addr_count_before = count($GLOBALS['wpdb']->addresses);
AVBK_DB::save_member_address(1, [
    'street' => 'Hoofdstraat',
    'house_number' => '42',
    'postal_code' => '5678 CD',
    'city' => 'Stad',
    'country' => 'Nederland',
]);
check(count($GLOBALS['wpdb']->addresses) === $addr_count_before, 'Duplicate address submission ignored');

// Saving updated address closes previous address and adds new one
AVBK_DB::save_member_address(1, [
    'street' => 'Nieuwestraat',
    'house_number' => '1',
    'postal_code' => '9999 ZZ',
    'city' => 'Stad',
    'country' => 'Nederland',
]);
$addr_active = AVBK_DB::get_member_active_address(1);
check($addr_active->street === 'Nieuwestraat', 'Active address updated to new street');
check(!empty($GLOBALS['wpdb']->addresses[$addr1->id]->valid_until), 'Previous address closed with valid_until date');

// 7. Book fee item and quantity label
$fee_item_id = AVBK_DB::create_book_fee_item(1, 2, 70.00, 'Doorgraven! - 50 jaar AV Philips van Horne');
check($fee_item_id > 0, 'Book fee item created in database');
$fee_item = $GLOBALS['wpdb']->fee_items[$fee_item_id];
check($fee_item->type === 'other' && $fee_item->category === 'book', 'Fee item has type=other and category=book');
check((float) $fee_item->amount_due === 70.00, 'Fee item has correct amount_due');

// Link order to fee item
$GLOBALS['wpdb']->book_orders[$created['id']]->fee_item_id = $fee_item_id;
$qty_label = AVBK_DB::fee_item_quantity_label($fee_item);
check($qty_label === '2 exemplaren', 'fee_item_quantity_label returns "2 exemplaren"');

$single_fee_id = AVBK_DB::create_book_fee_item(1, 1, 35.00);
$single_order = AVBK_DB::create_book_order(['fee_item_id' => $single_fee_id, 'quantity' => 1]);
$single_fee_item = $GLOBALS['wpdb']->fee_items[$single_fee_id];
check(AVBK_DB::fee_item_quantity_label($single_fee_item) === '1 exemplaar', 'fee_item_quantity_label returns "1 exemplaar"');

// 8. Frontend Shortcode Form Rendering
$book_order = new AVBK_Book_Order(); $book_order->register();
$book_order->enqueue_assets();
check(($GLOBALS['scripts']['avbk-order-email-links'] ?? null) === ['deps' => [], 'footer' => true], 'Book page: the e-mail link helper loads in the footer');
$form_html = $book_order->render();
check(str_contains($form_html, 'Over het boek'), 'Order form contains book flaptekst heading');
check(str_contains($form_html, 'Boekpresentatie begin 2027'), 'Order form contains 2027 presentation section');
check(str_contains($form_html, 'in principe niet per post verzonden'), 'Order form includes distribution notice');
check(str_contains($form_html, 'Richtprijs:') && str_contains($form_html, '35,00'), 'Order form displays Richtprijs ca. 35,00');
check(str_contains($form_html, 'zonder btw') && str_contains($form_html, 'definitieve prijs'), 'Order form displays updated price & VAT notice');
check(!str_contains($form_html, '21% btw'), 'Order form does not mention 21% btw');
check(!str_contains($form_html, 'Let op: bestellen verplicht tot betaling.'), 'Redundant Let op removed from price box');
check(str_contains($form_html, 'Bestelling plaatsen (met betaalverplichting)'), 'Submit button mentions payment obligation');
check(str_contains($form_html, 'name="first_name"'), 'Guest sees name fields');
check(str_contains($form_html, 'Weet je niet of je al bekend bent'), 'Order form contains email check banner prompt');
check(str_contains($form_html, 'redirect_to='), 'Book form login link contains redirect_to parameter');
check(str_contains($form_html, 'name="check_email"'), 'Order form contains check_email input field');

// 9. Logged-in member rendering pre-fills address
$GLOBALS['current_user_id'] = 42; // Member Anna
$member_form_html = $book_order->render();
check(str_contains($member_form_html, 'Ingelogd als:'), 'Member sees logged-in identification');
check(str_contains($member_form_html, 'Nieuwestraat'), 'Member address pre-filled with active address');
check(!str_contains($member_form_html, 'name="first_name"'), 'Member does not see redundant name input');

// 10. Guest order submission flow
reset_test_env();
$_POST = [
    'action' => 'avbk_book_order',
    '_wpnonce' => 'test-nonce',
    'page_url' => 'https://example.test/jubileumboek/',
    'website' => '', // honeypot empty
    'first_name' => 'Cas',
    'suffix' => '',
    'last_name' => 'Vermeer',
    'email' => 'cas@example.test',
    'phone' => '0611223344',
    'street' => 'Molenweg',
    'house_number' => '5',
    'postal_code' => '4321 XY',
    'city' => 'Dorp',
    'country' => 'Nederland',
    'quantity' => '1',
    'attend_presentation' => '1',
    'keep_updated' => '1',
    'notes' => 'Graag gesigneerd exemplaar als dat kan',
];

try {
    $book_order->handle_order();
    check(false, 'Expected redirect after guest order');
} catch (RuntimeException $e) {
    echo "Actual redirect: " . $e->getMessage() . "\n";
    check(str_contains($e->getMessage(), 'book_ordered=1'), 'Guest redirected to thank you page');
}
check(count($GLOBALS['sent_mails']) === 1, 'Confirmation email dispatched to guest');
check(str_contains($GLOBALS['sent_mails'][0]['to'], 'cas@example.test'), 'Email sent to correct guest recipient');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'book_token='), 'Email contains unique token confirmation link');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'bestellen betekent betalen'), 'Email reminds of payment obligation');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'zonder btw') && !str_contains($GLOBALS['sent_mails'][0]['body'], '21% btw'), 'Email mentions VAT notice (zonder btw and no 21% btw)');

$_GET = ['book_ordered' => '1'];
$thanks_html = $book_order->render();
check(!str_contains($thanks_html, 'zoals het congres en boeken'), 'Thank-you page does not contain congres and books text');
$_GET = [];

// 11. Confirmation view with token
$guest_order = end($GLOBALS['wpdb']->book_orders);
check($guest_order->status === 'pending_confirmation', 'Guest order starts as pending_confirmation');

$_GET = ['book_token' => $guest_order->confirm_token];
$conf_html = $book_order->render();
check(str_contains($conf_html, 'Bestelling bevestigd'), 'Confirmation view displayed');
check(str_contains($conf_html, 'Molenweg 5'), 'Confirmation view shows registered address');
check(str_contains($conf_html, 'Cas'), 'Confirmation view greets customer');
check(str_contains($conf_html, 'Bestellen betekent betalen'), 'Confirmation view states payment commitment');

// 11a. No QR code: the confirmation names the penningmeester to contact.
$GLOBALS['qr_unavailable'] = true;
$_GET = ['book_token' => $guest_order->confirm_token];
$no_qr_html = $book_order->render();
$GLOBALS['qr_unavailable'] = false;
check(str_contains($no_qr_html, 'Neem contact op met de penningmeester (') && str_contains($no_qr_html, ') voor betalingsinstructies.'), 'Without a QR code the confirmation names the penningmeester to contact');
$_GET = ['book_token' => $guest_order->confirm_token];
check(!str_contains($conf_html, '(incl. btw)'), 'Confirmation view does NOT mention (incl. btw)');
check(str_contains($conf_html, 'zonder btw'), 'Confirmation view mentions VAT notice');
check(!str_contains($conf_html, 'Zowel leden als bezoekers hebben een eigen profiel'), 'Confirmation view does NOT contain profile explanation');
check(!str_contains($conf_html, 'Profiel en overzicht'), 'Confirmation view does NOT contain Profiel en overzicht heading');
$refreshed_guest_order = AVBK_DB::get_book_order($guest_order->id);
check($refreshed_guest_order->status === 'confirmed', 'Viewing confirmation page marks order as confirmed');

// Shared payment request has no amount in its URL; the order supplies the amount.
$GLOBALS['options']['avbk_product_payment_book'] = ['url' => 'https://pay.example.test/book', 'attachment_id' => 0];
$_GET = ['book_token' => $guest_order->confirm_token];
$request_html = $book_order->render();
check(str_contains($request_html, 'href="https://pay.example.test/book"'), 'Product payment request shown on confirmed order');
check(str_contains($request_html, 'Vul in het betaalverzoek zelf') && str_contains($request_html, number_format((float) $guest_order->total_amount, 2, ',', '.')), 'Order amount shown for manual entry');
check(!str_contains($request_html, 'niet met de camera app'), 'Shared request replaces EPC instructions');
$payment_fee_id = (int) $guest_order->fee_item_id;
$GLOBALS['wpdb']->fee_items[$payment_fee_id]->status = 'waived';
$settled_html = $book_order->render();
check(str_contains($settled_html, 'Betaald!') && !str_contains($settled_html, 'pay.example.test'), 'Settled order has no payment request');
$GLOBALS['wpdb']->fee_items[$payment_fee_id]->status = 'pending';
unset($GLOBALS['options']['avbk_product_payment_book']);
$_GET = [];


// 11b. Guest order with empty address succeeds (address is optional)
$GLOBALS['current_user_id'] = 0;
$_POST = [
    'action' => 'avbk_book_order',
    '_wpnonce' => 'test-nonce',
    'page_url' => 'https://example.test/jubileumboek/',
    'website' => '',
    'first_name' => 'Lisa',
    'suffix' => '',
    'last_name' => 'Bakker',
    'email' => 'lisa@example.test',
    'street' => '',
    'house_number' => '',
    'postal_code' => '',
    'city' => '',
    'quantity' => '1',
];

try {
    $book_order->handle_order();
    check(false, 'Expected redirect after guest order without address');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_ordered=1'), 'Guest order without address succeeds');
}

$no_addr_book = end($GLOBALS['wpdb']->book_orders);
check(empty($no_addr_book->street), 'Book order has empty street');

$_GET = ['book_token' => $no_addr_book->confirm_token];
$no_addr_conf = $book_order->render();
unset($_GET['book_token']);
check(!str_contains($no_addr_conf, 'Geregistreerd adres:'), 'Confirmation view omits address row when address is empty');

// 11c. Guest order fails when first_name or last_name or email is invalid
$_POST = [
    'action' => 'avbk_book_order',
    '_wpnonce' => 'test-nonce',
    'first_name' => '',
    'last_name' => 'Bakker',
    'email' => 'lisa@example.test',
    'quantity' => '1',
];

try {
    $book_order->handle_order();
    check(false, 'Expected redirect on missing first_name');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_error=missing_fields'), 'Guest book order fails when first_name is empty');
}

$_POST['first_name'] = 'Lisa';
$_POST['email'] = 'bad-email';

try {
    $book_order->handle_order();
    check(false, 'Expected redirect on invalid email');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_error=invalid_email'), 'Guest book order fails when email is invalid');
}

// 12. Logged-in member order submission flow
reset_test_env();
$GLOBALS['current_user_id'] = 42; // Logged-in member
$_POST = [
    'action' => 'avbk_book_order',
    '_wpnonce' => 'test-nonce',
    'page_url' => 'https://example.test/jubileumboek/',
    'website' => '',
    'street' => 'Dorpsstraat',
    'house_number' => '15',
    'postal_code' => '5555 AA',
    'city' => 'Weert',
    'country' => 'Nederland',
    'quantity' => '3',
    'attend_presentation' => '1',
    'keep_updated' => '0',
    'notes' => '',
];

try {
    $book_order->handle_order();
    check(false, 'Expected redirect after member order');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_token='), 'Member redirected immediately to confirmation page');
}
$member_order = end($GLOBALS['wpdb']->book_orders);
check($member_order->status === 'confirmed', 'Logged-in member order confirmed immediately');
check((int) $member_order->quantity === 3, 'Member order quantity is 3');
check((float) $member_order->total_amount === 105.00, 'Member order total amount is 3 * 35.00 = 105.00');
$saved_addr = AVBK_DB::get_member_active_address(1);
check($saved_addr->street === 'Dorpsstraat', 'Member address updated in avm_addresses table');

// 13. Honeypot traps bots silently
$_POST['website'] = 'https://spambot.test';
try {
    $book_order->handle_order();
    check(false, 'Expected redirect for bot');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_ordered=1'), 'Bot redirected to thank-you without creating order');
}

// 14. Admin distribution update permission check
require_once AVBK_PLUGIN_DIR . 'includes/class-admin.php';
$admin = new AVBK_Admin(); $admin->register();

$GLOBALS['is_admin'] = false;
$GLOBALS['current_roles'] = [];
$_POST = [
    'action' => 'avbk_update_book_distribution',
    '_wpnonce' => 'test-nonce',
    'order_id' => $member_order->id,
    'distribution_status' => 'distributed',
];

try {
    $admin->handle_update_book_distribution();
    check(false, 'Unauthorized user should be blocked');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'wp_die: Geen toegang'), 'Unauthorized user blocked from updating distribution');
}

// 15. Authorized admin updates distribution status
$GLOBALS['current_roles'] = ['penningmeester' => true];
try {
    $admin->handle_update_book_distribution();
    check(false, 'Expected redirect after distribution update');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'distribution_updated=1'), 'Redirect with distribution_updated parameter');
}
$updated_member_order = AVBK_DB::get_book_order($member_order->id);
check($updated_member_order->distribution_status === 'distributed', 'Order distribution status updated to distributed');

// 16. Email check: unknown email
reset_test_env();
$_POST = [
    'action'      => 'avbk_check_book_email',
    '_wpnonce'    => 'test-nonce',
    'check_email' => 'onbekend@example.test',
    'page_url'    => 'https://example.test/jubileumboek/',
];
try {
    $book_order->handle_check_email();
    check(false, 'Expected redirect after check_email');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'email_check=not_found'), 'Unknown email redirects with email_check=not_found');
}

// 17. Email check: known member who has never logged in
$GLOBALS['members'][2] = (object) [
    'id' => 2,
    'first_name' => 'Dirk',
    'suffix' => '',
    'last_name' => 'Kramer',
    'email' => 'dirk@example.test',
    'wp_user_id' => null,
    'status' => 'active',
];
$_POST['check_email'] = 'dirk@example.test';
try {
    $book_order->handle_check_email();
    check(false, 'Expected redirect after check_email');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'email_check=reset_sent'), 'Unactivated member redirects with email_check=reset_sent');
}
check(count($GLOBALS['sent_mails']) === 1, 'Password setup email sent to unactivated member');
check(str_contains($GLOBALS['sent_mails'][0]['to'], 'dirk@example.test'), 'Email sent to dirk@example.test');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'reset-password/step1'), 'Email contains reset-password link');

// 18. Email check: known member who has already logged in
$GLOBALS['members'][3] = (object) [
    'id' => 3,
    'first_name' => 'Emma',
    'suffix' => '',
    'last_name' => 'Visser',
    'email' => 'emma@example.test',
    'wp_user_id' => 99,
    'status' => 'active',
];
$_POST['check_email'] = 'emma@example.test';
try {
    $book_order->handle_check_email();
    check(false, 'Expected redirect after check_email');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'email_check=already_active'), 'Active member redirects with email_check=already_active');
}

// 19. Email check: AJAX request returns JSON
$_POST = [
    'action'      => 'avbk_check_book_email',
    '_wpnonce'    => 'test-nonce',
    'check_email' => 'onbekend2@example.test',
    'page_url'    => 'https://example.test/jubileumboek/',
    'ajax'        => '1',
];
try {
    $book_order->handle_check_email();
    check(false, 'Expected json response after check_email');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'JSON success'), 'AJAX request triggers wp_send_json_success');
    check($GLOBALS['json_response']['data']['status'] === 'not_found', 'AJAX response returns status=not_found');
}

// 20. Deleting book order
$del_book = AVBK_DB::create_book_order([
    'first_name'   => 'Floor',
    'last_name'    => 'Hendriks',
    'email'        => 'floor@example.test',
    'quantity'     => 1,
    'total_amount' => 35.00,
]);
$del_b_id = (int) $del_book['id'];
$GLOBALS['sent_mails'] = [];
$del_res = AVBK_DB::delete_book_order($del_b_id, true);
check(!empty($del_res['success']), 'delete_book_order returns success');
check(AVBK_DB::get_book_order($del_b_id) === null, 'Book order deleted from database');
check(count($GLOBALS['sent_mails']) === 1, 'Cancellation email sent to book order customer');
check($GLOBALS['sent_mails'][0]['to'] === 'floor@example.test', 'Cancellation email sent to floor@example.test');
check(str_contains($GLOBALS['sent_mails'][0]['subject'], '—') && !str_contains($GLOBALS['sent_mails'][0]['subject'], '&mdash;'), 'Book cancellation email subject contains em dash and no raw HTML entity');
check(str_contains($GLOBALS['sent_mails'][0]['body'], 'het jubileumboek'), 'Cancellation email body mentions het jubileumboek');

// 21. Logged in member with existing book order sees their order details on /boek/
$GLOBALS['current_user_id'] = 42;
$member1 = $GLOBALS['wp_user_member'][42];
$order1 = AVBK_DB::create_book_order([
    'member_id'    => (int) $member1->id,
    'first_name'   => $member1->first_name,
    'last_name'    => $member1->last_name,
    'email'        => $member1->email,
    'quantity'     => 2,
    'total_amount' => 70.00,
    'notes'        => 'Graag ophalen op ALV',
    'status'       => 'confirmed',
]);
$ord1_id = (int) $order1['id'];

$html = $book_order->render();
check(str_contains($html, 'avbk-book-existing-orders'), 'Logged-in member with order sees existing orders card');
check(str_contains($html, '2 exemplaren'), 'Existing order quantity displayed');
check(str_contains($html, 'Graag ophalen op ALV'), 'Existing order note displayed in textarea');
check(str_contains($html, 'Opmerking opslaan'), 'Form has button to save/update notes');
check(!str_contains($html, 'Verwijderen') && !str_contains($html, 'annuleren'), 'Member cannot delete or cancel their order');
check(str_contains($html, 'Extra exemplaren bijbestellen'), 'Section to order additional copies is available');
check(str_contains($html, 'Extra exemplaren bestellen (met betaalverplichting)'), 'Button text updated for re-ordering');

// 22. Updating notes on existing order
$_POST = [
    'action'   => 'avbk_update_book_notes',
    '_wpnonce' => 'test-nonce',
    'order_id' => $ord1_id,
    'notes'    => 'Aangepaste instructie: overhandigen aan contactpersoon',
    'page_url' => 'https://example.test/jubileumboek/',
];
try {
    $book_order->handle_update_notes();
    check(false, 'Expected redirect after handle_update_notes');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'notes_saved=1'), 'Notes update redirects with notes_saved=1');
}
$reloaded = AVBK_DB::get_book_order($ord1_id);
check($reloaded->notes === 'Aangepaste instructie: overhandigen aan contactpersoon', 'Order notes successfully updated in database');

// 23. Unauthorized note update: user 2 attempting to update order of user 1
$GLOBALS['current_user_id'] = 99; // Different member
$GLOBALS['members'][2] = (object) [
    'id'         => 2,
    'first_name' => 'Bas',
    'last_name'  => 'Bakker',
    'email'      => 'bas@example.test',
    'wp_user_id' => 99,
    'status'     => 'active',
];
$GLOBALS['wp_user_member'][99] = $GLOBALS['members'][2];

$_POST['notes'] = 'Onrechtmatige poging';
try {
    $book_order->handle_update_notes();
    check(false, 'Expected redirect after unauthorized handle_update_notes');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_error=unauthorized'), 'Non-owner rejected with book_error=unauthorized');
}
check(AVBK_DB::get_book_order($ord1_id)->notes !== 'Onrechtmatige poging', 'Unauthorized user cannot alter order notes');

// 24. Guest cannot update notes
$GLOBALS['current_user_id'] = 0;
try {
    $book_order->handle_update_notes();
    check(false, 'Expected redirect after guest handle_update_notes');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'book_error=unauthorized'), 'Guest rejected with book_error=unauthorized');
}

// 25. Member profile balance view shows book order notification card
require_once AVBK_PLUGIN_DIR . 'includes/class-balance-shortcode.php';
$balance_sc = new AVBK_Balance_Shortcode(); $balance_sc->register();
$GLOBALS['current_user_id'] = 42;
$wpdb->fee_items[900] = (object) ['id' => 900, 'member_id' => 1, 'year' => 2026, 'amount_due' => 25.0, 'type' => 'book', 'category' => '', 'activity_id' => 0, 'status' => 'waived', 'created_at' => '2026-10-09 10:00:00'];
$profile_html = $balance_sc->render();
// "Betaal ook voor" a household member: their lines get a Lid cell too.
$GLOBALS['test_household'][1] = [(object) ['id' => 2, 'first_name' => 'Cas', 'last_name' => 'Jansen']];
$wpdb->fee_items[901] = (object) ['id' => 901, 'member_id' => 2, 'year' => 2026, 'amount_due' => 10.0, 'type' => 'book', 'category' => '', 'activity_id' => 0, 'status' => 'waived', 'created_at' => '2026-10-09 10:00:00'];
$_GET = ['also' => ['2']];
$combined_html = $balance_sc->render();
$_GET = [];
unset($GLOBALS['test_household'][1], $wpdb->fee_items[901], $wpdb->fee_items[900]);
check(str_contains($combined_html, '<td data-col="lid" class="avbk-cell-wrap-words">Cas Jansen</td>'), 'Combined view names the household member on their line');
check(str_contains($combined_html, '<th scope="row" data-col="lid">Totaal</th>'), 'Combined view puts Totaal in the Lid column');
// Something still open: the line gets a checkbox in the Betalen column.
$wpdb->fee_items[902] = (object) ['id' => 902, 'member_id' => 1, 'year' => 2026, 'amount_due' => 25.0, 'type' => 'book', 'category' => '', 'activity_id' => 0, 'status' => 'open', 'created_at' => '2026-10-09 10:00:00'];
$open_html = $balance_sc->render();
unset($wpdb->fee_items[902]);
check(str_contains($open_html, '<td data-col="betalen">') && str_contains($open_html, 'id="avbk-pay-902"'), 'An open line has a checkbox in the Betalen column');

// "Betaal ook voor" with avpvh-members 1.0.201+: an adult child elsewhere (Emma, 3) comes from
// avpvh_mbrs_payment_family(), next to the household (Cas, 2). All the child's items show, settled ones too,
// and the child's own page (?member_id=) stays closed. Without the function: the household only.
$GLOBALS['test_household'][1] = [(object) ['id' => 2, 'first_name' => 'Cas', 'last_name' => 'Jansen']];
check(AVBK_Balance_Shortcode::pay_also_candidates(1) === [$GLOBALS['test_household'][1], []], 'Without avpvh_mbrs_payment_family(): the household, nobody payment-only');
if (true) {
    /**
     * Stand-in for avpvh-members' avpvh_mbrs_payment_family() (1.0.201, members PR #234):
     * the member themself, get_extended_household(), plus active children at any age and
     * address and those children's current partners. Keep in step with members when that changes.
     */
    function avpvh_mbrs_payment_family(int $member_id): array {
        return $GLOBALS['test_family'][$member_id] ?? array_merge([AVPVH_DB::get_member($member_id)], AVPVH_DB::get_extended_household($member_id));
    }
}
$emma = (object) ['id' => 3, 'first_name' => 'Emma', 'last_name' => 'Visser'];
$GLOBALS['test_family'][1] = [$GLOBALS['wp_user_member'][42], $GLOBALS['test_household'][1][0], $emma];
[$candidates, $payment_only] = AVBK_Balance_Shortcode::pay_also_candidates(1);
check(array_map(fn($m) => (int) $m->id, $candidates) === [2, 3] && $payment_only === [3], 'With it: household and the child elsewhere, the member left out; only the child is payment-only');
$wpdb->fee_items[903] = (object) ['id' => 903, 'member_id' => 3, 'year' => 2026, 'amount_due' => 12.0, 'type' => 'book', 'category' => '', 'activity_id' => 0, 'status' => 'open', 'created_at' => '2026-10-09 10:00:00'];
$wpdb->fee_items[904] = (object) ['id' => 904, 'member_id' => 3, 'year' => 2026, 'amount_due' => 8.0, 'type' => 'book', 'category' => '', 'activity_id' => 0, 'status' => 'waived', 'created_at' => '2026-10-09 10:00:00'];
$wpdb->fee_items[905] = (object) ['id' => 905, 'member_id' => 2, 'year' => 2026, 'amount_due' => 6.0, 'type' => 'book', 'category' => '', 'activity_id' => 0, 'status' => 'waived', 'created_at' => '2026-10-09 10:00:00'];
$family_html = $balance_sc->render();
check(str_contains($family_html, 'name="also[]" value="3"') && str_contains($family_html, 'name="also[]" value="2"'), 'Betaal ook voor offers the child elsewhere next to the household');
$_GET = ['also' => ['3', '2', '77']];
$family_html = $balance_sc->render();
check(str_contains($family_html, 'id="avbk-pay-903"') && str_contains($family_html, 'Emma Visser</td>'), "The child's open item is in the combined view, under their name");
check(substr_count($family_html, 'Kwijtgescholden</span>') === 2, "The child's settled item shows too, like the household member's");
check(substr_count($family_html, 'data-filter-value="Kwijtgescholden"') === 2, 'The Status filter goes by the status alone, not the date shown next to it');
check(!str_contains($family_html, 'value="77"'), 'An also= outside the family does nothing');
$_GET = ['member_id' => '3'];
$child_page = $balance_sc->render();
check(!str_contains($child_page, 'Emma Visser</h2>') && !str_contains($child_page, 'id="avbk-pay-903"'), "The child's own page stays closed: the viewer sees their own");
$_GET = [];
unset($GLOBALS['test_household'][1], $GLOBALS['test_family'][1], $wpdb->fee_items[903], $wpdb->fee_items[904], $wpdb->fee_items[905]);
check(str_contains($profile_html, 'avbk-profile-book-card'), 'Member profile displays book order notification card');
check(str_contains($profile_html, 'Jubileumboek:'), 'Profile card mentions Jubileumboek');
check(str_contains($profile_html, '<span class="avbk-status-badge">Kwijtgescholden</span></td>'), 'Profile table shows the fee status, without a payment date when nothing is paid');
check(str_contains($profile_html, '2 exemplaren'), 'Profile card displays total ordered books');
check(str_contains($profile_html, 'Bestelling bekijken, opmerking toevoegen of bijbestellen'), 'Profile card links to book page');

// 26. The e-mail check on the form: an active account gets the single sign-on reset link.
$GLOBALS['current_user_id'] = 0;
$_GET = ['email_check' => 'already_active', 'checked_email' => 'emma@example.test'];
$active_html = $book_order->render();
$_GET = [];
check(str_contains($active_html, 'https://auth.example.test/reset-password/step1?username=emma'), 'Active account: reset link on the single sign-on site');
check(str_contains($active_html, 'data-auth-origin="https://auth.example.test"'), 'The form passes the single sign-on site to the link check');

echo "\nAll book order tests passed cleanly!\n";

