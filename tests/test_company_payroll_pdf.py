"""The payroll script reads real PDFs with pypdf (bin/company-payroll-requirements.txt).

The PDFs are built here from the same fictional payslip and wage-tax text
as test_company_payroll_automation.py, so no real payslip enters the repo.
Skipped when pypdf is not installed, except in CI, which installs it and
sets AVBK_REQUIRE_PYPDF so a missing pypdf fails instead of skipping.
"""
import importlib.util
import os
import unittest
from pathlib import Path

spec = importlib.util.spec_from_file_location('payroll', Path(__file__).parents[1] / 'bin/process-company-payroll.py')
payroll = importlib.util.module_from_spec(spec)
spec.loader.exec_module(payroll)

try:
    import pypdf
except ImportError:  # pragma: no cover - CI installs pypdf
    if os.environ.get('AVBK_REQUIRE_PYPDF'):
        raise
    pypdf = None

from test_company_payroll_automation import CONFIG, SLIP, TAX


def pdf(pages):
    """A minimal valid PDF: one page per list of text lines, Helvetica 11pt."""
    objects = []
    page_ids = []
    font_id = 3
    objects.append(None)  # 1: catalog, filled in below
    objects.append(None)  # 2: pages, filled in below
    objects.append(b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>')
    for lines in pages:
        content = b'BT /F1 11 Tf 14 TL 50 780 Td '
        for line in lines:
            escaped = line.replace('\\', '\\\\').replace('(', '\\(').replace(')', '\\)')
            content += b'(' + escaped.encode('cp1252') + b') Tj T* '
        content += b'ET'
        objects.append(b'<< /Length %d >>\nstream\n' % len(content) + content + b'\nendstream')
        content_id = len(objects)
        objects.append(b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 %d 0 R >> >> /Contents %d 0 R >>' % (font_id, content_id))
        page_ids.append(len(objects))
    objects[0] = b'<< /Type /Catalog /Pages 2 0 R >>'
    objects[1] = b'<< /Type /Pages /Kids [' + b' '.join(b'%d 0 R' % i for i in page_ids) + b'] /Count %d >>' % len(page_ids)
    out = b'%PDF-1.4\n'
    offsets = []
    for number, body in enumerate(objects, start=1):
        offsets.append(len(out))
        out += b'%d 0 obj\n' % number + body + b'\nendobj\n'
    xref = len(out)
    out += b'xref\n0 %d\n0000000000 65535 f \n' % (len(objects) + 1)
    out += b''.join(b'%010d 00000 n \n' % o for o in offsets)
    out += b'trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n' % (len(objects) + 1, xref)
    return out


@unittest.skipIf(pypdf is None, 'pypdf not installed (pip install -r bin/company-payroll-requirements.txt)')
class PayrollPdf(unittest.TestCase):
    def test_payslip_pdf(self):
        result = payroll.parse_document(payroll.extract(pdf([SLIP.splitlines()])), CONFIG)
        self.assertEqual(result, {'kind': 'payslip', 'period': '2026-10', 'amount_cents': 85635})

    def test_wage_tax_pdf(self):
        result = payroll.parse_document(payroll.extract(pdf([TAX.splitlines()])), CONFIG)
        self.assertEqual(
            (result['kind'], result['period'], result['due_date'], result['reference'], result['iban'], result['amount_cents']),
            ('payroll_tax', '2026-10', '2026-11-30', '0123456789012345', 'NL91ABNA0417164300', 4300),
        )

    def test_text_over_several_pages(self):
        lines = SLIP.splitlines()
        text = payroll.extract(pdf([lines[:2], lines[2:]]))
        self.assertEqual(payroll.parse_document(text, CONFIG)['amount_cents'], 85635)

    def test_too_many_pages_refused(self):
        eleven_pages = pdf([['pagina']] * 11)
        with self.assertRaisesRegex(ValueError, 'Oversized'):
            payroll.extract(eleven_pages)

    def test_not_a_pdf_refused(self):
        with self.assertRaises(Exception):
            payroll.extract(b'%PDF-1.4\nkapot')


if __name__ == '__main__':
    unittest.main()
