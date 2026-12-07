// The account links an order form shows after checking an e-mail address.
import { beforeAll, describe, expect, it } from 'vitest';

let links;

beforeAll(async () => {
    await import('../../assets/order-email-links.js');
    links = window.AVBKOrderEmailLinks;
});

describe('with single sign-on', () => {
    const auth = 'https://auth.example.test';
    it('keeps a reset link on the sign-on site and links on this site', () => {
        expect(links.href('https://auth.example.test/reset-password/step1?username=anna%40example.test', auth))
            .toBe('https://auth.example.test/reset-password/step1?username=anna%40example.test');
        expect(links.href('/avpvh-login/', auth)).toBe(window.location.origin + '/avpvh-login/');
    });
    it('replaces links elsewhere with the login page', () => {
        expect(links.href('https://other.example.test/reset', auth)).toBe('/avpvh-login/');
        expect(links.href('javascript:alert(1)', auth)).toBe('/avpvh-login/');
    });
});

describe('without single sign-on', () => {
    it('keeps links on this site', () => {
        const local = window.location.origin + '/wp-login.php?action=lostpassword';
        expect(links.href(local, '')).toBe(local);
    });
    it('never accepts an outside reset page', () => {
        expect(links.href('https://auth.example.test/reset-password/step1', '')).toBe('/avpvh-login/');
    });
    it('falls back to the login page for an unreadable origin', () => {
        expect(links.href('/avpvh-login/', 'not a url')).toBe('/avpvh-login/');
    });
});

it('escapes text for HTML', () => {
    expect(links.text('<b>"x"</b>')).toBe('&lt;b&gt;&quot;x&quot;&lt;/b&gt;');
});
