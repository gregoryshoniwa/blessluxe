<script>
import { api } from '../../../lib/api.js';
import { Landmark, Smartphone, MapPin, IdCard, ShieldCheck, FileText, Trash2, Upload, LoaderCircle, Lock } from 'lucide-vue-next';

/**
 * Getting paid: where the affiliate's money goes (a bank account or an EcoCash number),
 * an address the team can visit to confirm them, and a copy of their national ID.
 *
 * The ID copy is sent once and never shown back — this page only says it was received.
 * Changing verified details sends them to be checked again, and the page says so first.
 */
export default {
    name: 'PayoutDetails',
    components: { Landmark, Smartphone, MapPin, IdCard, ShieldCheck, FileText, Trash2, Upload, LoaderCircle, Lock },
    emits: ['changed'],
    data() {
        return {
            kyc: null, loading: true, loadError: '',
            form: { method: '', payout: { bank_name: '', account_name: '', account_number: '', branch: '', number: '' }, address: { line1: '', suburb: '', city: '', phone: '', notes: '' } },
            errors: {}, saving: false, saved: false,
            label: 'Front', uploading: false, uploadError: '',
        };
    },
    computed: {
        state() {
            return {
                none: { tone: 'border-gold/30 bg-cream-dark/30', title: 'Tell us where to pay you', text: (this.kyc.missing.length ? `Still needed: ${this.kyc.missing.join(', ')}. ` : '') + 'We can only pay you once these are checked.' },
                submitted: { tone: 'border-gold/40 bg-gold/10', title: 'Received — we are checking it', text: 'Our team checks new details within two working days. Payouts start once they are verified — you don\'t need to do anything else.' },
                verified: { tone: 'border-emerald-300 bg-emerald-50', title: 'Verified', text: 'Your payouts are sent to the details below.' },
                rejected: { tone: 'border-red-300 bg-red-50', title: 'Something needs fixing', text: (this.kyc.review_note || 'Please check your details and send them again.') + ' We can only pay you once this is fixed.' },
            }[this.kyc.status];
        },
        full() { return this.kyc.documents.length >= this.kyc.limits.max_docs; },
    },
    async mounted() {
        try {
            this.take((await api.get('/api/account/affiliate/kyc')).kyc);
        } catch (e) {
            this.loadError = e.payload?.error || 'Could not load your payout details.';
        } finally { this.loading = false; }
    },
    methods: {
        take(kyc) {
            this.kyc = kyc;
            this.form.method = kyc.method || this.form.method || '';
            if (kyc.payout) {
                this.form.payout = { ...this.form.payout, ...kyc.payout, number: kyc.payout.number ? '+' + kyc.payout.number : this.form.payout.number };
            }
            if (kyc.address) {
                this.form.address = { ...this.form.address, ...kyc.address, phone: kyc.address.phone ? '+' + kyc.address.phone : '' };
            }
            this.$emit('changed', kyc);
        },
        async save() {
            this.saving = true; this.errors = {}; this.saved = false;
            try {
                const d = await api.put('/api/account/affiliate/kyc', this.form);
                this.take(d.kyc);
                this.saved = true;
                setTimeout(() => { this.saved = false; }, 2500);
            } catch (e) {
                const errs = e.payload?.errors || {};
                this.errors = Object.fromEntries(Object.entries(errs).map(([k, v]) => [k, v[0]]));
                if (!Object.keys(this.errors).length) this.errors = { form: e.payload?.error || 'Could not save that. Please try again.' };
            } finally { this.saving = false; }
        },
        async upload(ev) {
            const file = ev.target.files?.[0];
            ev.target.value = '';
            if (!file) return;
            this.uploadError = '';
            if (file.size > this.kyc.limits.max_mb * 1048576) { this.uploadError = `That file is too large — keep it under ${this.kyc.limits.max_mb} MB.`; return; }
            this.uploading = true;
            try {
                const body = new FormData();
                body.append('file', file);
                body.append('label', this.label);
                const d = await api.post('/api/account/affiliate/kyc/documents', body);
                this.take(d.kyc);
                this.label = this.label === 'Front' ? 'Back' : 'Front';
            } catch (e) {
                this.uploadError = e.payload?.error || 'The upload didn\'t go through. Please try again.';
            } finally { this.uploading = false; }
        },
        async remove(d) {
            this.uploadError = '';
            try {
                this.take((await api.del(`/api/account/affiliate/kyc/documents/${d.id}`)).kyc);
            } catch (e) {
                this.uploadError = e.payload?.error || 'Could not remove that file.';
            }
        },
        fmtDate(iso) { return iso ? new Date(iso).toLocaleDateString() : ''; },
    },
};
</script>

<template>
    <div>
        <p v-if="loading" class="text-sm text-black/45">Loading…</p>
        <p v-else-if="loadError" class="text-sm text-red-700">{{ loadError }}</p>

        <div v-else class="max-w-3xl">
            <!-- Where it stands -->
            <div :class="['border px-5 py-4 mb-6 flex items-start gap-3', state.tone]" role="status">
                <ShieldCheck class="w-5 h-5 mt-0.5 shrink-0 text-gold-dark" />
                <div>
                    <p class="font-display tracking-widest uppercase text-sm">{{ state.title }}</p>
                    <p v-if="state.text" class="text-sm text-black/65 mt-1">{{ state.text }}</p>
                </div>
            </div>

            <form @submit.prevent="save" novalidate>
                <!-- 1 · How to be paid -->
                <section class="bg-white border border-gold/15 p-5 mb-6">
                    <h2 class="font-display text-sm tracking-widest uppercase mb-1">1 · How you want to be paid</h2>
                    <p class="text-sm text-black/55 mb-4">Your earnings are sent here. The account or number must be in your own name.</p>

                    <div class="grid grid-cols-2 gap-3 mb-5" role="radiogroup" aria-label="How to be paid">
                        <button type="button" role="radio" :aria-checked="form.method === 'bank'" @click="form.method = 'bank'"
                            :class="['border px-4 py-3 min-h-11 flex items-center gap-2 text-sm text-left transition-colors', form.method === 'bank' ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/15 hover:border-gold/60']">
                            <Landmark class="w-4 h-4 shrink-0" /> Bank account
                        </button>
                        <button type="button" role="radio" :aria-checked="form.method === 'ecocash'" @click="form.method = 'ecocash'"
                            :class="['border px-4 py-3 min-h-11 flex items-center gap-2 text-sm text-left transition-colors', form.method === 'ecocash' ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/15 hover:border-gold/60']">
                            <Smartphone class="w-4 h-4 shrink-0" /> EcoCash
                        </button>
                    </div>
                    <p v-if="errors.method" class="text-sm text-red-700 -mt-2 mb-3">{{ errors.method }}</p>

                    <div v-if="form.method === 'bank'" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Bank</span>
                            <input v-model="form.payout.bank_name" maxlength="80" autocomplete="off" placeholder="e.g. CBZ, Stanbic, TN CyberTech" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                            <span v-if="errors.bank_name" class="block text-sm text-red-700 mt-1">{{ errors.bank_name }}</span>
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Branch <span class="normal-case tracking-normal text-black/40">(optional)</span></span>
                            <input v-model="form.payout.branch" maxlength="80" autocomplete="off" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Name on the account</span>
                            <input v-model="form.payout.account_name" maxlength="120" autocomplete="name" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                            <span v-if="errors.account_name" class="block text-sm text-red-700 mt-1">{{ errors.account_name }}</span>
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Account number</span>
                            <input v-model="form.payout.account_number" maxlength="40" inputmode="numeric" autocomplete="off" class="w-full border border-black/15 px-3 py-2.5 font-mono focus:border-gold outline-none" />
                            <span v-if="errors.account_number" class="block text-sm text-red-700 mt-1">{{ errors.account_number }}</span>
                        </label>
                    </div>

                    <div v-else-if="form.method === 'ecocash'" class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">EcoCash number</span>
                            <input v-model="form.payout.number" maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0771 234 567" class="w-full border border-black/15 px-3 py-2.5 font-mono focus:border-gold outline-none" />
                            <span v-if="errors.number" class="block text-sm text-red-700 mt-1">{{ errors.number }}</span>
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Name it is registered in</span>
                            <input v-model="form.payout.account_name" maxlength="120" autocomplete="name" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                            <span v-if="errors.account_name" class="block text-sm text-red-700 mt-1">{{ errors.account_name }}</span>
                        </label>
                    </div>
                </section>

                <!-- 2 · Contact address -->
                <section class="bg-white border border-gold/15 p-5 mb-6">
                    <h2 class="font-display text-sm tracking-widest uppercase mb-1 flex items-center gap-2"><MapPin class="w-3.5 h-3.5" /> 2 · Your contact address</h2>
                    <p class="text-sm text-black/55 mb-4">Where someone from our team can visit to confirm you. It is never shown to shoppers.</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <label class="block sm:col-span-2">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Street address or stand number</span>
                            <input v-model="form.address.line1" maxlength="160" autocomplete="address-line1" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                            <span v-if="errors.line1" class="block text-sm text-red-700 mt-1">{{ errors.line1 }}</span>
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Suburb <span class="normal-case tracking-normal text-black/40">(optional)</span></span>
                            <input v-model="form.address.suburb" maxlength="80" autocomplete="address-level3" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Town or city</span>
                            <input v-model="form.address.city" maxlength="80" autocomplete="address-level2" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                            <span v-if="errors.city" class="block text-sm text-red-700 mt-1">{{ errors.city }}</span>
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">Phone to call before a visit <span class="normal-case tracking-normal text-black/40">(optional)</span></span>
                            <input v-model="form.address.phone" maxlength="20" inputmode="tel" autocomplete="tel" class="w-full border border-black/15 px-3 py-2.5 font-mono focus:border-gold outline-none" />
                            <span v-if="errors.phone" class="block text-sm text-red-700 mt-1">{{ errors.phone }}</span>
                        </label>
                        <label class="block">
                            <span class="block text-[11px] tracking-widest uppercase text-black/55 mb-1">How to find it <span class="normal-case tracking-normal text-black/40">(optional)</span></span>
                            <input v-model="form.address.notes" maxlength="300" placeholder="e.g. the green gate after the shops" class="w-full border border-black/15 px-3 py-2.5 focus:border-gold outline-none" />
                        </label>
                    </div>

                    <p v-if="kyc.status === 'verified'" class="text-sm text-black/60 mt-5">
                        Your details are verified. If you change them, we check them again before your next payout.
                    </p>
                    <p v-if="errors.form" class="text-sm text-red-700 mt-4">{{ errors.form }}</p>
                    <div class="flex items-center gap-4 mt-5 flex-wrap">
                        <button type="submit" :disabled="saving" class="bg-gold text-white px-8 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-50">
                            {{ saving ? 'Saving…' : 'Save details' }}
                        </button>
                        <span v-if="saved" class="text-sm text-emerald-700" role="status">Saved.</span>
                    </div>
                </section>
            </form>

            <!-- 3 · National ID -->
            <section class="bg-white border border-gold/15 p-5">
                <h2 class="font-display text-sm tracking-widest uppercase mb-1 flex items-center gap-2"><IdCard class="w-3.5 h-3.5" /> 3 · A copy of your national ID</h2>
                <p class="text-sm text-black/55 mb-4">
                    A clear photo or scan of both sides, so we know who we are paying. {{ kyc.limits.types }}, up to {{ kyc.limits.max_mb }} MB each.
                </p>

                <ul v-if="kyc.documents.length" class="mb-4">
                    <li v-for="d in kyc.documents" :key="d.id" class="flex items-center gap-3 border border-black/10 px-3 py-2 mb-2">
                        <FileText class="w-4 h-4 text-black/40 shrink-0" />
                        <span class="flex-1 min-w-0 text-sm">
                            <span class="block truncate">{{ d.name }} · {{ d.mime === 'application/pdf' ? 'PDF' : 'photo' }}</span>
                            <span class="block text-xs text-black/45">Received {{ fmtDate(d.at) }}</span>
                        </span>
                        <button type="button" @click="remove(d)" class="w-11 h-11 -mr-2 flex items-center justify-center text-black/45 hover:text-red-700" :aria-label="`Remove ${d.name}`">
                            <Trash2 class="w-4 h-4" />
                        </button>
                    </li>
                </ul>

                <div v-if="!full" class="flex items-center gap-3 flex-wrap">
                    <select v-model="label" aria-label="Which side this is" class="border border-black/15 px-3 py-2.5 min-h-11 bg-white">
                        <option value="Front">Front</option>
                        <option value="Back">Back</option>
                    </select>
                    <label :class="['border border-gold text-gold-dark px-5 py-3 min-h-11 text-xs font-semibold tracking-[0.25em] uppercase inline-flex items-center gap-2 cursor-pointer hover:bg-gold/10 transition-colors', uploading ? 'opacity-50 pointer-events-none' : '']">
                        <LoaderCircle v-if="uploading" class="w-4 h-4 animate-spin" />
                        <Upload v-else class="w-4 h-4" />
                        {{ uploading ? 'Uploading…' : 'Upload' }}
                        <input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" class="sr-only" :disabled="uploading" @change="upload" />
                    </label>
                </div>
                <p v-else class="text-sm text-black/55">That's the most we keep. Remove one to replace it.</p>
                <p v-if="uploadError" class="text-sm text-red-700 mt-3" role="alert">{{ uploadError }}</p>

                <p class="text-xs text-black/50 mt-5 flex items-start gap-2">
                    <Lock class="w-3.5 h-3.5 mt-0.5 shrink-0" />
                    <span>Your ID copy is stored encrypted and can only be opened by BLESSLUXE staff. It isn't shown again here, to anyone — which is why you see that it was received, not the picture.
                        <router-link to="/privacy" class="underline hover:text-gold-dark">How we use it</router-link>.</span>
                </p>
            </section>
        </div>
    </div>
</template>
