<script>
/**
 * The War Room's Suppliers tab — the two members who write to people outside the shop.
 *
 * Top: what has to be ORDERED (paid imports, and series that have filled), by supplier,
 * with what it costs from our own records and where the availability check stands.
 * Below: suppliers the scout FOUND online. Nobody is written to until a person presses
 * Start; from then on the scout carries the WhatsApp conversation, and every message is
 * in the WhatsApp inbox, where a person can take over at any moment.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import { ExternalLink, MessageCircle, Search } from 'lucide-vue-next';

const CHECK = { asked: 'Asked — waiting for their answer', unclear: 'They answered, not clearly yet', available: 'All available — to pay', partial: 'Only part is available', unavailable: 'Not available' };
const LEAD = { found: 'Found — not contacted', contacted: 'Message sent — no answer yet', talking: 'Talking', supplier: 'Kept as a supplier', dismissed: 'Dismissed' };

export default {
    name: 'WarRoomSuppliers',
    components: { ExternalLink, MessageCircle, Search },
    data() {
        return { d: null, loading: true, busy: '', country: 'China', what: '', add: null, numbers: {}, showDismissed: false, brief: '', CHECK, LEAD };
    },
    computed: {
        leads() { return (this.d?.leads || []).filter((l) => this.showDismissed || l.status !== 'dismissed'); },
        toPay() { return (this.d?.to_order || []).filter((g) => g.check?.status === 'available'); },
    },
    mounted() { this.load(); },
    methods: {
        usd(cents) { return '$' + (Number(cents || 0) / 100).toFixed(2); },
        when(iso) { return iso ? new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''; },
        apply(d) { this.d = d; this.brief = d.settings.brief; },
        async load() { try { this.apply(await api.get('/api/admin/sourcing')); } catch (e) { toast(e.message, { tone: 'error' }); } finally { this.loading = false; } },
        async run(key, call, done) {
            if (this.busy) return;
            this.busy = key;
            try { const d = await call(); this.apply(d); if (done) toast(typeof done === 'function' ? done(d) : done); } catch (e) { toast(e.message || 'Could not do that.', { tone: 'error' }); } finally { this.busy = ''; }
        },
        find() {
            this.run('find', () => api.post('/api/admin/sourcing/find', { country: this.country, what: this.what }),
                (d) => d.result.added ? `${d.result.added} new supplier(s) found (cost $${d.result.cost.toFixed(3)}). Check each contact before you start.` : 'Nothing new was found with a contact. Try other words.');
        },
        async start(l) {
            if (!(await confirmDialog({ title: `Write to ${l.name}?`, body: `A first WhatsApp message goes to +${l.phone} from the shop's number, and ${this.d.scout?.name || 'the scout'} carries the conversation from there. You can read it and take over in the WhatsApp inbox. Only start with a number you have checked is theirs.`, confirmLabel: 'Send the first message' }))) return;
            this.run('s' + l.id, () => api.post(`/api/admin/sourcing/leads/${l.id}/start`), 'Sent. Their answer will appear in the WhatsApp inbox.');
        },
        saveNumber(l) { this.run('n' + l.id, () => api.put(`/api/admin/sourcing/leads/${l.id}`, { phone: this.numbers[l.id] }), 'Number saved.'); },
        setLead(l, status) { this.run('d' + l.id, () => api.put(`/api/admin/sourcing/leads/${l.id}`, { status })); },
        keep(l) { this.run('k' + l.id, () => api.post(`/api/admin/sourcing/leads/${l.id}/keep`), `${l.name} is now a supplier — link products to them in the product editor.`); },
        ask(g) { this.run('a' + g.supplier.id, () => api.post(`/api/admin/sourcing/suppliers/${g.supplier.id}/ask`), 'Asked. You will get a bell when they answer.'); },
        async paid(g) {
            if (!(await confirmDialog({ title: `You have paid ${g.supplier.name}?`, body: `This marks the ${g.check.pieces} piece(s) in this check as confirmed with the supplier (the same tick as Quick process → Orders). It does not pay anyone.`, confirmLabel: 'Yes, mark as paid' }))) return;
            this.run('p' + g.check.id, () => api.post(`/api/admin/sourcing/checks/${g.check.id}/paid`), 'Marked as paid and confirmed.');
        },
        template(which) { this.run(which, () => api.post('/api/admin/sourcing/templates/' + which), 'Sent to Meta for review. It usually takes under a day; refresh to see its status.'); },
        save(patch) { this.run('save', () => api.put('/api/admin/sourcing', patch), 'Saved.'); },
        addLead() { this.run('add', () => api.post('/api/admin/sourcing/leads', this.add), () => { this.add = null; return 'Added.'; }); },
    },
};
</script>

<template>
    <p v-if="loading" class="text-sm text-zinc-500">Loading…</p>
    <div v-else-if="d" class="space-y-6">
        <p v-if="!d.whatsapp" class="bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3">WhatsApp is not set up on the server, so nobody can be written to. Finding suppliers still works.</p>
        <p class="text-sm text-zinc-600 max-w-4xl">
            <b>{{ d.scout?.name || 'The scout' }}</b> finds suppliers and talks to them; <b>{{ d.buyer?.name || 'the buyer' }}</b> checks that what has been paid for is still available and tells you what to pay.
            They write like a person, from the shop's WhatsApp number, to <b>suppliers only</b>. They never place an order, agree a price or promise a payment — when a supplier asks for that, your bell rings. If someone asks whether they are a bot, they say so.
            Every message is in the <router-link to="/admin/whatsapp" class="underline">WhatsApp inbox</router-link>, where you can take over.
        </p>

        <!-- ── To pay ── -->
        <section v-if="toPay.length" class="bg-emerald-50 border border-emerald-300 p-4">
            <h2 class="text-xs tracking-widest uppercase text-emerald-900 mb-2">Confirmed available — yours to pay</h2>
            <div v-for="g in toPay" :key="g.check.id" class="flex flex-wrap items-center justify-between gap-3 py-2 border-t border-emerald-200 first:border-0 text-sm">
                <div class="min-w-0">
                    <p class="font-medium">{{ g.supplier.name }} — {{ g.check.pieces }} piece(s), <b>{{ usd(g.check.cost) }}</b> at our cost on record</p>
                    <p class="text-xs text-emerald-900/80">{{ g.check.answer }}<span v-if="g.check.quoted"> · They said: “{{ g.check.quoted }}” — check it against our figure before paying.</span></p>
                </div>
                <button class="bg-emerald-700 text-white px-4 py-2 disabled:opacity-40" :disabled="!!busy" @click="paid(g)">I have paid — mark confirmed</button>
            </div>
        </section>

        <!-- ── What has to be ordered ── -->
        <section class="bg-white border border-zinc-200">
            <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Paid and waiting to be ordered from a supplier</h2>
            <p v-if="!d.to_order.length" class="px-4 py-6 text-sm text-zinc-500">Nothing to order. Paid imported pieces, and the sizes of a series once it has FILLED, appear here.</p>
            <div v-for="g in d.to_order" :key="g.supplier?.id || 'none'" class="p-4 border-b border-zinc-100 last:border-0">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-medium">{{ g.supplier ? g.supplier.name : 'No supplier linked' }}</p>
                        <p class="text-sm text-zinc-600">{{ g.pieces }} piece(s) · goods {{ usd(g.cost) }} at our cost on record<span v-if="g.no_cost"> ({{ g.no_cost }} with no cost on record)</span><span v-if="g.shipping"> · buyers paid {{ usd(g.shipping) }} towards shipping</span></p>
                        <p v-if="g.check" :class="['text-xs mt-1', g.check.status === 'available' ? 'text-emerald-700' : g.check.status === 'asked' ? 'text-zinc-500' : 'text-amber-800']">
                            {{ CHECK[g.check.status] }} · asked {{ when(g.check.asked_at) }}<span v-if="g.check.answer"> — {{ g.check.answer }}</span>
                        </p>
                        <p v-if="!g.supplier" class="text-xs text-amber-800 mt-1">Link these products to a supplier (product editor) so they can be checked.</p>
                        <p v-else-if="!g.supplier.phone" class="text-xs text-amber-800 mt-1">This supplier has no WhatsApp number on record.</p>
                    </div>
                    <button v-if="g.supplier?.phone && g.new" class="bg-zinc-900 text-white px-4 py-2 text-sm inline-flex items-center gap-2 disabled:opacity-40" :disabled="!d.on || !!busy" @click="ask(g)">
                        <MessageCircle class="w-4 h-4" />{{ busy === 'a' + g.supplier.id ? 'Asking…' : g.check ? `Ask about the ${g.new} new line(s)` : 'Ask if it is available' }}
                    </button>
                </div>
                <ul class="mt-2 text-sm text-zinc-700 space-y-0.5">
                    <li v-for="l in g.lines" :key="l.id">{{ l.quantity }} × {{ l.title }}<span v-if="l.size"> — {{ l.size }}</span><span v-if="l.series" class="text-zinc-500"> · series {{ l.series.code }}</span><span v-if="l.unit_cost" class="text-zinc-500"> · {{ usd(l.unit_cost) }} each</span></li>
                </ul>
            </div>
            <label class="flex items-start gap-2 text-sm px-4 py-3 border-t border-zinc-200 bg-zinc-50">
                <input type="checkbox" class="mt-1" :checked="d.settings.auto_ask" @change="save({ auto_ask: $event.target.checked })" />
                <span><b>Ask suppliers by itself</b> — every hour, when something new has been paid for. Off: nothing is sent until you press the button.</span>
            </label>
        </section>

        <!-- ── Finding suppliers ── -->
        <section class="bg-white border border-zinc-200">
            <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Find new suppliers</h2>
            <div class="p-4 flex flex-wrap gap-2 items-end">
                <label class="text-sm">Where
                    <select v-model="country" class="mt-1 block border border-zinc-300 px-3 py-2 bg-white"><option v-for="c in d.countries" :key="c">{{ c }}</option></select>
                </label>
                <label class="text-sm flex-1 min-w-[14rem]">What we want
                    <input v-model="what" maxlength="200" class="mt-1 w-full border border-zinc-300 px-3 py-2" :placeholder="d.settings.brief" @keydown.enter.prevent="find" />
                </label>
                <button class="bg-zinc-900 text-white px-4 py-2.5 text-sm inline-flex items-center gap-2 disabled:opacity-40" :disabled="!d.on || !!busy" @click="find"><Search class="w-4 h-4" />{{ busy === 'find' ? 'Searching (about a minute)…' : 'Search online' }}</button>
                <button class="border border-zinc-300 px-4 py-2.5 text-sm" @click="add = { name: '', phone: '', country, sells: '' }">Add one I know</button>
            </div>
            <p class="px-4 pb-3 text-xs text-zinc-500">A search is two paid answers plus Google's search fee (roughly 5–15 cents on the strongest model). Contacts read off the web can be wrong or out of date: <b>open the source and check the number before you press Start</b>.</p>

            <form v-if="add" class="mx-4 mb-4 p-3 border border-zinc-200 bg-zinc-50 grid gap-2 sm:grid-cols-4 text-sm" @submit.prevent="addLead">
                <input v-model="add.name" required placeholder="Business name" class="border border-zinc-300 px-3 py-2" />
                <input v-model="add.phone" required placeholder="WhatsApp, with country code" class="border border-zinc-300 px-3 py-2" />
                <input v-model="add.sells" placeholder="What they sell" class="border border-zinc-300 px-3 py-2" />
                <div class="flex gap-2"><button class="bg-zinc-900 text-white px-4 py-2">Add</button><button type="button" class="border border-zinc-300 px-3 py-2" @click="add = null">Cancel</button></div>
            </form>

            <div v-for="l in leads" :key="l.id" class="p-4 border-t border-zinc-100 text-sm">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="font-medium">{{ l.name }} <span :class="['ml-1 text-xs px-1.5 py-0.5', l.status === 'talking' ? 'bg-emerald-100 text-emerald-900' : l.status === 'contacted' ? 'bg-amber-100 text-amber-900' : 'bg-zinc-100 text-zinc-600']">{{ LEAD[l.status] }}</span></p>
                        <p class="text-zinc-600">{{ [l.city, l.country].filter(Boolean).join(', ') }}<span v-if="l.sells"> · {{ l.sells }}</span></p>
                        <p class="text-xs text-zinc-500 mt-0.5">
                            {{ l.phone ? 'WhatsApp +' + l.phone : 'No number found' }}<span v-if="l.contact && l.phone && l.contact.replace(/\D/g, '') !== l.phone"> (written as {{ l.contact }})</span>
                            <a v-if="l.source_url" :href="l.source_url" target="_blank" rel="noopener noreferrer" class="ml-2 underline inline-flex items-center gap-1">where it was found<ExternalLink class="w-3 h-3" /></a>
                            <a v-if="l.website" :href="l.website" target="_blank" rel="noopener noreferrer" class="ml-2 underline">their site</a>
                        </p>
                        <p v-if="l.learned" class="mt-2 text-zinc-700 whitespace-pre-wrap bg-zinc-50 border border-zinc-200 px-3 py-2"><b class="text-xs uppercase tracking-widest text-zinc-500 block mb-0.5">Learned so far</b>{{ l.learned }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <template v-if="l.status === 'found'">
                            <button v-if="l.phone" class="bg-zinc-900 text-white px-3 py-2 disabled:opacity-40" :disabled="!d.on || !d.whatsapp || !!busy" @click="start(l)">{{ busy === 's' + l.id ? 'Sending…' : 'Start the conversation' }}</button>
                            <button class="border border-zinc-300 px-3 py-2" @click="setLead(l, 'dismissed')">Dismiss</button>
                        </template>
                        <router-link v-if="l.status === 'contacted' || l.status === 'talking'" to="/admin/whatsapp" class="border border-zinc-300 px-3 py-2">Read the chat</router-link>
                        <button v-if="l.status === 'talking'" class="border border-zinc-900 px-3 py-2" :disabled="!!busy" @click="keep(l)">Keep as a supplier</button>
                        <button v-if="l.status === 'dismissed'" class="border border-zinc-300 px-3 py-2" @click="setLead(l, 'found')">Bring back</button>
                    </div>
                </div>
                <div v-if="l.status === 'found'" class="mt-2 flex flex-wrap gap-2">
                    <input v-model="numbers[l.id]" class="border border-zinc-300 px-3 py-2 w-full sm:w-64" :placeholder="l.phone ? 'Correct the number' : 'Add their WhatsApp number'" />
                    <button v-if="numbers[l.id]" class="border border-zinc-300 px-3 py-2" @click="saveNumber(l)">Save number</button>
                </div>
            </div>
            <p v-if="!leads.length" class="px-4 py-6 text-sm text-zinc-500 border-t border-zinc-100">No suppliers yet. Search above, or add one you already know.</p>
            <button v-if="d.leads.some((l) => l.status === 'dismissed')" class="mx-4 my-3 text-xs underline text-zinc-500" @click="showDismissed = !showDismissed">{{ showDismissed ? 'Hide dismissed' : 'Show dismissed' }}</button>
        </section>

        <!-- ── What WhatsApp needs ── -->
        <section class="bg-white border border-zinc-200 p-4 space-y-3 text-sm">
            <h2 class="text-xs tracking-widest uppercase text-zinc-500">The first message — WhatsApp's rule</h2>
            <p class="text-zinc-600 max-w-4xl">WhatsApp only lets a business write FIRST with a message it has approved (a "template"); after the supplier answers, the conversation is free and in ordinary words for 24 hours at a time. Each template below is submitted once and reviewed by Meta, usually within a day. Start with a few suppliers: if people block the number, Meta lowers its standing for customers too.</p>
            <div v-for="(t, key) in d.templates" :key="key" class="border border-zinc-200 p-3">
                <p class="font-medium">{{ key === 'intro_template' ? 'Introducing ourselves to a new supplier' : 'Asking a supplier whether an order is available' }}
                    <span :class="['ml-1 text-xs px-1.5 py-0.5', t.ready ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900']">{{ t.ready ? 'Approved' : t.status === 'MISSING' ? 'Not created yet' : t.status }}</span></p>
                <p class="text-zinc-600 mt-1">“{{ t.words }}”</p>
                <p class="text-xs text-zinc-500 mt-1">Template name: <code class="bg-zinc-100 px-1">{{ t.name }}</code></p>
                <button v-if="t.status === 'MISSING'" class="mt-2 bg-zinc-900 text-white px-3 py-2 disabled:opacity-40" :disabled="!!busy || !d.whatsapp" @click="template(key)">Create it and send for review</button>
            </div>
            <label class="block">What the shop is looking for — the scout tells suppliers this
                <textarea v-model="brief" rows="2" maxlength="600" class="mt-1 w-full border border-zinc-300 px-3 py-2"></textarea>
            </label>
            <button class="bg-zinc-900 text-white px-4 py-2" @click="save({ brief })">Save</button>
        </section>
    </div>
</template>
