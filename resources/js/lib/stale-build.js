/**
 * A tab left open across a deploy still runs the OLD build. Every page's code is a
 * lazily loaded file with a hashed name (Home-3f2a.js), and a deploy replaces those
 * files — so the next click asks for one that no longer exists, the import fails,
 * and Vue Router quietly cancels the navigation: the menu and the logo "do nothing"
 * until the page is refreshed (the owner hit exactly this, Dec 2026).
 *
 * The cure is the refresh the shopper would have done: load the page they clicked,
 * fresh, from the server. Guarded so a real outage can't reload in a loop.
 */
const CHUNK_FAILED = /dynamically imported module|Importing a module script failed|error loading dynamically imported module|Failed to load module script|valid JavaScript MIME type|Unable to preload CSS|Loading (CSS )?chunk .* failed/i;
const GUARD_KEY = 'blessluxe:stale-reload';
const GUARD_MS = 15000;

export function isStaleBuildError(err) {
    return CHUNK_FAILED.test(String(err?.message || err || ''));
}

function reloadTo(path) {
    try {
        const last = Number(sessionStorage.getItem(GUARD_KEY) || 0);
        if (Date.now() - last < GUARD_MS) return false;   // just tried — don't loop
        sessionStorage.setItem(GUARD_KEY, String(Date.now()));
    } catch { /* private mode: reload once anyway */ }
    if (path && path !== window.location.pathname + window.location.search + window.location.hash) {
        window.location.assign(path);
    } else {
        window.location.reload();
    }
    return true;
}

export function recoverFromStaleBuild(router) {
    // Where the shopper was going, so a failure mid-navigation lands them THERE.
    let going = null;
    router.beforeEach((to) => { going = to.fullPath; });
    router.afterEach(() => { going = null; });
    router.onError((err, to) => {
        const target = to?.fullPath || going;
        going = null;
        if (isStaleBuildError(err)) reloadTo(target);
    });
    // Vite's own signal that a file it preloads (JS or CSS) could not be fetched —
    // also outside a navigation, e.g. a component loaded on demand.
    window.addEventListener('vite:preloadError', () => {
        reloadTo(going || router.currentRoute.value?.fullPath);
    });
}
