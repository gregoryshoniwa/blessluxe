<script>
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import QuickPager from './QuickPager.vue';
import { Pencil, Trash2, Rocket, LoaderCircle, Send, TriangleAlert, ExternalLink, Inbox } from 'lucide-vue-next';

/**
 * Quick process → Series → Drafts: every draft series waiting for a person (saved as a draft in the
 * form, forwarded to the Telegram bot, or drafted by the War Room), as cards to look over. Each says
 * what it still needs; Publish opens its series in one press, Check opens it in the Quick form to
 * change anything first, Delete throws it away with its photos.
 */
export default {
    name: 'QuickDraftsPanel',
    components: { QuickPager, Pencil, Trash2, Rocket, LoaderCircle, Send, TriangleAlert, ExternalLink, Inbox },
    props: {
        // Where the drafts live: the shop's (admin), or an affiliate's own (My pieces).
        api: { type: String, default: '/api/admin/quick/drafts' },
        seller: { type: Boolean, default: false },
    },
    emits: ['edit', 'count'],
    data() {
        return { drafts: [], total: 0, page: 1, lastPage: 1, per: 25, loading: true, busy: null, photo: {} };
    },
    mounted() { this.load(1); },
    methods: {
        async load(page = 1) {
            this.loading = true;
            try {
                const r = await api.get(`${this.api}?page=${page}&per=${this.per}`);
                Object.assign(this, { drafts: r.drafts, total: r.total, page: r.page, lastPage: r.last_page });
                this.$emit('count', r.total);
            } catch { toast('Could not load the drafts.', { tone: 'error' }); }
            finally { this.loading = false; }
        },
        setPer(n) { this.per = n; this.load(1); },
        money(c) { return c ? '$' + (c / 100).toFixed(2) : '—'; },
        margin(d) { return d.cost && d.price ? Math.round((d.price / d.cost - 1) * 100) + '%' : ''; },
        ago(iso) {
            const m = Math.round((Date.now() - new Date(iso)) / 60000);
            if (m < 1) return 'just now';
            if (m < 60) return `${m} min ago`;
            if (m < 1440) return `${Math.round(m / 60)} h ago`;
            return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' });
        },
        runLabel(run) { return run.length > 1 ? `${run[0]}–${run[run.length - 1]}` : run[0]; },
        async publish(d) {
            const n = d.runs.length;
            const ok = await confirmDialog({
                title: `Publish “${d.title}”?`,
                body: `${n === 1 ? 'One series opens' : `${n} series open`} (${d.runs.map(this.runLabel).join(' · ')}) at ${this.money(d.price)} a piece and go on the shop now. ${this.seller ? 'They show in your shop.' : 'New series follow the Telegram pace.'}`,
                confirmLabel: n === 1 ? 'Publish series' : `Publish ${n} series`,
            });
            if (!ok) return;
            this.busy = d.id;
            try {
                const r = await api.post(`${this.api}/${d.id}/publish`);
                toast(`Published — ${r.codes.length === 1 ? 'series ' + r.codes[0] : r.codes.length + ' series'} open at ${this.money(r.price)}`);
                this.drafts = this.drafts.filter((x) => x.id !== d.id);
                this.total -= 1; this.$emit('count', this.total);
            } catch (e) { toast(e.message || 'Could not publish it.', { tone: 'error' }); }
            finally { this.busy = null; }
        },
        async remove(d) {
            if (!(await confirmDialog({ title: `Delete “${d.title}”?`, body: 'The draft and its photos are thrown away. Nothing on the shop is touched.', confirmLabel: 'Delete draft', tone: 'danger' }))) return;
            this.busy = d.id;
            try {
                await api.del(`${this.api}/${d.id}`);
                this.drafts = this.drafts.filter((x) => x.id !== d.id);
                this.total -= 1; this.$emit('count', this.total);
            } catch (e) { toast(e.message || 'Could not delete it.', { tone: 'error' }); }
            finally { this.busy = null; }
        },
    },
};
</script>

<template>
    <div>
        <div v-if="loading && !drafts.length" class="grid gap-3 md:grid-cols-2 2xl:grid-cols-3">
            <div v-for="i in 3" :key="i" class="h-56 bg-white border border-zinc-200 animate-pulse"></div>
        </div>

        <div v-else-if="!drafts.length" class="bg-white border border-zinc-200 p-10 text-center">
            <Inbox class="w-8 h-8 mx-auto text-zinc-300 mb-3" />
            <p class="text-sm font-medium">No drafts waiting</p>
            <p class="text-xs text-zinc-500 mt-1">Forward a supplier's post to the Telegram bot, or save a series as a draft, and it lands here to check and publish.</p>
        </div>

        <template v-else>
            <p class="text-xs text-zinc-500 mb-3">{{ total }} draft{{ total === 1 ? '' : 's' }} waiting. Nothing here is on the shop until you publish it — check the name, price and sizes the reader found.</p>
            <div :class="['grid gap-3 md:grid-cols-2 2xl:grid-cols-3', loading && 'opacity-60']">
                <article v-for="d in drafts" :key="d.id" class="bg-white border border-zinc-200 flex flex-col">
                    <div class="flex gap-3 p-3">
                        <!-- The photos: the big one and the rest to flick through. -->
                        <div class="w-32 flex-shrink-0">
                            <div class="aspect-[3/4] bg-zinc-100 border border-zinc-200 overflow-hidden">
                                <img v-if="d.photos.length" :src="d.photos[photo[d.id] || 0]" alt="" class="w-full h-full object-cover object-top" />
                            </div>
                            <div v-if="d.photos.length > 1" class="flex gap-1 mt-1 flex-wrap">
                                <button v-for="(u, i) in d.photos" :key="u" type="button" @click="photo[d.id] = i" :aria-label="`Photo ${i + 1}`"
                                    :class="['w-7 h-9 border overflow-hidden', (photo[d.id] || 0) === i ? 'border-gold' : 'border-zinc-200']">
                                    <img :src="u" alt="" class="w-full h-full object-cover object-top" />
                                </button>
                            </div>
                        </div>

                        <div class="min-w-0 flex-1 space-y-1.5">
                            <p v-if="d.source" class="inline-flex items-center gap-1 text-[10px] tracking-wider uppercase text-sky-700"><Send class="w-3 h-3" /> {{ d.source }}</p>
                            <h3 class="text-sm font-semibold leading-snug">{{ d.title }}</h3>
                            <p class="text-xs text-zinc-500">{{ d.supplier || 'No supplier' }}<template v-if="d.origin"> · {{ d.origin }}</template><template v-if="d.reference"> · ref {{ d.reference }}</template> · {{ ago(d.created_at) }}</p>
                            <p class="text-sm">
                                <span class="text-zinc-500">Cost {{ money(d.cost) }} →</span>
                                <strong class="ml-1">{{ money(d.price) }}</strong>
                                <span v-if="margin(d)" class="text-xs text-zinc-500 ml-1">({{ margin(d) }})</span>
                            </p>
                            <p class="text-xs text-zinc-500">{{ d.shipping ? `Shipping ${money(d.shipping)} added at checkout` : 'Shipping paid on collection (no weight yet)' }}</p>
                            <div class="flex flex-wrap gap-1">
                                <span v-for="(run, i) in d.runs" :key="i" class="border border-zinc-300 px-1.5 py-0.5 text-[11px]">
                                    Sizes {{ run.join(' · ') }}
                                </span>
                            </div>
                            <p v-if="d.colours.length" class="text-xs text-zinc-600">Colours: {{ d.colours.join(', ') }}</p>
                            <p class="text-xs text-zinc-600">{{ d.catalogues.length ? 'Filed in ' + d.catalogues.join(', ') : 'Not filed in a category yet' }}</p>
                        </div>
                    </div>

                    <p v-if="d.description" class="px-3 text-xs text-zinc-600 line-clamp-2">{{ d.description }}</p>
                    <p v-if="d.missing.length" class="mx-3 mt-2 px-2 py-1.5 bg-amber-50 border border-amber-200 text-xs text-amber-900 inline-flex items-start gap-1.5">
                        <TriangleAlert class="w-3.5 h-3.5 mt-px flex-shrink-0" /> Still needs {{ d.missing.join(', ') }} — open it to add.
                    </p>

                    <div class="mt-auto p-3 pt-3 flex flex-wrap items-center gap-2 border-t border-zinc-100 mt-3">
                        <button @click="publish(d)" :disabled="busy === d.id || d.missing.length > 0" :title="d.missing.length ? 'Open it and add what is missing first' : ''"
                            class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-[0.2em] uppercase hover:bg-gold-dark disabled:opacity-40 inline-flex items-center gap-1.5">
                            <LoaderCircle v-if="busy === d.id" class="w-3.5 h-3.5 animate-spin" /><Rocket v-else class="w-3.5 h-3.5" /> Publish
                        </button>
                        <button @click="$emit('edit', d.id)" class="border border-zinc-300 px-3 py-2 text-xs font-medium hover:border-zinc-500 inline-flex items-center gap-1.5">
                            <Pencil class="w-3.5 h-3.5" /> Check &amp; edit
                        </button>
                        <router-link v-if="!seller" :to="`/admin/products/${d.id}`" class="text-xs text-zinc-500 underline inline-flex items-center gap-1 hover:text-black"><ExternalLink class="w-3 h-3" /> Full editor</router-link>
                        <button @click="remove(d)" :disabled="busy === d.id" class="ml-auto w-9 h-9 inline-flex items-center justify-center text-zinc-400 hover:text-red-600 disabled:opacity-40" title="Delete the draft" aria-label="Delete the draft">
                            <Trash2 class="w-4 h-4" />
                        </button>
                    </div>
                </article>
            </div>
            <div class="mt-3 bg-white border border-zinc-200">
                <QuickPager :page="page" :last-page="lastPage" :total="total" :from="(page - 1) * per + 1" :to="Math.min(page * per, total)" :per="per" @page="load" @per="setPer" />
            </div>
        </template>
    </div>
</template>
