<script>
import { api } from '../../lib/api.js';
import { toast, toastError } from '../../lib/dialog.js';

/**
 * Affiliates' own pieces, for staff: the switch, what an AI use costs them, and the
 * issues (returns and refunds) to track. Resolving an issue as "refund" voids the sale;
 * the buyer's money goes back with the order's ordinary Refund button.
 */
export default {
    name: 'AffiliateOwnPanel',
    data() { return { d: null, on: false, price: 0.1, saving: false, notes: {}, busy: '' }; },
    mounted() { this.load(); },
    methods: {
        apply(d) { this.d = d; this.on = d.settings.enabled; this.price = d.settings.ai_cents / 100; },
        async load() { try { this.apply(await api.get('/api/admin/affiliate-own')); } catch { this.d = null; } },
        async save() {
            this.saving = true;
            try { this.apply(await api.put('/api/admin/affiliate-own', { enabled: this.on, ai_cents: Math.round(Number(this.price) * 100) })); toast('Saved'); }
            catch (e) { toastError(e, 'Could not save — check the price.'); }
            finally { this.saving = false; }
        },
        async resolve(i, outcome) {
            this.busy = i.id;
            try { this.apply(await api.put('/api/admin/affiliate-issues/' + i.id, { outcome, note: this.notes[i.id] || null })); toast('Issue closed'); }
            catch (e) { toastError(e); }
            finally { this.busy = ''; }
        },
        date(v) { return new Date(v).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
    },
};
</script>

<template>
    <section v-if="d" class="bg-white border border-zinc-200 mb-6">
        <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Affiliates' own pieces <span v-if="d.open" class="ml-2 bg-amber-100 text-amber-800 px-2 py-0.5 normal-case tracking-normal">{{ d.open }} open issue{{ d.open === 1 ? '' : 's' }}</span></h2>
        <div class="p-4 space-y-4">
            <p class="text-sm text-zinc-600 max-w-3xl">
                An affiliate lists their own stock from My shop. It shows in their shop only, is sold through our checkout, and the whole price is owed to them —
                on payment for an import, or when they enter the buyer's collection reference for a piece already in Zimbabwe. They tell you where to pay in Messages; pay and press Mark paid as usual.
                We keep the shipping a buyer pays on an import and pay the courier. <strong>The terms page must cover this before it is switched on.</strong>
            </p>
            <div class="flex flex-wrap items-end gap-x-8 gap-y-3">
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" v-model="on" class="accent-gold w-4 h-4" /><span class="text-sm font-medium">Affiliates may add their own pieces</span></label>
                <label class="block">
                    <span class="block text-xs text-zinc-500 mb-1">Price of one AI use (US$ {{ (d.limits.ai_cents[0] / 100).toFixed(2) }} – {{ (d.limits.ai_cents[1] / 100).toFixed(2) }}), from their store credit</span>
                    <input type="number" step="0.01" v-model="price" class="border border-zinc-300 px-3 py-2 w-full sm:w-40 text-sm" />
                </label>
                <button @click="save" :disabled="saving" class="bg-zinc-900 text-white px-5 py-2 text-sm disabled:opacity-50">{{ saving ? 'Saving…' : 'Save' }}</button>
            </div>
            <p class="text-sm text-zinc-600"><strong>{{ d.pieces }}</strong> pieces listed by affiliates · <strong>{{ d.awaiting }}</strong> waiting on a hand-over or a series filling.</p>

            <div v-if="d.issues.length">
                <table class="w-full text-sm">
                    <thead class="text-xs text-zinc-500 text-left"><tr><th class="py-2 pr-3">Affiliate</th><th class="py-2 pr-3">Issue</th><th class="py-2 pr-3">Sale</th><th class="py-2">Outcome</th></tr></thead>
                    <tbody>
                        <tr v-for="i in d.issues" :key="i.id" class="border-t border-zinc-100 align-top">
                            <td class="py-3 pr-3"><router-link :to="'/admin/affiliates/' + i.affiliate_id" class="underline">{{ i.affiliate }}</router-link><span class="block text-xs text-zinc-500">{{ date(i.created_at) }} · by {{ i.opened_by }}</span></td>
                            <td class="py-3 pr-3 max-w-md"><span class="capitalize font-medium">{{ i.kind }}</span> — {{ i.note }}</td>
                            <td class="py-3 pr-3 text-xs"><template v-if="i.sale">{{ i.sale.quantity }} × {{ i.sale.title }} · {{ i.sale.amount }}<span class="block text-zinc-500">{{ i.sale.status.replace('_', ' ') }}<router-link v-if="i.order_id" :to="'/admin/orders/' + i.order_id" class="underline ml-1">open the order</router-link></span></template><template v-else>—</template></td>
                            <td class="py-3">
                                <template v-if="i.status === 'open'">
                                    <input v-model="notes[i.id]" maxlength="500" placeholder="A note for the affiliate (optional)" class="border border-zinc-300 px-2 py-1.5 text-sm w-full sm:w-64 mb-2" />
                                    <div class="flex flex-wrap gap-2">
                                        <button :disabled="busy === i.id" @click="resolve(i, 'released')" class="border border-zinc-400 px-3 py-1.5 text-xs">Sale stands</button>
                                        <button :disabled="busy === i.id" @click="resolve(i, 'refunded')" class="border border-red-400 text-red-700 px-3 py-1.5 text-xs">Void the sale</button>
                                        <button :disabled="busy === i.id" @click="resolve(i, 'closed')" class="border border-zinc-300 px-3 py-1.5 text-xs text-zinc-600">Just close</button>
                                    </div>
                                    <p class="text-[11px] text-zinc-500 mt-1">"Void the sale" stops it being paid out. Refund the buyer from the order page.</p>
                                </template>
                                <template v-else><span class="capitalize">{{ i.outcome }}</span><span v-if="i.resolution" class="block text-xs text-zinc-500">{{ i.resolution }}</span></template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</template>
