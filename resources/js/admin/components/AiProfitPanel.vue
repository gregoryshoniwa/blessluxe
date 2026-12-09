<script>
import { api } from '../../lib/api.js';

/**
 * What the paid AI features made: the Fitting Room's pictures and videos and the affiliates'
 * AI helpers — what was paid from store credit against what the AI cost, by period.
 */
export default {
    name: 'AiProfitPanel',
    data() { return { d: null, period: 'month', loading: false }; },
    mounted() { this.load(); },
    methods: {
        async load() {
            this.loading = true;
            try { this.d = await api.get('/api/admin/ai-profit?period=' + this.period); } catch { this.d = null; }
            finally { this.loading = false; }
        },
        pick(p) { this.period = p; this.load(); },
        tone(v) { return v < 0 ? 'text-red-700' : v > 0 ? 'text-emerald-700' : 'text-zinc-500'; },
        usd(v) { return (v < 0 ? '-' : '') + '$' + Math.abs(v).toFixed(2); },
    },
};
</script>

<template>
    <section v-if="d" id="ai-profit" class="bg-white border border-zinc-200 mb-6">
        <header class="px-4 py-3 border-b border-zinc-200 flex flex-wrap items-center justify-between gap-3">
            <h2 class="text-xs tracking-widest uppercase text-zinc-500">What the AI earned</h2>
            <div class="flex flex-wrap gap-1">
                <button v-for="(label, id) in d.periods" :key="id" @click="pick(id)" :class="['px-3 py-1.5 text-xs border', period === id ? 'bg-zinc-900 text-white border-zinc-900' : 'border-zinc-300 hover:bg-zinc-50']">{{ label }}</button>
            </div>
        </header>
        <div :class="['p-4 space-y-4', loading && 'opacity-60']" :aria-busy="loading">
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div class="border border-zinc-200 p-3"><p class="text-xs text-zinc-500">Customers and affiliates paid</p><p class="text-2xl font-semibold tabular-nums">{{ d.total.income }}</p></div>
                <div class="border border-zinc-200 p-3"><p class="text-xs text-zinc-500">The AI cost us</p><p class="text-2xl font-semibold tabular-nums">{{ d.total.cost }}</p></div>
                <div class="border border-zinc-200 p-3"><p class="text-xs text-zinc-500">Profit<span v-if="d.total.margin !== null"> · {{ d.total.margin }}% of what was paid</span></p><p :class="['text-2xl font-semibold tabular-nums', tone(d.total.profit_value)]">{{ d.total.profit }}</p></div>
            </div>

            <div>
                <table class="w-full text-sm">
                    <thead class="text-xs text-zinc-500 text-left"><tr><th class="py-2 pr-3">What</th><th class="py-2 pr-3 text-right">Made</th><th class="py-2 pr-3 text-right">Paid</th><th class="py-2 pr-3 text-right">Cost</th><th class="py-2 pr-3 text-right">Profit</th><th class="py-2 text-right">Margin</th></tr></thead>
                    <tbody>
                        <tr v-if="!d.rows.length"><td colspan="6" class="py-6 text-center text-zinc-400">Nothing has been made in this period yet.</td></tr>
                        <tr v-for="r in d.rows" :key="r.name" class="border-t border-zinc-100">
                            <td class="py-2 pr-3">{{ r.name }}<span v-if="r.note" class="block text-xs text-zinc-400">{{ r.note }}</span></td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ r.count }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ r.income }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ r.cost }}</td>
                            <td :class="['py-2 pr-3 text-right tabular-nums font-medium', tone(r.profit_value)]">{{ r.profit }}</td>
                            <td class="py-2 text-right tabular-nums">{{ r.margin === null ? '—' : r.margin + '%' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div>
                <p class="text-xs text-zinc-500 mb-2">Profit, month by month</p>
                <div class="grid grid-cols-3 sm:grid-cols-6 gap-2">
                    <div v-for="m in d.by_month" :key="m.month" class="border border-zinc-200 p-2 text-center">
                        <p class="text-[11px] text-zinc-500">{{ m.month }}</p>
                        <p :class="['text-sm font-semibold tabular-nums', tone(m.profit)]">{{ usd(m.profit) }}</p>
                        <p class="text-[11px] text-zinc-400 tabular-nums">{{ usd(m.income) }} in</p>
                    </div>
                </div>
            </div>
            <p v-if="d.free" class="text-sm text-zinc-600 border border-zinc-200 px-3 py-2 max-w-3xl">Free AI credit used in this period: <strong>{{ d.free.used }}</strong> · {{ d.free.given }} given to {{ d.free.accounts }} account{{ d.free.accounts === 1 ? '' : 's' }} since the start, {{ d.free.unspent }} not used yet. What it paid for is not in "paid" above; the AI it bought is in the cost.</p>
            <p class="text-xs text-zinc-500 max-w-3xl">This is the margin on the AI alone. A failed fitting or video was refunded and is not counted as paid; anything the AI charged us for always counts as cost. The payment charge on a store-credit top-up is not in these figures, and neither is the AI the shop uses for itself (LUXE, the marketing agents, your own quick form).</p>
        </div>
    </section>
</template>
