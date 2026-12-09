<script>
import { api } from '../../lib/api.js';
import { checkoutStore } from '../checkout-store.js';
import { track } from '../analytics.js';
import { Loader2 } from 'lucide-vue-next';
import { marksFor } from '../../lib/payment-marks.js';

export default {
    name: 'PaymentReturn',
    components: { Loader2 },
    data() {
        return {
            state: 'pending',          // pending | paid | failed | cancelled | unknown
            kind: 'order',             // order | credit_topup | gift_voucher | …
            providerStatus: null,
            providerLabel: '',
            instruction: null,
            method: null,              // which way of paying, so we can show its mark
            reason: null,              // the gateway's own words when it failed
            attempts: 0,
            interval: null,
            cleared: false,
        };
    },
    computed: {
        /** Where "try again" leads: back to whatever they were paying for. */
        retryPath() {
            return { credit_topup: '/account?tab=credit', gift_voucher: '/gift-voucher' }[this.kind] || '/checkout/payment';
        },
        reference() {
            return this.$route.query.reference || '';
        },
        marks() { return marksFor(this.method); },
    },
    mounted() {
        if (!this.reference) {
            this.state = 'unknown';
            return;
        }
        this.tick();
        this.interval = setInterval(() => {
            if (['paid', 'failed', 'cancelled'].includes(this.state)) {
                clearInterval(this.interval);
                return;
            }
            this.tick();
        }, 3000);
    },
    beforeUnmount() {
        clearInterval(this.interval);
    },
    methods: {
        async tick() {
            this.attempts += 1;
            try {
                const data = await api.get(`/api/store/payments/status/${encodeURIComponent(this.reference)}`);
                const s = data.session;
                if (!s) {
                    this.state = 'unknown';
                    return;
                }
                this.state = s.status;
                this.providerStatus = s.provider_status;
                this.providerLabel = s.provider_label || '';
                this.instruction = s.instruction || null;
                this.method = s.method || null;
                this.reason = s.reason || null;
                this.kind = s.kind || 'order';
                if (s.status === 'paid' && !this.cleared) {
                    this.cleared = true;
                    // A top-up or a voucher bought nothing from the bag — leave the bag alone.
                    if (this.kind === 'credit_topup') { this.$router.replace('/account?tab=credit'); return; }
                    if (this.kind === 'gift_voucher') { this.$router.replace('/gift-voucher?sent=1'); return; }
                    // What the gateway collected (cents). Sent once: the page leaves right after.
                    track('purchase', { transaction_id: s.reference, currency: (s.currency_code || 'usd').toUpperCase(), value: Number(s.amount || 0) / 100 });
                    checkoutStore.clear();
                    window.dispatchEvent(new CustomEvent('blessluxe:cart-updated'));
                    this.$router.replace('/account?tab=transactions');
                }
            } catch {
                // Keep ticking — the network can blip.
            }
        },
    },
};
</script>

<template>
    <div class="min-h-[60vh] flex items-center justify-center px-4 py-12">
        <div class="max-w-md w-full bg-white border border-gold/15 p-8 text-center">
            <template v-if="state === 'paid'">
                <p class="font-script text-3xl text-gold mb-2">Thank you</p>
                <h1 class="font-display text-2xl tracking-widest uppercase mb-2">Payment received</h1>
                <p class="text-sm text-black/65">{{ kind === 'gift_voucher' ? 'Sending your gift…' : 'Redirecting to your account…' }}</p>
            </template>

            <template v-else-if="state === 'failed' || state === 'cancelled'">
                <span v-if="marks.length" class="flex items-center justify-center gap-4 mb-4 opacity-60">
                    <img v-for="m in marks" :key="m.src" :src="m.src" :alt="m.alt" class="h-6 w-auto max-w-[6.5rem] object-contain" />
                </span>
                <h1 class="font-display text-2xl tracking-widest uppercase mb-2">{{ state === 'cancelled' ? 'Payment cancelled' : "Payment didn't go through" }}</h1>
                <p class="text-sm text-black/65 mb-1">
                    {{ reason ? `${providerLabel || 'Your payment provider'} said: ${reason}.` : (state === 'cancelled' ? 'The payment was cancelled before it completed.' : "Your payment provider couldn't complete this transaction.") }}
                </p>
                <p class="text-sm text-black/65 mb-6">Nothing was charged and your bag is as you left it{{ instruction || reason ? ' — check the number and try again' : '' }}.</p>
                <div class="flex flex-col sm:flex-row gap-3 justify-center">
                    <router-link :to="retryPath" class="inline-block bg-gold text-white px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                        Try again
                    </router-link>
                    <router-link to="/cart" class="inline-block border border-black/15 px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:border-black/40 transition-colors">
                        Back to cart
                    </router-link>
                </div>
                <p class="text-[10px] tracking-widest uppercase text-black/40 mt-6">Reference: <span class="font-mono">{{ reference }}</span></p>
            </template>

            <template v-else-if="state === 'unknown'">
                <h1 class="font-display text-2xl tracking-widest uppercase mb-2">No payment found</h1>
                <p class="text-sm text-black/65 mb-4">
                    We can't find a payment with that reference.
                </p>
                <router-link to="/cart" class="inline-block bg-gold text-white px-6 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                    Back to cart
                </router-link>
            </template>

            <template v-else>
                <span v-if="marks.length" class="flex items-center justify-center gap-4 mb-4">
                    <img v-for="m in marks" :key="m.src" :src="m.src" :alt="m.alt" class="h-6 w-auto max-w-[6.5rem] object-contain" />
                </span>
                <Loader2 class="w-6 h-6 text-gold animate-spin mx-auto mb-3" />
                <p class="font-script text-3xl text-gold mb-2">Just a moment</p>
                <h1 class="font-display text-2xl tracking-widest uppercase mb-2">{{ instruction ? 'Approve on your phone' : 'Confirming payment' }}</h1>
                <p class="text-sm text-black/65">{{ instruction || `${providerLabel || 'Your payment provider'} is finalising your transaction.` }}</p>
                <p v-if="attempts >= 40" class="text-xs text-black/55 mt-4">
                    Taking longer than usual? {{ instruction ? "If no prompt arrived, check the number and try again." : "You can wait, or check your orders later — we'll record it the moment it clears." }}
                    <router-link :to="retryPath" class="underline underline-offset-4 text-gold-dark ml-1">Try again</router-link>
                </p>
                <p class="text-[10px] tracking-widest uppercase text-black/40 mt-4">
                    Reference: <span class="font-mono">{{ reference }}</span><span v-if="attempts > 0"> · check {{ attempts }}</span>
                </p>
            </template>
        </div>
    </div>
</template>
