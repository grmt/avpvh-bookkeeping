import { execFileSync } from 'node:child_process';
import { beforeAll, beforeEach, describe, expect, it } from 'vitest';

const fixture = (overview = '') => execFileSync('php', ['tests/fixtures/order-stats.php', overview], { encoding: 'utf8' });
const markup = fixture();
const restrictedMarkup = fixture('1');
const table = (kind = 'book') => document.querySelector('[data-order-table="' + kind + '"]');
const summary = (kind = 'book') => document.querySelector('[data-order-stats="' + kind + '"]');
const value = (key, kind = 'book') => summary(kind).querySelector('[data-order-stat="' + key + '"]').textContent;
const notify = (kind = 'book') => table(kind).dispatchEvent(new CustomEvent('avpvh-table-filtered', { bubbles: true }));
function select(ids, kind = 'book') {
    table(kind).querySelectorAll('tbody tr[data-order-values]').forEach((row) => {
        row.hidden = !ids.includes(Number(row.id.replace('order-', '')));
    });
    notify(kind);
}

beforeAll(async () => { await import('../../assets/order-stats.js'); });
beforeEach(() => { document.body.innerHTML = markup; });

describe.each(['book', 'tshirt'])('%s order summary', (kind) => {
    it('recounts confirmed orders, items, amounts and distribution when Open is selected', () => {
        select([1, 2, 4], kind);
        expect(value('total_orders', kind)).toBe('3');
        expect(value('confirmed_orders', kind)).toBe('2');
        expect(value('total_quantity', kind)).toBe('2');
        expect(value('total_amount', kind)).toBe('70,00');
        expect(value('paid_amount', kind)).toBe('10,00');
        expect(value('open_amount', kind)).toBe('60,00');
        expect(value('pending_dist', kind)).toBe('2');
        expect(value('collected_dist', kind)).toBe('0');
        expect(value('distributed_dist', kind)).toBe('0');
        expect(summary(kind).classList.contains('is-filtered')).toBe(true);
        expect(summary(kind).querySelector('output[data-order-stats-scope]').textContent).toContain('3 zichtbaar');
        expect(summary(kind).querySelector('output[data-order-stats-scope]').textContent).toContain('alleen deze selectie');
    });

    it('shows zeros for an empty selection and restores totals after clearing the filter', () => {
        select([], kind);
        expect(value('total_orders', kind)).toBe('0');
        expect(value('total_amount', kind)).toBe('0,00');
        expect(summary(kind).querySelector('[data-order-open]').hidden).toBe(true);
        select([1, 2, 3, 4, 5], kind);
        expect(value('total_orders', kind)).toBe('5');
        expect(value('confirmed_orders', kind)).toBe('4');
        expect(value('total_amount', kind)).toBe('140,00');
        expect(summary(kind).querySelector('[data-order-open]').hidden).toBe(false);
        expect(summary(kind).classList.contains('is-filtered')).toBe(false);
        expect(summary(kind).querySelector('output[data-order-stats-scope]').textContent).toContain('Alle bestellingen');
    });

    it('keeps the filtered marker for an overview restriction even when all loaded rows match', () => {
        document.body.innerHTML = restrictedMarkup;
        notify(kind);
        expect(summary(kind).classList.contains('is-filtered')).toBe(true);
    });

    it('marks active text and checklist filters even when they match every row', () => {
        const root = table(kind).closest('[data-avpvh-sortable]');
        root.insertAdjacentHTML('afterbegin', '<input class="avpvh-table-search" value="Anna">');
        notify(kind);
        expect(summary(kind).classList.contains('is-filtered')).toBe(true);
        root.querySelector('input').value = ' ';
        table(kind).querySelector('thead').insertAdjacentHTML('beforeend', '<tr><td><button class="avpvh-checklist-toggle">1 geselecteerd</button></td></tr>');
        notify(kind);
        expect(summary(kind).classList.contains('is-filtered')).toBe(true);
        table(kind).querySelector('.avpvh-checklist-toggle').textContent = 'Alle';
        notify(kind);
        expect(summary(kind).classList.contains('is-filtered')).toBe(false);
    });
});

it('updates presentation attendance and interest from only the visible confirmed orders', () => {
    expect(value('attend_pres')).toBe('3');
    select([1, 2, 4]);
    expect(value('attend_pres')).toBe('1');
    expect(value('keep_updated')).toBe('2');
    expect(value('total_orders', 'tshirt')).toBe('5');
});

it('initializes summaries on page load and ignores unrelated tables or missing cards', () => {
    select([3]);
    document.dispatchEvent(new Event('DOMContentLoaded'));
    expect(value('open_amount')).toBe('0,00');
    expect(summary().querySelector('[data-order-open]').hidden).toBe(true);
    document.body.insertAdjacentHTML('beforeend', '<table id="unrelated"></table>');
    document.getElementById('unrelated').dispatchEvent(new CustomEvent('avpvh-table-filtered', { bubbles: true }));
    summary().remove();
    notify();
});
