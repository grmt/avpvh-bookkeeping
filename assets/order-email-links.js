/** Shared text and account-link formatting for order email checks. */
(function () {
    function text(value) {
        const entities = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
        return String(value || '').replace(/[&<>"']/g, char => entities[char]);
    }
    function href(value, authOrigin) {
        const fallback = '/avpvh-login/';
        try {
            const url = new URL(value || fallback, window.location.origin);
            const local = url.origin === window.location.origin && url.protocol === window.location.protocol;
            // Without single sign-on there is no account site: only links on this site.
            const auth = authOrigin ? new URL(authOrigin) : null;
            const account = auth !== null && url.protocol === 'https:' && auth.protocol === 'https:' && url.origin === auth.origin;
            if (!url.username && !url.password && (local || account)) return text(url.href);
        } catch (error) {
            return fallback;
        }
        return fallback;
    }
    window.AVBKOrderEmailLinks = Object.freeze({ text, href });
})();
