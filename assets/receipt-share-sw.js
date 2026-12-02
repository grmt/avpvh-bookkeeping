const AVBK_SHARE_CACHE = 'avbk-shared-receipts-v1';
const AVBK_SHARE_PREFIX = '/__avbk_shared_receipt__/';
const AVBK_SHARE_MAX_FILES = 20;

const AVBK_SHARE_MIME_EXT = {
    'image/jpeg': 'jpg',
    'image/png': 'png',
    'image/webp': 'webp',
    'image/heic': 'heic',
    'image/heif': 'heif',
    'application/pdf': 'pdf',
};

function avbkShareFilename(rawName, mimeType, index) {
    const clean = String(rawName || '').trim().replaceAll(/[/\\]/g, '_');
    const ext = AVBK_SHARE_MIME_EXT[String(mimeType || '').toLowerCase()] || '';
    if (clean && /\.[a-z0-9]{2,5}$/i.test(clean)) {
        return clean;
    }
    const base = clean || 'bonnetje-' + (index + 1);
    return ext ? base + '.' + ext : base;
}

async function avbkHandleSharePost(request, cacheStorage) {
    const url = new URL(request.url);
    const target = new URL(url.pathname, url.origin);
    target.searchParams.set('avbk_shared', '1');

    try {
        const formData = await request.formData();
        const items = formData.getAll('receipt').filter(function (entry) {
            return entry && typeof entry.arrayBuffer === 'function' && entry.size > 0;
        }).slice(0, AVBK_SHARE_MAX_FILES);

        if (items.length > 0) {
            const cache = await cacheStorage.open(AVBK_SHARE_CACHE);
            const stamp = Date.now();
            await Promise.all(items.map(function (file, index) {
                const mime = file.type || 'application/octet-stream';
                const filename = avbkShareFilename(file.name, mime, index);
                const key = new URL(AVBK_SHARE_PREFIX + stamp + '-' + index, url.origin).href;
                const response = new Response(file, {
                    headers: {
                        'Content-Type': mime,
                        'X-AVBK-Filename': encodeURIComponent(filename),
                    },
                });
                return cache.put(key, response);
            }));
        }
    } catch (error) {
        // Still redirect to the declaration form even if storage was unavailable.
    }

    return Response.redirect(target.href, 303);
}

self.addEventListener('install', function () {
    self.skipWaiting();
});

self.addEventListener('activate', function (event) {
    event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', function (event) {
    if (event.request.method !== 'POST') {
        return;
    }
    const url = new URL(event.request.url);
    if (url.origin !== self.location.origin || url.searchParams.get('avbk_share_target') !== '1') {
        return;
    }
    event.respondWith(avbkHandleSharePost(event.request, caches));
});
