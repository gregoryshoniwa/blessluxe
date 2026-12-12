<script>
import ProductCard from '../components/ProductCard.vue';
import { wishlist } from '../wishlist-store.js';
import { Heart, Clock } from 'lucide-vue-next';
import { api } from '../../lib/api.js';

export default {
    name: 'WishlistPage',
    components: { ProductCard, Heart, Clock },
    data() {
        return { items: [], loading: true, sizes: [] };
    },
    async mounted() {
        await this.refresh();
        window.addEventListener('blessluxe:wishlist-updated', this.refresh);
    },
    beforeUnmount() {
        window.removeEventListener('blessluxe:wishlist-updated', this.refresh);
    },
    created() { this.loadSizes(); },
    methods: {
        // The sizes this person holds in series — theirs by account, or by this browser for a guest.
        async loadSizes() {
            try { this.sizes = (await api.get('/api/store/series/mine')).sizes || []; } catch { this.sizes = []; }
        },
        badge(s) {
            return { pay: 'Pay now', checking: 'With the supplier', holding: 'Holding', paid: 'Paid', ordered: 'Being ordered' }[s.state] || s.state;
        },
        when(iso) {
            return iso ? new Date(iso).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
        },
        async refresh() {
            this.loading = true;
            try { this.items = await wishlist.list(); }
            finally { this.loading = false; }
        },
    },
};
</script>

<template>
    <div class="max-w-[1600px] mx-auto px-[5%] py-12 min-h-[60vh]">
        <header class="text-center mb-12">
            <p class="font-script text-3xl text-gold">Saved</p>
            <h1 class="font-display text-3xl md:text-4xl tracking-widest uppercase flex items-center justify-center gap-2">
                <Heart class="w-5 h-5 text-gold fill-gold" />
                Wishlist
            </h1>
            <p class="text-sm text-black/60 mt-2">Your saved pieces, and every size you are holding in a series.</p>
        </header>

        <!-- Sizes held in series: what needs paying first, then the rest. -->
        <section v-if="sizes.length" class="mb-12" aria-labelledby="my-sizes">
            <div class="flex items-baseline justify-between gap-3 mb-4">
                <h2 id="my-sizes" class="font-display text-sm tracking-widest uppercase">Sizes you're holding · {{ sizes.length }}</h2>
                <router-link to="/shop/series" class="text-xs tracking-widest uppercase text-gold-dark hover:text-gold">All series</router-link>
            </div>
            <ul class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <li v-for="s in sizes" :key="s.slot_id">
                    <router-link :to="'/shop/series/' + s.code" class="flex gap-4 bg-white border p-3 h-full hover:border-gold transition-colors" :class="s.state === 'pay' ? 'border-gold' : 'border-black/10'">
                        <img v-if="s.thumbnail" :src="s.thumbnail" alt="" loading="lazy" class="w-20 aspect-[3/4] object-cover object-top bg-black/5 shrink-0" />
                        <div v-else class="w-20 aspect-[3/4] bg-black/5 shrink-0"></div>
                        <div class="min-w-0 flex-1 flex flex-col">
                            <div class="flex items-start justify-between gap-2">
                                <p class="text-sm leading-snug line-clamp-2">{{ s.title }}<span v-if="s.run > 1" class="text-black/50"> · Run {{ s.run }}</span></p>
                                <span class="shrink-0 text-[10px] tracking-widest uppercase px-2 py-1" :class="s.state === 'pay' ? 'bg-gold text-white' : (s.state === 'paid' || s.state === 'ordered' ? 'bg-black text-white' : 'bg-cream-dark/70 text-black/70')">{{ badge(s) }}</span>
                            </div>
                            <p class="font-display text-lg mt-1">Size {{ s.size }}<template v-if="s.colour"> · {{ s.colour }}</template></p>
                            <p class="text-xs text-black/65 mt-1">{{ s.next }}</p>
                            <p v-if="s.pay_by" class="text-xs text-red-700 mt-1 inline-flex items-center gap-1"><Clock class="w-3 h-3" /> Pay by {{ when(s.pay_by) }}</p>
                            <p v-else-if="s.closes_at && s.state === 'holding'" class="text-xs text-black/50 mt-1">Series closes {{ when(s.closes_at) }}</p>
                            <div class="mt-auto pt-2 flex items-center justify-between gap-2 text-xs">
                                <span class="text-black/60">{{ s.taken }} of {{ s.total }} sizes taken<template v-if="s.price_label"> · {{ s.price_label }}</template></span>
                                <span class="tracking-widest uppercase text-gold-dark shrink-0">{{ s.state === 'pay' ? 'Pay' : 'Open' }} →</span>
                            </div>
                        </div>
                    </router-link>
                </li>
            </ul>
        </section>

        <h2 v-if="sizes.length && items.length" class="font-display text-sm tracking-widest uppercase mb-4">Saved pieces · {{ items.length }}</h2>

        <div v-if="loading" class="text-center py-16 text-[10px] tracking-widest uppercase text-black/55 animate-pulse">Loading your saves…</div>

        <div v-else-if="!items.length" class="text-center py-16">
            <p class="text-black/65 mb-6">{{ sizes.length ? 'No saved pieces yet — tap the heart on any product to keep it here.' : 'Nothing saved yet — tap the heart on any product to keep it here. Sizes you hold in a series show here too.' }}</p>
            <router-link to="/shop" class="inline-block bg-gold text-white px-8 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                Browse Products
            </router-link>
        </div>

        <div v-else class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-4 gap-4">
            <ProductCard v-for="p in items" :key="p.id" :product="p" />
        </div>
    </div>
</template>
