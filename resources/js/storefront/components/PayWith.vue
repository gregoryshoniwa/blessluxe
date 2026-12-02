<script>
import { api } from '../../lib/api.js';
import { toast } from '../../lib/dialog.js';
import { Loader2, ArrowRight, Lock } from 'lucide-vue-next';

/**
 * "How will you pay?" for a payment that isn't an order — a store-credit
 * top-up, a gift voucher. The same gateways staff have routed at
 * /admin/payments, the phone number when the chosen one needs it, what the
 * gateway adds on top, and the Pay button.
 *
 * The parent owns the form; `before()` lets it refuse (return a message or
 * false) and `payload()` supplies its fields. This component adds `option`
 * and `phone`, posts to `endpoint`, and follows wherever the gateway sends
 * the shopper: its page, a pop-up over ours, or the waiting page for a phone
 * prompt.
 */
export default {
    name: 'PayWith',
    components: { Loader2, ArrowRight, Lock },
    props: {
        endpoint: { type: String, required: true },
        amountCents: { type: Number, default: 0 },
        payload: { type: Function, required: true },
        before: { type: Function, default: null },
        label: { type: String, default: 'Pay' },
    },
    emits: ['errors'],
    data() {
        return { options: [], option: null, phone: '', phoneError: '', loading: true, submitting: false };
    },
    computed: {
        chosen() { return this.options.find((o) => o.id === this.option) || null; },
        needsPhone() { return !!this.chosen?.needs?.includes('phone'); },
        /** What the gateway adds for paying this way — mirrors Payments::quote(). */
        feeCents() {
            const r = this.chosen?.surcharge;
            if (!r?.percent || this.amountCents <= 0) return 0;
            const charge = Math.round(this.amountCents * r.percent / 100);

            return charge + (r.tax_percent > 0 ? Math.round(charge * r.tax_percent / 100) : 0);
        },
        totalCents() { return this.amountCents + this.feeCents; },
    },
    async mounted() {
        try {
            this.options = (await api.get('/api/store/payments/options')).options || [];
            this.option = this.options[0]?.id || null;
        } catch { this.options = []; }
        finally { this.loading = false; }
    },
    methods: {
        money(c) { return '$' + (c / 100).toFixed(2); },
        async openPopup(data) {
            try {
                if (!window.BlessedPay) {
                    await new Promise((resolve, reject) => {
                        const s = document.createElement('script');
                        s.src = data.popup.script; s.onload = resolve; s.onerror = reject;
                        document.head.appendChild(s);
                    });
                }
                window.BlessedPay.open({
                    url: data.redirect_url, redirect: false,
                    onSuccess: () => { window.location.href = data.popup.done_url; },
                    onCancel: () => toast('Payment cancelled. Nothing was taken.'),
                    onClose: () => toast("The payment window was closed before paying."),
                    onError: (e) => { if (e?.code === 'load_timeout') window.location.href = data.redirect_url; },
                });

                return true;
            } catch { return false; }
        },
        async pay() {
            if (this.submitting || !this.chosen) return;
            this.phoneError = '';
            const refused = this.before ? this.before() : null;
            if (refused === false) return;
            if (typeof refused === 'string') { toast(refused, { tone: 'error' }); return; }
            if (this.needsPhone && this.phone.replace(/\D/g, '').length < 9) {
                this.phoneError = 'Enter the phone number that will pay, e.g. 077 123 4567.';
                return;
            }
            this.submitting = true;
            this.$emit('errors', {});
            try {
                const data = await api.post(this.endpoint, { ...this.payload(), option: this.option, phone: this.needsPhone ? this.phone : undefined });
                if (data.redirect_url && data.popup && await this.openPopup(data)) return;
                if (data.redirect_url) { window.location.href = data.redirect_url; return; }
                if (data.return_path) { this.$router.push(data.return_path); return; }
                toast('Could not start the payment.', { tone: 'error' });
            } catch (e) {
                const errors = e.payload?.errors || {};
                this.phoneError = errors.phone?.[0] || '';
                this.$emit('errors', errors);
                if (!this.phoneError && !Object.keys(errors).length) toast(e.payload?.error || 'Payment could not be started.', { tone: 'error' });
            } finally { this.submitting = false; }
        },
    },
};
</script>

<template>
    <div>
        <div v-if="loading" class="h-24 bg-cream-dark/40 animate-pulse"></div>

        <p v-else-if="!options.length" class="border border-black/10 px-4 py-3 text-sm text-black/60">
            Payments aren't available right now. Please try again shortly.
        </p>

        <template v-else>
            <fieldset class="space-y-2">
                <legend class="text-[10px] tracking-[0.3em] uppercase text-black/55 mb-2">Pay with</legend>
                <label v-for="o in options" :key="o.id"
                    :class="['flex items-start gap-3 border px-4 py-3 cursor-pointer transition-colors', option === o.id ? 'border-gold bg-cream-dark/40' : 'border-black/15 hover:border-black/25']">
                    <input type="radio" v-model="option" :value="o.id" class="mt-1 accent-gold" />
                    <span class="min-w-0">
                        <span class="block font-medium text-sm">{{ o.label }}</span>
                        <span class="block text-xs text-black/55 mt-0.5">{{ o.hint }}</span>
                    </span>
                </label>
            </fieldset>

            <div v-if="needsPhone" class="mt-3">
                <label for="paywith-phone" class="block text-xs text-black/60 mb-1">Phone number that will pay</label>
                <input id="paywith-phone" v-model="phone" type="tel" autocomplete="tel" placeholder="077 123 4567"
                    :class="['w-full border px-4 py-3 focus:outline-none focus:border-gold', phoneError ? 'border-red-500' : 'border-black/15']" />
                <p v-if="phoneError" class="text-xs text-red-600 mt-1">{{ phoneError }}</p>
            </div>

            <p v-if="feeCents > 0" class="text-xs text-black/55 mt-3">
                {{ chosen.label }} adds {{ money(feeCents) }} to take this payment — you'll be charged {{ money(totalCents) }}. It's added by them, not by us.
            </p>

            <button type="button" @click="pay" :disabled="submitting || amountCents <= 0"
                :class="['flex items-center justify-center gap-2 w-full bg-gold text-white py-4 mt-4 text-xs font-semibold tracking-[0.3em] uppercase transition-colors', submitting ? 'cursor-wait' : 'hover:bg-gold-dark disabled:opacity-50']">
                <Loader2 v-if="submitting" class="w-4 h-4 animate-spin" />
                {{ submitting ? 'Starting…' : `${label}${amountCents > 0 ? ' ' + money(totalCents) : ''}` }}
                <ArrowRight v-if="!submitting" class="w-4 h-4" />
            </button>
            <p class="flex items-center justify-center gap-2 text-xs text-black/55 mt-3"><Lock class="w-3 h-3" /> Paid through our payment partner. We never see your card or PIN.</p>
        </template>
    </div>
</template>
