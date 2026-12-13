<script>
import { api } from '../../../lib/api.js';
import { toast, confirmDialog } from '../../../lib/dialog.js';
import QuickSeriesForm from '../../../admin/components/QuickSeriesForm.vue';
import QuickDraftsPanel from '../../../admin/components/QuickDraftsPanel.vue';
import { Plus, ArrowLeft, KeyRound, ExternalLink, AlertCircle, Sparkles, Shirt, Users, Send } from 'lucide-vue-next';

/**
 * The dashboard's "My pieces" tab. An affiliate lists their own stock with the same quick form
 * staff use — walked through a step at a time — sees what sold, claims a sale with the buyer's
 * collection reference, and opens an issue for a return or refund. The money rules are the
 * server's (AffiliateOwn).
 *
 * One thing on screen at a time: the list (what needs doing first, then Pieces · Sales · Issues),
 * OR the choice of what to add, OR the form.
 */
export default {
    name: 'OwnPieces',
    components: { QuickSeriesForm, QuickDraftsPanel, Plus, ArrowLeft, KeyRound, ExternalLink, AlertCircle, Sparkles, Shirt, Users, Send },
    emits: ['changed', 'loaded', 'collect'],
    data() {
        return { d: null, adding: '', editing: '', linking: false, waLink: null, choosing: false, view: this.$route?.query?.drafts ? 'drafts' : 'pieces', code: '', claiming: false, claimError: '', issueFor: null, issue: { kind: 'return', note: '' }, sending: false };
    },
    computed: {
        waitingSales() { return (this.d?.sales || []).filter((s) => s.status === 'awaiting_collection'); },
        openIssues() { return (this.d?.issues || []).filter((i) => i.status === 'open').length; },
        views() {
            return [
                { id: 'drafts', name: 'Drafts', count: this.d.drafts || 0 },
                { id: 'pieces', name: 'Pieces', count: this.d.pieces.length },
                { id: 'sales', name: 'Sales', count: this.d.sales.length },
                { id: 'issues', name: 'Issues', count: this.openIssues },
            ];
        },
        /** What pays for the AI helpers, in a sentence. */
        aiNote() {
            const ai = this.d?.ai; if (!ai) return '';
            if (ai.free > 0) return `You have ${ai.free_label} of free AI credit — it is used first.`;
            if (ai.verify_for) return `${ai.verify_for} of free AI credit is waiting — confirm your email to get it.`;
            return ai.credit_on ? `Paid from your store credit (${ai.paid_label}).` : 'Your free AI credit is used up, and topping up is not open yet — the form still works by hand.';
        },
    },
    mounted() { this.load(); },
    methods: {
        async load() {
            try { this.d = await api.get('/api/account/affiliate/own'); } catch { this.d = null; }
            this.$emit('loaded', this.d);
        },
        saved(r) {
            const wasDraft = !!this.editing;
            this.adding = ''; this.editing = '';
            this.view = wasDraft && !r?.published ? 'drafts' : 'pieces';
            this.load(); this.$emit('changed');
        },
        editDraft(id) { this.editing = id; this.$nextTick(() => this.$el?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })); },
        /** Opens Telegram on a one-time link; pressing Start there links it. */
        async linkTelegram() {
            const win = window.open('', '_blank');
            this.linking = true;
            try {
                const r = await api.post('/api/account/affiliate/own/telegram/link');
                if (win) win.location.href = r.url; else window.location.href = r.url;
                window.addEventListener('focus', this.load, { once: true });
            } catch (e) { win?.close(); toast(e.message || 'Could not make the link.', { tone: 'error' }); }
            finally { this.linking = false; }
        },
        /** One-time words to send from their own WhatsApp to the shop's number; sending them links it. */
        async linkWhatsApp() {
            this.linking = true;
            try {
                this.waLink = await api.post('/api/account/affiliate/own/whatsapp/link');
                window.addEventListener('focus', this.load, { once: true });
            } catch (e) { toast(e.payload?.error || e.message || 'Could not make the code.', { tone: 'error' }); }
            finally { this.linking = false; }
        },
        async copyWaWords() {
            try { await navigator.clipboard.writeText(this.waLink.words); toast('Copied — send it to our WhatsApp from your own phone.'); } catch { /* select it by hand */ }
        },
        async unlinkWhatsApp() {
            if (!(await confirmDialog({ title: 'Unlink your WhatsApp?', body: 'Photos you send to our WhatsApp will no longer make drafts. Drafts already saved stay.', confirmLabel: 'Unlink' }))) return;
            try { this.d = await api.del('/api/account/affiliate/own/whatsapp'); this.waLink = null; } catch (e) { toast(e.message || 'Could not unlink.', { tone: 'error' }); }
        },
        async unlinkTelegram() {
            if (!(await confirmDialog({ title: 'Unlink your Telegram?', body: 'Posts you forward to the bot will no longer make drafts. Drafts already saved stay.', confirmLabel: 'Unlink' }))) return;
            try { this.d = await api.del('/api/account/affiliate/own/telegram'); } catch (e) { toast(e.message || 'Could not unlink.', { tone: 'error' }); }
        },
        start(kind) { this.choosing = false; this.adding = kind; this.$nextTick(() => this.$el?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })); },
        /** Leaving the form throws away what was typed — ask first. */
        async leave() {
            if (await confirmDialog({ title: 'Leave without saving?', body: 'What you have filled in will be lost.', confirmLabel: 'Leave', cancelLabel: 'Keep going' })) { this.adding = ''; this.editing = ''; }
        },
        async claim() {
            if (!this.code.trim() || this.claiming) return;
            this.claiming = true; this.claimError = '';
            try {
                const r = await api.post('/api/account/affiliate/own/claim', { code: this.code });
                this.d = r; this.code = ''; this.$emit('loaded', r);
                toast(`${r.sale.amount} added to what we owe you`);
                this.$emit('changed');
            } catch (e) { this.claimError = e.message; }
            finally { this.claiming = false; }
        },
        async setStatus(p, status) {
            try { this.d = await api.put('/api/account/affiliate/own/pieces/' + p.id, { status }); this.$emit('changed'); } catch (e) { toast(e.message); }
        },
        openIssue(sale) { this.issueFor = sale || {}; this.issue = { kind: sale ? 'return' : 'other', note: '' }; },
        async sendIssue() {
            if (this.issue.note.trim().length < 5 || this.sending) return;
            this.sending = true;
            try {
                this.d = await api.post('/api/account/affiliate/own/issues', { sale_id: this.issueFor.id || null, kind: this.issue.kind, note: this.issue.note });
                this.issueFor = null; this.view = 'issues'; this.$emit('loaded', this.d);
                toast('Issue opened — we will follow it up');
            } catch (e) { toast(e.message); }
            finally { this.sending = false; }
        },
        saleWords(s) {
            if (s.held) return 'On hold — issue open';
            return { awaiting_collection: 'Waiting for the hand-over', awaiting_fill: 'Waiting for the series to fill', earned: 'Added to your earnings', refunded: 'Refunded to the buyer' }[s.status] || s.status;
        },
        date(v) { return new Date(v).toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); },
    },
};
</script>

<template>
    <section v-if="d && d.enabled" class="scroll-mt-32">
        <!-- ── Adding: the form, one step at a time ── -->
        <div v-if="adding || editing">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <button @click="leave" class="inline-flex items-center gap-2 text-xs tracking-widest uppercase min-h-11 text-black/70 hover:text-black"><ArrowLeft class="w-4 h-4" /> My pieces</button>
                <h2 class="font-display text-sm tracking-widest uppercase">{{ editing ? 'Check your draft' : adding === 'series' ? 'New series' : 'New piece' }}</h2>
            </div>
            <QuickSeriesForm :key="editing || adding" :mode="editing ? 'series' : adding" :edit-id="editing" api="/api/account/affiliate/own/quick" seller stepper
                :ai-price="d.ai.price_label" :ai-note="aiNote" @saved="saved" @ai="load" />
        </div>

        <!-- ── What are you adding? ── -->
        <div v-else-if="choosing" class="bg-white border border-gold/15 p-5 md:p-8">
            <button @click="choosing = false" class="inline-flex items-center gap-2 text-xs tracking-widest uppercase min-h-11 text-black/70 hover:text-black"><ArrowLeft class="w-4 h-4" /> My pieces</button>
            <h2 class="font-display text-xl tracking-widest uppercase mt-2">What are you adding?</h2>
            <div class="grid sm:grid-cols-2 gap-4 mt-5">
                <button @click="start('product')" class="text-left border border-black/15 p-5 hover:border-gold hover:bg-gold/5 transition-colors">
                    <Shirt class="w-6 h-6 text-gold" />
                    <span class="block font-display tracking-widest uppercase mt-3">A piece</span>
                    <span class="block text-sm text-black/60 mt-1">Sold one at a time. Stock you already have in Zimbabwe, or something you bring in when it is ordered.</span>
                </button>
                <button @click="start('series')" class="text-left border border-black/15 p-5 hover:border-gold hover:bg-gold/5 transition-colors">
                    <Users class="w-6 h-6 text-gold" />
                    <span class="block font-display tracking-widest uppercase mt-3">A series</span>
                    <span class="block text-sm text-black/60 mt-1">A group buy: your supplier sells a whole size run, each buyer holds one size, pays once every size is taken and the series is approved, and you order when every size is paid.</span>
                </button>
            </div>
            <p class="text-xs text-black/55 mt-5 inline-flex items-start gap-2"><Sparkles class="w-4 h-4 text-gold shrink-0" />
                <span>Five short steps. Have a screenshot of your supplier's post? The AI can fill most of it in for {{ d.ai.price_label }}. {{ aiNote }}</span></p>
        </div>

        <!-- ── The list ── -->
        <div v-else>
            <header class="flex items-start justify-between gap-3 flex-wrap mb-4">
                <div class="min-w-0">
                    <h2 class="font-display text-lg tracking-widest uppercase">Your own pieces</h2>
                    <p class="text-xs text-black/55 mt-0.5 max-w-xl">Stock you have or bring in yourself. It shows in your shop only, BLESSLUXE takes the payment, and the whole price is paid to you.</p>
                </div>
                <button @click="choosing = true" class="bg-gold text-white px-5 min-h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2 w-full sm:w-auto justify-center"><Plus class="w-4 h-4" /> Add a piece or series</button>
            </header>

            <!-- Forward a supplier's post to the bot → a draft of their own piece. -->
            <div v-if="d.telegram && d.telegram.bot" class="bg-white border border-gold/15 p-4 mb-4 flex flex-wrap items-center gap-3">
                <Send class="w-5 h-5 text-sky-600 shrink-0" />
                <p class="flex-1 min-w-[14rem] text-sm text-black/70">
                    <template v-if="d.telegram.linked">Your Telegram is linked. Forward a supplier's post (photos and caption) to <strong class="text-black">@{{ d.telegram.bot }}</strong> and it waits under <button @click="view = 'drafts'" class="underline text-gold-dark">Drafts</button> for you to check and publish. Each post read costs {{ d.ai.price_label }}.</template>
                    <template v-else><strong class="text-black">List from Telegram.</strong> Link your Telegram, then forward a supplier's post to our bot — the AI reads the photos, price and sizes and saves a draft here for you to check. {{ d.ai.price_label }} a post.</template>
                </p>
                <button v-if="d.telegram.linked" @click="unlinkTelegram" class="text-xs underline text-black/50 hover:text-red-600 min-h-11">Unlink</button>
                <button v-else @click="linkTelegram" :disabled="linking" class="border border-gold text-gold-dark px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-gold/5 disabled:opacity-50">Link my Telegram</button>
            </div>

            <!-- The same on WhatsApp: forward a supplier's post to the shop's number from their own phone. -->
            <div v-if="d.whatsapp && d.whatsapp.on" class="bg-white border border-gold/15 p-4 mb-4 flex flex-wrap items-center gap-3">
                <Send class="w-5 h-5 text-emerald-600 shrink-0" />
                <div class="flex-1 min-w-[14rem] text-sm text-black/70">
                    <p v-if="d.whatsapp.linked">Your WhatsApp <strong class="text-black">{{ d.whatsapp.linked }}</strong> is linked. Forward a supplier's post to our WhatsApp — the photos first, then the price and sizes — and it waits under <button @click="view = 'drafts'" class="underline text-gold-dark">Drafts</button> for you to check and publish. Each post read costs {{ d.ai.price_label }}.</p>
                    <p v-else><strong class="text-black">List from WhatsApp.</strong> Link your WhatsApp, then forward a supplier's post to our number — the AI reads the photos, price and sizes and saves a draft here for you to check. {{ d.ai.price_label }} a post.</p>
                    <div v-if="waLink && !d.whatsapp.linked" class="mt-2 border border-emerald-200 bg-emerald-50 px-3 py-2 text-emerald-900 text-xs">
                        Send this to our WhatsApp from your own phone within 30 minutes:
                        <span class="block font-mono text-black my-1 break-words">{{ waLink.words }}</span>
                        <a v-if="waLink.url" :href="waLink.url" target="_blank" rel="noopener noreferrer" class="underline mr-3">Open WhatsApp with it typed</a>
                        <button @click="copyWaWords" class="underline">Copy</button>
                    </div>
                </div>
                <button v-if="d.whatsapp.linked" @click="unlinkWhatsApp" class="text-xs underline text-black/50 hover:text-red-600 min-h-11">Unlink</button>
                <button v-else @click="linkWhatsApp" :disabled="linking" class="border border-gold text-gold-dark px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-gold/5 disabled:opacity-50">Link my WhatsApp</button>
            </div>

            <!-- First: what needs doing. The hand-over is the only thing that pays out a local sale. -->
            <div v-if="waitingSales.length" class="border border-gold/40 bg-gold/5 p-4 mb-4">
                <p class="text-sm"><strong>{{ d.waiting.collection }}</strong> is waiting on {{ d.waiting.collection_count }} hand-over{{ d.waiting.collection_count === 1 ? '' : 's' }}.
                    When the buyer comes for the piece, ask for the collection reference on their order and enter it under Collect — you will see the piece and its size before you confirm.</p>
                <button @click="$emit('collect')" class="mt-3 bg-gold text-white px-6 h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2 w-full sm:w-auto justify-center"><KeyRound class="w-4 h-4" /> Enter a reference</button>
                <ul class="mt-3 space-y-1 text-xs text-black/70">
                    <li v-for="s in waitingSales" :key="s.id">{{ s.quantity }} × {{ s.title }} · {{ s.amount }}<template v-if="s.buyer && (s.buyer.name || s.buyer.phone)"> — hand over to {{ s.buyer.name || 'the buyer' }}<template v-if="s.buyer.phone"> · <a :href="'tel:' + s.buyer.phone" class="underline">{{ s.buyer.phone }}</a></template></template></li>
                </ul>
            </div>

            <!-- Nothing yet: say how it works, once. -->
            <div v-if="!d.pieces.length && !d.sales.length && !d.drafts" class="bg-white border border-gold/15 p-6 md:p-10 text-center">
                <p class="font-display text-lg tracking-widest uppercase">Sell your own stock here</p>
                <ol class="mt-4 grid sm:grid-cols-3 gap-4 text-sm text-black/65 text-left max-w-3xl mx-auto">
                    <li><strong class="block text-black">1 · List it</strong>Photos, a price and the sizes — five short steps, or let the AI read your supplier's post.</li>
                    <li><strong class="block text-black">2 · Share your shop</strong>It shows in your shop only. Buyers pay at the BLESSLUXE checkout.</li>
                    <li><strong class="block text-black">3 · Get paid</strong>The whole price is yours — on payment for an import, or when you enter the buyer's collection reference.</li>
                </ol>
                <button @click="choosing = true" class="mt-6 bg-gold text-white px-8 min-h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2"><Plus class="w-4 h-4" /> Add your first piece</button>
                <p v-if="d.ai.free > 0" class="mt-3 text-xs text-gold-dark">You have {{ d.ai.free_label }} of free AI credit to fill listings in with.</p>
            </div>

            <div v-else class="bg-white border border-gold/15">
                <nav class="scroll-strip border-b border-gold/15" aria-label="Your own pieces">
                    <button v-for="v in views" :key="v.id" @click="view = v.id" :aria-current="view === v.id ? 'page' : null"
                        :class="['px-4 min-h-11 text-[11px] tracking-widest uppercase whitespace-nowrap border-b-2 -mb-px', view === v.id ? 'border-gold text-gold-dark' : 'border-transparent text-black/50 hover:text-black/80']">
                        {{ v.name }}<span v-if="v.count" :class="['ml-1.5 tabular-nums', v.id === 'issues' ? 'text-amber-700' : 'text-black/40']">{{ v.count }}</span>
                    </button>
                </nav>

                <!-- Drafts: forwarded to the bot, or saved as a draft — nothing on sale until published. -->
                <div v-if="view === 'drafts'" class="p-3">
                    <QuickDraftsPanel api="/api/account/affiliate/own/drafts" seller @edit="editDraft" @count="d.drafts = $event" />
                </div>

                <!-- What they listed -->
                <template v-else-if="view === 'pieces'">
                    <p v-if="!d.pieces.length" class="px-5 py-8 text-sm text-black/50 text-center">Nothing listed at the moment.</p>
                    <ul v-else class="divide-y divide-gold/10">
                        <li v-for="p in d.pieces" :key="p.id" class="px-4 sm:px-5 py-3 flex items-center gap-3 flex-wrap sm:flex-nowrap">
                            <img v-if="p.thumbnail" :src="p.thumbnail" alt="" class="w-12 h-16 object-cover object-top shrink-0" />
                            <div class="min-w-0 flex-1">
                                <p class="text-sm truncate">{{ p.title }}</p>
                                <p class="text-xs text-black/55">{{ p.price }} · {{ p.series ? 'Series' : 'Single piece' }} · {{ p.where === 'import' ? 'Import' : 'In Zimbabwe' }} · {{ p.sold }} sold
                                    <span v-if="p.status !== 'published'" class="text-amber-700"> · Not on sale</span></p>
                            </div>
                            <a v-if="p.link && p.status === 'published'" :href="p.link" target="_blank" aria-label="Open it in the shop" class="w-11 h-11 flex items-center justify-center text-black/50 hover:text-gold shrink-0"><ExternalLink class="w-4 h-4" /></a>
                            <button v-if="p.status === 'published'" @click="setStatus(p, 'draft')" class="text-xs underline text-black/60 hover:text-black shrink-0 min-h-11">Take off sale</button>
                            <button v-else @click="setStatus(p, 'published')" class="text-xs underline text-gold-dark shrink-0 min-h-11">Put on sale</button>
                        </li>
                    </ul>
                </template>

                <!-- What sold -->
                <template v-else-if="view === 'sales'">
                    <p v-if="!d.sales.length" class="px-5 py-8 text-sm text-black/50 text-center">No sales of your own pieces yet. Share your shop link to get the first.</p>
                    <ul v-else class="divide-y divide-gold/10">
                        <li v-for="s in d.sales" :key="s.id" class="px-4 sm:px-5 py-3 flex items-start gap-3 flex-wrap">
                            <div class="min-w-0 flex-1 basis-48">
                                <p class="text-sm">{{ s.quantity }} × {{ s.title }}</p>
                                <p class="text-xs text-black/45">Order …{{ s.order }} · {{ date(s.created_at) }}</p>
                                <p class="text-xs mt-1" :class="s.held ? 'text-amber-700' : s.status === 'earned' ? 'text-emerald-700' : 'text-black/60'">{{ saleWords(s) }}</p>
                            </div>
                            <p class="font-semibold whitespace-nowrap">{{ s.amount }}</p>
                            <button v-if="!s.held && s.status !== 'refunded'" @click="openIssue(s)" class="text-xs underline text-black/60 hover:text-black whitespace-nowrap min-h-11">Return or refund</button>
                        </li>
                    </ul>
                    <p v-if="d.sales.length" class="px-5 py-3 text-xs text-black/55 border-t border-gold/10">Earnings are paid out with the rest of your balance. Tell us where to pay — an EcoCash number or a bank account — under <strong>Getting paid</strong>.</p>
                </template>

                <!-- Issues -->
                <template v-else>
                    <div class="px-5 py-4">
                        <p v-if="!d.issues.length" class="text-sm text-black/50 text-center py-4">No issues. If a buyer returns a piece or should be refunded, open one from the sale.</p>
                        <ul v-else class="space-y-3">
                            <li v-for="i in d.issues" :key="i.id" class="text-sm flex gap-2">
                                <AlertCircle :class="['w-4 h-4 mt-0.5 shrink-0', i.status === 'open' ? 'text-amber-600' : 'text-black/30']" />
                                <span><span class="capitalize font-medium">{{ i.kind }}</span> · {{ i.status === 'open' ? 'Open' : 'Closed' }} · {{ date(i.created_at) }} — {{ i.note }}
                                    <span v-if="i.resolution" class="block text-xs text-black/55">BLESSLUXE: {{ i.resolution }}</span></span>
                            </li>
                        </ul>
                        <button @click="openIssue(null)" class="mt-4 text-xs underline text-black/60 hover:text-black min-h-11">Something else to tell us about?</button>
                    </div>
                </template>
            </div>
        </div>

        <!-- Opening an issue -->
        <div v-if="issueFor" class="fixed inset-0 z-[70] bg-black/50 flex items-end sm:items-center justify-center" @click.self="issueFor = null">
            <form @submit.prevent="sendIssue" class="bg-white w-full sm:max-w-md p-5" role="dialog" aria-modal="true" aria-label="Open an issue">
                <h3 class="font-display tracking-widest uppercase">Return or refund</h3>
                <p v-if="issueFor.title" class="text-xs text-black/55 mt-1">{{ issueFor.quantity }} × {{ issueFor.title }} · {{ issueFor.amount }}</p>
                <p class="text-xs text-black/55 mt-2">BLESSLUXE sold this piece, so BLESSLUXE refunds the buyer. Tell us what happened; the sale is held until we close the issue.</p>
                <select v-model="issue.kind" class="mt-3 w-full border border-black/20 px-3 h-11 text-sm bg-white">
                    <option value="return">The buyer is returning it</option>
                    <option value="refund">The buyer should be refunded</option>
                    <option value="other">Something else</option>
                </select>
                <textarea v-model="issue.note" rows="4" maxlength="2000" placeholder="What happened?" class="mt-2 w-full border border-black/20 px-3 py-2 text-sm"></textarea>
                <div class="mt-3 flex justify-end gap-2">
                    <button type="button" @click="issueFor = null" class="border border-black px-5 h-11 text-xs tracking-widest uppercase">Cancel</button>
                    <button :disabled="sending || issue.note.trim().length < 5" class="bg-gold text-white px-6 h-11 text-xs tracking-widest uppercase disabled:opacity-40">{{ sending ? 'Sending…' : 'Open the issue' }}</button>
                </div>
            </form>
        </div>
    </section>
</template>
