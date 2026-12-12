<script>
import { ArrowRight, Star } from 'lucide-vue-next';

/**
 * The live panel beside the home page's hero: the shop's own activity rolling past —
 * sizes taken in series, series nearly full, what buyers wrote, this month's top buyers
 * and affiliate shops, pieces just sold. Every line comes from /api/store/home/live
 * (App\Services\HomeLive) and is a link to the thing it talks about.
 *
 * It rolls by itself and STOPS under a pointer or a keyboard, so a line can be read and
 * pressed. For anyone who asked their device for less motion it does not roll at all: it
 * is a list to scroll. With too few lines to fill the panel it also stays still — a short
 * list going round would only show that it is short.
 */
const LABELS = { all: 'All', series: 'Series', review: 'Reviews', buyer: 'Top buyers', affiliate: 'Affiliates' };
const GROUP = { joined: 'series', filling: 'series', review: 'review', buyer: 'buyer', affiliate: 'affiliate', sold: 'all' };

export default {
    name: 'HomeLive',
    components: { ArrowRight, Star },
    props: { items: { type: Array, required: true }, days: { type: Number, default: 30 } },
    data() {
        return { filter: 'all', now: Date.now(), timer: null, still: window.matchMedia?.('(prefers-reduced-motion: reduce)').matches };
    },
    computed: {
        // Only the chips that have something behind them.
        chips() {
            const have = new Set(this.items.map((i) => GROUP[i.kind]));
            return ['all', 'series', 'review', 'buyer', 'affiliate'].filter((k) => k === 'all' || have.has(k)).map((k) => ({ key: k, label: LABELS[k] }));
        },
        // One stream, the kinds taking turns, so the roll is never ten of the same thing.
        mixed() {
            const queues = {};
            for (const i of this.items) (queues[i.kind] ||= []).push(i);
            const order = ['joined', 'filling', 'review', 'buyer', 'sold', 'affiliate'].filter((k) => queues[k]);
            const out = [];
            while (order.some((k) => queues[k].length)) for (const k of order) if (queues[k].length) out.push(queues[k].shift());
            return out;
        },
        shown() { return this.filter === 'all' ? this.mixed : this.mixed.filter((i) => GROUP[i.kind] === this.filter); },
        rolls() { return !this.still && this.shown.length >= 6; },
        // Drawn twice when it rolls, so the end meets the beginning.
        rows() { return this.rolls ? [...this.shown, ...this.shown] : this.shown; },
        speed() { return { animationDuration: `${this.shown.length * 3.2}s` }; },
    },
    mounted() { this.timer = setInterval(() => { this.now = Date.now(); }, 30000); },
    beforeUnmount() { clearInterval(this.timer); },
    methods: {
        ago(iso) {
            const mins = Math.floor((this.now - new Date(iso).getTime()) / 60000);
            if (mins < 60) return mins < 1 ? 'just now' : `${mins}m ago`;
            const hrs = Math.floor(mins / 60);
            return hrs < 24 ? `${hrs}h ago` : `${Math.floor(hrs / 24)}d ago`;
        },
        ring(i) { return { background: `conic-gradient(var(--color-gold) ${Math.round((i.paid / i.total) * 100)}%, rgba(255,255,255,.18) 0)` }; },
    },
};
</script>

<template>
    <aside class="bg-black text-white flex flex-col min-h-0 overflow-hidden" aria-label="Live at BLESSLUXE">
        <header class="px-5 pt-5 pb-3 shrink-0">
            <p class="flex items-center gap-2 text-[11px] tracking-[0.25em] uppercase text-gold-light">
                <span class="w-2 h-2 rounded-full bg-red-500 live-now"></span>Live at BLESSLUXE
            </p>
            <div class="scroll-strip flex gap-1.5 mt-3 -mx-1 px-1 scroll-px-1">
                <button
                    v-for="c in chips" :key="c.key" type="button"
                    :class="['px-3 min-h-11 sm:min-h-9 text-[11px] tracking-[0.12em] uppercase whitespace-nowrap border transition-colors', filter === c.key ? 'bg-gold border-gold text-white' : 'border-white/25 text-white/75 hover:border-gold hover:text-white']"
                    :aria-pressed="filter === c.key"
                    @click="filter = c.key"
                >{{ c.label }}</button>
            </div>
        </header>

        <div :class="['live-window relative flex-1 min-h-0', rolls ? 'overflow-hidden' : 'overflow-y-auto']">
            <ul :key="filter" :class="['px-3', rolls ? 'live-roll' : '']" :style="rolls ? speed : null">
                <li v-for="(i, n) in rows" :key="i.key + '-' + n" :aria-hidden="rolls && n >= shown.length ? 'true' : null">
                    <component
                        :is="i.to ? 'router-link' : 'div'" :to="i.to"
                        :tabindex="rolls && n >= shown.length ? -1 : null"
                        class="group flex items-center gap-3 px-2 py-2.5 min-h-[4.25rem] border-b border-white/10 hover:bg-white/[0.07] transition-colors"
                    >
                        <!-- What it is about: the piece's photo, a ring of how full, or a place on the board. -->
                        <span v-if="i.kind === 'filling'" class="relative w-12 h-12 rounded-full shrink-0 flex items-center justify-center" :style="ring(i)">
                            <img v-if="i.image" :src="i.image" alt="" class="w-10 h-10 rounded-full object-cover object-top" loading="lazy" />
                            <span v-else class="w-10 h-10 rounded-full bg-black flex items-center justify-center text-[11px]">{{ i.paid }}/{{ i.total }}</span>
                        </span>
                        <span v-else-if="i.kind === 'buyer' || i.kind === 'affiliate'" :class="['w-12 h-12 rounded-full shrink-0 flex items-center justify-center font-display text-lg', i.rank === 1 ? 'bg-gold text-black' : 'border border-gold/60 text-gold-light']">{{ i.rank }}</span>
                        <img v-else-if="i.image" :src="i.image" alt="" class="w-12 h-12 object-cover object-top shrink-0 bg-white/10" loading="lazy" />
                        <span v-else class="w-12 h-12 shrink-0 bg-white/10"></span>

                        <span class="min-w-0 flex-1 text-sm leading-snug">
                            <template v-if="i.kind === 'joined'">
                                <span class="block truncate"><b v-if="i.who" class="text-gold-light">{{ i.who }}</b><span v-else>Someone</span> took size <b>{{ i.size }}</b></span>
                                <span class="block text-xs text-white/55 truncate">{{ i.title }} · {{ ago(i.at) }}</span>
                            </template>
                            <template v-else-if="i.kind === 'filling'">
                                <span class="block truncate">{{ i.title }}</span>
                                <span class="block text-xs truncate"><b :class="i.needs === 1 ? 'text-gold-light' : 'text-white/80'">{{ i.needs === 1 ? 'One more size and it ships' : i.needs + ' sizes still open' }}</b><span class="text-white/55"> · {{ i.paid }} of {{ i.total }} paid</span></span>
                            </template>
                            <template v-else-if="i.kind === 'review'">
                                <span class="block line-clamp-2">“{{ i.said }}”</span>
                                <span class="flex items-center gap-1.5 text-xs text-white/55 mt-0.5 min-w-0">
                                    <span v-if="i.stars" class="inline-flex shrink-0" :aria-label="i.stars + ' out of 5 stars'"><Star v-for="s in 5" :key="s" :class="['w-3 h-3', s <= i.stars ? 'text-gold fill-current' : 'text-white/25']" /></span>
                                    <span class="truncate">{{ i.who }} · {{ i.title }}</span>
                                </span>
                            </template>
                            <template v-else-if="i.kind === 'buyer'">
                                <span class="block truncate"><b class="text-gold-light">{{ i.who }}</b> — {{ i.pieces }} {{ i.pieces === 1 ? 'piece' : 'pieces' }}</span>
                                <span class="block text-xs text-white/55 truncate">Top buyer{{ i.rank === 1 ? '' : ' no. ' + i.rank }} · last {{ days }} days</span>
                            </template>
                            <template v-else-if="i.kind === 'affiliate'">
                                <span class="block truncate"><b class="text-gold-light">{{ i.who }}</b></span>
                                <span class="block text-xs text-white/55 truncate">{{ i.rank === 1 ? 'Top affiliate shop' : 'Affiliate shop no. ' + i.rank }} · last {{ days }} days</span>
                            </template>
                            <template v-else>
                                <span class="block truncate">{{ i.title }}</span>
                                <span class="block text-xs text-white/55 truncate">Sold · {{ ago(i.at) }}</span>
                            </template>
                        </span>
                        <ArrowRight v-if="i.to" class="w-4 h-4 shrink-0 text-white/30 group-hover:text-gold transition-colors" />
                    </component>
                </li>
            </ul>
        </div>

        <router-link to="/shop/series" class="shrink-0 flex items-center justify-between gap-3 px-5 py-3.5 bg-gold text-white text-xs tracking-[0.2em] uppercase font-semibold hover:bg-gold-dark transition-colors">
            See every open series<ArrowRight class="w-4 h-4" />
        </router-link>
    </aside>
</template>

<style scoped>
/* The list is drawn twice and moved up by exactly one copy, so it never jumps. */
.live-roll { animation-name: live-roll; animation-timing-function: linear; animation-iteration-count: infinite; }
.live-window:hover .live-roll, .live-window:focus-within .live-roll { animation-play-state: paused; }
@keyframes live-roll { from { transform: translateY(0); } to { transform: translateY(-50%); } }
/* Lines fade in at the bottom and out at the top instead of being cut by the panel's edge. */
.live-window { mask-image: linear-gradient(to bottom, transparent 0, #000 1.5rem, #000 calc(100% - 1.5rem), transparent 100%); }
.live-now { animation: live-now 2s ease-in-out infinite; }
@keyframes live-now { 0%, 100% { opacity: 1; } 50% { opacity: .3; } }
@media (prefers-reduced-motion: reduce) {
    .live-roll, .live-now { animation: none; }
}
</style>
