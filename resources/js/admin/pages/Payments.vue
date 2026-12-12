<script>
import { api } from '../../lib/api.js';
import { toast, toastError } from '../../lib/dialog.js';
import AiProfitPanel from '../components/AiProfitPanel.vue';

/**
 * Payment gateways. Two tables: which gateways are ON, and which payment
 * method (as the customer thinks of it) goes to which gateway. What the
 * customer will see is worked out from those and previewed below.
 */
export default {
    name: 'AdminPayments',
    components: { AiProfitPanel },
    data() { return { settings: null, methods: [], preview: [], recent: [], pendingCount: 0, loading: true, saving: false, reconciling: false, credit: null, creditForm: null, savingCredit: false, fitting: null, fittingPicture: 'best', fittingPrice: 0.5, fittingOn: true, savingFitting: false, fittingVideos: true, fittingVideoPrices: {}, freeOn: true, freeAmount: 1 }; },
    computed: {
        gatewayList() { return this.settings ? Object.values(this.settings.gateways) : []; },
    },
    mounted() { this.load(); this.loadCredit(); this.loadFitting(); },
    methods: {
        async load() {
            try { this.apply(await api.get('/api/admin/payments')); }
            catch (e) { toastError(e); }
            finally { this.loading = false; }
        },
        apply(d) { this.settings = d.settings; this.methods = d.methods; this.preview = d.preview; if (d.recent) { this.recent = d.recent; this.pendingCount = d.pending_count; } },
        /** Gateways that could take this method right now. */
        choicesFor(methodId) { return this.gatewayList.filter((g) => g.enabled && g.methods.includes(methodId)); },
        /** The Fitting Room: what one AI fitting costs a customer (taken from their store credit). */
        async loadFitting() {
            try { this.applyFitting(await api.get('/api/admin/fitting-room')); } catch { this.fitting = null; }
        },
        applyFitting(d) {
            this.fitting = d; this.fittingPrice = d.settings.price_cents / 100; this.fittingOn = d.settings.enabled; this.fittingVideos = d.settings.videos; this.fittingPicture = d.settings.picture_engine;
            this.freeOn = d.free.enabled; this.freeAmount = d.free.welcome_cents / 100;
            this.fittingVideoPrices = Object.fromEntries(Object.entries(d.settings.video_prices).map(([k, c]) => [k, c / 100]));
        },
        async saveFitting() {
            this.savingFitting = true;
            try {
                this.applyFitting(await api.put('/api/admin/fitting-room', { enabled: this.fittingOn, price_cents: Math.round(Number(this.fittingPrice) * 100), videos: this.fittingVideos, picture_engine: this.fittingPicture,
                    free_enabled: this.freeOn, free_cents: Math.round(Number(this.freeAmount) * 100),
                    video_prices: Object.fromEntries(Object.entries(this.fittingVideoPrices).map(([k, v]) => [k, Math.round(Number(v) * 100)])) }));
                toast('Fitting Room settings saved');
            } catch (e) { toastError(e, 'Could not save — the price must be inside its range.'); }
            finally { this.savingFitting = false; }
        },
        /** Store credit: its own settings key, saved on its own. The form works in dollars. */
        async loadCredit() {
            try { this.applyCredit(await api.get('/api/admin/store-credit')); } catch { this.credit = null; }
        },
        applyCredit(d) {
            this.credit = d;
            const s = d.settings;
            this.creditForm = { enabled: s.enabled, vouchers: s.vouchers, ...Object.fromEntries(Object.keys(d.limits).map((k) => [k, s[k] / 100])) };
        },
        dollars(c) { return '$' + (c / 100).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }); },
        async saveCredit() {
            this.savingCredit = true;
            try {
                const f = this.creditForm;
                const body = { enabled: f.enabled, vouchers: f.vouchers };
                for (const k of Object.keys(this.credit.limits)) body[k] = Math.round(Number(f[k]) * 100);
                this.applyCredit(await api.put('/api/admin/store-credit', body));
                toast('Store credit settings saved');
            } catch (e) {
                toastError(e, 'Could not save — check each amount is inside its range.');
            } finally { this.savingCredit = false; }
        },
        async save() {
            this.saving = true;
            try {
                const gateways = {}; for (const g of this.gatewayList) gateways[g.id] = { enabled: g.enabled, ...(g.popup ? { checkout: g.checkout } : {}) };
                this.apply(await api.put('/api/admin/payments', { gateways, routes: this.settings.routes, tax: this.settings.tax }));
                toast('Payment settings saved');
            } catch (e) { toastError(e); await this.load(); }
            finally { this.saving = false; }
        },
        toggleGateway(g) {
            g.enabled = !g.enabled;
            // Switching a gateway off takes its routes with it, so the table never points at nothing.
            if (!g.enabled) for (const m of Object.keys(this.settings.routes)) if (this.settings.routes[m] === g.id) this.settings.routes[m] = null;
        },
        async reconcile() {
            this.reconciling = true;
            try { const r = await api.post('/api/admin/payments/reconcile'); toast(`Checked ${r.checked} pending · ${r.settled} settled` + (r.recovered ? ` · ${r.recovered} closed one(s) turned out paid` : '') + (r.left ? ` · ${r.left} still open — press again` : '')); await this.load(); }
            catch (e) { toastError(e); }
            finally { this.reconciling = false; }
        },
        when(iso) { return new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); },
        tone(s) { return { paid: 'bg-emerald-100 text-emerald-700', pending: 'bg-amber-100 text-amber-800', failed: 'bg-red-100 text-red-700', cancelled: 'bg-zinc-100 text-zinc-600' }[s] || 'bg-zinc-100'; },
    },
};
</script>

<template>
    <div class="px-4 sm:px-8 py-8 max-w-[1100px]">
        <header class="mb-6 flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-3xl font-serif">Payments</h1>
                <p class="text-sm text-zinc-500 mt-1">Which gateways take money, and which way of paying goes to which gateway.</p>
            </div>
            <button @click="save" :disabled="saving || loading" class="px-5 py-2 text-sm bg-zinc-900 text-white hover:bg-zinc-700 disabled:opacity-50">{{ saving ? 'Saving…' : 'Save changes' }}</button>
        </header>

        <p v-if="loading" class="text-sm text-zinc-500 py-10">Loading…</p>
        <template v-else>
            <!-- Gateways -->
            <section class="bg-white border border-zinc-200 mb-6">
                <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Gateways</h2>
                <div v-for="g in gatewayList" :key="g.id" class="flex flex-wrap items-center gap-4 px-4 py-4 border-b border-zinc-100 last:border-0">
                    <label class="flex items-center gap-3 min-w-[12rem]">
                        <input type="checkbox" :checked="g.enabled" :disabled="!g.configured" @change="toggleGateway(g)" class="accent-gold w-4 h-4" />
                        <span class="font-medium">{{ g.label }}</span>
                    </label>
                    <span :class="['text-[10px] tracking-widest uppercase px-2 py-1', g.configured ? 'bg-emerald-100 text-emerald-700' : 'bg-zinc-100 text-zinc-500']">{{ g.configured ? 'Credentials set' : 'No credentials' }}</span>
                    <span class="text-xs text-zinc-500">{{ g.mode === 'hosted' ? 'Hosted page — the customer chooses the method there' : 'Direct — we take the method and phone number' }}</span>
                    <span class="text-xs text-zinc-500 ml-auto">Takes: {{ g.methods.map((m) => methods.find((x) => x.id === m)?.label || m).join(', ') }}</span>
                    <p v-if="!g.configured" class="w-full text-xs text-zinc-500">Add its keys to the environment (see <code>.env.example</code>) and it can be switched on.</p>
                    <!-- A gateway whose checkout can open over our own page. -->
                    <fieldset v-if="g.popup" class="w-full flex flex-wrap items-center gap-x-5 gap-y-2 pt-1">
                        <legend class="float-left mr-5 text-xs tracking-widest uppercase text-zinc-500">Checkout opens</legend>
                        <label class="flex items-center gap-2 text-sm cursor-pointer">
                            <input type="radio" v-model="g.checkout" value="popup" :name="`checkout-${g.id}`" class="accent-gold w-4 h-4" />
                            In a pop-up over our checkout <span class="text-zinc-500">(the shopper never leaves the shop)</span>
                        </label>
                        <label class="flex items-center gap-2 text-sm cursor-pointer">
                            <input type="radio" v-model="g.checkout" value="page" :name="`checkout-${g.id}`" class="accent-gold w-4 h-4" />
                            On {{ g.label }}'s own page <span class="text-zinc-500">(a full-page redirect, then back)</span>
                        </label>
                    </fieldset>
                </div>
            </section>

            <!-- Tax shown to customers -->
            <section class="bg-white border border-zinc-200 mb-6">
                <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Tax</h2>
                <div class="p-4 space-y-3">
                    <label class="flex items-center gap-3">
                        <input type="checkbox" v-model="settings.tax.enabled" class="accent-gold w-4 h-4" />
                        <span class="text-sm font-medium">Tell customers how much {{ settings.tax.label }} is inside the price</span>
                    </label>
                    <div class="flex flex-wrap items-end gap-4">
                        <label class="text-xs text-zinc-500">
                            Rate
                            <span class="flex items-center gap-1 mt-1">
                                <input type="number" step="0.1" min="0" max="100" v-model.number="settings.tax.rate" class="border border-zinc-300 px-3 py-2 w-24 text-sm text-zinc-900" />
                                <span class="text-sm text-zinc-900">%</span>
                            </span>
                        </label>
                        <label class="text-xs text-zinc-500">
                            Called
                            <input v-model="settings.tax.label" maxlength="24" class="block border border-zinc-300 px-3 py-2 w-32 text-sm text-zinc-900 mt-1" />
                        </label>
                    </div>
                    <p class="text-xs text-zinc-500 max-w-3xl">
                        Zimbabwe requires prices quoted to the public to already include VAT, so this only <strong>discloses</strong> the tax inside a price — it never adds to what a customer pays.
                        The standard rate is 15.5% from 1 January 2026 (Finance Act 2025). Only switch it on if BLESSLUXE is VAT-registered, which is required once turnover passes US$25,000 in any 12 months.
                    </p>
                </div>
            </section>

            <AiProfitPanel />

            <!-- The Fitting Room -->
            <section v-if="fitting" class="bg-white border border-zinc-200 mb-6">
                <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Fitting Room</h2>
                <div class="p-4 space-y-4">
                    <p class="text-sm text-zinc-600 max-w-3xl">
                        A customer puts pieces from the shop on their own photo with AI. Each picture costs us about 8–10 cents to make, and the customer pays the price below before it is made — from their free AI credit first, then their store credit. A picture that fails is not charged.
                    </p>
                    <p v-if="!fitting.credit_on" class="text-sm text-amber-700 bg-amber-50 border border-amber-200 px-3 py-2 max-w-3xl">
                        Store credit is switched off, so a customer can only spend their free AI credit{{ freeOn ? '' : ' — and that is off too, so nothing can be made' }}. Once it is used up they can't top up until store credit is switched on below.
                    </p>
                    <div class="border border-gold/40 bg-gold/5 p-3 max-w-3xl">
                        <p class="text-sm font-medium">Free AI credit</p>
                        <p class="text-xs text-zinc-600 mt-1">Given once to each account with a confirmed email, to try the AI with. It pays only for fittings, fitting videos and affiliates' AI helpers — never for an order — and can't be sent to anyone, withdrawn or bought. The AI it buys is our cost.</p>
                        <div class="flex flex-wrap items-end gap-x-8 gap-y-3 mt-3">
                            <label class="flex items-center gap-2 cursor-pointer">
                                <input type="checkbox" v-model="freeOn" class="accent-gold w-4 h-4" />
                                <span class="text-sm font-medium">Give new accounts free AI credit</span>
                            </label>
                            <label class="block">
                                <span class="block text-xs text-zinc-500 mb-1">How much (US$ {{ (fitting.free.limits[0] / 100).toFixed(2) }} – {{ (fitting.free.limits[1] / 100).toFixed(2) }})</span>
                                <input type="number" step="0.25" v-model="freeAmount" class="border border-zinc-300 px-3 py-2 w-full sm:w-40 text-sm bg-white" />
                            </label>
                        </div>
                        <p class="text-xs text-zinc-600 mt-3">So far: <strong>{{ fitting.free.totals.given }}</strong> given to {{ fitting.free.totals.accounts }} account{{ fitting.free.totals.accounts === 1 ? '' : 's' }} · {{ fitting.free.totals.spent }} spent · {{ fitting.free.totals.unspent }} not used yet. Changing the amount is for accounts that haven't had theirs.</p>
                    </div>
                    <div class="flex flex-wrap items-end gap-x-8 gap-y-3">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" v-model="fittingOn" class="accent-gold w-4 h-4" />
                            <span class="text-sm font-medium">The Fitting Room is open</span>
                        </label>
                        <label class="block">
                            <span class="block text-xs text-zinc-500 mb-1">Price of one fitting (US$ {{ (fitting.limits.price_cents[0] / 100).toFixed(2) }} – {{ (fitting.limits.price_cents[1] / 100).toFixed(2) }})</span>
                            <input type="number" step="0.05" v-model="fittingPrice" class="border border-zinc-300 px-3 py-2 w-full sm:w-40 text-sm" />
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" v-model="fittingVideos" class="accent-gold w-4 h-4" />
                            <span class="text-sm font-medium">Customers can make videos</span>
                        </label>
                    </div>
                    <label class="block max-w-xl">
                        <span class="block text-sm font-medium">Who makes the picture</span>
                        <span class="block text-xs text-zinc-500 mb-1">The customer is never shown this — they see fifty settings and one price. Making it now: <strong>{{ fitting.picture_now === 'seedream' ? 'Seedream 4.5 (fal.ai)' : 'Google' }}</strong>. If the chosen one can't be started, the other makes the picture.</span>
                        <select v-model="fittingPicture" class="border border-zinc-300 px-3 py-2 w-full sm:w-80 text-sm bg-white">
                            <option value="best">Our pick — Seedream 4.5, kept faces closest (about $0.04, up to a minute)</option>
                            <option value="seedream">Seedream 4.5 through fal.ai</option>
                            <option value="google">Google (about $0.08–0.10, about 20 seconds)</option>
                        </select>
                    </label>
                    <div>
                        <p class="text-xs text-zinc-500 mb-2">Price of one {{ 5 }}-second video, by quality. The customer sees the quality's name (in brackets) and its price, never the engine (US$ {{ (fitting.limits.video_price[0] / 100).toFixed(2) }} – {{ (fitting.limits.video_price[1] / 100).toFixed(2) }}). Beside each is what it costs us.</p>
                        <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
                            <label v-for="e in fitting.engines" :key="e.id" class="block border border-zinc-200 p-3">
                                <span class="block text-sm font-medium">{{ e.name }} <span class="text-zinc-500 font-normal">({{ e.tier_name }})</span></span>
                                <span class="block text-xs mb-2" :class="e.ready ? 'text-zinc-500' : 'text-amber-700'">costs us about ${{ e.cost.toFixed(2) }}{{ e.ready ? '' : ' · no key on this server' }}</span>
                                <input type="number" step="0.05" v-model="fittingVideoPrices[e.id]" class="border border-zinc-300 px-3 py-2 w-full text-sm" />
                            </label>
                        </div>
                    </div>
                    <div>
                        <button @click="saveFitting" :disabled="savingFitting" class="bg-zinc-900 text-white px-5 py-2 text-sm disabled:opacity-50">{{ savingFitting ? 'Saving…' : 'Save' }}</button>
                    </div>
                    <p class="text-sm text-zinc-600">This month: <strong>{{ fitting.totals.made_this_month }}</strong> fittings and <strong>{{ fitting.totals.videos_this_month }}</strong> videos · customers paid <strong>{{ fitting.totals.taken_this_month }}</strong> · the AI cost us <strong>{{ fitting.totals.cost_this_month }}</strong>.</p>
                </div>
            </section>

            <!-- Store credit and gift vouchers -->
            <section v-if="credit && creditForm" class="bg-white border border-zinc-200 mb-6">
                <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Store credit and gift vouchers</h2>
                <div class="p-4 space-y-4">
                    <p class="text-sm text-zinc-600 max-w-3xl">
                        Account holders pay money in ahead and spend it at checkout. It is for shopping here only:
                        <strong>it can't be sent to another account or withdrawn</strong> — a balance that can is a mobile-money wallet and needs the Reserve Bank's approval.
                        Paying for someone else is done with a gift voucher. Have a lawyer confirm this before switching it on.
                    </p>
                    <div class="flex flex-wrap gap-x-8 gap-y-3">
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" v-model="creditForm.enabled" class="accent-gold w-4 h-4" />
                            <span class="text-sm font-medium">Store credit is on</span>
                        </label>
                        <label class="flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" v-model="creditForm.vouchers" :disabled="!creditForm.enabled" class="accent-gold w-4 h-4" />
                            <span :class="['text-sm font-medium', !creditForm.enabled && 'text-zinc-400']">Gift vouchers are on sale</span>
                        </label>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                        <label v-for="f in [['max_balance', 'Most an account can hold'], ['min_topup', 'Smallest top-up'], ['max_topup', 'Largest top-up'], ['min_voucher', 'Smallest voucher'], ['max_voucher', 'Largest voucher']]" :key="f[0]" class="flex flex-col gap-1">
                            <span class="text-xs text-zinc-600">{{ f[1] }}</span>
                            <span class="flex items-center border border-zinc-300 bg-white">
                                <span class="pl-3 text-zinc-500 text-sm">$</span>
                                <input type="number" step="1" :min="credit.limits[f[0]][0] / 100" :max="credit.limits[f[0]][1] / 100" v-model.number="creditForm[f[0]]" class="w-full px-2 py-2 text-sm text-zinc-900 focus:outline-none" />
                            </span>
                            <span class="text-[11px] text-zinc-400">${{ credit.limits[f[0]][0] / 100 }} – ${{ (credit.limits[f[0]][1] / 100).toLocaleString() }}</span>
                        </label>
                    </div>
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-200 pt-4">
                        <p class="text-sm text-zinc-600">
                            Owed to customers right now: <strong class="text-zinc-900">{{ dollars(credit.outstanding.credit) }}</strong> in credit across {{ credit.outstanding.holders }} account{{ credit.outstanding.holders === 1 ? '' : 's' }},
                            and <strong class="text-zinc-900">{{ dollars(credit.outstanding.vouchers) }}</strong> in {{ credit.outstanding.voucher_count }} unused voucher{{ credit.outstanding.voucher_count === 1 ? '' : 's' }}.
                            This money has been received but not yet earned — keep it aside.
                        </p>
                        <button @click="saveCredit" :disabled="savingCredit" class="bg-gold text-white px-5 py-2 text-xs font-semibold tracking-[0.25em] uppercase hover:bg-gold-dark disabled:opacity-50">{{ savingCredit ? 'Saving…' : 'Save store credit' }}</button>
                    </div>
                </div>
            </section>

            <!-- Routing -->
            <section class="bg-white border border-zinc-200 mb-6">
                <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Where each way of paying goes</h2>
                <div class="overflow-x-auto"><table class="w-full text-sm">
                    <tbody>
                        <tr v-for="m in methods" :key="m.id" class="border-b border-zinc-100 last:border-0">
                            <td class="px-4 py-3"><span class="font-medium">{{ m.label }}</span><span class="block text-xs text-zinc-500">{{ m.hint }}</span></td>
                            <td class="px-4 py-3 text-right">
                                <select v-model="settings.routes[m.id]" class="border border-zinc-300 px-3 py-2 bg-white min-w-[14rem]">
                                    <option :value="null">Off — not offered</option>
                                    <option v-for="g in choicesFor(m.id)" :key="g.id" :value="g.id">{{ g.label }}</option>
                                </select>
                                <p v-if="!choicesFor(m.id).length" class="text-[11px] text-zinc-400 mt-1">No switched-on gateway takes this.</p>
                            </td>
                        </tr>
                    </tbody>
                </table></div>
                <p class="px-4 py-3 text-xs text-zinc-500 border-t border-zinc-100">Everyone on one gateway? Point every row at it. Split by method (say EcoCash through one, cards through another) by choosing per row. The preview below updates when you save.</p>
            </section>

            <!-- Preview -->
            <section class="bg-white border border-zinc-200 mb-6">
                <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">What customers see at checkout (saved settings)</h2>
                <p v-if="!preview.length" class="px-4 py-6 text-sm text-red-700">Nothing — customers can't pay. Switch a gateway on and route at least one method to it.</p>
                <ul v-else class="divide-y divide-zinc-100">
                    <li v-for="o in preview" :key="o.id" class="px-4 py-3 flex items-start gap-3">
                        <span class="w-4 h-4 mt-0.5 border-2 border-zinc-400 flex-shrink-0"></span>
                        <span><span class="block text-sm font-medium">{{ o.label }}</span><span class="block text-xs text-zinc-500">{{ o.hint }}</span><span v-if="o.needs.includes('phone')" class="block text-[11px] text-zinc-400">asks for a phone number</span></span>
                    </li>
                </ul>
            </section>

            <!-- Recent -->
            <section class="bg-white border border-zinc-200">
                <div class="px-4 py-3 border-b border-zinc-200 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-xs tracking-widest uppercase text-zinc-500">Recent payments</h2>
                    <button @click="reconcile" :disabled="reconciling" class="text-xs px-3 py-1.5 border border-zinc-300 hover:bg-zinc-50 disabled:opacity-50">{{ reconciling ? 'Checking…' : `Check ${pendingCount} pending with the gateways` }}</button>
                </div>
                <div class="overflow-x-auto"><table class="w-full text-sm">
                    <thead class="text-left text-xs text-zinc-500 border-b border-zinc-200"><tr><th class="p-3">Reference</th><th class="p-3">Gateway ref</th><th class="p-3">Gateway</th><th class="p-3">Method</th><th class="p-3">Kind</th><th class="p-3">Amount</th><th class="p-3">Status</th><th class="p-3">When</th></tr></thead>
                    <tbody>
                        <tr v-if="!recent.length"><td colspan="8" class="p-6 text-center text-zinc-500">No payments yet.</td></tr>
                        <tr v-for="s in recent" :key="s.reference" class="border-b border-zinc-100 last:border-0">
                            <td class="p-3 font-mono text-xs"><router-link v-if="s.order_id" :to="`/admin/orders/${s.order_id}`" class="underline underline-offset-2">{{ s.reference }}</router-link><template v-else>{{ s.reference }}</template></td>
                            <td class="p-3 font-mono text-xs select-all">{{ s.provider_reference || '—' }}</td>
                            <td class="p-3 capitalize">{{ s.provider }}</td>
                            <td class="p-3">{{ s.method || '—' }}</td>
                            <td class="p-3">{{ s.kind }}</td>
                            <td class="p-3">{{ s.amount_label }}</td>
                            <td class="p-3"><span :class="['text-[10px] tracking-widest uppercase px-2 py-1', tone(s.status)]">{{ s.status }}</span><span v-if="s.provider_status" class="block text-[11px] text-zinc-400 mt-0.5">{{ s.provider_status }}</span></td>
                            <td class="p-3 whitespace-nowrap text-zinc-500">{{ when(s.created_at) }}</td>
                        </tr>
                    </tbody>
                </table></div>
            </section>
        </template>
    </div>
</template>
