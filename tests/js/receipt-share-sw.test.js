// Service worker for Web Share Target receipt sharing.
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

describe('receipt share target service worker', () => {
    it('activates immediately via skipWaiting and clients.claim', () => {
        listeners.install();
        expect(skipWaiting).toHaveBeenCalledTimes(1);

        const waitUntil = vi.fn();
        listeners.activate({ waitUntil });
        expect(claim).toHaveBeenCalledTimes(1);
        expect(waitUntil).toHaveBeenCalledTimes(1);
    });

    it('caches shared receipt files and redirects 303 to the declaration form', async () => {
        const fd = new FormData();
        fd.append('receipt', new File(['jpg-bytes'], 'bon.jpg', { type: 'image/jpeg' }));
        fd.append('receipt', new File(['pdf-bytes'], 'document', { type: 'application/pdf' }));
        fd.append('receipt', new File([], 'leeg.jpg', { type: 'image/jpeg' }));

        const request = {
            method: 'POST',
            url: 'https://example.test/leden/beheer/declareren/?avbk_share_target=1',
            formData: async () => fd,
        };
        let responsePromise;
        listeners.fetch({
            request,
            respondWith: (p) => { responsePromise = p; },
        });

        expect(responsePromise).toBeDefined();
        const response = await responsePromise;
        expect(response.status).toBe(303);
        expect(response.headers.get('location')).toBe('https://example.test/leden/beheer/declareren/?avbk_shared=1');

        const bucket = cacheApi.stores.get('avbk-shared-receipts-v1');
        expect(bucket.size).toBe(2);
        const saved = [...bucket.values()];
        expect(decodeURIComponent(saved[0].headers.get('X-AVBK-Filename'))).toBe('bon.jpg');
        expect(decodeURIComponent(saved[1].headers.get('X-AVBK-Filename'))).toBe('document.pdf');
    });

    it('ignores normal GET, non-share POST, and cross-origin POST requests', () => {
        const respondWith = vi.fn();
        listeners.fetch({ request: { method: 'GET', url: 'https://example.test/leden/beheer/declareren/?avbk_share_target=1' }, respondWith });
        listeners.fetch({ request: { method: 'POST', url: 'https://example.test/wp-admin/admin-ajax.php' }, respondWith });
        listeners.fetch({ request: { method: 'POST', url: 'https://other.test/leden/beheer/declareren/?avbk_share_target=1' }, respondWith });
        expect(respondWith).not.toHaveBeenCalled();
    });

    it('still redirects 303 if Cache Storage throws', async () => {
        cacheApi.open.mockRejectedValueOnce(new Error('quota'));
        const fd = new FormData();
        fd.append('receipt', new File(['x'], '', { type: 'image/png' }));
        let responsePromise;
        listeners.fetch({
            request: {
                method: 'POST',
                url: 'https://example.test/leden/beheer/declareren/?avbk_share_target=1',
                formData: async () => fd,
            },
            respondWith: (p) => { responsePromise = p; },
        });
        const response = await responsePromise;
        expect(response.status).toBe(303);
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
});
