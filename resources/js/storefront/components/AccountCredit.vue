<script>
import { api } from '../../lib/api.js';
import { toast } from '../../lib/dialog.js';
import PayWith from './PayWith.vue';
import { Wallet, Gift, Plus, Check } from 'lucide-vue-next';

/**
 * Account → Store credit: the balance, adding to it, turning a gift voucher
 * into it, and every movement. There is nothing here that sends credit to
 * another person or takes it out as cash — by design, and the page says so.
 */
export default {
    name: 'AccountCredit',
    components: { PayWith, Wallet, Gift, Plus, Check },
    data() {
        return {
            loading: true, credit: null, balance: 0, room: 0, history: [],
            adding: false, amount: null, custom: '', amountError: '',
            code: '', redeeming: false, codeError: '',
        };
    },
    computed: {
        presets() {
            if (!this.credit) return [];

            return [1000, 2000, 5000, 10000].filter((c) => c >= this.credit.min_topup && c <= Math.min(this.credit.max_topup, this.room));
        },
        amountCents() {
            if (this.custom !== '') { const n = Math.round(parseFloat(this.custom) * 100); return Number.isFinite(n) ? n : 0; }

            return this.amount || 0;
        },
        full() { return this.credit && this.room < this.credit.min_topup; },
    },
    async mounted() {
        await this.load();
        // Arriving from a voucher email: the code is already in the box.
        const code = this.$route.query.code;
        if (code) this.code = String(code);
    },
    methods: {
        money(c) { return '$' + (Math.abs(c) / 100).toFixed(2); },
        whole(c) { return '$' + Math.round(c / 100); },
        day(iso) { return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' }); },
        async load() {
            try {
                const d = await api.get('/api/account/credit');
                Object.assign(this, { credit: d.credit, balance: d.balance, room: d.room, history: d.history });
                this.amount = this.presets[0] || null;
            } catch { this.credit = null; }
            finally { this.loading = false; }
        },
        pick(c) { this.amount = c; this.custom = ''; this.amountError = ''; },
        /** Checked here so the shopper hears it before the gateway is asked; the server checks again. */
        check() {
            const c = this.amountCents, k = this.credit;
            this.amountError = !c ? 'Choose an amount.'
                : c < k.min_topup ? `The smallest amount you can add is ${this.money(k.min_topup)}.`
                : c > k.max_topup ? `The most you can add at once is ${this.money(k.max_topup)}.`
                : c > this.room ? `You can add up to ${this.money(this.room)} — an account holds at most ${this.whole(k.max_balance)}.` : '';

            return !this.amountError;
        },
        onErrors(e) { this.amountError = e.amount?.[0] || ''; },
        async redeem() {
            if (this.redeeming || !this.code.trim()) return;
            this.redeeming = true; this.codeError = '';
            try {
                const r = await api.post('/api/account/credit/redeem', { code: this.code.trim() });
                this.balance = r.balance; this.history = r.history; this.room = Math.max(0, this.credit.max_balance - r.balance);
                this.code = '';
                toast(`${this.money(r.amount)} added to your store credit`);
                this.$router.replace({ query: { ...this.$route.query, code: undefined } });
            } catch (e) {
                this.codeError = e.status === 429 ? 'Too many tries — wait a minute and try again.' : (e.payload?.error || 'Could not add that voucher.');
            } finally { this.redeeming = false; }
        },
    },
};
</script>

<template>
    <div>
        <div v-if="loading" class="space-y-3"><div class="h-28 bg-cream-dark/40 animate-pulse"></div><div class="h-40 bg-cream-dark/40 animate-pulse"></div></div>

        <p v-else-if="!credit?.enabled" class="border border-black/10 p-6 text-sm text-black/60">Store credit isn't available right now.</p>

        <div v-else class="space-y-6">
            <!-- Balance -->
            <section class="bg-black text-white p-6 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-[10px] tracking-[0.3em] uppercase text-white/60 flex items-center gap-2"><Wallet class="w-4 h-4 text-gold" /> Store credit</p>
                    <p class="font-display text-4xl mt-2">{{ money(balance) }}</p>
                    <p class="text-xs text-white/60 mt-1">Ready to use at checkout · holds up to {{ whole(credit.max_balance) }}</p>
                </div>
                <button v-if="!adding && !full" @click="adding = true" class="bg-gold text-white px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark inline-flex items-center gap-2">
                    <Plus class="w-4 h-4" /> Add credit
                </button>
            </section>

            <p v-if="full" class="border border-black/10 px-4 py-3 text-sm text-black/60">Your credit is at its {{ whole(credit.max_balance) }} limit. Spend some and you can add more.</p>

            <!-- Add credit -->
            <section v-if="adding && !full" class="border border-gold/30 p-5">
                <h3 class="font-display text-lg tracking-widest uppercase mb-4">Add credit</h3>
                <div class="flex flex-wrap gap-2 mb-3">
                    <button v-for="c in presets" :key="c" type="button" @click="pick(c)" :aria-pressed="amount === c && custom === ''"
                        :class="['min-h-11 px-5 border text-sm transition-colors', amount === c && custom === '' ? 'border-gold bg-gold text-white' : 'border-black/15 hover:border-gold hover:text-gold']">{{ whole(c) }}</button>
                    <label class="flex items-center border border-black/15 focus-within:border-gold w-full sm:w-40">
                        <span class="pl-3 text-black/50">$</span>
                        <input v-model="custom" @input="amountError = ''" type="number" inputmode="decimal" min="0" step="1" placeholder="Other" aria-label="Another amount in dollars"
                            class="w-full px-2 py-2.5 focus:outline-none bg-transparent" />
                    </label>
                </div>
                <p v-if="amountError" class="text-sm text-red-600 mb-3">{{ amountError }}</p>
                <p class="text-xs text-black/55 mb-4">Between {{ money(credit.min_topup) }} and {{ money(Math.min(credit.max_topup, room)) }} this time.</p>

                <PayWith endpoint="/api/account/credit/topup" :amount-cents="amountCents" :payload="() => ({ amount: amountCents })" :before="check" label="Add" @errors="onErrors" />
                <button type="button" @click="adding = false" class="block mx-auto mt-3 text-xs text-black/50 underline">Not now</button>
            </section>

            <!-- Voucher -->
            <section class="border border-black/10 p-5">
                <h3 class="font-display text-lg tracking-widest uppercase mb-1 flex items-center gap-2"><Gift class="w-4 h-4 text-gold" /> Have a gift voucher?</h3>
                <p class="text-sm text-black/60 mb-3">Enter the code and it becomes credit on this account.</p>
                <form @submit.prevent="redeem" class="flex flex-wrap gap-2">
                    <input v-model="code" @input="codeError = ''" placeholder="BL-XXXX-XXXX-XXXX" maxlength="40" autocapitalize="characters" autocomplete="off" aria-label="Gift voucher code"
                        :class="['flex-1 min-w-0 w-full sm:w-auto border px-4 py-3 font-mono uppercase focus:outline-none focus:border-gold', codeError ? 'border-red-500' : 'border-black/15']" />
                    <button type="submit" :disabled="redeeming || !code.trim()" class="bg-black text-white px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase disabled:opacity-40">{{ redeeming ? 'Adding…' : 'Add it' }}</button>
                </form>
                <p v-if="codeError" class="text-sm text-red-600 mt-2">{{ codeError }}</p>
                <p v-if="credit.vouchers" class="text-sm mt-4">
                    Want to treat someone? <router-link to="/gift-voucher" class="text-gold-dark underline underline-offset-4">Send a gift voucher</router-link>
                </p>
            </section>

            <!-- The rules, said plainly -->
            <section class="bg-cream-dark/40 p-5 text-sm text-black/70">
                <h3 class="font-semibold text-black mb-2">How store credit works</h3>
                <ul class="space-y-1.5">
                    <li class="flex gap-2"><Check class="w-4 h-4 text-gold flex-shrink-0 mt-0.5" /> It pays for anything at BLESSLUXE — tick "Use my store credit" at checkout.</li>
                    <li class="flex gap-2"><Check class="w-4 h-4 text-gold flex-shrink-0 mt-0.5" /> It doesn't expire, and a refunded order paid with credit comes back as credit.</li>
                    <li class="flex gap-2"><Check class="w-4 h-4 text-gold flex-shrink-0 mt-0.5" /> It is for shopping here only: it can't be sent to another account or withdrawn as cash. To pay for someone else, send them a gift voucher.</li>
                    <li class="flex gap-2"><Check class="w-4 h-4 text-gold flex-shrink-0 mt-0.5" /> It is separate from Bees — Bees are earned, never bought, and the two don't convert.</li>
                </ul>
            </section>

            <!-- History -->
            <section>
                <h3 class="font-display text-lg tracking-widest uppercase mb-3">History</h3>
                <p v-if="!history.length" class="text-sm text-black/55">Nothing yet.</p>
                <ul v-else class="border border-black/10 divide-y divide-black/10">
                    <li v-for="h in history" :key="h.id" class="flex items-center justify-between gap-3 px-4 py-3 text-sm">
                        <div class="min-w-0">
                            <p class="truncate">{{ h.label }}</p>
                            <p class="text-xs text-black/50">{{ day(h.at) }}<template v-if="h.reference"> · <span class="font-mono">{{ h.reference }}</span></template></p>
                        </div>
                        <div class="text-right flex-shrink-0">
                            <p :class="['tabular-nums font-medium', h.delta > 0 ? 'text-emerald-600' : 'text-black']">{{ h.delta > 0 ? '+' : '−' }}{{ money(h.delta) }}</p>
                            <p class="text-xs text-black/45 tabular-nums">{{ money(h.balance_after) }}</p>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </div>
</template>
