<script>
import { api } from '../../lib/api.js';
import { ArrowLeft, ImagePlus, Plus, RefreshCw, Send, Trash2, X } from 'lucide-vue-next';

/**
 * WhatsApp for staff: the inbox (every chat on the shop's number — shoppers,
 * LUXE's answers, the shop's automatic updates) and the templates a chat may
 * be opened with.
 *
 * Meta's rule shapes the composer: inside 24 hours of the shopper's last
 * message anything can be sent; after that only an approved template. The
 * server enforces it — this page only shows which of the two applies.
 *
 * Polling, like the rest of the admin: the list every 10s, the open chat every
 * 4s with ?after=, neither while the tab is hidden.
 */
export default {
    name: 'AdminWhatsApp',
    components: { ArrowLeft, ImagePlus, Plus, RefreshCw, Send, Trash2, X },
    data() {
        return {
            tab: 'inbox',
            configured: true,
            // list
            chats: [], q: '', filter: 'all', page: 1, pagination: null, loadingList: true,
            // open chat
            active: null, messages: [], hasMore: false, loadingThread: false, loadingOlder: false,
            // composer
            mode: 'text', draft: '', image: null, imagePreview: '', buttons: ['', ''],
            tplKey: '', tplParams: [], sending: false, error: '',
            // start a chat with a number
            newChat: { open: false, phone: '' },
            // templates
            templates: [], templatesError: '', loadingTemplates: false,
            catalogue: null, catalogueError: '', feedCopied: false,
            follow: null, followError: '', followBusy: false, followSaid: '',
            form: { open: false, name: '', category: 'UTILITY', language: 'en', body: '', footer: '', examples: [], busy: false, error: '' },
            listTimer: null, threadTimer: null, now: Date.now(), clock: null,
        };
    },
    computed: {
        sendable() { return this.templates.filter((t) => t.sendable); },
        tpl() { return this.sendable.find((t) => `${t.name}|${t.language}` === this.tplKey) || null; },
        tplPreview() {
            if (!this.tpl) return '';
            return this.tpl.body.replace(/\{\{(\d+)\}\}/g, (m, n) => this.tplParams[n - 1] || m);
        },
        windowOpen() { return !!this.active?.window_open && new Date(this.active.window_ends_at).getTime() > this.now; },
        windowLeft() {
            if (!this.windowOpen) return '';
            const mins = Math.max(0, Math.round((new Date(this.active.window_ends_at).getTime() - this.now) / 60000));
            return mins >= 60 ? `${Math.floor(mins / 60)}h ${mins % 60}m` : `${mins}m`;
        },
        formBlanks() {
            const found = [...this.form.body.matchAll(/\{\{(\d+)\}\}/g)].map((m) => Number(m[1]));
            return found.length ? Math.max(...found) : 0;
        },
        canSend() {
            if (this.sending || !this.active) return false;
            if (this.mode === 'template') return !!this.tpl && this.tplParams.slice(0, this.tpl.variables).every((p) => (p || '').trim());
            if (this.mode === 'image') return !!this.image;
            if (this.mode === 'buttons') return !!this.draft.trim() && this.buttons.some((b) => b.trim());
            return !!this.draft.trim();
        },
    },
    watch: {
        tplKey() { this.tplParams = Array.from({ length: this.tpl?.variables || 0 }, () => ''); },
        // Outside the window a template is the only thing that will go.
        windowOpen(open) { if (!open && this.mode !== 'template') this.mode = 'template'; },
        '$route.query.chat'(phone) { if (phone && phone !== this.active?.phone) this.open({ phone }); },
    },
    async mounted() {
        document.addEventListener('visibilitychange', this.onVisible);
        this.clock = setInterval(() => { this.now = Date.now(); }, 30000);
        await this.loadChats();
        this.loadTemplates();
        if (this.$route.query.chat) this.open({ phone: String(this.$route.query.chat) });
    },
    beforeUnmount() {
        document.removeEventListener('visibilitychange', this.onVisible);
        clearTimeout(this.listTimer); clearTimeout(this.threadTimer); clearInterval(this.clock);
        if (this.imagePreview) URL.revokeObjectURL(this.imagePreview);
    },
    methods: {
        onVisible() { if (!document.hidden) { this.loadChats(true); this.poll(); } },
        tellSidebar(n) { window.dispatchEvent(new CustomEvent('blessluxe:whatsapp-unread', { detail: n || 0 })); },

        // ─── List ───────────────────────────────────────────────
        async loadChats(quiet = false) {
            clearTimeout(this.listTimer);
            if (!quiet) this.loadingList = true;
            try {
                const params = new URLSearchParams({ page: this.page, filter: this.filter });
                if (this.q.trim()) params.set('q', this.q.trim());
                const r = await api.get(`/api/admin/whatsapp/chats?${params}`);
                this.configured = r.configured;
                this.chats = r.chats || [];
                this.pagination = r.pagination;
                this.tellSidebar(r.unread_total);
            } catch { /* keep what is on screen */ } finally { this.loadingList = false; }
            this.listTimer = setTimeout(() => { if (!document.hidden) this.loadChats(true); }, 10000);
        },
        search() { this.page = 1; this.loadChats(); },

        // ─── Thread ─────────────────────────────────────────────
        async open(chat) {
            clearTimeout(this.threadTimer);
            this.error = ''; this.loadingThread = true; this.messages = [];
            this.active = { phone: chat.phone, name: chat.name, ...chat };
            try {
                const r = await api.get(`/api/admin/whatsapp/chats/${chat.phone}`);
                this.active = r.contact; this.messages = r.messages; this.hasMore = r.has_more;
                this.tellSidebar(r.unread_total);
                const row = this.chats.find((c) => c.phone === chat.phone);
                if (row) row.unread = 0;
                this.mode = this.windowOpen ? 'text' : 'template';
                this.$nextTick(() => this.toBottom());
            } catch { this.error = 'Could not open that chat.'; this.active = null; } finally { this.loadingThread = false; }
            this.threadTimer = setTimeout(this.poll, 4000);
        },
        close() { clearTimeout(this.threadTimer); this.active = null; if (this.$route.query.chat) this.$router.replace({ query: {} }); },
        async poll() {
            clearTimeout(this.threadTimer);
            if (!this.active) return;
            if (!document.hidden) {
                const phone = this.active.phone;
                const last = this.messages.length ? this.messages[this.messages.length - 1].id : '';
                try {
                    const r = await api.get(`/api/admin/whatsapp/chats/${phone}${last ? `?after=${last}` : ''}`);
                    if (this.active?.phone !== phone) return;
                    this.active = r.contact;
                    const near = this.nearBottom();
                    if (last) this.merge(r.messages); else this.messages = r.messages;
                    for (const t of r.ticks || []) {
                        const m = this.messages.find((x) => x.id === t.id);
                        if (m) { m.status = t.status; m.error = t.error; }
                    }
                    if (r.messages.length && near) this.$nextTick(() => this.toBottom());
                } catch { /* next tick */ }
            }
            this.threadTimer = setTimeout(this.poll, 4000);
        },
        merge(rows) { for (const m of rows) if (!this.messages.some((x) => x.id === m.id)) this.messages.push(m); },
        async older() {
            if (!this.messages.length || this.loadingOlder) return;
            this.loadingOlder = true;
            const box = this.$refs.scroll; const before = box.scrollHeight;
            try {
                const r = await api.get(`/api/admin/whatsapp/chats/${this.active.phone}?before=${this.messages[0].id}&peek=1`);
                this.messages = [...r.messages, ...this.messages]; this.hasMore = r.has_more;
                this.$nextTick(() => { box.scrollTop = box.scrollHeight - before; });
            } finally { this.loadingOlder = false; }
        },
        nearBottom() { const b = this.$refs.scroll; return !b || b.scrollHeight - b.scrollTop - b.clientHeight < 120; },
        toBottom() { const b = this.$refs.scroll; if (b) b.scrollTop = b.scrollHeight; },

        // ─── Composer ───────────────────────────────────────────
        pickImage(e) {
            const f = e.target.files?.[0]; e.target.value = '';
            if (!f) return;
            if (!['image/jpeg', 'image/png'].includes(f.type)) { this.error = 'WhatsApp takes JPG or PNG pictures only.'; return; }
            if (f.size > 5 * 1024 * 1024) { this.error = 'That picture is over 5 MB — WhatsApp will not take it.'; return; }
            if (this.imagePreview) URL.revokeObjectURL(this.imagePreview);
            this.image = f; this.imagePreview = URL.createObjectURL(f); this.mode = 'image'; this.error = '';
        },
        dropImage() { if (this.imagePreview) URL.revokeObjectURL(this.imagePreview); this.image = null; this.imagePreview = ''; this.mode = 'text'; },
        async send(toPhone = null) {
            const phone = toPhone || this.active?.phone;
            if (!phone || (!toPhone && !this.canSend)) return;
            this.sending = true; this.error = '';
            try {
                let body;
                if (this.mode === 'image') {
                    body = new FormData();
                    body.append('type', 'image'); body.append('image', this.image); body.append('body', this.draft.trim());
                } else if (this.mode === 'template') {
                    body = { type: 'template', template: this.tpl.name, language: this.tpl.language, params: this.tplParams.slice(0, this.tpl.variables) };
                } else if (this.mode === 'buttons') {
                    body = { type: 'buttons', body: this.draft.trim(), buttons: this.buttons.map((b) => b.trim()).filter(Boolean) };
                } else {
                    body = { type: 'text', body: this.draft.trim() };
                }
                const r = await api.post(`/api/admin/whatsapp/chats/${phone}/messages`, body);
                if (this.active?.phone === r.contact.phone) { this.active = r.contact; this.merge([r.message]); this.$nextTick(() => this.toBottom()); }
                this.draft = ''; this.buttons = ['', '']; this.tplKey = '';
                if (this.image) this.dropImage();
                if (this.mode !== 'template' || this.windowOpen) this.mode = this.windowOpen ? 'text' : 'template';
                this.loadChats(true);
                return r;
            } catch (e) {
                this.error = e.payload?.error || Object.values(e.payload?.errors || {})[0]?.[0] || 'That could not be sent.';
                if (e.payload?.message && this.active?.phone === phone) this.merge([e.payload.message]);
                if (e.payload?.needs === 'template') this.mode = 'template';
            } finally { this.sending = false; }
        },
        async startChat() {
            const digits = this.newChat.phone.replace(/\D+/g, '');
            if (digits.length < 9 || !this.tpl) { this.error = 'Enter the number and choose a template.'; return; }
            this.mode = 'template';
            const r = await this.send(digits);
            if (r) { this.newChat = { open: false, phone: '' }; this.open(r.contact); }
        },
        async setLuxe(on) {
            const r = await api.put(`/api/admin/whatsapp/chats/${this.active.phone}`, { luxe: on });
            this.active = r.contact; this.loadChats(true);
        },
        async markUnread() {
            const r = await api.put(`/api/admin/whatsapp/chats/${this.active.phone}`, { unread: true });
            this.tellSidebar(r.unread_total); this.close(); this.loadChats(true);
        },

        // ─── Templates ──────────────────────────────────────────
        // ─── LUXE's follow-up ───────────────────────────────────
        async loadFollow() {
            this.followError = '';
            try { this.follow = await api.get('/api/admin/whatsapp/follow-up'); }
            catch { this.followError = 'Could not load the follow-up settings.'; }
        },
        async saveFollow(patch) {
            this.followBusy = true; this.followSaid = '';
            try { this.follow = await api.put('/api/admin/whatsapp/follow-up', { ...this.follow.settings, ...patch }); this.followSaid = 'Saved.'; }
            catch { this.followError = 'Could not save that.'; }
            finally { this.followBusy = false; }
        },
        async runFollow() {
            this.followBusy = true; this.followSaid = '';
            try {
                const r = await api.post('/api/admin/whatsapp/follow-up/run');
                this.follow = r;
                this.followSaid = r.result.why || `Looked at ${r.result.considered}; wrote to ${r.result.sent}.`;
            } catch { this.followError = 'That did not finish. Try again in a minute.'; }
            finally { this.followBusy = false; }
        },
        async loadCatalogue() {
            this.catalogueError = '';
            try { this.catalogue = await api.get('/api/admin/whatsapp/catalogue'); }
            catch { this.catalogueError = 'Could not load the catalogue.'; }
        },
        async copyFeed() {
            try { await navigator.clipboard.writeText(this.catalogue.feed_url); this.feedCopied = true; setTimeout(() => { this.feedCopied = false; }, 1800); } catch { /* select it by hand */ }
        },
        async loadTemplates(fresh = false) {
            this.loadingTemplates = true;
            try {
                const r = await api.get(`/api/admin/whatsapp/templates${fresh ? '?fresh=1' : ''}`);
                this.templates = r.templates || []; this.templatesError = r.error || '';
            } catch { this.templatesError = 'Could not load the templates.'; } finally { this.loadingTemplates = false; }
        },
        async submitTemplate() {
            this.form.busy = true; this.form.error = '';
            try {
                await api.post('/api/admin/whatsapp/templates', {
                    name: this.form.name.trim(), category: this.form.category, language: this.form.language.trim(),
                    body: this.form.body.trim(), footer: this.form.footer.trim(), examples: this.form.examples.slice(0, this.formBlanks),
                });
                this.form = { open: false, name: '', category: 'UTILITY', language: 'en', body: '', footer: '', examples: [], busy: false, error: '' };
                await this.loadTemplates(true);
            } catch (e) {
                this.form.error = e.payload?.error || Object.values(e.payload?.errors || {})[0]?.[0] || 'Could not submit it.';
            } finally { this.form.busy = false; }
        },
        async removeTemplate(t) {
            if (!confirm(`Delete the template "${t.name}"? Every language of it goes, and it cannot be sent again.`)) return;
            try { await api.del(`/api/admin/whatsapp/templates/${encodeURIComponent(t.name)}`); await this.loadTemplates(true); }
            catch (e) { this.templatesError = e.payload?.error || 'Could not delete it.'; }
        },

        // ─── Words ──────────────────────────────────────────────
        title(c) { return c.name || `+${c.phone}`; },
        when(iso) {
            if (!iso) return '';
            const d = new Date(iso); const today = new Date().toDateString() === d.toDateString();
            return today ? d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString([], { day: 'numeric', month: 'short' });
        },
        stamp(iso) { return iso ? new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''; },
        ticks(m) { return { sending: '…', sent: '✓', delivered: '✓✓', read: '✓✓', failed: 'Not sent' }[m.status] || ''; },
        statusClass(s) {
            return { APPROVED: 'bg-emerald-100 text-emerald-700', PENDING: 'bg-amber-100 text-amber-700', REJECTED: 'bg-red-100 text-red-700' }[s] || 'bg-zinc-100 text-zinc-600';
        },
    },
};
</script>

<template>
    <div>
        <header class="flex flex-wrap items-end justify-between gap-3 mb-5">
            <div>
                <h1 class="text-3xl font-serif">WhatsApp</h1>
                <p class="text-sm text-zinc-500 mt-1">Every chat on the shop's number. LUXE answers first; reply here and she steps back.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex border border-zinc-300 bg-white text-sm">
                    <button :class="['px-4 py-2', tab === 'inbox' ? 'bg-black text-white' : 'hover:bg-zinc-50']" @click="tab = 'inbox'">Inbox</button>
                    <button :class="['px-4 py-2', tab === 'templates' ? 'bg-black text-white' : 'hover:bg-zinc-50']" @click="tab = 'templates'">Templates</button>
                    <button :class="['px-4 py-2', tab === 'catalogue' ? 'bg-black text-white' : 'hover:bg-zinc-50']" @click="tab = 'catalogue'; loadCatalogue()">Catalogue</button>
                    <button :class="['px-4 py-2', tab === 'followup' ? 'bg-black text-white' : 'hover:bg-zinc-50']" @click="tab = 'followup'; loadFollow()">Follow-up</button>
                </div>
                <button v-if="tab === 'inbox'" class="bg-gold text-white px-4 py-2 text-sm flex items-center gap-1.5" @click="newChat.open = true; error = ''; mode = 'template'">
                    <Plus class="w-4 h-4" /> New chat
                </button>
            </div>
        </header>

        <p v-if="!configured" class="bg-amber-50 border border-amber-200 text-amber-900 text-sm px-4 py-3 mb-4">
            WhatsApp is not connected on this server yet — the <code>WHATSAPP_</code> settings are missing. Nothing can be sent or received until they are set.
        </p>

        <!-- ═════════════ Inbox ═════════════ -->
        <div v-if="tab === 'inbox'" class="lg:grid lg:grid-cols-[340px_minmax(0,1fr)] bg-white border border-zinc-200 h-[calc(100dvh-13rem)] min-h-[420px]">
            <!-- List -->
            <section :class="['flex flex-col min-h-0 h-full border-zinc-200 lg:border-r', active ? 'hidden lg:flex' : 'flex']">
                <div class="p-3 border-b border-zinc-200 space-y-2">
                    <input v-model="q" type="search" placeholder="Search a name or number" class="w-full border border-zinc-300 px-3 py-2 text-sm" @input="search" />
                    <div class="flex text-xs scroll-strip gap-1">
                        <button v-for="f in [['all', 'All'], ['unread', 'Unread'], ['person', 'With a person'], ['open', 'Can reply free']]" :key="f[0]"
                            :class="['px-2.5 py-1.5 border whitespace-nowrap', filter === f[0] ? 'bg-black text-white border-black' : 'border-zinc-300 hover:bg-zinc-50']"
                            @click="filter = f[0]; search()">{{ f[1] }}</button>
                    </div>
                </div>
                <div class="flex-1 min-h-0 overflow-y-auto">
                    <p v-if="loadingList" class="p-4 text-sm text-zinc-500">Loading…</p>
                    <p v-else-if="!chats.length" class="p-4 text-sm text-zinc-500">{{ q || filter !== 'all' ? 'No chats match that.' : 'No chats yet. They appear here the moment someone messages the number.' }}</p>
                    <button v-for="c in chats" :key="c.phone" class="w-full text-left px-3 py-3 border-b border-zinc-100 hover:bg-zinc-50 flex gap-3 items-start"
                        :class="active?.phone === c.phone ? 'bg-zinc-100' : ''" @click="open(c)">
                        <span class="w-9 h-9 rounded-full bg-zinc-900 text-white text-xs flex items-center justify-center shrink-0">{{ title(c).replace('+', '').slice(0, 2).toUpperCase() }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="flex items-baseline justify-between gap-2">
                                <span :class="['truncate text-sm', c.unread ? 'font-semibold' : '']">{{ title(c) }}</span>
                                <span class="text-[11px] text-zinc-500 shrink-0">{{ when(c.last_message_at) }}</span>
                            </span>
                            <span class="flex items-center justify-between gap-2 mt-0.5">
                                <span :class="['truncate text-xs', c.unread ? 'text-zinc-900' : 'text-zinc-500']">{{ c.last_message }}</span>
                                <span v-if="c.unread" class="bg-gold text-white text-[10px] min-w-[18px] h-[18px] px-1 rounded-full flex items-center justify-center shrink-0">{{ c.unread > 99 ? '99+' : c.unread }}</span>
                            </span>
                            <span v-if="c.needs_person || c.opted_out" class="flex gap-1 mt-1">
                                <span v-if="c.needs_person" class="text-[10px] tracking-wide uppercase bg-red-100 text-red-700 px-1.5 py-0.5">Asked for a person</span>
                                <span v-if="c.opted_out" class="text-[10px] tracking-wide uppercase bg-zinc-100 text-zinc-600 px-1.5 py-0.5">Sent STOP</span>
                            </span>
                        </span>
                    </button>
                    <div v-if="pagination && pagination.last_page > 1" class="flex items-center justify-between p-3 text-xs text-zinc-500">
                        <button :disabled="page <= 1" class="border border-zinc-300 px-2 py-1 disabled:opacity-40" @click="page--; loadChats()">Newer</button>
                        <span>{{ pagination.page }} / {{ pagination.last_page }}</span>
                        <button :disabled="page >= pagination.last_page" class="border border-zinc-300 px-2 py-1 disabled:opacity-40" @click="page++; loadChats()">Older</button>
                    </div>
                </div>
            </section>

            <!-- Thread -->
            <section :class="['flex-col min-h-0 h-full min-w-0', active ? 'flex' : 'hidden lg:flex']">
                <div v-if="!active" class="flex-1 flex items-center justify-center text-sm text-zinc-500 p-6 text-center">Choose a chat to read it.</div>
                <template v-else>
                    <div class="px-3 py-2.5 border-b border-zinc-200 flex flex-wrap items-center gap-x-3 gap-y-2">
                        <button class="lg:hidden w-11 h-11 -ml-2 flex items-center justify-center" aria-label="Back to the list" @click="close"><ArrowLeft class="w-5 h-5" /></button>
                        <div class="min-w-0 flex-1">
                            <p class="font-medium truncate">{{ title(active) }}</p>
                            <p class="text-xs text-zinc-500 truncate">
                                <a :href="`https://wa.me/${active.phone}`" target="_blank" rel="noopener" class="hover:underline">+{{ active.phone }}</a>
                                <span v-if="active.opted_out"> · sent STOP</span>
                                <span v-else-if="active.opted_in"> · asked for updates</span>
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <span :class="['px-2 py-1', active.luxe ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800']">{{ active.luxe ? 'LUXE is answering' : (active.needs_person ? 'Asked for a person' : 'A person has this chat') }}</span>
                            <button class="border border-zinc-300 px-2.5 py-1 hover:bg-zinc-50" @click="setLuxe(!active.luxe)">{{ active.luxe ? 'Take over' : 'Hand back to LUXE' }}</button>
                            <button class="border border-zinc-300 px-2.5 py-1 hover:bg-zinc-50" @click="markUnread">Mark unread</button>
                        </div>
                    </div>

                    <div ref="scroll" class="flex-1 min-h-0 overflow-y-auto bg-zinc-50 px-3 py-4 space-y-2">
                        <p v-if="loadingThread" class="text-sm text-zinc-500 text-center">Loading…</p>
                        <div v-if="hasMore" class="text-center"><button class="text-xs border border-zinc-300 bg-white px-3 py-1" :disabled="loadingOlder" @click="older">{{ loadingOlder ? 'Loading…' : 'Earlier messages' }}</button></div>
                        <div v-for="m in messages" :key="m.id" :class="['flex', m.direction === 'in' ? 'justify-start' : 'justify-end']">
                            <div :class="['max-w-[85%] sm:max-w-[70%] px-3 py-2 text-sm border',
                                m.direction === 'in' ? 'bg-white border-zinc-200' : (m.status === 'failed' ? 'bg-red-50 border-red-200' : (m.by === 'staff' ? 'bg-emerald-50 border-emerald-200' : 'bg-amber-50 border-amber-200'))]">
                                <p v-if="m.direction === 'out'" class="text-[10px] tracking-wide uppercase text-zinc-500 mb-1">
                                    {{ m.by === 'staff' ? 'Staff' : (m.kind === 'template' ? 'Shop update' : 'LUXE') }}<span v-if="m.kind === 'template'"> · template {{ m.template }}</span>
                                </p>
                                <a v-if="m.media_url" :href="m.media_url" target="_blank" rel="noopener"><img :src="m.media_url" alt="" class="max-w-[240px] w-full max-h-72 object-contain bg-zinc-100 mb-1" loading="lazy" /></a>
                                <p v-else-if="m.kind === 'image'" class="text-xs text-zinc-500 italic mb-1">Photo (still being fetched)</p>
                                <p v-if="m.body" class="whitespace-pre-wrap break-words">{{ m.body }}</p>
                                <div v-if="m.buttons.length" class="flex flex-wrap gap-1 mt-2"><span v-for="b in m.buttons" :key="b" class="border border-zinc-300 bg-white px-2 py-0.5 text-xs">{{ b }}</span></div>
                                <p :class="['text-[10px] mt-1 text-right', m.status === 'failed' ? 'text-red-700' : 'text-zinc-500']">
                                    {{ stamp(m.created_at) }}
                                    <span v-if="m.direction === 'out'" :class="m.status === 'read' ? 'text-sky-600' : ''"> · {{ ticks(m) }}</span>
                                </p>
                                <p v-if="m.status === 'failed' && m.error" class="text-[11px] text-red-700 mt-0.5">{{ m.error }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Composer -->
                    <div class="border-t border-zinc-200 p-3 space-y-2">
                        <p v-if="windowOpen" class="text-xs text-emerald-700">You can reply freely for another {{ windowLeft }} — replies are free.</p>
                        <p v-else class="text-xs text-amber-800">More than 24 hours since they last wrote: WhatsApp only allows an approved template now, and Meta charges for it.</p>
                        <p v-if="error" class="text-xs text-red-700">{{ error }}</p>

                        <div v-if="windowOpen" class="flex text-xs gap-1 scroll-strip">
                            <button v-for="o in [['text', 'Message'], ['image', 'Photo'], ['buttons', 'Question with buttons'], ['template', 'Template']]" :key="o[0]"
                                :class="['px-2.5 py-1.5 border whitespace-nowrap', mode === o[0] ? 'bg-black text-white border-black' : 'border-zinc-300 hover:bg-zinc-50']"
                                @click="o[0] === 'image' && !image ? $refs.file.click() : (mode = o[0])">{{ o[1] }}</button>
                        </div>
                        <input ref="file" type="file" accept="image/jpeg,image/png" class="hidden" @change="pickImage" />

                        <!-- Template -->
                        <div v-if="mode === 'template'" class="space-y-2">
                            <select v-model="tplKey" class="w-full border border-zinc-300 px-3 py-2 text-sm bg-white">
                                <option value="">{{ sendable.length ? 'Choose a template…' : 'No approved templates yet — see the Templates tab' }}</option>
                                <option v-for="t in sendable" :key="t.name + t.language" :value="`${t.name}|${t.language}`">{{ t.name }} ({{ t.language }}) · {{ t.category.toLowerCase() }}</option>
                            </select>
                            <template v-if="tpl">
                                <input v-for="n in tpl.variables" :key="n" v-model="tplParams[n - 1]" type="text" :placeholder="`What goes in {{${n}}}`" class="w-full border border-zinc-300 px-3 py-2 text-sm" />
                                <p class="text-sm bg-zinc-50 border border-zinc-200 px-3 py-2 whitespace-pre-wrap break-words">{{ tplPreview }}</p>
                            </template>
                        </div>

                        <!-- Photo -->
                        <div v-if="mode === 'image' && image" class="flex items-start gap-3">
                            <img :src="imagePreview" alt="" class="w-20 h-20 object-cover border border-zinc-200" />
                            <button class="text-xs text-zinc-600 hover:text-black flex items-center gap-1" @click="dropImage"><X class="w-3.5 h-3.5" /> Remove</button>
                        </div>

                        <!-- Buttons -->
                        <div v-if="mode === 'buttons'" class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <input v-for="(b, i) in buttons" :key="i" v-model="buttons[i]" type="text" maxlength="20" :placeholder="`Button ${i + 1} (20 letters)`" class="border border-zinc-300 px-3 py-2 text-sm" />
                            <button v-if="buttons.length < 3" class="border border-dashed border-zinc-300 px-3 py-2 text-sm text-zinc-600" @click="buttons.push('')">+ Another button</button>
                        </div>

                        <div class="flex items-end gap-2">
                            <button v-if="windowOpen && mode !== 'template'" class="w-11 h-11 border border-zinc-300 flex items-center justify-center shrink-0 hover:bg-zinc-50" aria-label="Add a photo" @click="$refs.file.click()"><ImagePlus class="w-5 h-5" /></button>
                            <textarea v-if="mode !== 'template'" v-model="draft" rows="2" class="flex-1 min-w-0 border border-zinc-300 px-3 py-2 text-sm resize-none"
                                :placeholder="mode === 'image' ? 'Add a caption (optional)' : (mode === 'buttons' ? 'The question to ask' : 'Write a reply')"
                                @keydown.enter.exact.prevent="send()"></textarea>
                            <div v-else class="flex-1"></div>
                            <button class="bg-gold text-white h-11 px-4 text-sm flex items-center gap-1.5 shrink-0 disabled:opacity-40" :disabled="!canSend" @click="send()">
                                <Send class="w-4 h-4" /> {{ sending ? 'Sending…' : 'Send' }}
                            </button>
                        </div>
                    </div>
                </template>
            </section>
        </div>

        <!-- ═════════════ Catalogue ═════════════ -->
        <div v-else-if="tab === 'catalogue'" class="max-w-3xl">
            <p v-if="catalogueError" class="text-sm text-red-600 mb-3">{{ catalogueError }}</p>
            <p v-else-if="!catalogue" class="text-sm text-zinc-400">Loading…</p>
            <template v-else>
                <section class="bg-white border border-zinc-200 p-5 mb-4">
                    <h2 class="font-semibold mb-1">The shop's catalogue for Meta</h2>
                    <p class="text-sm text-zinc-500 mb-4">
                        Everything on sale right now — <strong>{{ catalogue.pieces }}</strong> {{ catalogue.pieces === 1 ? 'piece' : 'pieces' }} and
                        <strong>{{ catalogue.series }}</strong> open series — as one address Meta reads on a schedule. A price or a photo changed here is what
                        WhatsApp, Facebook and Instagram show after Meta's next read. Nothing is typed in twice.
                    </p>
                    <div class="flex gap-2 flex-wrap">
                        <input :value="catalogue.feed_url" readonly class="flex-1 min-w-0 border border-zinc-200 px-3 py-2 font-mono text-xs" @focus="$event.target.select()" />
                        <button class="border border-zinc-300 px-4 py-2 text-sm hover:border-gold" @click="copyFeed">{{ feedCopied ? 'Copied' : 'Copy' }}</button>
                        <a :href="catalogue.feed_url" target="_blank" class="border border-zinc-300 px-4 py-2 text-sm hover:border-gold">Open</a>
                    </div>
                    <div v-if="catalogue.sample.length" class="grid grid-cols-3 sm:grid-cols-6 gap-2 mt-4">
                        <div v-for="(i, n) in catalogue.sample" :key="n" class="text-xs">
                            <img :src="i.image" alt="" class="w-full aspect-[3/4] object-cover object-top bg-zinc-100" loading="lazy" />
                            <p class="truncate mt-1">{{ i.title }}</p>
                            <p class="text-zinc-500">{{ i.price }}<span v-if="i.availability !== 'in stock'"> · sold out</span></p>
                        </div>
                    </div>
                </section>

                <section class="bg-white border border-zinc-200 p-5 mb-4">
                    <h2 class="font-semibold mb-3">Connect it — once, on Meta's side</h2>
                    <ol class="list-decimal pl-5 space-y-2 text-sm text-zinc-700">
                        <li>In <strong>Meta Business Suite → Commerce Manager</strong>, create a catalogue (type: E-commerce) under the BLESSLUXE business.</li>
                        <li>In that catalogue: <strong>Data sources → Add items → Data feed → Scheduled feed</strong>. Paste the address above, choose <strong>hourly</strong>, currency USD. No username or password.</li>
                        <li>On the phone, in the WhatsApp Business app: <strong>Tools → Catalog → Connect a catalog from Meta Business Suite</strong>, and pick that catalogue. Don't use “Add new item” — items typed in by hand never follow the shop's prices.</li>
                        <li>For LUXE's product cards: copy the catalogue's ID (Commerce Manager → Settings) into the server setting <code>WHATSAPP_CATALOG_ID</code>.</li>
                    </ol>
                </section>

                <section class="bg-white border border-zinc-200 p-5">
                    <h2 class="font-semibold mb-1">Product cards from LUXE</h2>
                    <p v-if="!catalogue.catalog_id" class="text-sm text-zinc-600">Off — no catalogue ID is set on the server yet (step 4). LUXE sends pieces as links, as before.</p>
                    <p v-else-if="catalogue.refused" class="text-sm text-amber-800 bg-amber-50 border border-amber-200 px-3 py-2">
                        Resting — Meta refused the last card: “{{ catalogue.refused }}”. LUXE is sending links instead and will try a card again later (after six hours when Meta says the catalogue does not hold the pieces, half an hour otherwise). If it says “None of the products provided could be sent”, the catalogue with the ID on the server is not the one connected to this WhatsApp number, or Meta has not finished reading the feed: check Commerce Manager → the catalogue → Items, and WhatsApp Manager → Catalogue.
                    </p>
                    <p v-else class="text-sm text-emerald-700">On — the pieces LUXE points to go out as cards with a picture and a price. If Meta refuses one, she sends the link instead.</p>
                </section>
            </template>
        </div>

        <!-- ═════════════ LUXE's follow-up ═════════════ -->
        <div v-else-if="tab === 'followup'" class="max-w-3xl">
            <p v-if="followError" class="text-sm text-red-600 mb-3">{{ followError }}</p>
            <p v-if="!follow" class="text-sm text-zinc-400">Loading…</p>
            <template v-else>
                <section class="bg-white border border-zinc-200 p-5 mb-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 max-w-xl">
                            <h2 class="font-semibold mb-1">LUXE follows up a quiet chat, once</h2>
                            <p class="text-sm text-zinc-600">
                                WhatsApp lets the shop write freely for 24 hours after someone messages it. After that only a paid, approved template reaches them.
                                So before those hours close, LUXE writes <strong>one</strong> short message to someone who chatted and went quiet — picking up what they asked about
                                and inviting them to one thing: the piece or series, a free account, the Telegram channel, or (if they spoke of selling) the affiliate programme.
                            </p>
                        </div>
                        <label class="flex items-center gap-2 text-sm shrink-0 min-h-11">
                            <input type="checkbox" class="w-5 h-5" :checked="!!follow.settings.enabled" :disabled="followBusy" @change="saveFollow({ enabled: $event.target.checked ? 1 : 0 })" />
                            {{ follow.settings.enabled ? 'On' : 'Off' }}
                        </label>
                    </div>
                    <p v-if="!follow.configured" class="text-sm text-amber-800 bg-amber-50 border border-amber-200 px-3 py-2 mt-3">WhatsApp or LUXE is not set up on this server, so nothing is sent from here.</p>
                    <div class="grid sm:grid-cols-3 gap-3 mt-4 text-sm">
                        <label class="block">Hours of quiet first
                            <input type="number" class="mt-1 w-full border border-zinc-300 px-3 py-2" :min="follow.limits.after_hours[0]" :max="follow.limits.after_hours[1]" v-model.number="follow.settings.after_hours" @change="saveFollow({})" />
                        </label>
                        <label class="block">At most a day
                            <input type="number" class="mt-1 w-full border border-zinc-300 px-3 py-2" :min="follow.limits.per_day[0]" :max="follow.limits.per_day[1]" v-model.number="follow.settings.per_day" @change="saveFollow({})" />
                        </label>
                        <label class="block">Days before the same person again
                            <input type="number" class="mt-1 w-full border border-zinc-300 px-3 py-2" :min="follow.limits.rest_days[0]" :max="follow.limits.rest_days[1]" v-model.number="follow.settings.rest_days" @change="saveFollow({})" />
                        </label>
                    </div>
                    <ul class="text-xs text-zinc-500 mt-4 list-disc pl-5 space-y-1">
                        <li>Only between 8am and 9pm Harare time, and only while their 24 hours are still open.</li>
                        <li>Never to someone who sent STOP, a supplier, or a chat a person on the team has taken or answered.</li>
                        <li>The message never names a price, a deadline or a promise, and LUXE may decide not to write at all.</li>
                        <li>Each one counts as one of WhatsApp's 1,000 free service messages a month, plus a small AI call.</li>
                    </ul>
                </section>

                <section class="bg-white border border-zinc-200 p-5 mb-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div class="text-sm text-zinc-700">
                            <strong>{{ follow.waiting }}</strong> {{ follow.waiting === 1 ? 'chat is' : 'chats are' }} due now ·
                            <strong>{{ follow.sent_today }}</strong> sent today · <strong>{{ follow.sent_week }}</strong> in the last 7 days
                        </div>
                        <button class="bg-gold text-white px-4 py-2 text-sm disabled:opacity-50" :disabled="followBusy || !follow.settings.enabled || !follow.configured" @click="runFollow">
                            {{ followBusy ? 'Working…' : 'Follow up two now' }}
                        </button>
                    </div>
                    <p v-if="followSaid" class="text-sm text-zinc-600 mt-2">{{ followSaid }}</p>
                    <p class="text-xs text-zinc-500 mt-2">
                        <template v-if="follow.last_run">Last run {{ new Date(follow.last_run.at).toLocaleString() }}: looked at {{ follow.last_run.considered }}, wrote to {{ follow.last_run.sent }}<span v-if="follow.last_run.why"> — {{ follow.last_run.why }}</span>.</template>
                        <template v-else>It has never run. It runs by itself every hour once the Scheduler is on for this environment in Laravel Cloud.</template>
                    </p>
                </section>

                <section v-if="follow.recent.length" class="bg-white border border-zinc-200 p-5">
                    <h2 class="font-semibold mb-3">The last ones sent</h2>
                    <ul class="space-y-3">
                        <li v-for="(m, n) in follow.recent" :key="n" class="text-sm border-l-2 border-gold pl-3">
                            <p class="whitespace-pre-line break-words">{{ m.body }}</p>
                            <p class="text-xs text-zinc-500 mt-1">
                                <a class="underline" href="#" @click.prevent="tab = 'inbox'; q = m.phone; loadChats(true)">+{{ m.phone }}</a> · {{ new Date(m.at).toLocaleString() }} · {{ m.status }}
                            </p>
                        </li>
                    </ul>
                </section>
            </template>
        </div>

        <!-- ═════════════ Templates ═════════════ -->
        <div v-else>
            <div class="flex flex-wrap items-center justify-between gap-3 mb-3">
                <p class="text-sm text-zinc-600 max-w-2xl">A template is a message Meta has approved in advance. It is the only way to write to someone who has not messaged the shop in the last 24 hours, and each one delivered is charged.</p>
                <div class="flex gap-2">
                    <button class="border border-zinc-300 bg-white px-3 py-2 text-sm flex items-center gap-1.5" @click="loadTemplates(true)"><RefreshCw :class="['w-4 h-4', loadingTemplates ? 'animate-spin' : '']" /> Refresh</button>
                    <button class="bg-gold text-white px-4 py-2 text-sm flex items-center gap-1.5" @click="form.open = true"><Plus class="w-4 h-4" /> New template</button>
                </div>
            </div>
            <p v-if="templatesError" class="bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3 mb-3">{{ templatesError }}</p>

            <div>
                <table class="w-full text-sm bg-white border border-zinc-200">
                    <thead class="text-[10px] tracking-widest uppercase text-zinc-500">
                        <tr class="border-b border-zinc-200">
                            <th class="py-2 px-3 text-left">Name</th><th class="py-2 px-3 text-left">Kind</th><th class="py-2 px-3 text-left">Status</th><th class="py-2 px-3 text-left">Says</th><th class="py-2 px-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!templates.length"><td colspan="5" class="py-6 px-3 text-zinc-500">{{ loadingTemplates ? 'Loading…' : 'No templates on the account yet.' }}</td></tr>
                        <tr v-for="t in templates" :key="t.name + t.language" class="border-b border-zinc-100 align-top">
                            <td class="py-2 px-3 font-mono text-xs">{{ t.name }}<span class="block text-zinc-500">{{ t.language }}</span></td>
                            <td class="py-2 px-3 text-xs">{{ t.category.toLowerCase() }}</td>
                            <td class="py-2 px-3">
                                <span :class="['text-[10px] tracking-widest uppercase px-2 py-0.5', statusClass(t.status)]">{{ t.status.toLowerCase() }}</span>
                                <span v-if="t.rejected_reason && t.rejected_reason !== 'NONE'" class="block text-[11px] text-red-700 mt-1">{{ t.rejected_reason }}</span>
                                <span v-if="t.status === 'APPROVED' && !t.sendable" class="block text-[11px] text-zinc-500 mt-1">Has a header or button to fill — send it from WhatsApp Manager</span>
                            </td>
                            <td class="py-2 px-3 max-w-md"><p class="whitespace-pre-wrap break-words text-zinc-700">{{ t.body }}</p><p v-if="t.footer" class="text-xs text-zinc-500 mt-1">{{ t.footer }}</p></td>
                            <td class="py-2 px-3 text-right"><button class="w-9 h-9 inline-flex items-center justify-center text-zinc-500 hover:text-red-700" :aria-label="`Delete ${t.name}`" @click="removeTemplate(t)"><Trash2 class="w-4 h-4" /></button></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- New chat -->
        <div v-if="newChat.open" class="fixed inset-0 z-50 flex items-center justify-center p-4" @click.self="newChat.open = false">
            <div class="absolute inset-0 bg-black/40" @click="newChat.open = false"></div>
            <div class="relative bg-white w-full max-w-md p-6 space-y-3 max-h-[90dvh] overflow-y-auto">
                <h2 class="text-xl font-serif">Start a chat</h2>
                <p class="text-xs text-zinc-600">A first message has to be an approved template, Meta charges for it, and it may only go to someone who agreed to hear from the shop on WhatsApp.</p>
                <input v-model="newChat.phone" type="tel" placeholder="Their number, e.g. 0771234567 or +263771234567" class="w-full border border-zinc-300 px-3 py-2 text-sm" />
                <select v-model="tplKey" class="w-full border border-zinc-300 px-3 py-2 text-sm bg-white">
                    <option value="">{{ sendable.length ? 'Choose a template…' : 'No approved templates yet' }}</option>
                    <option v-for="t in sendable" :key="t.name + t.language" :value="`${t.name}|${t.language}`">{{ t.name }} ({{ t.language }})</option>
                </select>
                <template v-if="tpl">
                    <input v-for="n in tpl.variables" :key="n" v-model="tplParams[n - 1]" type="text" :placeholder="`What goes in {{${n}}}`" class="w-full border border-zinc-300 px-3 py-2 text-sm" />
                    <p class="text-sm bg-zinc-50 border border-zinc-200 px-3 py-2 whitespace-pre-wrap break-words">{{ tplPreview }}</p>
                </template>
                <p v-if="error" class="text-xs text-red-700">{{ error }}</p>
                <div class="flex justify-end gap-2 pt-1">
                    <button class="border border-zinc-300 px-4 py-2 text-sm" @click="newChat.open = false">Cancel</button>
                    <button class="bg-gold text-white px-4 py-2 text-sm disabled:opacity-40" :disabled="sending || !tpl" @click="startChat">{{ sending ? 'Sending…' : 'Send' }}</button>
                </div>
            </div>
        </div>

        <!-- New template -->
        <div v-if="form.open" class="fixed inset-0 z-50 flex items-center justify-center p-4">
            <div class="absolute inset-0 bg-black/40" @click="form.open = false"></div>
            <div class="relative bg-white w-full max-w-lg p-6 space-y-3 max-h-[90dvh] overflow-y-auto">
                <h2 class="text-xl font-serif">New template</h2>
                <p class="text-xs text-zinc-600">Meta reviews it, usually within minutes, sometimes a day. Write <code v-pre>{{1}}</code>, <code v-pre>{{2}}</code>… where a name or an order number goes. Don't start or end the message with a blank.</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <label class="text-xs text-zinc-600 sm:col-span-2">Name (lowercase, underscores)
                        <input v-model="form.name" type="text" placeholder="back_in_stock" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm font-mono" />
                    </label>
                    <label class="text-xs text-zinc-600">Kind
                        <select v-model="form.category" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm bg-white">
                            <option value="UTILITY">Utility — about their order or account</option>
                            <option value="MARKETING">Marketing — offers, new arrivals (costs more)</option>
                        </select>
                    </label>
                    <label class="text-xs text-zinc-600">Language code
                        <input v-model="form.language" type="text" placeholder="en" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" />
                    </label>
                </div>
                <label class="block text-xs text-zinc-600">Message
                    <textarea v-model="form.body" rows="5" maxlength="1024" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" placeholder="Hi {{1}}, the piece you asked about is back: {{2}}. Reply here if you'd like it kept for you."></textarea>
                </label>
                <div v-if="formBlanks" class="space-y-2">
                    <p class="text-xs text-zinc-600">An example for each blank (Meta needs them to review it):</p>
                    <input v-for="n in formBlanks" :key="n" v-model="form.examples[n - 1]" type="text" :placeholder="`Example for {{${n}}}`" class="w-full border border-zinc-300 px-3 py-2 text-sm" />
                </div>
                <label class="block text-xs text-zinc-600">Small print underneath (optional, 60 letters)
                    <input v-model="form.footer" type="text" maxlength="60" placeholder="Reply STOP to end these messages" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" />
                </label>
                <p v-if="form.error" class="text-xs text-red-700">{{ form.error }}</p>
                <div class="flex justify-end gap-2 pt-1">
                    <button class="border border-zinc-300 px-4 py-2 text-sm" @click="form.open = false">Cancel</button>
                    <button class="bg-gold text-white px-4 py-2 text-sm disabled:opacity-40" :disabled="form.busy || !form.name.trim() || !form.body.trim()" @click="submitTemplate">{{ form.busy ? 'Submitting…' : 'Submit for review' }}</button>
                </div>
            </div>
        </div>
    </div>
</template>
