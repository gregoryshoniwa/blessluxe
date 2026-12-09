import { reactive } from 'vue';

/**
 * Google Analytics, and only after the visitor said yes.
 *
 * The privacy page promises it: nothing from Google is loaded, and no analytics cookie is
 * set, until "OK" is pressed on the bar (ConsentBar.vue). "No thanks" is remembered too,
 * and the choice can be changed from the privacy page. With no tag id on the server
 * (GOOGLE_TAG_ID) none of this exists — no bar, no script.
 *
 * Page views need no code here: GA4's enhanced measurement counts a page each time the
 * address changes, which is how this shop moves between pages.
 */
const KEY = 'blessluxe:analytics';      // 'yes' | 'no'
const id = document.querySelector('meta[name="google-tag"]')?.content || '';

function stored() {
    try { return localStorage.getItem(KEY); } catch { return null; }
}

export const analytics = reactive({
    available: id !== '',
    choice: stored(),                   // null until they choose
});

let loaded = false;
function load() {
    if (loaded || !id) return;
    loaded = true;
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date());
    const s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtm.js?id=' + encodeURIComponent(id);
    document.head.appendChild(s);
}

export function choose(yes) {
    analytics.choice = yes ? 'yes' : 'no';
    try { localStorage.setItem(KEY, analytics.choice); } catch { /* private mode: asked again next visit */ }
    if (yes) load();
    // Saying no after a yes: Google's script is already on this page, so it stops with the next page load.
}

/** Ask again (the link on the privacy page). */
export function reopen() {
    analytics.choice = null;
    try { localStorage.removeItem(KEY); } catch { /* nothing kept */ }
}

/** A shopping event, by GA4's own names (add_to_cart, begin_checkout, purchase). Nothing is sent without a yes. */
export function track(name, params = {}) {
    if (analytics.choice !== 'yes' || !window.gtag) return;
    try { window.gtag('event', name, params); } catch { /* analytics never breaks the shop */ }
}

if (analytics.choice === 'yes') load();
