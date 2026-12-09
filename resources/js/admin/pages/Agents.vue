<script>
import { api } from '../../lib/api.js';
import { spokenWords } from '../../lib/speech.js';
import { Check, ChevronDown, Clapperboard, Copy, Download, ImagePlus, PenLine, Play, RefreshCw, Send, UserPlus, X } from 'lucide-vue-next';
import QuickPager from '../components/QuickPager.vue';
import TikTokPost from '../components/TikTokPost.vue';
import { resizeImage } from '../../lib/image-resize.js';

/**
 * The marketing agents' office: the switch and the budget at the top, then the
 * drafts waiting for a person. Approving a draft moves it to "Ready to post":
 * from there it goes to Facebook or Instagram by a button (or at once, if "post
 * the moment I approve" is ticked), and anywhere else by copying the text and
 * downloading the picture.
 *
 * No queue runs in production, so "Make today's drafts" plans first (one
 * request) and then makes each draft in its own request, one after another.
 */
const PLATFORM_NAMES = { instagram: 'Instagram', facebook: 'Facebook', tiktok: 'TikTok', youtube: 'YouTube', whatsapp: 'WhatsApp', facebook_story: 'Facebook Stories', instagram_story: 'Instagram Stories' };

export default {
    name: 'AdminAgents',
    components: { Check, ChevronDown, QuickPager, Clapperboard, Copy, Download, ImagePlus, PenLine, Play, RefreshCw, Send, TikTokPost, UserPlus, X },
    data() {
        return {
            state: null, form: null, saving: false, saved: false, error: '',
            tab: 'review', items: [], counts: {}, pagination: null, page: 1, per: 10, loading: true,
            checking: false,
            // The shop's AI stylists
            personaForm: { open: false, kind: 'invented', name: '', gender: 'woman', look: '', voice: '', file: null, invented: false, photos: [], consent: false, busy: false, error: '' },
            personaUpload: { id: '', file: null, invented: false, photos: [] },   // an existing stylist being given an uploaded picture
            personaBusy: {},             // id => what is being done to her
            reelEngine: 'google',        // who makes an influencer reel (chosen per press)
            reelStyle: 'show_first',     // show_first: try-on then she talks · talk_first: she talks, then her voice over the try-on
            reelSound: 'music',          // music, or just the room
            storyTimers: {}, storyMusic: 'afro',
            books: null, bookBusy: '', bookOpen: '',   // lookbooks: several approved pieces in one album
            reelTimers: {},              // item id => the poll that is asking after its reel
            tiktokOpen: '',              // the draft whose TikTok posting screen is open
            youtube: null,               // the draft whose reel is being sent to YouTube: { id, title, privacy, busy, error }
            tiktokTimers: {},            // item id => the poll asking TikTok how a post went
            working: '',                 // what the page is busy doing, in words
            note: '',
            view: {},                    // per item: { platform, compare, rejecting, reason, dirty, busy, copied }
            PLATFORM_NAMES,
        };
    },
    computed: {
        capDollars: {
            get() { return this.form ? this.form.monthly_cap / 100 : 0; },
            set(v) { this.form.monthly_cap = Math.max(0, Math.round((Number(v) || 0) * 100)); },
        },
        spentPercent() {
            const cap = (this.state?.settings.monthly_cap || 0) / 100;
            return cap > 0 ? Math.min(100, Math.round((this.state.spent / cap) * 100)) : 100;
        },
        // Finished work is a LIST to look back through: one line each, opened when wanted. Work that is
        // waiting for a decision stays open — it is what the page is for.
        collapsible() { return ['posted', 'rejected'].includes(this.tab); },
        tabs() {
            return [['review', 'To review'], ['approved', 'Ready to post'], ['posted', 'Posted'], ['rejected', 'Turned down']];
        },
    },
    async mounted() {
        await this.loadState();
        await this.loadItems();
        this.loadBooks();
        // Back from signing in at TikTok: say how it went, then take it out of the address.
        const back = this.$route.query.tiktok;
        if (back) {
            if (String(back).startsWith('connected:')) this.note = `TikTok is connected: ${String(back).slice(10)}.`;
            else this.error = String(back);
            this.$router.replace({ query: { ...this.$route.query, tiktok: undefined } });
        }
        // The same, back from signing the YouTube channel in at Google.
        const yt = this.$route.query.youtube;
        if (yt) {
            if (String(yt).startsWith('connected:')) this.note = `YouTube is connected: ${String(yt).slice(10)}.`;
            else this.error = String(yt);
            this.$router.replace({ query: { ...this.$route.query, youtube: undefined } });
        }
    },
    beforeUnmount() { Object.values(this.reelTimers).forEach(clearTimeout); Object.values(this.storyTimers).forEach(clearTimeout); Object.values(this.tiktokTimers).forEach(clearTimeout); },
    methods: {
        // The form is only refilled when asked: a run finishing must not wipe half-typed settings.
        adopt(r, refill = false) {
            if (!r?.settings) return;
            this.state = r;
            if (!this.form || refill) this.form = { ...r.settings, platforms: [...r.settings.platforms], auto_post: [...(r.settings.auto_post || [])], post_times: [...(r.settings.post_times || [])] };
            else this.form.enabled = r.settings.enabled;
        },
        async loadState() { try { this.adopt(await api.get('/api/admin/agents')); } catch { this.error = 'Could not load the agents.'; } },
        async loadItems() {
            this.loading = true;
            try {
                const r = await api.get(`/api/admin/agents/items?status=${this.tab}&page=${this.page}&per=${this.per}`);
                this.items = r.items; this.counts = r.counts; this.pagination = r.pagination;
                this.page = r.pagination.page;
                for (const i of this.items) this.ensureView(i);
            } finally { this.loading = false; }
        },
        // ─── Reels ──────────────────────────────────────────────
        /** Start a reel from a draft's picture (paid), then ask after it until it is there. */
        async makeReel(item, mode = 'voiceover') {
            this.error = '';
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/reel`, mode === 'influencer' && this.reelEngine !== 'google' ? { mode, engine: this.reelEngine, style: this.reelStyle, sound: this.reelSound } : { mode });
                this.adopt(r); this.replace(r.item); this.watchReel(r.item);
            } catch (e) { this.fail(e, 'The reel could not be started.'); }
        },
        watchReel(item) {
            if (item.video_status !== 'making' || this.reelTimers[item.id]) return;
            const ask = async () => {
                delete this.reelTimers[item.id];
                if (!document.hidden) {
                    try {
                        const r = await api.get(`/api/admin/agents/items/${item.id}/reel`);
                        if (r.settings) this.adopt(r);
                        if (this.items.some((x) => x.id === item.id)) this.replace(r.item);
                        if (r.item.video_status !== 'making') { if (r.item.video_status === 'ready') this.view[item.id].showReel = true; return; }
                    } catch { /* ask again */ }
                }
                this.reelTimers[item.id] = setTimeout(ask, 8000);
            };
            this.reelTimers[item.id] = setTimeout(ask, 8000);
        },
        // ─── Stories: the picture full-screen for a day, or a short clip of it with music ───
        async makeStory(item) {
            this.error = '';
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/story`, { music: this.storyMusic });
                this.adopt(r); this.replace(r.item); this.watchStory(r.item);
            } catch (e) { this.fail(e, 'The story clip could not be started.'); }
        },
        watchStory(item) {
            if (item.story_status !== 'making' || this.storyTimers[item.id]) return;
            const ask = async () => {
                delete this.storyTimers[item.id];
                if (!document.hidden) {
                    try {
                        const r = await api.get(`/api/admin/agents/items/${item.id}/story`);
                        if (r.settings) this.adopt(r);
                        if (this.items.some((x) => x.id === item.id)) this.replace(r.item);
                        if (r.item.story_status !== 'making') return;
                    } catch { /* ask again */ }
                }
                this.storyTimers[item.id] = setTimeout(ask, 8000);
            };
            this.storyTimers[item.id] = setTimeout(ask, 8000);
        },
        async removeStory(item) {
            const r = await api.del(`/api/admin/agents/items/${item.id}/story`);
            this.replace(r.item);
        },
        async removeReel(item) {
            const r = await api.del(`/api/admin/agents/items/${item.id}/reel`);
            this.replace(r.item); this.view[item.id].showReel = false;
        },

        // ─── Lookbooks ──────────────────────────────────────────
        async loadBooks() { try { this.books = await api.get('/api/admin/agents/lookbooks'); } catch { /* the rest of the page still works */ } },
        putBook(b) { const i = this.books.lookbooks.findIndex(x => x.id === b.id); if (i >= 0) this.books.lookbooks[i] = b; else this.books.lookbooks.unshift(b); },
        async makeBook() {
            this.error = ''; this.bookBusy = 'make';
            try {
                const r = await api.post('/api/admin/agents/lookbooks', {});
                this.books = { lookbooks: r.lookbooks, ready: r.ready, min: r.min }; this.bookOpen = r.lookbook.id;
                this.loadState();
            } catch (e) { this.fail(e, 'The lookbook could not be made.'); } finally { this.bookBusy = ''; }
        },
        async changeBook(b, patch) {
            this.error = ''; this.bookBusy = b.id;
            try {
                const r = await api.put(`/api/admin/agents/lookbooks/${b.id}`, patch);
                if (patch.status === 'rejected') this.books.lookbooks = this.books.lookbooks.filter(x => x.id !== b.id);
                else this.putBook(r.lookbook);
            } catch (e) { if (e.payload?.lookbook) this.putBook(e.payload.lookbook); this.fail(e, 'Could not change the lookbook.'); } finally { this.bookBusy = ''; }
        },
        async postBook(b, platform) {
            this.error = ''; this.bookBusy = b.id + platform;
            try {
                const r = await api.post(`/api/admin/agents/lookbooks/${b.id}/publish`, { platform });
                this.putBook(r.lookbook);
                if (r.result.status === 'failed') this.error = r.result.error;
            } catch (e) { this.fail(e, 'The lookbook could not be posted.'); } finally { this.bookBusy = ''; }
        },
        bookPost(b, platform) { return b.posts?.[platform]; },

        // ─── Stylists ───────────────────────────────────────────
        async addPersona() {
            const f = this.personaForm; f.busy = true; f.error = '';
            try {
                if (f.kind === 'real') { await this.addRealPersona(f); return; }
                if (f.file && !f.invented) { f.error = 'Tick the box to confirm this is an AI-made model and not a photo of a real person.'; return; }
                // With your own picture the description is optional: the picture says how they look.
                const look = f.look.trim() || (f.file ? 'The model shown in the uploaded reference picture.' : '');
                const r = await api.post('/api/admin/agents/personas', { name: f.name.trim(), gender: f.gender, look, voice: f.voice.trim() });
                this.adopt(r);
                const file = f.file;
                this.personaForm = { open: false, kind: 'invented', name: '', gender: 'woman', look: '', voice: '', file: null, invented: false, photos: [], consent: false, busy: false, error: '' };
                // Your own picture costs nothing; otherwise a first portrait is made (paid).
                if (file) this.uploadPersona(r.persona, file); else this.personaDo(r.persona, 'portrait');
            } catch (e) { f.error = e.payload?.error || Object.values(e.payload?.errors || {})[0]?.[0] || 'Could not add them.'; } finally { f.busy = false; }
        },
        /**
         * A real person, with their permission: their own photos go up (shrunk here first — phone photos
         * are big), then their character sheet is made from them — a preview until "yes, that's her".
         */
        async addRealPersona(f) {
            const [min, max] = this.state.persona_photos || [2, 6];
            if (f.photos.length < min) { f.error = `Add at least ${min} clear photos of them (up to ${max}).`; return; }
            if (!f.consent) { f.error = 'Tick the box to confirm they have agreed.'; return; }
            const r = await api.post('/api/admin/agents/personas', { name: f.name.trim(), gender: f.gender, look: f.look.trim(), voice: f.voice.trim(), real: true });
            this.adopt(r);
            const photos = f.photos;
            this.personaForm = { open: false, kind: 'invented', name: '', gender: 'woman', look: '', voice: '', file: null, invented: false, photos: [], consent: false, busy: false, error: '' };
            await this.sendPhotos(r.persona, photos);
        },
        async sendPhotos(p, photos) {
            this.error = '';
            this.personaBusy[p.id] = 'Uploading the photos…';
            try {
                const fd = new FormData();
                for (const file of photos) fd.append('photos[]', await resizeImage(file, { max: 1600, quality: 0.9 }).catch(() => file));
                fd.append('consent', '1');
                this.adopt(await api.post(`/api/admin/agents/personas/${p.id}/photos`, fd));
                this.personaUpload = { id: '', file: null, invented: false, photos: [] };
                delete this.personaBusy[p.id];
                if (this.state.settings.enabled) await this.personaDo(p, 'portrait');
                else this.note = `${p.name}'s photos are saved. Switch the agents on, then press "Make the character sheet".`;
            } catch (e) { this.fail(e, 'The photos could not be uploaded.'); } finally { delete this.personaBusy[p.id]; }
        },
        /** Give a stylist the owner's own model picture or character sheet. Free; it still waits for "yes, that's her". */
        async uploadPersona(p, file) {
            this.error = '';
            this.personaBusy[p.id] = 'Uploading…';
            try {
                const fd = new FormData();
                fd.append('image', file);
                fd.append(p.real ? 'consent' : 'invented', '1');
                this.adopt(await api.post(`/api/admin/agents/personas/${p.id}/upload`, fd));
                this.personaUpload = { id: '', file: null, invented: false };
            } catch (e) { this.fail(e, 'The picture could not be uploaded.'); } finally { delete this.personaBusy[p.id]; }
        },
        /** portrait (paid, one picture) · approve · retire */
        async personaDo(p, what) {
            this.error = '';
            this.personaBusy[p.id] = { portrait: p.real ? 'Making the character sheet — about a minute…' : 'Making a portrait…', approve: 'Saving…', retire: 'Retiring…' }[what];
            try {
                const r = what === 'retire'
                    ? await api.put(`/api/admin/agents/personas/${p.id}`, { status: 'retired' })
                    : await api.post(`/api/admin/agents/personas/${p.id}/${what}`);
                this.adopt(r);
            } catch (e) { this.fail(e, 'That didn\'t work.'); } finally { delete this.personaBusy[p.id]; }
        },

        // ─── TikTok ─────────────────────────────────────────────
        /** Signing in happens at TikTok, so this is a page navigation, not a request. */
        /** A draft's reel to YouTube, as a Short: the person chooses who can see it, every time. */
        async postYouTube(item) {
            const y = this.youtube;
            if (!y || y.busy) return;
            if (!y.privacy) { y.error = 'Choose who can see it.'; return; }
            y.busy = true; y.error = '';
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/youtube`, { title: y.title, privacy: y.privacy });
                if (r.post) item.posts = { ...item.posts, youtube: r.post };
                this.youtube = null;
            } catch (e) {
                if (e.payload?.post) item.posts = { ...item.posts, youtube: e.payload.post };
                y.error = e.payload?.result?.error || e.payload?.error || Object.values(e.payload?.errors || {})[0]?.[0] || 'It could not be posted.';
            } finally { if (this.youtube) this.youtube.busy = false; }
        },
        connectTikTok() { window.location.href = '/api/admin/agents/tiktok/connect'; },
        connectYouTube() { window.location.href = '/api/admin/agents/youtube/connect?from=agents'; },
        async disconnectYouTube() {
            try { this.state.youtube = { ...this.state.youtube, ...(await api.del('/api/admin/agents/youtube')).connection }; } catch (e) { this.fail(e, 'Could not disconnect YouTube.'); }
        },
        async disconnectTikTok() {
            try { this.state.tiktok = (await api.del('/api/admin/agents/tiktok')).connection; } catch (e) { this.fail(e, 'Could not disconnect TikTok.'); }
        },
        /** The posting screen answered: show where the post stands, and keep asking while TikTok works on it. */
        tiktokDone(item, { result, post, caption, keepOpen }) {
            if (post) item.posts = { ...item.posts, tiktok: post };
            if (caption) item.variants = { ...item.variants, tiktok: caption };
            if (!keepOpen) this.tiktokOpen = '';
            if (result?.status === 'posted') this.note = `${item.title} is on TikTok.`;
            else if (result?.status === 'posting') { this.note = 'TikTok has it and is processing it. This page will say when it is up — it can take a few minutes.'; this.watchTikTok(item); }
        },
        watchTikTok(item) {
            if (this.tiktokTimers[item.id] || item.posts?.tiktok?.status !== 'posting') return;
            const ask = async () => {
                delete this.tiktokTimers[item.id];
                if (document.hidden) { this.tiktokTimers[item.id] = setTimeout(ask, 8000); return; }
                try {
                    const r = await api.get(`/api/admin/agents/items/${item.id}/tiktok`);
                    const live = this.items.find((x) => x.id === item.id);
                    if (!live) return;
                    if (r.post) live.posts = { ...live.posts, tiktok: r.post };
                    if (r.result.status === 'posting') { this.tiktokTimers[item.id] = setTimeout(ask, 8000); return; }
                    if (r.result.status === 'posted') { this.note = `${live.title} is on TikTok.`; if (r.item_status !== live.status) this.loadItems(); }
                    else if (r.result.status === 'failed') this.error = `TikTok: ${r.result.error}`;
                } catch { this.tiktokTimers[item.id] = setTimeout(ask, 15000); }
            };
            this.tiktokTimers[item.id] = setTimeout(ask, 6000);
        },

        isOpen(i) { return !this.collapsible || !!this.view[i.id]?.open || this.tiktokOpen === i.id; },
        /** Where a finished draft went, for its one-line summary. */
        wentTo(i) { return Object.entries(i.posts || {}).filter(([, p]) => p.status === 'posted').map(([p]) => PLATFORM_NAMES[p] || p); },
        ensureView(i) {
            this.watchReel(i);
            this.watchStory(i);
            this.watchTikTok(i);
            if (!this.view[i.id]) this.view[i.id] = { platform: Object.keys(i.variants || {})[0] || '', compare: false, rejecting: false, reason: '', dirty: false, busy: '', copied: '', showReel: i.video_status === 'ready' };
            else if (!i.variants?.[this.view[i.id].platform]) this.view[i.id].platform = Object.keys(i.variants || {})[0] || '';
        },
        replace(item) {
            const at = this.items.findIndex((x) => x.id === item.id);
            if (at >= 0) this.items.splice(at, 1, item); else this.items.unshift(item);
            this.ensureView(item);
        },
        fail(e, fallback) { this.error = e.payload?.error || Object.values(e.payload?.errors || {})[0]?.[0] || fallback; },

        // ─── The switch and the settings ────────────────────────
        async save(patch = null) {
            this.saving = true; this.error = ''; this.saved = false;
            try {
                const r = await api.put('/api/admin/agents', patch || this.form);
                this.adopt(r, !patch);
                this.saved = !patch; setTimeout(() => { this.saved = false; }, 2500);
            } catch (e) { this.fail(e, 'Could not save.'); } finally { this.saving = false; }
        },
        toggle() { this.save({ enabled: !this.state.settings.enabled }); },
        toggleAutoPost(p) {
            const on = this.form.auto_post.includes(p);
            this.form.auto_post = on ? this.form.auto_post.filter((x) => x !== p) : [...this.form.auto_post, p];
            this.save({ auto_post: this.form.auto_post });
        },
        async recheck() {
            this.checking = true;
            try { this.state.connections = (await api.get('/api/admin/agents/connections?fresh=1')).connections; } catch { /* keep */ } finally { this.checking = false; }
        },
        /** Put an approved draft on Facebook or Instagram now. */
        async publish(item, platform) {
            this.error = ''; this.view[item.id].busy = `Posting to ${PLATFORM_NAMES[platform]}…`;
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/publish`, { platform });
                if (r.item.status !== item.status && this.tab !== 'posted') { this.note = `${item.title} is now on ${PLATFORM_NAMES[platform]}.`; this.loadItems(); }
                else this.replace(r.item);
                if (r.result?.status === 'posting') this.note = r.result.error;
            } catch (e) {
                if (e.payload?.item) this.replace(e.payload.item);
                this.error = e.payload?.result?.error || 'It could not be posted.';
            } finally { if (this.view[item.id]) this.view[item.id].busy = ''; }
        },
        togglePlatform(p) {
            const has = this.form.platforms.includes(p);
            if (has && this.form.platforms.length === 1) return;
            this.form.platforms = has ? this.form.platforms.filter((x) => x !== p) : [...this.form.platforms, p];
        },

        // ─── The day's work ─────────────────────────────────────
        async runNow() {
            this.error = ''; this.note = ''; this.working = 'The Director is choosing today\'s posts…';
            try {
                const r = await api.post('/api/admin/agents/run');
                this.adopt(r); this.note = r.note || '';
                this.tab = 'review'; this.page = 1;
                for (const i of r.items) this.replace(i);
                let n = 0;
                for (const i of r.items) {
                    this.working = `Making draft ${++n} of ${r.items.length}: ${i.title} (words, picture, checks — about half a minute)…`;
                    await this.make(i, true);
                }
                if (!r.items.length && !this.note) this.note = 'Nothing was planned.';
            } catch (e) { this.fail(e, 'The run could not start.'); } finally { this.working = ''; this.loadItems(); }
        },
        async make(item, quiet = false) {
            this.ensureView(item); this.view[item.id].busy = 'Making…';
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/produce`);
                this.adopt(r); this.replace(r.item);
            } catch (e) { if (!quiet) this.fail(e, 'Could not make that draft.'); } finally { this.view[item.id].busy = ''; }
        },
        async redo(item, what) {
            this.error = ''; this.view[item.id].busy = what === 'picture' ? 'Making a new picture…' : 'Rewriting…';
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/redo`, { what });
                this.adopt(r); this.replace(r.item); this.view[item.id].dirty = false;
            } catch (e) { this.fail(e, 'That didn\'t work.'); } finally { this.view[item.id].busy = ''; }
        },
        async saveEdits(item) {
            this.view[item.id].busy = 'Saving…';
            try {
                const r = await api.put(`/api/admin/agents/items/${item.id}`, { variants: item.variants, reel_script: item.reel_script ?? '', reel_talk: item.reel_talk ?? '' });
                this.replace(r.item); this.view[item.id].dirty = false;
            } catch (e) { this.fail(e, 'Could not save your changes.'); } finally { this.view[item.id].busy = ''; }
        },
        /** now = post it at once · cancel = keep it under "Ready to post" · next = give it the next free time. */
        async scheduleAction(item, action) {
            this.error = '';
            try {
                const r = await api.post(`/api/admin/agents/items/${item.id}/schedule`, { action });
                this.replace(r.item);
                if (r.to_post?.length) this.autoPost(item, r.to_post);
                else if (action === 'next') this.note = `${item.title} will be posted ${this.when(r.item.scheduled_for)}.`;
            } catch (e) { this.fail(e, 'Could not change that.'); }
        },
        /** Throw away a draft's reel idea; the next "Make a reel" writes a fresh one. */
        async newReelIdea(item) {
            try { this.replace((await api.post(`/api/admin/agents/items/${item.id}/reel-idea`)).item); }
            catch (e) { this.fail(e, 'Could not do that.'); }
        },
        addTime() { if (this.form.post_times.length < 8) this.form.post_times.push('20:00'); },
        removeTime(k) { if (this.form.post_times.length > 1) this.form.post_times.splice(k, 1); },
        async decide(item, decision) {
            const v = this.view[item.id];
            if (v.dirty) await this.saveEdits(item);
            v.busy = '…'; this.error = '';
            try {
                const done = await api.post(`/api/admin/agents/items/${item.id}/decide`, { decision, reason: v.reason });
                // "Post when I approve": the approval is saved; now post, one platform per request.
                if (done.to_post?.length) this.autoPost(item, done.to_post);
                // "Post at set times": it waits for its time.
                else if (done.item?.scheduled_for) this.note = `${item.title} is approved and will be posted ${this.when(done.item.scheduled_for)}.`;
                this.items = this.items.filter((x) => x.id !== item.id);
                v.rejecting = false; v.reason = '';
                const r = await api.get(`/api/admin/agents/items?status=${this.tab}&page=${this.page}&per=${this.per}`);
                this.counts = r.counts; this.pagination = r.pagination;
                if (!this.items.length) { this.items = r.items; for (const i of this.items) this.ensureView(i); }
            } catch (e) {
                // No answer in words = the server took too long or dropped out, not a refusal.
                this.fail(e, 'The server did not answer in time. Reload the page to see whether it went through before trying again.');
            } finally { v.busy = ''; }
        },
        /**
         * Post an approved draft to each platform the owner ticked, one request each,
         * saying what is happening. A reel Instagram is still preparing answers
         * "posting": ask again a few times — the server carries on from where it was.
         */
        async autoPost(item, platforms) {
            const ok = []; const bad = []; const slow = [];
            for (const p of platforms) {
                let r = null;
                for (let tries = 0; tries < 8; tries++) {
                    this.note = `${item.title} is approved. Posting to ${PLATFORM_NAMES[p]}…${tries ? ' (still preparing the video)' : ''}`;
                    try { r = (await api.post(`/api/admin/agents/items/${item.id}/publish`, { platform: p })).result; }
                    catch (e) { r = e.payload?.result || { status: tries < 7 && !e.payload ? 'posting' : 'failed', error: e.payload?.error || 'no answer from the server' }; }
                    if (r.status !== 'posting') break;
                    await new Promise((done) => setTimeout(done, 8000));
                }
                (r.status === 'posted' ? ok : r.status === 'posting' ? slow : bad).push([p, r]);
            }
            const names = (list) => list.map(([p]) => PLATFORM_NAMES[p]).join(' and ');
            this.note = [ok.length ? `${item.title} is now on ${names(ok)}.` : '', slow.length ? `${names(slow)} is still preparing it — it is under "Ready to post" to finish.` : ''].filter(Boolean).join(' ');
            if (bad.length) this.error = bad.map(([p, r]) => `${PLATFORM_NAMES[p]}: ${r.error}`).join(' · ') + ' — it is under "Ready to post" to try again.';
            this.loadItems();
        },

        async copy(item, what) {
            const text = what === 'link' ? item.link : item.variants[this.view[item.id].platform];
            try { await navigator.clipboard.writeText(text); } catch { return; }
            this.view[item.id].copied = what; setTimeout(() => { this.view[item.id].copied = ''; }, 1800);
        },
        money(n) { return `$${Number(n || 0).toFixed(2)}`; },
        spokenWords,
        // Too many words to be said before the clip ends (the server refuses these before paying).
        lineOver(i) { return !!this.state?.settings.reel_voice && spokenWords(i.reel_script) > (this.state?.speech?.line_room ?? 99); },
        /** She talks first only on the one-pass engines; then her line has the whole reel. */
        talkFirst() { return this.reelEngine !== 'google' && this.reelStyle === 'talk_first'; },
        talkRoom() { return this.talkFirst() ? (this.state?.talk_first_rooms?.[this.reelEngine] ?? 99) : (this.state?.speech?.talk_room ?? 99); },
        talkOver(i) { return spokenWords(i.reel_talk) > this.talkRoom(); },
        influencerPrice(i) { return (this.talkFirst() ? i.engine_estimates_talk?.[this.reelEngine] : i.engine_estimates?.[this.reelEngine]) ?? i.influencer_estimate ?? this.state?.influencer_estimate; },
        when(iso) { return iso ? new Date(iso).toLocaleString([], { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''; },
        statusLabel(s) { return { planned: 'Planned', review: 'Ready for you', flagged: 'Check this', approved: 'Ready to post', posted: 'Posted', rejected: 'Turned down', failed: 'Could not be made' }[s] || s; },
        statusClass(s) {
            return { review: 'bg-emerald-100 text-emerald-700', flagged: 'bg-amber-100 text-amber-800', approved: 'bg-blue-100 text-blue-700', failed: 'bg-red-100 text-red-700' }[s] || 'bg-zinc-100 text-zinc-600';
        },
    },
};
</script>

<template>
    <div>
        <header class="mb-5">
            <h1 class="text-3xl font-serif">Marketing agents</h1>
            <p class="text-sm text-zinc-500 mt-1 max-w-3xl">A team that drafts the shop's social posts each morning: a Director picks what's worth posting about, a Writer and a Studio make it, and a Guard checks it against the shop's own prices and stock. They never post — every draft waits here for you.</p>
        </header>

        <p v-if="error" class="bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3 mb-4 flex justify-between gap-3">{{ error }} <button aria-label="Dismiss" @click="error = ''"><X class="w-4 h-4" /></button></p>

        <!-- ═════ The switch, the money, the settings ═════ -->
        <section v-if="state && form" class="bg-white border border-zinc-200 p-4 sm:p-5 mb-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <button role="switch" :aria-checked="state.settings.enabled" :disabled="saving"
                        :class="['relative w-14 h-8 rounded-full transition-colors shrink-0', state.settings.enabled ? 'bg-emerald-600' : 'bg-zinc-300']" @click="toggle">
                        <span :class="['absolute top-1 left-1 w-6 h-6 rounded-full bg-white transition-transform', state.settings.enabled ? 'translate-x-6' : '']"></span>
                    </button>
                    <div>
                        <p class="font-medium">{{ state.settings.enabled ? 'The agents are working' : 'The agents are switched off' }}</p>
                        <p class="text-xs text-zinc-500">{{ state.settings.enabled ? 'Switch off to stop everything at once — no run, no spending.' : 'Nothing runs and nothing is spent while this is off.' }}</p>
                    </div>
                </div>
                <button class="bg-gold text-white px-4 py-2.5 text-sm flex items-center gap-2 disabled:opacity-40" :disabled="!state.settings.enabled || !!working || !state.ai_ready" @click="runNow">
                    <Play class="w-4 h-4" /> Make today's drafts now
                </button>
            </div>

            <p v-if="!state.ai_ready" class="text-sm bg-amber-50 border border-amber-200 text-amber-900 px-3 py-2">The Google AI key is not set on this server, so the agents can't work.</p>
            <p v-if="working" class="text-sm bg-zinc-50 border border-zinc-200 px-3 py-2 flex items-center gap-2"><RefreshCw class="w-4 h-4 animate-spin shrink-0" /> {{ working }} Keep this page open.</p>
            <p v-if="note" class="text-sm bg-zinc-50 border border-zinc-200 px-3 py-2">{{ note }}</p>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-y-5 gap-x-0 lg:gap-x-8">
                <div>
                    <p class="text-[10px] tracking-widest uppercase text-zinc-500 mb-1.5">Spent this month</p>
                    <p class="text-2xl font-serif">{{ money(state.spent) }} <span class="text-sm text-zinc-500 font-sans">of {{ money(state.settings.monthly_cap / 100) }}</span></p>
                    <div class="h-2 bg-zinc-100 mt-2"><div :class="['h-2', spentPercent >= 90 ? 'bg-red-500' : 'bg-gold']" :style="{ width: spentPercent + '%' }"></div></div>
                    <p class="text-xs text-zinc-500 mt-2">{{ state.drafts_this_month }} draft{{ state.drafts_this_month === 1 ? '' : 's' }} made this month. A draft with an AI picture costs about 8–10 cents. At the cap the agents stop until next month.</p>
                </div>
                <div class="lg:col-span-2 space-y-3">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <label class="text-xs text-zinc-600">Most to spend in a month ($)
                            <input v-model.number="capDollars" type="number" min="0" :max="state.limits.monthly_cap[1] / 100" step="1" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" />
                        </label>
                        <label class="text-xs text-zinc-600">Posts to draft each day
                            <input v-model.number="form.posts_per_day" type="number" :min="state.limits.posts_per_day[0]" :max="state.limits.posts_per_day[1]" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" />
                        </label>
                        <label class="text-xs text-zinc-600">Pictures
                            <select v-model="form.pictures" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm bg-white">
                                <option :value="true">AI picture of someone wearing it</option>
                                <option :value="false">The product's own photo (free)</option>
                            </select>
                        </label>
                    </div>
                    <label class="flex items-start gap-2 text-xs text-zinc-700 cursor-pointer">
                        <input v-model="form.stories" type="checkbox" class="mt-0.5 w-4 h-4" />
                        <span>Make a story clip with music for every morning's drafts too
                            <span class="block text-zinc-500">The draft's picture gently moving for {{ 6 }} seconds with instrumental music, for Facebook and Instagram Stories — about {{ money(state.story_estimate) }} each. Left off, a story is just the picture (free), or you make a clip on the drafts you choose.</span>
                            <select v-if="form.stories" v-model="form.story_music" class="mt-1.5 border border-zinc-300 px-2 py-1.5 text-sm bg-white" aria-label="Music for the daily story clips" @click.stop>
                                <option v-for="m in state.story_music" :key="m.id" :value="m.id">{{ m.name }}</option>
                            </select>
                        </span>
                    </label>
                    <label class="flex items-start gap-2 text-xs text-zinc-700 cursor-pointer">
                        <input v-model="form.reels" type="checkbox" class="mt-0.5 w-4 h-4" />
                        <span>Make a reel for every morning's drafts too
                            <span class="block text-zinc-500">A reel is a {{ form.reel_seconds }}-second try-on video made from the draft's picture, about {{ money(state.reel_estimate) }} each. Left off, you make one with a button on the drafts you like.</span>
                        </span>
                    </label>
                    <div class="flex flex-wrap items-end gap-4">
                        <label class="flex items-start gap-2 text-xs text-zinc-700 cursor-pointer">
                            <input v-model="form.reel_voice" type="checkbox" class="mt-0.5 w-4 h-4" />
                            <span>A voice-over says each draft's reel line
                                <span class="block text-zinc-500">Over soft music. Off = music only. Listen before you approve — nothing checks the sound for you.</span>
                            </span>
                        </label>
                        <label class="text-xs text-zinc-600">Reel length
                            <span class="flex items-center gap-1 mt-1"><input v-model.number="form.reel_seconds" type="number" :min="state.limits.reel_seconds[0]" :max="state.limits.reel_seconds[1]" class="w-20 border border-zinc-300 px-3 py-2 text-sm" /> seconds</span>
                            <span class="block text-zinc-500 mt-0.5">Up to {{ state.limits.reel_seconds[1] }}. Over 15 is made in two parts (about two minutes).</span>
                        </label>
                        <label class="flex items-start gap-2 text-xs text-zinc-700 cursor-pointer">
                            <input v-model="form.reel_trends" type="checkbox" class="mt-0.5 w-4 h-4" />
                            <span>Follow what's trending in Zimbabwe
                                <span class="block text-zinc-500">One Google search a day (about 2 cents) shapes each reel's idea, moves and music.</span>
                            </span>
                        </label>
                    </div>
                    <details v-if="state.trends?.notes?.length" class="text-xs text-zinc-600">
                        <summary class="cursor-pointer">What the reels are following{{ state.trends.date ? ` (${state.trends.date})` : '' }}</summary>
                        <ul class="mt-1 space-y-0.5 pl-4 list-disc">
                            <li v-for="(n, k) in state.trends.notes" :key="k">{{ n }}</li>
                        </ul>
                    </details>
                    <div>
                        <p class="text-xs text-zinc-600 mb-1">Write each post for</p>
                        <div class="flex flex-wrap gap-2">
                            <button v-for="p in state.all_platforms" :key="p" :class="['px-3 py-1.5 text-sm border', form.platforms.includes(p) ? 'bg-black text-white border-black' : 'border-zinc-300 hover:bg-zinc-50']" @click="togglePlatform(p)">{{ PLATFORM_NAMES[p] }}</button>
                        </div>
                    </div>
                    <label class="block text-xs text-zinc-600">How the brand speaks — your notes to the team (optional)
                        <textarea v-model="form.voice" rows="2" maxlength="600" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" placeholder="e.g. Never shout. Speak to working women in Harare and Bulawayo. Mention church and weddings when it fits."></textarea>
                    </label>
                    <div>
                        <p class="text-xs text-zinc-600 mb-1.5">Posting — an approved draft can go straight to</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <div v-for="p in ['facebook', 'instagram']" :key="p" class="border border-zinc-200 px-3 py-2 text-sm">
                                <p class="font-medium flex items-center gap-2">
                                    <span :class="['w-2 h-2 rounded-full shrink-0', state.connections[p].connected ? 'bg-emerald-500' : 'bg-zinc-300']"></span>
                                    {{ PLATFORM_NAMES[p] }}<span v-if="state.connections[p].connected" class="font-normal text-zinc-500 truncate">· {{ state.connections[p].name }}</span>
                                </p>
                                <label v-if="state.connections[p].connected" class="flex items-center gap-2 mt-1.5 text-xs text-zinc-700 cursor-pointer min-h-8">
                                    <input type="checkbox" :checked="form.auto_post.includes(p)" class="w-4 h-4" @change="toggleAutoPost(p)" /> Post there the moment I approve
                                </label>
                                <label v-if="state.connections[p].connected" class="flex items-center gap-2 text-xs text-zinc-700 cursor-pointer min-h-8">
                                    <input type="checkbox" :checked="form.auto_post.includes(p + '_story')" class="w-4 h-4" @change="toggleAutoPost(p + '_story')" /> And as a story (its clip with music if it has one, else the picture)
                                </label>
                                <p v-else class="text-xs text-zinc-500 mt-1">{{ state.connections[p].error }}</p>
                            </div>
                        </div>
                        <button class="text-xs text-zinc-600 underline mt-1.5" :disabled="checking" @click="recheck">{{ checking ? 'Asking Meta…' : 'Check the connection again' }}</button>
                        <!-- When an approved draft goes to the platforms ticked above: at once, or at set times through the day. -->
                        <div v-if="form.auto_post.length" class="border border-zinc-200 px-3 py-2 text-sm mt-2 space-y-2">
                            <p class="font-medium">When to post approved drafts</p>
                            <label class="flex items-center gap-2 text-xs cursor-pointer"><input v-model="form.post_mode" type="radio" value="now" class="w-4 h-4" /> The moment I approve</label>
                            <label class="flex items-center gap-2 text-xs cursor-pointer"><input v-model="form.post_mode" type="radio" value="schedule" class="w-4 h-4" /> At set times through the day (Harare time) — one draft per time</label>
                            <div v-if="form.post_mode === 'schedule'" class="flex flex-wrap items-center gap-2 pl-6">
                                <span v-for="(t, k) in form.post_times" :key="k" class="flex items-center gap-1">
                                    <input v-model="form.post_times[k]" type="time" :aria-label="`Posting time ${k + 1}`" class="border border-zinc-300 px-2 py-1.5 text-sm" />
                                    <button v-if="form.post_times.length > 1" type="button" class="text-zinc-400 hover:text-red-700 px-1" :aria-label="`Remove ${t}`" @click="removeTime(k)">×</button>
                                </span>
                                <button v-if="form.post_times.length < 8" type="button" class="text-xs underline text-zinc-600" @click="addTime">Add a time</button>
                            </div>
                            <p class="text-xs text-zinc-500">{{ form.post_mode === 'schedule' ? 'Each approved draft takes the next free time. You still approve every one — this only chooses when. Save settings to keep the times.' : 'Each draft goes up as soon as you press Approve.' }} TikTok is always posted by hand.</p>
                        </div>
                        <!-- TikTok: a person signs the shop's account in. It never posts by itself — TikTok requires choices for every post. -->
                        <div v-if="state.youtube" class="border border-zinc-200 px-3 py-2 text-sm mt-2">
                            <div class="flex items-center justify-between gap-2 flex-wrap">
                                <p class="font-medium flex items-center gap-2 min-w-0">
                                    <span :class="['w-2 h-2 rounded-full shrink-0', state.youtube.connected ? 'bg-emerald-500' : 'bg-zinc-300']"></span>
                                    YouTube<span v-if="state.youtube.connected" class="font-normal text-zinc-500 truncate">· {{ state.youtube.name }}</span>
                                </p>
                                <button v-if="state.youtube.connected" class="text-xs text-zinc-600 underline min-h-8" @click="disconnectYouTube">Disconnect</button>
                                <button v-else-if="state.youtube.configured" class="bg-black text-white px-3 py-2 text-xs" @click="connectYouTube">Connect YouTube</button>
                            </div>
                            <p v-if="state.youtube.connected" class="text-xs text-zinc-500 mt-1">A draft with a reel gets "Post the reel to YouTube" — it goes up as a Short. You choose who can see each one, so it is never posted automatically. The same channel posts the <router-link to="/admin/tutorials" class="underline">tutorial adverts</router-link>.</p>
                            <p v-else class="text-xs text-zinc-500 mt-1">{{ state.youtube.error }} <router-link v-if="state.youtube.configured" to="/admin/tutorials" class="underline">The Google set-up steps are on Tutorial adverts.</router-link></p>
                        </div>
                        <div v-if="state.tiktok" class="border border-zinc-200 px-3 py-2 text-sm mt-2">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="font-medium flex items-center gap-2 min-w-0">
                                    <span :class="['w-2 h-2 rounded-full shrink-0', state.tiktok.connected ? 'bg-emerald-500' : 'bg-zinc-300']"></span>
                                    TikTok<span v-if="state.tiktok.connected" class="font-normal text-zinc-500 truncate">· {{ state.tiktok.name }}</span>
                                </p>
                                <button v-if="state.tiktok.connected" class="text-xs text-zinc-600 underline min-h-8" @click="disconnectTikTok">Disconnect</button>
                                <button v-else-if="state.tiktok.configured" class="bg-black text-white px-3 py-2 text-xs" @click="connectTikTok">Connect TikTok</button>
                            </div>
                            <p v-if="state.tiktok.connected" class="text-xs text-zinc-500 mt-1">Posted from each approved draft with "Post to TikTok". TikTok asks you to choose who can see every post, so it is never posted automatically.</p>
                            <p v-else class="text-xs text-zinc-500 mt-1">{{ state.tiktok.error }}</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-3">
                        <button class="border border-zinc-300 px-4 py-2 text-sm hover:bg-zinc-50 disabled:opacity-40" :disabled="saving" @click="save()">{{ saving ? 'Saving…' : 'Save settings' }}</button>
                        <span v-if="saved" class="text-xs text-emerald-700">Saved.</span>
                    </div>
                </div>
            </div>

            <p v-if="state.daily_overdue" class="text-xs bg-amber-50 border border-amber-200 text-amber-900 px-3 py-2">
                The 6 a.m. daily run {{ state.last_daily ? `last happened ${when(state.last_daily)}` : 'has never happened' }}. It needs the Scheduler switched on for this environment in Laravel Cloud. Until then, use "Make today's drafts now".
            </p>
            <p v-else-if="state.last_daily" class="text-xs text-zinc-500">The daily run last checked in {{ when(state.last_daily) }}.</p>
        </section>

        <!-- ═════ The shop's AI stylists ═════ -->
        <section v-if="state" class="bg-white border border-zinc-200 p-4 sm:p-5 mb-6">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-3">
                <div>
                    <h2 class="font-medium">Stylists</h2>
                    <p class="text-xs text-zinc-500 max-w-2xl">The face in the pictures and videos, so shoppers recognise who is showing the piece: an invented AI stylist (every post says she is AI), or a real person who has agreed to it (every post says she appears with her permission and that it was made with AI). With none, each picture has a different model.</p>
                </div>
                <button v-if="state.personas.length < state.max_personas && !personaForm.open" class="border border-zinc-300 px-3 py-2 text-sm flex items-center gap-1.5 hover:bg-zinc-50" @click="personaForm.open = true"><UserPlus class="w-4 h-4" /> Add a stylist</button>
            </div>

            <div class="flex flex-wrap gap-4">
                <div v-for="p in state.personas" :key="p.id" class="w-40">
                    <div class="relative">
                        <img v-if="p.preview_url || p.portrait_url" :src="p.preview_url || p.portrait_url" alt="" class="w-40 aspect-[4/5] object-cover object-top bg-zinc-100" />
                        <div v-else class="w-40 aspect-[4/5] bg-zinc-100 flex items-center justify-center text-xs text-zinc-500 text-center px-3">No portrait yet</div>
                        <span v-if="p.preview_url" class="absolute top-2 left-2 bg-amber-500 text-white text-[10px] tracking-wide uppercase px-2 py-1">{{ p.portrait_url ? 'New look to approve' : 'Approve her?' }}</span>
                        <span v-else-if="p.status === 'active'" class="absolute top-2 left-2 bg-emerald-600 text-white text-[10px] tracking-wide uppercase px-2 py-1">Working</span>
                    </div>
                    <p v-if="p.real" class="text-[11px] text-zinc-600 mt-1.5">Real person · with permission</p>
                    <p :class="['text-sm font-medium', p.real ? '' : 'mt-1.5']">{{ p.name }} <span class="text-xs font-normal text-zinc-500">· models {{ p.gender === 'man' ? "men's" : "women's" }} pieces</span></p>
                    <p v-if="personaBusy[p.id]" class="text-xs text-zinc-600 flex items-center gap-1.5 mt-1"><RefreshCw class="w-3.5 h-3.5 animate-spin" /> {{ personaBusy[p.id] }}</p>
                    <div v-else class="flex flex-wrap gap-x-3 gap-y-1 mt-1 text-xs">
                        <button v-if="p.preview_url" class="text-emerald-700 font-medium underline" @click="personaDo(p, 'approve')">Yes, that's {{ p.gender === 'man' ? 'him' : 'her' }}</button>
                        <button class="text-zinc-600 underline disabled:opacity-40" :disabled="!state.settings.enabled" :title="state.settings.enabled ? 'One picture, about 9 cents' : 'Switch the agents on first'" @click="personaDo(p, 'portrait')">{{ p.real ? (p.preview_url || p.portrait_url ? 'Make the sheet again' : 'Make the character sheet') : (p.preview_url || p.portrait_url ? 'Try another look' : 'Make a portrait') }}</button>
                        <button class="text-zinc-600 underline" @click="personaUpload = { id: personaUpload.id === p.id ? '' : p.id, file: null, invented: false, photos: [] }">{{ p.real ? 'Photos or my own sheet' : 'Upload my own' }}</button>
                        <button class="text-zinc-500 underline hover:text-red-700" @click="personaDo(p, 'retire')">Retire</button>
                    </div>
                    <div v-if="personaUpload.id === p.id && !personaBusy[p.id]" class="mt-2 p-2 border border-zinc-200 bg-zinc-50 text-xs space-y-2">
                        <input type="file" accept="image/jpeg,image/png,image/webp" class="w-full text-xs" :aria-label="`A model picture for ${p.name}`" @change="personaUpload.file = $event.target.files[0] || null" />
                        <label class="flex items-start gap-1.5 cursor-pointer"><input v-model="personaUpload.invented" type="checkbox" class="w-4 h-4 mt-0.5 shrink-0" /> <span>{{ p.real ? `A character sheet of ${p.name}, who has agreed to this` : 'AI-made — not a photo of a real person' }}</span></label>
                        <button class="bg-black text-white px-3 py-1.5 disabled:opacity-40" :disabled="!personaUpload.file || !personaUpload.invented" @click="uploadPersona(p, personaUpload.file)">Upload</button>
                        <template v-if="p.real">
                            <p class="pt-2 border-t border-zinc-200">Or new photos of {{ p.name }} to make the sheet from ({{ p.photos }} kept now):</p>
                            <input type="file" multiple accept="image/jpeg,image/png,image/webp" class="w-full text-xs" :aria-label="`New photos of ${p.name}`" @change="personaUpload.photos = [...($event.target.files || [])].slice(0, 6)" />
                            <button class="bg-black text-white px-3 py-1.5 disabled:opacity-40" :disabled="personaUpload.photos.length < 2 || !personaUpload.invented" @click="sendPhotos(p, personaUpload.photos)">Use these photos</button>
                        </template>
                    </div>
                </div>
                <p v-if="!state.personas.length && !personaForm.open" class="text-sm text-zinc-500">No stylists yet.</p>
            </div>

            <form v-if="personaForm.open" class="mt-4 pt-4 border-t border-zinc-100 grid grid-cols-1 sm:grid-cols-2 gap-3 max-w-3xl" @submit.prevent="addPersona">
                <div class="sm:col-span-2 flex flex-wrap gap-2 text-sm">
                    <button v-for="k in [['invented', 'An invented AI stylist'], ['real', 'A real person, with their permission']]" :key="k[0]" type="button" :aria-pressed="personaForm.kind === k[0]" :class="['px-3 py-2 border min-h-11', personaForm.kind === k[0] ? 'bg-black text-white border-black' : 'border-zinc-300 hover:bg-zinc-50']" @click="personaForm.kind = k[0]">{{ k[1] }}</button>
                </div>
                <label class="text-xs text-zinc-600">First name
                    <input v-model="personaForm.name" type="text" maxlength="40" required placeholder="Tari" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" />
                </label>
                <label class="text-xs text-zinc-600">Models
                    <select v-model="personaForm.gender" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm bg-white"><option value="woman">Women's pieces</option><option value="man">Men's pieces</option></select>
                </label>
                <div v-if="personaForm.kind === 'real'" class="sm:col-span-2 border border-zinc-200 bg-zinc-50 p-3 space-y-2">
                    <label class="block text-xs text-zinc-600">Photos of them — {{ (state.persona_photos || [2, 6]).join(' to ') }}
                        <input type="file" multiple accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-sm" @change="personaForm.photos = [...($event.target.files || [])].slice(0, (state.persona_photos || [2, 6])[1])" />
                    </label>
                    <p class="text-xs text-zinc-500">Clear, well-lit photos: the face from the front, one from the side if you have it, and at least one showing them full length. <b>Only them in each photo</b> — crop out anyone else, and never a photo with a child in it. The first photo decides the hair and glasses unless you say otherwise below. They are sent to Google to make the sheet.</p>
                    <label class="block text-xs text-zinc-600">Notes (optional) — which hair, glasses or look to keep
                        <input v-model="personaForm.look" type="text" maxlength="600" placeholder="The braided updo and the clear-framed glasses." class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm bg-white" />
                    </label>
                    <label class="flex items-start gap-2 text-xs text-zinc-700 cursor-pointer">
                        <input v-model="personaForm.consent" type="checkbox" class="w-4 h-4 mt-0.5 shrink-0" />
                        <span>{{ personaForm.name.trim() || 'This person' }} has agreed to appear as the shop's presenter in pictures and videos made by AI, and knows each one will say so. (Who ticked this, and when, is kept.)</span>
                    </label>
                </div>
                <label v-if="personaForm.kind !== 'real'" class="text-xs text-zinc-600 sm:col-span-2">How they look — an invented person, never someone real
                    <textarea v-model="personaForm.look" rows="2" maxlength="600" :required="!personaForm.file" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" placeholder="A Zimbabwean woman of about thirty with deep brown skin, natural shoulder-length hair, a medium build and a warm smile."></textarea>
                </label>
                <label class="text-xs text-zinc-600 sm:col-span-2">How posts about them should sound (optional)
                    <input v-model="personaForm.voice" type="text" maxlength="300" placeholder="Warm and practical; talks about where she would wear it." class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm" />
                </label>
                <div v-if="personaForm.kind !== 'real'" class="sm:col-span-2 border border-zinc-200 bg-zinc-50 p-3 space-y-2">
                    <label class="block text-xs text-zinc-600">Or upload your own model (optional)
                        <input type="file" accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-sm" @change="personaForm.file = $event.target.files[0] || null" />
                    </label>
                    <p class="text-xs text-zinc-500">One picture of the model, or a character sheet showing them from several sides — JPG, PNG or WebP up to 10 MB. The clearer the face, the more alike they look from post to post. With a picture, the description above can be left empty.</p>
                    <label v-if="personaForm.file" class="flex items-start gap-2 text-xs text-zinc-700 cursor-pointer">
                        <input v-model="personaForm.invented" type="checkbox" class="w-4 h-4 mt-0.5 shrink-0" />
                        <span>This is an AI-made model — an invented person, not a photo of a real person. (A real person's picture must never be used: the posts say the stylist is AI.)</span>
                    </label>
                </div>
                <p v-if="personaForm.error" class="text-xs text-red-700 sm:col-span-2">{{ personaForm.error }}</p>
                <p class="text-xs text-zinc-500 sm:col-span-2">{{ personaForm.kind === 'real' ? 'Adding makes their character sheet from the photos — front, side and full length (about 9 cents).' : personaForm.file ? 'Uploading your own picture costs nothing.' : 'Adding makes a first portrait (about 9 cents).' }} Nothing uses them until you approve the face.</p>
                <div class="flex gap-2 sm:col-span-2">
                    <button type="submit" class="bg-gold text-white px-4 py-2 text-sm disabled:opacity-40" :disabled="personaForm.busy || (personaForm.kind === 'real' ? (personaForm.photos.length < 2 || !personaForm.consent) : ((!personaForm.file && !state.settings.enabled) || (personaForm.file && !personaForm.invented)))">{{ personaForm.busy ? 'Adding…' : personaForm.kind === 'real' ? 'Add and make the character sheet' : personaForm.file ? 'Add with my picture' : 'Add and make a portrait' }}</button>
                    <button type="button" class="border border-zinc-300 px-4 py-2 text-sm" @click="personaForm.open = false">Cancel</button>
                    <span v-if="!state.settings.enabled && !personaForm.file" class="text-xs text-amber-800 self-center">Switch the agents on first.</span>
                </div>
            </form>
        </section>

        <!-- ═════ Lookbooks: several pieces in one album ═════ -->
        <section v-if="state && books" class="bg-white border border-zinc-200 p-4 sm:p-5 mb-6">
            <div class="flex flex-wrap items-start justify-between gap-3 mb-3">
                <div>
                    <h2 class="font-medium">Lookbooks</h2>
                    <p class="text-xs text-zinc-500 max-w-2xl">Several pieces in one post: an album on Facebook, a swipe-through on Instagram. The Director chooses which of your approved drafts go together and writes a title and a line; every picture is one you already approved, and each piece's name, price and link are written from the shop's records. Nothing is posted until you approve it.</p>
                </div>
                <button class="border border-zinc-300 px-3 py-2 text-sm flex items-center gap-1.5 hover:bg-zinc-50 disabled:opacity-50" :disabled="bookBusy === 'make' || books.ready < books.min || !state.settings.enabled" @click="makeBook">
                    <ImagePlus class="w-4 h-4" /> {{ bookBusy === 'make' ? 'Choosing the pieces…' : 'Make a lookbook (under 1¢)' }}
                </button>
            </div>
            <p v-if="books.ready < books.min" class="text-xs text-zinc-500">A lookbook needs at least {{ books.min }} approved drafts from the last month whose pieces can still be bought — there {{ books.ready === 1 ? 'is 1' : `are ${books.ready}` }} so far.</p>

            <div v-for="b in books.lookbooks" :key="b.id" class="border border-zinc-200 mt-3">
                <button class="w-full flex items-center gap-3 p-3 text-left hover:bg-zinc-50" @click="bookOpen = bookOpen === b.id ? '' : b.id">
                    <span class="flex -space-x-3 shrink-0">
                        <img v-for="p in b.pieces.slice(0, 4)" :key="p.id" :src="p.image_url" alt="" class="w-10 h-12 object-cover object-top border border-white bg-zinc-100" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-medium truncate">{{ b.title }}</span>
                        <span class="block text-xs text-zinc-500">{{ b.pieces.length }} pieces · {{ b.status === 'review' ? 'to review' : b.status === 'approved' ? 'ready to post' : 'posted' }} · {{ when(b.created_at) }}</span>
                    </span>
                    <ChevronDown class="w-4 h-4 text-zinc-400 shrink-0 transition-transform" :class="bookOpen === b.id ? 'rotate-180' : ''" />
                </button>

                <div v-if="bookOpen === b.id" class="border-t border-zinc-200 p-3 sm:p-4 space-y-3">
                    <div class="flex gap-3 overflow-x-auto scroll-strip">
                        <div v-for="(p, n) in b.pieces" :key="p.id" class="w-32 shrink-0">
                            <img :src="p.image_url" alt="" class="w-32 aspect-[4/5] object-cover object-top bg-zinc-100" />
                            <p class="text-xs mt-1 truncate">{{ n + 1 }}. {{ p.title }}</p>
                            <p class="text-xs text-zinc-500">{{ p.price }}<span v-if="p.series"> · series</span></p>
                            <button v-if="b.status !== 'posted' && b.pieces.length > books.min" class="text-xs text-zinc-500 underline" :disabled="bookBusy === b.id" @click="changeBook(b, { remove: p.id })">Take out</button>
                        </div>
                    </div>
                    <p v-if="b.dropped" class="text-xs text-amber-800">{{ b.dropped }} piece{{ b.dropped === 1 ? '' : 's' }} sold out or came off sale since this was made and {{ b.dropped === 1 ? 'is' : 'are' }} left out.</p>
                    <p v-for="i in b.issues" :key="i" class="text-xs bg-amber-50 border border-amber-200 text-amber-900 px-3 py-2">{{ i }}</p>

                    <div v-if="b.status !== 'posted'" class="grid sm:grid-cols-2 gap-3">
                        <label class="block text-xs text-zinc-500">Title
                            <input v-model="b.title" maxlength="80" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm text-zinc-900" @change="changeBook(b, { title: b.title })" />
                        </label>
                        <label class="block text-xs text-zinc-500">The line under it (no prices — they are written below it for you)
                            <input v-model="b.intro" maxlength="300" class="mt-1 w-full border border-zinc-300 px-3 py-2 text-sm text-zinc-900" @change="changeBook(b, { intro: b.intro })" />
                        </label>
                    </div>

                    <details class="text-xs">
                        <summary class="cursor-pointer text-zinc-600">What will be posted</summary>
                        <div class="grid sm:grid-cols-2 gap-3 mt-2">
                            <div><p class="text-zinc-500 mb-1">Facebook</p><pre class="whitespace-pre-wrap break-words bg-zinc-50 border border-zinc-200 p-3 font-sans">{{ b.captions.facebook }}</pre></div>
                            <div><p class="text-zinc-500 mb-1">Instagram</p><pre class="whitespace-pre-wrap break-words bg-zinc-50 border border-zinc-200 p-3 font-sans">{{ b.captions.instagram }}</pre></div>
                        </div>
                    </details>

                    <div class="flex flex-wrap items-center gap-2">
                        <template v-if="b.status === 'review'">
                            <button class="bg-zinc-900 text-white px-4 py-2 text-sm flex items-center gap-1.5 disabled:opacity-50" :disabled="bookBusy === b.id || b.issues.length > 0" @click="changeBook(b, { status: 'approved' })"><Check class="w-4 h-4" /> Approve</button>
                            <button class="border border-zinc-300 px-4 py-2 text-sm flex items-center gap-1.5" :disabled="bookBusy === b.id" @click="changeBook(b, { status: 'rejected' })"><X class="w-4 h-4" /> Turn down</button>
                        </template>
                        <template v-else>
                            <template v-for="pf in ['facebook', 'instagram']" :key="pf">
                                <a v-if="bookPost(b, pf)?.status === 'posted'" :href="bookPost(b, pf).permalink || undefined" target="_blank" rel="noopener" class="text-sm text-emerald-700 underline">On {{ PLATFORM_NAMES[pf] }}</a>
                                <button v-else class="border border-zinc-300 px-4 py-2 text-sm flex items-center gap-1.5 hover:bg-zinc-50 disabled:opacity-50" :disabled="!!bookBusy || !state.connections[pf]?.connected" :title="state.connections[pf]?.error || ''" @click="postBook(b, pf)">
                                    <Send class="w-4 h-4" /> {{ bookBusy === b.id + pf ? 'Posting…' : `Post the album to ${PLATFORM_NAMES[pf]}` }}
                                </button>
                            </template>
                            <button v-if="b.status === 'approved'" class="text-xs text-zinc-500 underline" :disabled="!!bookBusy" @click="changeBook(b, { status: 'rejected' })">Turn down</button>
                        </template>
                    </div>
                    <p v-for="pf in ['facebook', 'instagram']" :key="pf + 'e'" v-show="bookPost(b, pf)?.status === 'failed'" class="text-xs text-red-700">{{ PLATFORM_NAMES[pf] }}: {{ bookPost(b, pf)?.error }}</p>
                </div>
            </div>
        </section>

        <!-- ═════ The drafts ═════ -->
        <div class="flex text-sm scroll-strip gap-1 mb-4">
            <button v-for="t in tabs" :key="t[0]" :class="['px-3 py-2 border whitespace-nowrap', tab === t[0] ? 'bg-black text-white border-black' : 'bg-white border-zinc-300 hover:bg-zinc-50']"
                @click="tab = t[0]; page = 1; loadItems()">{{ t[1] }}<span v-if="counts[t[0]]" class="ml-1.5 opacity-70">{{ counts[t[0]] }}</span></button>
        </div>

        <p v-if="loading && !items.length" class="text-sm text-zinc-500">Loading…</p>
        <p v-else-if="!items.length" class="text-sm text-zinc-500 bg-white border border-zinc-200 p-6">
            {{ tab === 'review' ? 'No drafts are waiting. They arrive each morning once the agents are on, or press "Make today\'s drafts now".' : 'Nothing here yet.' }}
        </p>

        <div :class="collapsible ? 'space-y-2' : 'space-y-5'">
            <article v-for="i in items" :key="i.id" class="bg-white border border-zinc-200">
                <!-- One line per finished draft; press it to open the whole thing. -->
                <button v-if="collapsible" type="button" class="w-full flex items-center gap-3 px-3 py-2 text-left hover:bg-zinc-50" :aria-expanded="isOpen(i)" @click="view[i.id].open = !view[i.id].open">
                    <img v-if="i.image_url" :src="i.image_url" alt="" loading="lazy" class="w-10 h-12 object-cover object-top bg-zinc-100 shrink-0" />
                    <span v-else class="w-10 h-12 bg-zinc-100 shrink-0"></span>
                    <span class="min-w-0 flex-1">
                        <span class="block text-sm font-medium truncate">{{ i.title }}<span v-if="i.price" class="text-zinc-500 font-normal"> · {{ i.price }}</span></span>
                        <span class="block text-xs text-zinc-500 truncate">
                            {{ tab === 'posted' ? 'Posted' : 'Turned down' }} {{ when(i.posted_at || i.reviewed_at || i.created_at) }}
                            <template v-if="wentTo(i).length"> · on {{ wentTo(i).join(', ') }}</template>
                            <template v-else-if="tab === 'posted'"> · posted by hand</template>
                            <template v-if="tab === 'posted' && state?.tiktok?.connected && !['posted', 'posting'].includes(i.posts.tiktok?.status)"> · <span class="text-amber-800">not on TikTok yet</span></template>
                            <template v-if="tab === 'posted' && i.video_status === 'ready' && state?.youtube?.connected && !['posted', 'posting'].includes(i.posts.youtube?.status)"> · <span class="text-amber-800">reel not on YouTube yet</span></template>
                            <template v-if="tab === 'rejected' && i.reject_reason"> · {{ i.reject_reason }}</template>
                        </span>
                    </span>
                    <ChevronDown :class="['w-4 h-4 text-zinc-500 shrink-0 transition-transform', isOpen(i) ? 'rotate-180' : '']" />
                </button>
                <div v-if="isOpen(i)" :class="['lg:grid lg:grid-cols-[300px_minmax(0,1fr)]', collapsible ? 'border-t border-zinc-200' : '']">
                <!-- Picture -->
                <div class="p-4 border-b lg:border-b-0 lg:border-r border-zinc-200">
                    <video v-if="i.video_status === 'ready' && view[i.id]?.showReel" :src="i.video_url" :poster="i.image_url" controls playsinline preload="metadata" class="w-full aspect-[9/16] bg-black"></video>
                    <div v-else-if="i.image_url" class="relative">
                        <img :src="view[i.id]?.compare && i.source_image_url ? i.source_image_url : i.image_url" alt="" class="w-full aspect-[4/5] object-contain bg-zinc-100" loading="lazy" />
                        <span v-if="i.image_ai" class="absolute top-2 left-2 bg-black/75 text-white text-[10px] tracking-wide uppercase px-2 py-1">{{ view[i.id]?.compare ? 'The product photo' : 'AI picture' }}</span>
                    </div>
                    <div v-else class="w-full aspect-[4/5] bg-zinc-100 flex items-center justify-center text-xs text-zinc-500 text-center px-4">{{ i.status === 'planned' ? 'Not made yet' : 'No picture' }}</div>
                    <div v-if="i.image_url" class="flex flex-wrap gap-2 mt-2 text-xs">
                        <button v-if="i.image_ai && i.source_image_url" class="border border-zinc-300 px-2.5 py-1.5 hover:bg-zinc-50" @click="view[i.id].compare = !view[i.id].compare">{{ view[i.id]?.compare ? 'Show the AI picture' : 'Compare with the product photo' }}</button>
                        <a :href="i.image_url" :download="`blessluxe-${i.id}.jpg`" target="_blank" rel="noopener" class="border border-zinc-300 px-2.5 py-1.5 hover:bg-zinc-50 flex items-center gap-1"><Download class="w-3.5 h-3.5" /> Download</a>
                    </div>
                    <!-- The reel: made on request, about a minute, shown here beside its picture. -->
                    <div v-if="['review', 'flagged', 'approved'].includes(i.status) && i.image_url" class="mt-2 text-xs">
                        <p v-if="i.video_status === 'making'" class="flex items-center gap-1.5 text-zinc-700"><RefreshCw class="w-3.5 h-3.5 animate-spin" /> {{ i.reel_plan?.stage === 2 ? 'Making the longer part' : 'Making the reel' }} — {{ (i.reel_plan?.seconds || 8) > 15 ? 'about two minutes' : 'about a minute' }}. You can carry on.</p>
                        <!-- The plan the reel follows: written from the piece and today's trends, kept until a new idea is asked for. -->
                        <div v-if="i.reel_plan?.shots?.length" class="mb-2 border border-zinc-200 bg-zinc-50 p-2">
                            <p class="font-medium text-zinc-700">{{ i.reel_plan.concept || 'The reel' }} <span class="font-normal text-zinc-500">· {{ i.reel_plan.mode === 'influencer' ? (i.reel_plan.style === 'talk_first' ? 'she talks first' : 'she talks to camera') : 'voice-over' }}{{ i.reel_plan.engine && i.reel_plan.engine !== 'google' ? ' · ' + ((state?.reel_engines || []).find(e => e.id === i.reel_plan.engine)?.name || i.reel_plan.engine) : '' }} · {{ i.reel_plan.seconds }}s · {{ i.reel_plan.music }}</span></p>
                            <ol class="mt-1 space-y-0.5 text-zinc-600">
                                <li v-for="(sh, k) in i.reel_plan.shots" :key="k"><span class="tabular-nums text-zinc-400">{{ sh.from }}–{{ sh.to }}s</span> {{ sh.shot }}</li>
                            </ol>
                            <button v-if="i.video_status !== 'making'" class="mt-1 underline text-zinc-600" @click="newReelIdea(i)">New idea next time</button>
                        </div>
                        <div v-if="i.video_status === 'ready'" class="flex flex-wrap gap-2">
                            <button class="border border-zinc-300 px-2.5 py-1.5 hover:bg-zinc-50" @click="view[i.id].showReel = !view[i.id].showReel">{{ view[i.id]?.showReel ? 'Show the picture' : 'Show the reel' }}</button>
                            <a :href="i.video_url" :download="`blessluxe-${i.id}.mp4`" target="_blank" rel="noopener" class="border border-zinc-300 px-2.5 py-1.5 hover:bg-zinc-50 flex items-center gap-1"><Download class="w-3.5 h-3.5" /> Reel</a>
                            <button class="text-zinc-500 underline hover:text-red-700" @click="removeReel(i)">Remove the reel</button>
                        </div>
                        <template v-else-if="i.video_status !== 'making'">
                            <label v-if="state?.settings.reel_voice" class="block mb-2 text-zinc-600">What the voice-over says
                                <textarea v-model="i.reel_script" rows="2" maxlength="220" class="mt-1 w-full border border-zinc-300 px-2 py-1.5 text-xs" placeholder="Written by the agents — change it if you like" @input="view[i.id].dirty = true"></textarea>
                                <span :class="['block text-[11px] mt-0.5', lineOver(i) ? 'text-red-700' : 'text-zinc-400']">{{ spokenWords(i.reel_script) }} / {{ state?.speech?.line_room }} words{{ lineOver(i) ? ' — too long to be said before the clip ends; shorten it' : ' — fits' }}</span>
                            </label>
                            <label class="block mb-2 text-zinc-600">What she says to camera <span class="text-zinc-400">(influencer try-on)</span>
                                <textarea v-model="i.reel_talk" rows="2" maxlength="260" class="mt-1 w-full border border-zinc-300 px-2 py-1.5 text-xs" placeholder="She introduces herself as BLESSLUXE's AI stylist and talks about the piece" @input="view[i.id].dirty = true"></textarea>
                                <span :class="['block text-[11px] mt-0.5', talkOver(i) ? 'text-red-700' : 'text-zinc-400']">{{ spokenWords(i.reel_talk) }} / {{ talkRoom() }} words{{ talkOver(i) ? (talkFirst() ? ' — too long for this engine\'s longest reel; shorten it' : ' — too long: her part is at most 10 seconds; shorten it (or choose "she talks first" on another engine)') : ' — fits' }}</span>
                                <span class="block text-[11px] text-zinc-400 mt-0.5">She is AI, so she presents the piece — never "I bought it" or "the process was great". The checker flags lines like that.</span>
                            </label>
                            <p v-if="i.video_status === 'failed'" class="text-red-700 mb-1">{{ i.video_error || 'The reel could not be made.' }}</p>
                            <button class="w-full border border-zinc-300 px-2.5 py-2 hover:bg-zinc-50 flex items-center justify-center gap-1.5 disabled:opacity-40" :disabled="!state?.settings.enabled || lineOver(i)" @click="view[i.id].dirty ? saveEdits(i).then(() => makeReel(i, 'voiceover')) : makeReel(i, 'voiceover')">
                                <Clapperboard class="w-3.5 h-3.5 shrink-0" /> Voice-over try-on · about {{ money(state?.reel_estimate) }}
                            </button>
                            <!-- The influencer reel and its choices are one block: who makes it, how it is laid out, what is heard, then the button. -->
                            <div class="mt-2 border border-zinc-200 bg-zinc-50/60 p-2.5 space-y-2">
                                <p class="font-medium text-zinc-700">Influencer try-on</p>
                                <label v-if="(state?.reel_engines || []).length > 1" class="block text-zinc-500">Made by
                                    <select v-model="reelEngine" class="mt-0.5 block w-full min-w-0 border border-zinc-300 px-2 py-1.5 bg-white text-zinc-800 text-xs">
                                        <option v-for="e in state.reel_engines" :key="e.id" :value="e.id" :disabled="!e.ready">{{ e.name }} · {{ money(i.engine_estimates?.[e.id]) }}{{ e.ready ? '' : ' (no key)' }}</option>
                                    </select>
                                </label>
                                <template v-if="reelEngine !== 'google'">
                                    <label class="block text-zinc-500">Order
                                        <select v-model="reelStyle" class="mt-0.5 block w-full min-w-0 border border-zinc-300 px-2 py-1.5 bg-white text-zinc-800 text-xs">
                                            <option value="show_first">Try-on first, then she talks</option>
                                            <option value="talk_first">She talks first, then shows it</option>
                                        </select>
                                    </label>
                                    <label class="block text-zinc-500">Sound
                                        <select v-model="reelSound" class="mt-0.5 block w-full min-w-0 border border-zinc-300 px-2 py-1.5 bg-white text-zinc-800 text-xs">
                                            <option value="music">With music</option>
                                            <option value="room">Room sound, no music</option>
                                        </select>
                                    </label>
                                </template>
                                <p v-else-if="(state?.reel_engines || []).length > 1" class="text-[11px] text-zinc-400">Google makes it in two parts. The other engines make it in one, and let you choose the order and the sound.</p>
                                <button class="w-full border border-zinc-300 bg-white px-2.5 py-2 hover:bg-zinc-50 flex items-center justify-center gap-1.5 disabled:opacity-40" :disabled="!state?.settings.enabled || !(i.reel_talk || '').trim() || talkOver(i)" @click="view[i.id].dirty ? saveEdits(i).then(() => makeReel(i, 'influencer')) : makeReel(i, 'influencer')">
                                    <Clapperboard class="w-3.5 h-3.5 shrink-0" /> Make it · about {{ money(influencerPrice(i)) }}
                                </button>
                            </div>
                        </template>
                        <p v-if="i.video_status === 'ready'" class="text-[11px] text-zinc-500 mt-1.5">Watch and LISTEN to it through before approving: nothing checks a video or its sound for you. With a reel, "Post" sends the reel, not the picture.</p>
                    </div>
                    <!-- The story: the picture full-screen for 24 hours, or a short clip of it with music. -->
                    <div v-if="['review', 'flagged', 'approved', 'posted'].includes(i.status) && i.image_url" class="mt-2 border border-zinc-200 p-2 text-xs space-y-1.5">
                        <p class="font-medium text-zinc-800">Story <span class="font-normal text-zinc-500">· Facebook and Instagram, gone after a day</span></p>
                        <p v-if="i.story_status === 'making'" class="flex items-center gap-1.5 text-zinc-700"><RefreshCw class="w-3.5 h-3.5 animate-spin" /> Making the clip with music — about a minute.</p>
                        <template v-else-if="i.story_status === 'ready'">
                            <video :src="i.story_url" :poster="i.image_url" controls playsinline preload="none" class="w-full aspect-[9/16] bg-black"></video>
                            <p class="text-[11px] text-zinc-500">Watch and listen before you post it: nothing checks a clip or its music for you.</p>
                            <div class="flex flex-wrap gap-2">
                                <a :href="i.story_url" download class="underline text-zinc-600">Download</a>
                                <button class="underline text-zinc-600" @click="removeStory(i)">Use the picture instead</button>
                            </div>
                        </template>
                        <template v-else>
                            <p v-if="i.story_status === 'failed'" class="text-red-700">{{ i.story_error || 'The clip could not be made.' }}</p>
                            <p class="text-zinc-500">Posted as it is, the story is this picture (free). Or bring it to life with music:</p>
                            <div class="flex flex-wrap items-center gap-2">
                                <select v-model="storyMusic" class="border border-zinc-300 px-2 py-1.5 text-sm bg-white" aria-label="Music">
                                    <option v-for="m in state?.story_music || []" :key="m.id" :value="m.id">{{ m.name }}</option>
                                </select>
                                <button class="border border-zinc-300 px-2 py-1.5 hover:bg-zinc-50 disabled:opacity-40" :disabled="!state?.settings.enabled" @click="makeStory(i)">Make a clip with music · about {{ money(state?.story_estimate) }}</button>
                            </div>
                        </template>
                    </div>
                    <p v-if="i.image_ai && ['approved', 'review', 'flagged'].includes(i.status)" class="text-[11px] text-zinc-500 mt-2">When you post this, switch on the platform's own "AI-generated" label as well.</p>
                </div>

                <!-- Words -->
                <div class="p-4 min-w-0 space-y-3">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="font-medium">{{ i.title }} <span v-if="i.price" class="text-zinc-500 font-normal">· {{ i.price }}</span></p>
                            <p class="text-xs text-zinc-500">{{ i.subject_type === 'series' ? 'Series' : 'Piece' }} · drafted {{ when(i.created_at) }}<span v-if="i.persona"> · modelled by {{ i.persona }}</span><span v-if="i.cost"> · cost {{ money(i.cost) }}</span></p>
                        </div>
                        <span :class="['text-[10px] tracking-widest uppercase px-2 py-1 shrink-0', statusClass(i.status)]">{{ statusLabel(i.status) }}</span>
                    </div>

                    <p v-if="i.why || i.angle" class="text-xs text-zinc-600 bg-zinc-50 border border-zinc-200 px-3 py-2">
                        <span v-if="i.why"><b class="font-medium">Why today:</b> {{ i.why }}</span>
                        <span v-if="i.angle" class="block mt-1"><b class="font-medium">The idea:</b> {{ i.angle }}</span>
                    </p>

                    <ul v-if="i.issues.length" class="text-sm bg-amber-50 border border-amber-200 text-amber-900 px-3 py-2 space-y-1">
                        <li v-for="issue in i.issues" :key="issue">• {{ issue }}</li>
                    </ul>
                    <p v-if="i.error" class="text-sm bg-red-50 border border-red-200 text-red-800 px-3 py-2">{{ i.error }}</p>
                    <p v-if="i.reject_reason" class="text-sm text-zinc-600">Turned down because: {{ i.reject_reason }}</p>

                    <template v-if="Object.keys(i.variants).length">
                        <div class="flex text-xs gap-1 scroll-strip">
                            <button v-for="(text, p) in i.variants" :key="p" :class="['px-2.5 py-1.5 border whitespace-nowrap', view[i.id]?.platform === p ? 'bg-black text-white border-black' : 'border-zinc-300 hover:bg-zinc-50']" @click="view[i.id].platform = p">{{ PLATFORM_NAMES[p] || p }}</button>
                        </div>
                        <textarea v-if="view[i.id]?.platform" v-model="i.variants[view[i.id].platform]" rows="8" :readonly="!['review', 'flagged', 'approved'].includes(i.status)"
                            class="w-full border border-zinc-300 px-3 py-2 text-sm leading-relaxed" @input="view[i.id].dirty = true"></textarea>
                        <div class="flex flex-wrap items-center gap-2 text-xs">
                            <button class="border border-zinc-300 px-2.5 py-1.5 hover:bg-zinc-50 flex items-center gap-1" @click="copy(i, 'text')"><Copy class="w-3.5 h-3.5" /> {{ view[i.id]?.copied === 'text' ? 'Copied' : `Copy the ${PLATFORM_NAMES[view[i.id]?.platform] || ''} text` }}</button>
                            <button v-if="i.link" class="border border-zinc-300 px-2.5 py-1.5 hover:bg-zinc-50 flex items-center gap-1" @click="copy(i, 'link')"><Copy class="w-3.5 h-3.5" /> {{ view[i.id]?.copied === 'link' ? 'Copied' : 'Copy the link' }}</button>
                            <button v-if="view[i.id]?.dirty" class="bg-black text-white px-2.5 py-1.5" @click="saveEdits(i)">Save my changes</button>
                        </div>
                    </template>

                    <!-- Where it has been posted from here -->
                    <ul v-if="Object.keys(i.posts || {}).length" class="text-sm space-y-1">
                        <li v-for="(post, p) in i.posts" :key="p" :class="post.status === 'failed' ? 'text-red-700' : 'text-zinc-700'">
                            <template v-if="post.status === 'posted'">✓ On {{ PLATFORM_NAMES[p] }}<template v-if="post.permalink"> · <a :href="post.permalink" target="_blank" rel="noopener" class="underline">see the post</a></template><template v-else-if="String(p).endsWith('_story')"> · up for 24 hours</template></template>
                            <template v-else-if="post.status === 'failed'">{{ PLATFORM_NAMES[p] }} did not take it: {{ post.error }}</template>
                            <template v-else-if="p === 'tiktok'">TikTok is processing it — this can take a few minutes…</template>
                            <template v-else>Posting to {{ PLATFORM_NAMES[p] }}…</template>
                        </li>
                    </ul>

                    <TikTokPost v-if="tiktokOpen === i.id && ['approved', 'posted'].includes(i.status)" :item="i" @close="tiktokOpen = ''" @done="tiktokDone(i, $event)" />

                    <!-- The reel to YouTube, as a Short -->
                    <div v-if="youtube?.id === i.id" class="border border-zinc-300 bg-zinc-50 p-3 space-y-2 text-sm">
                        <p class="font-medium">Post the reel to YouTube <span class="font-normal text-zinc-500">· {{ state.youtube.name }}</span></p>
                        <label class="block"><span class="block text-xs text-zinc-600 mb-1">Title ({{ youtube.title.length }}/100)</span>
                            <input v-model="youtube.title" maxlength="100" class="w-full border border-zinc-300 px-2 py-1.5 bg-white" /></label>
                        <label class="block"><span class="block text-xs text-zinc-600 mb-1">Who can see it</span>
                            <select v-model="youtube.privacy" class="w-full sm:w-64 border border-zinc-300 px-2 py-1.5 bg-white">
                                <option value="" disabled>Choose…</option>
                                <option v-for="(label, val) in state.youtube.privacy" :key="val" :value="val">{{ label }}</option>
                            </select></label>
                        <p class="text-xs text-zinc-500">It goes up as a Short, with this draft's Facebook words as the description, marked as AI-made and not made for kids.</p>
                        <p v-if="youtube.error" class="text-red-700" role="alert">{{ youtube.error }}</p>
                        <div class="flex gap-2">
                            <button class="bg-black text-white px-4 py-2 text-xs disabled:opacity-50 flex items-center gap-1.5" :disabled="youtube.busy" @click="postYouTube(i)"><Send class="w-3.5 h-3.5" /> {{ youtube.busy ? 'Uploading…' : 'Post now' }}</button>
                            <button class="border border-zinc-300 px-4 py-2 text-xs" :disabled="youtube.busy" @click="youtube = null">Cancel</button>
                        </div>
                    </div>

                    <!-- Actions -->
                    <p v-if="view[i.id]?.busy" class="text-sm text-zinc-600 flex items-center gap-2"><RefreshCw class="w-4 h-4 animate-spin" /> {{ view[i.id].busy }}</p>
                    <div v-else class="flex flex-wrap items-center gap-2 pt-1 border-t border-zinc-100">
                        <template v-if="['planned', 'failed'].includes(i.status)">
                            <button class="bg-gold text-white px-4 py-2 text-sm flex items-center gap-1.5 disabled:opacity-40" :disabled="!state?.settings.enabled" @click="make(i)"><Play class="w-4 h-4" /> {{ i.status === 'failed' ? 'Try again' : 'Make this draft' }}</button>
                        </template>
                        <template v-if="['review', 'flagged'].includes(i.status)">
                            <button class="bg-gold text-white px-4 py-2 text-sm flex items-center gap-1.5" @click="decide(i, 'approve')"><Check class="w-4 h-4" /> Approve</button>
                            <button class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50 flex items-center gap-1.5 disabled:opacity-40" :disabled="!state?.settings.enabled" @click="redo(i, 'picture')"><ImagePlus class="w-4 h-4" /> New picture</button>
                            <button class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50 flex items-center gap-1.5 disabled:opacity-40" :disabled="!state?.settings.enabled" @click="redo(i, 'words')"><PenLine class="w-4 h-4" /> Rewrite</button>
                        </template>
                        <!-- TikTok is offered on a draft that is ready AND on one already posted elsewhere: with "post the
                             moment I approve" ticked for Facebook and Instagram, an approved draft goes straight to Posted,
                             and TikTok — which always needs a person's choices — would otherwise never be offered. -->
                        <button v-if="['approved', 'posted'].includes(i.status) && state?.tiktok?.connected && !['posted', 'posting'].includes(i.posts.tiktok?.status) && tiktokOpen !== i.id" class="bg-black text-white px-3 py-2 text-sm flex items-center gap-1.5" @click="tiktokOpen = i.id">
                            <Send class="w-4 h-4" /> {{ i.posts.tiktok?.status === 'failed' ? 'Try TikTok again' : `Post ${i.video_status === 'ready' ? 'the reel ' : ''}to TikTok…` }}
                        </button>
                        <button v-if="['approved', 'posted'].includes(i.status) && i.video_status === 'ready' && state?.youtube?.connected && !['posted', 'posting'].includes(i.posts.youtube?.status) && youtube?.id !== i.id" class="bg-black text-white px-3 py-2 text-sm flex items-center gap-1.5" @click="youtube = { id: i.id, title: (i.title || '').slice(0, 100), privacy: '', busy: false, error: '' }">
                            <Send class="w-4 h-4" /> {{ i.posts.youtube?.status === 'failed' ? 'Try YouTube again' : 'Post the reel to YouTube…' }}
                        </button>
                        <!-- A story can go up from a draft that is ready or already posted: it is its own thing, once per place. -->
                        <template v-if="['approved', 'posted'].includes(i.status) && i.story_status !== 'making'">
                            <template v-for="p in ['facebook', 'instagram']" :key="p + '_story'">
                                <button v-if="i.posts[p + '_story']?.status !== 'posted'" class="border border-gold text-gold-dark px-3 py-2 text-sm flex items-center gap-1.5 disabled:opacity-40"
                                    :disabled="!state?.connections[p].connected" :title="state?.connections[p].connected ? '' : state?.connections[p].error" @click="publish(i, p + '_story')">
                                    <Send class="w-4 h-4" /> {{ i.posts[p + '_story']?.status === 'failed' ? `Try the ${PLATFORM_NAMES[p]} story again` : i.posts[p + '_story']?.status === 'posting' ? `Finish the ${PLATFORM_NAMES[p]} story` : `${PLATFORM_NAMES[p]} story${i.story_status === 'ready' ? ' · with music' : ''}` }}
                                </button>
                            </template>
                        </template>
                        <template v-if="i.status === 'approved'">
                            <template v-for="p in ['facebook', 'instagram']" :key="p">
                                <button v-if="i.variants[p] && i.posts[p]?.status !== 'posted'" class="bg-gold text-white px-3 py-2 text-sm flex items-center gap-1.5 disabled:opacity-40"
                                    :disabled="!state?.connections[p].connected" :title="state?.connections[p].connected ? '' : state?.connections[p].error" @click="publish(i, p)">
                                    <Send class="w-4 h-4" /> {{ i.posts[p]?.status === 'failed' ? `Try ${PLATFORM_NAMES[p]} again` : i.posts[p]?.status === 'posting' ? `Finish posting to ${PLATFORM_NAMES[p]}` : `Post ${i.video_status === 'ready' ? 'the reel ' : ''}to ${PLATFORM_NAMES[p]}` }}
                                </button>
                            </template>
                            <span v-if="i.scheduled_for" class="text-sm bg-blue-50 border border-blue-200 text-blue-800 px-3 py-2">Posting {{ when(i.scheduled_for) }}</span>
                            <button v-if="i.scheduled_for" class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50" @click="scheduleAction(i, 'now')">Post now</button>
                            <button v-if="i.scheduled_for" class="text-sm text-zinc-600 underline px-2" @click="scheduleAction(i, 'cancel')">Unschedule</button>
                            <button v-else-if="state?.settings.post_mode === 'schedule' && state?.settings.auto_post?.length" class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50" @click="scheduleAction(i, 'next')">Schedule it</button>
                            <button class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50 flex items-center gap-1.5" @click="decide(i, 'posted')"><Check class="w-4 h-4" /> I've posted it myself</button>
                            <button class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50" @click="decide(i, 'reopen')">Back to review</button>
                        </template>
                        <button v-if="i.status === 'rejected'" class="border border-zinc-300 px-3 py-2 text-sm hover:bg-zinc-50" @click="decide(i, 'reopen')">Bring it back</button>
                        <button v-if="['planned', 'review', 'flagged', 'failed', 'approved'].includes(i.status) && !view[i.id]?.rejecting" class="text-sm text-zinc-600 hover:text-red-700 px-2 py-2 ml-auto" @click="view[i.id].rejecting = true">Turn down</button>
                    </div>
                    <div v-if="view[i.id]?.rejecting" class="flex flex-wrap items-center gap-2">
                        <input v-model="view[i.id].reason" type="text" maxlength="300" placeholder="Why? The Director reads this before choosing again (optional)" class="flex-1 min-w-[200px] border border-zinc-300 px-3 py-2 text-sm" @keydown.enter="decide(i, 'reject')" />
                        <button class="bg-black text-white px-3 py-2 text-sm" @click="decide(i, 'reject')">Turn down</button>
                        <button class="text-sm text-zinc-600 px-2 py-2" @click="view[i.id].rejecting = false">Cancel</button>
                    </div>
                </div>
                </div>
            </article>
        </div>

        <QuickPager v-if="pagination && pagination.total" class="bg-white border border-zinc-200 mt-3"
            :page="pagination.page" :last-page="pagination.last_page" :total="pagination.total" :from="pagination.from" :to="pagination.to" :per="per"
            @page="page = $event; loadItems()" @per="per = $event; page = 1; loadItems()" />
    </div>
</template>
