<script>
import { api } from '../../lib/api.js';
import PayWith from '../components/PayWith.vue';
import { Gift, Check, Mail } from 'lucide-vue-next';

/**
 * /gift-voucher — pay for someone else's shopping.
 *
 * Anyone can buy one, with or without an account. It is paid for through a
 * payment gateway and emailed to the person it's for, who adds the code to
 * their own account as store credit.
 */
export default {
    name: 'GiftVoucher',
    components: { PayWith, Gift, Check, Mail },
    data() {
        return {
            loading: true, credit: null,
            amount: null, custom: '',
            form: { recipient_name: '', recipient_email: '', message: '', buyer_name: '', email: '' },
            errors: {},
        };
    },
    computed: {
        sent() { return this.$route.query.sent === '1'; },
        presets() {
            if (!this.credit) return [];

            return [1000, 2500, 5000, 10000, 20000].filter((c) => c >= this.credit.min_voucher && c <= this.credit.max_voucher);
        },
        amountCents() {
            if (this.custom !== '') { const n = Math.round(parseFloat(this.custom) * 100); return Number.isFinite(n) ? n : 0; }

            return this.amount || 0;
        },
    },
    async mounted() {
        const [opts, me] = await Promise.all([
            api.get('/api/store/credit/options').catch(() => null),
            api.get('/api/account/me').catch(() => ({ customer: null })),
        ]);
        this.credit = opts?.credit || null;
        this.amount = this.presets[1] || this.presets[0] || null;
        if (me.customer) {
            this.form.buyer_name = [me.customer.first_name, me.customer.last_name].filter(Boolean).join(' ');
            this.form.email = me.customer.email || '';
        }
        this.loading = false;
    },
    methods: {
        money(c) { return '$' + (c / 100).toFixed(2); },
        whole(c) { return '$' + Math.round(c / 100); },
        pick(c) { this.amount = c; this.custom = ''; this.errors = { ...this.errors, amount: null }; },
        isEmail(v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v.trim()); },
        /** Said beside each field before the gateway is asked; the server checks again. */
        check() {
            const f = this.form, k = this.credit, c = this.amountCents, e = {};
            if (!c) e.amount = ['Choose an amount.'];
            else if (c < k.min_voucher) e.amount = [`The smallest voucher is ${this.money(k.min_voucher)}.`];
            else if (c > k.max_voucher) e.amount = [`The largest voucher is ${this.money(k.max_voucher)}.`];
            if (!f.recipient_name.trim()) e.recipient_name = ['Who is it for?'];
            if (!this.isEmail(f.recipient_email)) e.recipient_email = ['Enter the email address to send it to.'];
            if (!f.buyer_name.trim()) e.buyer_name = ['Add your name so they know who it\'s from.'];
            if (!this.isEmail(f.email)) e.email = ['Enter your email for the receipt.'];
            this.errors = e;
            if (Object.keys(e).length) this.$nextTick(() => document.querySelector('[data-invalid]')?.scrollIntoView({ behavior: 'smooth', block: 'center' }));

            return !Object.keys(e).length;
        },
        payload() { return { ...this.form, amount: this.amountCents }; },
    },
};
</script>

<template>
    <div class="max-w-[1600px] mx-auto px-[5%] py-10">
        <div class="max-w-2xl mx-auto">
            <div v-if="loading" class="space-y-3"><div class="h-10 w-2/3 bg-cream-dark/50 animate-pulse"></div><div class="h-64 bg-cream-dark/40 animate-pulse"></div></div>

            <!-- Back from paying -->
            <section v-else-if="sent" class="text-center py-10">
                <span class="inline-flex items-center justify-center w-14 h-14 rounded-full bg-emerald-500 text-white"><Check class="w-7 h-7" /></span>
                <h1 class="font-display text-3xl mt-5">Your gift is on its way</h1>
                <p class="text-black/60 mt-3">We've emailed the voucher to the person you chose, and a copy of the code to you.</p>
                <div class="flex flex-wrap justify-center gap-3 mt-8">
                    <router-link to="/gift-voucher" class="border border-black/15 px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:border-black/40">Send another</router-link>
                    <router-link to="/" class="bg-gold text-white px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark">Back to the shop</router-link>
                </div>
            </section>

            <section v-else-if="!credit?.vouchers" class="text-center py-16">
                <Gift class="w-8 h-8 text-gold mx-auto" />
                <h1 class="font-display text-3xl mt-4">Gift vouchers</h1>
                <p class="text-black/60 mt-3">Gift vouchers aren't available right now. Please check back soon.</p>
            </section>

            <template v-else>
                <header class="mb-8">
                    <p class="font-script text-2xl text-gold">Treat someone</p>
                    <h1 class="font-display text-3xl sm:text-4xl">Send a gift voucher</h1>
                    <p class="text-black/60 mt-3">Choose an amount and we'll email them a code to spend on anything at BLESSLUXE. It doesn't expire.</p>
                </header>

                <form @submit.prevent class="space-y-8" novalidate>
                    <fieldset :data-invalid="errors.amount ? '' : null">
                        <legend class="text-[10px] tracking-[0.3em] uppercase text-black/55 mb-3">Amount</legend>
                        <div class="flex flex-wrap gap-2">
                            <button v-for="c in presets" :key="c" type="button" @click="pick(c)" :aria-pressed="amount === c && custom === ''"
                                :class="['min-h-11 px-5 border text-sm transition-colors', amount === c && custom === '' ? 'border-gold bg-gold text-white' : 'border-black/15 hover:border-gold hover:text-gold']">{{ whole(c) }}</button>
                            <label class="flex items-center border border-black/15 focus-within:border-gold w-full sm:w-40">
                                <span class="pl-3 text-black/50">$</span>
                                <input v-model="custom" @input="errors.amount = null" type="number" inputmode="decimal" min="0" step="1" placeholder="Other" aria-label="Another amount in dollars" class="w-full px-2 py-2.5 focus:outline-none bg-transparent" />
                            </label>
                        </div>
                        <p v-if="errors.amount" class="text-sm text-red-600 mt-2">{{ errors.amount[0] }}</p>
                    </fieldset>

                    <fieldset class="space-y-3">
                        <legend class="text-[10px] tracking-[0.3em] uppercase text-black/55 mb-3">Who is it for?</legend>
                        <div :data-invalid="errors.recipient_name ? '' : null">
                            <label for="gv-rname" class="block text-xs text-black/60 mb-1">Their name</label>
                            <input id="gv-rname" v-model="form.recipient_name" maxlength="120" autocomplete="off" :class="['w-full border px-4 py-3 focus:outline-none focus:border-gold', errors.recipient_name ? 'border-red-500' : 'border-black/15']" />
                            <p v-if="errors.recipient_name" class="text-sm text-red-600 mt-1">{{ errors.recipient_name[0] }}</p>
                        </div>
                        <div :data-invalid="errors.recipient_email ? '' : null">
                            <label for="gv-remail" class="block text-xs text-black/60 mb-1">Their email</label>
                            <input id="gv-remail" v-model="form.recipient_email" type="email" maxlength="190" autocomplete="off" :class="['w-full border px-4 py-3 focus:outline-none focus:border-gold', errors.recipient_email ? 'border-red-500' : 'border-black/15']" />
                            <p v-if="errors.recipient_email" class="text-sm text-red-600 mt-1">{{ errors.recipient_email[0] }}</p>
                            <p v-else class="text-xs text-black/50 mt-1 flex items-center gap-1.5"><Mail class="w-3 h-3" /> The code is sent here as soon as you've paid. Check the spelling.</p>
                        </div>
                        <div>
                            <label for="gv-msg" class="block text-xs text-black/60 mb-1">A message <span class="text-black/40">(optional)</span></label>
                            <textarea id="gv-msg" v-model="form.message" maxlength="300" rows="3" class="w-full border border-black/15 px-4 py-3 focus:outline-none focus:border-gold"></textarea>
                            <p class="text-xs text-black/40 text-right">{{ form.message.length }}/300</p>
                        </div>
                    </fieldset>

                    <fieldset class="space-y-3">
                        <legend class="text-[10px] tracking-[0.3em] uppercase text-black/55 mb-3">From</legend>
                        <div :data-invalid="errors.buyer_name ? '' : null">
                            <label for="gv-bname" class="block text-xs text-black/60 mb-1">Your name</label>
                            <input id="gv-bname" v-model="form.buyer_name" maxlength="120" autocomplete="name" :class="['w-full border px-4 py-3 focus:outline-none focus:border-gold', errors.buyer_name ? 'border-red-500' : 'border-black/15']" />
                            <p v-if="errors.buyer_name" class="text-sm text-red-600 mt-1">{{ errors.buyer_name[0] }}</p>
                        </div>
                        <div :data-invalid="errors.email ? '' : null">
                            <label for="gv-bemail" class="block text-xs text-black/60 mb-1">Your email <span class="text-black/40">(for your receipt and a copy of the code)</span></label>
                            <input id="gv-bemail" v-model="form.email" type="email" maxlength="190" autocomplete="email" :class="['w-full border px-4 py-3 focus:outline-none focus:border-gold', errors.email ? 'border-red-500' : 'border-black/15']" />
                            <p v-if="errors.email" class="text-sm text-red-600 mt-1">{{ errors.email[0] }}</p>
                        </div>
                    </fieldset>

                    <PayWith endpoint="/api/store/vouchers" :amount-cents="amountCents" :payload="payload" :before="check" label="Pay" @errors="errors = $event" />

                    <p class="text-xs text-black/50">
                        A voucher is for shopping at BLESSLUXE only. It can't be exchanged for cash, and once it has been added to an account it stays with that account.
                    </p>
                </form>
            </template>
        </div>
    </div>
</template>
