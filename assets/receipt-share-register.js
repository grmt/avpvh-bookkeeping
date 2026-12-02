(function () {
    if (!('serviceWorker' in navigator)) return;
    const link = document.querySelector('link[rel="manifest"][data-avbk-sw]');
    if (!link?.dataset.avbkSw) return;
    navigator.serviceWorker.register(link.dataset.avbkSw, {
        scope: link.dataset.avbkScope || '/',
    }).catch(function () {});
})();
