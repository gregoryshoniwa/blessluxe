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
import WarRoomOutreach from '../components/WarRoomOutreach.vue';
import { Check, Download, ImagePlus, MessageSquare, RefreshCw, Search, Send, ShieldCheck, UserMinus, UserPlus, Users, Wrench, X } from 'lucide-vue-next';

// One colour per department (whole class names, so Tailwind keeps them).
const TONES = {
    executive: { bg: 'bg-zinc-900', line: 'border-zinc-900' }, marketing: { bg: 'bg-rose-700', line: 'border-rose-700' },
    creative: { bg: 'bg-purple-700', line: 'border-purple-700' }, pr: { bg: 'bg-amber-700', line: 'border-amber-700' },
    sales: { bg: 'bg-emerald-700', line: 'border-emerald-700' }, operations: { bg: 'bg-sky-700', line: 'border-sky-700' },
    sourcing: { bg: 'bg-orange-700', line: 'border-orange-700' }, it: { bg: 'bg-indigo-700', line: 'border-indigo-700' },
    finance: { bg: 'bg-teal-700', line: 'border-teal-700' }, other: { bg: 'bg-zinc-600', line: 'border-zinc-600' },
};
// How strong, and how dear, each model is: the five little bars.
const TIERS = { 'gemini-3.5-flash-lite': 1, 'gemini-3.6-flash': 2, 'gemini-3.8-flash': 2, 'gemini-4-hydrogen': 3, 'gemini-4-neon': 4, 'gemini-4-carbon': 5 };

const BLANK = { name: '', title: '', department: 'marketing', profile: '', brief: '', model: 'gemini-3.5-flash-lite', picture_engine: null, desks: ['sales', 'catalogue'], search: false };

export default {
    name: 'AdminWarRoom',
    components: { WarRoomSuppliers, WarRoomOutreach, Check, Download, ImagePlus, MessageSquare, RefreshCw, Search, Send, ShieldCheck, UserMinus, UserPlus, Users, Wrench, X },
    data() {
        return {
            loading: true, state: null, tab: 'room', analyticsSaid: '', teamView: 'chart', selected: null, record: null,
            // The conversation on screen: null = the meeting, or a member's id.
            who: null, messages: [], hasMore: false, threadLoading: false, text: '', sending: false, thinking: [],
            topic: '', asking: false,
            proposals: [], pFilter: 'new', pCounts: {}, pTotal: 0, pPage: 1, pLoading: false, notes: {}, busy: {}, briefs: {}, timers: {},
            form: null, saving: false, settings: null, briefText: '', sitting: null, chatOpen: false, seats: {}, minutes: [],
            // What members asked to change: waiting for a yes or a no, then the history.
            actions: { pending: [], decided: [], total: 0, page: 1, per: 15 }, aLoading: false, aNotes: {}, deciding: {}, toolsOf: null, doing: {},
            goal: null, goalSaving: false,
        };
    },
    computed: {
        staff() { return this.state?.staff || []; },
        active() { return this.staff.filter((m) => m.status === 'active'); },
        byId() { return Object.fromEntries(this.staff.map((m) => [m.id, m])); },
        goals() { return this.state?.goals || []; },
        goalById() { return Object.fromEntries(this.goals.map((g) => [g.id, g])); },
        behind() { return this.goals.filter((g) => g.status === 'active' && g.pace === 'behind').length; },
        groups() {
            const out = [];
            for (const [key, name] of Object.entries(this.state?.departments || {})) {
                const people = this.staff.filter((m) => m.department === key);
                if (people.length) out.push({ key, name, people });
            }
            return out;
        },
        current() { return this.who ? this.byId[this.who] : null; },
        raisedToday() { return Object.values(this.state?.today || {}).filter((x) => x.state === 'raised').length; },
        passedToday() { return Object.values(this.state?.today || {}).filter((x) => x.state === 'passed').length; },
        chief() { return this.staff.find((m) => m.key === 'chief') || null; },
        // Every department under the chair, with what it cost this month.
        branches() {
            return this.groups.map((g) => ({ ...g, people: g.people.filter((m) => m.key !== 'chief') }))
                .filter((g) => g.people.length)
                .map((g) => ({ ...g, pay: g.people.reduce((t, m) => t + m.salary, 0) }));
        },
        byPay() { return [...this.staff].sort((a, b) => b.salary - a.salary || a.name.localeCompare(b.name)); },
        card() { return this.selected ? this.byId[this.selected] || null : null; },
        colleagues() { return this.card ? this.staff.filter((m) => m.department === this.card.department && m.id !== this.card.id) : []; },
        payMax() { return Math.max(0.0001, ...(this.record?.pay || []).map((x) => x.cost)); },
        payroll() { return this.staff.reduce((s, m) => s + m.salary, 0); },
        on() { return !!this.state?.settings.enabled; },
        // The member whose tools are being shown, grouped by what a tool may do.
        toolbox() {
            const m = this.toolsOf ? this.byId[this.toolsOf] : null;
            if (!m) return null;
            const of = (kind) => (m.tools || []).filter((t) => t.kind === kind);
            return { member: m, groups: [
                { title: 'Uses freely — only reads', note: 'Nothing in the shop changes. Never shown a customer\'s name, phone, email or address.', tools: of('read') },
                { title: 'Their own notebook', note: 'What they keep for next time, and how they ask you for more.', tools: of('note') },
                { title: 'Needs your approval every time', note: 'Calling one only puts a request under Approvals. Nothing happens until you press Approve.', tools: of('action') },
            ].filter((g) => g.tools.length) };
        },
    },
    watch: {
        tab(t) {
            if (this.$route.query.tab !== t) this.$router.replace({ query: { ...this.$route.query, tab: t } });
            if (t === 'proposals') this.loadProposals();
            if (t === 'approvals') this.loadActions();
        },
    },
    async mounted() {
        const t = this.$route.query.tab;
        if (['room', 'goals', 'approvals', 'proposals', 'suppliers', 'team', 'settings'].includes(t)) this.tab = t;
        if (this.$route.query.analytics) { this.analyticsSaid = String(this.$route.query.analytics); this.$router.replace({ query: { tab: 'settings' } }); }
        await this.load();
        await this.openThread(null);
        if (this.tab === 'proposals') this.loadProposals();
        if (this.tab === 'approvals') this.loadActions();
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

        // ── Goals: the owner sets them; every member works to them ──
        newGoal() {
            const lead = this.staff.find((m) => m.key === 'chief' && m.status === 'active');
            this.goal = { id: null, title: '', why: '', metric: 'paid_orders', target: '', starts_on: new Date().toISOString().slice(0, 10), due_on: '', lead_staff_id: lead?.id || '' };
        },
        editGoal(g) { this.goal = { id: g.id, title: g.title, why: g.why || '', metric: g.metric || '', target: g.target ?? '', starts_on: g.starts_on, due_on: g.due_on || '', lead_staff_id: g.lead_staff_id || '' }; },
        async saveGoal() {
            if (this.goalSaving) return;
            this.goalSaving = true;
            try {
                const body = { ...this.goal, metric: this.goal.metric || null, target: this.goal.metric && this.goal.target !== '' ? Number(this.goal.target) : null, due_on: this.goal.due_on || null, lead_staff_id: this.goal.lead_staff_id || null };
                const d = this.goal.id ? await api.put('/api/admin/war-room/goals/' + this.goal.id, body) : await api.post('/api/admin/war-room/goals', body);
                this.state.goals = d.goals; this.goal = null;
                toast('Saved. Every member works to it from their next answer.');
            } catch (e) { this.fail(e); } finally { this.goalSaving = false; }
        },
        async goalStatus(g, status) {
            try { this.state.goals = (await api.put('/api/admin/war-room/goals/' + g.id, { status })).goals; } catch (e) { this.fail(e); }
        },
        async dropGoal(g) {
            if (!(await confirmDialog({ title: 'Delete this goal?', body: 'Proposals that named it keep their words but lose the link.', confirmLabel: 'Delete', cancelLabel: 'Keep it' }))) return;
            try { this.state.goals = (await api.delete('/api/admin/war-room/goals/' + g.id)).goals; } catch (e) { this.fail(e); }
        },
        fmtGoal(g, v) { return v === null || v === undefined ? '—' : (g.unit === 'dollars' ? '$' + Number(v).toLocaleString() : Number(v).toLocaleString()); },
        askChief(text) {
            const chief = this.staff.find((m) => m.key === 'chief' && m.status === 'active');
            this.openChat(chief ? chief.id : null).then(() => { this.text = text; });
        },
        async load() {
            try { this.apply(await api.get('/api/admin/war-room')); } catch (e) { this.fail(e, 'The War Room could not be loaded.'); } finally { this.loading = false; }
        },

        // ── Talking ──
        // The conversation is a panel over the floor: there when asked for, out of the way otherwise.
        openChat(id) { this.chatOpen = true; return this.openThread(id).then(() => this.$nextTick(() => this.$refs.box?.focus())); },
        // A seat on the floor: what this sitting has it doing, else what it did earlier today.
        seat(id) { return this.seats[id] || (this.state?.today?.[id] ? this.state.today[id] : { state: 'idle' }); },
        minute(kind, text, cost = 0) { this.minutes.unshift({ kind, text, cost, at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' }) }); },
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
                        // A member who goes to their tools answers in steps: each is its own request, and says what they are doing.
                        let a = await this.step({ staff_id: id, staff: thread });
                        while (a.pending) {
                            this.doing = { ...this.doing, [id]: a.doing.join(', ') };
                            this.money(a.money); this.scrollDown();
                            a = await this.step({ staff_id: id, staff: thread, resume: a.pending });
                        }
                        delete this.doing[id];
                        if (a.message.actions?.length) this.state.pending_actions = (this.state.pending_actions || 0) + a.message.actions.length;
                        this.money(a.money);
                        if (this.who === thread) { this.messages.push(a.message); this.scrollDown(); }
                    } catch (e) {
                        this.fail(e, this.nameOf(id) + ' could not answer.');
                        if (e.status === 402) break;
                    }
                    this.thinking = this.thinking.filter((x) => x !== id);
                }
                if (!d.to_answer.length) toast('Nobody is on the roster to answer. Hire someone on the Team tab.', { tone: 'error' });
            } catch (e) { this.fail(e); } finally { this.sending = false; this.thinking = []; this.doing = {}; this.refreshPay(); }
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
        // One step of an answer. If the host cut it off (502/503/504) it is asked once more — the server kept its place.
        async step(body) {
            try { return await api.post('/api/admin/war-room/answer', body); }
            catch (e) {
                if (![502, 503, 504].includes(e.status)) throw e;
                try { return await api.post('/api/admin/war-room/answer', body); }
                catch (again) {
                    if ([502, 503, 504].includes(again.status)) again.message = 'That took too long this time. Ask again — a shorter question helps.';
                    throw again;
                }
            }
        },
        async refreshPay() { try { const s = await api.get('/api/admin/war-room'); this.state.staff = s.staff; this.state.money = s.money; this.state.new_proposals = s.new_proposals; this.state.pending_actions = s.pending_actions; this.state.telegram = s.telegram; } catch { /* the next load will show it */ } },

        // ── Approvals: what a member asked to change ──
        async loadActions(page = 1) {
            this.aLoading = true;
            try { this.actions = await api.get('/api/admin/war-room/actions?page=' + page); } catch (e) { this.fail(e); } finally { this.aLoading = false; }
        },
        // One decided action replaces its copy wherever it is on screen: the list and the chat.
        putAction(a) {
            this.actions.pending = this.actions.pending.filter((x) => x.id !== a.id);
            if (!this.actions.decided.some((x) => x.id === a.id)) this.actions.decided.unshift(a);
            for (const m of this.messages) { const i = (m.actions || []).findIndex((x) => x.id === a.id); if (i >= 0) m.actions.splice(i, 1, a); }
        },
        async approve(a) {
            if (this.deciding[a.id]) return;
            this.deciding[a.id] = 'yes';
            try {
                const d = await api.post(`/api/admin/war-room/actions/${a.id}/approve`);
                this.putAction(d.action); this.state.pending_actions = d.pending;
                toast(d.message, d.ok ? {} : { tone: 'error' });
                if (a.tool === 'request_tool') this.refreshPay();
            } catch (e) { this.fail(e); } finally { delete this.deciding[a.id]; }
        },
        async decline(a) {
            if (this.deciding[a.id]) return;
            this.deciding[a.id] = 'no';
            try {
                const d = await api.post(`/api/admin/war-room/actions/${a.id}/decline`, { note: this.aNotes[a.id] || '' });
                this.putAction(d.action); this.state.pending_actions = d.pending;
                toast('Turned down. Nothing was changed.');
            } catch (e) { this.fail(e); } finally { delete this.deciding[a.id]; }
        },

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
            this.openChat(p.staff_id).then(() => { this.text = `About your proposal "${p.proposal.title}": `; this.$nextTick(() => this.$refs.box?.focus()); });
        },

        // ── Team ──
        tone(dep) { return TONES[dep] || TONES.other; },
        tier(model) { return TIERS[model] || 1; },
        modelFor(id) { return (this.state?.options.models || []).find((o) => o.id === id)?.for || ''; },
        deskName(key) { const [a, ...b] = String(this.state?.options.desks?.[key] || key).split(': '); return [a, b.join(': ')]; },
        day(iso) { return iso ? new Date(iso).toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' }) : '—'; },
        async openCard(m) {
            this.selected = m.id;
            this.record = null;
            try {
                const d = await api.get('/api/admin/war-room/staff/' + m.id);
                if (this.selected === m.id) this.record = d.record;
            } catch (e) { this.fail(e, 'Their file could not be opened.'); }
        },
        talkTo(m) { this.selected = null; this.tab = 'room'; this.openChat(m.id); },
        askFrom(m) { this.selected = null; this.tab = 'room'; this.openChat(m.id).then(() => this.$nextTick(() => this.$refs.topic?.focus?.())); },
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
            try { this.state.analytics = (await api.del('/api/admin/war-room/analytics')).connection; this.analyticsSaid = ''; } catch (e) { this.fail(e, 'Could not disconnect.'); }
        },
        saveSettings() {
            const s = this.settings;
            this.save({ monthly_cap: Math.round(Number(s.monthly_cap || 0) * 100), daily: !!s.daily, pictures: !!s.pictures, focus: s.focus || '' });
        },
        // The morning sitting, held now: each member in a request of their own, then the briefing.
        async holdSitting() {
            if (this.sitting) return;
            this.sitting = { done: 0, total: 0, made: 0, nowId: null, phase: 'start', cost: 0, secs: 0 };
            this.seats = {}; this.minutes = [];
            const tick = setInterval(() => { if (this.sitting) this.sitting.secs++; }, 1000);
            try {
                const d = await api.post('/api/admin/war-room/sitting');
                this.sitting.total = d.to_sit.length;
                for (const id of d.to_sit) this.seats[id] = { state: 'waiting' };
                this.minute('note', d.to_sit.length ? `The sitting opens: ${d.to_sit.length} to hear from.` : 'Everyone has already sat today; only the briefing is left.');
                for (const id of d.to_sit) {
                    const m = this.byId[id] || { name: 'Someone', desks: [] };
                    const first = m.name.split(' ')[0];
                    const reads = (m.desks || []).map((k) => this.deskName(k)[0].toLowerCase()).join(', ');
                    this.sitting.nowId = id; this.sitting.phase = 'reading'; this.sitting.secs = 0;
                    this.seats[id] = { state: 'working', note: (m.search ? 'Looking things up online, then reading ' : 'Reading ') + (reads || 'their notes') + '…' };
                    try {
                        const r = await api.post(`/api/admin/war-room/staff/${id}/sit`);
                        this.money(r.money);
                        if (r.message) {
                            this.sitting.made++; this.sitting.cost += r.message.cost || 0;
                            this.seats[id] = { state: 'raised', id: r.message.id, title: r.message.proposal?.title || 'A proposal' };
                            this.minute('raised', `${m.name} raised: “${this.seats[id].title}”`, r.message.cost);
                            if (r.message.proposal?.image_brief && this.state.settings.pictures) {
                                this.sitting.phase = 'picture';
                                this.minute('working', `${first} is having a picture made for it.`);
                                await this.makePicture(r.message);
                                const made = this.proposals.find((x) => x.id === r.message.id) || r.message;
                                if (made.image_url) this.seats[id] = { ...this.seats[id], image_url: made.image_url };
                            }
                        } else {
                            this.seats[id] = { state: 'passed' };
                            this.minute('passed', `${m.name} read ${reads || 'their notes'} and had nothing new to raise.`);
                        }
                    } catch (e) {
                        this.seats[id] = { state: 'failed', note: e.status === 402 ? 'Stopped: the month\'s cap is reached' : 'Could not answer this time' };
                        this.minute('failed', `${m.name} could not answer${e.status === 402 ? ' — the month\'s cap is reached, so the sitting stops here' : ''}.`);
                        if (e.status === 402) { this.fail(e); break; }
                    }
                    this.sitting.done++;
                }
                this.sitting.nowId = null; this.sitting.phase = 'briefing'; this.sitting.secs = 0;
                this.minute('working', `${this.chief ? this.chief.name : 'The chair'} is writing the briefing.`);
                const c = await api.post('/api/admin/war-room/sitting/close');
                this.minute('note', 'The briefing is written. The sitting is closed.', c.message?.cost || 0);
                toast(this.sitting.made ? `The sitting is done: ${this.sitting.made} new proposal(s).` : 'The sitting is done. Nobody had anything new to raise.');
                await this.load();
                this.seats = {};
                if (!this.who) this.openThread(null);
                if (this.tab === 'proposals') this.loadProposals();
            } catch (e) { this.fail(e); } finally { clearInterval(tick); this.sitting = null; }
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
                <p class="text-sm text-zinc-500 mt-1 max-w-3xl">Your AI staff. Talk to the whole room or to one of them, ask for proposals, hire and dismiss. They search the web and read the shop's records freely; anything that would <b>change</b> the shop waits under Approvals for your yes. Nobody here can move money, message a customer or post in public. Every name is an AI role, not a real person.</p>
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
                <button v-for="t in [['room', 'The room'], ['goals', 'Goals'], ['approvals', 'Approvals'], ['proposals', 'Proposals'], ['suppliers', 'Suppliers'], ['outreach', 'Outreach'], ['team', 'Team & salaries'], ['settings', 'Settings & market brief']]" :key="t[0]"
                    :class="['px-4 py-2.5 whitespace-nowrap border-b-2 -mb-px', tab === t[0] ? 'border-zinc-900 font-medium' : 'border-transparent text-zinc-500 hover:text-zinc-800']" @click="tab = t[0]">
                    {{ t[1] }}<span v-if="t[0] === 'proposals' && state.new_proposals" class="ml-1.5 inline-block min-w-5 px-1.5 rounded-full bg-amber-500 text-white text-xs text-center">{{ state.new_proposals }}</span><span v-if="t[0] === 'goals' && behind" class="ml-1.5 inline-block min-w-5 px-1.5 rounded-full bg-red-600 text-white text-xs text-center" :title="behind + ' behind'">{{ behind }}</span><span v-if="t[0] === 'approvals' && state.pending_actions" class="ml-1.5 inline-block min-w-5 px-1.5 rounded-full bg-red-600 text-white text-xs text-center">{{ state.pending_actions }}</span>
                </button>
            </nav>

            <!-- ── Goals: the owner's; every member is told them and works to them ── -->
            <div v-show="tab === 'goals'">
                <div class="flex flex-wrap items-start justify-between gap-3 mb-4">
                    <div class="max-w-2xl">
                        <h2 class="font-medium">The company's goals</h2>
                        <p class="text-sm text-zinc-600 mt-1">Every member is told these and where each stands. Each proposal names the goal it moves, the morning briefing reports on them, and whoever leads a goal answers for it. Numbers are counted from the shop's own records since each goal's start — the AI never makes them up.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <button class="border border-zinc-300 px-4 min-h-11 text-sm hover:border-zinc-900" @click="askChief('Suggest three goals for the next 90 days, each with a number we can count from our records (paid orders, sales, new accounts, series sizes taken, series filled, or WhatsApp yeses), a target and who should lead it. Base them on our figures.')">Ask the Chief of Staff to suggest goals</button>
                        <button class="bg-zinc-900 text-white px-4 min-h-11 text-sm" @click="newGoal">Add a goal</button>
                    </div>
                </div>

                <form v-if="goal" class="border border-zinc-300 bg-white p-4 mb-4 grid gap-3 md:grid-cols-2" @submit.prevent="saveGoal">
                    <label class="md:col-span-2 text-sm">Goal
                        <input v-model="goal.title" required maxlength="160" placeholder="e.g. Reach 100 paid orders" class="mt-1 w-full border border-zinc-300 px-3 h-11" />
                    </label>
                    <label class="md:col-span-2 text-sm">Why it matters <span class="text-zinc-500">(optional — the team reads it)</span>
                        <textarea v-model="goal.why" maxlength="1000" rows="2" class="mt-1 w-full border border-zinc-300 px-3 py-2"></textarea>
                    </label>
                    <label class="text-sm">Counted by
                        <select v-model="goal.metric" class="mt-1 w-full border border-zinc-300 px-3 h-11 bg-white">
                            <option v-for="m in state.options.metrics" :key="m.id" :value="m.id">{{ m.name }}</option>
                            <option value="">No number — I'll judge it myself</option>
                        </select>
                    </label>
                    <label v-if="goal.metric" class="text-sm">Target ({{ state.options.metrics.find((m) => m.id === goal.metric)?.unit }})
                        <input v-model="goal.target" type="number" min="1" required class="mt-1 w-full border border-zinc-300 px-3 h-11" />
                    </label>
                    <div v-else></div>
                    <label class="text-sm">Counting from
                        <input v-model="goal.starts_on" type="date" required class="mt-1 w-full border border-zinc-300 px-3 h-11" />
                    </label>
                    <label class="text-sm">Due by <span class="text-zinc-500">(optional)</span>
                        <input v-model="goal.due_on" type="date" class="mt-1 w-full border border-zinc-300 px-3 h-11" />
                    </label>
                    <label class="text-sm md:col-span-2">Led by
                        <select v-model="goal.lead_staff_id" class="mt-1 w-full border border-zinc-300 px-3 h-11 bg-white">
                            <option value="">Nobody in particular</option>
                            <option v-for="m in active" :key="m.id" :value="m.id">{{ m.name }} — {{ m.title }}</option>
                        </select>
                    </label>
                    <div class="md:col-span-2 flex flex-wrap gap-2">
                        <button :disabled="goalSaving" class="bg-zinc-900 text-white px-5 min-h-11 text-sm disabled:opacity-40">{{ goalSaving ? 'Saving…' : 'Save goal' }}</button>
                        <button type="button" class="border border-zinc-300 px-5 min-h-11 text-sm" @click="goal = null">Cancel</button>
                    </div>
                </form>

                <p v-if="!goals.length && !goal" class="text-sm text-zinc-500 border border-dashed border-zinc-300 p-6 text-center">No goals yet. Until you set some, the team works to the standing goal in Settings: “{{ state.settings.focus }}”</p>
                <ul v-else class="grid gap-3 lg:grid-cols-2">
                    <li v-for="g in goals" :key="g.id" :class="['border bg-white p-4', g.status !== 'active' ? 'opacity-60 border-zinc-200' : g.pace === 'behind' ? 'border-red-300' : 'border-zinc-200']">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-xs text-zinc-500">{{ g.ref }}<template v-if="g.lead"> · led by {{ g.lead }}</template><template v-if="g.status !== 'active'"> · {{ g.status === 'done' ? 'Done' : 'Dropped' }}</template></p>
                                <p class="font-medium leading-snug mt-0.5">{{ g.title }}</p>
                            </div>
                            <span v-if="g.pace" :class="['shrink-0 text-xs px-2 py-1', g.pace === 'behind' ? 'bg-red-100 text-red-800' : g.pace === 'reached' ? 'bg-emerald-600 text-white' : 'bg-emerald-100 text-emerald-800']">{{ g.pace === 'behind' ? 'Behind' : g.pace === 'reached' ? 'Reached' : 'On track' }}</span>
                        </div>
                        <template v-if="g.metric">
                            <p class="mt-3 text-sm"><span class="text-2xl font-semibold tabular-nums">{{ fmtGoal(g, g.value) }}</span> <span class="text-zinc-500">of {{ fmtGoal(g, g.target) }} {{ g.unit === 'dollars' ? '' : g.unit }}</span></p>
                            <div class="mt-2 h-2 bg-zinc-100" role="progressbar" :aria-valuenow="g.pct" aria-valuemin="0" aria-valuemax="100"><div :class="['h-2', g.pace === 'behind' ? 'bg-red-500' : 'bg-emerald-600']" :style="{ width: (g.pct || 0) + '%' }"></div></div>
                            <p class="mt-1 text-xs text-zinc-500">{{ g.metric_name }} since {{ g.starts_on }}<template v-if="g.due_on"> · due {{ g.due_on }}<template v-if="g.days_left !== null"> ({{ g.days_left }} days left)</template></template></p>
                        </template>
                        <p v-else class="mt-3 text-xs text-zinc-500">No number — you judge it.<template v-if="g.due_on"> Due {{ g.due_on }}.</template></p>
                        <p v-if="g.why" class="mt-2 text-sm text-zinc-600">{{ g.why }}</p>
                        <div class="mt-3 flex flex-wrap gap-2 text-sm">
                            <button class="border border-zinc-300 px-3 min-h-10 hover:border-zinc-900" @click="editGoal(g)">Edit</button>
                            <template v-if="g.status === 'active'">
                                <button class="border border-zinc-300 px-3 min-h-10 hover:border-zinc-900" @click="askChief('Where are we on ' + g.ref + ' (' + g.title + ')? What is the team doing about it, and what should I do this week?')">Ask how it's going</button>
                                <button class="border border-zinc-300 px-3 min-h-10 hover:border-zinc-900" @click="goalStatus(g, 'done')">Mark done</button>
                                <button class="border border-zinc-300 px-3 min-h-10 hover:border-zinc-900" @click="goalStatus(g, 'dropped')">Drop</button>
                            </template>
                            <button v-else class="border border-zinc-300 px-3 min-h-10 hover:border-zinc-900" @click="goalStatus(g, 'active')">Make active again</button>
                            <button class="px-3 min-h-10 text-red-700 hover:underline" @click="dropGoal(g)">Delete</button>
                        </div>
                    </li>
                </ul>
            </div>

            <!-- ── The room: the floor first, a conversation only when asked for ── -->
            <div v-show="tab === 'room'">
                <!-- What is happening, in one band. -->
                <section class="bg-zinc-900 text-white p-4 sm:p-5 mb-4">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-[11px] tracking-widest uppercase text-gold">{{ sitting ? 'The morning sitting — live' : (state.sat_today ? 'Today\'s sitting is done' : 'The floor') }}</p>
                            <p class="text-lg mt-1">
                                <template v-if="sitting">{{ sitting.phase === 'briefing' ? `${chief ? chief.name.split(' ')[0] : 'The chair'} is writing the briefing…` : (sitting.nowId ? `${nameOf(sitting.nowId)} ${sitting.phase === 'picture' ? 'is having the picture made' : 'is reading their figures'}…` : 'Calling the room to order…') }}</template>
                                <template v-else-if="state.sat_today">{{ raisedToday }} raised something today, {{ passedToday }} had nothing new.</template>
                                <template v-else>{{ active.length }} at their desks. Nobody has sat today.</template>
                            </p>
                            <p class="text-xs text-zinc-400 mt-1">
                                <template v-if="sitting">{{ sitting.done }} of {{ sitting.total }} heard · {{ sitting.made }} proposal{{ sitting.made === 1 ? '' : 's' }} so far · this sitting has cost {{ usd(sitting.cost, 3) }} · {{ sitting.secs }}s on this one</template>
                                <template v-else>{{ state.new_proposals }} proposal{{ state.new_proposals === 1 ? '' : 's' }} waiting for you · {{ usd(state.money.spent) }} of {{ usd(state.money.cap) }} spent this month</template>
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button class="bg-gold text-white px-4 py-2.5 text-sm disabled:opacity-40" :disabled="!on || !!sitting || state.sat_today" @click="holdSitting">{{ sitting ? 'Sitting…' : (state.sat_today ? 'Sat today' : 'Hold the morning sitting') }}</button>
                            <button class="border border-white/40 px-4 py-2.5 text-sm inline-flex items-center gap-2 disabled:opacity-40" :disabled="!on" @click="openChat(null)"><MessageSquare class="w-4 h-4" />Talk to the room</button>
                            <button v-if="state.new_proposals" class="border border-white/40 px-4 py-2.5 text-sm" @click="tab = 'proposals'">Read the proposals</button>
                        </div>
                    </div>
                    <div v-if="sitting" class="h-1.5 bg-white/15 mt-4"><div class="h-full bg-gold transition-all duration-500" :style="{ width: (sitting.total ? 100 * (sitting.done + (sitting.phase === 'briefing' ? 0 : 0.4)) / (sitting.total + 1) : 3) + '%' }"></div></div>
                </section>

                <div class="xl:grid xl:grid-cols-[1fr_22rem] xl:gap-4 items-start">
                    <!-- The seats, department by department. -->
                    <div class="space-y-4 min-w-0">
                        <section v-if="state.briefing && !sitting" class="bg-amber-50 border border-amber-200 p-4">
                            <p class="text-[11px] tracking-widest uppercase text-amber-700">{{ chief ? chief.name : 'The chair' }}'s briefing · {{ when(state.briefing.at) }}</p>
                            <p class="text-sm mt-1.5 whitespace-pre-wrap">{{ state.briefing.body }}</p>
                        </section>

                        <section v-for="g in groups" :key="g.key">
                            <h2 class="text-xs tracking-widest uppercase text-zinc-500 mb-2 flex items-center gap-2"><span :class="['w-2.5 h-2.5', tone(g.key).bg]"></span>{{ g.name }}</h2>
                            <div class="grid gap-2 sm:grid-cols-2 2xl:grid-cols-3">
                                <div v-for="m in g.people.filter((x) => x.status === 'active')" :key="m.id"
                                    :class="['bg-white border p-3 flex gap-3 transition-colors', seat(m.id).state === 'working' ? 'border-gold shadow-md' : seat(m.id).state === 'raised' ? 'border-emerald-300' : 'border-zinc-200', seat(m.id).state === 'passed' ? 'opacity-70' : '']">
                                    <span class="relative shrink-0 self-start">
                                        <span :class="['w-10 h-10 rounded-full text-white text-xs flex items-center justify-center', tone(g.key).bg]">{{ initials(m.name) }}</span>
                                        <span v-if="seat(m.id).state === 'working'" class="absolute -inset-1 rounded-full border-2 border-gold animate-ping"></span>
                                        <span :class="['absolute -bottom-0.5 -right-0.5 w-3.5 h-3.5 rounded-full border-2 border-white', { working: 'bg-gold', raised: 'bg-emerald-500', passed: 'bg-zinc-300', waiting: 'bg-zinc-200', failed: 'bg-red-500', idle: 'bg-zinc-200' }[seat(m.id).state]]"></span>
                                    </span>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-sm font-medium truncate">{{ m.name }}</p>
                                        <p class="text-xs text-zinc-500 truncate">{{ m.title }}</p>
                                        <p :class="['text-xs mt-1.5', { working: 'text-amber-700', raised: 'text-emerald-700', failed: 'text-red-700' }[seat(m.id).state] || 'text-zinc-500']">
                                            <template v-if="seat(m.id).state === 'working'"><span class="animate-pulse">{{ seat(m.id).note }}</span></template>
                                            <template v-else-if="seat(m.id).state === 'raised'"><b>Raised:</b> {{ seat(m.id).title }}</template>
                                            <template v-else-if="seat(m.id).state === 'passed'">Nothing new to raise today</template>
                                            <template v-else-if="seat(m.id).state === 'waiting'">Waiting their turn</template>
                                            <template v-else-if="seat(m.id).state === 'failed'">{{ seat(m.id).note }}</template>
                                            <template v-else>At their desk</template>
                                        </p>
                                        <img v-if="seat(m.id).image_url" :src="seat(m.id).image_url" alt="" class="mt-2 h-20 w-auto border border-zinc-200" loading="lazy" />
                                        <div class="flex flex-wrap gap-x-3 gap-y-1 mt-2 text-xs">
                                            <button class="underline disabled:opacity-40" :disabled="!on" @click="openChat(m.id)">Talk</button>
                                            <button v-if="seat(m.id).state === 'raised'" class="underline" @click="tab = 'proposals'; pFilter = 'new'; loadProposals()">Read it</button>
                                            <button class="underline text-zinc-500" @click="openCard(m)">Their file</button>
                                            <button class="ml-auto inline-flex items-center gap-1 text-zinc-600 hover:text-zinc-900 -my-2 py-2 pl-2" :aria-label="m.name + '\'s tools'" :title="m.name.split(' ')[0] + '\'s tools'" @click="toolsOf = m.id"><Wrench class="w-3.5 h-3.5" />{{ (m.tools || []).length }}</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>
                    </div>

                    <!-- The minutes: one line per thing that happened, newest first. -->
                    <aside class="bg-white border border-zinc-200 mt-4 xl:mt-0 xl:sticky xl:top-4">
                        <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Minutes</h2>
                        <ul v-if="minutes.length" class="max-h-[60dvh] overflow-y-auto divide-y divide-zinc-100 text-sm">
                            <li v-for="(l, i) in minutes" :key="i" class="px-4 py-2.5 flex gap-2.5">
                                <span :class="['w-2 h-2 rounded-full mt-1.5 shrink-0', { raised: 'bg-emerald-500', passed: 'bg-zinc-300', working: 'bg-gold', failed: 'bg-red-500', note: 'bg-zinc-900' }[l.kind]]"></span>
                                <span class="min-w-0"><span class="block">{{ l.text }}</span><span class="text-[11px] text-zinc-400">{{ l.at }}<span v-if="l.cost"> · {{ usd(l.cost, 3) }}</span></span></span>
                            </li>
                        </ul>
                        <p v-else class="px-4 py-4 text-sm text-zinc-500">Nothing yet. Hold the morning sitting and each member's turn appears here as it happens: who read what, who raised something, and what it cost.</p>
                    </aside>
                </div>
            </div>

            <!-- ── A conversation, only when the owner opens one ── -->
            <div v-show="chatOpen && tab === 'room'" class="fixed inset-0 z-40 bg-black/40" @click.self="chatOpen = false">
                <div class="absolute inset-y-0 right-0 w-full sm:w-[38rem] shadow-xl">
                <section class="bg-white flex flex-col min-w-0 h-full">
                    <div class="px-4 py-3 border-b border-zinc-200 flex flex-wrap items-center justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-medium truncate">{{ current ? current.name : 'The meeting room' }}</p>
                            <p class="text-xs text-zinc-500 truncate">{{ current ? `${current.title} · ${current.model_name} · ${usd(current.salary)} this month` : 'Say a name to ask that person, "everyone" to hear from all, or just ask — the Chief of Staff decides who answers.' }}</p>
                        </div>
                        <div class="flex items-center gap-1">
                            <select class="border border-zinc-300 px-2 py-2 bg-white text-sm max-w-[11rem]" :value="who || ''" aria-label="Who to talk to" @change="openThread($event.target.value || null)">
                                <option value="">Everyone</option>
                                <optgroup v-for="g in groups" :key="g.key" :label="g.name">
                                    <option v-for="m in g.people.filter((x) => x.status === 'active')" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </optgroup>
                            </select>
                            <button v-if="current" class="w-11 h-11 flex items-center justify-center" :aria-label="current.name + '\'s tools'" title="Their tools" @click="toolsOf = current.id"><Wrench class="w-5 h-5" /></button>
                            <button class="w-11 h-11 flex items-center justify-center" aria-label="Close the conversation" @click="chatOpen = false"><X class="w-5 h-5" /></button>
                        </div>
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
                                <div v-if="m.actions && m.actions.length" class="mt-2.5 space-y-2">
                                    <template v-for="a in m.actions" :key="a.id">
                                    <div :class="['border p-3 text-sm', a.status === 'pending' ? 'border-amber-300 bg-amber-50' : a.status === 'done' ? 'border-emerald-200 bg-emerald-50' : a.status === 'failed' ? 'border-red-200 bg-red-50' : 'border-zinc-200 bg-zinc-50']">
                                        <p class="text-[11px] tracking-widest uppercase text-zinc-600 flex items-center gap-1.5"><ShieldCheck class="w-3.5 h-3.5" />{{ { pending: 'Needs your approval', running: 'Being done…', done: 'Approved and done', failed: 'Approved — but it could not be done', declined: 'Turned down' }[a.status] }} · {{ a.tool_label }}</p>
                                        <p class="font-medium mt-1 break-words">{{ a.title }}</p>
                                        <p v-if="a.reason" class="mt-1 text-zinc-700"><span class="text-zinc-500">Why:</span> {{ a.reason }}</p>
                                        <img v-if="a.image" :src="a.image" alt="" class="mt-2 max-h-40 w-auto border border-zinc-200" loading="lazy" referrerpolicy="no-referrer" />
                                        <p v-if="a.summary" class="mt-2 whitespace-pre-wrap break-words text-zinc-700 bg-white/70 border border-zinc-200 px-2.5 py-2 text-[13px] max-h-72 overflow-y-auto">{{ a.summary }}</p>
                                        <p v-if="a.result" class="mt-2 break-words"><span class="text-zinc-500">{{ a.status === 'declined' ? 'You said:' : 'Result:' }}</span> {{ a.result }}</p>
                                        <div v-if="a.status === 'pending'" class="mt-3 flex flex-wrap gap-2">
                                            <button class="bg-zinc-900 text-white px-4 py-2.5 inline-flex items-center gap-1.5 disabled:opacity-40" :disabled="!!deciding[a.id]" @click="approve(a)"><Check class="w-4 h-4" />{{ deciding[a.id] === 'yes' ? 'Doing it…' : 'Approve' }}</button>
                                            <input v-model="aNotes[a.id]" class="flex-1 min-w-[9rem] border border-zinc-300 px-3 py-2 bg-white" placeholder="Why not (they will remember)" :aria-label="'Why you turn down: ' + a.title" />
                                            <button class="border border-zinc-400 px-4 py-2.5 bg-white disabled:opacity-40" :disabled="!!deciding[a.id]" @click="decline(a)">Turn down</button>
                                        </div>
                                        <p v-else-if="a.decided_at" class="text-[11px] text-zinc-500 mt-1.5">{{ when(a.decided_at) }}<span v-if="a.decided_by"> · {{ a.decided_by }}</span></p>
                                    </div>
                                    </template>
                                </div>
                                <p v-if="m.tools && m.tools.length" class="text-[11px] mt-1.5 text-zinc-500 flex flex-wrap items-center gap-x-1.5"><Wrench class="w-3 h-3" />Used: {{ m.tools.join(' · ') }}</p>
                                <p :class="['text-[11px] mt-1.5', m.author === 'owner' ? 'text-zinc-400' : 'text-zinc-400']">{{ when(m.at) }}<span v-if="m.cost"> · cost {{ usd(m.cost, 3) }}</span></p>
                            </div>
                        </div>
                        <p v-for="id in thinking" :key="'t' + id" class="text-xs text-zinc-500 animate-pulse pl-10">{{ nameOf(id) }} {{ doing[id] ? 'used: ' + doing[id] + ' — and is carrying on…' : 'is thinking…' }}</p>
                    </div>

                    <div class="border-t border-zinc-200 p-3 space-y-2">
                        <div class="flex gap-2">
                            <textarea ref="box" v-model="text" rows="2" class="flex-1 min-w-0 border border-zinc-300 px-3 py-2 resize-none" :placeholder="current ? 'Message ' + current.name.split(' ')[0] + '…' : 'Speak to the room…'" :disabled="!on || sending"
                                @keydown.enter.exact.prevent="send"></textarea>
                            <button class="bg-zinc-900 text-white px-4 min-w-11 disabled:opacity-40 inline-flex items-center justify-center" :disabled="!on || sending || !text.trim()" aria-label="Send" @click="send"><Send class="w-4 h-4" /></button>
                        </div>
                        <div v-if="current" class="flex flex-wrap gap-2">
                            <input ref="topic" v-model="topic" class="flex-1 min-w-0 border border-zinc-300 px-3 py-2 text-sm" :placeholder="'Ask ' + current.name.split(' ')[0] + ' for a written proposal on…'" :disabled="!on || asking" @keydown.enter.prevent="askProposal(current.id)" />
                            <button class="border border-zinc-900 px-3 py-2 text-sm disabled:opacity-40" :disabled="!on || asking || !topic.trim()" @click="askProposal(current.id)">{{ asking ? 'Writing…' : 'Ask for a proposal' }}</button>
                        </div>
                        <p v-if="current" class="text-xs text-zinc-500">{{ current.picture_engine ? `${current.name.split(' ')[0]}'s proposals come with a picture (${current.picture_name}, about ${usd(current.picture_cost)} each).` : 'A proposal is one paid answer on ' + current.model_name + '.' }}</p>
                    </div>
                </section>
                </div>
            </div>

            <!-- ── Approvals: what a member asked to change. Nothing here has happened until Approve is pressed. ── -->
            <div v-show="tab === 'approvals'" class="max-w-4xl">
                <div class="bg-white border border-zinc-200 p-4 mb-4 text-sm text-zinc-700">
                    <p><b>Your team reads freely and changes nothing by itself.</b> When a member wants to change the shop — a banner, a piece's wording, an FAQ, a WhatsApp template, a menu link, a draft series from a supplier's Telegram post — it is listed here first, written from the shop's own records, and happens only when you press Approve.</p>
                    <p class="mt-1.5 text-zinc-500">Nobody in the room can move money, message a customer, post in public, change a price or change the software — not even with approval.<span v-if="state.telegram && state.telegram.length"> Telegram channels watched each morning: {{ state.telegram.join(', ') }}.</span></p>
                </div>
                <p v-if="aLoading && !actions.pending.length && !actions.decided.length" class="text-sm text-zinc-500">Loading…</p>
                <template v-else>
                    <h2 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">Waiting for you ({{ actions.pending.length }})</h2>
                    <p v-if="!actions.pending.length" class="text-sm text-zinc-500 mb-6">Nothing is waiting. Ask someone in the room to do something — "change the home banner to…", "draft the new posts from @channel" — and it will appear here.</p>
                    <div v-else class="space-y-3 mb-6">
                        <div v-for="a in actions.pending" :key="a.id">
                            <p class="text-xs text-zinc-500 mb-1"><b class="text-zinc-800">{{ nameOf(a.staff_id) }}</b> · {{ titleOf(a.staff_id) }} · {{ when(a.at) }}</p>
                            <div :class="['border p-3 text-sm', a.status === 'pending' ? 'border-amber-300 bg-amber-50' : a.status === 'done' ? 'border-emerald-200 bg-emerald-50' : a.status === 'failed' ? 'border-red-200 bg-red-50' : 'border-zinc-200 bg-zinc-50']">
                                <p class="text-[11px] tracking-widest uppercase text-zinc-600 flex items-center gap-1.5"><ShieldCheck class="w-3.5 h-3.5" />{{ { pending: 'Needs your approval', running: 'Being done…', done: 'Approved and done', failed: 'Approved — but it could not be done', declined: 'Turned down' }[a.status] }} · {{ a.tool_label }}</p>
                                <p class="font-medium mt-1 break-words">{{ a.title }}</p>
                                <p v-if="a.reason" class="mt-1 text-zinc-700"><span class="text-zinc-500">Why:</span> {{ a.reason }}</p>
                                <img v-if="a.image" :src="a.image" alt="" class="mt-2 max-h-40 w-auto border border-zinc-200" loading="lazy" referrerpolicy="no-referrer" />
                                <p v-if="a.summary" class="mt-2 whitespace-pre-wrap break-words text-zinc-700 bg-white/70 border border-zinc-200 px-2.5 py-2 text-[13px] max-h-72 overflow-y-auto">{{ a.summary }}</p>
                                <p v-if="a.result" class="mt-2 break-words"><span class="text-zinc-500">{{ a.status === 'declined' ? 'You said:' : 'Result:' }}</span> {{ a.result }}</p>
                                <div v-if="a.status === 'pending'" class="mt-3 flex flex-wrap gap-2">
                                    <button class="bg-zinc-900 text-white px-4 py-2.5 inline-flex items-center gap-1.5 disabled:opacity-40" :disabled="!!deciding[a.id]" @click="approve(a)"><Check class="w-4 h-4" />{{ deciding[a.id] === 'yes' ? 'Doing it…' : 'Approve' }}</button>
                                    <input v-model="aNotes[a.id]" class="flex-1 min-w-[9rem] border border-zinc-300 px-3 py-2 bg-white" placeholder="Why not (they will remember)" :aria-label="'Why you turn down: ' + a.title" />
                                    <button class="border border-zinc-400 px-4 py-2.5 bg-white disabled:opacity-40" :disabled="!!deciding[a.id]" @click="decline(a)">Turn down</button>
                                </div>
                                <p v-else-if="a.decided_at" class="text-[11px] text-zinc-500 mt-1.5">{{ when(a.decided_at) }}<span v-if="a.decided_by"> · {{ a.decided_by }}</span></p>
                            </div>
                        </div>
                    </div>
                    <template v-if="actions.decided.length">
                        <h2 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">Decided</h2>
                        <div class="space-y-3">
                            <div v-for="a in actions.decided" :key="a.id">
                                <p class="text-xs text-zinc-500 mb-1"><b class="text-zinc-800">{{ nameOf(a.staff_id) }}</b> · {{ when(a.at) }}</p>
                                <div :class="['border p-3 text-sm', a.status === 'pending' ? 'border-amber-300 bg-amber-50' : a.status === 'done' ? 'border-emerald-200 bg-emerald-50' : a.status === 'failed' ? 'border-red-200 bg-red-50' : 'border-zinc-200 bg-zinc-50']">
                                    <p class="text-[11px] tracking-widest uppercase text-zinc-600 flex items-center gap-1.5"><ShieldCheck class="w-3.5 h-3.5" />{{ { pending: 'Needs your approval', running: 'Being done…', done: 'Approved and done', failed: 'Approved — but it could not be done', declined: 'Turned down' }[a.status] }} · {{ a.tool_label }}</p>
                                    <p class="font-medium mt-1 break-words">{{ a.title }}</p>
                                    <p v-if="a.reason" class="mt-1 text-zinc-700"><span class="text-zinc-500">Why:</span> {{ a.reason }}</p>
                                    <img v-if="a.image" :src="a.image" alt="" class="mt-2 max-h-40 w-auto border border-zinc-200" loading="lazy" referrerpolicy="no-referrer" />
                                    <p v-if="a.summary" class="mt-2 whitespace-pre-wrap break-words text-zinc-700 bg-white/70 border border-zinc-200 px-2.5 py-2 text-[13px] max-h-72 overflow-y-auto">{{ a.summary }}</p>
                                    <p v-if="a.result" class="mt-2 break-words"><span class="text-zinc-500">{{ a.status === 'declined' ? 'You said:' : 'Result:' }}</span> {{ a.result }}</p>
                                    <div v-if="a.status === 'pending'" class="mt-3 flex flex-wrap gap-2">
                                        <button class="bg-zinc-900 text-white px-4 py-2.5 inline-flex items-center gap-1.5 disabled:opacity-40" :disabled="!!deciding[a.id]" @click="approve(a)"><Check class="w-4 h-4" />{{ deciding[a.id] === 'yes' ? 'Doing it…' : 'Approve' }}</button>
                                        <input v-model="aNotes[a.id]" class="flex-1 min-w-[9rem] border border-zinc-300 px-3 py-2 bg-white" placeholder="Why not (they will remember)" :aria-label="'Why you turn down: ' + a.title" />
                                        <button class="border border-zinc-400 px-4 py-2.5 bg-white disabled:opacity-40" :disabled="!!deciding[a.id]" @click="decline(a)">Turn down</button>
                                    </div>
                                    <p v-else-if="a.decided_at" class="text-[11px] text-zinc-500 mt-1.5">{{ when(a.decided_at) }}<span v-if="a.decided_by"> · {{ a.decided_by }}</span></p>
                                </div>
                            </div>
                        </div>
                        <div v-if="actions.total > actions.per" class="flex items-center gap-3 mt-4 text-sm">
                            <button class="border border-zinc-300 px-3 py-2 disabled:opacity-40" :disabled="actions.page <= 1" @click="loadActions(actions.page - 1)">Newer</button>
                            <span class="text-zinc-500">Page {{ actions.page }} of {{ Math.ceil(actions.total / actions.per) }}</span>
                            <button class="border border-zinc-300 px-3 py-2 disabled:opacity-40" :disabled="actions.page * actions.per >= actions.total" @click="loadActions(actions.page + 1)">Older</button>
                        </div>
                    </template>
                </template>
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
                                <div v-if="p.proposal.goal && goalById[p.proposal.goal]"><dt class="text-xs text-zinc-500">Moves the goal</dt><dd>{{ goalById[p.proposal.goal].ref }} · {{ goalById[p.proposal.goal].title }}</dd></div>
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
            <WarRoomOutreach v-if="tab === 'outreach'" />

            <!-- ── Team & salaries ── -->
            <div v-show="tab === 'team'">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <p class="text-sm text-zinc-600 max-w-3xl">A "salary" is what that member's AI really cost this month — every answer, proposal and picture is counted against them. Dearer models think better; change anyone's model, brief or desk, dismiss them, or hire a role of your own.</p>
                    <button class="bg-zinc-900 text-white px-4 py-2.5 text-sm inline-flex items-center gap-2" @click="edit(null)"><UserPlus class="w-4 h-4" />Hire someone</button>
                </div>
                <p class="text-sm mb-4">Payroll this month: <b>{{ usd(state.money.spent) }}</b> of a {{ usd(state.money.cap) }} cap · {{ active.length }} working, {{ staff.length - active.length }} dismissed.</p>

                <div class="flex flex-wrap items-center gap-x-5 gap-y-2 mb-5 text-xs text-zinc-500">
                    <span class="inline-flex items-center gap-1.5"><span class="flex items-end gap-px h-3"><i v-for="n in 5" :key="n" :class="['w-1 block', n <= 3 ? 'bg-gold' : 'bg-zinc-200']" :style="{ height: (4 + n * 1.6) + 'px' }"></i></span>how strong (and dear) their model is</span>
                    <span class="inline-flex items-center gap-1.5"><Search class="w-3.5 h-3.5" />looks things up online</span>
                    <span class="inline-flex items-center gap-1.5"><ImagePlus class="w-3.5 h-3.5" />makes pictures</span>
                    <span>Click anyone to open their file.</span>
                    <span class="ml-auto inline-flex border border-zinc-300">
                        <button :class="['px-3 py-1.5', teamView === 'chart' ? 'bg-zinc-900 text-white' : 'bg-white']" @click="teamView = 'chart'">Chart</button>
                        <button :class="['px-3 py-1.5', teamView === 'list' ? 'bg-zinc-900 text-white' : 'bg-white']" @click="teamView = 'list'">List</button>
                    </span>
                </div>

                <!-- The organogram: you, the chair, then every department under them. -->
                <div v-if="teamView === 'chart'" class="mb-6">
                    <div class="flex flex-col items-center">
                        <div class="bg-zinc-900 text-white px-6 py-3 text-center min-w-[13rem]">
                            <p class="text-[11px] tracking-widest uppercase text-gold">Owner</p>
                            <p class="font-medium">You</p>
                            <p class="text-xs text-zinc-300">Every decision is yours</p>
                        </div>
                        <span class="w-px h-6 bg-zinc-400"></span>
                        <button v-if="chief" :class="['bg-white border-2 border-gold px-5 py-3 text-left flex items-center gap-3 min-w-[16rem] max-w-full hover:shadow-md transition-shadow', chief.status !== 'active' ? 'opacity-60' : '']" @click="openCard(chief)">
                            <span class="w-12 h-12 rounded-full bg-zinc-900 text-white flex items-center justify-center shrink-0">{{ initials(chief.name) }}</span>
                            <span class="min-w-0">
                                <span class="block font-medium">{{ chief.name }}</span>
                                <span class="block text-sm text-zinc-600">{{ chief.title }}</span>
                                <span class="block text-xs text-zinc-500 mt-0.5">Chairs the room · {{ usd(chief.salary, chief.salary && chief.salary < 0.1 ? 3 : 2) }} this month</span>
                            </span>
                        </button>
                        <span class="w-px h-6 bg-zinc-400"></span>
                    </div>
                    <div class="border-t border-zinc-400 mx-[8%] hidden xl:block"></div>
                    <div class="grid gap-x-4 gap-y-6 sm:grid-cols-2 xl:grid-cols-4">
                        <section v-for="g in branches" :key="g.key" class="flex flex-col items-stretch">
                            <span class="w-px h-4 bg-zinc-400 mx-auto hidden xl:block"></span>
                            <header :class="['px-3 py-2.5 text-white flex items-baseline justify-between gap-2', tone(g.key).bg]">
                                <h2 class="text-xs tracking-widest uppercase">{{ g.name }}</h2>
                                <span class="text-xs opacity-80 whitespace-nowrap">{{ g.people.length }} · {{ usd(g.pay) }}</span>
                            </header>
                            <div :class="['bg-white border border-t-0 border-zinc-200 flex-1 pl-3 pr-2 py-2', '']">
                                <div :class="['border-l-2 space-y-1', tone(g.key).line]">
                                    <button v-for="m in g.people" :key="m.id" :class="['w-full text-left flex items-center gap-2.5 pl-3 pr-1 py-2 relative hover:bg-zinc-50', m.status !== 'active' ? 'opacity-50' : '', selected === m.id ? 'bg-zinc-100' : '']" @click="openCard(m)">
                                        <i :class="['absolute left-0 top-1/2 w-2.5 border-t-2', tone(g.key).line]"></i>
                                        <span :class="['w-9 h-9 rounded-full text-white text-xs flex items-center justify-center shrink-0', tone(g.key).bg]">{{ initials(m.name) }}</span>
                                        <span class="min-w-0 flex-1">
                                            <span class="block text-sm font-medium truncate">{{ m.name }}<span v-if="m.status !== 'active'" class="text-[10px] bg-zinc-200 px-1 py-0.5 ml-1.5 font-normal">Dismissed</span></span>
                                            <span class="block text-xs text-zinc-600 truncate">{{ m.title }}</span>
                                            <span class="flex items-center gap-2 mt-1 text-zinc-500">
                                                <span class="flex items-end gap-px h-3" :title="m.model_name"><i v-for="n in 5" :key="n" :class="['w-1 block', n <= tier(m.model) ? 'bg-gold' : 'bg-zinc-200']" :style="{ height: (4 + n * 1.6) + 'px' }"></i></span>
                                                <span class="inline-flex items-center gap-0.5 text-[11px]" :title="(m.tools || []).length + ' tools'"><Wrench class="w-3 h-3" />{{ (m.tools || []).length }}</span>
                                                <ImagePlus v-if="m.picture_engine" class="w-3 h-3" />
                                            </span>
                                        </span>
                                        <span class="text-xs text-right shrink-0 tabular-nums"><b class="block text-zinc-800">{{ usd(m.salary, m.salary && m.salary < 0.1 ? 3 : 2) }}</b><span class="text-zinc-400">{{ m.calls }} ans.</span></span>
                                    </button>
                                </div>
                            </div>
                        </section>
                    </div>
                </div>

                <!-- The same people as a plain table: sortable by what they cost. -->
                <div v-else class="bg-white border border-zinc-200 mb-6">
                    <table class="w-full text-sm">
                        <thead class="text-xs uppercase tracking-wider text-zinc-500 text-left"><tr><th class="px-3 py-2">Name</th><th class="px-3 py-2">Department</th><th class="px-3 py-2">Runs on</th><th class="px-3 py-2 text-right">This month</th><th class="px-3 py-2 text-right">Last month</th><th class="px-3 py-2 text-right">Answers</th></tr></thead>
                        <tbody>
                            <tr v-for="m in byPay" :key="m.id" :class="['border-t border-zinc-100 cursor-pointer hover:bg-zinc-50', m.status !== 'active' ? 'opacity-50' : '']" @click="openCard(m)">
                                <td class="px-3 py-2"><b class="font-medium">{{ m.name }}</b><span class="block text-xs text-zinc-500">{{ m.title }}</span></td>
                                <td class="px-3 py-2">{{ m.department_name }}</td>
                                <td class="px-3 py-2">{{ m.model_name }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ usd(m.salary, 3) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ usd(m.salary_last, 3) }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ m.calls }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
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
                    <label class="flex items-start gap-2 text-sm"><input v-model="settings.daily" type="checkbox" class="mt-1" /><span><b>Sit every morning without me</b> (06:30 Harare). Each member reads their figures and leaves one proposal, or nothing; the Chief of Staff writes a briefing and the bell rings once. With the full team of 21 that is roughly 20–50 cents a morning — dismiss the roles you don't need daily to bring it down.</span></label>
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

            <!-- ── One member's tools ── -->
            <div v-if="toolbox" class="fixed inset-0 z-50 bg-black/40 flex items-end sm:items-center justify-center" tabindex="-1" @click.self="toolsOf = null" @keydown.esc="toolsOf = null">
                <div class="bg-white w-full sm:max-w-xl max-h-[85dvh] overflow-y-auto shadow-xl" role="dialog" :aria-label="toolbox.member.name + '\'s tools'">
                    <header class="px-5 py-4 border-b border-zinc-200 flex items-start justify-between gap-3 sticky top-0 bg-white">
                        <div class="min-w-0">
                            <h2 class="font-medium flex items-center gap-2"><Wrench class="w-4 h-4 shrink-0" />{{ toolbox.member.name }}'s tools</h2>
                            <p class="text-xs text-zinc-500">{{ toolbox.member.title }} · {{ (toolbox.member.tools || []).length }} tools</p>
                        </div>
                        <button class="w-11 h-11 -m-2 flex items-center justify-center shrink-0" aria-label="Close" @click="toolsOf = null"><X class="w-5 h-5" /></button>
                    </header>
                    <div class="p-5 space-y-5 text-sm">
                        <section v-for="g in toolbox.groups" :key="g.title">
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500">{{ g.title }}</h3>
                            <p class="text-xs text-zinc-500 mt-0.5 mb-2">{{ g.note }}</p>
                            <ul class="divide-y divide-zinc-100 border border-zinc-200">
                                <li v-for="t in g.tools" :key="t.name" class="px-3 py-2.5">
                                    <p class="font-medium">{{ t.label }}<span v-if="t.granted" class="ml-2 text-[10px] bg-emerald-100 text-emerald-800 px-1.5 py-0.5 font-normal">You gave them this</span></p>
                                    <p class="text-zinc-600 mt-0.5">{{ t.does }}</p>
                                </li>
                            </ul>
                        </section>
                        <p class="text-xs text-zinc-500">A member who needs a tool they do not have asks you for it — the request appears under Approvals. Their own pictures and proposals are made as before.</p>
                    </div>
                </div>
            </div>

            <!-- ── One member's file ── -->
            <div v-if="card" class="fixed inset-0 z-40 bg-black/40" tabindex="-1" @click.self="selected = null" @keydown.esc="selected = null">
                <aside class="absolute inset-y-0 right-0 w-full sm:w-[32rem] bg-white shadow-xl overflow-y-auto" role="dialog" :aria-label="card.name">
                    <header :class="['px-5 pt-5 pb-4 text-white relative', tone(card.department).bg]">
                        <button class="absolute top-2 right-2 w-11 h-11 flex items-center justify-center" aria-label="Close" @click="selected = null"><X class="w-5 h-5" /></button>
                        <div class="flex items-center gap-4 pr-10">
                            <span class="w-16 h-16 rounded-full bg-white/15 border border-white/40 text-xl flex items-center justify-center shrink-0">{{ initials(card.name) }}</span>
                            <div class="min-w-0">
                                <h2 class="text-xl font-serif leading-tight">{{ card.name }}</h2>
                                <p class="text-sm opacity-90">{{ card.title }}</p>
                                <p class="text-xs opacity-75 mt-1">{{ card.department_name }} · {{ card.status === 'active' ? 'Working' : 'Dismissed' }} · reports to {{ card.key === 'chief' ? 'you' : (chief && chief.status === 'active' ? chief.name : 'you') }}</p>
                            </div>
                        </div>
                    </header>

                    <div class="p-5 space-y-6 text-sm">
                        <div class="grid grid-cols-3 gap-px bg-zinc-200 border border-zinc-200 text-center">
                            <div class="bg-white py-3"><b class="block text-lg tabular-nums">{{ usd(card.salary, card.salary && card.salary < 0.1 ? 3 : 2) }}</b><span class="text-xs text-zinc-500">this month</span></div>
                            <div class="bg-white py-3"><b class="block text-lg tabular-nums">{{ card.calls }}</b><span class="text-xs text-zinc-500">paid answers</span></div>
                            <div class="bg-white py-3"><b class="block text-lg tabular-nums">{{ card.calls ? usd(card.salary / card.calls, 3) : '—' }}</b><span class="text-xs text-zinc-500">per answer</span></div>
                        </div>

                        <div class="flex flex-wrap gap-2">
                            <button v-if="card.status === 'active'" class="bg-zinc-900 text-white px-4 py-2.5 inline-flex items-center gap-2" @click="talkTo(card)"><MessageSquare class="w-4 h-4" />Talk</button>
                            <button v-if="card.status === 'active'" class="border border-zinc-300 px-4 py-2.5" @click="askFrom(card)">Ask for a proposal</button>
                            <button class="border border-zinc-300 px-4 py-2.5" @click="edit(card); selected = null">Change</button>
                            <button v-if="card.status === 'active'" class="border border-red-200 text-red-700 px-4 py-2.5 inline-flex items-center gap-1.5" @click="employ(card, false)"><UserMinus class="w-4 h-4" />Dismiss</button>
                            <button v-else class="bg-zinc-900 text-white px-4 py-2.5" @click="employ(card, true)">Hire back</button>
                        </div>

                        <section>
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">Who they play</h3>
                            <p class="text-zinc-700">{{ card.profile || 'No profile written.' }}</p>
                            <p class="text-xs text-zinc-500 mt-1.5">An AI role — the name and experience are invented, not a real person.</p>
                        </section>

                        <section>
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">Their standing instructions</h3>
                            <p class="text-zinc-700 whitespace-pre-line bg-zinc-50 border-l-2 border-gold px-3 py-2">{{ card.brief || 'None written.' }}</p>
                        </section>

                        <section>
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">Their tools ({{ (card.tools || []).length }})</h3>
                            <p class="flex flex-wrap gap-1.5">
                                <span v-for="t in card.tools" :key="t.name" :class="['text-xs px-2 py-1 border', t.kind === 'action' ? 'border-amber-300 bg-amber-50' : 'border-zinc-200 bg-zinc-50']" :title="t.does">{{ t.label }}</span>
                            </p>
                            <button class="text-xs underline mt-2 inline-flex items-center gap-1" @click="toolsOf = card.id"><Wrench class="w-3.5 h-3.5" />What each tool does</button>
                        </section>

                        <section v-if="card.lessons && card.lessons.length">
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">Their notebook — what they have learned</h3>
                            <ul class="space-y-1.5">
                                <li v-for="(l, i) in card.lessons.slice(0, 8)" :key="i" class="text-zinc-700 border-l-2 border-zinc-200 pl-2.5">{{ l.t }} <span class="text-xs text-zinc-400">{{ l.at }}</span></li>
                            </ul>
                        </section>

                        <section>
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">What they run on</h3>
                            <dl class="space-y-1.5">
                                <div class="flex justify-between gap-3"><dt class="text-zinc-500">Model</dt><dd class="text-right inline-flex items-center gap-2">{{ card.model_name }}<span class="flex items-end gap-px h-3"><i v-for="n in 5" :key="n" :class="['w-1 block', n <= tier(card.model) ? 'bg-gold' : 'bg-zinc-200']" :style="{ height: (4 + n * 1.6) + 'px' }"></i></span></dd></div>
                                <div v-if="modelFor(card.model)" class="flex justify-between gap-3"><dt class="text-zinc-500">Chosen for</dt><dd class="text-right">{{ modelFor(card.model) }}</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-zinc-500">Price</dt><dd class="text-right">{{ usd(card.price_in) }} in · {{ usd(card.price_out) }} out, per million tokens</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-zinc-500">Looks things up online</dt><dd>{{ card.search ? 'Yes — Google Search' : 'No' }}</dd></div>
                                <div class="flex justify-between gap-3"><dt class="text-zinc-500">Pictures</dt><dd class="text-right">{{ card.picture_name ? `${card.picture_name} · about ${usd(card.picture_cost)} each` : 'None' }}</dd></div>
                            </dl>
                        </section>

                        <section>
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">The figures they are handed</h3>
                            <ul v-if="card.desks.length" class="space-y-1.5">
                                <li v-for="d in card.desks" :key="d" class="flex gap-2"><span class="w-1.5 h-1.5 bg-gold mt-2 shrink-0"></span><span><b class="font-medium">{{ deskName(d)[0] }}</b><span class="text-zinc-600"> — {{ deskName(d)[1] }}</span></span></li>
                            </ul>
                            <p v-else class="text-zinc-500">No desks — they work only from what you tell them.</p>
                            <p class="text-xs text-zinc-500 mt-1.5">Read fresh from the shop's records each time. Counts and titles only — never a customer's name or number.</p>
                        </section>

                        <section>
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">Pay, last six months</h3>
                            <p v-if="!record" class="text-zinc-400">Loading…</p>
                            <template v-else>
                                <div class="flex items-end gap-2 h-24">
                                    <div v-for="x in record.pay" :key="x.month" class="flex-1 flex flex-col items-center justify-end h-full" :title="`${x.month}: ${usd(x.cost, 3)} · ${x.calls} answers`">
                                        <span class="text-[10px] text-zinc-500 tabular-nums mb-0.5">{{ x.cost ? usd(x.cost) : '' }}</span>
                                        <span class="w-full bg-gold" :style="{ height: Math.max(x.cost ? 3 : 1, 64 * x.cost / payMax) + 'px', opacity: x.cost ? 1 : 0.25 }"></span>
                                        <span class="text-[11px] text-zinc-500 mt-1">{{ x.month }}</span>
                                    </div>
                                </div>
                                <p v-if="Object.keys(record.pay_by).length" class="text-xs text-zinc-500 mt-2">This month: <span v-for="(v, k, i) in record.pay_by" :key="k">{{ i ? ' · ' : '' }}{{ k }} {{ usd(v, 3) }}</span></p>
                                <p class="text-xs text-zinc-500 mt-1">{{ payroll ? Math.round(100 * card.salary / payroll) + '% of this month\'s payroll' : 'Nobody has cost anything yet this month' }} · last month {{ usd(card.salary_last) }}</p>
                            </template>
                        </section>

                        <section v-if="record">
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">Work record</h3>
                            <div class="grid grid-cols-4 gap-px bg-zinc-200 border border-zinc-200 text-center">
                                <div class="bg-white py-2.5"><b class="block tabular-nums">{{ record.proposals.total }}</b><span class="text-[11px] text-zinc-500">proposals</span></div>
                                <div class="bg-white py-2.5"><b class="block tabular-nums">{{ record.proposals.accepted + record.proposals.done }}</b><span class="text-[11px] text-zinc-500">accepted</span></div>
                                <div class="bg-white py-2.5"><b class="block tabular-nums">{{ record.proposals.declined }}</b><span class="text-[11px] text-zinc-500">turned down</span></div>
                                <div class="bg-white py-2.5"><b class="block tabular-nums">{{ record.proposals.new }}</b><span class="text-[11px] text-zinc-500">waiting</span></div>
                            </div>
                            <p class="text-zinc-600 mt-2">
                                {{ record.proposals.taken_up === null ? 'You have not decided on any of their proposals yet.' : `You took up ${record.proposals.taken_up}% of the proposals you decided on.` }}
                                {{ record.answers }} answers in conversation<span v-if="record.briefings">, {{ record.briefings }} briefings</span><span v-if="record.pictures">, {{ record.pictures }} pictures</span>, {{ record.sittings }} morning sittings.
                            </p>
                            <p class="text-xs text-zinc-500 mt-1">{{ record.last_active ? 'Last active ' + when(record.last_active) : 'Has not said anything yet' }} · on the team since {{ day(card.hired_at) }}<span v-if="card.fired_at && card.status !== 'active'"> · dismissed {{ day(card.fired_at) }}</span></p>
                        </section>

                        <section v-if="record && record.recent.length">
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">Latest proposals</h3>
                            <ul class="divide-y divide-zinc-100 border border-zinc-200">
                                <li v-for="p in record.recent" :key="p.id" class="flex items-center gap-3 px-3 py-2">
                                    <img v-if="p.image_url" :src="p.image_url" alt="" class="w-10 h-10 object-cover shrink-0" />
                                    <span class="min-w-0 flex-1"><span class="block truncate">{{ p.title }}</span><span class="text-xs text-zinc-500">{{ when(p.at) }}</span></span>
                                    <span :class="['text-[11px] px-1.5 py-0.5 shrink-0', { new: 'bg-amber-100 text-amber-800', accepted: 'bg-emerald-100 text-emerald-800', done: 'bg-emerald-600 text-white', declined: 'bg-zinc-200 text-zinc-600' }[p.status]]">{{ { new: 'Waiting', accepted: 'Accepted', done: 'Done', declined: 'Turned down' }[p.status] || p.status }}</span>
                                </li>
                            </ul>
                            <button class="text-xs underline text-zinc-500 mt-2" @click="selected = null; tab = 'proposals'">Open the proposals tab</button>
                        </section>

                        <section v-if="record && record.last_said">
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1.5">The last thing they said</h3>
                            <p class="text-zinc-700 italic">“{{ record.last_said.body }}”</p>
                            <p class="text-xs text-zinc-500 mt-1">{{ when(record.last_said.at) }}</p>
                        </section>

                        <section v-if="colleagues.length">
                            <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-2">Same department</h3>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="c in colleagues" :key="c.id" class="border border-zinc-200 pl-1.5 pr-3 py-1.5 inline-flex items-center gap-2 hover:bg-zinc-50" @click="openCard(c)">
                                    <span :class="['w-7 h-7 rounded-full text-white text-[10px] flex items-center justify-center', tone(c.department).bg]">{{ initials(c.name) }}</span>{{ c.name }}
                                </button>
                            </div>
                        </section>
                    </div>
                </aside>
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
