// The company page ([avbk_company_bookkeeping]) with Voorbeeld BV from
// seed.php: the director uploads a year-end document through the Jaarstukken
// form, sees it listed with its year, kind and origin, and downloads it again.
// The director is e2e-directeur, no site admin: on a company site the
// director has only the company role.
const { test, expect } = require('@playwright/test');

test.use({ storageState: { cookies: [], origins: [] } });

test.beforeEach(async ({ page }) => {
	// The test login of wp-plugin-ci (mu-plugins/); seed.php sets this test password.
	const response = await page.request.post('/?wp_plugin_ci_login', { form: { log: 'e2e-directeur', pwd: 'e2e-directeur-test-only' } });
	expect(response.ok(), 'seed.php made the account e2e-directeur').toBe(true);
});

const section = (page) => page.locator('#avbk-company-annual');

/** A one-page PDF. The text differs per screen size, so each upload is new and not "al aanwezig". */
function pdf(label) {
	const text = `Jaarrekening ${label}`;
	const stream = `BT /F1 12 Tf 72 720 Td (${text}) Tj ET`;
	const objects = [
		'<< /Type /Catalog /Pages 2 0 R >>',
		'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
		`<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`,
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
	];
	let body = '%PDF-1.4\n';
	const offsets = objects.map((object, index) => {
		const offset = body.length;
		body += `${index + 1} 0 obj\n${object}\nendobj\n`;
		return offset;
	});
	const xref = body.length;
	body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`;
	body += offsets.map((offset) => `${String(offset).padStart(10, '0')} 00000 n \n`).join('');
	body += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`;
	return Buffer.from(body, 'latin1');
}

test('a year-end document is uploaded, listed with its origin and downloaded again', async ({ page }, testInfo) => {
	const errors = [];
	page.on('pageerror', (error) => errors.push(error.message));
	const label = testInfo.project.name;
	const filename = `jaarrekening-${label}.pdf`;
	const origin = `Mail van de accountant, test ${label}`;
	const bytes = pdf(label);

	await page.goto('/bedrijf/');
	await expect(section(page).getByRole('heading', { name: 'Jaarstukken' })).toBeVisible();

	const form = section(page).locator('form');
	await form.locator('select[name="annual_kind"]').selectOption('annual_report');
	await form.locator('input[name="annual_year"]').fill('2024');
	await form.locator('input[name="annual_documents[]"]').setInputFiles({ name: filename, mimeType: 'application/pdf', buffer: bytes });
	await form.locator('input[name="annual_reference"]').fill(origin);
	await form.getByRole('button', { name: 'Jaarstukken uploaden' }).click();

	await expect(page.locator('.avbk-company-notice')).toContainText('1 jaarstukken verwerkt; 0 mislukt.');
	const row = section(page).locator('tbody tr', { hasText: filename });
	await expect(row).toHaveCount(1);
	await expect(row.locator('td')).toHaveText(['2024', 'Jaarrekening', filename, origin]);

	const [download] = await Promise.all([page.waitForEvent('download'), row.getByRole('link', { name: filename }).click()]);
	expect(download.suggestedFilename()).toBe(filename);
	const stream = await download.createReadStream();
	const chunks = [];
	for await (const chunk of stream) {
		chunks.push(chunk);
	}
	expect(Buffer.concat(chunks).equals(bytes), 'the download is the uploaded file').toBe(true);
	expect(errors).toEqual([]);
});
