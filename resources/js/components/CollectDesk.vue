<script>
import { KeyRound, Search, CheckCircle2, AlertTriangle, Phone, Package as Box } from 'lucide-vue-next';
import { api } from '../lib/api.js';

/**
 * The hand-over desk, for staff (Quick process → Collect) and for an affiliate (dashboard → Collect).
 * Someone reads out their collection code: the desk SHOWS the piece — what it is, which size, for
 * whom — and only a second press hands it over, so a matching code never gives out the wrong piece.
 * The code is typed here and compared on the server; it is never listed or sent back.
 */
export default {
    name: 'CollectDesk',
    components: { KeyRound, Search, CheckCircle2, AlertTriangle, Phone, Box },
    props: {
        base: { type: String, required: true },      // '/api/admin/quick/collect' | '/api/account/affiliate/own/collect'
        staff: { type: Boolean, default: false },
    },
    emits: ['changed'],
    data() {
        return { code: '', item: null, finding: false, handing: false, error: '', done: null, desk: null, readying: '' };
    },
    computed: {
        ready() { return this.code.replace(/[^a-z0-9]/gi, '').length === 6; },
    },
    async mounted() {
        try { this.desk = await api.get(this.base); } catch { /* the box still works */ }
        this.$nextTick(() => this.$refs.code?.focus());
    },
    methods: {
        typed() {
            this.code = this.code.toUpperCase();
            // A new code is a new question: never leave the last piece on screen under it.
            this.item = null; this.error = ''; this.done = null;
        },
        async find() {
            if (!this.ready || this.finding) return;
            this.finding = true; this.error = ''; this.item = null; this.done = null;
            try { this.item = (await api.post(this.base + '/find', { code: this.code })).item; }
            catch (e) { this.error = e.message; }
            finally { this.finding = false; }
        },
        async handOver() {
            if (!this.item || this.handing) return;
            this.handing = true; this.error = '';
            try {
                const r = await api.post(this.base + '/hand-over', { kind: this.item.kind, id: this.item.id, code: this.code });
                this.done = r.item; this.item = null; this.code = '';
                if (r.desk) this.desk = r.desk;
                this.$emit('changed', r.desk || null);
                this.$nextTick(() => this.$refs.code?.focus());
            } catch (e) { this.error = e.message; }
            finally { this.handing = false; }
        },
        async markReady(w) {
            if (this.readying) return;
            this.readying = w.id; this.error = '';
            try { this.desk = (await api.post(this.base + '/ready', { id: w.id })).desk; }
            catch (e) { this.error = e.message; }
            finally { this.readying = ''; }
        },
        // An order's pieces on one line: "Wrap Dress (M) · Linen Shirt (L) × 2".
        list(w) {
            return (w.pieces || []).map((p) => p.title + (p.size ? ' (' + p.size + ')' : '') + (p.quantity > 1 ? ' × ' + p.quantity : '')).join(' · ');
        },
        when(iso) {
            return iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '';
        },
        what(i) { return [i.size ? 'Size ' + i.size : null, i.colour, i.quantity > 1 ? '× ' + i.quantity : null].filter(Boolean).join(' · '); },
    },
};
</script>

<template>
    <div class="grid gap-6 lg:grid-cols-[minmax(0,26rem)_minmax(0,1fr)] items-start">
        <div>
            <form @submit.prevent="find" class="bg-white border border-black/15 p-4">
                <label for="collect-code" class="block text-[10px] tracking-widest uppercase text-black/60 mb-2">Collection code</label>
                <div class="flex gap-2">
                    <div class="relative flex-1 min-w-0">
                        <KeyRound class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-black/40" />
                        <input id="collect-code" ref="code" v-model="code" @input="typed" maxlength="8" autocomplete="off" autocapitalize="characters" spellcheck="false"
                            :inputmode="staff ? 'text' : 'numeric'" :placeholder="staff ? 'e.g. K7M2PX' : '6 digits'"
                            class="w-full border border-black/20 pl-9 pr-3 h-12 text-lg tracking-[.3em] font-mono bg-white uppercase" />
                    </div>
                    <button :disabled="!ready || finding" class="bg-gold text-white px-5 h-12 text-xs tracking-widest uppercase disabled:opacity-40 inline-flex items-center gap-2">
                        <Search class="w-4 h-4" /> {{ finding ? 'Looking…' : 'Find' }}
                    </button>
                </div>
                <p class="mt-2 text-xs text-black/60">
                    Ask the customer to read it from their order, their email or their WhatsApp or Telegram message. You will see the piece before anything is handed over.
                </p>
            </form>

            <p v-if="error" class="mt-3 border border-red-300 bg-red-50 text-red-700 text-sm p-3 flex gap-2" role="alert"><AlertTriangle class="w-4 h-4 shrink-0 mt-0.5" /> {{ error }}</p>

            <!-- The piece this code belongs to. -->
            <div v-if="item" class="mt-3 bg-white border-2 p-4" :class="item.state === 'waiting' ? 'border-gold' : 'border-black/20'" aria-live="polite">
                <div class="flex gap-4">
                    <img v-if="item.photo" :src="item.photo" alt="" class="w-24 aspect-[3/4] object-cover object-top bg-black/5 shrink-0" />
                    <div v-else class="w-24 aspect-[3/4] bg-black/5 shrink-0 flex items-center justify-center"><Box class="w-6 h-6 text-black/30" /></div>
                    <div class="min-w-0 flex-1">
                        <p class="font-medium leading-snug">{{ item.title }}</p>
                        <p v-if="what(item)" class="mt-1 text-lg font-display">{{ what(item) }}</p>
                        <dl class="mt-2 text-xs text-black/70 space-y-1">
                            <div v-if="item.buyer && item.buyer.name"><dt class="inline text-black/50">For </dt><dd class="inline font-medium text-black">{{ item.buyer.name }}</dd></div>
                            <div v-if="item.buyer && item.buyer.phone"><dt class="sr-only">Phone</dt><dd><a :href="'tel:' + item.buyer.phone" class="underline inline-flex items-center gap-1"><Phone class="w-3 h-3" /> {{ item.buyer.phone }}</a></dd></div>
                            <div v-if="item.order"><dt class="inline text-black/50">Order </dt><dd class="inline">{{ item.order }}</dd></div>
                            <div v-if="item.series"><dt class="inline text-black/50">Series </dt><dd class="inline">{{ item.series }}</dd></div>
                            <div v-if="item.reference"><dt class="inline text-black/50">{{ item.kind === 'order' ? 'Parcel ' : 'Label on the piece ' }}</dt><dd class="inline font-mono">{{ item.reference }}</dd></div>
                            <div v-if="item.seller"><dt class="inline text-black/50">Sold by affiliate </dt><dd class="inline">{{ item.seller }}</dd></div>
                            <div v-if="item.amount"><dt class="inline text-black/50">{{ staff ? 'Becomes the affiliate\'s' : 'Becomes yours' }} </dt><dd class="inline font-medium text-black">{{ item.amount }}</dd></div>
                        </dl>
                    </div>
                </div>
                <ul v-if="item.pieces && item.pieces.length" class="mt-3 border-t border-black/10 divide-y divide-black/10">
                    <li v-for="(p, n) in item.pieces" :key="n" class="py-2 flex gap-3 items-center">
                        <img v-if="p.photo" :src="p.photo" alt="" class="w-12 aspect-[3/4] object-cover object-top bg-black/5 shrink-0" />
                        <div class="min-w-0 flex-1">
                            <p class="text-sm leading-snug">{{ p.title }}</p>
                            <p v-if="what(p)" class="font-display">{{ what(p) }}</p>
                        </div>
                    </li>
                </ul>
                <p v-if="item.note" class="mt-3 text-sm p-2" :class="item.state === 'collected' ? 'bg-black/5 text-black/70' : (item.state === 'waiting' ? 'bg-amber-50 text-amber-800' : 'bg-red-50 text-red-700')">
                    {{ item.note }}<template v-if="item.collected_at"> {{ when(item.collected_at) }}.</template>
                </p>
                <p v-else-if="item.wants_delivery" class="mt-3 text-sm p-2 bg-amber-50 text-amber-800">This buyer asked for delivery. Hand it over only if they have come in person instead.</p>
                <template v-if="item.state === 'waiting'">
                    <p v-if="staff && item.kind === 'own'" class="mt-3 text-xs text-black/60">This piece is the affiliate's own stock. Confirm only if you are handing it over for them.</p>
                    <button @click="handOver" :disabled="handing" class="mt-3 w-full bg-gold text-white h-12 text-xs tracking-widest uppercase disabled:opacity-40 inline-flex items-center justify-center gap-2">
                        <CheckCircle2 class="w-4 h-4" /> {{ handing ? 'Saving…' : (item.kind === 'order' ? 'Every piece is here — hand it over' : 'This is the piece — hand it over') }}
                    </button>
                    <p class="mt-2 text-xs text-black/60">Check each size against what is in your hands first. This cannot be undone here.</p>
                </template>
            </div>

            <p v-if="done" class="mt-3 border border-green-300 bg-green-50 text-green-800 text-sm p-3 flex gap-2" role="status">
                <CheckCircle2 class="w-4 h-4 shrink-0 mt-0.5" />
                <span>Handed over: <strong>{{ done.title }}</strong><template v-if="what(done)"> — {{ what(done) }}</template><template v-if="done.amount && !staff">. {{ done.amount }} is added to your earnings</template>.</span>
            </p>
        </div>

        <!-- What is waiting. Never a code: that is the buyer's to give. -->
        <div v-if="desk" class="min-w-0">
            <template v-if="staff && desk.to_prepare && desk.to_prepare.length">
                <h3 class="text-[10px] tracking-widest uppercase text-black/60 mb-2">Paid, to get ready · {{ desk.to_prepare.length }}</h3>
                <p class="text-xs text-black/60 mb-2">When an order is packed, press Ready: the customer is sent their collection code by email, and on WhatsApp or Telegram if they asked for those.</p>
                <ul class="bg-white border border-black/10 divide-y divide-black/10 mb-6">
                    <li v-for="w in desk.to_prepare" :key="w.id" class="p-3 flex flex-wrap gap-3 items-center text-sm">
                        <img v-if="w.photo" :src="w.photo" alt="" loading="lazy" class="w-10 aspect-[3/4] object-cover object-top bg-black/5 shrink-0" />
                        <div class="min-w-0 flex-1">
                            <p class="truncate">{{ w.title }}<template v-if="w.buyer && w.buyer.name"> · {{ w.buyer.name }}</template></p>
                            <p class="text-xs text-black/60">{{ list(w) }}</p>
                        </div>
                        <button @click="markReady(w)" :disabled="readying === w.id" class="border border-gold text-gold-dark px-4 min-h-11 text-xs tracking-widest uppercase disabled:opacity-40 w-full sm:w-auto">{{ readying === w.id ? 'Telling them…' : 'Ready — tell the customer' }}</button>
                    </li>
                </ul>
            </template>
            <h3 class="text-[10px] tracking-widest uppercase text-black/60 mb-2">Waiting to be collected · {{ desk.waiting_count }}</h3>
            <p v-if="staff && desk.point" class="text-xs text-black/60 mb-2">Customers are told: {{ desk.point }}</p>
            <p v-if="!desk.waiting.length" class="text-sm text-black/60 bg-white border border-black/10 p-4">Nothing is waiting for its buyer.</p>
            <ul v-else class="bg-white border border-black/10 divide-y divide-black/10">
                <li v-for="w in desk.waiting" :key="w.kind + w.id" class="p-3 flex gap-3 text-sm">
                    <img v-if="w.photo" :src="w.photo" alt="" loading="lazy" class="w-10 aspect-[3/4] object-cover object-top bg-black/5 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <p class="truncate">{{ w.title }}</p>
                        <p class="text-xs text-black/60">{{ w.kind === 'order' ? list(w) : what(w) }}<template v-if="w.buyer && w.buyer.name"> · for {{ w.buyer.name }}</template><template v-if="w.buyer && w.buyer.phone"> · <a :href="'tel:' + w.buyer.phone" class="underline">{{ w.buyer.phone }}</a></template></p>
                    </div>
                    <span class="text-xs text-black/50 shrink-0">{{ w.order }}</span>
                </li>
            </ul>
            <p v-if="staff && desk.with_affiliates" class="mt-2 text-xs text-black/60">{{ desk.with_affiliates }} more {{ desk.with_affiliates === 1 ? 'piece is' : 'pieces are' }} with affiliates, waiting for their own hand-over.</p>

            <template v-if="desk.recent.length">
                <h3 class="text-[10px] tracking-widest uppercase text-black/60 mt-6 mb-2">Handed over lately</h3>
                <ul class="bg-white border border-black/10 divide-y divide-black/10 text-sm">
                    <li v-for="r in desk.recent" :key="r.kind + r.id" class="p-3 flex gap-3 justify-between">
                        <span class="min-w-0 truncate">{{ r.title }}<template v-if="what(r)"> · {{ what(r) }}</template></span>
                        <span class="text-xs text-black/50 shrink-0">{{ when(r.collected_at) }}</span>
                    </li>
                </ul>
            </template>
        </div>
    </div>
</template>
