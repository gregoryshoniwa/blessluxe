<script>
import SearchOverlay from './SearchOverlay.vue';
import { affiliateStore } from '../affiliate-store.js';
import { authStore } from '../auth-store.js';
import { siteLinks } from '../site-links.js';
import { cart, state as bagState } from '../cart-store.js';
import MobileNavDrawer from './MobileNavDrawer.vue';
import NotificationsBell from './NotificationsBell.vue';
import { api } from '../../lib/api.js';

export default {
    name: 'StoreHeader',
    components: { SearchOverlay, MobileNavDrawer, NotificationsBell },
    data() {
        return {
            scrolled: false,
            activeMenu: null,
            headings: [],
            bag: bagState,        // the one bag: badge here, lines in the drawer
            bagBump: false,       // the count pops when it goes up
            nav: siteLinks.state, // which fixed entries staff have switched on
            wishCount: 0,
            // Sizes held in series: shown with the saved pieces on /wishlist.
            heldCount: 0,
            // Shared, so the menu, Home and the Series page all agree on whose
            // shop this is (see affiliate-store.js).
            shop: affiliateStore.state,
            auth: authStore.state,
            searchOpen: false,
            mobileNavOpen: false,
            showroomMenu: [
                { label: 'Avatars',     href: '/showroom/avatars' },
                { label: 'Logos',       href: '/showroom/logos' },
                { label: 'My Products', href: '/showroom/my-products' },
                { label: 'Studio',      href: '/showroom/studio' },
                { label: 'Generations', href: '/showroom/generations' },
            ],
        };
    },
    computed: {
        affiliate() { return this.shop.affiliate; },
        curated() { return affiliateStore.isCurated(); },
        // A curated shop lists the series of the pieces its affiliate picked (and their own): the link shows while there are any.
        shopSeries() { return this.shop.affiliate ? affiliateStore.showsSeries() : true; },
        /** Staff switch these on at /admin/content; until then the menu hasn't got them. */
        showsLink() {
            const on = new Set([...this.nav.header].map((l) => l.key));

            return (key) => on.has(key);
        },
        // Members-only menu entries (Show Room) are only offered to members.
        signedIn() { return this.auth.signedIn; },
        navLinks() {
            // Map API headings into the same shape the template used to hardcode.
            // The department you're in stays marked — the header is the only
            // place that says so since the shop's own tabs were removed.
            const q = this.$route.path === '/shop' ? this.$route.query : null;
            // Sale left the menu when the Fitting Room went in; staff can bring it back at /admin/content.
            return this.headings.filter((h) => !h.is_sale || this.showsLink('sale')).map((h) => ({
                label: h.name,
                handle: h.handle,
                isSale: h.is_sale,
                current: !!q && (h.is_sale
                    ? q.sale === 'true'
                    : q.heading === h.handle || (h.catalogues || []).some((c) => c.handle === q.catalogue)),
                href: h.is_sale ? '/shop?sale=true' : `/shop?heading=${h.handle}`,
                submenu: (h.catalogues || []).map((c) => ({
                    label: c.name,
                    count: c.count || 0,
                    href: `/shop?catalogue=${c.handle}`,
                })),
            }));
        },
    },
    mounted() {
        siteLinks.load();
        window.addEventListener('scroll', this.handleScroll, { passive: true });
        authStore.refresh();
        window.addEventListener('blessluxe:cart-updated', this.fetchCartCount);
        window.addEventListener('blessluxe:affiliate-changed', this.onAffiliateChanged);
        window.addEventListener('blessluxe:wishlist-updated', this.syncWishCount);
        window.addEventListener('blessluxe:search-open', this.openSearch);
        this.handleScroll();
        this.fetchHeadings();
        this.fetchCartCount();
        this.fetchAffiliate();
        this.syncWishCount();
        this.syncHeldCount();
    },
    beforeUnmount() {
        window.removeEventListener('scroll', this.handleScroll);
        window.removeEventListener('blessluxe:cart-updated', this.fetchCartCount);
        window.removeEventListener('blessluxe:affiliate-changed', this.onAffiliateChanged);
        window.removeEventListener('blessluxe:wishlist-updated', this.syncWishCount);
        window.removeEventListener('blessluxe:search-open', this.openSearch);
    },
    watch: {
        // Something went into the bag: the count pops so the eye goes to it.
        'bag.itemCount'(n, was) { if (n > was) { this.bagBump = false; this.$nextTick(() => { this.bagBump = true; }); } },
        '$route'(to, from) {
            // Leaving a series page is when a size was most likely just held or let go: the heart's count follows.
            if ((from?.path || '').startsWith('/shop/series/') || to.path === '/wishlist') this.syncHeldCount();
            // Close any open drawers when navigating.
            this.mobileNavOpen = false;
            this.searchOpen = false;
            this.activeMenu = null;
        },
    },
    methods: {
        handleScroll() {
            this.scrolled = window.scrollY > 24;
        },
        async fetchHeadings() {
            try {
                const res = await fetch('/api/store/headings', { cache: 'no-store' });
                if (!res.ok) return;
                const data = await res.json();
                this.headings = data.headings || [];
            } catch {
                /* nav silently falls back to empty; safe on first paint */
            }
        },
        openBag() { cart.show(); },
        // The badge and the drawer read one bag. Pages that change the cart
        // without the store (the cart page itself) still announce it, and this
        // re-reads — `refresh()` stays silent so that can't loop.
        async fetchCartCount() {
            try {
                await cart.refresh();
            } catch {
                /* keep the last known count rather than flashing zero */
            }
        },
        fetchAffiliate() { return affiliateStore.refresh(); },
        /**
         * The shop changed (an affiliate link was opened, or × was pressed).
         * The server narrows the menu to a curated shop's own categories, so
         * the menu has to be asked for again — but only now, not on first load,
         * where the first request already carried the session.
         */
        async onAffiliateChanged() {
            await affiliateStore.refresh();
            this.fetchHeadings();
        },
        // Sizes held in series are on the Wishlist page too, so they count on its heart.
        async syncHeldCount() {
            try { this.heldCount = (await api.get('/api/store/series/mine?count=1')).count || 0; } catch { /* the heart still works */ }
        },
        syncWishCount() {
            // Lazy require so we don't pull the store before boot.
            import('../wishlist-store.js').then(({ wishlist }) => {
                this.wishCount = wishlist.count();
            });
        },
        openSearch() { this.searchOpen = true; },
        closeSearch() { this.searchOpen = false; },
        openMobileNav() { this.mobileNavOpen = true; },
        closeMobileNav() { this.mobileNavOpen = false; },
        clearAffiliate() { return affiliateStore.clear(); },
    },
};
</script>

<template>
    <SearchOverlay :open="searchOpen" @close="closeSearch" />
    <MobileNavDrawer :open="mobileNavOpen" :nav-links="navLinks" :show-packs="shopSeries" :show-showroom="signedIn" @close="closeMobileNav" @open-search="openSearch" />

    <header
        :class="[
            'sticky top-0 z-40 transition-all duration-300 border-b border-gold/10',
            scrolled ? 'bg-cream/95 backdrop-blur shadow-sm' : 'bg-cream/80',
        ]"
    >
        <!-- Affiliate attribution pill — sits above the nav so it's visible
             from any page in the funnel without crowding the brand row. -->
        <div v-if="affiliate" class="bg-gold/15 border-b border-gold/20">
            <div class="max-w-[1600px] mx-auto px-[5%] py-1.5 flex items-center justify-center gap-3 text-[10px] tracking-[0.32em] uppercase text-gold-dark">
                <span class="hidden sm:inline">Shopping via</span>
                <span class="font-mono font-semibold">{{ affiliate.code }}</span>
                <span v-if="affiliate.name && affiliate.name !== affiliate.code" class="hidden sm:inline">· {{ affiliate.name }}</span>
                <button @click="clearAffiliate" class="ml-1 -my-3 w-11 h-11 inline-flex items-center justify-center text-base text-black/40 hover:text-black transition-colors" title="Stop shopping via this affiliate" aria-label="Stop shopping via this affiliate">×</button>
            </div>
        </div>

        <div class="max-w-[1600px] mx-auto px-[5%]">
            <div class="flex items-center justify-between py-4">
                <button @click="openMobileNav" class="lg:hidden p-2 -ml-2 hover:text-gold transition-colors" aria-label="Open menu">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6.75h16.5M3.75 12h16.5M3.75 17.25h16.5" />
                    </svg>
                </button>

                <router-link to="/" class="flex items-center flex-shrink-0">
                    <img
                        src="/logo-header.png"
                        alt="BLESSLUXE"
                        :class="[
                            'w-auto transition-all duration-300 -my-4',
                            scrolled ? 'h-14 sm:h-16' : 'h-16 sm:h-20',
                        ]"
                    />
                </router-link>

                <nav class="hidden lg:flex items-center gap-8">
                    <!-- In a curated affiliate shop only while it lists a series (one of its picked pieces, or its own). -->
                    <router-link
                        v-if="shopSeries && showsLink('series')"
                        to="/shop/series"
                        active-class="!text-gold"
                        exact-active-class="!text-gold"
                        class="font-body text-sm font-medium tracking-widest uppercase py-3 text-black hover:text-gold transition-colors"
                    >
                        Series
                    </router-link>
                    <div
                        v-for="link in navLinks"
                        :key="link.handle"
                        class="relative"
                        @mouseenter="activeMenu = link.submenu.length ? link.handle : null"
                        @mouseleave="activeMenu = null"
                    >
                        <router-link
                            :to="link.href"
                            :class="[
                                'relative flex items-center gap-1.5 font-body text-sm font-medium tracking-widest uppercase py-3 transition-colors',
                                link.isSale ? 'text-red-600' : (link.current ? 'text-gold' : 'text-black hover:text-gold'),
                                activeMenu === link.handle && !link.isSale && 'text-gold',
                            ]"
                            :aria-current="link.current ? 'page' : null"
                        >
                            {{ link.label }}
                            <!-- A gold rule under the department you're in. -->
                            <span :class="['absolute left-0 right-0 bottom-1 h-px origin-left transition-transform duration-300', link.isSale ? 'bg-red-600' : 'bg-gold', link.current ? 'scale-x-100' : 'scale-x-0']"></span>
                            <svg
                                v-if="link.submenu.length"
                                :class="['w-3.5 h-3.5 transition-transform', activeMenu === link.handle ? 'rotate-180' : '']"
                                fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"
                            >
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                            </svg>
                        </router-link>
                        <div v-if="link.submenu.length && activeMenu === link.handle" class="absolute left-0 top-full pt-3 z-30">
                            <div class="bg-white shadow-xl border border-gold/10 min-w-[220px] py-3">
                                <router-link
                                    v-for="sub in link.submenu"
                                    :key="sub.href"
                                    :to="sub.href"
                                    class="flex items-baseline justify-between gap-6 px-5 py-2 text-sm text-black/80 hover:text-gold hover:bg-cream-dark transition-colors"
                                >
                                    <span>{{ sub.label }}</span>
                                    <span v-if="sub.count" class="text-xs text-black/40 tabular-nums">{{ sub.count }}</span>
                                </router-link>
                            </div>
                        </div>
                    </div>

                    <router-link
                        v-if="showsLink('fitting')"
                        to="/fitting-room"
                        active-class="text-gold"
                        class="font-body text-sm font-medium tracking-widest uppercase py-3 text-black hover:text-gold transition-colors whitespace-nowrap"
                    >
                        Fitting Room
                    </router-link>

                    <router-link
                        v-if="showsLink('hive')"
                        to="/hive"
                        active-class="text-gold"
                        class="font-body text-sm font-medium tracking-widest uppercase py-3 text-black hover:text-gold transition-colors"
                    >
                        Hive
                    </router-link>

                    <!-- Show Room — members only. Offering it to a visitor who
                         isn't signed in just walks them into a login wall. -->
                    <div
                        v-if="signedIn && showsLink('showroom')"
                        class="relative"
                        @mouseenter="activeMenu = 'showroom'"
                        @mouseleave="activeMenu = null"
                    >
                        <router-link
                            to="/showroom"
                            :class="[
                                'relative flex items-center gap-1.5 font-body text-sm font-medium tracking-widest uppercase py-3 transition-colors text-black hover:text-gold',
                                activeMenu === 'showroom' && 'text-gold',
                            ]"
                        >
                            Show Room
                            <svg
                                :class="['w-3.5 h-3.5 transition-transform', activeMenu === 'showroom' ? 'rotate-180' : '']"
                                fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"
                            >
                                <path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" />
                            </svg>
                        </router-link>
                        <div v-if="activeMenu === 'showroom'" class="absolute left-0 top-full pt-3 z-30">
                            <div class="bg-white shadow-xl border border-gold/10 min-w-[220px] py-3">
                                <router-link
                                    v-for="sub in showroomMenu"
                                    :key="sub.href"
                                    :to="sub.href"
                                    class="block px-5 py-2 text-sm text-black/80 hover:text-gold hover:bg-cream-dark transition-colors"
                                >
                                    {{ sub.label }}
                                </router-link>
                            </div>
                        </div>
                    </div>
                </nav>

                <div class="flex items-center gap-0 sm:gap-1.5">
                    <button @click="openSearch" class="p-2 min-w-10 min-h-11 inline-flex items-center justify-center hover:text-gold transition-colors" aria-label="Search">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="m21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607Z" />
                        </svg>
                    </button>
                    <NotificationsBell />
                    <router-link to="/account" class="p-2 min-w-10 min-h-11 inline-flex items-center justify-center hover:text-gold transition-colors" aria-label="Account">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 6a3.75 3.75 0 1 1-7.5 0 3.75 3.75 0 0 1 7.5 0ZM4.501 20.118a7.5 7.5 0 0 1 14.998 0A17.933 17.933 0 0 1 12 21.75c-2.676 0-5.216-.584-7.499-1.632Z" />
                        </svg>
                    </router-link>
                    <router-link to="/wishlist" class="p-2 min-w-10 min-h-11 hidden min-[360px]:inline-flex items-center justify-center hover:text-gold transition-colors relative" aria-label="Wishlist and the sizes you are holding">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                        </svg>
                        <span
                            v-if="wishCount + heldCount > 0"
                            class="absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 bg-black text-white text-[10px] font-semibold rounded-full flex items-center justify-center"
                        >
                            {{ wishCount + heldCount > 99 ? '99+' : wishCount + heldCount }}
                        </span>
                    </router-link>
                    <button @click="openBag" class="p-2 min-w-10 min-h-11 inline-flex items-center justify-center hover:text-gold transition-colors relative" aria-label="Cart">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 1 0-7.5 0v4.5m11.356-1.993 1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 0 1-1.12-1.243l1.264-12A1.125 1.125 0 0 1 5.513 7.5h12.974c.576 0 1.059.435 1.119 1.007ZM8.625 10.5a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Zm7.5 0a.375.375 0 1 1-.75 0 .375.375 0 0 1 .75 0Z" />
                        </svg>
                        <span
                            v-if="bag.itemCount > 0"
                            :class="['absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 bg-gold text-white text-[10px] font-semibold rounded-full flex items-center justify-center', bagBump && 'pop-once']"
                            @animationend="bagBump = false"
                        >
                            {{ bag.itemCount > 99 ? '99+' : bag.itemCount }}
                        </span>
                    </button>
                </div>
            </div>
        </div>
    </header>
</template>
