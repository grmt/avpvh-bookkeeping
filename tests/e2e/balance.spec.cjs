// The bijdrage page ([avpvh_bk_balance]) with the family from seed.php, at
// every screen size: Anna (logged in) with an open contribution and a paid
// weekend, Bram at the same address, and Cas, Anna's child elsewhere, with
// everything paid.
const { test, expect } = require('@playwright/test');

const table = (page) => page.locator('.avbk-balance table.avpvh-sortable-table');
const visibleLines = (page) => table(page).locator('tbody tr:visible');
const statusFilter = (page) => table(page).locator('.avpvh-filter-row .avpvh-checklist-toggle[aria-label="Status"]');

async function openPage(page) {
	const errors = [];
	page.on('pageerror', (error) => errors.push(error.message));
	await page.goto('/bijdrage/');
	await expect(table(page)).toBeVisible();
	await expect(statusFilter(page), 'the Status filter is there, also on a phone').toBeVisible();
	return errors;
}

test('the Status filter lists the statuses, without the payment dates', async ({ page }) => {
	const errors = await openPage(page);
	await statusFilter(page).click();
	const options = page.locator('.avpvh-checklist-menu:visible .avpvh-tristate-option');
	await expect(options).toHaveText(['Betaald', 'Open']);
	expect(errors).toEqual([]);
});

test('choosing Open under Status leaves only the open line', async ({ page }) => {
	await openPage(page);
	await expect(visibleLines(page)).toHaveCount(2);
	await statusFilter(page).click();
	await page.locator('.avpvh-checklist-menu:visible .avpvh-tristate-option', { hasText: 'Open' }).click();
	await expect(visibleLines(page)).toHaveCount(1);
	await expect(visibleLines(page).first()).toContainText('Contributie');
	await expect(visibleLines(page).first()).toContainText('Open');
});

test('Betaal ook voor offers the household and the child elsewhere', async ({ page }) => {
	await openPage(page);
	const also = page.locator('.avbk-balance-also-form');
	await expect(also.getByLabel('Bram Jansen')).toBeVisible();
	await expect(also.getByLabel('Cas Jansen')).toBeVisible();
});

test('ticking someone with nothing open still shows their paid items', async ({ page }) => {
	await openPage(page);
	await Promise.all([
		page.waitForURL(/also/),
		page.locator('.avbk-balance-also-form').getByLabel('Cas Jansen').check(),
	]);
	await expect(table(page)).toBeVisible();
	await expect(page.locator('.avbk-balance-also-form').getByLabel('Cas Jansen')).toBeChecked();
	await expect(visibleLines(page)).toHaveCount(3);
	const casLine = visibleLines(page).filter({ hasText: 'Cas Jansen' });
	await expect(casLine).toHaveCount(1);
	await expect(casLine).toContainText('Betaald');
});

test('ticking a housemate adds their items to the same view', async ({ page }) => {
	await openPage(page);
	await Promise.all([
		page.waitForURL(/also/),
		page.locator('.avbk-balance-also-form').getByLabel('Bram Jansen').check(),
	]);
	await expect(visibleLines(page).filter({ hasText: 'Bram Jansen' })).toHaveCount(1);
	await expect(visibleLines(page)).toHaveCount(3);
});
