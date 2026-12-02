<script>
import { api } from '../../lib/api.js';
import { toast } from '../../lib/dialog.js';
import IconButton from './IconButton.vue';
import { Search, Check, Copy, MessageCircle, Square, CheckSquare, Pencil } from 'lucide-vue-next';

/**
 * Quick process → Orders: what has to be ordered from each supplier.
 *
 * Every PAID piece, grouped by the supplier its product is linked to, so staff
 * can read one list to one supplier and tick each piece off as the supplier
 * confirms it. Pieces whose product has no supplier are shown too, under their
 * own heading — a piece left off this list is a piece nobody orders.
 */
const STATES = [
    { key: 'open', label: 'To confirm' },
    { key: 'confirmed', label: 'Confirmed' },
    { key: 'all', label: 'All' },
];

export default {
    name: 'QuickSupplierOrders',
    components: { IconButton, Search, Check, Copy, MessageCircle, Square, CheckSquare, Pencil },
    data() {
        return { groups: [], suppliers: [], supplier: '', state: 'open', q: '', loading: true, capped: false, busy: '', searchTimer: null, states: STATES };
    },
    async mounted() {
        this.load();
        try { this.suppliers = (await api.get('/api/admin/suppliers')).suppliers || []; } catch { /* the filter stays empty */ }
    },
    methods: {
        async load() {
            this.loading = true;
            try {
                const qs = new URLSearchParams({ supplier: this.supplier, state: this.state, q: this.q });
                const d = await api.get(`/api/admin/suppliers/orders?${qs}`);
                this.groups = d.groups; this.capped = d.capped;
            } catch { toast('Could not load the supplier lists.', { tone: 'error' }); }
            finally { this.loading = false; }
        },
        search() { clearTimeout(this.searchTimer); this.searchTimer = setTimeout(() => this.load(), 300); },
        setState(s) { this.state = s; this.load(); },
        money(c) { return c == null ? '—' : '$' + (c / 100).toFixed(2); },
        day(iso) { return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
        name(g) { return g.supplier?.name || 'No supplier linked'; },
        /** A series piece is only ordered once the whole run is paid. */
        waiting(l) { return l.series && l.series.status === 'open'; },

        async toggle(g, l) {
            const confirmed = !l.confirmed_at;
            this.busy = l.id;
            try {
                const r = await api.put(`/api/admin/suppliers/order-lines/${l.id}`, { confirmed });
                l.confirmed_at = r.confirmed_at; l.confirmed_by = r.confirmed_by;
                g.to_confirm += confirmed ? -l.quantity : l.quantity;
                // In a filtered view the line has just left the list it was in.
                if (this.state !== 'all') {
                    g.lines = g.lines.filter((x) => x.id !== l.id);
                    g.pieces -= l.quantity; g.cost -= l.quantity * (l.unit_cost || 0);
                    if (!g.lines.length) this.groups = this.groups.filter((x) => x !== g);
                }
            } catch { toast('Could not save that tick.', { tone: 'error' }); }
            finally { this.busy = ''; }
        },

        /** The list as a message: one line per piece and size, quantities added up. */
        message(g) {
            const tally = new Map();
            for (const l of g.lines) {
                if (l.confirmed_at) continue;
                const key = [l.title, l.size, l.reference].join('|');
                const row = tally.get(key) || { ...l, quantity: 0 };
                row.quantity += l.quantity;
                tally.set(key, row);
            }
            const rows = [...tally.values()].map((l) => `• ${l.quantity} × ${l.title}${l.size ? ` — size ${l.size}` : ''}${l.reference ? ` (${l.reference})` : ''}`);
            return rows.length ? [`BLESSLUXE order — ${new Date().toLocaleDateString()}`, ...rows, `Total: ${[...tally.values()].reduce((n, l) => n + l.quantity, 0)} pieces`].join('\n') : '';
        },
        async copy(g) {
            const text = this.message(g);
            if (!text) return toast('Nothing left to confirm on this list.');
            try { await navigator.clipboard.writeText(text); toast('List copied'); }
            catch { toast('Could not copy.', { tone: 'error' }); }
        },
        whatsapp(g) {
            const text = this.message(g);
            if (!text) return null;
            const digits = (g.supplier?.phone || '').replace(/\D/g, '');
            return `https://wa.me/${digits}?text=${encodeURIComponent(text)}`;
        },
    },
};
</script>

<template>
    <div>
        <div class="flex flex-wrap items-center gap-2 mb-3">
            <label class="relative w-full sm:w-56">
                <Search class="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-zinc-400" />
                <input v-model="q" @input="search" placeholder="Search piece, order or email" class="w-full border border-zinc-300 pl-8 pr-3 py-2 text-sm" />
            </label>
            <select v-model="supplier" @change="load" class="border border-zinc-300 pl-2 pr-7 py-2 text-sm bg-white max-w-[14rem]" aria-label="Supplier">
                <option value="">All suppliers</option>
                <option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option>
                <option value="none">No supplier linked</option>
            </select>
            <div class="flex border border-zinc-300" role="group" aria-label="Which pieces">
                <button v-for="s in states" :key="s.key" @click="setState(s.key)" :aria-pressed="state === s.key"
                    :class="['px-3 py-2 text-xs tracking-widest uppercase whitespace-nowrap', state === s.key ? 'bg-black text-white' : 'bg-white text-zinc-600 hover:text-black']">{{ s.label }}</button>
            </div>
        </div>

        <p class="text-xs text-zinc-500 mb-4">Paid orders only, grouped by the supplier each product is linked to. Tick a piece once the supplier has confirmed it.</p>

        <div v-if="loading && !groups.length" class="space-y-3">
            <div v-for="n in 2" :key="n" class="h-32 bg-white border border-zinc-200 animate-pulse"></div>
        </div>

        <div v-else-if="!groups.length" class="bg-white border border-zinc-200 p-10 text-sm text-zinc-500 text-center">
            {{ state === 'open' ? 'Nothing waiting to be confirmed.' : 'Nothing here.' }}
        </div>

        <div v-else :class="['space-y-5', loading && 'opacity-60']">
            <section v-for="g in groups" :key="g.supplier?.id || 'none'" class="bg-white border border-zinc-200">
                <header class="flex flex-wrap items-center justify-between gap-3 px-3 py-3 border-b border-zinc-200">
                    <div class="min-w-0">
                        <h2 :class="['font-semibold truncate', !g.supplier && 'text-amber-700']">{{ name(g) }}</h2>
                        <p class="text-xs text-zinc-500">
                            {{ g.pieces }} piece{{ g.pieces === 1 ? '' : 's' }} · cost {{ money(g.cost) }}
                            <template v-if="g.to_confirm"> · <span class="text-amber-700">{{ g.to_confirm }} to confirm</span></template>
                            <template v-if="g.supplier?.phone"> · {{ g.supplier.phone }}</template>
                        </p>
                        <p v-if="!g.supplier" class="text-xs text-amber-700 mt-0.5">Open each product and choose its supplier, so these land on the right list.</p>
                    </div>
                    <div class="flex items-center">
                        <IconButton label="Copy the list" @click="copy(g)"><Copy class="w-4 h-4" /></IconButton>
                        <a v-if="g.supplier?.phone && whatsapp(g)" :href="whatsapp(g)" target="_blank" rel="noopener" title="Send the list on WhatsApp" aria-label="Send the list on WhatsApp" class="inline-flex items-center justify-center w-8 h-8 rounded text-zinc-500 hover:text-gold hover:bg-gold/10"><MessageCircle class="w-4 h-4" /></a>
                    </div>
                </header>
                <div>
                    <table class="w-full text-sm">
                        <thead class="text-[10px] tracking-widest uppercase text-zinc-500 border-b border-zinc-200">
                            <tr>
                                <th class="text-left font-medium px-3 py-2 w-10"><span class="sr-only">Confirmed</span></th>
                                <th class="text-left font-medium px-3 py-2">Piece</th>
                                <th class="text-left font-medium px-3 py-2">Size</th>
                                <th class="text-right font-medium px-3 py-2">Qty</th>
                                <th class="text-right font-medium px-3 py-2">Cost</th>
                                <th class="text-left font-medium px-3 py-2">Order</th>
                                <th class="text-left font-medium px-3 py-2">Customer</th>
                                <th class="text-right font-medium px-3 py-2">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="l in g.lines" :key="l.id" :class="['border-b border-zinc-100 last:border-0', l.confirmed_at && 'bg-emerald-50/40']">
                                <td class="px-2 py-2">
                                    <IconButton :label="l.confirmed_at ? `Confirmed${l.confirmed_by ? ' by ' + l.confirmed_by : ''} — untick` : 'Supplier has confirmed this piece'" :tone="l.confirmed_at ? 'positive' : 'normal'" :disabled="busy === l.id" @click="toggle(g, l)">
                                        <CheckSquare v-if="l.confirmed_at" class="w-4 h-4" /><Square v-else class="w-4 h-4" />
                                    </IconButton>
                                </td>
                                <td class="px-3 py-2">
                                    <div class="flex items-center gap-2.5 min-w-0">
                                        <div class="w-8 h-10 bg-zinc-100 flex-shrink-0 overflow-hidden"><img v-if="l.thumbnail" :src="l.thumbnail" alt="" class="w-full h-full object-cover object-top" /></div>
                                        <div class="min-w-0">
                                            <p class="font-medium truncate max-w-[16rem]" :title="l.title">{{ l.title }}</p>
                                            <p class="text-[11px] text-zinc-500">
                                                <template v-if="l.reference">Code {{ l.reference }}</template>
                                                <template v-if="l.reference && l.series"> · </template>
                                                <span v-if="l.series" :class="waiting(l) && 'text-amber-700'">Series {{ l.series.code }} · {{ waiting(l) ? 'still filling — don\'t order yet' : l.series.status }}</span>
                                            </p>
                                        </div>
                                    </div>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap">{{ l.size || '—' }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ l.quantity }}</td>
                                <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ money(l.unit_cost) }}</td>
                                <td class="px-3 py-2 whitespace-nowrap"><router-link :to="`/admin/orders/${l.order_id}`" class="font-mono text-xs underline hover:text-gold">{{ l.order_number }}</router-link> <span class="text-xs text-zinc-400">{{ day(l.ordered_at) }}</span></td>
                                <td class="px-3 py-2 text-zinc-600 truncate max-w-[12rem]" :title="l.customer">{{ l.customer || '—' }}</td>
                                <td class="px-2 py-2">
                                    <div class="flex items-center justify-end">
                                        <router-link v-if="l.product_id" :to="`/admin/products/${l.product_id}`" :title="g.supplier ? 'Edit the product' : 'Choose this product\'s supplier'" :aria-label="g.supplier ? 'Edit the product' : 'Choose this product\'s supplier'" class="inline-flex items-center justify-center w-8 h-8 rounded text-zinc-500 hover:text-gold hover:bg-gold/10"><Pencil class="w-4 h-4" /></router-link>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
            <p v-if="capped" class="text-xs text-zinc-500">Showing the newest 1,000 pieces — choose a supplier to narrow it.</p>
        </div>
    </div>
</template>
