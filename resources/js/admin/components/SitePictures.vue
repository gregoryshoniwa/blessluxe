<script>
/**
 * Make a picture with AI, or reuse one made before — for a home tile (3:4) or
 * a hero slide (16:9).
 *
 * Every render costs money, so: nothing is made until the button is pressed,
 * the button says the price, and every render is kept in the library below —
 * whether or not it's used — so the same picture can go on another tile or
 * slide without paying twice. Choosing one only emits `pick`; the page that
 * opened this decides what "use" means.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import IconButton from './IconButton.vue';
import { Sparkles, Trash2, X, Check, Lightbulb } from 'lucide-vue-next';

export default {
    name: 'SitePictures',
    components: { IconButton, Sparkles, Trash2, X, Check, Lightbulb },
    props: {
        shape:      { type: String, default: '3:4' },      // what this place needs
        suggestion: { type: String, default: '' },         // a starting description staff can change
        forLabel:   { type: String, default: '' },         // "the Women tile", "this slide"
        tileKey:    { type: String, default: '' },         // which tile, so ideas are written from what is in that section
        busy:       { type: Boolean, default: false },     // the parent is saving a pick
    },
    emits: ['pick', 'close'],
    data() {
        return {
            prompt: this.suggestion,
            making: false,
            error: '',
            pictures: [],
            hasMore: false,
            loading: true,
            estimate: 0,
            spent: 0,
            ready: true,
            everyShape: false,      // also show pictures made for the other shape
            ideas: [],              // descriptions the AI wrote to choose from
            ideasNote: '',
            thinking: false,
            trends: false,          // look at what is in fashion online first
        };
    },
    computed: {
        price() { return this.estimate ? `about $${this.estimate.toFixed(2)}` : ''; },
        other() { return this.shape === '3:4' ? 'hero slides' : 'tiles'; },
    },
    watch: { everyShape() { this.load(); } },
    mounted() { this.load(); },
    methods: {
        async load(more = false) {
            this.loading = true;
            try {
                const q = new URLSearchParams();
                if (!this.everyShape) q.set('shape', this.shape);
                if (more && this.pictures.length) q.set('before', this.pictures.at(-1).id);
                const d = await api.get(`/api/admin/site-pictures?${q}`);
                this.pictures = more ? [...this.pictures, ...d.pictures] : d.pictures;
                this.hasMore = d.has_more;
                this.estimate = d.estimate;
                this.spent = d.spent;
                this.ready = d.ready;
            } catch { this.error = 'Could not load the pictures made before.'; }
            finally { this.loading = false; }
        },
        /** Words only — nothing is rendered. Staff pick one, change it if they like, then press Make. */
        async writeIdeas() {
            if (this.thinking) return;
            this.thinking = true; this.error = '';
            try {
                const d = await api.post('/api/admin/site-pictures/ideas', { shape: this.shape, key: this.tileKey || null, trends: this.trends });
                this.ideas = d.ideas;
                const from = d.based_on ? `from ${d.based_on} piece${d.based_on === 1 ? '' : 's'} in this section` : 'from what this section is for (it has no pieces yet)';
                const web = this.trends ? (d.searched ? ` and ${d.searched} search${d.searched === 1 ? '' : 'es'} of what is in fashion now` : ' — it did not search online this time') : '';
                this.ideasNote = `Written ${from}${web}. Cost $${d.cost.toFixed(4)}.`;
            } catch (e) { this.error = e?.payload?.error || 'The ideas could not be written.'; }
            finally { this.thinking = false; }
        },
        async make() {
            if (this.making || this.prompt.trim().length < 10) return;
            this.making = true; this.error = '';
            try {
                const d = await api.post('/api/admin/site-pictures', { prompt: this.prompt, shape: this.shape });
                this.pictures = [d.picture, ...this.pictures];
                this.spent = Math.round((this.spent + d.picture.cost) * 100) / 100;
                toast(`Picture made — it cost $${d.picture.cost.toFixed(3)}. Press Use to put it on ${this.forLabel || 'the page'}.`);
            } catch (e) {
                this.error = e?.payload?.error || (e?.payload?.errors && Object.values(e.payload.errors)[0]?.[0]) || 'The picture could not be made.';
            } finally { this.making = false; }
        },
        async remove(p) {
            if (!(await confirmDialog({ title: 'Delete this picture?', body: 'It leaves the library for good. What it cost is not refunded.', confirmLabel: 'Delete', tone: 'danger' }))) return;
            try {
                await api.del(`/api/admin/site-pictures/${p.id}`);
                this.pictures = this.pictures.filter((x) => x.id !== p.id);
            } catch (e) { toast(e?.payload?.error || 'Could not delete that.', { tone: 'error' }); }
        },
        day(iso) { return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
    },
};
</script>

<template>
    <div class="border border-gold/40 bg-zinc-50 p-4">
        <div class="flex items-start justify-between gap-3 mb-3">
            <div>
                <p class="text-sm font-semibold inline-flex items-center gap-2"><Sparkles class="w-4 h-4 text-gold" /> AI picture{{ forLabel ? ` for ${forLabel}` : '' }}</p>
                <p class="text-xs text-zinc-500 mt-0.5">Make a new one, or reuse one made before — reusing costs nothing.</p>
            </div>
            <IconButton label="Close" @click="$emit('close')"><X class="w-4 h-4" /></IconButton>
        </div>

        <!-- Make a new one -->
        <label class="text-xs tracking-widest uppercase text-zinc-500 mb-1 block" for="site-picture-prompt">Describe the picture</label>
        <textarea id="site-picture-prompt" v-model="prompt" rows="3" maxlength="1500" :disabled="making"
            placeholder="Who or what is in it, what they wear, where, the light…"
            class="w-full border border-zinc-300 bg-white px-3 py-2 text-sm"></textarea>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2 mt-2">
            <button @click="writeIdeas" :disabled="thinking || !ready" class="border border-gold text-gold-dark px-3 py-2 text-xs font-semibold tracking-widest uppercase hover:bg-gold hover:text-white disabled:opacity-50 inline-flex items-center gap-2">
                <Lightbulb class="w-4 h-4" /> {{ thinking ? 'Writing ideas…' : (ideas.length ? 'Write three more' : 'Write ideas for me') }}
            </button>
            <label class="text-xs text-zinc-600 inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" v-model="trends" class="accent-gold" /> Also look at what's in fashion online now
            </label>
            <span class="text-xs text-zinc-500">Words only — under a cent{{ trends ? ', plus about 1–3¢ for the searches' : '' }}.</span>
        </div>
        <div v-if="ideas.length" class="mt-3 grid gap-2 md:grid-cols-3">
            <button v-for="(idea, i) in ideas" :key="i" @click="prompt = idea" :aria-pressed="prompt === idea"
                :class="['text-left text-sm p-3 border bg-white hover:border-gold', prompt === idea ? 'border-gold ring-1 ring-gold' : 'border-zinc-300']">
                <span class="block text-[10px] tracking-widest uppercase text-zinc-500 mb-1">Idea {{ i + 1 }}{{ prompt === idea ? ' · in the box' : ' · tap to use' }}</span>
                {{ idea }}
            </button>
        </div>
        <p v-if="ideasNote" class="text-xs text-zinc-500 mt-2">{{ ideasNote }}</p>
        <p class="text-xs text-zinc-500 mt-3">
            It is made {{ shape === '3:4' ? 'portrait (3:4) to fit a tile' : 'wide (16:9) to fit the hero' }}, in the shop's own style, with no writing on it.
            These are mood pictures — the clothes in them are invented, not pieces from the shop. People shown are always adults.
        </p>
        <div class="flex flex-wrap items-center gap-3 mt-3">
            <button @click="make" :disabled="making || !ready || prompt.trim().length < 10"
                class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase hover:bg-gold-dark disabled:opacity-50 inline-flex items-center gap-2">
                <Sparkles class="w-4 h-4" /> {{ making ? 'Making it… up to a minute' : `Make picture${price ? ` · ${price}` : ''}` }}
            </button>
            <span v-if="!ready" class="text-xs text-red-600">AI pictures need the Google AI key, which is not set here.</span>
            <span v-else-if="spent" class="text-xs text-zinc-500">${{ spent.toFixed(2) }} spent on these pictures so far</span>
        </div>
        <p v-if="error" class="text-sm text-red-600 mt-2" role="alert">{{ error }}</p>

        <!-- Made before -->
        <div class="flex flex-wrap items-center justify-between gap-2 mt-5 mb-2">
            <p class="text-xs tracking-widest uppercase text-zinc-500">Made before</p>
            <label class="text-xs text-zinc-600 inline-flex items-center gap-2 cursor-pointer">
                <input type="checkbox" v-model="everyShape" class="accent-gold" /> Also show the ones made for {{ other }}
            </label>
        </div>
        <p v-if="loading && !pictures.length" class="text-sm text-zinc-400">Loading…</p>
        <p v-else-if="!pictures.length" class="text-sm text-zinc-500">Nothing yet. Every picture made here is kept and listed, ready to use again.</p>
        <div v-else class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-3">
            <div v-for="p in pictures" :key="p.id" class="bg-white border border-zinc-200">
                <a :href="p.url" target="_blank" rel="noopener" :title="p.prompt" :class="['block bg-zinc-100 overflow-hidden', p.shape === '3:4' ? 'aspect-[3/4]' : 'aspect-video']">
                    <img :src="p.url" :alt="p.prompt" loading="lazy" class="w-full h-full object-cover object-top" />
                </a>
                <div class="p-2">
                    <p class="text-[11px] text-zinc-600 line-clamp-2" :title="p.prompt">{{ p.prompt }}</p>
                    <p class="text-[10px] text-zinc-400 mt-1">{{ day(p.made_at) }} · {{ p.shape }}<span v-if="p.used_on" class="text-emerald-700"> · showing on {{ p.used_on.startsWith('a ') ? p.used_on : `the ${p.used_on}` }}</span></p>
                    <div class="flex items-center justify-between gap-1 mt-1">
                        <button @click="$emit('pick', p)" :disabled="busy" class="text-xs font-semibold text-gold-dark hover:underline disabled:opacity-50 inline-flex items-center gap-1 min-h-9">
                            <Check class="w-3.5 h-3.5" /> Use
                        </button>
                        <button @click="prompt = p.prompt" class="text-xs text-zinc-500 hover:text-black min-h-9" title="Copy this description into the box above to make a variation">Reuse words</button>
                        <IconButton label="Delete from the library" tone="danger" :disabled="!!p.used_on" @click="remove(p)"><Trash2 class="w-4 h-4" /></IconButton>
                    </div>
                </div>
            </div>
        </div>
        <button v-if="hasMore" @click="load(true)" :disabled="loading" class="mt-3 border border-zinc-300 px-4 py-2 text-xs tracking-widest uppercase text-zinc-600 hover:border-zinc-500 disabled:opacity-50">
            {{ loading ? 'Loading…' : 'Show older' }}
        </button>
    </div>
</template>
