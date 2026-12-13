<script>
import { api } from '../../../lib/api.js';
import { toast } from '../../../lib/dialog.js';
import PriceFilter from '../PriceFilter.vue';
import { Check, Search, LoaderCircle, Lock, Crown, Play, ExternalLink, Plus, X, SlidersHorizontal } from 'lucide-vue-next';

/**
 * The product gallery: everything BLESSLUXE sells, with the affiliate's own
 * price beside the list price. Picking an item and setting a markup are the
 * same screen, because choosing what to sell and what to charge for it is one
 * decision, not two.
 *
 * Compact cards in the shop's own grid (up to six across), and the shop's filters: department →
 * category, series or single pieces, in Zimbabwe or imported, price, sort — plus what is already
 * in their shop. A card's markup and sizes open on a press, so the grid stays a grid.
 */
export default {
    name: 'StorefrontBuilder',
    components: { PriceFilter, Check, Search, LoaderCircle, Lock, Crown, Play, ExternalLink, Plus, X, SlidersHorizontal },
    emits: ['changed'],
    data() {
        return {
            products: [],
            catalogues: [],
            headings: [],             // departments → categories, only where something is filed
            picked: 0,                // how many pieces are in their shop
            pagination: null,
            loading: true,
            q: '',
            heading: '',
            catalogue: '',
            kind: '',                 // '' | series | single
            where: '',                // '' | local | import
            mine: '',                 // '' | mine | not
            minPrice: '',
            maxPrice: '',
            sort: 'newest',
            open: null,               // the card whose markup / sizes are open
            searchTimer: null,
            page: 1,
            savingId: null,
            // Per-product markup drafts, so typing doesn't fire a save per keystroke.
            drafts: {},
            // Which card the cursor is over — drives hover playback.
            hoveringId: null,
        };
    },
    computed: {
        activeHeading() { return this.headings.find((h) => h.id === this.heading) || null; },
        filtering() { return !!(this.q || this.heading || this.catalogue || this.kind || this.where || this.mine || this.minPrice || this.maxPrice); },
        quicks() {
            return [
                { key: 'mine', value: 'mine', label: `In my shop${this.picked ? ' · ' + this.picked : ''}` },
                { key: 'mine', value: 'not', label: 'Not in my shop yet' },
                { key: 'kind', value: 'series', label: 'Series' },
                { key: 'kind', value: 'single', label: 'Single pieces' },
                { key: 'where', value: 'local', label: 'In Zimbabwe' },
                { key: 'where', value: 'import', label: 'Imported' },
            ];
        },
    },
    mounted() { this.fetch(); },
    methods: {
        /** Muted, looping YouTube embed — same treatment as the main shop. */
        youtubeSrc(video) {
            if (!video?.embed_url) return null;
            const id = video.embed_url.split('/').pop();
            return `${video.embed_url}?autoplay=1&mute=1&controls=0&loop=1&playlist=${id}&playsinline=1&rel=0&modestbranding=1`;
        },
        /** "12 in stock", or "Made to order" when the variant isn't tracked. */
        stockLabel(p) {
            if (!p.variants?.length) return null;
            if (!p.any_tracked) return 'Made to order';
            return p.total_stock > 0 ? `${p.total_stock} in stock` : 'Out of stock';
        },
        async fetch() {
            this.loading = true;
            try {
                const params = new URLSearchParams({ page: this.page, limit: 30, sort: this.sort });
                if (this.q) params.set('q', this.q);
                if (this.heading) params.set('heading', this.heading);
                if (this.catalogue) params.set('catalogue', this.catalogue);
                if (this.kind) params.set('kind', this.kind);
                if (this.where) params.set('where', this.where);
                if (this.mine) params.set('picked', this.mine);
                if (this.minPrice) params.set('min_price', this.minPrice);
                if (this.maxPrice) params.set('max_price', this.maxPrice);
                const d = await api.get(`/api/account/affiliate/gallery?${params}`);
                this.products = d.products;
                this.catalogues = d.catalogues;
                this.headings = d.headings || [];
                this.picked = d.picked ?? 0;
                this.pagination = d.pagination;
                this.drafts = Object.fromEntries(d.products.map((p) => [
                    p.id,
                    { type: p.markup_type || 'percent', value: p.markup_value ?? '' },
                ]));
            } catch (e) {
                toast(e.payload?.error || 'Could not load the gallery.', { tone: 'error' });
            } finally { this.loading = false; }
        },

        refilter() { this.page = 1; this.fetch(); },
        onSearch() { clearTimeout(this.searchTimer); this.searchTimer = setTimeout(this.refilter, 300); },
        setHeading(id) { this.heading = this.heading === id ? '' : id; this.catalogue = ''; this.refilter(); },
        setCatalogue(id) { this.catalogue = this.catalogue === id ? '' : id; this.refilter(); },
        quick(key, value) { this[key] = this[key] === value ? '' : value; this.refilter(); },
        setPrice(e) { this.minPrice = e.min_price; this.maxPrice = e.max_price; this.refilter(); },
        clearAll() { Object.assign(this, { q: '', heading: '', catalogue: '', kind: '', where: '', mine: '', minPrice: '', maxPrice: '' }); this.refilter(); },
        goPage(n) { this.page = n; this.fetch(); this.$el?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }); },
        /** "S–XL", "38–44" — the run in one line; the full list opens with the card. */
        sizeRange(p) {
            const t = (p.variants || []).map((v) => String(v.title).split(' / ')[0]);
            const u = [...new Set(t)];
            return u.length > 1 ? `${u[0]}–${u[u.length - 1]}` : u[0] || '';
        },

        async toggle(p) {
            this.savingId = p.id;
            try {
                const d = await api.put(`/api/account/affiliate/products/${p.id}`, { selected: !p.selected });
                p.selected = d.selected;
                this.picked += p.selected ? 1 : -1;
                if (p.selected && !p.series_only) this.open = p.id;
                p.your_price_label = d.your_price_label;
                p.markup_label = d.markup_label;
                this.$emit('changed');
                toast(p.selected ? `${p.title} added to your line` : `${p.title} removed`);
            } catch (e) {
                toast(e.payload?.error || 'Could not update that piece.', { tone: 'error' });
            } finally { this.savingId = null; }
        },

        async saveMarkup(p) {
            const d0 = this.drafts[p.id];
            this.savingId = p.id;
            try {
                const d = await api.put(`/api/account/affiliate/products/${p.id}`, {
                    markup_type: d0.value === '' ? null : d0.type,
                    // Percent is a whole number; an amount is typed in dollars.
                    markup_value: d0.value === ''
                        ? null
                        : (d0.type === 'percent' ? Number(d0.value) : Math.round(Number(d0.value) * 100)),
                });
                p.your_price_label = d.your_price_label;
                p.markup_label = d.markup_label;
                this.$emit('changed');
                toast('Price updated');
            } catch (e) {
                toast(e.payload?.error || 'Could not save that price.', { tone: 'error' });
            } finally { this.savingId = null; }
        },

        async buyExclusive(p) {
            try {
                await api.post(`/api/account/affiliate/exclusivity/${p.id}`, {});
                toast('Exclusivity reserved — complete payment to activate it.');
                this.fetch();
            } catch (e) {
                toast(e.payload?.error || 'Could not start that.', { tone: 'error' });
            }
        },
    },
};
</script>

<template>
    <div>
        <!-- One bar: search, department, price, sort — the shop's own controls. -->
        <div class="flex flex-wrap items-center gap-2 mb-3">
            <div class="relative w-full sm:flex-1 sm:min-w-[14rem]">
                <Search class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-black/30 pointer-events-none" />
                <input v-model="q" @input="onSearch" type="search" placeholder="Search pieces…" aria-label="Search pieces"
                    class="w-full border border-black/15 bg-white pl-9 pr-3 py-3 text-sm focus:outline-none focus:border-gold" />
            </div>
            <PriceFilter :min="minPrice" :max="maxPrice" @change="setPrice" />
            <select v-model="sort" @change="refilter" aria-label="Sort" class="border border-black/15 bg-white px-3 py-3 text-sm min-h-11 focus:outline-none focus:border-gold">
                <option value="newest">Newest</option>
                <option value="price-asc">Price · low → high</option>
                <option value="price-desc">Price · high → low</option>
                <option value="title">A → Z</option>
            </select>
        </div>

        <!-- Departments, then the chosen department's categories, as chips. -->
        <nav v-if="headings.length" class="scroll-strip flex gap-2 scroll-px-0" aria-label="Departments">
            <button @click="setHeading('')" :aria-pressed="!heading"
                :class="['flex-shrink-0 min-h-10 px-4 border text-xs transition-colors', !heading ? 'border-gold bg-gold text-white' : 'border-black/15 bg-white text-black/70 hover:border-gold hover:text-gold']">Everything</button>
            <button v-for="h in headings" :key="h.id" @click="setHeading(h.id)" :aria-pressed="heading === h.id"
                :class="['flex-shrink-0 min-h-10 px-4 border text-xs transition-colors', heading === h.id ? 'border-gold bg-gold text-white' : 'border-black/15 bg-white text-black/70 hover:border-gold hover:text-gold']">{{ h.name }}</button>
        </nav>
        <nav v-if="activeHeading" class="scroll-strip flex gap-2 pt-2 scroll-px-0" :aria-label="`${activeHeading.name} by category`">
            <button v-for="c in activeHeading.catalogues" :key="c.id" @click="setCatalogue(c.id)" :aria-pressed="catalogue === c.id"
                :class="['flex-shrink-0 min-h-9 px-3 border text-xs transition-colors', catalogue === c.id ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/12 text-black/65 hover:border-gold/60 hover:text-gold-dark']">
                {{ c.name }}<span class="ml-1.5 text-black/40">{{ c.count }}</span>
            </button>
        </nav>

        <!-- Quick filters: one tap each, as on the shop. -->
        <div class="scroll-strip flex items-center gap-2 pt-3 pb-4 scroll-px-0">
            <SlidersHorizontal class="w-4 h-4 text-black/35 flex-shrink-0" />
            <button v-for="f in quicks" :key="f.key + f.value" @click="quick(f.key, f.value)" :aria-pressed="$data[f.key] === f.value"
                :class="['flex-shrink-0 inline-flex items-center gap-1.5 min-h-9 px-3 border text-xs transition-colors', $data[f.key] === f.value ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/12 text-black/65 hover:border-gold/60 hover:text-gold-dark']">
                {{ f.label }}<X v-if="$data[f.key] === f.value" class="w-3 h-3 -mr-0.5" />
            </button>
            <button v-if="filtering" @click="clearAll" class="flex-shrink-0 min-h-9 px-2 text-[10px] tracking-widest uppercase text-black/50 hover:text-red-600 underline underline-offset-4">Clear all</button>
            <span v-if="pagination" class="ml-auto flex-shrink-0 text-[11px] text-black/45 tabular-nums">{{ pagination.total }} piece{{ pagination.total === 1 ? '' : 's' }}</span>
        </div>

        <div v-if="loading && !products.length" class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-3">
            <div v-for="i in 12" :key="i" class="aspect-[3/4] bg-cream-dark animate-pulse"></div>
        </div>
        <div v-else-if="!products.length" class="border border-gold/15 bg-white p-8 text-center text-sm text-black/55">
            Nothing matches these filters. <button v-if="filtering" @click="clearAll" class="underline text-gold-dark">Clear them</button>
        </div>

        <div v-else :class="['grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-5 2xl:grid-cols-6 gap-3', loading && 'opacity-60']">
            <article v-for="p in products" :key="p.id" :class="['bg-white border flex flex-col transition-colors', p.selected ? 'border-gold' : 'border-gold/15']">
                <!-- The picture opens the piece, as on the shop; the controls stay outside the link. -->
                <router-link :to="`/shop/${p.handle}`" target="_blank" class="block aspect-[3/4] bg-cream-dark overflow-hidden relative group"
                    @mouseenter="hoveringId = p.id" @mouseleave="hoveringId = null">
                    <img v-if="p.thumbnail" :src="p.thumbnail" :alt="p.title" loading="lazy" class="w-full h-full object-cover object-top transition-transform duration-500 group-hover:scale-105" />
                    <template v-if="p.video && hoveringId === p.id">
                        <video v-if="p.video.kind === 'upload'" :src="p.video.url" autoplay muted loop playsinline class="absolute inset-0 w-full h-full object-cover object-top" />
                        <iframe v-else-if="youtubeSrc(p.video)" :src="youtubeSrc(p.video)" class="absolute inset-0 w-full h-full pointer-events-none" frameborder="0" allow="autoplay; encrypted-media" title="Product video" />
                    </template>
                    <span v-if="p.series_only" class="absolute top-1.5 left-1.5 bg-black/70 text-white text-[9px] tracking-widest uppercase px-1.5 py-0.5">Series</span>
                    <span v-if="p.video" class="absolute bottom-1.5 left-1.5 z-10 w-6 h-6 rounded-full bg-black/55 flex items-center justify-center" title="This piece has a video"><Play class="w-3 h-3 text-white fill-white" /></span>
                    <span v-if="p.selected" class="absolute top-1.5 right-1.5 w-6 h-6 rounded-full bg-gold text-white flex items-center justify-center" title="In your shop"><Check class="w-3.5 h-3.5" /></span>
                    <span v-if="p.exclusivity.held && !p.exclusivity.held_by_me" class="absolute inset-0 bg-black/55 flex flex-col items-center justify-center text-white text-center px-2">
                        <Lock class="w-4 h-4 mb-1" /><span class="text-[9px] tracking-widest uppercase">Held exclusively</span>
                    </span>
                    <span v-else-if="p.exclusivity.held_by_me" class="absolute bottom-1.5 right-1.5 bg-gold text-white text-[9px] tracking-widest uppercase px-1.5 py-0.5 inline-flex items-center gap-1"><Crown class="w-3 h-3" /> Yours only</span>
                </router-link>

                <div class="p-2.5 flex flex-col flex-1">
                    <router-link :to="`/shop/${p.handle}`" target="_blank" class="text-[13px] leading-tight line-clamp-1 hover:text-gold transition-colors" :title="p.title">{{ p.title }}</router-link>
                    <p class="text-xs mt-0.5">
                        <span class="font-semibold">{{ p.markup_label ? p.your_price_label : p.base_label }}</span>
                        <span v-if="p.markup_label" class="text-black/40 line-through ml-1">{{ p.base_label }}</span>
                        <span v-if="sizeRange(p)" class="text-black/40"> · {{ sizeRange(p) }}</span>
                    </p>
                    <p class="text-[11px] mt-0.5 line-clamp-1" :class="p.earn_label ? 'text-gold-dark' : 'text-black/40'">{{ p.earn_label ? `You earn ~${p.earn_label}` : 'Share not set yet' }}</p>

                    <div class="mt-auto pt-2 flex items-center gap-1.5">
                        <button v-if="!(p.exclusivity.held && !p.exclusivity.held_by_me)" @click="toggle(p)" :disabled="savingId === p.id"
                            :class="['flex-1 min-h-9 px-2 text-[10px] font-semibold tracking-[0.15em] uppercase transition-colors disabled:opacity-50 inline-flex items-center justify-center gap-1', p.selected ? 'bg-gold text-white hover:bg-gold-dark' : 'border border-black/15 hover:border-gold']">
                            <LoaderCircle v-if="savingId === p.id" class="w-3.5 h-3.5 animate-spin" /><Check v-else-if="p.selected" class="w-3.5 h-3.5" /><Plus v-else class="w-3.5 h-3.5" />
                            {{ p.selected ? 'In shop' : 'Add' }}
                        </button>
                        <button @click="open = open === p.id ? null : p.id" :aria-expanded="open === p.id" class="min-h-9 px-2 border border-black/15 text-[10px] tracking-widest uppercase text-black/60 hover:border-gold" :title="p.selected && !p.series_only ? 'Your markup and the sizes' : 'Sizes and details'">
                            {{ p.selected && !p.series_only ? 'Price' : 'More' }}
                        </button>
                    </div>

                    <!-- Opened on a press: the markup (for a piece in their shop), the sizes, exclusivity. -->
                    <div v-if="open === p.id" class="mt-2 pt-2 border-t border-gold/10 space-y-2">
                        <div v-if="p.variants?.length">
                            <div class="flex flex-wrap gap-1">
                                <span v-for="v in p.variants" :key="v.id" :title="v.tracked ? `${v.stock} in stock` : 'Made to order'"
                                    :class="['text-[10px] px-1.5 py-0.5 border', v.in_stock ? 'border-black/15 text-black/70' : 'border-black/10 text-black/30 line-through']">{{ v.title }}</span>
                            </div>
                            <p class="text-[10px] tracking-widest uppercase mt-1" :class="p.any_tracked && p.total_stock === 0 ? 'text-red-500' : 'text-black/40'">{{ stockLabel(p) }}</p>
                        </div>
                        <p v-if="p.selected && p.series_only" class="text-[10px] text-black/45">Its open series show in your shop at the group price — no markup on a series.</p>
                        <div v-else-if="p.selected">
                            <p class="text-[10px] tracking-widest uppercase text-black/45 mb-1">Your markup</p>
                            <div class="flex gap-1">
                                <select v-model="drafts[p.id].type" class="border border-black/15 px-1.5 py-1 text-xs" aria-label="Markup type">
                                    <option value="percent">%</option>
                                    <option value="amount">$</option>
                                </select>
                                <input v-model="drafts[p.id].value" @keyup.enter="saveMarkup(p)" type="number" min="0" step="0.01" placeholder="0" aria-label="Markup"
                                    class="flex-1 min-w-0 border border-black/15 px-1.5 py-1 text-xs" />
                                <button @click="saveMarkup(p)" :disabled="savingId === p.id" class="bg-black text-white px-2 py-1 text-[10px] tracking-widest uppercase hover:bg-gold transition-colors disabled:opacity-50">Set</button>
                            </div>
                            <p class="text-[10px] text-black/45 mt-1">Your share of the profit <em>plus</em> this markup.</p>
                        </div>
                        <div v-if="p.exclusivity.offered && !p.exclusivity.held">
                            <button @click="buyExclusive(p)" class="w-full border border-gold/40 text-gold-dark px-2 py-1.5 text-[10px] tracking-widest uppercase hover:bg-gold/10 inline-flex items-center justify-center gap-1">
                                <Crown class="w-3.5 h-3.5" /> Exclusive · {{ p.exclusivity.fee_label }}
                            </button>
                            <p class="text-[10px] text-black/45 mt-1">{{ p.exclusivity.term_days }} days, only on your page.<template v-if="p.exclusivity.min_units"> Sell {{ p.exclusivity.min_units }} to keep it.</template></p>
                        </div>
                    </div>
                </div>
            </article>
        </div>

        <div v-if="pagination && pagination.last_page > 1" class="flex items-center justify-center gap-3 mt-6 text-xs">
            <button @click="goPage(page - 1)" :disabled="page <= 1" class="border border-black/15 px-4 min-h-10 disabled:opacity-40">Prev</button>
            <span class="text-black/55">Page {{ pagination.page }} of {{ pagination.last_page }}</span>
            <button @click="goPage(page + 1)" :disabled="page >= pagination.last_page" class="border border-black/15 px-4 min-h-10 disabled:opacity-40">Next</button>
        </div>
    </div>
</template>
