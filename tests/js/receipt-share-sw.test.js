// Service worker and registration script for Web Share Target receipt sharing.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

function memoryCaches() {
    const stores = new Map();
    return {
        stores,
        open: vi.fn(async (name) => {
            if (!stores.has(name)) {
                stores.set(name, new Map());
            }
            const bucket = stores.get(name);
            return {
                put: vi.fn(async (key, response) => { bucket.set(String(key), response); }),
                keys: vi.fn(async () => [...bucket.keys()].map((url) => new Request(url))),
                match: vi.fn(async (req) => bucket.get(typeof req === 'string' ? req : req.url)),
                delete: vi.fn(async (req) => bucket.delete(typeof req === 'string' ? req : req.url)),
            };
        }),
    };
}

let listeners;
let cacheApi;
let skipWaiting;
let claim;

beforeEach(async () => {
    listeners = {};
    cacheApi = memoryCaches();
    skipWaiting = vi.fn();
    claim = vi.fn(() => Promise.resolve());

    vi.stubGlobal('self', {
        location: { origin: 'https://example.test' },
        skipWaiting,
        clients: { claim },
        addEventListener: vi.fn((type, handler) => { listeners[type] = handler; }),
    });
    vi.stubGlobal('caches', cacheApi);

    vi.resetModules();
    await import('../../assets/receipt-share-sw.js');
});

afterEach(() => {
    vi.unstubAllGlobals();
});

function shareRequest(formData, overrides = {}) {
    return {
        method: 'POST',
        mode: 'navigate',
        destination: 'document',
        referrer: '',
        url: 'https://example.test/leden/beheer/declareren/?avbk_share_target=1',
        formData: async () => formData,
        ...overrides,
    };
}

describe('receipt share target service worker', () => {
    it('activates immediately via skipWaiting and clients.claim', () => {
        listeners.install();
        expect(skipWaiting).toHaveBeenCalledTimes(1);

        const waitUntil = vi.fn();
        listeners.activate({ waitUntil });
        expect(claim).toHaveBeenCalledTimes(1);
        expect(waitUntil).toHaveBeenCalledTimes(1);
    });

    it('caches valid shared receipt files with timestamp, normalizes extensions, and skips disallowed types', async () => {
        const fd = new FormData();
        fd.append('receipt', new File(['jpg-bytes'], 'bon.jpg', { type: 'image/jpeg' }));
        fd.append('receipt', new File(['pdf-bytes'], 'document', { type: 'application/pdf' }));
        fd.append('receipt', new File(['jpg-tmp'], 'photo.tmp', { type: 'image/jpeg' }));
        fd.append('receipt', new File(['<html></html>'], 'evil.html', { type: 'text/html' }));
        fd.append('receipt', new File([], 'leeg.jpg', { type: 'image/jpeg' }));

        let responsePromise;
        listeners.fetch({
            request: shareRequest(fd),
            respondWith: (p) => { responsePromise = p; },
        });

        expect(responsePromise).toBeDefined();
        const response = await responsePromise;
        expect(response.status).toBe(303);
        expect(response.headers.get('location')).toBe('https://example.test/leden/beheer/declareren/?avbk_shared=1');

        const bucket = cacheApi.stores.get('avbk-shared-receipts-v1');
        expect(bucket.size).toBe(3);
        const saved = [...bucket.values()];
        expect(saved.map((r) => decodeURIComponent(r.headers.get('X-AVBK-Filename')))).toEqual(['bon.jpg', 'document.pdf', 'photo.jpg']);
        expect(Number(saved[0].headers.get('X-AVBK-Shared-At'))).toBeGreaterThan(0);
    });

    it('rejects non-navigation, wrong-path, cross-origin, and cross-site referrer POST requests', () => {
        const respondWith = vi.fn();
        const fd = new FormData();
        listeners.fetch({ request: shareRequest(fd, { method: 'GET' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { mode: 'cors' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { destination: 'empty' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { url: 'https://example.test/other/?avbk_share_target=1' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { url: 'https://other.test/leden/beheer/declareren/?avbk_share_target=1' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { referrer: 'https://evil.test/csrf.html' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { referrer: 'not-a-valid-url' }), respondWith });
        expect(respondWith).not.toHaveBeenCalled();

        // Same-origin referrer and empty destination (Android WebAPK) are allowed.
        listeners.fetch({ request: shareRequest(fd, { referrer: 'https://example.test/leden/' }), respondWith });
        listeners.fetch({ request: shareRequest(fd, { destination: '' }), respondWith });
        expect(respondWith).toHaveBeenCalledTimes(2);
    });

    it('still redirects 303 if Cache Storage throws', async () => {
        cacheApi.open.mockRejectedValueOnce(new Error('quota'));
        const fd = new FormData();
        fd.append('receipt', new File(['x'], '', { type: 'image/png' }));
        let responsePromise;
        listeners.fetch({
            request: shareRequest(fd),
            respondWith: (p) => { responsePromise = p; },
        });
        const response = await responsePromise;
        expect(response.status).toBe(303);
    });

    it('derives the share path from the worker location for subdirectory installs', async () => {
        for (const pathname of ['/club/', '/club/index.php']) {
            listeners = {};
            vi.stubGlobal('self', {
                location: { origin: 'https://example.test', pathname },
                skipWaiting,
                clients: { claim },
                addEventListener: vi.fn((type, handler) => { listeners[type] = handler; }),
            });
            vi.resetModules();
            await import('../../assets/receipt-share-sw.js');

            const fd = new FormData();
            const respondWith = vi.fn();
            // Root path should not match under a /club/ install.
            listeners.fetch({ request: shareRequest(fd), respondWith });
            expect(respondWith).not.toHaveBeenCalled();

            // Subdirectory path matches.
            listeners.fetch({
                request: shareRequest(fd, { url: 'https://example.test/club/leden/beheer/declareren/?avbk_share_target=1' }),
                respondWith,
            });
            expect(respondWith).toHaveBeenCalledTimes(1);
        }
    });
});

describe('receipt share worker registration', () => {
    it('registers the service worker from the manifest link and skips when missing', async () => {
        const register = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { register } });

        document.head.innerHTML = '';
        vi.resetModules();
        await import('../../assets/receipt-share-register.js');
        expect(register).not.toHaveBeenCalled();

        document.head.innerHTML = '<link rel="manifest" href="/?avbk_receipt_manifest=1" data-avbk-sw="/?avbk_receipt_sw=1" data-avbk-scope="/">';
        vi.resetModules();
        await import('../../assets/receipt-share-register.js');
        expect(register).toHaveBeenCalledWith('/?avbk_receipt_sw=1', { scope: '/' });
    });

    it('redirects to the declaration page when fresh shared receipts are waiting in Cache Storage', async () => {
        const register = vi.fn(() => Promise.resolve());
        Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { register } });
        const replace = vi.fn();
        vi.stubGlobal('location', { origin: 'https://example.test', pathname: '/', replace });

        const cache = await cacheApi.open('avbk-shared-receipts-v1');
        await cache.put('https://example.test/__avbk_shared_receipt__/1', new Response('x', {
            headers: { 'X-AVBK-Shared-At': String(Date.now()) },
        }));

        document.head.innerHTML = '<link rel="manifest" href="/?avbk_receipt_manifest=1" data-avbk-sw="/?avbk_receipt_sw=1" data-avbk-scope="/" data-avbk-share-page="https://example.test/leden/beheer/declareren/">';
        vi.resetModules();
        await import('../../assets/receipt-share-register.js');
        await new Promise((resolve) => setTimeout(resolve, 10));
        expect(replace).toHaveBeenCalledWith('https://example.test/leden/beheer/declareren/?avbk_shared=1');

        // Does not redirect when already on the declaration page or on the login page.
        replace.mockClear();
        vi.stubGlobal('location', { origin: 'https://example.test', pathname: '/leden/beheer/declareren/', replace });
        vi.resetModules();
        await import('../../assets/receipt-share-register.js');
        await new Promise((resolve) => setTimeout(resolve, 10));
        expect(replace).not.toHaveBeenCalled();

        vi.stubGlobal('location', { origin: 'https://example.test', pathname: '/avpvh-login/', replace });
        vi.resetModules();
        await import('../../assets/receipt-share-register.js');
        await new Promise((resolve) => setTimeout(resolve, 10));
        expect(replace).not.toHaveBeenCalled();

        // Expired cached receipts do not trigger a redirect.
        vi.stubGlobal('location', { origin: 'https://example.test', pathname: '/', replace });
        cacheApi.stores.clear();
        const staleCache = await cacheApi.open('avbk-shared-receipts-v1');
        await staleCache.put('https://example.test/__avbk_shared_receipt__/old', new Response('x', {
            headers: { 'X-AVBK-Shared-At': String(Date.now() - 30 * 60 * 1000) },
        }));
        vi.resetModules();
        await import('../../assets/receipt-share-register.js');
        await new Promise((resolve) => setTimeout(resolve, 10));
        expect(replace).not.toHaveBeenCalled();
    });
});
