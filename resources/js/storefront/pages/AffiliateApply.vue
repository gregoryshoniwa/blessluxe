<script>
import { api } from '../../lib/api.js';
import { ArrowRight, CheckCircle2, User, LoaderCircle, Check, X, Coins, Link2, PackageCheck } from 'lucide-vue-next';
import SocialSignIn from '../components/SocialSignIn.vue';

export default {
    name: 'AffiliateApply',
    components: { ArrowRight, CheckCircle2, User, LoaderCircle, Check, X, Coins, Link2, PackageCheck, SocialSignIn },
    data() {
        return {
            // Name and email come from the account — asking a signed-in person to
            // retype what we already hold is friction, and lets the two disagree.
            // The only thing we can't know: what they want to be called.
            form: { code: '', phone: '' },
            // Live availability, the way a username field behaves.
            codeState: 'idle', // idle | checking | available | taken
            codeReason: '',
            codeSuggestions: [],
            codeTimer: null,
            eligibility: null,
            loading: true,
            submitting: false,
            error: '',
            success: null,
        };
    },
    computed: {
        signedIn() { return !!this.eligibility?.signed_in; },
        customer() { return this.eligibility?.customer || null; },
        // Asked only when the account has no number — and then kept on it.
        needsPhone() { return this.signedIn && !!this.eligibility?.needs_phone; },
        phoneOk() { return !this.needsPhone || this.form.phone.replace(/\D/g, '').length >= 9; },
        alreadyApplied() { return !!this.eligibility?.already_applied; },
        canApply() { return !!this.eligibility?.eligible; },
        // Both must hold: eligible to apply at all, and the code is theirs to take.
        canSubmit() { return this.canApply && this.phoneOk && this.codeState === 'available' && !this.submitting; },
    },
    async mounted() { await this.loadEligibility(); },
    beforeUnmount() { clearTimeout(this.codeTimer); },
    methods: {
        /** Normalise as they type so what they see is what gets reserved. */
        onCodeInput(e) {
            this.form.code = (e.target.value || '').toUpperCase().replace(/[^A-Z0-9_-]/g, '');
            this.codeSuggestions = [];

            clearTimeout(this.codeTimer);

            if (!this.form.code) {
                this.codeState = 'idle';
                this.codeReason = '';
                return;
            }

            this.codeState = 'checking';
            // Debounced so a normal typing speed doesn't fire a request per keystroke.
            this.codeTimer = setTimeout(this.checkCode, 350);
        },
        async checkCode() {
            const asked = this.form.code;
            try {
                const d = await api.get(`/api/store/affiliate/code-available?code=${encodeURIComponent(asked)}`);
                // A slower earlier request must not overwrite a newer answer.
                if (asked !== this.form.code) return;

                this.codeState = d.available ? 'available' : 'taken';
                this.codeReason = d.reason || '';
                this.codeSuggestions = d.suggestions || [];
            } catch {
                if (asked !== this.form.code) return;
                this.codeState = 'idle';
                this.codeReason = '';
            }
        },
        useSuggestion(s) {
            this.form.code = s;
            this.codeSuggestions = [];
            this.codeState = 'checking';
            this.checkCode();
        },
        async loadEligibility() {
            this.loading = true;
            try {
                this.eligibility = await api.get('/api/store/affiliate/eligibility');
            } catch {
                this.eligibility = { signed_in: false, eligible: false, reason: 'sign_in_required' };
            } finally { this.loading = false; }
        },
        async submit() {
            this.submitting = true;
            this.error = '';
            this.success = null;
            try {
                const d = await api.post('/api/store/affiliate/apply', { code: this.form.code, phone: this.needsPhone ? this.form.phone : null });
                this.success = d.affiliate;
            } catch (e) {
                this.error = e.payload?.error
                    || (e.payload?.errors && Object.values(e.payload.errors)[0]?.[0])
                    || 'Could not submit your application.';

                // Someone may have taken the code between the live check and
                // submitting — the server is the authority, so reflect that.
                if (e.payload?.reason === 'code_unavailable') {
                    this.codeState = 'taken';
                    this.codeSuggestions = e.payload.suggestions || [];
                } else if (e.status === 401 || e.status === 422) {
                    await this.loadEligibility();
                }
            } finally { this.submitting = false; }
        },
    },
};
</script>

<template>
    <div class="max-w-[700px] mx-auto px-[5%] py-12 min-h-[60vh]">
        <header class="text-center mb-10">
            <p class="font-script text-3xl text-gold">Affiliate</p>
            <h1 class="font-display text-3xl md:text-4xl tracking-widest uppercase">Apply</h1>
        </header>

        <!-- What it is, in three lines, before anything is asked. -->
        <ul v-if="!success" class="grid sm:grid-cols-3 gap-3 mb-8">
            <li class="bg-white border border-gold/15 p-4 flex sm:flex-col gap-3 items-start">
                <Coins class="w-5 h-5 text-gold shrink-0" />
                <p class="text-sm"><strong class="font-semibold">A share of the profit</strong> on every sale made through your link.</p>
            </li>
            <li class="bg-white border border-gold/15 p-4 flex sm:flex-col gap-3 items-start">
                <Link2 class="w-5 h-5 text-gold shrink-0" />
                <p class="text-sm"><strong class="font-semibold">Your own shop link</strong> to share, and a dashboard of what it sold.</p>
            </li>
            <li class="bg-white border border-gold/15 p-4 flex sm:flex-col gap-3 items-start">
                <PackageCheck class="w-5 h-5 text-gold shrink-0" />
                <p class="text-sm"><strong class="font-semibold">No stock to buy or hold.</strong> BLESSLUXE takes the payment and delivers.</p>
            </li>
        </ul>

        <div v-if="success" class="text-center bg-emerald-50 border border-emerald-200 p-8">
            <CheckCircle2 class="w-12 h-12 mx-auto text-emerald-600 mb-4" />
            <h2 class="font-display text-2xl mb-3">Application received</h2>
            <p class="text-sm text-black/65 mb-4">
                Thank you{{ customer?.first_name ? ', ' + customer.first_name : '' }}. We'll review your application within two working days
                and email you at <strong>{{ success.email }}</strong>.
            </p>
            <!-- No code is promised before a decision is made. -->
            <p class="text-sm text-black/65">
                We've held <span class="font-mono font-semibold text-gold-dark">{{ success.code }}</span> for you.
                It goes live the moment you're approved.
            </p>
            <router-link to="/shop" class="inline-block mt-6 bg-gold text-white px-8 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                Continue shopping
            </router-link>
        </div>

        <div v-else-if="loading" class="animate-pulse space-y-3">
            <div class="h-24 bg-cream-dark/60" />
            <div class="h-40 bg-cream-dark/40" />
        </div>

        <!-- An affiliate account IS a customer account — one tap opens it and comes straight back. -->
        <div v-else-if="!signedIn" class="bg-white border border-gold/15 p-6 sm:p-8">
            <User class="w-10 h-10 mx-auto text-gold mb-4" />
            <h2 class="font-display text-xl tracking-widest uppercase mb-2 text-center">Start in one tap</h2>
            <p class="text-sm text-black/65 mb-6 max-w-sm mx-auto text-center">
                Your affiliate account is your BLESSLUXE account — it's how you reach your dashboard and how we pay you.
                You'll come straight back here to choose your shop link.
            </p>
            <div class="max-w-sm mx-auto">
                <SocialSignIn next="/affiliate/apply" />
                <p class="text-center text-xs text-black/55 mt-4">
                    Or with your email:
                    <router-link to="/account/login?next=/affiliate/apply" class="text-gold-dark underline">sign in</router-link>
                    ·
                    <router-link to="/account/signup?next=/affiliate/apply" class="text-gold-dark underline">create an account</router-link>
                </p>
            </div>
        </div>

        <!-- Already in the programme: send them where they need to go. -->
        <div v-else-if="alreadyApplied" class="bg-white border border-gold/15 p-8 text-center">
            <CheckCircle2 class="w-10 h-10 mx-auto text-emerald-600 mb-4" />
            <h2 class="font-display text-xl tracking-widest uppercase mb-2">
                {{ eligibility.existing.status === 'pending' ? 'Application received' : "You're already an affiliate" }}
            </h2>
            <p v-if="eligibility.existing.code" class="text-sm text-black/65 mb-2">
                Your code is <span class="font-mono font-semibold text-gold-dark">{{ eligibility.existing.code }}</span>.
            </p>
            <p v-if="eligibility.existing.status === 'pending'" class="text-sm text-black/55">
                We review every application by hand — within two working days.
                Your share code arrives with the approval email.
            </p>
            <router-link
                v-else
                :to="`/affiliate/${eligibility.existing.code}/dashboard`"
                class="inline-block mt-6 bg-gold text-white px-8 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors"
            >
                Open your dashboard
            </router-link>
        </div>

        <form v-else @submit.prevent="submit" class="bg-white border border-gold/15 p-8 space-y-4">
            <p class="text-xs text-black/65">
                We review every application by hand — within two working days. Your share of the profit is confirmed when you're approved.
            </p>

            <!-- We already know who they are; show it rather than ask again. -->
            <div class="bg-cream-dark/40 border border-gold/15 p-4">
                <p class="text-[10px] tracking-widest uppercase text-black/55 mb-1">Applying as</p>
                <p class="text-sm">{{ [customer.first_name, customer.last_name].filter(Boolean).join(' ') || customer.email }}</p>
                <p class="text-xs text-black/55">{{ customer.email }}</p>
            </div>

            <!-- A number to reach them on, only when the account has none. Where to
                 pay is asked after approval, under Getting paid — not here. -->
            <div v-if="needsPhone">
                <label for="aff-phone" class="block text-[10px] tracking-widest uppercase text-black/55 mb-2">Your phone number</label>
                <input
                    id="aff-phone"
                    v-model="form.phone"
                    type="tel"
                    inputmode="tel"
                    autocomplete="tel"
                    placeholder="077 123 4567"
                    class="w-full border border-black/15 px-4 py-3"
                />
                <p class="text-[10px] tracking-widest uppercase text-black/45 mt-2">So we can reach you about your application · kept on your account</p>
            </div>

            <!-- Choose your own code, checked live. It's reserved the moment you
                 apply, so an "available" tick is a promise we keep. -->
            <div>
                <label class="block text-[10px] tracking-widest uppercase text-black/55 mb-2">Choose your code</label>
                <!-- On a phone the address sits above the box — inside it, it left no room to type. -->
                <p class="sm:hidden text-xs text-black/40 font-mono mb-1 break-all">blessluxe.com/affiliate/shop/{{ form.code || 'YOURNAME' }}</p>
                <div class="relative">
                    <span class="hidden sm:block absolute left-4 top-1/2 -translate-y-1/2 text-sm text-black/35 font-mono pointer-events-none">
                        blessluxe.com/affiliate/shop/
                    </span>
                    <input
                        :value="form.code"
                        @input="onCodeInput"
                        type="text"
                        required
                        :maxlength="20"
                        placeholder="YOURNAME"
                        autocapitalize="characters"
                        autocomplete="off"
                        spellcheck="false"
                        class="w-full border px-4 py-3 font-mono uppercase tracking-wider transition-colors pl-4 sm:pl-[16.5rem] pr-12"
                        :class="{
                            'border-black/15': codeState === 'idle' || codeState === 'checking',
                            'border-emerald-500': codeState === 'available',
                            'border-red-400': codeState === 'taken',
                        }"
                    />
                    <span class="absolute right-4 top-1/2 -translate-y-1/2">
                        <LoaderCircle v-if="codeState === 'checking'" class="w-4 h-4 animate-spin text-black/30" />
                        <Check v-else-if="codeState === 'available'" class="w-4 h-4 text-emerald-600" />
                        <X v-else-if="codeState === 'taken'" class="w-4 h-4 text-red-500" />
                    </span>
                </div>

                <p v-if="codeState === 'available'" class="text-[10px] tracking-widest uppercase text-emerald-700 mt-2">
                    {{ form.code }} is yours
                </p>
                <p v-else-if="codeState === 'taken'" class="text-xs text-red-600 mt-2">{{ codeReason }}</p>
                <p v-else class="text-[10px] tracking-widest uppercase text-black/45 mt-2">
                    Letters, numbers, dashes and underscores · 3–20 characters
                </p>

                <div v-if="codeSuggestions.length" class="flex flex-wrap gap-2 mt-2">
                    <button
                        v-for="s in codeSuggestions"
                        :key="s"
                        type="button"
                        @click="useSuggestion(s)"
                        class="font-mono text-xs border border-gold/40 text-gold-dark px-3 py-1 hover:bg-gold/10 transition-colors"
                    >
                        {{ s }}
                    </button>
                </div>
            </div>

            <p v-if="error" class="text-sm text-red-600">{{ error }}</p>

            <!-- Applying is agreeing — said in a line, not one more box to tick. -->
            <p class="text-xs text-black/60">
                By applying you agree to the
                <router-link to="/affiliate/guidelines" target="_blank" class="text-gold-dark underline">affiliate guide</router-link>
                — a one-page read on how to promote your link honestly.
            </p>

            <button
                type="submit"
                :disabled="!canSubmit"
                class="w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-40 inline-flex items-center justify-center gap-2"
            >
                <LoaderCircle v-if="submitting" class="w-4 h-4 animate-spin" />
                {{ submitting ? 'Submitting' : (!phoneOk ? 'Add your phone number' : (codeState !== 'available' ? 'Choose an available code' : 'Submit application')) }}
                <ArrowRight v-if="!submitting && canSubmit" class="w-4 h-4" />
            </button>
        </form>
    </div>
</template>
