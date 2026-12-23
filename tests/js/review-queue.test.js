// Te controleren: the "bewerk lid" and saldo links next to a row's member.
import { beforeEach, describe, expect, it, vi } from 'vitest';

let start;

/** One review form with one split row for the given member field value. */
function load(memberValue) {
    document.body.innerHTML = `
        <script type="application/json" id="avbk-review-config">${JSON.stringify({ ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n', members: [] })}</script>
        <form class="avbk-review-form" data-tx-description="">
            <table class="avbk-review-split"><tr>
                <td><input type="hidden" name="member_id[]" value="${memberValue}"></td>
                <td><select name="activity[]"><option value="">—</option></select></td>
                <td><input name="amount[]" value="10,00"></td>
                <td><a class="avbk-detail-member-link" href="#">bewerk lid</a>
                    <a class="avbk-detail-member-balance-link" href="#">saldo</a></td>
            </tr></table>
        </form>`;
    start();
}

const link = (selector) => document.querySelector(selector);

beforeEach(async () => {
    const listen = vi.spyOn(document, 'addEventListener');
    vi.resetModules();
    await import('../../assets/review-queue.js');
    start = listen.mock.calls.find(([type]) => type === 'DOMContentLoaded')[1];
    listen.mockRestore();
});

describe('member links', () => {
    it('point at the member and their balance, relative to this admin page', () => {
        load('12');
        expect(link('.avbk-detail-member-link').getAttribute('href')).toBe('admin.php?page=avpvh-member-detail&id=12');
        expect(link('.avbk-detail-member-balance-link').getAttribute('href')).toBe('admin.php?page=avbk-members&member_id=12');
        expect(link('.avbk-detail-member-link').style.display).toBe('');
    });

    it('are hidden without a member, or with anything but a member id', () => {
        for (const value of ['', 'javascript:alert(1)', '0']) {
            load(value);
            expect(link('.avbk-detail-member-link').style.display).toBe('none');
            expect(link('.avbk-detail-member-balance-link').style.display).toBe('none');
        }
    });
});

/** One review form for a payment of `txAmount`, with one split row of `amount`. */
function loadTotal(txAmount, amount) {
    document.body.innerHTML = `
        <script type="application/json" id="avbk-review-config">${JSON.stringify({ ajaxUrl: '/wp-admin/admin-ajax.php', nonce: 'n', members: [] })}</script>
        <form class="avbk-review-form" data-tx-amount="${txAmount}" data-tx-description="">
            <table class="avbk-review-split"><tbody><tr>
                <td><input type="hidden" name="member_id[]" value=""></td>
                <td><select name="activity[]"><option value="">—</option></select></td>
                <td><input name="amount[]" class="avbk-amount-input" value="${amount}"></td>
            </tr></tbody></table>
            <p class="avbk-review-total"><span class="avbk-review-total-sum"></span><span class="avbk-review-total-diff"></span></p>
        </form>`;
    start();
    return document.querySelector('.avbk-review-total-diff');
}

describe('the total', () => {
    it('says when the payment is fully divided', () => {
        const diff = loadTotal('80.00', '80,00');
        expect(diff.textContent).toBe('✓ helemaal verdeeld');
        expect(diff.classList.contains('avbk-diff-ok')).toBe(true);
        expect(diff.classList.contains('avbk-diff-mismatch')).toBe(false);
    });

    it('says how much is still to divide', () => {
        const diff = loadTotal('80.00', '30,00');
        expect(diff.textContent).toBe('— nog € 50,00 te verdelen');
        expect(diff.classList.contains('avbk-diff-mismatch')).toBe(true);
        expect(diff.classList.contains('avbk-diff-ok')).toBe(false);
    });

    it('says when more is chosen than came in, and updates as you type', () => {
        const diff = loadTotal('80.00', '80,00');
        const input = document.querySelector('input[name="amount[]"]');
        input.value = '95,00';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(diff.textContent).toBe('— € 15,00 meer gekozen dan er binnenkwam');
        expect(diff.classList.contains('avbk-diff-ok')).toBe(false);
    });
});
