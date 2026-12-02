(function () {
    const link = document.querySelector('link[rel="manifest"][data-avbk-sw]');
    if (!link?.dataset.avbkSw) return;
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register(link.dataset.avbkSw, {
            scope: link.dataset.avbkScope || '/',
        }).catch(function () {});
    }

    const sharePage = link.dataset.avbkSharePage || '';
    if (!sharePage || typeof caches === 'undefined' || typeof caches.open !== 'function') return;

    const norm = function (path) { return path.endsWith('/') ? path : path + '/'; };
    let target;
    try {
        target = new URL(sharePage, window.location.origin);
    } catch (error) {
        return;
    }
    const here = norm(window.location.pathname);
    if (target.origin !== window.location.origin || here === norm(target.pathname) || here.includes('/avpvh-login/')) {
        return;
    }

    const TTL_MS = 20 * 60 * 1000;
    caches.open('avbk-shared-receipts-v1').then(async function (cache) {
        const keys = await cache.keys();
        if (!keys.length) return;
        const responses = await Promise.all(keys.map(function (req) { return cache.match(req); }));
        const now = Date.now();
        const hasFresh = responses.some(function (res) {
            const sharedAt = Number(res?.headers.get('X-AVBK-Shared-At') || '0');
            const age = now - sharedAt;
            return Boolean(sharedAt) && age <= TTL_MS && age >= -5 * 60 * 1000;
        });
        if (hasFresh) {
            target.searchParams.set('avbk_shared', '1');
            window.location.replace(target.href);
        }
    }).catch(function () {});
})();
