<script>
import { Tag, X, ChevronDown } from 'lucide-vue-next';

/**
 * The price filter for every product list (Shop, Series). The address keeps
 * the range in CENTS as `min_price` / `max_price`, so a filtered list is a
 * link; this control speaks dollars. One button in the list's toolbar opens a
 * small panel: ready-made ranges in one tap, or a typed from–to.
 *
 * Emits `change` with `{ min_price, max_price }` — '' for an end left open.
 */
const RANGES = [
    { label: 'Under $50',   min: 0,     max: 5000 },
    { label: '$50 – $100',  min: 5000,  max: 10000 },
    { label: '$100 – $200', min: 10000, max: 20000 },
    { label: '$200 – $300', min: 20000, max: 30000 },
    { label: '$300 and up', min: 30000, max: 0 },
];

const dollars = (cents) => {
    const n = Number(cents) / 100;
    return Number.isInteger(n) ? String(n) : n.toFixed(2);
};

export default {
    name: 'PriceFilter',
    components: { Tag, X, ChevronDown },
    props: {
        min: { type: [String, Number], default: '' },
        max: { type: [String, Number], default: '' },
    },
    emits: ['change'],
    data() {
        return { open: false, from: '', to: '', error: '', ranges: RANGES };
    },
    computed: {
        minC() { return Math.max(0, parseInt(this.min, 10) || 0); },
        maxC() { return Math.max(0, parseInt(this.max, 10) || 0); },
        on() { return this.minC > 0 || this.maxC > 0; },
        label() {
            if (!this.on) return 'Price';
            if (this.minC && this.maxC) return `$${dollars(this.minC)} – $${dollars(this.maxC)}`;
            if (this.maxC) return `Under $${dollars(this.maxC)}`;

            return `$${dollars(this.minC)} and up`;
        },
    },
    watch: {
        open(v) {
            if (!v) return;
            this.from = this.minC ? dollars(this.minC) : '';
            this.to = this.maxC ? dollars(this.maxC) : '';
            this.error = '';
            document.addEventListener('pointerdown', this.outside);
            document.addEventListener('keydown', this.esc);
        },
    },
    beforeUnmount() { this.unlisten(); },
    methods: {
        unlisten() {
            document.removeEventListener('pointerdown', this.outside);
            document.removeEventListener('keydown', this.esc);
        },
        close() { this.open = false; this.unlisten(); },
        outside(e) { if (!this.$el.contains(e.target)) this.close(); },
        esc(e) { if (e.key === 'Escape') this.close(); },
        isRange(r) { return this.minC === r.min && this.maxC === r.max; },
        pick(r) {
            if (this.isRange(r)) return this.clear();
            this.$emit('change', { min_price: r.min ? String(r.min) : '', max_price: r.max ? String(r.max) : '' });
            this.close();
        },
        apply() {
            const cents = (v) => {
                const s = String(v ?? '').replace(/[$,\s]/g, '');
                if (s === '') return 0;
                const n = Number(s);

                return Number.isFinite(n) && n >= 0 ? Math.round(n * 100) : NaN;
            };
            const lo = cents(this.from);
            const hi = cents(this.to);
            if (Number.isNaN(lo) || Number.isNaN(hi)) { this.error = 'Type a price in dollars, like 80.'; return; }
            if (lo && hi && lo > hi) { this.error = 'The first price should be the lower one.'; return; }
            this.$emit('change', { min_price: lo ? String(lo) : '', max_price: hi ? String(hi) : '' });
            this.close();
        },
        clear() {
            this.$emit('change', { min_price: '', max_price: '' });
            this.close();
        },
    },
};
</script>

<template>
    <div class="relative">
        <div :class="['flex items-stretch border bg-white min-h-11', on ? 'border-gold' : 'border-black/15']">
            <button type="button" @click="open = !open" :aria-expanded="open" aria-haspopup="dialog"
                :class="['inline-flex items-center gap-2 px-3 text-sm transition-colors', on ? 'text-gold-dark' : 'text-black/70 hover:text-gold']">
                <Tag class="w-4 h-4" />
                <span class="whitespace-nowrap">{{ label }}</span>
                <ChevronDown :class="['w-3.5 h-3.5 transition-transform', open && 'rotate-180']" />
            </button>
            <button v-if="on" type="button" @click="clear" class="w-10 inline-flex items-center justify-center border-l border-gold/30 text-black/40 hover:text-red-600" title="Any price" aria-label="Clear the price filter"><X class="w-4 h-4" /></button>
        </div>

        <!-- Pinned to the screen on phones; under the button from sm up. -->
        <div v-if="open" role="dialog" aria-label="Filter by price"
            class="fixed left-2 right-2 top-auto mt-2 sm:absolute sm:left-auto sm:right-0 sm:w-80 z-40 bg-white border border-black/10 shadow-xl p-4">
            <p class="text-[10px] font-semibold tracking-[0.18em] uppercase text-black/45 mb-3">Price</p>
            <div class="flex flex-wrap gap-2">
                <button v-for="r in ranges" :key="r.label" type="button" @click="pick(r)" :aria-pressed="isRange(r)"
                    :class="['min-h-9 px-3 border text-xs transition-colors', isRange(r) ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/12 text-black/65 hover:border-gold/60 hover:text-gold-dark']">{{ r.label }}</button>
            </div>
            <form @submit.prevent="apply" class="mt-4">
                <div class="flex items-center gap-2">
                    <label class="flex-1 relative">
                        <span class="sr-only">From</span>
                        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-black/40">$</span>
                        <input v-model="from" inputmode="decimal" placeholder="From" class="w-full border border-black/15 pl-7 pr-2 py-2.5 text-sm focus:outline-none focus:border-gold" />
                    </label>
                    <span class="text-black/30">–</span>
                    <label class="flex-1 relative">
                        <span class="sr-only">To</span>
                        <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-black/40">$</span>
                        <input v-model="to" inputmode="decimal" placeholder="To" class="w-full border border-black/15 pl-7 pr-2 py-2.5 text-sm focus:outline-none focus:border-gold" />
                    </label>
                </div>
                <p v-if="error" class="mt-2 text-xs text-red-600">{{ error }}</p>
                <div class="mt-4 flex items-center justify-between gap-3">
                    <button type="button" @click="clear" class="text-[10px] tracking-widest uppercase text-black/50 hover:text-red-600 underline underline-offset-4">Any price</button>
                    <button type="submit" class="bg-gold text-white px-6 py-2.5 text-[11px] font-semibold tracking-[0.15em] uppercase">Show</button>
                </div>
            </form>
            <p class="mt-3 text-[11px] text-black/45 leading-relaxed">The piece's own price. Shipping, where there is any, is added at checkout.</p>
        </div>
    </div>
</template>
