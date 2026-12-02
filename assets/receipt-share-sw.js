// Canonical allowlist lives in AVBK_Reimbursements::ALLOWED_MIMES (includes/class-reimbursements.php).
const AVBK_SHARE_CACHE = 'avbk-shared-receipts-v1';
const AVBK_SHARE_PREFIX = '/__avbk_shared_receipt__/';
const AVBK_SHARE_SUBPATH = 'leden/beheer/declareren';
const AVBK_SHARE_MAX_FILES = 20;
const AVBK_SHARE_MAX_BYTES = 25 * 1024 * 1024;

const AVBK_SHARE_MIME_EXT = {
    'image/jpeg': 'jpg',
    'image/png': 'png',
    'image/webp': 'webp',
    'image/heic': 'heic',
    'image/heif': 'heif',
    'application/pdf': 'pdf',
};
const AVBK_SHARE_ALLOWED_EXTS = new Set(['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif', 'pdf']);

function avbkShareFilename(rawName, mimeType, index) {
    const clean = String(rawName || '').trim().replaceAll(/[/\\]/g, '_');
    const match = /\.([a-z0-9]{1,8})$/i.exec(clean);
    if (match && AVBK_SHARE_ALLOWED_EXTS.has(match[1].toLowerCase())) {
        return clean;
    }
    const ext = AVBK_SHARE_MIME_EXT[String(mimeType || '').toLowerCase()] || '';
    if (!ext) {
        return null;
    }
    const stem = match ? clean.slice(0, -match[0].length) : clean;
    return (stem || 'bonnetje-' + (index + 1)) + '.' + ext;
}

function avbkSharePath(location) {
    const base = (location && location.pathname) || '/';
    const dir = base.endsWith('/') ? base : base.slice(0, base.lastIndexOf('/') + 1);
    return dir + AVBK_SHARE_SUBPATH;
}

function avbkIsShareRequest(request, location) {
    const destOk = request.destination === 'document' || request.destination === '';
    if (request.method !== 'POST' || request.mode !== 'navigate' || !destOk) {
        return false;
    }
    const url = new URL(request.url);
    const sharePath = avbkSharePath(location);
    const pathOk = url.pathname === sharePath || url.pathname === sharePath + '/';
    if (url.origin !== location.origin || !pathOk || url.searchParams.get('avbk_share_target') !== '1') {
        return false;
    }
    if (request.referrer) {
        try {
            if (new URL(request.referrer).origin !== location.origin) {
                return false;
            }
        } catch (error) {
            // Reject malformed referrer URLs.
            return false;
        }
    }
    return true;
}

async function avbkHandleSharePost(request, cacheStorage) {
    const url = new URL(request.url);
    const target = new URL(url.pathname, url.origin);
    target.searchParams.set('avbk_shared', '1');

    try {
        const formData = await request.formData();
        const items = formData.getAll('receipt').filter(function (entry) {
            return entry && typeof entry.arrayBuffer === 'function' && entry.size > 0 && entry.size <= AVBK_SHARE_MAX_BYTES;
        }).slice(0, AVBK_SHARE_MAX_FILES);

        const valid = [];
        items.forEach(function (file, index) {
            const mime = file.type || 'application/octet-stream';
            const filename = avbkShareFilename(file.name, mime, index);
            if (filename) {
                valid.push({ file: file, mime: mime, filename: filename });
            }
        });

        if (valid.length > 0) {
            const cache = await cacheStorage.open(AVBK_SHARE_CACHE);
            const stamp = Date.now();
            await Promise.all(valid.map(function (item, index) {
                const key = new URL(AVBK_SHARE_PREFIX + stamp + '-' + index, url.origin).href;
                const response = new Response(item.file, {
                    headers: {
                        'Content-Type': item.mime,
                        'X-AVBK-Filename': encodeURIComponent(item.filename),
                        'X-AVBK-Shared-At': String(stamp),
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
    if (!avbkIsShareRequest(event.request, self.location)) {
        return;
    }
    event.respondWith(avbkHandleSharePost(event.request, caches));
});
