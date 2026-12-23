"""Salary documents are imported as soon as they arrive; the reminder mail waits for its day."""
import datetime as dt
import importlib.util
import json
import os
import sys
import tempfile
import types
import unittest
import unittest.mock
import warnings
from pathlib import Path
from zoneinfo import ZoneInfo

spec = importlib.util.spec_from_file_location('payroll', Path(__file__).parents[1] / 'bin/process-company-payroll.py')
payroll = importlib.util.module_from_spec(spec)
spec.loader.exec_module(payroll)
ZONE = ZoneInfo('Europe/Amsterdam')
SETTINGS = {'enabled': True, 'day': 27, 'hour': 9}
CONTEXT = {'settings': SETTINGS, 'salary': {'iban': 'NL91ABNA0417164300', 'name': 'Anna'}, 'salary_held': False, 'baseline_period': None}


def doc(period, kind, sha):
    return {'period': period, 'kind': kind, 'sha256': sha}


DECEMBER = [doc('2026-11', 'payslip', 'a'), doc('2026-11', 'payroll_tax', 'b'), doc('2026-12', 'payslip', 'c'), doc('2026-12', 'payroll_tax', 'd')]


class Arrival(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.stage = Path(self.dir.name) / 'state'
        self.config = Path(self.dir.name) / 'config.json'
        self.config.write_text(json.dumps({'state_dir': str(self.stage), 'company_id': 2, 'user_id': 1}))
        os.chmod(self.config, 0o600)
        self.calls = []
        # main() keeps its run lock open until the process ends; here every run is in one process.
        warnings.simplefilter('ignore', ResourceWarning)

    def tearDown(self):
        self.dir.cleanup()

    def worker(self, config, operation, **extra):
        self.calls.append((operation, extra))
        return {'context': CONTEXT, 'send': {'status': 'sent'}}.get(operation, {})

    def run_at(self, when, documents, issues=(), args=('--scheduled',)):
        now = dt.datetime(*when, tzinfo=ZONE)
        clock = types.SimpleNamespace(datetime=types.SimpleNamespace(now=lambda zone=None: now), timedelta=dt.timedelta, date=dt.date)
        collect = unittest.mock.Mock(return_value=(list(documents), list(issues)))
        self.calls = []
        with unittest.mock.patch.object(payroll, 'worker', self.worker), unittest.mock.patch.object(payroll, 'collect', collect), \
                unittest.mock.patch.object(payroll, 'dt', clock), unittest.mock.patch.object(payroll.fcntl, 'flock'), unittest.mock.patch.object(sys, 'argv', ['payroll', '--config', str(self.config), *args]), \
                unittest.mock.patch('builtins.print'):
            payroll.main()
        return collect.called, [operation for operation, _ in self.calls]

    def test_new_documents_are_imported_before_the_reminder_day(self):
        _, operations = self.run_at((2026, 12, 23, 18), DECEMBER)
        self.assertEqual(operations, ['context', 'import'])
        self.assertEqual(self.calls[1][1]['documents'], DECEMBER)
        self.assertTrue(payroll.month_imported(self.stage, dt.datetime(2026, 12, 23, tzinfo=ZONE)))

    def test_once_this_month_is_in_the_books_the_mailbox_waits_for_the_reminder(self):
        self.run_at((2026, 12, 23, 18), DECEMBER)
        searched, operations = self.run_at((2026, 12, 23, 19), DECEMBER)
        self.assertFalse(searched)
        self.assertEqual(operations, ['context'])

    def test_known_documents_are_not_imported_again(self):
        self.run_at((2026, 12, 23, 18), DECEMBER[:2])
        _, operations = self.run_at((2026, 12, 23, 19), DECEMBER[:2])
        self.assertEqual(operations, ['context'])

    def test_problems_wait_for_the_reminder_run(self):
        _, operations = self.run_at((2026, 12, 23, 18), DECEMBER, issues=['Unsupported salary PDF; manual review required'])
        self.assertEqual(operations, ['context'])
        self.assertFalse((self.stage / 'state.json').exists())

    def test_the_reminder_day_mails_without_importing_twice(self):
        self.run_at((2026, 12, 23, 18), DECEMBER)
        _, operations = self.run_at((2026, 12, 27, 9), DECEMBER)
        self.assertEqual(operations, ['context', 'send', 'status'])
        self.assertEqual(json.loads((self.stage / 'state.json').read_text())['completed_month'], '2026-12')

    def test_a_corrected_document_is_imported_on_the_reminder_day(self):
        self.run_at((2026, 12, 23, 18), DECEMBER)
        corrected = DECEMBER[:3] + [doc('2026-12', 'payroll_tax', 'e')]
        _, operations = self.run_at((2026, 12, 27, 9), corrected)
        self.assertEqual(operations, ['context', 'import', 'send', 'status'])

    def test_a_manual_run_still_mails(self):
        _, operations = self.run_at((2026, 12, 23, 18), DECEMBER, args=())
        self.assertEqual(operations, ['context', 'import', 'send', 'status'])


if __name__ == '__main__':
    unittest.main()
