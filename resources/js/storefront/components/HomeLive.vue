<script>
import { ArrowRight, Star, Send, Flame } from 'lucide-vue-next';

/**
 * The panel beside the home page's hero: what is happening at the shop, rolling past.
 * Two kinds of line, both read from /api/store/home/live (App\Services\HomeLive) and each
 * a link to the thing it talks about:
 *   - what CUSTOMERS did — sizes held and paid in series, series nearly full, reviews,
 *     the month's top buyers and affiliate shops, pieces sold;
 *   - what the SHOP did — series it opened, pieces that came in, a series' own closing date.
 * Customer lines come first in every round, so they lead whenever there are any.
 *
 * On a computer it rolls upward by itself and STOPS under a pointer or a keyboard. On a
 * phone it is one strip to swipe sideways under the hero — the picture keeps its height.
 * For anyone who asked for less motion nothing rolls or shines.
 *
 * At its foot, the way into the shop's Telegram channel — the one thing here that is
 * dressed to be noticed (the owner asked for it "shining, on fire").
 */
const LABELS = { all: 'All', fresh: 'New', closing: 'Closing', series: 'Series', review: 'Reviews', buyer: 'Top buyers', affiliate: 'Affiliates' };
const GROUP = { joined: 'series', filling: 'series', open: 'series', opened: 'fresh', arrived: 'fresh', closing: 'closing', review: 'review', buyer: 'buyer', affiliate: 'affiliate', sold: 'all' };
// The small coloured word over each line: what kind of news it is.
const TAGS = {
    joined: ['Size taken', 'text-gold-dark'], filling: ['Filling', 'text-gold-dark'], opened: ['New series', 'text-emerald-700'], open: ['Open now', 'text-emerald-700'],
    arrived: ['Just in', 'text-sky-700'], closing: ['Closing', 'text-orange-700'], review: ['Review', 'text-black/50'], buyer: ['Top buyer', 'text-gold-dark'],
    affiliate: ['Affiliate shop', 'text-gold-dark'], sold: ['Sold', 'text-black/50'],
};
const MAX = 36;      // lines in one round of the roll

export default {
    name: 'HomeLive',
    components: { ArrowRight, Star, Send, Flame },
    props: { items: { type: Array, required: true }, days: { type: Number, default: 30 }, telegram: { type: String, default: '' } },
    data() {
        return {
            filter: 'all', now: Date.now(), timer: null, tags: TAGS,
            still: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches,
            wide: window.matchMedia?.('(min-width: 1024px)').matches ?? true, media: null,
        };
    },
    computed: {
        // Only the chips that have something behind them.
        chips() {
            const have = new Set(this.items.map((i) => GROUP[i.kind]));
            return Object.keys(LABELS).filter((k) => k === 'all' || have.has(k)).map((k) => ({ key: k, label: LABELS[k] }));
        },
        // One stream, the kinds taking turns — customers' lines first in each round — so it is never ten of the same thing.
        mixed() {
            // A series already shown as closing or filling is not also listed as merely open.
            const said = new Set(this.items.filter((i) => i.kind === 'closing' || i.kind === 'filling').map((i) => i.to));
            const queues = {};
            for (const i of this.items) {
                if ((i.kind === 'open' || i.kind === 'opened') && said.has(i.to)) continue;
                (queues[i.kind] ||= []).push(i);
            }
            const order = ['joined', 'closing', 'opened', 'filling', 'arrived', 'review', 'open', 'sold', 'buyer', 'affiliate'].filter((k) => queues[k]);
            const out = [];
            while (out.length < MAX && order.some((k) => queues[k].length)) for (const k of order) if (queues[k].length && out.length < MAX) out.push(queues[k].shift());
            return out;
        },
        shown() { return this.filter === 'all' ? this.mixed : this.mixed.filter((i) => GROUP[i.kind] === this.filter); },
        rolls() { return this.wide && !this.still && this.shown.length >= 6; },
        // Drawn twice when it rolls, so the end meets the beginning.
        rows() { return this.rolls ? [...this.shown, ...this.shown] : this.shown; },
        speed() { return { animationDuration: `${this.shown.length * 3.4}s` }; },
    },
    mounted() {
        this.timer = setInterval(() => { this.now = Date.now(); }, 30000);
        this.media = window.matchMedia?.('(min-width: 1024px)');
        this.media?.addEventListener?.('change', this.resized);
    },
    beforeUnmount() { clearInterval(this.timer); this.media?.removeEventListener?.('change', this.resized); },
    methods: {
        resized(e) { this.wide = e.matches; },
        ago(iso) {
            const mins = Math.floor((this.now - new Date(iso).getTime()) / 60000);
            if (mins < 60) return mins < 1 ? 'just now' : `${mins}m ago`;
            const hrs = Math.floor(mins / 60);
            return hrs < 24 ? `${hrs}h ago` : `${Math.floor(hrs / 24)}d ago`;
        },
        /** A series' own closing date, said the way a person would: today, tomorrow, or the day. */
        closes(iso) {
            const d = new Date(iso), days = Math.floor((new Date(d).setHours(0, 0, 0, 0) - new Date(this.now).setHours(0, 0, 0, 0)) / 86400000);
            if (days <= 0) return 'Closes today';
            if (days === 1) return 'Closes tomorrow';
            return 'Closes ' + d.toLocaleDateString(undefined, { weekday: 'long' });
        },
        tag(i) { return i.kind === 'closing' && i.closes ? this.closes(i.closes) : TAGS[i.kind]?.[0]; },
        sizesOpen(i) { return i.open === 1 ? 'one size still open' : `${i.open} sizes still open`; },
        ring(i) { return { background: `conic-gradient(var(--color-gold) ${Math.round((i.paid / i.total) * 100)}%, rgba(0,0,0,.1) 0)` }; },
    },
};
</script>

<template>
    <aside class="bg-white text-black flex flex-col min-h-0 overflow-hidden border-t lg:border-t-0 lg:border-l border-black/10" aria-label="Happening at BLESSLUXE">
        <header class="px-[5%] lg:px-5 pt-4 lg:pt-5 pb-3 shrink-0 border-b border-black/10">
            <p class="flex items-center gap-2 text-[11px] tracking-[0.25em] uppercase text-gold-dark font-semibold">
                <span class="w-2 h-2 rounded-full bg-emerald-500 live-now"></span>Happening at BLESSLUXE
            </p>
            <div class="scroll-strip flex gap-1.5 mt-3 -mx-1 px-1 scroll-px-1">
                <button
                    v-for="c in chips" :key="c.key" type="button"
                    :class="['px-3 min-h-11 lg:min-h-8 text-[11px] tracking-[0.12em] uppercase whitespace-nowrap border transition-colors', filter === c.key ? 'bg-gold border-gold text-white' : 'border-black/15 text-black/65 hover:border-gold hover:text-black']"
                    :aria-pressed="filter === c.key"
                    @click="filter = c.key"
                >{{ c.label }}</button>
            </div>
        </header>

        <!-- A computer: a column that rolls. A phone: one strip to swipe sideways. -->
        <div :class="['live-window relative lg:flex-1 lg:min-h-0', rolls ? 'lg:overflow-hidden is-rolling' : 'lg:overflow-y-auto']">
            <ul
                :key="filter"
                :class="[wide ? 'px-2' : 'scroll-strip gap-2.5 px-[5%] py-3 scroll-px-[5%]', rolls ? 'live-roll' : '']"
                :style="rolls ? speed : null"
            >
                <li v-for="(i, n) in rows" :key="i.key + '-' + n" class="flex-none w-[17rem] lg:w-auto snap-start" :aria-hidden="rolls && n >= shown.length ? 'true' : null">
                    <component
                        :is="i.to ? 'router-link' : 'div'" :to="i.to"
                        :tabindex="rolls && n >= shown.length ? -1 : null"
                        class="group flex items-center gap-3 px-3 py-2.5 min-h-[4.75rem] border border-black/10 lg:border-0 lg:border-b lg:border-black/[0.07] hover:bg-cream-dark/50 transition-colors"
                    >
                        <!-- What it is about: the piece's photo, a ring of how full, or a place on the board. -->
                        <span v-if="i.kind === 'filling'" class="relative w-12 h-12 rounded-full shrink-0 flex items-center justify-center" :style="ring(i)">
                            <img v-if="i.image" :src="i.image" alt="" class="w-10 h-10 rounded-full object-cover object-top" loading="lazy" />
                            <span v-else class="w-10 h-10 rounded-full bg-white flex items-center justify-center text-[11px]">{{ i.paid }}/{{ i.total }}</span>
                        </span>
                        <span v-else-if="i.kind === 'buyer' || i.kind === 'affiliate'" :class="['w-12 h-12 rounded-full shrink-0 flex items-center justify-center font-display text-lg', i.rank === 1 ? 'bg-gold text-white' : 'border border-gold/60 text-gold-dark']">{{ i.rank }}</span>
                        <span v-else-if="i.image" class="img-shine w-11 h-14 shrink-0 bg-cream-dark"><img :src="i.image" alt="" class="w-full h-full object-cover object-top" loading="lazy" /></span>
                        <span v-else class="w-11 h-14 shrink-0 bg-cream-dark"></span>

                        <span class="min-w-0 flex-1 text-[13px] leading-snug">
                            <span :class="['block text-[9px] tracking-[0.22em] uppercase font-semibold mb-0.5', tags[i.kind]?.[1]]">{{ tag(i) }}</span>
                            <template v-if="i.kind === 'joined'">
                                <span class="block truncate"><b v-if="i.who" class="text-gold-dark">{{ i.who }}</b><span v-else>Someone</span> took size <b>{{ i.size }}</b></span>
                                <span class="block text-xs text-black/55 truncate">{{ i.title }} · {{ ago(i.at) }}</span>
                            </template>
                            <template v-else-if="i.kind === 'filling'">
                                <span class="block truncate">{{ i.title }}</span>
                                <span class="block text-xs truncate"><b :class="i.needs === 1 ? 'text-gold-dark' : 'text-black/75'">{{ i.needs === 1 ? 'One more size to go' : i.needs + ' sizes still open' }}</b><span class="text-black/55"> · {{ i.paid }} of {{ i.total }} taken</span></span>
                            </template>
                            <template v-else-if="i.kind === 'opened' || i.kind === 'open' || i.kind === 'closing'">
                                <span class="block truncate">{{ i.title }}</span>
                                <span class="block text-xs text-black/55 truncate">
                                    <b v-if="i.kind === 'closing'" class="text-black/75 font-medium">{{ sizesOpen(i) }}</b>
                                    <template v-else><span v-if="i.sizes">Sizes {{ i.sizes }}</span></template>
                                    <template v-if="i.price"> · <b class="text-black/80 font-medium">{{ i.price }}</b></template>
                                </span>
                            </template>
                            <template v-else-if="i.kind === 'arrived'">
                                <span class="block truncate">{{ i.title }}</span>
                                <span class="block text-xs text-black/55 truncate"><b v-if="i.price" class="text-black/80 font-medium">{{ i.price }}</b><template v-if="i.local"> · In Zimbabwe</template></span>
                            </template>
                            <template v-else-if="i.kind === 'review'">
                                <span class="block line-clamp-2">“{{ i.said }}”</span>
                                <span class="flex items-center gap-1.5 text-xs text-black/55 mt-0.5 min-w-0">
                                    <span v-if="i.stars" class="inline-flex shrink-0" :aria-label="i.stars + ' out of 5 stars'"><Star v-for="s in 5" :key="s" :class="['w-3 h-3', s <= i.stars ? 'text-gold fill-current' : 'text-black/20']" /></span>
                                    <span class="truncate">{{ i.who }} · {{ i.title }}</span>
                                </span>
                            </template>
                            <template v-else-if="i.kind === 'buyer'">
                                <span class="block truncate"><b class="text-gold-dark">{{ i.who }}</b> — {{ i.pieces }} {{ i.pieces === 1 ? 'piece' : 'pieces' }}</span>
                                <span class="block text-xs text-black/55 truncate">{{ i.rank === 1 ? 'Most pieces' : 'No. ' + i.rank }} · last {{ days }} days</span>
                            </template>
                            <template v-else-if="i.kind === 'affiliate'">
                                <span class="block truncate"><b class="text-gold-dark">{{ i.who }}</b></span>
                                <span class="block text-xs text-black/55 truncate">{{ i.rank === 1 ? 'Top shop' : 'No. ' + i.rank }} · last {{ days }} days</span>
                            </template>
                            <template v-else>
                                <span class="block truncate">{{ i.title }}</span>
                                <span class="block text-xs text-black/55 truncate">{{ ago(i.at) }}</span>
                            </template>
                        </span>
                        <ArrowRight v-if="i.to" class="w-4 h-4 shrink-0 text-black/25 group-hover:text-gold group-hover:translate-x-0.5 transition" />
                    </component>
                </li>
            </ul>
        </div>

        <!-- The Telegram channel: the one thing here dressed to be noticed. Without a channel, the way to the series. -->
        <a v-if="telegram" :href="telegram" target="_blank" rel="noopener" class="tg-fire shrink-0 relative overflow-hidden flex items-center gap-3 pl-[5%] lg:pl-5 pr-24 py-3.5 min-h-[4.25rem] text-white">
            <span class="tg-plane relative w-10 h-10 rounded-full shrink-0 flex items-center justify-center"><Send class="w-[18px] h-[18px] -translate-x-px translate-y-px" /></span>
            <span class="min-w-0 flex-1 relative">
                <span class="flex items-center gap-1.5 text-[13px] font-semibold tracking-[0.14em] uppercase"><Flame class="tg-flame w-4 h-4 shrink-0" />Join us on Telegram</span>
                <span class="block text-xs text-white/80 truncate">Every new series, and the sizes still open</span>
            </span>
            <span class="relative shrink-0 border border-white/70 px-3 py-1.5 text-[11px] font-semibold tracking-[0.2em] uppercase">Join</span>
        </a>
        <router-link v-else to="/shop/series" class="shrink-0 flex items-center justify-between gap-3 px-[5%] lg:px-5 py-3.5 bg-gold text-white text-xs tracking-[0.2em] uppercase font-semibold hover:bg-gold-dark transition-colors">
            See every open series<ArrowRight class="w-4 h-4" />
        </router-link>
    </aside>
</template>

<style scoped>
/* The list is drawn twice and moved up by exactly one copy, so it never jumps. */
.live-roll { animation-name: live-roll; animation-timing-function: linear; animation-iteration-count: infinite; }
.live-window:hover .live-roll, .live-window:focus-within .live-roll { animation-play-state: paused; }
@keyframes live-roll { from { transform: translateY(0); } to { transform: translateY(-50%); } }
/* Rolling lines fade in at the bottom and out at the top instead of being cut by the panel's edge. */
.is-rolling { mask-image: linear-gradient(to bottom, transparent 0, #000 1.25rem, #000 calc(100% - 1.25rem), transparent 100%); }
.live-now { animation: live-now 2s ease-in-out infinite; }
@keyframes live-now { 0%, 100% { opacity: 1; } 50% { opacity: .3; } }

/* The Telegram bar: embers under black, a light that keeps crossing it, a flame that flickers. */
.tg-fire {
    background: linear-gradient(100deg, #140b02 0%, #3d1f04 38%, #a8480a 72%, #e8891c 100%);
    background-size: 180% 100%;
    animation: tg-embers 5s ease-in-out infinite;
    box-shadow: inset 0 1px 0 rgba(255, 200, 120, .35);
}
.tg-fire::after {
    content: ''; position: absolute; inset: 0; pointer-events: none;
    background: linear-gradient(105deg, transparent 35%, rgba(255, 236, 190, .55) 50%, transparent 65%);
    transform: translateX(-110%);
    animation: tg-shine 2.8s ease-in-out infinite;
}
.tg-fire:hover { filter: brightness(1.12); }
.tg-plane { background: #fff; color: #c2410c; animation: tg-pulse 1.8s ease-out infinite; }
.tg-flame { color: #ffd27a; transform-origin: 50% 90%; animation: tg-flicker 1.1s ease-in-out infinite; }
@keyframes tg-embers { 0%, 100% { background-position: 0% 0; } 50% { background-position: 100% 0; } }
@keyframes tg-shine { 0%, 35% { transform: translateX(-110%); } 80%, 100% { transform: translateX(110%); } }
@keyframes tg-pulse { 0% { box-shadow: 0 0 0 0 rgba(255, 190, 90, .85); } 100% { box-shadow: 0 0 0 14px rgba(255, 190, 90, 0); } }
@keyframes tg-flicker { 0%, 100% { transform: scale(1) rotate(-3deg); } 30% { transform: scale(1.18, 1.3) rotate(2deg); } 60% { transform: scale(.94, 1.08) rotate(-1deg); } }

@media (prefers-reduced-motion: reduce) {
    .live-roll, .live-now, .tg-fire, .tg-fire::after, .tg-plane, .tg-flame { animation: none; }
    .tg-fire::after { display: none; }
}
</style>
