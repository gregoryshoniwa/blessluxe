<script>
import { api } from '../../lib/api.js';

/**
 * Outreach: the public groups, channels, pages and sellers the team found, each
 * with a first line. Nothing is sent from here — the owner opens the place, or a
 * seller's own published business number, and writes in person.
 */
export default {
    name: 'WarRoomOutreach',
    data() { return { leads: [], loading: true, error: '', filter: 'new', copied: '' }; },
    computed: {
        shown() { return this.filter === 'all' ? this.leads : this.leads.filter((l) => l.status === this.filter); },
        counts() { const c = {}; for (const l of this.leads) c[l.status] = (c[l.status] || 0) + 1; return c; },
    },
    mounted() { this.load(); },
    methods: {
        async load() {
            try { this.leads = (await api.get('/api/admin/war-room/outreach')).leads; }
            catch { this.error = 'Could not load the list.'; }
            finally { this.loading = false; }
        },
        async mark(l, status) { this.leads = (await api.put(`/api/admin/war-room/outreach/${l.id}`, { status })).leads; },
        async remove(l) {
            if (!confirm(`Remove “${l.name}” from the list?`)) return;
            this.leads = (await api.del(`/api/admin/war-room/outreach/${l.id}`)).leads;
        },
        async copy(l) {
            try { await navigator.clipboard.writeText(l.opener); this.copied = l.id; setTimeout(() => { this.copied = ''; }, 1800); } catch { /* select it by hand */ }
        },
        // A seller's own published number: opens YOUR WhatsApp with the line typed in, for you to read, change and send.
        wa(l) { return l.contact && l.contact.startsWith('+') ? `https://wa.me/${l.contact.slice(1)}?text=${encodeURIComponent(l.opener)}` : null; },
        when(at) { return new Date(at).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
    },
};
</script>

<template>
    <div class="max-w-4xl">
        <div class="bg-white border border-zinc-200 p-5 mb-4 text-sm text-zinc-700">
            <h2 class="font-semibold text-base mb-1">Where our customers already are</h2>
            <p>
                Ask the team (Marketing, Sales or PR) to <em>“find the groups and sellers where people buy series, and keep the best ones for me”</em>.
                They search the web for <strong>public</strong> groups, channels, pages and sellers and leave each here with a first line to open a conversation.
            </p>
            <ul class="list-disc pl-5 mt-3 space-y-1 text-zinc-600">
                <li><strong>Nothing is sent from here.</strong> You open the place and write yourself, from your own phone — one person to another.</li>
                <li>The team keeps places and businesses, never the people inside a group. Messaging a group's members one by one is what gets a WhatsApp number banned.</li>
                <li>A first line says it is BLESSLUXE, asks a real question, and has no link or price. The link comes when they ask.</li>
                <li>A contact read off the web can be wrong or old — check the page before you write.</li>
            </ul>
        </div>

        <div class="flex flex-wrap gap-2 mb-3 text-sm">
            <button v-for="f in [['new', 'To start'], ['contacted', 'Written to'], ['replied', 'Talking'], ['dropped', 'Left'], ['all', 'All']]" :key="f[0]"
                :class="['px-3 py-2 border', filter === f[0] ? 'bg-black text-white border-black' : 'bg-white border-zinc-300']" @click="filter = f[0]">
                {{ f[1] }}<span v-if="f[0] !== 'all' && counts[f[0]]" class="ml-1 opacity-70">{{ counts[f[0]] }}</span>
            </button>
        </div>

        <p v-if="error" class="text-sm text-red-600">{{ error }}</p>
        <p v-else-if="loading" class="text-sm text-zinc-500">Loading…</p>
        <p v-else-if="!shown.length" class="text-sm text-zinc-500 bg-white border border-zinc-200 p-5">Nothing here yet.</p>

        <ul class="space-y-3">
            <li v-for="l in shown" :key="l.id" class="bg-white border border-zinc-200 p-4">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-medium break-words">{{ l.name }}</p>
                        <p class="text-xs text-zinc-500 mt-0.5">
                            <span class="uppercase tracking-wide">{{ l.kind }}</span><template v-if="l.platform"> · {{ l.platform }}</template> · found by {{ l.by || 'the team' }} · {{ when(l.at) }}
                        </p>
                    </div>
                    <a :href="l.link" target="_blank" rel="noopener noreferrer" class="border border-zinc-300 px-3 py-2 text-sm shrink-0 hover:border-gold">Open the page</a>
                </div>
                <p v-if="l.about" class="text-sm text-zinc-700 mt-2 break-words">{{ l.about }}</p>
                <p v-if="l.contact" class="text-sm mt-2">Their published business contact: <strong>{{ l.contact }}</strong></p>

                <div class="bg-cream border-l-2 border-gold px-3 py-2 mt-3 text-sm">
                    <p class="text-xs text-zinc-500 mb-1">A first line you could send — change it to sound like you</p>
                    <p class="whitespace-pre-line break-words">{{ l.opener }}</p>
                </div>

                <div class="flex flex-wrap items-center gap-2 mt-3 text-sm">
                    <button class="border border-zinc-300 px-3 py-2" @click="copy(l)">{{ copied === l.id ? 'Copied' : 'Copy the line' }}</button>
                    <a v-if="wa(l)" :href="wa(l)" target="_blank" rel="noopener noreferrer" class="bg-gold text-white px-3 py-2">Open in my WhatsApp</a>
                    <select class="border border-zinc-300 px-2 py-2 bg-white" :value="l.status" @change="mark(l, $event.target.value)">
                        <option value="new">To start</option>
                        <option value="contacted">Written to</option>
                        <option value="replied">Talking</option>
                        <option value="dropped">Left</option>
                    </select>
                    <button class="text-zinc-500 underline ml-auto" @click="remove(l)">Remove</button>
                </div>
            </li>
        </ul>
    </div>
</template>
