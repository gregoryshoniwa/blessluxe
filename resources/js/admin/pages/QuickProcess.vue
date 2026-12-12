<script>
import { Layers, Shirt, ShoppingBag, Truck, Tag, KeyRound } from 'lucide-vue-next';
import QuickSeriesList from '../components/QuickSeriesList.vue';
import QuickProductList from '../components/QuickProductList.vue';
import QuickSupplierOrders from '../components/QuickSupplierOrders.vue';
import QuickShipping from '../components/QuickShipping.vue';
import QuickPrices from '../components/QuickPrices.vue';
import CollectDesk from '../../components/CollectDesk.vue';

/**
 * Quick process — the jobs staff do every day, one tap from the top of the
 * sidebar. The tab lives in the address (`?tab=`), so a tab can be bookmarked
 * and the back button goes back to it.
 */
const TABS = [
    { key: 'series',   label: 'Series',   icon: 'Layers',      full: '/admin/series' },
    { key: 'products', label: 'Products', icon: 'Shirt',       full: '/admin/products' },
    { key: 'orders',   label: 'Orders',   icon: 'ShoppingBag', full: '/admin/orders' },
    // Pieces listed before shipping went into the price: give them a weight, add it to the price.
    { key: 'shipping', label: 'Shipping', icon: 'Truck',       full: '/admin/series' },
    // The markup on many pieces at once.
    { key: 'prices',   label: 'Prices',   icon: 'Tag',         full: '/admin/products' },
    // The hand-over desk: a customer's collection code → the piece and its size → handed over.
    { key: 'collect',  label: 'Collect',  icon: 'KeyRound',    full: '/admin/packages' },
];

export default {
    name: 'AdminQuickProcess',
    components: { Layers, Shirt, ShoppingBag, Truck, Tag, KeyRound, CollectDesk, QuickPrices, QuickSeriesList, QuickProductList, QuickSupplierOrders, QuickShipping },
    data() { return { tabs: TABS }; },
    computed: {
        tab() { return TABS.find((t) => t.key === this.$route.query.tab) || TABS[0]; },
    },
    methods: {
        go(t) { this.$router.replace({ query: { tab: t.key } }); },
    },
};
</script>

<template>
    <div>
        <header class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <div>
                <p class="text-xs tracking-widest uppercase text-zinc-500">Everyday work</p>
                <h1 class="text-2xl font-semibold">Quick process</h1>
            </div>
            <router-link :to="tab.full" class="text-xs tracking-widest uppercase text-zinc-500 hover:text-gold">Open full {{ tab.label }} page →</router-link>
        </header>

        <div class="scroll-strip flex border-b border-zinc-200 mb-6 text-xs tracking-widest uppercase" role="tablist">
            <button
                v-for="t in tabs"
                :key="t.key"
                role="tab"
                :aria-selected="tab.key === t.key"
                @click="go(t)"
                :class="['px-4 py-2 min-h-11 inline-flex items-center gap-2 whitespace-nowrap', tab.key === t.key ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']"
            >
                <component :is="t.icon" class="w-4 h-4" /> {{ t.label }}
            </button>
        </div>

        <!-- Each tab's quick tools go here, one section per tab. -->
        <section v-if="tab.key === 'series'" role="tabpanel">
            <QuickSeriesList />
        </section>
        <section v-else-if="tab.key === 'products'" role="tabpanel">
            <QuickProductList />
        </section>
        <section v-else-if="tab.key === 'shipping'" role="tabpanel">
            <QuickShipping />
        </section>
        <section v-else-if="tab.key === 'prices'" role="tabpanel">
            <QuickPrices />
        </section>
        <section v-else-if="tab.key === 'collect'" role="tabpanel">
            <CollectDesk base="/api/admin/quick/collect" staff />
        </section>
        <section v-else role="tabpanel">
            <QuickSupplierOrders />
        </section>
    </div>
</template>
