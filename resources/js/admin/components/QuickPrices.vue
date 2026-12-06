<script>
/**
 * Change the markup on many pieces at once.
 *
 * Tick the pieces, type a % and/or a fixed profit, and every ticked row shows
 * what its price becomes and the profit that leaves — before anything changes.
 * The sum is the Quick form's own: cost × (1 + %) + fixed. Shipping is not in
 * the price — it is added at checkout and never touched here. Nothing changes until Apply is pressed, and only
 * for the ticked rows. A size already paid keeps what it paid.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';

export default {
    name: 'QuickPrices',
    data() {
        return { rows: [], loading: true, applying: false, ticked: {}, margin: 0, fixed: '', q: '', kind: 'all', error: '' };
    },
    computed: {
        shown() {
            const q = this.q.trim().toLowerCase();
            return this.rows.filter((r) => (this.kind === 'all' || r.kind === this.kind) && (!q || r.title.toLowerCase().includes(q)));
        },
        chosen() { return this.rows.filter((r) => this.ticked[r.id] && r.cost > 0); },
        fixedCents() { return Math.round((parseFloat(this.fixed) || 0) * 100); },
        /** Whether a markup has been typed at all — 0% and no fixed amount would sell everything at cost. */
        typed() { return (Number(this.margin) || 0) > 0 || this.fixedCents > 0; },
        allShownTicked() { const can = this.shown.filter((r) => r.cost > 0); return can.length > 0 && can.every((r) => this.ticked[r.id]); },
        gain() { return this.chosen.reduce((n, r) => n + (this.next(r) - r.price), 0); },
    },
    mounted() { this.load(); },
    methods: {
        money(c) { return `${c < 0 ? '-' : ''}$${(Math.abs(c) / 100).toFixed(2)}`; },
        /** The Quick form's sum, in whole cents: cost × (100 + %) is already cents × 100. */
        next(r) { return Math.round(r.cost * (100 + (Number(this.margin) || 0)) / 100 + this.fixedCents); },
        async load() {
            this.loading = true;
            try {
                const d = await api.get('/api/admin/quick/prices');
                this.rows = d.rows;
                this.margin = d.defaults.margin; this.fixed = d.defaults.fixed || '';
            } catch { this.error = 'Could not load the pieces.'; } finally { this.loading = false; }
        },
        tickShown(on) { for (const r of this.shown) this.ticked[r.id] = on && r.cost > 0; },
        async apply() {
            const n = this.chosen.length;
            if (!n || !this.typed) return;
            const down = this.chosen.filter((r) => this.next(r) < r.price).length;
            const up = this.chosen.filter((r) => this.next(r) > r.price).length;
            if (!(await confirmDialog({ title: `Change the price of ${n} piece${n === 1 ? '' : 's'}?`, body: `${up} go up and ${down} come down, for the next buyer. Anyone who has already paid keeps the price they paid.`, confirmLabel: 'Change prices' }))) return;
            this.applying = true; this.error = '';
            // In batches of 50, so any number of ticked pieces goes in one press.
            const ids = this.chosen.map((r) => r.id);
            let done = 0; let skipped = 0;
            try {
                for (let i = 0; i < ids.length; i += 50) {
                    const batch = ids.slice(i, i + 50);
                    const d = await api.post('/api/admin/quick/prices', { ids: batch, margin: Number(this.margin) || 0, fixed: parseFloat(this.fixed) || 0 });
                    done += d.updated.length; skipped += d.skipped;
                    for (const id of batch) delete this.ticked[id];
                    this.rows = d.rows;
                }
                toast(`${done} price${done === 1 ? '' : 's'} changed${skipped ? ` · ${skipped} skipped (no cost on record)` : ''}`);
            } catch (e) {
                const why = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not change those.';
                this.error = done ? `${done} changed, then it stopped: ${why} The rest are still ticked — press the button again.` : why;
            } finally { this.applying = false; }
        },
    },
};
</script>

<template>
    <div class="bg-white border border-zinc-200">
        <div class="p-4 border-b border-zinc-200 space-y-3">
            <p class="text-sm text-zinc-700 max-w-3xl">Tick the pieces, set the markup, and check what each price becomes before you apply. The markup is on what you pay the supplier. Shipping isn't in the price — it is added at checkout and isn't touched here.</p>
            <div class="flex flex-wrap items-end gap-3">
                <label class="text-xs text-zinc-600">Markup
                    <span class="flex items-center gap-1 mt-1"><input v-model.number="margin" type="number" min="0" max="500" class="w-20 border border-zinc-300 px-3 py-2 text-sm" /> %</span>
                </label>
                <label class="text-xs text-zinc-600">Fixed profit a piece
                    <span class="flex items-center gap-1 mt-1">$ <input v-model="fixed" type="number" min="0" step="0.5" inputmode="decimal" placeholder="0" class="w-24 border border-zinc-300 px-3 py-2 text-sm" /></span>
                </label>
                <button class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase disabled:opacity-40" :disabled="applying || !chosen.length || !typed" @click="apply">{{ applying ? 'Changing…' : `Change ${chosen.length} price${chosen.length === 1 ? '' : 's'}` }}</button>
                <span v-if="chosen.length && typed" class="text-xs text-zinc-600">If each sold once: {{ gain >= 0 ? '+' : '' }}{{ money(gain) }} against today's prices</span>
            </div>
            <p class="text-xs text-zinc-500">Use either or both — 0% with $5 is "cost plus five dollars". <span v-if="!typed" class="text-amber-800">Type a markup first: 0% and no fixed amount would sell at cost.</span></p>
            <div class="flex flex-wrap items-center gap-2">
                <input v-model="q" type="search" placeholder="Search by name" aria-label="Search pieces by name" class="border border-zinc-300 px-3 py-2 text-sm w-full sm:w-64" />
                <select v-model="kind" aria-label="Which pieces to show" class="border border-zinc-300 px-3 py-2 text-sm bg-white">
                    <option value="all">Series and single pieces</option>
                    <option value="series">Series only</option>
                    <option value="single">Single pieces only</option>
                </select>
                <span class="text-xs text-zinc-500">{{ shown.length }} shown · {{ chosen.length }} ticked</span>
            </div>
            <p v-if="error" class="text-sm text-red-700" role="alert">{{ error }}</p>
        </div>

        <p v-if="loading" class="p-6 text-sm text-zinc-500">Loading…</p>
        <p v-else-if="!shown.length" class="p-6 text-sm text-zinc-600">No pieces match.</p>
        <div v-else>
            <table class="w-full text-sm">
                <thead class="text-left text-[10px] tracking-widest uppercase text-zinc-500 bg-zinc-50">
                    <tr>
                        <th class="px-3 py-2 w-10"><input type="checkbox" aria-label="Tick every piece shown" :checked="allShownTicked" @change="tickShown($event.target.checked)" /></th>
                        <th class="px-3 py-2">Piece</th>
                        <th class="px-3 py-2 text-right">Cost</th>
                        <th class="px-3 py-2 text-right">Shipping at checkout</th>
                        <th class="px-3 py-2 text-right">Price now</th>
                        <th class="px-3 py-2 text-right">Profit now</th>
                        <th class="px-3 py-2 text-right">Becomes</th>
                        <th class="px-3 py-2 text-right">New profit</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100">
                    <tr v-for="r in shown" :key="r.id" :class="ticked[r.id] ? 'bg-gold/5' : ''">
                        <td class="px-3 py-2"><input v-model="ticked[r.id]" type="checkbox" :disabled="!(r.cost > 0)" :aria-label="`Change the price of ${r.title}`" /></td>
                        <td class="px-3 py-2">
                            <div class="flex items-center gap-2 min-w-0">
                                <img v-if="r.thumbnail" :src="r.thumbnail" alt="" loading="lazy" class="w-8 h-10 object-cover object-top bg-zinc-100 shrink-0" />
                                <div class="min-w-0">
                                    <p class="font-medium truncate">{{ r.title }}</p>
                                    <p class="text-xs text-zinc-500">{{ r.kind === 'series' ? (r.open_series ? `Series · ${r.open_series} open` : 'Series · none open') : `Sold singly · ${r.status}` }}<span v-if="!(r.cost > 0)" class="text-amber-800"> · no cost on record — set it in the piece's own form</span></p>
                                </div>
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ r.cost > 0 ? money(r.cost) : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ r.shipping ? money(r.shipping) : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ money(r.price) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ r.profit === null ? '—' : money(r.profit) }}</td>
                        <td :class="['px-3 py-2 text-right tabular-nums font-semibold', ticked[r.id] && typed && next(r) < r.price ? 'text-red-700' : '']">{{ ticked[r.id] && typed && r.cost > 0 ? money(next(r)) : '—' }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ ticked[r.id] && typed && r.cost > 0 ? money(next(r) - r.cost) : '—' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
