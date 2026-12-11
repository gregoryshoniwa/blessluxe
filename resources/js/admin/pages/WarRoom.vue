<script>
/**
 * The War Room — the owner's AI staff.
 *
 * A roster of roles (marketing, creative, PR, sales and care, operations,
 * finance), each an AI with a name, a brief, the model it really runs on and
 * the shop's own figures to read. The owner talks to the whole room or to one
 * of them, asks for proposals, accepts or turns them down, hires and dismisses.
 * Every morning they sit without the owner and leave proposals here.
 *
 * They ADVISE — nobody here can post, message a customer or change the shop.
 * Each paid answer is counted against that member: it is their "salary".
 *
 * No queue worker runs in production, so this page drives the work: a message
 * is stored, then each member who should answer is asked in its own request.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import WarRoomSuppliers from '../components/WarRoomSuppliers.vue';
import { Check, Download, ImagePlus, MessageSquare, RefreshCw, Send, UserMinus, UserPlus, Users } from 'lucide-vue-next';

const BLANK = { name: '', title: '', department: 'marketing', profile: '', brief: '', model: 'gemini-3.5-flash-lite', picture_engine: null, desks: ['sales', 'catalogue'], search: false };

export default {
    name: 'AdminWarRoom',
    components: { WarRoomSuppliers, Check, Download, ImagePlus, MessageSquare, RefreshCw, Send, UserMinus, UserPlus, Users },
    data() {
        return {
            loading: true, state: null, tab: 'room', analyticsSaid: '',
            // The conversation on screen: null = the meeting, or a member's id.
            who: null, messages: [], hasMore: false, threadLoading: false, text: '', sending: false, thinking: [],
            topic: '', asking: false,
            proposals: [], pFilter: 'new', pCounts: {}, pTotal: 0, pPage: 1, pLoading: false, notes: {}, busy: {}, briefs: {}, timers: {},
            form: null, saving: false, settings: null, briefText: '', sitting: null,
        };
    },
    computed: {
        staff() { return this.state?.staff || []; },
        active() { return this.staff.filter((m) => m.status === 'active'); },
        byId() { return Object.fromEntries(this.staff.map((m) => [m.id, m])); },
        groups() {
            const out = [];
            for (const [key, name] of Object.entries(this.state?.departments || {})) {
                const people = this.staff.filter((m) => m.department === key);
                if (people.length) out.push({ key, name, people });
            }
            return out;
        },
        current() { return this.who ? this.byId[this.who] : null; },
        payroll() { return this.staff.reduce((s, m) => s + m.salary, 0); },
        on() { return !!this.state?.settings.enabled; },
    },
    watch: {
        tab(t) {
            if (this.$route.query.tab !== t) this.$router.replace({ query: { ...this.$route.query, tab: t } });
            if (t === 'proposals') this.loadProposals();
        },
    },
    async mounted() {
        const t = this.$route.query.tab;
        if (['room', 'proposals', 'suppliers', 'team', 'settings'].includes(t)) this.tab = t;
        if (this.$route.query.analytics) { this.analyticsSaid = String(this.$route.query.analytics); this.$router.replace({ query: { tab: 'settings' } }); }
        await this.load();
        await this.openThread(null);
        if (this.tab === 'proposals') this.loadProposals();
    },
    beforeUnmount() { Object.values(this.timers).forEach(clearTimeout); },
    methods: {
        fail(e, fallback = 'Could not do that.') { toast(e?.message || fallback, { tone: 'error' }); },
        usd(n, d = 2) { return '$' + Number(n || 0).toFixed(d); },
        when(iso) { return iso ? new Date(iso).toLocaleString([], { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''; },
        initials(name) { return (name || '?').split(/\s+/).map((w) => w[0]).slice(0, 2).join('').toUpperCase(); },
        nameOf(id) { return this.byId[id]?.name || 'Someone who has left'; },
        titleOf(id) { return this.byId[id]?.title || ''; },
        apply(state) {
            this.state = state;
            this.settings = { ...state.settings, monthly_cap: state.settings.monthly_cap / 100 };
            this.briefText = state.brief;
        },
        money(m) { if (m && this.state) this.state.money = m; },
        async load() {
            try { this.apply(await api.get('/api/admin/war-room')); } catch (e) { this.fail(e, 'The War Room could not be loaded.'); } finally { this.loading = false; }
        },

        // ── Talking ──
        async openThread(id) {
            this.who = id; this.messages = []; this.threadLoading = true;
            try {
                const d = await api.get('/api/admin/war-room/thread' + (id ? '?staff=' + id : ''));
                this.messages = d.messages; this.hasMore = d.has_more;
                this.scrollDown();
            } catch (e) { this.fail(e); } finally { this.threadLoading = false; }
        },
        async older() {
            if (!this.messages.length) return;
            try {
                const d = await api.get('/api/admin/war-room/thread?before=' + this.messages[0].id + (this.who ? '&staff=' + this.who : ''));
                this.messages = [...d.messages, ...this.messages]; this.hasMore = d.has_more;
            } catch (e) { this.fail(e); }
        },
        scrollDown() { this.$nextTick(() => { const el = this.$refs.thread; if (el) el.scrollTop = el.scrollHeight; }); },
        async send() {
            const body = this.text.trim();
            if (!body || this.sending) return;
            const thread = this.who;
            this.sending = true;
            try {
                const d = await api.post('/api/admin/war-room/say', { body, staff: thread });
                this.text = '';
                if (this.who === thread) { this.messages.push(d.message); this.scrollDown(); }
                // Each member answers in a request of their own, one after another, so each hears the one before.
                this.thinking = [...d.to_answer];
                for (const id of d.to_answer) {
                    try {
                        const a = await api.post('/api/admin/war-room/answer', { staff_id: id, staff: thread });
                        this.money(a.money);
                        if (this.who === thread) { this.messages.push(a.message); this.scrollDown(); }
                    } catch (e) {
                        this.fail(e, this.nameOf(id) + ' could not answer.');
                        if (e.status === 402) break;
                    }
                    this.thinking = this.thinking.filter((x) => x !== id);
                }
                if (!d.to_answer.length) toast('Nobody is on the roster to answer. Hire someone on the Team tab.', { tone: 'error' });
            } catch (e) { this.fail(e); } finally { this.sending = false; this.thinking = []; this.refreshPay(); }
        },
        async askProposal(id, inRoom = false) {
            const topic = this.topic.trim();
            if (!topic || this.asking) return;
            this.asking = true; this.thinking = [id];
            try {
                const d = await api.post(`/api/admin/war-room/staff/${id}/propose`, { topic, room: inRoom });
                this.money(d.money); this.topic = '';
                if (d.message) {
                    if ((inRoom && !this.who) || (!inRoom && this.who === id)) { this.messages.push(d.message); this.scrollDown(); }
                    if (d.message.proposal?.image_brief) this.makePicture(d.message);
                    toast('Proposal ready.');
                }
            } catch (e) { this.fail(e); } finally { this.asking = false; this.thinking = []; this.refreshPay(); }
        },
        async refreshPay() { try { const s = await api.get('/api/admin/war-room'); this.state.staff = s.staff; this.state.money = s.money; this.state.new_proposals = s.new_proposals; } catch { /* the next load will show it */ } },

        // ── Proposals ──
        async loadProposals(page = 1) {
            this.pLoading = true;
            try {
                const d = await api.get(`/api/admin/war-room/proposals?page=${page}` + (this.pFilter ? '&status=' + this.pFilter : ''));
                this.proposals = d.proposals; this.pCounts = d.counts; this.pTotal = d.total; this.pPage = d.page;
                d.proposals.filter((p) => p.image_status === 'making').forEach((p) => this.watchPicture(p.id));
            } catch (e) { this.fail(e); } finally { this.pLoading = false; }
        },
        // A proposal lives in two lists (the thread and the proposals tab): put the new copy in both.
        put(m) {
            for (const list of [this.messages, this.proposals]) {
                const i = list.findIndex((x) => x.id === m.id);
                if (i !== -1) list.splice(i, 1, m);
            }
        },
        async decide(p, status) {
            if (status === 'declined' && !(this.notes[p.id] || '').trim()) {
                const sure = await confirmDialog({ title: 'Turn it down without a reason?', body: 'A reason is what teaches ' + this.nameOf(p.staff_id) + ' — they read it before their next proposal.', confirmLabel: 'Turn down anyway', cancelLabel: 'Write a reason' });
                if (!sure) return;
            }
            try {
                const d = await api.post(`/api/admin/war-room/proposals/${p.id}/decide`, { status, note: this.notes[p.id] ?? null });
                this.put(d.message);
                if (this.tab === 'proposals' && this.pFilter && this.pFilter !== status) this.proposals = this.proposals.filter((x) => x.id !== p.id);
                this.pCounts[p.status] = Math.max(0, (this.pCounts[p.status] || 1) - 1); this.pCounts[status] = (this.pCounts[status] || 0) + 1;
                if (this.state) this.state.new_proposals = this.pCounts.new || 0;
            } catch (e) { this.fail(e); }
        },
        async tick(p, i) {
            try { this.put((await api.post(`/api/admin/war-room/proposals/${p.id}/tick`, { step: i, done: !p.steps_done.includes(i) })).message); } catch (e) { this.fail(e); }
        },
        async makePicture(p) {
            if (this.busy[p.id]) return;
            this.busy[p.id] = true;
            try {
                const d = await api.post(`/api/admin/war-room/proposals/${p.id}/picture`, this.briefs[p.id] ? { brief: this.briefs[p.id] } : {});
                this.money(d.money); this.put(d.message);
                if (d.message.image_status === 'making') this.watchPicture(p.id);
            } catch (e) { this.fail(e); } finally { this.busy[p.id] = false; }
        },
        // Seedream's pictures are queued: ask after one every few seconds until it is there.
        watchPicture(id) {
            clearTimeout(this.timers[id]);
            this.timers[id] = setTimeout(async () => {
                try {
                    const d = await api.get(`/api/admin/war-room/proposals/${id}`);
                    this.put(d.message);
                    if (d.message.image_status === 'making') this.watchPicture(id); else this.refreshPay();
                } catch { this.watchPicture(id); }
            }, 4000);
        },
        async keep(p) {
            try { this.put((await api.post(`/api/admin/war-room/proposals/${p.id}/keep`)).message); toast('Copied to the picture library — choose it for a hero slide at Hero & Top Bar.'); } catch (e) { this.fail(e); }
        },
        discuss(p) {
            this.tab = 'room';
            this.openThread(p.staff_id).then(() => { this.text = `About your proposal "${p.proposal.title}": `; this.$nextTick(() => this.$refs.box?.focus()); });
        },

        // ── Team ──
        edit(m) { this.form = m ? { ...m, desks: [...m.desks] } : { ...BLANK, desks: [...BLANK.desks] }; },
        async saveMember() {
            const f = this.form;
            this.saving = true;
            const body = { name: f.name, title: f.title, department: f.department, profile: f.profile, brief: f.brief, model: f.model, picture_engine: f.picture_engine || null, desks: f.desks, search: !!f.search };
            try {
                this.apply(f.id ? await api.put('/api/admin/war-room/staff/' + f.id, body) : await api.post('/api/admin/war-room/staff', body));
                toast(f.id ? 'Saved.' : f.name + ' has joined the team.');
                this.form = null;
            } catch (e) { this.fail(e); } finally { this.saving = false; }
        },
        async employ(m, active) {
            if (!active && !(await confirmDialog({ title: `Dismiss ${m.name}?`, body: 'They stop answering and stop costing anything. Their past proposals stay, and you can hire them back at any time.', confirmLabel: 'Dismiss', tone: 'danger' }))) return;
            try {
                this.apply(await api.put('/api/admin/war-room/staff/' + m.id, { status: active ? 'active' : 'fired' }));
                toast(active ? m.name + ' is back on the team.' : m.name + ' has been dismissed.');
                if (!active && this.who === m.id) this.openThread(null);
            } catch (e) { this.fail(e); }
        },

        // ── Settings ──
        async save(patch) {
            try { this.apply(await api.put('/api/admin/war-room', patch)); toast('Saved.'); } catch (e) { this.fail(e); }
        },
        async forgetAnalytics() {
            try { this.state.analytics = (await api.delete('/api/admin/war-room/analytics')).connection; this.analyticsSaid = ''; } catch (e) { this.fail(e, 'Could not disconnect.'); }
        },
        saveSettings() {
            const s = this.settings;
            this.save({ monthly_cap: Math.round(Number(s.monthly_cap || 0) * 100), daily: !!s.daily, pictures: !!s.pictures, focus: s.focus || '' });
        },
        // The morning sitting, held now: each member in a request of their own, then the briefing.
        async holdSitting() {
            if (this.sitting) return;
            this.sitting = { done: 0, total: 0, made: 0, now: '' };
            try {
                const d = await api.post('/api/admin/war-room/sitting');
                this.sitting.total = d.to_sit.length;
                for (const id of d.to_sit) {
                    this.sitting.now = this.nameOf(id);
                    try {
                        const r = await api.post(`/api/admin/war-room/staff/${id}/sit`);
                        this.money(r.money);
                        if (r.message) {
                            this.sitting.made++;
                            if (r.message.proposal?.image_brief && this.state.settings.pictures) await this.makePicture(r.message);
                        }
                    } catch (e) { if (e.status === 402) { this.fail(e); break; } }
                    this.sitting.done++;
                }
                this.sitting.now = 'the briefing';
                await api.post('/api/admin/war-room/sitting/close');
                toast(this.sitting.made ? `The sitting is done: ${this.sitting.made} new proposal(s).` : 'The sitting is done. Nobody had anything new to raise.');
                await this.load();
                if (!this.who) this.openThread(null);
                if (this.tab === 'proposals') this.loadProposals();
            } catch (e) { this.fail(e); } finally { this.sitting = null; }
        },
    },
};
</script>

<template>
    <div>
        <header class="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs tracking-widest uppercase text-zinc-500">Headquarters</p>
                <h1 class="text-2xl font-semibold">War Room</h1>
                <p class="text-sm text-zinc-500 mt-1 max-w-3xl">Your AI staff. Talk to the whole room or to one of them, ask for proposals, hire and dismiss. They read the shop's real figures and <b>advise</b> — nobody here can post, message a customer or change anything in the shop. Every name is an AI role, not a real person.</p>
            </div>
            <div v-if="state" class="text-sm text-right shrink-0">
                <label class="inline-flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" :checked="on" @change="save({ enabled: $event.target.checked })" />
                    <span class="font-medium">{{ on ? 'The room is open' : 'The room is closed' }}</span>
                </label>
                <p class="text-xs text-zinc-500 mt-1">Payroll this month {{ usd(state.money.spent) }} of {{ usd(state.money.cap) }}</p>
            </div>
        </header>

        <p v-if="loading" class="text-sm text-zinc-500">Loading…</p>
        <template v-else-if="state">
            <p v-if="!state.ready" class="bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3 mb-4">The Google AI key is not set on the server, so nobody here can answer.</p>
            <p v-else-if="!on" class="bg-amber-50 border border-amber-200 text-amber-900 text-sm px-4 py-3 mb-4">The room is closed: nobody answers and nothing is spent. Tick <b>The room is open</b> to start. You can read everything meanwhile.</p>

            <nav class="scroll-strip flex gap-1 border-b border-zinc-200 mb-4 text-sm">
                <button v-for="t in [['room', 'The room'], ['proposals', 'Proposals'], ['suppliers', 'Suppliers'], ['team', 'Team & salaries'], ['settings', 'Settings & market brief']]" :key="t[0]"
                    :class="['px-4 py-2.5 whitespace-nowrap border-b-2 -mb-px', tab === t[0] ? 'border-zinc-900 font-medium' : 'border-transparent text-zinc-500 hover:text-zinc-800']" @click="tab = t[0]">
                    {{ t[1] }}<span v-if="t[0] === 'proposals' && state.new_proposals" class="ml-1.5 inline-block min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs text-center">{{ state.new_proposals }}</span>
                </button>
            </nav>

            <!-- ── The room ── -->
            <div v-show="tab === 'room'" class="lg:grid lg:grid-cols-[17rem_1fr] lg:gap-4">
                <!-- Who to talk to. A list on a wide screen, a picker on a phone. -->
                <select class="lg:hidden w-full border border-zinc-300 px-3 py-2.5 mb-3 bg-white" :value="who || ''" @change="openThread($event.target.value || null)" aria-label="Who to talk to">
                    <option value="">The meeting room — everyone</option>
                    <optgroup v-for="g in groups" :key="g.key" :label="g.name">
                        <option v-for="m in g.people.filter((x) => x.status === 'active')" :key="m.id" :value="m.id">{{ m.name }} — {{ m.title }}</option>
                    </optgroup>
                </select>
                <aside class="hidden lg:block bg-white border border-zinc-200 self-start max-h-[75dvh] overflow-y-auto">
                    <button :class="['w-full text-left px-3 py-3 flex items-center gap-3 border-b border-zinc-200', !who ? 'bg-zinc-900 text-white' : 'hover:bg-zinc-50']" @click="openThread(null)">
                        <Users class="w-5 h-5 shrink-0" /><span><span class="block text-sm font-medium">The meeting room</span><span :class="['block text-xs', !who ? 'text-zinc-300' : 'text-zinc-500']">{{ active.length }} on the team</span></span>
                    </button>
                    <div v-for="g in groups" :key="g.key">
                        <p class="px-3 pt-3 pb-1 text-[11px] tracking-widest uppercase text-zinc-400">{{ g.name }}</p>
                        <button v-for="m in g.people" :key="m.id" :disabled="m.status !== 'active'"
                            :class="['w-full text-left px-3 py-2 flex items-center gap-2.5', who === m.id ? 'bg-zinc-100' : 'hover:bg-zinc-50', m.status !== 'active' ? 'opacity-40' : '']" @click="openThread(m.id)">
                            <span class="w-8 h-8 rounded-full bg-zinc-900 text-white text-xs flex items-center justify-center shrink-0">{{ initials(m.name) }}</span>
                            <span class="min-w-0"><span class="block text-sm truncate">{{ m.name }}</span><span class="block text-xs text-zinc-500 truncate">{{ m.status === 'active' ? m.title : 'Dismissed' }}</span></span>
                        </button>
                    </div>
                </aside>

                <section class="bg-white border border-zinc-200 flex flex-col min-w-0" style="height: min(75dvh, 52rem)">
                    <div class="px-4 py-3 border-b border-zinc-200 flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-medium truncate">{{ current ? current.name : 'The meeting room' }}</p>
                            <p class="text-xs text-zinc-500 truncate">{{ current ? `${current.title} · ${current.model_name} · ${usd(current.salary)} this month` : 'Say a name to ask that person, "everyone" to hear from all, or just ask — the Chief of Staff decides who answers.' }}</p>
                        </div>
                        <button v-if="!who" class="text-xs border border-zinc-300 px-3 py-2 hover:bg-zinc-50 disabled:opacity-50" :disabled="!on || !!sitting || state.sat_today" @click="holdSitting">
                            {{ sitting ? `Sitting… ${sitting.done}/${sitting.total} (${sitting.now})` : (state.sat_today ? 'Today\'s sitting is done' : 'Hold the morning sitting now') }}
                        </button>
                    </div>

                    <div ref="thread" class="flex-1 overflow-y-auto p-4 space-y-4 bg-zinc-50">
                        <button v-if="hasMore" class="block mx-auto text-xs underline text-zinc-500" @click="older">Earlier messages</button>
                        <p v-if="threadLoading" class="text-sm text-zinc-500">Loading…</p>
                        <p v-else-if="!messages.length" class="text-sm text-zinc-500 max-w-xl">
                            {{ current ? `Nothing said yet. Ask ${current.name.split(' ')[0]} anything about their desk, or ask for a proposal below.` : 'Nothing said yet. Try: "Everyone — what is the one thing stopping us making sales this week?"' }}
                        </p>
                        <div v-for="m in messages" :key="m.id" :class="['flex gap-2.5', m.author === 'owner' ? 'justify-end' : '']">
                            <span v-if="m.author !== 'owner'" class="w-8 h-8 rounded-full bg-zinc-900 text-white text-xs flex items-center justify-center shrink-0 mt-0.5">{{ m.author === 'system' ? '•' : initials(nameOf(m.staff_id)) }}</span>
                            <div :class="['max-w-[46rem] min-w-0 px-3.5 py-2.5 text-sm border', m.author === 'owner' ? 'bg-zinc-900 text-white border-zinc-900' : m.kind === 'briefing' ? 'bg-amber-50 border-amber-200' : 'bg-white border-zinc-200']">
                                <p v-if="m.author === 'staff'" class="text-xs text-zinc-500 mb-1"><b class="text-zinc-800">{{ nameOf(m.staff_id) }}</b> · {{ titleOf(m.staff_id) }}<span v-if="m.kind === 'briefing'"> · Morning briefing</span></p>
                                <template v-if="m.kind === 'proposal' && m.proposal">
                                    <p class="text-[11px] tracking-widest uppercase text-amber-700">Proposal · {{ m.status }}</p>
                                    <p class="font-medium mt-0.5">{{ m.proposal.title }}</p>
                                    <p class="mt-1 text-zinc-700">{{ m.proposal.summary }}</p>
                                    <img v-if="m.image_url" :src="m.image_url" alt="" class="mt-2 max-h-64 w-auto border border-zinc-200" loading="lazy" />
                                    <p v-else-if="m.image_status === 'making'" class="mt-2 text-xs text-zinc-500 animate-pulse">Making the picture…</p>
                                    <button class="mt-2 text-xs underline" @click="tab = 'proposals'; pFilter = m.status || 'new'; loadProposals()">Open it under Proposals</button>
                                </template>
                                <p v-else class="whitespace-pre-wrap break-words">{{ m.body }}</p>
                                <p :class="['text-[11px] mt-1.5', m.author === 'owner' ? 'text-zinc-400' : 'text-zinc-400']">{{ when(m.at) }}<span v-if="m.cost"> · cost {{ usd(m.cost, 3) }}</span></p>
                            </div>
                        </div>
                        <p v-for="id in thinking" :key="'t' + id" class="text-xs text-zinc-500 animate-pulse pl-10">{{ nameOf(id) }} is thinking…</p>
                    </div>

                    <div class="border-t border-zinc-200 p-3 space-y-2">
                        <div class="flex gap-2">
                            <textarea ref="box" v-model="text" rows="2" class="flex-1 min-w-0 border border-zinc-300 px-3 py-2 resize-none" :placeholder="current ? 'Message ' + current.name.split(' ')[0] + '…' : 'Speak to the room…'" :disabled="!on || sending"
                                @keydown.enter.exact.prevent="send"></textarea>
                            <button class="bg-zinc-900 text-white px-4 min-w-11 disabled:opacity-40 inline-flex items-center justify-center" :disabled="!on || sending || !text.trim()" aria-label="Send" @click="send"><Send class="w-4 h-4" /></button>
                        </div>
                        <div v-if="current" class="flex flex-wrap gap-2">
                            <input v-model="topic" class="flex-1 min-w-0 border border-zinc-300 px-3 py-2 text-sm" :placeholder="'Ask ' + current.name.split(' ')[0] + ' for a written proposal on…'" :disabled="!on || asking" @keydown.enter.prevent="askProposal(current.id)" />
                            <button class="border border-zinc-900 px-3 py-2 text-sm disabled:opacity-40" :disabled="!on || asking || !topic.trim()" @click="askProposal(current.id)">{{ asking ? 'Writing…' : 'Ask for a proposal' }}</button>
                        </div>
                        <p v-if="current" class="text-xs text-zinc-500">{{ current.picture_engine ? `${current.name.split(' ')[0]}'s proposals come with a picture (${current.picture_name}, about ${usd(current.picture_cost)} each).` : 'A proposal is one paid answer on ' + current.model_name + '.' }}</p>
                    </div>
                </section>
            </div>

            <!-- ── Proposals ── -->
            <div v-show="tab === 'proposals'">
                <div class="flex flex-wrap gap-2 mb-4 text-sm">
                    <button v-for="f in [['new', 'New'], ['accepted', 'Accepted — to do'], ['done', 'Done'], ['declined', 'Turned down'], ['', 'All']]" :key="f[0]"
                        :class="['px-3 py-2 border', pFilter === f[0] ? 'bg-zinc-900 text-white border-zinc-900' : 'bg-white border-zinc-300']" @click="pFilter = f[0]; loadProposals()">
                        {{ f[1] }}<span v-if="f[0] && pCounts[f[0]]" class="ml-1 opacity-70">{{ pCounts[f[0]] }}</span>
                    </button>
                </div>
                <p v-if="pLoading && !proposals.length" class="text-sm text-zinc-500">Loading…</p>
                <p v-else-if="!proposals.length" class="text-sm text-zinc-500 bg-white border border-zinc-200 px-4 py-6">Nothing here. Proposals arrive from the morning sitting, or when you ask someone for one in The room.</p>

                <article v-for="p in proposals" :key="p.id" class="bg-white border border-zinc-200 mb-4">
                    <div class="p-4 lg:grid lg:grid-cols-[1fr_22rem] lg:gap-6">
                        <div class="min-w-0">
                            <p class="text-xs text-zinc-500"><b class="text-zinc-800">{{ nameOf(p.staff_id) }}</b> · {{ titleOf(p.staff_id) }} · {{ when(p.at) }}<span v-if="p.cost"> · cost {{ usd(p.cost, 3) }}</span></p>
                            <h2 class="text-lg font-semibold mt-1">{{ p.proposal.title }}</h2>
                            <p v-if="p.proposal.asked" class="text-xs text-zinc-500 mt-0.5">You asked: {{ p.proposal.asked }}</p>
                            <p class="mt-2 text-sm">{{ p.proposal.summary }}</p>
                            <p v-if="p.proposal.why" class="mt-2 text-sm text-zinc-600"><b>Why now:</b> {{ p.proposal.why }}</p>
                            <ol v-if="p.proposal.steps?.length" class="mt-3 space-y-1.5 text-sm">
                                <li v-for="(s, i) in p.proposal.steps" :key="i" class="flex gap-2">
                                    <button v-if="p.status === 'accepted' || p.status === 'done'" :class="['w-5 h-5 mt-0.5 border shrink-0 inline-flex items-center justify-center', p.steps_done.includes(i) ? 'bg-emerald-600 border-emerald-600 text-white' : 'border-zinc-400']" :aria-label="'Step ' + (i + 1) + ' done'" @click="tick(p, i)"><Check v-if="p.steps_done.includes(i)" class="w-3.5 h-3.5" /></button>
                                    <span v-else class="text-zinc-400 w-5 shrink-0">{{ i + 1 }}.</span>
                                    <span :class="p.steps_done.includes(i) ? 'line-through text-zinc-400' : ''">{{ s }}</span>
                                </li>
                            </ol>
                            <dl class="mt-3 grid gap-x-6 gap-y-1 sm:grid-cols-2 text-sm">
                                <div v-if="p.proposal.cost"><dt class="text-xs text-zinc-500">What it needs</dt><dd>{{ p.proposal.cost }}</dd></div>
                                <div v-if="p.proposal.measure"><dt class="text-xs text-zinc-500">How we'll know it worked</dt><dd>{{ p.proposal.measure }}</dd></div>
                            </dl>
                            <p class="mt-3 text-xs text-zinc-500">Written by an AI from the shop's figures. Check any number before you act on it — you carry it out; nothing here changes the shop.</p>
                        </div>

                        <div class="mt-4 lg:mt-0 min-w-0">
                            <template v-if="p.proposal.image_brief !== undefined || byId[p.staff_id]?.picture_engine">
                                <a v-if="p.image_url" :href="p.image_url" target="_blank" rel="noopener"><img :src="p.image_url" alt="The proposal's picture" class="w-full border border-zinc-200" loading="lazy" /></a>
                                <div v-else class="aspect-video bg-zinc-100 border border-zinc-200 flex items-center justify-center text-xs text-zinc-500 px-4 text-center">
                                    {{ p.image_status === 'making' || busy[p.id] ? 'Making the picture…' : p.image_status === 'failed' ? (p.image_error || 'The picture could not be made.') : 'No picture yet.' }}
                                </div>
                                <textarea v-model="briefs[p.id]" rows="3" class="mt-2 w-full border border-zinc-300 px-2 py-1.5 text-xs" :placeholder="p.proposal.image_brief || 'Describe the picture…'"></textarea>
                                <div class="mt-1 flex flex-wrap gap-2 text-xs">
                                    <button v-if="byId[p.staff_id]?.status === 'active' && byId[p.staff_id]?.picture_engine" class="border border-zinc-300 px-2.5 py-2 inline-flex items-center gap-1.5 disabled:opacity-40" :disabled="!on || busy[p.id] || p.image_status === 'making'" @click="makePicture(p)">
                                        <ImagePlus class="w-3.5 h-3.5" />{{ p.image_url ? 'Make it again' : 'Make the picture' }} (about {{ usd(byId[p.staff_id].picture_cost) }})
                                    </button>
                                    <a v-if="p.image_url" :href="p.image_url" download class="border border-zinc-300 px-2.5 py-2 inline-flex items-center gap-1.5"><Download class="w-3.5 h-3.5" />Download</a>
                                    <button v-if="p.image_url && (p.proposal.shape || 'wide') === 'wide'" class="border border-zinc-300 px-2.5 py-2 disabled:opacity-40" :disabled="p.proposal.kept" @click="keep(p)">{{ p.proposal.kept ? 'In the picture library' : 'Keep for the website hero' }}</button>
                                </div>
                                <p v-if="p.image_url" class="mt-1 text-[11px] text-zinc-500">A mood picture made with AI — the clothes in it are invented, not pieces we sell. Say "made with AI" wherever it is used.</p>
                            </template>
                        </div>
                    </div>

                    <div class="px-4 py-3 border-t border-zinc-200 bg-zinc-50 flex flex-wrap items-center gap-2 text-sm">
                        <template v-if="p.status === 'new'">
                            <input v-model="notes[p.id]" class="flex-1 min-w-[12rem] border border-zinc-300 px-3 py-2" placeholder="A note or reason (they read it next time)" />
                            <button class="bg-zinc-900 text-white px-4 py-2" @click="decide(p, 'accepted')">Accept</button>
                            <button class="border border-zinc-300 bg-white px-4 py-2" @click="decide(p, 'declined')">Turn down</button>
                        </template>
                        <template v-else>
                            <span :class="['px-2 py-1 text-xs', p.status === 'declined' ? 'bg-zinc-200' : p.status === 'done' ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900']">{{ p.status === 'accepted' ? 'Accepted — to do' : p.status === 'done' ? 'Done' : 'Turned down' }}</span>
                            <span v-if="p.owner_note" class="text-xs text-zinc-600 min-w-0 break-words">“{{ p.owner_note }}”</span>
                            <span class="flex-1"></span>
                            <button v-if="p.status === 'accepted'" class="bg-emerald-700 text-white px-4 py-2" @click="decide(p, 'done')">Mark done</button>
                            <button class="text-xs underline text-zinc-500" @click="decide(p, 'new')">Reopen</button>
                        </template>
                        <button class="border border-zinc-300 bg-white px-3 py-2 inline-flex items-center gap-1.5" :disabled="byId[p.staff_id]?.status !== 'active'" @click="discuss(p)"><MessageSquare class="w-4 h-4" />Discuss</button>
                    </div>
                </article>
                <div v-if="pTotal > 12" class="flex items-center gap-3 text-sm">
                    <button class="border border-zinc-300 bg-white px-3 py-2 disabled:opacity-40" :disabled="pPage <= 1" @click="loadProposals(pPage - 1)">Newer</button>
                    <span class="text-zinc-500">Page {{ pPage }} of {{ Math.ceil(pTotal / 12) }}</span>
                    <button class="border border-zinc-300 bg-white px-3 py-2 disabled:opacity-40" :disabled="pPage * 12 >= pTotal" @click="loadProposals(pPage + 1)">Older</button>
                </div>
            </div>

            <!-- ── Suppliers: the two who write to people outside the shop ── -->
            <WarRoomSuppliers v-if="tab === 'suppliers'" />

            <!-- ── Team & salaries ── -->
            <div v-show="tab === 'team'">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <p class="text-sm text-zinc-600 max-w-3xl">A "salary" is what that member's AI really cost this month — every answer, proposal and picture is counted against them. Dearer models think better; change anyone's model, brief or desk, dismiss them, or hire a role of your own.</p>
                    <button class="bg-zinc-900 text-white px-4 py-2.5 text-sm inline-flex items-center gap-2" @click="edit(null)"><UserPlus class="w-4 h-4" />Hire someone</button>
                </div>
                <p class="text-sm mb-4">Payroll this month: <b>{{ usd(state.money.spent) }}</b> of a {{ usd(state.money.cap) }} cap · {{ active.length }} working, {{ staff.length - active.length }} dismissed.</p>

                <section v-for="g in groups" :key="g.key" class="mb-6">
                    <h2 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">{{ g.name }}</h2>
                    <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        <div v-for="m in g.people" :key="m.id" :class="['bg-white border border-zinc-200 p-4 flex flex-col', m.status !== 'active' ? 'opacity-60' : '']">
                            <div class="flex items-start gap-3">
                                <span class="w-11 h-11 rounded-full bg-zinc-900 text-white text-sm flex items-center justify-center shrink-0">{{ initials(m.name) }}</span>
                                <div class="min-w-0">
                                    <p class="font-medium">{{ m.name }} <span v-if="m.status !== 'active'" class="text-xs bg-zinc-200 px-1.5 py-0.5 ml-1">Dismissed</span></p>
                                    <p class="text-sm text-zinc-600">{{ m.title }}</p>
                                </div>
                            </div>
                            <p class="text-sm text-zinc-600 mt-3">{{ m.profile }}</p>
                            <dl class="mt-3 text-sm space-y-1">
                                <div class="flex justify-between gap-3"><dt class="text-zinc-500">Runs on</dt><dd class="text-right">{{ m.model_name }}<span v-if="m.search"> + Google Search</span></dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-zinc-500">Model price</dt><dd class="text-right">{{ usd(m.price_in) }} in · {{ usd(m.price_out) }} out, per million tokens</dd></div>
                                <div v-if="m.picture_name" class="flex justify-between gap-3"><dt class="text-zinc-500">Pictures by</dt><dd class="text-right">{{ m.picture_name }} · about {{ usd(m.picture_cost) }} each</dd></div>
                                <div class="flex justify-between gap-3 border-t border-zinc-100 pt-1.5 mt-1.5"><dt class="font-medium">Salary this month</dt><dd class="font-semibold">{{ usd(m.salary, m.salary && m.salary < 0.1 ? 3 : 2) }}</dd></div>
                                <div class="flex justify-between gap-3 text-xs text-zinc-500"><dt>{{ m.calls }} paid answers this month</dt><dd>last month {{ usd(m.salary_last) }}</dd></div>
                            </dl>
                            <div class="mt-auto pt-3 flex flex-wrap gap-2 text-sm">
                                <button v-if="m.status === 'active'" class="border border-zinc-300 px-3 py-2" @click="tab = 'room'; openThread(m.id)">Talk</button>
                                <button class="border border-zinc-300 px-3 py-2" @click="edit(m)">Change</button>
                                <button v-if="m.status === 'active'" class="border border-red-200 text-red-700 px-3 py-2 inline-flex items-center gap-1.5" @click="employ(m, false)"><UserMinus class="w-4 h-4" />Dismiss</button>
                                <button v-else class="bg-zinc-900 text-white px-3 py-2" @click="employ(m, true)">Hire back</button>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

            <!-- ── Settings & the market brief ── -->
            <div v-show="tab === 'settings'" class="grid gap-4 xl:grid-cols-2">
                <section class="bg-white border border-zinc-200 p-4 space-y-4 self-start">
                    <h2 class="text-xs tracking-widest uppercase text-zinc-500">How the room runs</h2>
                    <label class="block text-sm">Your standing goal — everyone is told it
                        <textarea v-model="settings.focus" rows="2" maxlength="600" class="mt-1 w-full border border-zinc-300 px-3 py-2"></textarea>
                    </label>
                    <label class="block text-sm">Most the whole team may cost in a month (US$)
                        <input v-model="settings.monthly_cap" type="number" min="0" max="1000" step="1" class="mt-1 w-full sm:w-40 border border-zinc-300 px-3 py-2 block" />
                        <span class="text-xs text-zinc-500">A hard stop: at the cap nobody answers until next month or until you raise it. Spent so far: {{ usd(state.money.spent) }}.</span>
                    </label>
                    <label class="flex items-start gap-2 text-sm"><input v-model="settings.daily" type="checkbox" class="mt-1" /><span><b>Sit every morning without me</b> (06:30 Harare). Each member reads their figures and leaves one proposal, or nothing; the Chief of Staff writes a briefing and the bell rings once. About 5–15 cents a morning with the full team.</span></label>
                    <label class="flex items-start gap-2 text-sm"><input v-model="settings.pictures" type="checkbox" class="mt-1" /><span><b>The designers attach a picture</b> to their morning proposal (about 4–7 cents each).</span></label>
                    <button class="bg-zinc-900 text-white px-4 py-2.5 text-sm" @click="saveSettings">Save</button>
                    <div v-if="state.analytics" class="border-t border-zinc-200 pt-4 text-sm space-y-2">
                        <h3 class="text-xs tracking-widest uppercase text-zinc-500">Google Analytics for the IT team</h3>
                        <p v-if="analyticsSaid" class="bg-amber-50 border border-amber-200 px-3 py-2">{{ analyticsSaid }}</p>
                        <template v-if="state.analytics.connected">
                            <p>Connected<span v-if="state.analytics.property_name"> to <b>{{ state.analytics.property_name }}</b></span> (property {{ state.analytics.property }}). The team reads visits, where they came from, devices and pages — totals only, read-only.</p>
                            <button v-if="!state.analytics.by_key" class="border border-zinc-300 px-3 py-2" @click="forgetAnalytics">Disconnect</button>
                        </template>
                        <template v-else>
                            <p>The site already sends its visits to Google. Connect here so the IT team can <b>read</b> them; until then they are told the numbers are not on record.</p>
                            <a v-if="state.analytics.can_connect" href="/api/admin/war-room/analytics/connect" class="inline-block bg-gold text-white px-4 py-2.5">Connect Google Analytics</a>
                            <p v-else class="text-zinc-500">Google sign-in is not set up on this server.</p>
                            <p class="text-xs text-zinc-500 break-words">Sign in with the Google account that owns the BLESSLUXE property. First, on the Google Cloud project: enable the “Google Analytics Data API” and the “Google Analytics Admin API”, and add this address to the OAuth client’s authorised redirect URIs: <code>{{ state.analytics.redirect_uri }}</code></p>
                        </template>
                    </div>
                    <p class="text-xs text-zinc-500">
                        {{ state.last_daily ? 'The scheduler last called in ' + when(state.last_daily) + '.' : 'The scheduler has never called in — the morning sitting only runs by itself once the Scheduler is switched on for the site (Laravel Cloud → environment → Scheduler). Until then, use "Hold the morning sitting now" in The room.' }}
                    </p>
                </section>

                <section class="bg-white border border-zinc-200 p-4 self-start">
                    <h2 class="text-xs tracking-widest uppercase text-zinc-500">The market brief</h2>
                    <p class="text-sm text-zinc-600 mt-2">What marketing, PR and the analyst are handed as background: the research on what works for fashion sellers, and the plan to the first 100 sales. Rewrite it as you learn — add your real follower counts, what an advert cost, what sold.</p>
                    <textarea v-model="briefText" rows="22" maxlength="12000" class="mt-3 w-full border border-zinc-300 px-3 py-2 text-sm font-mono leading-relaxed"></textarea>
                    <div class="mt-2 flex flex-wrap gap-3 items-center">
                        <button class="bg-zinc-900 text-white px-4 py-2.5 text-sm" @click="save({ brief: briefText })">Save the brief</button>
                        <button class="text-xs underline text-zinc-500" @click="save({ brief: '' })">Put back the researched brief</button>
                    </div>
                </section>
            </div>

            <!-- ── Hire / change a member ── -->
            <div v-if="form" class="fixed inset-0 z-50 bg-black/50 flex items-start justify-center overflow-y-auto p-3 sm:p-6" @click.self="form = null">
                <form class="bg-white w-full max-w-2xl p-5 space-y-3" @submit.prevent="saveMember">
                    <h2 class="text-lg font-semibold">{{ form.id ? 'Change ' + form.name : 'Hire someone' }}</h2>
                    <p class="text-xs text-zinc-500">An AI role, not a real person: give it an invented name. Never a real person's name or career.</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block text-sm">Name<input v-model="form.name" required maxlength="80" class="mt-1 w-full border border-zinc-300 px-3 py-2" /></label>
                        <label class="block text-sm">Job title<input v-model="form.title" required maxlength="120" class="mt-1 w-full border border-zinc-300 px-3 py-2" /></label>
                        <label class="block text-sm">Department
                            <select v-model="form.department" class="mt-1 w-full border border-zinc-300 px-3 py-2 bg-white"><option v-for="(name, key) in state.departments" :key="key" :value="key">{{ name }}</option></select>
                        </label>
                        <label class="block text-sm">Runs on
                            <select v-model="form.model" class="mt-1 w-full border border-zinc-300 px-3 py-2 bg-white">
                                <option v-for="o in state.options.models" :key="o.id" :value="o.id">{{ o.name }} — {{ usd(o.in) }} / {{ usd(o.out) }} per M · {{ o.for }}</option>
                            </select>
                        </label>
                    </div>
                    <label class="block text-sm">Experience to work at (shown on their card)
                        <textarea v-model="form.profile" rows="2" maxlength="800" class="mt-1 w-full border border-zinc-300 px-3 py-2" placeholder="Plays a … with 10 years of …"></textarea>
                    </label>
                    <label class="block text-sm">How they work — their instructions
                        <textarea v-model="form.brief" rows="4" maxlength="2000" class="mt-1 w-full border border-zinc-300 px-3 py-2" placeholder="What they are responsible for, what a good answer from them looks like."></textarea>
                    </label>
                    <fieldset class="text-sm">
                        <legend class="mb-1">The shop's figures they are handed</legend>
                        <div class="grid gap-1 sm:grid-cols-2">
                            <label v-for="(label, key) in state.options.desks" :key="key" class="flex items-start gap-2"><input v-model="form.desks" type="checkbox" :value="key" class="mt-1" /><span>{{ label }}</span></label>
                        </div>
                    </fieldset>
                    <div class="grid gap-3 sm:grid-cols-2 text-sm">
                        <label class="block">Makes pictures with
                            <select v-model="form.picture_engine" class="mt-1 w-full border border-zinc-300 px-3 py-2 bg-white">
                                <option :value="null">Nothing — words only</option>
                                <option v-for="o in state.options.pictures" :key="o.id" :value="o.id" :disabled="!o.ready">{{ o.name }} — about {{ usd(o.cost) }} a picture{{ o.ready ? '' : ' (no key on the server)' }}</option>
                            </select>
                        </label>
                        <label class="flex items-start gap-2 sm:mt-6"><input v-model="form.search" type="checkbox" class="mt-1" /><span>May look things up on Google (about 1.4 cents a search on top)</span></label>
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="border border-zinc-300 px-4 py-2.5 text-sm" @click="form = null">Cancel</button>
                        <button class="bg-zinc-900 text-white px-4 py-2.5 text-sm disabled:opacity-40" :disabled="saving">{{ saving ? 'Saving…' : form.id ? 'Save' : 'Hire' }}</button>
                    </div>
                </form>
            </div>
        </template>
    </div>
</template>
