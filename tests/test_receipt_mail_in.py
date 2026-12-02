"""Tests for bin/process-receipt-mail.py (email-in receipt intake). Fictional data only."""
import base64
import datetime as dt
from email.message import EmailMessage
import importlib.util
import json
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

    def test_extract_attachments_handles_inline_photos_skips_tiny_logos_and_deduplicates(self):
        msg = make_mail()
        photo_bytes = b'\xff\xd8\xff' + (b'A' * 12000)
        tiny_logo = b'\x89PNG' + (b'B' * 1000)
        pdf_bytes = b'%PDF-1.4 test invoice'

        # Inline phone photo without extension -> kept and given .jpg
        msg.add_attachment(photo_bytes, maintype='image', subtype='jpeg', disposition='inline', filename='photo')
        # Duplicate of same photo -> deduplicated
        msg.add_attachment(photo_bytes, maintype='image', subtype='jpeg', disposition='attachment', filename='photo-copy.jpg')
        # Tiny inline signature icon -> skipped
        msg.add_attachment(tiny_logo, maintype='image', subtype='png', disposition='inline', filename='logo.png')
        # PDF sent as application/octet-stream -> kept via extension
        msg.add_attachment(pdf_bytes, maintype='application', subtype='octet-stream', disposition='attachment', filename='factuur.pdf')
        # Unrelated text file -> skipped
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

    def test_run_dry_run_and_state_deduplication(self):
        with tempfile.TemporaryDirectory() as tmp:
            config = {'state_dir': tmp}
            sample_messages = [
                {
                    'uid': '101',
                    'mid_hash': 'hash-101',
                    'sender': 'anna@example.test',
                    'attachments': [{'filename': 'bon.pdf', 'encoded': base64.b64encode(b'%PDF-1.4 x').decode()}],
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
            self.assertEqual([op for op, _ in calls], ['ingest', 'status'])

            state = json.loads((Path(tmp) / 'state.json').read_text())
            self.assertEqual(state['uidvalidity'], '42')
            self.assertIn('101', state['processed_uids'])
            self.assertIn('99', state['processed_uids'])
            self.assertIn('hash-101', state['processed_message_ids'])

            # Second run sees UID 101 already processed
            calls.clear()
            second = MOD.run(config, dry_run=False, worker_fn=fake_worker, fetch_fn=fake_fetch, now=now)
            self.assertEqual(second['messages_processed'], 0)
            self.assertEqual([op for op, _ in calls], ['status'])


if __name__ == '__main__':
    unittest.main()
