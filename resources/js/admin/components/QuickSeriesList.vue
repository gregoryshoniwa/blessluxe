<script>
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import IconButton from './IconButton.vue';
import QuickSeriesForm from './QuickSeriesForm.vue';
import QuickPager from './QuickPager.vue';
import QuickDraftsPanel from './QuickDraftsPanel.vue';
import { Plus, Copy, CopyPlus, Check, ExternalLink, Pencil, Ban, ArrowLeft, Search, MessageCircle, Users, X, Phone, LoaderCircle, Send } from 'lucide-vue-next';

// How often new series go up on the Telegram channel by themselves (minutes).
const GAPS = [[30, 'every 30 minutes'], [60, 'every hour'], [120, 'every 2 hours'], [240, 'every 4 hours'], [360, 'every 6 hours'], [720, 'every 12 hours'], [1440, 'once a day']];

const STATUS = {
    open:      ['Open',      'bg-emerald-50 text-emerald-700 border-emerald-200'],
    filled:    ['Filled',    'bg-gold/10 text-gold-dark border-gold/30'],
    closed:    ['Closed',    'bg-zinc-100 text-zinc-600 border-zinc-200'],
    cancelled: ['Cancelled', 'bg-red-50 text-red-700 border-red-200'],
};

// Where an OPEN series is on the hold → approve → pay road (App\Services\SeriesHolds).
const PHASE = {
    collecting: ['Taking holds',     'bg-emerald-50 text-emerald-700 border-emerald-200'],
    checking:   ['Ask the supplier', 'bg-amber-100 text-amber-900 border-amber-300'],
    paying:     ['Being paid',       'bg-sky-50 text-sky-800 border-sky-200'],
};

/**
 * Quick process → Series: every series in a compact table, newest first, and
 * "Add series" top right. The form opens in place; after publishing you land
 * back here with the new rows marked.
 *
 * HOLD FIRST, PAY LAST: buyers hold sizes without paying. When every size is
 * held the row says "Ask the supplier" — staff open the holders panel, check the
 * run is still there, and Approve (everyone is then asked to pay) or cancel
 * (nobody paid, so there is nothing to give back).
 */
export default {
    name: 'QuickSeriesList',
    components: { IconButton, QuickSeriesForm, QuickPager, QuickDraftsPanel, Plus, Copy, CopyPlus, Check, ExternalLink, Pencil, Ban, ArrowLeft, Search, MessageCircle, Users, X, Phone, LoaderCircle, Send },
    data() {
        return {
            rows: [], page: 1, lastPage: 1, total: 0, from: null, to: null, per: 10,
            q: '', status: '', heading: '', origin: '',
            headings: [], origins: [],
            loading: true, fresh: [], copied: '', searchTimer: null, statuses: STATUS, phases: PHASE, gaps: GAPS,
            waPost: null, canShare: typeof navigator !== 'undefined' && !!navigator.share,
            board: null, boardBusy: false,       // the holders panel: who holds which size
            telegram: null, telegramBusy: false, telegramRow: null, // the shop's Telegram channel: connected? how many series are up?
            draftCount: null,                 // draft series waiting to be checked and published
            waDrafts: null, waBusy: false, waLink: null, // staff numbers that may forward supplier posts to the shop's WhatsApp
            drafts: null, draftsBusy: false,  // staff whose Telegram may forward supplier posts to the bot to draft a series
        };
    },
    computed: {
        // The form is on screen for a new one, an edit (?edit=PRODUCT) or a duplicate (?copy=PRODUCT).
        editId() { return String(this.$route.query.edit || ''); },
        copyId() { return String(this.$route.query.copy || ''); },
        adding() { return this.$route.query.new === '1' || !!this.editId || !!this.copyId; },
        view() { return this.$route.query.view === 'drafts' ? 'drafts' : 'series'; },
    },
    async mounted() {
        // The bell's "every size is held" link arrives as ?q=CODE.
        if (this.$route.query.q) this.q = String(this.$route.query.q);
        this.load();
        try {
            const o = await api.get('/api/admin/quick/series/options');
            this.headings = o.headings || []; this.origins = o.origins || [];
        } catch { /* the department and origin filters just stay empty */ }
        try { this.telegram = await api.get('/api/admin/quick/telegram'); } catch { /* the strip is simply not drawn */ }
        if (this.telegram?.has_token) this.loadDrafts();
        this.loadWaDrafts();
        try { this.draftCount = (await api.get('/api/admin/quick/drafts?per=5')).total; } catch { /* the count is simply not shown */ }
    },
    beforeUnmount() { window.removeEventListener('focus', this.loadDrafts); },
    methods: {
        async load(page = 1) {
            this.loading = true;
            try {
                const qs = new URLSearchParams({ page, per: this.per, q: this.q, status: this.status, heading: this.heading, origin: this.origin });
                const d = await api.get(`/api/admin/quick/series?${qs}`);
                Object.assign(this, { rows: d.rows, page: d.page, lastPage: d.last_page, total: d.total, from: d.from, to: d.to });
            } catch { toast('Could not load the series.', { tone: 'error' }); }
            finally { this.loading = false; }
        },
        search() { clearTimeout(this.searchTimer); this.searchTimer = setTimeout(() => this.load(1), 300); },
        open(on) { this.$router.push({ query: { ...this.$route.query, new: on ? '1' : undefined, edit: undefined, copy: undefined } }); },
        edit(id) { this.$router.push({ query: { ...this.$route.query, new: undefined, copy: undefined, edit: id } }); },
        duplicate(id) { this.$router.push({ query: { ...this.$route.query, new: undefined, edit: undefined, copy: id } }); },
        onSaved(r) {
            if (r.published && this.view === 'drafts') toast(`Published — ${r.codes.length === 1 ? 'series ' + r.codes[0] : r.codes.length + ' series'} open`);
            this.fresh = r.codes || []; this.open(false); Object.assign(this, { q: '', status: '', heading: '', origin: '' }); this.load(1);
        },
        setView(v) { this.$router.replace({ query: { ...this.$route.query, view: v === 'drafts' ? 'drafts' : undefined } }); },
        setPer(n) { this.per = n; this.load(1); },
        clearFilters() { Object.assign(this, { q: '', status: '', heading: '', origin: '' }); this.load(1); },

        money(c) { return c == null ? '—' : '$' + (c / 100).toFixed(2); },
        margin(r) { return r.cost && r.price ? Math.round((r.price / r.cost - 1) * 100) + '%' : '—'; },
        closes(r) {
            if (!r.expires_at || r.status !== 'open') return '—';
            const days = Math.ceil((new Date(r.expires_at) - Date.now()) / 86400000);
            return days < 0 ? 'Overdue' : days === 0 ? 'Today' : `${days}d`;
        },
        async copy(r) {
            try { await navigator.clipboard.writeText(r.link); this.copied = r.id; setTimeout(() => (this.copied = ''), 1500); toast('Link copied'); }
            catch { toast('Could not copy — open it and copy from the address bar.', { tone: 'error' }); }
        },
        /** The Telegram post's own words and photo, ready for the WhatsApp Channel, a Status or a chat. */
        async whatsapp(r) {
            this.waPost = { row: r, loading: true, text: '', photo: '', file: '' };
            try {
                const d = await api.get(`/api/admin/quick/series/${r.id}/whatsapp`);
                this.waPost = { row: r, loading: false, text: d.text, photo: d.photo, file: d.photo_file };
            } catch (e) { this.waPost = null; toast(e.message || 'Could not write that post.', { tone: 'error' }); }
        },
        async waCopy() {
            try { await navigator.clipboard.writeText(this.waPost.text); toast('Words copied — paste them under the photo'); }
            catch { toast('Could not copy — select the words and copy them.', { tone: 'error' }); }
        },
        waChat() { window.open(`https://wa.me/?text=${encodeURIComponent(this.waPost.text)}`, '_blank', 'noopener'); },
        /** On a phone: hand the photo AND the words to WhatsApp in one go, where the browser can. */
        async waShare() {
            try {
                const blob = await (await fetch(this.waPost.file, { credentials: 'same-origin' })).blob();
                const file = new File([blob], 'blessluxe-series.jpg', { type: 'image/jpeg' });
                if (!navigator.canShare?.({ files: [file] })) throw new Error('no');
                await navigator.clipboard?.writeText(this.waPost.text).catch(() => {});
                await navigator.share({ files: [file], text: this.waPost.text });
            } catch (e) { if (e?.name !== 'AbortError') toast('This browser can\'t share a photo — save the photo and copy the words instead.'); }
        },
        async cancel(r) {
            if (!(await confirmDialog({ title: `Cancel "${r.title}"?`, body: r.paid ? `${r.paid} ${r.paid === 1 ? 'buyer has' : 'buyers have'} paid — they get it back at once as BLESSLUXE credit or a voucher.${r.held ? ` The ${r.held} only holding a size are told it is not going ahead.` : ''}` : (r.held ? `Nobody has paid. The ${r.held} ${r.held === 1 ? 'person' : 'people'} holding a size ${r.held === 1 ? 'is' : 'are'} told it is not going ahead. It comes off the shop.` : 'Nobody has paid yet. It comes off the shop.'), confirmLabel: 'Cancel series', tone: 'danger' }))) return;
            try { await api.post(`/api/admin/series/campaigns/${r.id}/cancel`); toast('Series cancelled'); this.board = null; this.load(this.page); }
            catch { toast('Could not cancel that.', { tone: 'error' }); }
        },
        badge(r) { return (r.status === 'open' && this.phases[r.phase]) || this.statuses[r.status] || [r.status, '']; },
        /** Post the series that are not on the channel yet (a few a press) and bring every post up to date. */
        async telegramSync() {
            this.telegramBusy = true;
            try {
                const r = await api.post('/api/admin/quick/telegram/sync');
                this.telegram = r.status;
                toast(r.error && !r.posted && !r.edited ? r.error : `Telegram: ${r.posted} posted, ${r.edited} updated${r.waiting ? `, ${r.waiting} still to post` : ''}.`, r.failed ? { tone: 'error' } : undefined);
            } catch (e) { toast(e.payload?.error || 'Could not reach Telegram.', { tone: 'error' }); }
            finally { this.telegramBusy = false; }
        },
        telegramLabel(r) {
            if (r.run_no > 1) return 'On Telegram this is part of its first run\'s post';
            if (r.status !== 'open') return 'Only an open series can be posted to Telegram';
            return { posted: 'On Telegram — post it again as a new post', gone: 'Its Telegram post was deleted — post it again', failed: 'Telegram refused it — try again', closed: 'Post to Telegram again' }[r.telegram] || 'Post to Telegram now';
        },
        /** One series, on a press: post it now, or take its post down and put it up again at the foot of the channel. */
        async telegramPost(r) {
            const again = r.telegram === 'posted';
            if (again && !(await confirmDialog({ title: 'Post it again?', body: `"${r.title}" is already on the channel. Its post is taken down and a new one goes up at the foot of the channel — subscribers are notified again.`, confirmLabel: 'Post it again' }))) return;
            this.telegramRow = r.id;
            try {
                const out = await api.post(`/api/admin/quick/series/${r.id}/telegram`);
                r.telegram = 'posted'; this.telegram = { ...this.telegram, ...out.status };
                toast(out.did === 'reposted' ? 'Posted again on Telegram.' : 'Posted to Telegram.');
            } catch (e) { toast(e.payload?.error || 'Telegram did not take the post.', { tone: 'error' }); this.load(this.page); }
            finally { this.telegramRow = null; }
        },
        /** How fast new series go up on the channel. */
        async loadDrafts() {
            try { this.drafts = await api.get('/api/admin/quick/telegram/drafts'); } catch { /* the line is simply not drawn */ }
        },
        async loadWaDrafts() {
            try { this.waDrafts = await api.get('/api/admin/quick/whatsapp/drafts'); } catch { /* the line is simply not drawn */ }
        },
        /** One-time words to send from the staff member's OWN WhatsApp to the shop's number; sending them is the proof. */
        async linkWhatsApp() {
            this.waBusy = true;
            try {
                this.waLink = await api.post('/api/admin/quick/whatsapp/drafts/link');
                window.removeEventListener('focus', this.loadWaDrafts);
                window.addEventListener('focus', this.loadWaDrafts);
            } catch (e) { toast(e.payload?.error || e.message || 'Could not make the code.', 'error'); }
            finally { this.waBusy = false; }
        },
        async copyWaWords() {
            try { await navigator.clipboard.writeText(this.waLink.words); toast('Copied — send it from your own WhatsApp to the shop\'s number.'); } catch { /* select it by hand */ }
        },
        async unlinkWhatsApp(c) {
            if (!(await confirmDialog({ title: 'Unlink this WhatsApp?', body: `Photos sent from ${c.phone} (${c.staff}) will no longer make drafts. Drafts already saved stay.`, confirmLabel: 'Unlink', tone: 'danger' }))) return;
            try { this.waDrafts = await api.del(`/api/admin/quick/whatsapp/drafts/${c.id}`); } catch (e) { toast(e.message || 'Could not unlink.', 'error'); }
        },
        /** Opens Telegram on a one-time link; pressing Start there links it. The list refreshes when this tab is back in front. */
        async linkTelegram() {
            const win = window.open('', '_blank');
            this.draftsBusy = true;
            try {
                const r = await api.post('/api/admin/quick/telegram/drafts/link');
                if (win) win.location.href = r.url; else window.location.href = r.url;
                window.removeEventListener('focus', this.loadDrafts);
                window.addEventListener('focus', this.loadDrafts);
            } catch (e) { win?.close(); toast(e.message || 'Could not make the link.', 'error'); }
            finally { this.draftsBusy = false; }
        },
        async unlinkTelegram(c) {
            if (!(await confirmDialog({ title: 'Unlink this Telegram?', body: `Posts forwarded from ${c.telegram_name || 'this Telegram'} (${c.staff}) will no longer make drafts. Drafts already saved stay.`, confirmLabel: 'Unlink', tone: 'danger' }))) return;
            try { this.drafts = await api.del(`/api/admin/quick/telegram/drafts/${c.id}`); } catch (e) { toast(e.message || 'Could not unlink.', 'error'); }
        },
        async telegramSave() {
            this.telegramBusy = true;
            try { this.telegram = await api.put('/api/admin/quick/telegram', this.telegram.pace); toast('Saved. New series follow that pace; posts already up still update at once.'); }
            catch (e) { toast(e.payload?.message || e.payload?.error || 'Could not save that.', { tone: 'error' }); }
            finally { this.telegramBusy = false; }
        },
        async holders(r) {
            this.board = { row: r, loading: true, slots: [], campaign: null, supplier: null };
            try { Object.assign(this.board, await api.get(`/api/admin/series/campaigns/${r.id}/holds`), { loading: false }); }
            catch { toast('Could not load who holds the sizes.', { tone: 'error' }); this.board = null; }
        },
        when(iso) { return iso ? new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''; },
        wa(phone) { const d = String(phone || '').replace(/\D+/g, '').replace(/^0/, '263'); return d ? `https://wa.me/${d}` : null; },
        /** The supplier said yes: everyone holding a size is asked to pay. */
        async approve() {
            const b = this.board;
            if (!(await confirmDialog({ title: 'The supplier still has this run?', body: `Approving asks everyone holding a size to pay — by email, their bell, and WhatsApp where they asked. They have ${b.campaign.pay_hours} hours; a size not paid for by then opens again. This can't be undone.`, confirmLabel: 'Yes — ask them to pay' }))) return;
            this.boardBusy = true;
            try {
                const r = await api.post(`/api/admin/series/campaigns/${b.row.id}/approve`);
                toast(`Approved. ${r.told} ${r.told === 1 ? 'person was' : 'people were'} asked to pay.`);
                await this.holders(b.row); this.load(this.page);
            } catch (e) { toast(e.payload?.error || 'Could not approve that.', { tone: 'error' }); }
            finally { this.boardBusy = false; }
        },
        /** Let go of one person's hold: they can't be reached, or asked to be taken off. */
        async freeHold(slot) {
            if (!(await confirmDialog({ title: `Free size ${slot.size}?`, body: `${slot.name || 'This person'} loses the size and it opens for someone else. They are not told — message them first if they should know.`, confirmLabel: 'Free the size', tone: 'danger' }))) return;
            try { await api.post(`/api/admin/series/campaigns/${this.board.row.id}/slots/${slot.id}/release`); await this.holders(this.board.row); this.load(this.page); }
            catch (e) { toast(e.payload?.error || 'Could not free that size.', { tone: 'error' }); }
        },
    },
};
</script>

<template>
    <!-- Adding: the form, with a way back. -->
    <div v-if="adding">
        <div class="flex items-center gap-2 mb-4">
            <IconButton label="Back to the list" @click="open(false)"><ArrowLeft class="w-4 h-4" /></IconButton>
            <h2 class="text-sm font-semibold">{{ editId ? 'Edit series' : copyId ? 'New series, copied from another — change what differs, then publish' : 'New series' }}</h2>
        </div>
        <QuickSeriesForm :key="editId || copyId || 'new'" :edit-id="editId" :copy-id="copyId" @saved="onSaved" />
    </div>

    <div v-else>
        <!-- Live series, or the drafts waiting for a person. -->
        <div class="flex items-center gap-1 mb-3 border-b border-zinc-200" role="tablist">
            <button v-for="t in [{ id: 'series', label: 'Series' }, { id: 'drafts', label: 'Drafts to approve' }]" :key="t.id" role="tab" :aria-selected="view === t.id" @click="setView(t.id)"
                :class="['-mb-px px-3 py-2 text-xs font-medium border-b-2 inline-flex items-center gap-1.5', view === t.id ? 'border-gold text-black' : 'border-transparent text-zinc-500 hover:text-black']">
                {{ t.label }}
                <span v-if="t.id === 'drafts' && draftCount" class="min-w-5 h-5 px-1 rounded-full bg-amber-500 text-white text-[10px] font-semibold inline-flex items-center justify-center">{{ draftCount }}</span>
            </button>
        </div>
        <div v-if="view === 'series'" class="flex items-start gap-2 mb-3">
          <div class="flex-1 min-w-0 flex flex-wrap items-center gap-2">
            <label class="relative w-full sm:w-56">
                <Search class="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-zinc-400" />
                <input v-model="q" @input="search" placeholder="Search name, code or supplier" class="w-full border border-zinc-300 pl-8 pr-3 py-2 text-sm" />
            </label>
            <select v-model="heading" @change="load(1)" class="border border-zinc-300 pl-2 pr-7 py-2 text-sm bg-white max-w-[11rem]" aria-label="Department">
                <option value="">All departments</option>
                <option v-for="h in headings" :key="h.id" :value="h.id">{{ h.name }}</option>
            </select>
            <select v-model="origin" @change="load(1)" class="border border-zinc-300 pl-2 pr-7 py-2 text-sm bg-white max-w-[11rem]" aria-label="Ships from">
                <option value="">Ships from anywhere</option>
                <option v-for="o in origins" :key="o.code" :value="o.code">{{ o.label }}</option>
            </select>
            <select v-model="status" @change="load(1)" class="border border-zinc-300 pl-2 pr-7 py-2 text-sm bg-white max-w-[11rem]" aria-label="Status">
                <option value="">Any status</option>
                <option v-for="(s, k) in statuses" :key="k" :value="k">{{ s[0] }}</option>
            </select>
            <button v-if="q || status || heading || origin" @click="clearFilters" class="text-xs text-zinc-500 underline hover:text-black">Clear</button>
          </div>
            <button @click="open(true)" class="flex-shrink-0 whitespace-nowrap bg-gold text-white px-4 py-2 text-xs font-semibold tracking-[0.25em] uppercase hover:bg-gold-dark inline-flex items-center gap-1.5">
                <Plus class="w-4 h-4" /> Add series
            </button>
        </div>

        <!-- The shop's Telegram channel: each open series is one post there, edited as sizes are taken. -->
        <div v-if="telegram && telegram.has_token" class="mb-3 border border-zinc-200 bg-white px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs">
            <Send class="w-4 h-4 text-sky-600 flex-shrink-0" />
            <p class="flex-1 min-w-[14rem] text-zinc-600">
                <template v-if="!telegram.on">Telegram has a bot token but no channel: set <code>TELEGRAM_CHANNEL</code> to the channel's @name.</template>
                <template v-else-if="telegram.check && !telegram.check.ok"><span class="text-red-700">{{ telegram.check.problem }}</span></template>
                <template v-else>
                    <span class="font-medium text-black">{{ telegram.check?.channel || telegram.channel }}</span> on Telegram:
                    {{ telegram.posted }} series posted<template v-if="telegram.waiting">, {{ telegram.waiting }} waiting to go up<template v-if="telegram.next_at"> — the next at {{ when(telegram.next_at) }}</template></template>.
                    A post follows its series by itself.
                    <span v-if="telegram.error" class="block text-red-700">Last problem: {{ telegram.error }}</span>
                </template>
            </p>
            <form v-if="telegram.on && telegram.pace" class="flex flex-wrap items-center gap-1.5 text-zinc-600" @submit.prevent="telegramSave">
                <span>New series by themselves: post</span>
                <input v-model.number="telegram.pace.per_run" type="number" :min="telegram.limits.per_run[0]" :max="telegram.limits.per_run[1]" required aria-label="How many series at a time" class="w-14 border border-zinc-300 px-1.5 py-1 text-sm text-center" />
                <select v-model.number="telegram.pace.every_minutes" aria-label="How often" class="border border-zinc-300 pl-1.5 pr-6 py-1 text-sm bg-white">
                    <option v-for="g in gaps" :key="g[0]" :value="g[0]">{{ g[1] }}</option>
                </select>
                <button :disabled="telegramBusy" class="border border-zinc-300 px-2.5 py-1.5 font-medium hover:bg-zinc-50 disabled:opacity-50">Save</button>
            </form>
            <button v-if="telegram.on" @click="telegramSync" :disabled="telegramBusy" class="border border-zinc-300 px-3 py-1.5 font-medium hover:bg-zinc-50 disabled:opacity-50 inline-flex items-center gap-1.5">
                <LoaderCircle v-if="telegramBusy" class="w-3.5 h-3.5 animate-spin" /> Post the next now
            </button>
        </div>

        <!-- Forward a supplier's post to the bot → a draft series. Works from private channels and groups too. -->
        <div v-if="drafts" class="mb-3 border border-zinc-200 bg-white px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs">
            <Send class="w-4 h-4 text-amber-600 flex-shrink-0" />
            <p class="flex-1 min-w-[14rem] text-zinc-600">
                <span class="font-medium text-black">Draft from Telegram:</span>
                forward a supplier's post (photos + caption, from any channel or group) to <span class="font-medium text-black">@{{ drafts.bot || 'the bot' }}</span> and it is saved here as a draft series — never put on sale until you publish it.
                <span v-if="drafts.linked.length" class="block mt-1">
                    Linked:
                    <span v-for="c in drafts.linked" :key="c.id" class="inline-flex items-center gap-1 mr-3">
                        <span class="text-black">{{ c.telegram_name || 'Telegram' }}</span> ({{ c.staff }})<template v-if="c.last_draft_at">, last draft {{ when(c.last_draft_at) }}</template>
                        <button @click="unlinkTelegram(c)" class="text-zinc-400 hover:text-red-600 underline underline-offset-2">unlink</button>
                    </span>
                </span>
            </p>
            <button @click="linkTelegram" :disabled="draftsBusy || !drafts.bot" class="border border-zinc-300 px-3 py-1.5 font-medium hover:bg-zinc-50 disabled:opacity-50 inline-flex items-center gap-1.5">
                <LoaderCircle v-if="draftsBusy" class="w-3.5 h-3.5 animate-spin" /> Link my Telegram
            </button>
        </div>

        <!-- The same, on WhatsApp: forward a supplier's post to the shop's number from a linked staff phone. -->
        <div v-if="waDrafts && waDrafts.configured" class="mb-3 border border-zinc-200 bg-white px-3 py-2 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-xs">
            <Send class="w-4 h-4 text-emerald-600 flex-shrink-0" />
            <p class="flex-1 min-w-[14rem] text-zinc-600">
                <span class="font-medium text-black">Draft from WhatsApp:</span>
                forward a supplier's post to the shop's WhatsApp number — the photos first, then the price and sizes — from a linked phone, and it is saved here as a draft series. It has to be <span class="text-black">another number than the shop's own</span>.
                <span v-if="waDrafts.linked.length" class="block mt-1">
                    Linked:
                    <span v-for="c in waDrafts.linked" :key="c.id" class="inline-flex items-center gap-1 mr-3">
                        <span class="text-black">{{ c.phone }}</span> ({{ c.staff }})<template v-if="c.last_draft_at">, last draft {{ when(c.last_draft_at) }}</template>
                        <button @click="unlinkWhatsApp(c)" class="text-zinc-400 hover:text-red-600 underline underline-offset-2">unlink</button>
                    </span>
                </span>
                <span v-if="waLink" class="block mt-2 border border-emerald-200 bg-emerald-50 px-2 py-1.5 text-emerald-900">
                    Send this from your own WhatsApp to the shop's number within 30 minutes:
                    <span class="block font-mono text-black my-1 break-words">{{ waLink.words }}</span>
                    <a v-if="waLink.url" :href="waLink.url" target="_blank" rel="noopener noreferrer" class="underline mr-3">Open WhatsApp with it typed</a>
                    <button @click="copyWaWords" class="underline">Copy</button>
                </span>
            </p>
            <button @click="linkWhatsApp" :disabled="waBusy" class="border border-zinc-300 px-3 py-1.5 font-medium hover:bg-zinc-50 disabled:opacity-50 inline-flex items-center gap-1.5">
                <LoaderCircle v-if="waBusy" class="w-3.5 h-3.5 animate-spin" /> Link my WhatsApp
            </button>
        </div>

        <QuickDraftsPanel v-if="view === 'drafts'" @edit="edit" @count="draftCount = $event" />
        <div v-else class="bg-white border border-zinc-200">
            <table class="w-full text-sm">
                <thead class="text-[10px] tracking-widest uppercase text-zinc-500 border-b border-zinc-200">
                    <tr>
                        <th class="text-left font-medium px-3 py-2">Series</th>
                        <th class="text-left font-medium px-3 py-2">Supplier</th>
                        <th class="text-right font-medium px-3 py-2">Cost</th>
                        <th class="text-right font-medium px-3 py-2">Price</th>
                        <th class="text-right font-medium px-3 py-2">Margin</th>
                        <th class="text-left font-medium px-3 py-2">Filled</th>
                        <th class="text-left font-medium px-3 py-2">Closes</th>
                        <th class="text-left font-medium px-3 py-2">Status</th>
                        <th class="text-right font-medium px-3 py-2">Actions</th>
                    </tr>
                </thead>
                <tbody v-if="loading && !rows.length">
                    <tr v-for="n in 5" :key="n" class="border-b border-zinc-100"><td colspan="9" class="px-3 py-3"><div class="h-8 bg-zinc-100 animate-pulse"></div></td></tr>
                </tbody>
                <tbody v-else-if="!rows.length">
                    <tr><td colspan="9" class="px-3 py-10 text-center text-zinc-500">
                        {{ q || status || heading || origin ? 'No series match.' : 'No series yet.' }}
                        <button v-if="!q && !status && !heading && !origin" @click="open(true)" class="text-gold-dark underline ml-1">Add the first one</button>
                    </td></tr>
                </tbody>
                <tbody v-else :class="loading && 'opacity-60'">
                    <tr v-for="r in rows" :key="r.id" :class="['border-b border-zinc-100 hover:bg-zinc-50', fresh.includes(r.code) && 'bg-gold/5']">
                        <td class="px-3 py-2">
                            <div class="flex items-center gap-2.5 min-w-0">
                                <div class="w-8 h-10 bg-zinc-100 flex-shrink-0 overflow-hidden">
                                    <img v-if="r.thumbnail" :src="r.thumbnail" alt="" class="w-full h-full object-cover object-top" />
                                </div>
                                <div class="min-w-0">
                                    <p class="font-medium truncate max-w-[16rem]" :title="r.title">{{ r.title }}
                                        <span v-if="r.run_no > 1" class="ml-1 text-[9px] tracking-widest uppercase border border-zinc-300 text-zinc-600 px-1.5 py-0.5 align-middle" title="Opened by itself: someone wanted a size that was taken in the run before">Run {{ r.run_no }}</span>
                                        <span v-if="fresh.includes(r.code)" class="ml-1 text-[9px] tracking-widest uppercase bg-gold text-white px-1.5 py-0.5 align-middle">New</span>
                                    </p>
                                    <p class="font-mono text-[11px] text-zinc-500">{{ r.code }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-3 py-2 text-zinc-600 truncate max-w-[10rem]" :title="r.supplier">{{ r.supplier || '—' }}<span v-if="r.origin" class="text-zinc-400"> · {{ r.origin }}</span></td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ money(r.cost) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums font-medium">{{ money(r.price) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums text-zinc-600">{{ margin(r) }}</td>
                        <td class="px-3 py-2">
                            <span class="tabular-nums text-zinc-600 whitespace-nowrap" :title="`${r.held} held (not paid yet) · ${r.paid} paid · of ${r.slots} sizes`">{{ r.held + r.paid }}/{{ r.slots }}<span v-if="r.paid" class="text-emerald-700"> · {{ r.paid }} paid</span></span>
                        </td>
                        <td class="px-3 py-2 text-xs text-zinc-600 whitespace-nowrap">{{ closes(r) }}</td>
                        <td class="px-3 py-2">
                            <button v-if="r.status === 'open' && r.phase === 'checking'" @click="holders(r)" :class="['text-[10px] tracking-widest uppercase border px-1.5 py-0.5 whitespace-nowrap font-semibold', badge(r)[1]]" title="Every size is held — ask the supplier, then approve">{{ badge(r)[0] }}</button>
                            <span v-else :class="['text-[10px] tracking-widest uppercase border px-1.5 py-0.5 whitespace-nowrap', badge(r)[1]]">{{ badge(r)[0] }}</span>
                        </td>
                        <td class="px-2 py-2">
                            <div class="flex items-center justify-end">
                                <IconButton label="Who holds the sizes — and approve once the supplier confirms" :tone="r.phase === 'checking' ? 'positive' : undefined" @click="holders(r)"><Users class="w-4 h-4" /></IconButton>
                                <IconButton :label="copied === r.id ? 'Copied' : 'Copy link'" @click="copy(r)"><Check v-if="copied === r.id" class="w-4 h-4 text-emerald-600" /><Copy v-else class="w-4 h-4" /></IconButton>
                                <IconButton label="Post for WhatsApp — the words and the photo" tone="positive" :disabled="r.status !== 'open'" @click="whatsapp(r)"><MessageCircle class="w-4 h-4" /></IconButton>
                                <IconButton v-if="telegram && telegram.on" :label="telegramLabel(r)" :tone="r.telegram === 'posted' ? 'positive' : undefined" :disabled="r.status !== 'open' || r.run_no > 1 || telegramRow === r.id" @click="telegramPost(r)">
                                    <LoaderCircle v-if="telegramRow === r.id" class="w-4 h-4 animate-spin" /><Send v-else class="w-4 h-4" />
                                </IconButton>
                                <a :href="r.link" target="_blank" rel="noopener" title="Open the series page" aria-label="Open the series page" class="inline-flex items-center justify-center w-8 h-8 rounded text-zinc-500 hover:text-gold hover:bg-gold/10"><ExternalLink class="w-4 h-4" /></a>
                                <IconButton label="Edit — add colours, photos, change the price" :disabled="!r.product_id" @click="edit(r.product_id)"><Pencil class="w-4 h-4" /></IconButton>
                                <IconButton label="Duplicate as a new series" :disabled="!r.product_id" @click="duplicate(r.product_id)"><CopyPlus class="w-4 h-4" /></IconButton>
                                <IconButton label="Cancel series" tone="danger" :disabled="r.status !== 'open'" @click="cancel(r)"><Ban class="w-4 h-4" /></IconButton>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <QuickPager :page="page" :last-page="lastPage" :total="total" :from="from" :to="to" :per="per" @page="load" @per="setPer" />
        </div>

        <!-- Who holds which size — and the supplier's yes or no. -->
        <div v-if="board" class="fixed inset-0 z-50 flex justify-end bg-black/40" @click.self="board = null">
            <aside class="w-full sm:max-w-lg h-dvh bg-white flex flex-col" role="dialog" aria-modal="true" aria-label="Who holds the sizes">
                <header class="flex items-start gap-3 px-4 py-3 border-b border-zinc-200">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold truncate">{{ board.row.title }}</p>
                        <p class="font-mono text-[11px] text-zinc-500">{{ board.row.code }}</p>
                    </div>
                    <IconButton label="Close" @click="board = null"><X class="w-4 h-4" /></IconButton>
                </header>
                <div v-if="board.loading" class="p-6 text-sm text-zinc-500 flex items-center gap-2"><LoaderCircle class="w-4 h-4 animate-spin" /> Loading…</div>
                <div v-else class="flex-1 overflow-y-auto p-4 space-y-4">
                    <div v-if="board.campaign.status === 'open' && board.campaign.phase === 'checking'" class="border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950">
                        <p class="font-semibold">Every size is held. Nobody has paid.</p>
                        <p class="mt-1">Ask the supplier whether this run is still available<template v-if="board.supplier"> — <strong>{{ board.supplier.name }}</strong><template v-if="board.supplier.phone"> · <a :href="wa(board.supplier.phone)" target="_blank" rel="noopener" class="underline">{{ board.supplier.phone }}</a></template></template>. If yes, approve it and everyone is asked to pay. If it is gone, cancel the series.</p>
                        <div class="flex flex-wrap gap-2 mt-3">
                            <button @click="approve" :disabled="boardBusy" class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-[0.2em] uppercase hover:bg-gold-dark disabled:opacity-60 inline-flex items-center gap-1.5"><Check class="w-4 h-4" /> Supplier confirmed — ask them to pay</button>
                            <button @click="cancel(board.row)" :disabled="boardBusy" class="border border-red-300 text-red-700 px-4 py-2 text-xs font-semibold tracking-[0.2em] uppercase hover:bg-red-50 inline-flex items-center gap-1.5"><Ban class="w-4 h-4" /> No longer available</button>
                        </div>
                    </div>
                    <p v-else-if="board.campaign.status === 'open' && board.campaign.phase === 'collecting'" class="border border-zinc-200 bg-zinc-50 p-3 text-sm text-zinc-700">Still taking holds. It can be approved once every size is held — you are rung when that happens.</p>
                    <p v-else-if="board.campaign.status === 'open'" class="border border-sky-200 bg-sky-50 p-3 text-sm text-sky-900">Approved {{ when(board.campaign.approved_at) }}. Holders have {{ board.campaign.pay_hours }} hours from being asked; a size not paid for by its time opens again by itself.</p>

                    <ul class="divide-y divide-zinc-100 border border-zinc-200">
                        <li v-for="s in board.slots" :key="s.id" class="flex items-start gap-3 px-3 py-2.5 text-sm">
                            <span class="w-12 flex-shrink-0 font-semibold tabular-nums">{{ s.size }}</span>
                            <div class="min-w-0 flex-1">
                                <template v-if="s.status === 'available'"><span class="text-zinc-400">Open</span></template>
                                <template v-else>
                                    <p class="truncate">{{ s.name || '—' }}<span v-if="s.colour" class="text-zinc-500"> · {{ s.colour }}</span><span v-if="!s.account" class="text-zinc-400"> · guest</span></p>
                                    <p class="text-xs text-zinc-500 break-all">
                                        <a v-if="s.phone" :href="wa(s.phone)" target="_blank" rel="noopener" class="underline inline-flex items-center gap-1"><Phone class="w-3 h-3" />{{ s.phone }}</a>
                                        <template v-if="s.email"> · {{ s.email }}</template>
                                    </p>
                                    <p v-if="s.status === 'reserved'" class="text-xs text-zinc-500">Held {{ when(s.held_at) }}<template v-if="s.pay_by"> · to pay by {{ when(s.pay_by) }}</template><template v-if="s.told"> · asked</template></p>
                                </template>
                            </div>
                            <span v-if="s.status === 'paid'" class="text-[10px] tracking-widest uppercase border border-emerald-200 bg-emerald-50 text-emerald-700 px-1.5 py-0.5">Paid</span>
                            <template v-else-if="s.status === 'reserved'">
                                <span class="text-[10px] tracking-widest uppercase border border-amber-200 bg-amber-50 text-amber-800 px-1.5 py-0.5">Held</span>
                                <IconButton label="Free this size" tone="danger" @click="freeHold(s)"><X class="w-4 h-4" /></IconButton>
                            </template>
                        </li>
                    </ul>
                    <p class="text-xs text-zinc-500">These details are for reaching the people in this series only.</p>
                </div>
            </aside>
        </div>

        <!-- The same post as Telegram's, for WhatsApp: no API can post to a Channel or a Status, so it is handed over ready to paste. -->
        <div v-if="waPost" class="fixed inset-0 z-[80] bg-black/50 flex items-end sm:items-center justify-center" @click.self="waPost = null">
            <div class="bg-white w-full sm:max-w-2xl max-h-[92dvh] overflow-y-auto p-5" role="dialog" aria-modal="true" aria-label="Post for WhatsApp">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="text-base font-semibold">Post for WhatsApp</h3>
                        <p class="text-xs text-zinc-500 mt-1">The same words as the Telegram post, as they stand right now. WhatsApp gives us no way to post to a Channel or a Status, or to update a post later — so save the photo, copy the words, and post it from the phone.</p>
                    </div>
                    <button @click="waPost = null" aria-label="Close" class="w-11 h-11 -mt-2 -mr-2 flex items-center justify-center shrink-0"><X class="w-5 h-5" /></button>
                </div>
                <p v-if="waPost.loading" class="py-10 text-center text-sm text-zinc-500"><LoaderCircle class="w-5 h-5 animate-spin inline" /> Writing it…</p>
                <div v-else class="mt-4 grid sm:grid-cols-[11rem_minmax(0,1fr)] gap-4">
                    <img :src="waPost.photo" alt="" class="w-full sm:w-44 aspect-[3/4] object-cover object-top border border-zinc-200" />
                    <textarea v-model="waPost.text" rows="14" aria-label="The words" class="w-full border border-zinc-300 p-3 text-sm leading-relaxed"></textarea>
                </div>
                <div v-if="!waPost.loading" class="mt-4 flex flex-wrap gap-2">
                    <button v-if="canShare" @click="waShare" class="inline-flex items-center gap-2 bg-emerald-600 text-white px-4 min-h-11 text-sm"><MessageCircle class="w-4 h-4" /> Share photo + words</button>
                    <a :href="waPost.file" class="inline-flex items-center gap-2 border border-zinc-300 px-4 min-h-11 text-sm hover:border-zinc-900">Save the photo</a>
                    <button @click="waCopy" class="inline-flex items-center gap-2 border border-zinc-300 px-4 min-h-11 text-sm hover:border-zinc-900"><Copy class="w-4 h-4" /> Copy the words</button>
                    <button @click="waChat" class="inline-flex items-center gap-2 border border-zinc-300 px-4 min-h-11 text-sm hover:border-zinc-900">Send the words in a chat</button>
                </div>
                <p v-if="!waPost.loading" class="mt-3 text-xs text-zinc-500">*Stars* show as bold in WhatsApp. The sizes are as of this minute — post again when they change, or point people to the link, which is always current.</p>
            </div>
        </div>

    </div>
</template>
