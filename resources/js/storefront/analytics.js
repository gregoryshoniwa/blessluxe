import { reactive } from 'vue';

/**
 * Google Analytics on the shop — on for every visitor unless they switched it off.
 *
 * The owner's choice (Dec 2026): the shop serves Zimbabwe and southern Africa for now, so
 * the tag simply loads (the first version asked first, with a bar; nobody saw data and
 * Google's own installer could not find the tag). It is loaded by the shell
 * (store.blade.php), not here, so it is there from the first paint. What is kept from
 * the first version is the way OUT: the privacy page's switch stores "no" on this device
 * and the shell then loads nothing from Google. With no GOOGLE_TAG_ID there is no tag.
 *
 * Page views need no code: GA4's enhanced measurement counts a page each time the address
 * changes, which is how this shop moves between pages.
 */
const KEY = 'blessluxe:analytics';      // 'no' = switched off on this device
const id = document.querySelector('meta[name="google-tag"]')?.content || '';

function off() {
    try { return localStorage.getItem(KEY) === 'no'; } catch { return false; }
}

export const analytics = reactive({ available: id !== '', off: off() });

/** The privacy page's switch. Off takes full effect from the next page load (Google's script is already on this one). */
export function setAnalytics(on) {
    analytics.off = !on;
    try { on ? localStorage.removeItem(KEY) : localStorage.setItem(KEY, 'no'); } catch { /* private mode: nothing to keep */ }
}

/** A shopping event, by GA4's own names (add_to_cart, begin_checkout, purchase). */
export function track(name, params = {}) {
    if (analytics.off || !window.gtag) return;
    try { window.gtag('event', name, params); } catch { /* analytics never breaks the shop */ }
}
