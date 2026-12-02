"""Tests for bin/process-receipt-mail.py (email-in receipt intake). Fictional data only."""
import base64
import datetime as dt
from email.message import EmailMessage
import importlib.util
import json
import os
from pathlib import Path
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parent.parent / 'bin' / 'process-receipt-mail.py'
SPEC = importlib.util.spec_from_file_location('process_receipt_mail', SCRIPT)
MOD = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(MOD)


def make_mail(sender='anna@example.test', to='declaraties@example.test', message_id='<msg-1@example.test>', headers=None):
    msg = EmailMessage()
    msg['From'] = sender
    msg['To'] = to
    msg['Subject'] = 'Bonnetje'
    if message_id:
        msg['Message-ID'] = message_id
    for key, value in (headers or {}).items():
        msg[key] = value
    msg.set_content('Hierbij mijn bonnetje.')
    return msg


class ReceiptMailInTest(unittest.TestCase):
    def test_normalize_filename_preserves_and_infers_extensions(self):
        self.assertEqual(MOD.normalize_filename('bon.jpg', 'image/jpeg', 0), 'bon.jpg')
        self.assertEqual(MOD.normalize_filename('C:\\Users\\foto\\bon.PDF', 'application/pdf', 0), 'bon.PDF')
        self.assertEqual(MOD.normalize_filename('image0', 'image/jpeg', 0), 'image0.jpg')
        self.assertEqual(MOD.normalize_filename(None, 'image/heic', 2), 'bonnetje-3.heic')
        self.assertIsNone(MOD.normalize_filename('notes.txt', 'text/plain', 0))

    def test_extract_sender_rejects_multiple_from_addresses(self):
        self.assertEqual(MOD.extract_sender(make_mail(sender='Anna <anna@example.test>')), 'anna@example.test')
        self.assertEqual(MOD.extract_sender(make_mail(sender='anna@example.test, bram@example.test')), '')
        self.assertEqual(MOD.extract_sender(make_mail(sender='not-an-address')), '')

    def test_sender_authenticated_enforces_dmarc_or_aligned_spf_dkim(self):
        # Missing header -> rejected
        self.assertFalse(MOD.sender_authenticated(make_mail()))
        # DMARC pass -> accepted
        self.assertTrue(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; dkim=pass header.i=@example.test; spf=pass; dmarc=pass (p=QUARANTINE)'
        })))
        # DMARC fail -> rejected
        self.assertFalse(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; spf=fail; dmarc=fail'
        })))
        # SPF fail even without DMARC -> rejected
        self.assertFalse(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; spf=fail smtp.mailfrom=anna@example.test; dkim=pass header.d=example.test'
        })))
        # No DMARC, aligned DKIM pass -> accepted
        self.assertTrue(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; dkim=pass header.d=mail.example.test; dmarc=none'
        })))
        # Quoted RFC 8601 property values (header.d, header.i, smtp.mailfrom) -> accepted
        self.assertTrue(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; dkim=pass header.d="mail.example.test"; dmarc=none'
        })))
        self.assertTrue(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; dkim=pass header.i="anna@example.test"'
        })))
        self.assertTrue(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; spf=pass smtp.mailfrom="<anna@example.test>"'
        })))
        # No DMARC, aligned SPF pass -> accepted
        self.assertTrue(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; spf=pass smtp.mailfrom=anna@example.test'
        })))
        # No DMARC, unaligned DKIM pass -> rejected
        self.assertFalse(MOD.sender_authenticated(make_mail(headers={
            'Authentication-Results': 'mx.google.com; dkim=pass header.d=attacker.test'
        })))
        # auth_serv_id mismatch -> rejected
        self.assertFalse(MOD.sender_authenticated(
            make_mail(headers={'Authentication-Results': 'spoofed.mta; dmarc=pass'}),
            auth_serv_id='mx.google.com',
        ))

    def test_imap_helpers_locale_size_and_folder_quoting(self):
        self.assertEqual(MOD.imap_date(dt.date(2026, 3, 5)), '05-Mar-2026')
        self.assertEqual(MOD.imap_date(dt.date(2026, 5, 1)), '01-May-2026')
        self.assertEqual(MOD.imap_date(dt.date(2026, 10, 31)), '31-Oct-2026')
        self.assertEqual(MOD.quote_imap_folder('INBOX'), '"INBOX"')
        self.assertEqual(MOD.quote_imap_folder('[Gmail]/All Mail'), '"[Gmail]/All Mail"')
        # RFC822.SIZE in tuple metadata
        self.assertEqual(MOD.parse_rfc822_size([(b'1 (UID 10 RFC822.SIZE 4321 BODY[HEADER] {10}', b'From: a@b'), b')']), 4321)
        # RFC822.SIZE in trailing bytes chunk (Gmail order)
        self.assertEqual(MOD.parse_rfc822_size([(b'1 (UID 10 BODY[HEADER] {10}', b'From: a@b'), b' RFC822.SIZE 9876)']), 9876)
        self.assertIsNone(MOD.parse_rfc822_size([(b'1 (UID 10)', b'From: a@b')]))

    def test_extract_attachments_handles_inline_photos_skips_tiny_logos_and_deduplicates(self):
        msg = make_mail()
        photo_bytes = b'\xff\xd8\xff' + (b'A' * 12000)
        tiny_logo = b'\x89PNG' + (b'B' * 1000)
        pdf_bytes = b'%PDF-1.4 test invoice'

        msg.add_attachment(photo_bytes, maintype='image', subtype='jpeg', disposition='inline', filename='photo')
        msg.add_attachment(photo_bytes, maintype='image', subtype='jpeg', disposition='attachment', filename='photo-copy.jpg')
        msg.add_attachment(tiny_logo, maintype='image', subtype='png', disposition='inline', filename='logo.png')
        msg.add_attachment(pdf_bytes, maintype='application', subtype='octet-stream', disposition='attachment', filename='factuur.pdf')
        msg.add_attachment(b'hello', maintype='text', subtype='plain', disposition='attachment', filename='readme.txt')

        attachments, oversized = MOD.extract_attachments(msg)
        self.assertEqual(oversized, 0)
        self.assertEqual([a['filename'] for a in attachments], ['photo.jpg', 'factuur.pdf'])
        self.assertEqual(base64.b64decode(attachments[0]['encoded']), photo_bytes)
        self.assertEqual(base64.b64decode(attachments[1]['encoded']), pdf_bytes)

    def test_automated_and_loop_messages_are_skipped(self):
        own = ['declaraties@example.test']
        self.assertFalse(MOD.is_automated_message(make_mail(), own))
        self.assertTrue(MOD.is_automated_message(make_mail(sender='declaraties@example.test'), own))
        self.assertTrue(MOD.is_automated_message(make_mail(sender='mailer-daemon@example.test'), own))
        self.assertTrue(MOD.is_automated_message(make_mail(headers={'Auto-Submitted': 'auto-replied'}), own))
        self.assertTrue(MOD.is_automated_message(make_mail(headers={'Precedence': 'bulk'}), own))
        self.assertTrue(MOD.is_automated_message(make_mail(headers={'Return-Path': '<>'}), own))

    def test_recipient_matches_headers_and_aliases(self):
        msg = make_mail(to='other@example.test', headers={'Delivered-To': 'declaraties@example.test'})
        self.assertTrue(MOD.recipient_matches(msg, ['declaraties@example.test']))
        self.assertFalse(MOD.recipient_matches(msg, ['info@example.test']))

    def test_parse_worker_output_ignores_unrelated_wpcli_warnings(self):
        noisy = (
            "Warning: Permission denied /var/www/html/wp-content/wpdb/\n"
            'AVBK_RECEIPT_RESULT:{"status":"processed","added":2,"duplicate":0,"invalid":0}\n'
        )
        self.assertEqual(MOD.parse_worker_output(noisy)['added'], 2)

    def test_ensure_private_dir_rejects_world_readable_dir(self):
        with tempfile.TemporaryDirectory() as tmp:
            loose = Path(tmp) / 'loose'
            loose.mkdir(mode=0o755)
            os.chmod(loose, 0o755)
            with self.assertRaises(RuntimeError):
                MOD.ensure_private_dir(loose)

    def test_run_dry_run_and_state_deduplication(self):
        with tempfile.TemporaryDirectory() as tmp:
            os.chmod(tmp, 0o700)
            config = {'state_dir': tmp}
            sample_messages = [
                {
                    'uid': '101',
                    'mid_hash': 'hash-101',
                    'sender': 'anna@example.test',
                    'attachments': [{'filename': 'bon.pdf', 'encoded': base64.b64encode(b'%PDF-1.4 x').decode()}],
                    'oversized': 1,
                }
            ]
            calls = []

            def fake_fetch(_cfg, state, _now):
                seen = set(state.get('processed_uids', []))
                return ([m for m in sample_messages if m['uid'] not in seen], [('99', 'hash-99')], [], '42')

            def fake_worker(_cfg, op, **extra):
                calls.append((op, extra))
                if op == 'ingest':
                    return {'status': 'processed', 'added': 1, 'duplicate': 0, 'invalid': 0}
                return {}

            now = dt.datetime(2026, 12, 2, 11, 0)
            dry = MOD.run(config, dry_run=True, worker_fn=fake_worker, fetch_fn=fake_fetch, now=now)
            self.assertTrue(dry['dry_run'])
            self.assertEqual(dry['messages_found'], 1)
            self.assertEqual(calls, [])
            self.assertFalse((Path(tmp) / 'state.json').exists())

            first = MOD.run(config, dry_run=False, worker_fn=fake_worker, fetch_fn=fake_fetch, now=now)
            self.assertEqual(first['messages_processed'], 1)
            self.assertEqual(first['receipts_added'], 1)
            self.assertEqual(calls[0][1]['oversized'], 1)

            state = json.loads((Path(tmp) / 'state.json').read_text())
            self.assertEqual(state['uidvalidity'], '42')
            self.assertIn('101', state['processed_uids'])
            self.assertIn('99', state['processed_uids'])
            self.assertIn('hash-101', state['processed_message_ids'])

            calls.clear()
            second = MOD.run(config, dry_run=False, worker_fn=fake_worker, fetch_fn=fake_fetch, now=now)
            self.assertEqual(second['messages_processed'], 0)
            self.assertEqual([op for op, _ in calls], ['status'])

    def test_poison_pill_message_does_not_stall_inbox_and_quarantines_after_retries(self):
        with tempfile.TemporaryDirectory() as tmp:
            os.chmod(tmp, 0o700)
            config = {'state_dir': tmp}
            messages = [
                {'uid': '201', 'mid_hash': 'hash-201', 'sender': 'bad@example.test', 'attachments': [], 'oversized': 0},
                {'uid': '202', 'mid_hash': 'hash-202', 'sender': 'anna@example.test', 'attachments': [], 'oversized': 0},
            ]

            def fake_fetch(_cfg, state, _now):
                seen = set(state.get('processed_uids', []))
                return ([m for m in messages if m['uid'] not in seen], [], [], '7')

            def flaky_worker(_cfg, op, **extra):
                if op == 'ingest' and extra['sender'] == 'bad@example.test':
                    raise RuntimeError('timeout')
                return {'status': 'processed', 'added': 1, 'duplicate': 0, 'invalid': 0}

            now = dt.datetime(2026, 12, 2, 11, 0)
            # Run 1: UID 201 fails, UID 202 still succeeds!
            r1 = MOD.run(config, worker_fn=flaky_worker, fetch_fn=fake_fetch, now=now)
            self.assertEqual(r1['messages_processed'], 1)
            self.assertEqual(r1['quarantined'], 0)
            # Run 2: UID 201 fails (attempt 2)
            r2 = MOD.run(config, worker_fn=flaky_worker, fetch_fn=fake_fetch, now=now)
            self.assertEqual(r2['quarantined'], 0)
            # Run 3: UID 201 fails (attempt 3) -> quarantined into processed_uids
            r3 = MOD.run(config, worker_fn=flaky_worker, fetch_fn=fake_fetch, now=now)
            self.assertEqual(r3['quarantined'], 1)
            state = json.loads((Path(tmp) / 'state.json').read_text())
            self.assertIn('201', state['processed_uids'])
            self.assertNotIn('201', state['failed_uids'])


if __name__ == '__main__':
    unittest.main()
