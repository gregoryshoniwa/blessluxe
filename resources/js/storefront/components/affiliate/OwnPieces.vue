<script>
import { api } from '../../../lib/api.js';
import { toast } from '../../../lib/dialog.js';
import QuickSeriesForm from '../../../admin/components/QuickSeriesForm.vue';
import { Plus, X, KeyRound, ExternalLink, AlertCircle } from 'lucide-vue-next';

/**
 * My shop → your own pieces. An affiliate lists their own stock with the same quick form
 * staff use, sees what sold, claims a sale with the buyer's collection reference, and
 * opens an issue for a return or refund. The money rules are the server's (AffiliateOwn).
 */
export default {
    name: 'OwnPieces',
    components: { QuickSeriesForm, Plus, X, KeyRound, ExternalLink, AlertCircle },
    emits: ['changed'],
    data() {
        return { d: null, adding: '', code: '', claiming: false, claimError: '', issueFor: null, issue: { kind: 'return', note: '' }, sending: false };
    },
    computed: {
        waitingSales() { return (this.d?.sales || []).filter((s) => s.status === 'awaiting_collection'); },
    },
    mounted() { this.load(); },
    methods: {
        async load() { try { this.d = await api.get('/api/account/affiliate/own'); } catch { this.d = null; } },
        saved() { this.adding = ''; this.load(); this.$emit('changed'); },
        async claim() {
            if (!this.code.trim() || this.claiming) return;
            this.claiming = true; this.claimError = '';
            try {
                const r = await api.post('/api/account/affiliate/own/claim', { code: this.code });
                this.d = r; this.code = '';
                toast(`${r.sale.amount} added to what we owe you`);
                this.$emit('changed');
            } catch (e) { this.claimError = e.message; }
            finally { this.claiming = false; }
        },
        async setStatus(p, status) {
            try { this.d = await api.put('/api/account/affiliate/own/pieces/' + p.id, { status }); this.$emit('changed'); } catch (e) { toast(e.message); }
        },
        openIssue(sale) { this.issueFor = sale || {}; this.issue = { kind: sale ? 'return' : 'other', note: '' }; },
        async sendIssue() {
            if (this.issue.note.trim().length < 5 || this.sending) return;
            this.sending = true;
            try {
                this.d = await api.post('/api/account/affiliate/own/issues', { sale_id: this.issueFor.id || null, kind: this.issue.kind, note: this.issue.note });
                this.issueFor = null;
                toast('Issue opened — we will follow it up');
            } catch (e) { toast(e.message); }
            finally { this.sending = false; }
        },
        saleWords(s) {
            if (s.held) return 'On hold — issue open';
            return { awaiting_collection: 'Waiting for the hand-over', awaiting_fill: 'Waiting for the series to fill', earned: 'Added to your earnings', refunded: 'Refunded to the buyer' }[s.status] || s.status;
        },
        date(v) { return new Date(v).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
    },
};
</script>

<template>
    <section v-if="d && d.enabled" class="bg-white border border-gold/15 mb-6">
        <header class="px-5 py-3 border-b border-gold/10 flex items-center justify-between gap-3 flex-wrap">
            <div>
                <h2 class="font-display text-sm tracking-widest uppercase">Your own pieces</h2>
                <p class="text-xs text-black/55 mt-0.5">Stock you already have or bring in yourself. It shows in your shop only, and the whole price is paid to you.</p>
            </div>
            <div v-if="!adding" class="flex flex-wrap gap-2">
                <button @click="adding = 'product'" class="bg-gold text-white px-4 min-h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2"><Plus class="w-4 h-4" /> Add a piece</button>
                <button @click="adding = 'series'" class="border border-black px-4 min-h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2 hover:bg-black hover:text-white transition-colors"><Plus class="w-4 h-4" /> Add a series</button>
            </div>
            <button v-else @click="adding = ''" class="border border-black px-4 min-h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2"><X class="w-4 h-4" /> Close the form</button>
        </header>

        <div v-if="adding" class="p-4 bg-cream-dark/30">
            <p v-if="d.ai.credit_on" class="text-xs text-black/60 mb-3">Your store credit: <strong>{{ d.ai.balance_label }}</strong> · <router-link to="/account?tab=credit" class="underline text-gold-dark">Top up</router-link></p>
            <QuickSeriesForm :key="adding" :mode="adding" api="/api/account/affiliate/own/quick" seller :ai-price="d.ai.credit_on ? d.ai.price_label : ''" @saved="saved" />
        </div>

        <template v-else>
            <!-- The hand-over -->
            <div v-if="waitingSales.length" class="px-5 py-4 border-b border-gold/10 bg-gold/5">
                <p class="text-sm"><strong>{{ d.waiting.collection }}</strong> is waiting on {{ d.waiting.collection_count }} hand-over{{ d.waiting.collection_count === 1 ? '' : 's' }}.
                    When the buyer has the piece, ask for the collection reference on their order and enter it here.</p>
                <form @submit.prevent="claim" class="mt-3 flex flex-wrap gap-2">
                    <div class="relative w-full sm:w-64">
                        <KeyRound class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-black/40" />
                        <input v-model="code" inputmode="numeric" maxlength="8" placeholder="6-digit reference" class="w-full border border-black/20 pl-9 pr-3 h-11 text-sm tracking-widest" aria-label="The buyer's collection reference" />
                    </div>
                    <button :disabled="claiming || !code.trim()" class="bg-gold text-white px-6 h-11 text-xs tracking-widest uppercase disabled:opacity-40">{{ claiming ? 'Checking…' : 'Claim the sale' }}</button>
                </form>
                <p v-if="claimError" class="mt-2 text-sm text-red-600" role="alert">{{ claimError }}</p>
            </div>

            <!-- What they listed -->
            <p v-if="!d.pieces.length" class="px-5 py-8 text-sm text-black/50 text-center">Nothing of your own listed yet. Add a piece you have in stock, or open a series for a run you are bringing in.</p>
            <ul v-else class="divide-y divide-gold/10">
                <li v-for="p in d.pieces" :key="p.id" class="px-5 py-3 flex items-center gap-3">
                    <img v-if="p.thumbnail" :src="p.thumbnail" alt="" class="w-12 h-16 object-cover object-top shrink-0" />
                    <div class="min-w-0 flex-1">
                        <p class="text-sm truncate">{{ p.title }}</p>
                        <p class="text-xs text-black/55">{{ p.price }} · {{ p.series ? 'Series' : 'Single piece' }} · {{ p.where === 'import' ? 'Import' : 'In Zimbabwe' }} · {{ p.sold }} sold
                            <span v-if="p.status !== 'published'" class="text-amber-700"> · Not on sale</span></p>
                    </div>
                    <a v-if="p.link && p.status === 'published'" :href="p.link" target="_blank" aria-label="Open it in the shop" class="w-11 h-11 flex items-center justify-center text-black/50 hover:text-gold shrink-0"><ExternalLink class="w-4 h-4" /></a>
                    <button v-if="p.status === 'published'" @click="setStatus(p, 'draft')" class="text-xs underline text-black/60 hover:text-black shrink-0 min-h-11">Take off sale</button>
                    <button v-else @click="setStatus(p, 'published')" class="text-xs underline text-gold-dark shrink-0 min-h-11">Put on sale</button>
                </li>
            </ul>

            <!-- What sold -->
            <div v-if="d.sales.length" class="border-t border-gold/10">
                <h3 class="px-5 pt-4 pb-2 text-[10px] tracking-widest uppercase text-black/55">Sales of your own pieces</h3>
                <div>
                    <table class="w-full text-sm">
                        <tbody>
                            <tr v-for="s in d.sales" :key="s.id" class="border-t border-gold/5">
                                <td class="px-5 py-3">{{ s.quantity }} × {{ s.title }}<span class="block text-xs text-black/45">Order …{{ s.order }} · {{ date(s.created_at) }}</span>
                                    <span v-if="s.buyer && (s.buyer.name || s.buyer.phone)" class="block text-xs text-black/70 mt-1">Hand over to {{ s.buyer.name || 'the buyer' }}<template v-if="s.buyer.phone"> · <a :href="'tel:' + s.buyer.phone" class="underline">{{ s.buyer.phone }}</a></template></span></td>
                                <td class="px-5 py-3 font-semibold whitespace-nowrap">{{ s.amount }}</td>
                                <td class="px-5 py-3 text-xs" :class="s.held ? 'text-amber-700' : s.status === 'earned' ? 'text-emerald-700' : 'text-black/60'">{{ saleWords(s) }}</td>
                                <td class="px-5 py-3 text-right"><button v-if="!s.held && s.status !== 'refunded'" @click="openIssue(s)" class="text-xs underline text-black/60 hover:text-black whitespace-nowrap">Return or refund</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p class="px-5 py-3 text-xs text-black/55 border-t border-gold/5">Earnings are paid out with the rest of your balance. Tell us where to pay — EcoCash number or bank account — in <strong>Messages</strong>.</p>
            </div>

            <!-- Issues -->
            <div v-if="d.issues.length" class="border-t border-gold/10 px-5 py-4">
                <h3 class="text-[10px] tracking-widest uppercase text-black/55 mb-2">Issues</h3>
                <ul class="space-y-2">
                    <li v-for="i in d.issues" :key="i.id" class="text-sm flex gap-2">
                        <AlertCircle :class="['w-4 h-4 mt-0.5 shrink-0', i.status === 'open' ? 'text-amber-600' : 'text-black/30']" />
                        <span><span class="capitalize font-medium">{{ i.kind }}</span> · {{ i.status === 'open' ? 'Open' : 'Closed' }} · {{ date(i.created_at) }} — {{ i.note }}
                            <span v-if="i.resolution" class="block text-xs text-black/55">BLESSLUXE: {{ i.resolution }}</span></span>
                    </li>
                </ul>
            </div>
        </template>

        <!-- Opening an issue -->
        <div v-if="issueFor" class="fixed inset-0 z-[70] bg-black/50 flex items-end sm:items-center justify-center" @click.self="issueFor = null">
            <form @submit.prevent="sendIssue" class="bg-white w-full sm:max-w-md p-5" role="dialog" aria-modal="true" aria-label="Open an issue">
                <h3 class="font-display tracking-widest uppercase">Return or refund</h3>
                <p v-if="issueFor.title" class="text-xs text-black/55 mt-1">{{ issueFor.quantity }} × {{ issueFor.title }} · {{ issueFor.amount }}</p>
                <p class="text-xs text-black/55 mt-2">BLESSLUXE sold this piece, so BLESSLUXE refunds the buyer. Tell us what happened; the sale is held until we close the issue.</p>
                <select v-model="issue.kind" class="mt-3 w-full border border-black/20 px-3 h-11 text-sm bg-white">
                    <option value="return">The buyer is returning it</option>
                    <option value="refund">The buyer should be refunded</option>
                    <option value="other">Something else</option>
                </select>
                <textarea v-model="issue.note" rows="4" maxlength="2000" placeholder="What happened?" class="mt-2 w-full border border-black/20 px-3 py-2 text-sm"></textarea>
                <div class="mt-3 flex justify-end gap-2">
                    <button type="button" @click="issueFor = null" class="border border-black px-5 h-11 text-xs tracking-widest uppercase">Cancel</button>
                    <button :disabled="sending || issue.note.trim().length < 5" class="bg-gold text-white px-6 h-11 text-xs tracking-widest uppercase disabled:opacity-40">{{ sending ? 'Sending…' : 'Open the issue' }}</button>
                </div>
            </form>
        </div>
    </section>
</template>
