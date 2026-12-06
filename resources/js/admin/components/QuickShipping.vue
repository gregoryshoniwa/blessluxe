<script>
/**
 * Shipping for pieces listed before shipping went into the price.
 *
 * Their pages say "shipping will be paid on collection". Here staff give each a
 * weight (typed, or estimated by AI in batches), see exactly what each price
 * becomes, tick the ones they agree with, and apply. Nothing changes until
 * Apply is pressed, and only for the ticked rows — a price rise is never a
 * surprise. A size already paid keeps what it paid.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import { Sparkles, RefreshCw } from 'lucide-vue-next';

export default {
    name: 'QuickShipping',
    components: { Sparkles, RefreshCw },
    data() {
        return { rows: [], included: [], view: 'missing', untick: {}, removing: false, rate: 15, reader: true, loading: true, estimating: false, applying: false, weights: {}, why: {}, ticked: {}, spent: 0, error: '' };
    },
    computed: {
        ready() { return this.rows.filter((r) => this.ticked[r.id] && this.kg(r) > 0); },
        unweighed() { return this.rows.filter((r) => !(this.kg(r) > 0)); },
        toRemove() { return this.included.filter((r) => this.untick[r.id]); },
    },
    mounted() { this.load(); },
    methods: {
        money(c) { return `$${(c / 100).toFixed(2)}`; },
        kg(r) { return parseFloat(this.weights[r.id]) || 0; },
        shipping(r) { return Math.round(this.kg(r) * (parseFloat(this.rate) || 0) * 100); },
        async load() {
            this.loading = true;
            try {
                const d = await api.get('/api/admin/quick/shipping');
                this.rows = d.rows; this.included = d.included || []; this.rate = d.ship_rate; this.reader = d.reader;
                if (!this.rows.length && this.included.length) this.view = 'included';
            } catch { this.error = 'Could not load the pieces.'; } finally { this.loading = false; }
        },
        /** Fifteen at a time, so one slow answer doesn't lose the lot; carries on until every piece has a figure. */
        async estimateAll() {
            this.estimating = true; this.error = '';
            try {
                let todo = this.unweighed.map((r) => r.id);
                while (todo.length) {
                    const batch = todo.slice(0, 15); todo = todo.slice(15);
                    const d = await api.post('/api/admin/quick/shipping/estimate', { ids: batch });
                    for (const [id, e] of Object.entries(d.estimates)) {
                        if (e.weight) { this.weights[id] = e.weight; this.ticked[id] = true; }
                        this.why[id] = e.why;
                    }
                    this.spent += d.ai_cost || 0;
                }
            } catch (e) { this.error = e?.payload?.error || 'The estimates stopped part-way — press the button again to carry on.'; }
            finally { this.estimating = false; }
        },
        /** Take shipping back out of the ticked pieces' prices, 50 at a time. */
        async removeShipping() {
            const n = this.toRemove.length;
            if (!n) return;
            const saved = this.toRemove.reduce((s, r) => s + r.shipping, 0);
            if (!(await confirmDialog({ title: `Stop adding shipping to ${n} piece${n === 1 ? '' : 's'}?`, body: `Checkout will no longer add their shipping (${this.money(saved)} across them, one of each); their pages will say "shipping will be paid on collection" instead. The price shown does not change.`, confirmLabel: 'Stop adding it' }))) return;
            this.removing = true; this.error = '';
            const ids = this.toRemove.map((r) => r.id);
            let done = 0;
            try {
                for (let i = 0; i < ids.length; i += 50) {
                    const d = await api.post('/api/admin/quick/shipping/remove', { ids: ids.slice(i, i + 50) });
                    done += d.updated.length;
                    for (const id of ids.slice(i, i + 50)) delete this.untick[id];
                    this.rows = d.rows; this.included = d.included;
                }
                toast(`Shipping no longer added for ${done} piece${done === 1 ? '' : 's'}`);
            } catch (e) {
                const why = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not do that.';
                this.error = done ? `${done} done, then it stopped: ${why} The rest are still ticked — press the button again.` : why;
            } finally { this.removing = false; }
        },
        untickAll(on) { for (const r of this.included) this.untick[r.id] = on; },
        tickAll(on) { for (const r of this.rows) this.ticked[r.id] = on && this.kg(r) > 0; },
        async apply() {
            const n = this.ready.length;
            if (!n) return;
            const live = this.ready.filter((r) => r.open_series > 0 || (r.kind === 'single' && r.status === 'published')).length;
            if (!(await confirmDialog({ title: `Add shipping to ${n} piece${n === 1 ? '' : 's'}?`, body: `The price shown stays the same; the shipping is added at checkout for the next buyer${live ? ` — ${live} of them ${live === 1 ? 'is' : 'are'} on sale right now` : ''}.`, confirmLabel: 'Add shipping' }))) return;
            this.applying = true; this.error = '';
            // In batches of 50: the server takes a limited number per request. A batch that fails
            // stops the rest; the ones already done stay done and leave the list.
            const items = this.ready.map((r) => ({ id: r.id, weight: this.kg(r) }));
            let done = 0;
            try {
                for (let i = 0; i < items.length; i += 50) {
                    const d = await api.post('/api/admin/quick/shipping/apply', { ship_rate: this.rate, items: items.slice(i, i + 50) });
                    done += d.updated.length;
                    this.rows = d.rows; this.included = d.included || this.included;
                }
                toast(`Shipping added to ${done} piece${done === 1 ? '' : 's'}`);
            } catch (e) {
                const why = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not apply that.';
                this.error = done ? `${done} done, then it stopped: ${why} Press Add shipping again for the rest.` : why;
            } finally { this.applying = false; }
        },
    },
};
</script>

<template>
    <div class="bg-white border border-zinc-200">
        <div class="p-4 border-b border-zinc-200 space-y-3">
            <p class="text-sm text-zinc-700 max-w-3xl">Imported pieces with no shipping worked out yet. Their pages say "shipping will be paid on collection". Give each a weight and its shipping is <b>added at checkout</b> — the price shoppers see does not change. Nothing changes until you press <b>Add shipping</b>.</p>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-xs text-zinc-600">Shipping a kilo
                    <span class="flex items-center gap-1 mt-1">$ <input v-model="rate" type="number" min="0.5" max="500" step="0.5" inputmode="decimal" class="w-20 border border-zinc-300 px-3 py-2 text-sm" /></span>
                </label>
                <button v-if="reader" class="border border-zinc-300 px-3 py-2 text-xs flex items-center gap-1.5 hover:border-zinc-500 disabled:opacity-40" :disabled="estimating || !unweighed.length" @click="estimateAll">
                    <RefreshCw v-if="estimating" class="w-3.5 h-3.5 animate-spin" /><Sparkles v-else class="w-3.5 h-3.5" />
                    {{ estimating ? 'Estimating…' : unweighed.length ? `Estimate ${unweighed.length} weight${unweighed.length === 1 ? '' : 's'} with AI` : 'Every piece has a weight' }}
                </button>
                <button class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase disabled:opacity-40" :disabled="applying || !ready.length" @click="apply">{{ applying ? 'Adding…' : `Add shipping to ${ready.length}` }}</button>
                <span v-if="spent" class="text-xs text-zinc-500">AI estimates cost ${{ spent.toFixed(4) }}</span>
            </div>
            <p class="text-xs text-zinc-500">An AI weight is a guide from the piece's name and description — change any figure you know better. The supplier's own weight always wins.</p>
            <p v-if="error" class="text-sm text-red-700" role="alert">{{ error }}</p>
        </div>

        <!-- Two lists: pieces still without shipping, and pieces that have it — the second is where a mistake is undone. -->
        <div class="flex border-b border-zinc-200 text-xs tracking-widest uppercase" role="tablist">
            <button role="tab" :aria-selected="view === 'missing'" :class="['px-4 py-2 min-h-11', view === 'missing' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']" @click="view = 'missing'">Without shipping · {{ rows.length }}</button>
            <button role="tab" :aria-selected="view === 'included'" :class="['px-4 py-2 min-h-11', view === 'included' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']" @click="view = 'included'">Shipping at checkout · {{ included.length }}</button>
        </div>

        <p v-if="loading" class="p-6 text-sm text-zinc-500">Loading…</p>
        <div v-else-if="view === 'included'">
            <div class="p-4 flex flex-wrap items-center gap-3 border-b border-zinc-100">
                <p class="text-sm text-zinc-700 flex-1 min-w-[16rem]">These add their shipping at checkout. Tick any you'd rather not: nothing is added for them any more, and the page says "shipping will be paid on collection" instead. The price shown never changes.</p>
                <button class="border border-red-300 text-red-800 px-4 py-2 text-xs font-semibold tracking-widest uppercase hover:bg-red-50 disabled:opacity-40" :disabled="removing || !toRemove.length" @click="removeShipping">{{ removing ? 'Stopping…' : `Stop adding shipping to ${toRemove.length}` }}</button>
            </div>
            <p v-if="!included.length" class="p-6 text-sm text-zinc-600">No piece has shipping in its price.</p>
            <table v-else class="w-full text-sm">
                <thead class="text-left text-[10px] tracking-widest uppercase text-zinc-500 bg-zinc-50">
                    <tr>
                        <th class="px-3 py-2 w-10"><input type="checkbox" aria-label="Tick every piece" :checked="included.length > 0 && toRemove.length === included.length" @change="untickAll($event.target.checked)" /></th>
                        <th class="px-3 py-2">Piece</th>
                        <th class="px-3 py-2 text-right">Weight</th>
                        <th class="px-3 py-2 text-right">Shipping</th>
                        <th class="px-3 py-2 text-right">Price shown</th>
                        <th class="px-3 py-2 text-right">Paid at checkout</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100">
                    <tr v-for="r in included" :key="r.id" :class="untick[r.id] ? 'bg-red-50/50' : ''">
                        <td class="px-3 py-2"><input v-model="untick[r.id]" type="checkbox" :aria-label="`Stop adding shipping to ${r.title}`" /></td>
                        <td class="px-3 py-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <img v-if="r.thumbnail" :src="r.thumbnail" alt="" loading="lazy" class="w-8 h-10 object-cover object-top bg-zinc-100 shrink-0" />
                                <div class="min-w-0">
                                    <p class="font-medium truncate">{{ r.title }}</p>
                                    <p class="text-xs text-zinc-500">{{ r.kind === 'series' ? (r.open_series ? `Series · ${r.open_series} open` : 'Series · none open') : `Sold singly · ${r.status}` }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ r.weight ? `${r.weight} kg` : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ money(r.shipping) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ money(r.price) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums font-semibold">{{ money(r.at_checkout) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else-if="!rows.length" class="p-6 text-sm text-zinc-600">Every imported piece has its shipping in the price. Nothing to do here.</p>
        <div v-else>
            <table class="w-full text-sm">
                <thead class="text-left text-[10px] tracking-widest uppercase text-zinc-500 bg-zinc-50">
                    <tr>
                        <th class="px-3 py-2 w-10"><input type="checkbox" aria-label="Tick every piece with a weight" :checked="ready.length > 0 && ready.length === rows.filter((r) => kg(r) > 0).length" @change="tickAll($event.target.checked)" /></th>
                        <th class="px-3 py-2">Piece</th>
                        <th class="px-3 py-2">Weight</th>
                        <th class="px-3 py-2 text-right">Shipping</th>
                        <th class="px-3 py-2 text-right">Price shown</th>
                        <th class="px-3 py-2 text-right">Paid at checkout</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100">
                    <tr v-for="r in rows" :key="r.id">
                        <td class="px-3 py-2"><input v-model="ticked[r.id]" type="checkbox" :disabled="!(kg(r) > 0)" :aria-label="`Add shipping to ${r.title}`" /></td>
                        <td class="px-3 py-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <img v-if="r.thumbnail" :src="r.thumbnail" alt="" loading="lazy" class="w-8 h-10 object-cover object-top bg-zinc-100 shrink-0" />
                                <div class="min-w-0">
                                    <p class="font-medium truncate">{{ r.title }}</p>
                                    <p class="text-xs text-zinc-500">{{ r.kind === 'series' ? (r.open_series ? `Series · ${r.open_series} open` : 'Series · none open') : `Sold singly · ${r.status}` }}<span v-if="why[r.id]"> · {{ why[r.id] }}</span></p>
                                </div>
                            </div>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap"><input v-model="weights[r.id]" type="number" min="0" max="50" step="0.05" inputmode="decimal" placeholder="kg" :aria-label="`Weight of ${r.title} in kilograms`" class="w-20 border border-zinc-300 px-2 py-1.5 text-sm" @input="ticked[r.id] = kg(r) > 0" /> kg</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ kg(r) > 0 ? money(shipping(r)) : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-500">{{ money(r.price) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums font-semibold">{{ kg(r) > 0 ? money(r.price + shipping(r)) : '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
