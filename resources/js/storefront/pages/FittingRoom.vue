<script>
import { api } from '../../lib/api.js';
import { toast } from '../../lib/dialog.js';
import { resizeImage } from '../../lib/image-resize.js';
import { authStore } from '../auth-store.js';
import { Upload, Plus, X, Search, Sparkles, Download, Bookmark, BookmarkCheck, RefreshCw, Trash2, Wallet, Check, Film, ImagePlus, Shirt, ChevronDown, PenLine, MapPin } from 'lucide-vue-next';


/**
 * The Fitting Room: your photo in the middle, the pieces you chose beside it,
 * one button that puts them on you. Every fitting is paid from the free AI credit an account is given, then store credit —
 * the button always says what it costs, and "Try again" is a new fitting.
 */
export default {
    name: 'FittingRoom',
    components: { Upload, Plus, X, Search, Sparkles, Download, Bookmark, BookmarkCheck, RefreshCw, Trash2, Wallet, Check, Film, ImagePlus, Shirt, ChevronDown, PenLine, MapPin },
    data() {
        return {
            auth: authStore.state,
            loading: true, offer: null, room: null,
            photoId: null, resultId: null, chosen: [],
            confirm: false, uploading: false, uploadError: '',
            picking: false, q: '', pieces: [], piecePage: 1, pieceLast: 1, piecesLoading: false,
            fitting: false, error: '', needsFunds: false,
            look: 'mine', words: '', lookOpen: false, lookQ: '', make: 'picture', fitTimer: null,
            dragging: false, top: 0, wide: false,     // the room is sized to ONE screen on a computer
            clipId: null, filming: null, move: 'turn', engine: '', startingClip: false, clipError: '', clipTimer: null,
        };
    },
    computed: {
        signedIn() { return this.auth.signedIn; },
        photos() { return this.room?.photos || []; },
        results() { return this.room?.results || []; },
        photo() { return this.photos.find((p) => p.id === this.photoId) || null; },
        result() { return this.results.find((r) => r.id === this.resultId) || null; },
        shown() { return this.result?.url || this.photo?.url || null; },
        looks() { return (this.room || this.offer)?.looks || []; },
        custom() { return (this.room || this.offer)?.custom || null; },
        isCustom() { return !!this.custom && this.look === this.custom.id; },
        lookName() { return this.isCustom ? 'My own description' : (this.looks.find((l) => l.id === this.look)?.name || 'Choose a setting'); },
        /** The settings as the list shows them: by group, narrowed by what was typed. */
        lookGroups() {
            const q = this.lookQ.trim().toLowerCase();
            const order = (this.room || this.offer)?.look_groups || [];
            return order.map((g) => ({ name: g, looks: this.looks.filter((l) => l.group === g && (!q || (l.name + ' ' + g).toLowerCase().includes(q))) })).filter((g) => g.looks.length);
        },
        /** A video straight after the picture: which quality, or none. */
        madeVideo() { return this.canFilm ? this.video.engines.find((e) => e.id === this.make) || null : null; },
        pictureCents() { return (this.room || this.offer)?.price_cents || 0; },
        totalCents() { return this.pictureCents + (this.madeVideo?.price_cents || 0); },
        totalLabel() { return '$' + (this.totalCents / 100).toFixed(2); },
        wordsOk() { return !this.isCustom || this.words.trim().length >= 8; },
        clips() { return this.room?.clips || []; },
        clip() { return this.clips.find((c) => c.id === this.clipId && c.status === 'ready') || null; },
        video() { return this.room?.videos || { enabled: false, engines: [], moves: [] }; },
        canFilm() { return this.video.enabled && this.video.engines.length > 0; },
        chosenEngine() { return this.video.engines.find((e) => e.id === this.engine) || null; },
        makingClips() { return this.clips.filter((c) => c.status === 'making'); },
        price() { return (this.room || this.offer)?.price_label || ''; },
        creditOn() { return !!this.room?.credit?.enabled; },
        balance() { return this.room?.credit?.balance || 0; },
        enough() { return this.balance >= this.pictureCents; },
        enoughForAll() { return this.balance >= this.totalCents; },
        maxPieces() { return (this.room || this.offer)?.max_pieces || 3; },
        /** Free AI credit the account was given: spendable here whether or not store credit is open. */
        free() { return this.room?.credit?.free || 0; },
        freeWelcome() { return (this.room || this.offer)?.free_welcome || ''; },
        canFit() { return this.photo && this.chosen.length && !this.fitting && this.enoughForAll && this.wordsOk; },
        topUpLink() { return '/account?tab=credit'; },
        /** Photo → pieces → setting → fit: where the person is. */
        steps() {
            const done = [!!this.photo, this.chosen.length > 0, !!this.photo && this.chosen.length > 0, !!this.result];
            const now = done.indexOf(false);
            return ['Photo', 'Pieces', 'Setting', 'Fit'].map((label, n) => ({ key: label, label, done: done[n], now: n === now }));
        },
        /** On a computer the room is exactly what is left of the screen under the header — nothing to scroll. */
        tall() { return this.wide && this.top ? { height: `max(29rem, calc(100dvh - ${this.top}px - 0.75rem))` } : null; },
    },
    watch: {
        signedIn(v) { if (v) this.load(); },
    },
    beforeUnmount() { if (this.clipTimer) clearInterval(this.clipTimer); clearTimeout(this.fitTimer); window.removeEventListener('resize', this.measure); },
    async mounted() {
        try { this.offer = await api.get('/api/store/fitting-room'); } catch { this.offer = null; }
        await authStore.refresh?.();
        await this.load();
        window.addEventListener('resize', this.measure);
        this.$nextTick(this.measure);
    },
    methods: {
        /** Where the room starts on the page, so it can be given the rest of the screen. */
        measure() {
            this.wide = window.matchMedia?.('(min-width: 1024px)').matches ?? false;
            const el = this.$refs.stage;
            if (el) this.top = Math.round(el.getBoundingClientRect().top + window.scrollY);
        },
        pickLook(id) { this.look = id; this.lookOpen = false; this.lookQ = ''; if (id === this.custom?.id) this.$nextTick(() => this.$refs.words?.focus()); },
        /** The picture is there. If a video was asked for with it, that starts now — the picture is kept either way. */
        async madeIt(result) {
            this.resultId = result.id; this.clipId = null;
            const v = this.madeVideo;
            if (!v) return;
            try {
                this.apply(await api.post('/api/account/fitting-room/videos', { fitting_id: result.id, engine: v.id, move: this.move }));
                this.resultId = result.id;
                toast('Your picture is ready. The video is being made — about two minutes.');
            } catch (e) {
                this.error = 'Your picture is ready, but the video did not start — nothing was charged for it. ' + (e.message || '');
                this.needsFunds = e.payload?.needs === 'funds';
            }
        },
        /** A photo dropped on the mirror is the same as one chosen. */
        dropPhoto(e) {
            this.dragging = false;
            const files = [...(e.dataTransfer?.files || [])].filter((f) => /^image\/(jpeg|png|webp)$/.test(f.type));
            if (files.length) this.addPhoto({ target: { files, value: '' } });
        },
        async load() {
            if (!this.signedIn) { this.loading = false; return; }
            try { this.apply(await api.get('/api/account/fitting-room')); } catch { /* the page says so below */ }
            this.loading = false;
            this.$nextTick(this.measure);
        },
        apply(d) {
            this.room = d;
            if (!this.photos.some((p) => p.id === this.photoId)) this.photoId = this.photos[0]?.id || null;
            if (!this.results.some((r) => r.id === this.resultId)) this.resultId = null;
            if (!this.chosenEngine) this.engine = this.video.engines[0]?.id || '';
            if (this.make !== 'picture' && !this.madeVideo) this.make = 'picture';
            this.watchClips();
            // A picture still being made when the page was left: carry on asking after it.
            if (d.pending?.length && !this.fitTimer) { this.fitting = true; this.awaitFit(d.pending[0]); }
        },
        /**
         * A picture from a queued engine can take a minute: the first request waits a while, then this
         * asks every 4 seconds — never in a hidden tab — until it is there or has failed (and refunded).
         */
        awaitFit(id) {
            clearTimeout(this.fitTimer);
            const ask = async () => {
                if (document.hidden) { this.fitTimer = setTimeout(ask, 4000); return; }
                try {
                    const d = await api.get('/api/account/fitting-room/results/' + id);
                    if (d.result.status === 'making') { this.fitTimer = setTimeout(ask, 4000); return; }
                    this.fitTimer = null; this.fitting = false;
                    this.apply(d);
                    if (d.result.status === 'ready') await this.madeIt(d.result);
                    else this.error = 'The picture could not be made this time, so nothing was charged. Please try again.';
                } catch { this.fitTimer = setTimeout(ask, 8000); }
            };
            this.fitTimer = setTimeout(ask, 4000);
        },
        /** While a video is being made, ask after it every 8 seconds — never in a hidden tab. */
        watchClips() {
            if (this.clipTimer || !this.makingClips.length) return;
            this.clipTimer = setInterval(async () => {
                if (document.hidden) return;
                for (const c of this.makingClips) {
                    try {
                        const d = await api.get('/api/account/fitting-room/videos/' + c.id);
                        if (d.clip.status === 'making') continue;
                        if (d.clip.status === 'ready') { toast('Your video is ready'); this.clipId = d.clip.id; this.resultId = null; }
                        else toast('That video could not be made — nothing was charged.');
                        await this.load();
                    } catch { /* try again next time */ }
                }
                if (!this.makingClips.length) { clearInterval(this.clipTimer); this.clipTimer = null; }
            }, 8000);
        },
        openFilm(r) { this.filming = r; this.clipError = ''; },
        async startClip() {
            if (!this.filming || !this.chosenEngine || this.startingClip) return;
            this.startingClip = true; this.clipError = '';
            try {
                this.apply(await api.post('/api/account/fitting-room/videos', { fitting_id: this.filming.id, engine: this.engine, move: this.move }));
                this.filming = null;
                toast('Your video is being made — about two minutes. You can keep using the page.');
            } catch (e) { this.clipError = e.message || 'That did not start. Nothing was charged.'; this.needsFunds = e.payload?.needs === 'funds'; }
            finally { this.startingClip = false; }
        },
        showClip(c) { if (c.status === 'ready') { this.clipId = c.id; this.resultId = null; } },
        async removeClip(c) {
            try { this.apply(await api.del('/api/account/fitting-room/videos/' + c.id)); if (this.clipId === c.id) this.clipId = null; } catch (e) { toast(e.message); }
        },
        choosePhoto(p) { this.photoId = p.id; this.resultId = null; this.clipId = null; this.error = ''; },
        async addPhoto(e) {
            const file = e.target.files?.[0];
            e.target.value = '';
            if (!file) return;
            this.uploadError = '';
            if (!this.confirm) { this.uploadError = 'Tick the box first: the photo must be of you, and you must be 18 or over.'; return; }
            this.uploading = true;
            try {
                const small = await resizeImage(file, { max: 1280, quality: 0.86 }).catch(() => file);
                const form = new FormData();
                form.append('photo', small);
                form.append('confirm', '1');
                const d = await api.post('/api/account/fitting-room/photos', form);
                this.apply(d);
                this.photoId = d.photo.id; this.resultId = null;
            } catch (err) { this.uploadError = err.message || 'That photo could not be added.'; }
            finally { this.uploading = false; }
        },
        async removePhoto(p) {
            try { this.apply(await api.del('/api/account/fitting-room/photos/' + p.id)); } catch (e) { toast(e.message); }
        },
        openPicker() { this.picking = true; if (!this.pieces.length) this.search(); },
        async search(more = false) {
            this.piecesLoading = true;
            try {
                const page = more ? this.piecePage + 1 : 1;
                const d = await api.get(`/api/account/fitting-room/pieces?q=${encodeURIComponent(this.q)}&page=${page}`);
                this.pieces = more ? [...this.pieces, ...d.pieces] : d.pieces;
                this.piecePage = d.page; this.pieceLast = d.last_page;
            } catch (e) { toast(e.message); }
            finally { this.piecesLoading = false; }
        },
        isChosen(p) { return this.chosen.some((c) => c.id === p.id); },
        toggle(p) {
            if (this.isChosen(p)) { this.chosen = this.chosen.filter((c) => c.id !== p.id); return; }
            if (this.chosen.length >= this.maxPieces) { toast(`Up to ${this.maxPieces} pieces at a time.`); return; }
            this.chosen = [...this.chosen, p];
        },
        async fit() {
            if (!this.canFit) return;
            this.fitting = true; this.error = ''; this.needsFunds = false;
            try {
                const d = await api.post('/api/account/fitting-room/fit', { photo_id: this.photoId, product_ids: this.chosen.map((c) => c.id), look: this.look, words: this.isCustom ? this.words.trim() : undefined });
                this.apply(d);
                // Not there yet (a queued engine): the button stays busy and the page keeps asking.
                if (d.result.status === 'making') { this.awaitFit(d.result.id); return; }
                await this.madeIt(d.result);
                this.fitting = false;
            } catch (e) {
                this.error = e.message || 'That did not work. Nothing was charged.';
                this.needsFunds = e.payload?.needs === 'funds';
                this.fitting = false;
                this.load();
            }
        },
        /** The same photo and pieces again — a new fitting, charged again. */
        retry(r) {
            if (this.photos.some((p) => p.id === r.photo_id)) this.photoId = r.photo_id;
            this.chosen = r.pieces.slice(0, this.maxPieces);
            this.look = r.look || 'mine';
            if (r.words) this.words = r.words;
            this.resultId = null;
            this.$nextTick(() => this.fit());
        },
        async keep(r) {
            try {
                const d = await api.put('/api/account/fitting-room/results/' + r.id, { saved: !r.saved });
                Object.assign(r, d.result);
                toast(r.saved ? 'Saved to your fittings' : 'No longer saved');
            } catch (e) { toast(e.message); }
        },
        async removeResult(r) {
            try { this.apply(await api.del('/api/account/fitting-room/results/' + r.id)); } catch (e) { toast(e.message); }
        },
        pieceLink(p) { return '/shop/' + p.handle; },
    },
};
</script>

<template>
    <div class="max-w-[1600px] mx-auto px-[5%] pt-2 pb-6">
        <!-- One line: what this is, where you are in it, and what you have to spend. -->
        <header class="flex flex-wrap items-center gap-x-6 gap-y-2 mb-3">
            <div class="min-w-0">
                <h1 class="font-display text-2xl md:text-3xl tracking-widest uppercase text-black leading-none">Fitting Room</h1>
                <p class="mt-1.5 text-xs text-black/60">
                    See it on you before you buy<span v-if="price"> · {{ price }} a fitting</span>
                    <strong v-if="freeWelcome && !signedIn" class="text-gold-dark font-medium"> · your first {{ freeWelcome }} is on us</strong>
                </p>
            </div>
            <ol v-if="signedIn && room" class="hidden md:flex items-center gap-1.5 text-[11px] tracking-[0.18em] uppercase" aria-label="Steps">
                <li v-for="(s, n) in steps" :key="s.key" class="flex items-center gap-1.5">
                    <span :class="['w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-semibold transition-colors', s.done ? 'bg-gold text-white' : s.now ? 'border-2 border-gold text-gold-dark' : 'border border-black/20 text-black/40']">
                        <Check v-if="s.done" class="w-3.5 h-3.5" /><template v-else>{{ n + 1 }}</template>
                    </span>
                    <span :class="s.done || s.now ? 'text-black' : 'text-black/40'">{{ s.label }}</span>
                    <span v-if="n < steps.length - 1" :class="['w-6 h-px mx-1', s.done ? 'bg-gold' : 'bg-black/15']"></span>
                </li>
            </ol>
            <div v-if="signedIn && room" class="ml-auto flex items-center gap-2 text-xs">
                <span class="inline-flex items-center gap-2 bg-gold/10 border border-gold/40 px-3 min-h-9 text-gold-dark">
                    <Sparkles class="w-4 h-4" /><strong class="tabular-nums">{{ room.credit.balance_label }}</strong> to spend
                </span>
                <router-link v-if="creditOn" :to="topUpLink" :class="['inline-flex items-center px-3 min-h-9 tracking-widest uppercase border', (!enough || needsFunds) ? 'bg-black text-white border-black' : 'border-black/30 hover:border-black']">Top up</router-link>
            </div>
        </header>

        <div v-if="loading" class="h-[60dvh] bg-cream-dark animate-pulse"></div>

        <div v-else-if="offer && !offer.enabled" class="border border-black/10 bg-white p-10 text-center">
            <p class="font-display text-xl tracking-widest uppercase">Opening soon</p>
            <p class="mt-2 text-sm text-black/60">The Fitting Room is closed for the moment. Please come back shortly.</p>
        </div>

        <!-- Not signed in: what it is in three pictures, then the door. -->
        <div v-else-if="!signedIn" class="border border-black/10 bg-white grid md:grid-cols-2">
            <div class="p-8 md:p-12 flex flex-col justify-center">
                <Sparkles class="w-8 h-8 text-gold" />
                <p class="mt-4 font-display text-3xl tracking-widest uppercase leading-tight">Try it on before you buy</p>
                <p class="mt-3 text-sm text-black/60 max-w-md">
                    Your photo, our pieces — single pieces and series alike. Sign in to keep your photos and fittings private to you.
                    <span v-if="price">A fitting is {{ price }}.</span>
                </p>
                <p v-if="freeWelcome" class="mt-4 inline-flex items-center gap-2 self-start bg-gold/10 border border-gold/40 px-3 py-2 text-sm text-gold-dark"><Sparkles class="w-4 h-4" /> New here? Your account comes with {{ freeWelcome }} of free AI credit.</p>
                <div class="mt-6 flex flex-wrap gap-3">
                    <router-link :to="{ path: '/account/login', query: { next: '/fitting-room' } }" class="bg-gold text-white px-8 py-3 text-sm tracking-widest uppercase">Sign in</router-link>
                    <router-link :to="{ path: '/account/signup', query: { next: '/fitting-room' } }" class="border border-black px-8 py-3 text-sm tracking-widest uppercase hover:bg-black hover:text-white transition-colors">Create an account</router-link>
                </div>
            </div>
            <ol class="bg-cream-dark/60 p-8 md:p-12 grid gap-4 content-center">
                <li v-for="(s, n) in [['ImagePlus', 'Add a photo of yourself', 'Standing, facing the camera, in good light.'], ['Shirt', 'Choose up to ' + maxPieces + ' pieces', 'Anything in the shop — a top and a skirt, a whole suit.'], ['Sparkles', 'See them on you', 'In your own photo, or one of fifty settings — a studio, Paris, a beach at sunset.']]" :key="n" class="flex items-center gap-4 bg-white border border-black/10 p-4">
                    <span class="w-12 h-12 rounded-full bg-gold/10 text-gold-dark flex items-center justify-center shrink-0"><component :is="s[0]" class="w-5 h-5" /></span>
                    <span><span class="block text-[10px] tracking-[0.25em] uppercase text-gold-dark font-semibold">Step {{ n + 1 }}</span><span class="block font-medium">{{ s[1] }}</span><span class="block text-xs text-black/55">{{ s[2] }}</span></span>
                </li>
            </ol>
        </div>

        <!-- The room. A computer: ONE screen — photo and pieces on the left, the mirror in the middle, the setting
             and the button on the right, what you have made along the bottom. A phone: the same, one under the other. -->
        <div v-else ref="stage" class="lg:grid lg:grid-cols-[19rem_minmax(0,1fr)_19rem] lg:grid-rows-[minmax(0,1fr)_auto] lg:gap-3" :style="tall">
            <!-- The mirror -->
            <div class="min-w-0 lg:col-start-2 lg:row-start-1 lg:min-h-0">
                <div
                    :class="['relative border flex items-center justify-center h-[58dvh] min-h-[20rem] lg:h-full lg:min-h-0 overflow-hidden transition-colors', dragging ? 'border-gold bg-gold/10' : 'border-black/10 bg-cream-dark']"
                    @dragover.prevent="dragging = true" @dragleave.prevent="dragging = false" @drop.prevent="dropPhoto"
                >
                    <video v-if="clip" :key="clip.id" :src="clip.url" controls playsinline loop class="max-w-full max-h-full"></video>
                    <img v-else-if="shown" :src="shown" alt="" class="max-w-full max-h-full object-contain" />
                    <label v-else :class="['mirror-empty group absolute inset-3 border-2 border-dashed border-gold/50 flex flex-col items-center justify-center text-center px-6 cursor-pointer hover:border-gold hover:bg-white/50 transition-colors', uploading && 'opacity-60 pointer-events-none']">
                        <span class="glow-gold w-20 h-20 rounded-full bg-white text-gold-dark flex items-center justify-center"><ImagePlus class="w-8 h-8" /></span>
                        <span class="mt-5 font-display text-2xl tracking-widest uppercase">{{ uploading ? 'Checking your photo…' : 'Start with your photo' }}</span>
                        <span class="mt-2 text-sm text-black/60">Drop it here, or tap to choose one.</span>
                        <span class="mt-4 flex flex-wrap justify-center gap-2 text-[11px] tracking-widest uppercase text-black/60">
                            <span class="border border-black/15 bg-white px-2.5 py-1">Standing</span><span class="border border-black/15 bg-white px-2.5 py-1">Facing the camera</span><span class="border border-black/15 bg-white px-2.5 py-1">Good light</span>
                        </span>
                        <span v-if="!confirm" class="mt-4 text-xs text-gold-dark">Tick the box at “Your photo” first.</span>
                        <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="addPhoto" :disabled="uploading" />
                    </label>

                    <!-- Ready to go: say so, on the picture. -->
                    <div v-if="photo && !result && !clip && !fitting" class="absolute top-3 inset-x-3 flex justify-center pointer-events-none">
                        <span class="bg-white/95 border border-black/10 px-3 py-1.5 text-xs text-black/70">{{ chosen.length ? `Ready — ${chosen.length} ${chosen.length === 1 ? 'piece' : 'pieces'} chosen. Press “Fit it on me”.` : 'Now choose the pieces to try on.' }}</span>
                    </div>

                    <div v-if="fitting" class="absolute inset-0 bg-white/85 flex flex-col items-center justify-center text-center px-6" aria-live="polite">
                        <span class="glow-gold w-16 h-16 rounded-full bg-gold/10 flex items-center justify-center"><Sparkles class="w-8 h-8 text-gold animate-pulse" /></span>
                        <p class="mt-4 font-display text-xl tracking-widest uppercase">Fitting…</p>
                        <p class="mt-1 text-xs text-black/60">This takes up to a minute. Please keep the page open.</p>
                    </div>

                    <span v-if="(result || clip) && !fitting" class="absolute top-3 left-3 bg-black text-white text-[11px] tracking-widest uppercase px-2 py-1">Fitted with AI</span>

                    <!-- What can be done with a result -->
                    <div v-if="clip" class="absolute top-3 right-3 flex gap-2">
                        <a :href="'/api/account/fitting-room/videos/' + clip.id + '/download'" class="inline-flex items-center gap-2 bg-white border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors"><Download class="w-4 h-4" /> Download</a>
                        <button @click="removeClip(clip)" class="inline-flex items-center gap-2 bg-white border border-black/30 px-3 min-h-11 text-xs tracking-widest uppercase text-black/60 hover:text-red-600"><Trash2 class="w-4 h-4" /> Delete</button>
                    </div>

                    <div v-if="result && !clip && !fitting" class="absolute bottom-0 inset-x-0 bg-white/95 border-t border-black/10 flex flex-wrap items-center justify-center gap-2 p-2.5">
                        <button @click="keep(result)" class="inline-flex items-center gap-2 border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors">
                            <component :is="result.saved ? 'BookmarkCheck' : 'Bookmark'" class="w-4 h-4" /> {{ result.saved ? 'Saved' : 'Save' }}
                        </button>
                        <a :href="'/api/account/fitting-room/results/' + result.id + '/download'" class="inline-flex items-center gap-2 border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors">
                            <Download class="w-4 h-4" /> Download
                        </a>
                        <button v-if="canFilm" @click="openFilm(result)" class="inline-flex items-center gap-2 bg-gold text-white px-4 min-h-11 text-xs tracking-widest uppercase">
                            <Film class="w-4 h-4" /> Make a video
                        </button>
                        <button @click="retry(result)" :disabled="!enoughForAll" class="inline-flex items-center gap-2 border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors disabled:opacity-40">
                            <RefreshCw class="w-4 h-4" /> Try again · {{ totalLabel }}
                        </button>
                        <button @click="removeResult(result)" class="inline-flex items-center gap-2 px-3 min-h-11 text-xs tracking-widest uppercase text-black/60 hover:text-red-600">
                            <Trash2 class="w-4 h-4" /> Delete
                        </button>
                    </div>
                </div>
            </div>

            <!-- Left: who, and what -->
            <aside class="mt-4 lg:mt-0 min-w-0 lg:col-start-1 lg:row-start-1 lg:min-h-0 border border-black/10 bg-white lg:overflow-y-auto">
                <section class="p-4">
                    <h2 class="flex items-center gap-2 font-display tracking-widest uppercase"><span :class="['w-6 h-6 rounded-full text-[11px] font-sans font-semibold flex items-center justify-center', photo ? 'bg-gold text-white' : 'border-2 border-gold text-gold-dark']">1</span>Your photo</h2>
                    <div class="mt-3 flex flex-wrap gap-2.5">
                        <div v-for="p in photos" :key="p.id" class="relative">
                            <button @click="choosePhoto(p)" :class="['block w-[4.25rem] h-[5.6rem] border-2 overflow-hidden', photoId === p.id && !result ? 'border-gold' : 'border-transparent hover:border-black/30']" :aria-pressed="photoId === p.id">
                                <img :src="p.url" alt="Your photo" class="w-full h-full object-cover object-top" loading="lazy" />
                            </button>
                            <button @click="removePhoto(p)" aria-label="Remove this photo" class="absolute -top-2 -right-2 w-7 h-7 rounded-full bg-white border border-black/20 flex items-center justify-center hover:bg-black hover:text-white">
                                <X class="w-3.5 h-3.5" />
                            </button>
                        </div>
                        <label v-if="photos.length < (room?.max_photos || 12)" :class="['w-[4.25rem] h-[5.6rem] border border-dashed border-black/30 flex flex-col items-center justify-center text-[10px] tracking-widest uppercase text-black/60 cursor-pointer hover:border-gold hover:text-gold', uploading && 'opacity-50 pointer-events-none']">
                            <Plus class="w-5 h-5 mb-1" /> {{ uploading ? 'Checking…' : 'Add' }}
                            <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="addPhoto" :disabled="uploading" />
                        </label>
                    </div>
                    <label :class="['mt-3 flex items-start gap-2 text-[11px] leading-snug cursor-pointer p-2 border', confirm ? 'border-transparent text-black/60' : 'border-gold/50 bg-gold/5 text-black/75']">
                        <input type="checkbox" v-model="confirm" class="accent-gold w-4 h-4 mt-0.5 shrink-0" />
                        <span>The photos I add are of me, and I am 18 or over. I understand a photo is sent to Google's AI service to check it, and to Google's or fal.ai's AI service to make the picture, and that only I can see my photos and fittings here.</span>
                    </label>
                    <p v-if="uploadError" class="mt-2 text-sm text-red-600" role="alert">{{ uploadError }}</p>
                </section>

                <section class="p-4 border-t border-black/10">
                    <h2 class="flex items-center gap-2 font-display tracking-widest uppercase"><span :class="['w-6 h-6 rounded-full text-[11px] font-sans font-semibold flex items-center justify-center', chosen.length ? 'bg-gold text-white' : photo ? 'border-2 border-gold text-gold-dark' : 'border border-black/20 text-black/40']">2</span>Pieces to try on</h2>
                    <p class="text-xs text-black/50 mt-1">Up to {{ maxPieces }} — a top and a skirt, say.</p>
                    <ul class="mt-3 space-y-2">
                        <li v-for="p in chosen" :key="p.id" class="flex items-center gap-3 border border-black/10 p-1.5">
                            <img :src="p.thumbnail" alt="" class="w-10 h-[3.3rem] object-cover object-top shrink-0" />
                            <div class="min-w-0 flex-1">
                                <router-link :to="pieceLink(p)" target="_blank" class="block text-sm truncate hover:text-gold">{{ p.title }}</router-link>
                                <span v-if="p.series" class="text-[10px] tracking-widest uppercase text-gold">Series</span>
                            </div>
                            <button @click="toggle(p)" aria-label="Take this piece off the list" class="w-11 h-11 flex items-center justify-center text-black/50 hover:text-black shrink-0"><X class="w-4 h-4" /></button>
                        </li>
                    </ul>
                    <button v-if="chosen.length < maxPieces" @click="openPicker" :class="['mt-2 w-full min-h-12 text-xs tracking-widest uppercase inline-flex items-center justify-center gap-2 transition-colors', chosen.length ? 'border border-dashed border-black/30 hover:border-gold hover:text-gold' : 'bg-black text-white hover:bg-gold']">
                        <Shirt class="w-4 h-4" /> {{ chosen.length ? 'Add another piece' : 'Choose pieces' }}
                    </button>
                </section>
            </aside>

            <!-- Right: where, and the button -->
            <aside class="mt-4 lg:mt-0 min-w-0 lg:col-start-3 lg:row-start-1 lg:min-h-0 border border-black/10 bg-white flex flex-col">
                <div class="p-4 lg:flex-1 lg:min-h-0 lg:overflow-y-auto">
                    <h2 class="flex items-center gap-2 font-display tracking-widest uppercase"><span :class="['w-6 h-6 rounded-full text-[11px] font-sans font-semibold flex items-center justify-center', photo && chosen.length ? 'bg-gold text-white' : 'border border-black/20 text-black/40']">3</span>The setting</h2>
                    <!-- Fifty places, one list: opens in place so it works the same on a phone. -->
                    <button @click="lookOpen = !lookOpen" :aria-expanded="lookOpen" aria-haspopup="listbox" :class="['mt-3 w-full min-h-12 border px-3 flex items-center gap-2.5 text-left text-sm transition-colors', lookOpen ? 'border-gold' : 'border-black/25 hover:border-black']">
                        <component :is="isCustom ? 'PenLine' : 'MapPin'" class="w-4 h-4 text-gold-dark shrink-0" />
                        <span class="flex-1 min-w-0 truncate">{{ lookName }}</span>
                        <ChevronDown :class="['w-4 h-4 shrink-0 transition-transform', lookOpen && 'rotate-180']" />
                    </button>
                    <div v-if="lookOpen" class="border border-t-0 border-gold bg-white">
                        <div class="relative border-b border-black/10">
                            <Search class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-black/40" />
                            <input v-model="lookQ" type="search" placeholder="Search 50 settings" aria-label="Search settings" class="w-full pl-9 pr-3 h-11 text-sm outline-none" />
                        </div>
                        <ul role="listbox" aria-label="The setting" class="max-h-64 overflow-y-auto overscroll-contain">
                            <li v-if="custom && !lookQ">
                                <button role="option" :aria-selected="isCustom" @click="pickLook(custom.id)" :class="['w-full min-h-11 px-3 flex items-center gap-2.5 text-left text-sm border-b border-black/10', isCustom ? 'bg-gold/10 text-gold-dark' : 'hover:bg-cream-dark']">
                                    <PenLine class="w-4 h-4 shrink-0" /><span class="flex-1">Describe your own setting</span><Check v-if="isCustom" class="w-4 h-4" />
                                </button>
                            </li>
                            <template v-for="g in lookGroups" :key="g.name">
                                <li class="px-3 pt-2.5 pb-1 text-[10px] tracking-[0.22em] uppercase text-black/45 bg-cream-dark/50" role="presentation">{{ g.name }}</li>
                                <li v-for="l in g.looks" :key="l.id">
                                    <button role="option" :aria-selected="look === l.id" @click="pickLook(l.id)" :class="['w-full min-h-11 px-3 flex items-center gap-2 text-left text-sm', look === l.id ? 'bg-gold/10 text-gold-dark' : 'hover:bg-cream-dark']">
                                        <span class="flex-1">{{ l.name }}</span><Check v-if="look === l.id" class="w-4 h-4 shrink-0" />
                                    </button>
                                </li>
                            </template>
                            <li v-if="!lookGroups.length" class="px-3 py-4 text-sm text-black/55">Nothing by that name. Try “beach”, “studio” or “Paris” — or describe your own.</li>
                        </ul>
                    </div>
                    <template v-if="isCustom">
                        <textarea ref="words" v-model="words" :maxlength="custom.max" rows="3" placeholder="A balcony over the sea at sunset, white curtains moving in the wind" aria-label="Describe your setting" class="mt-2 w-full border border-black/25 focus:border-gold outline-none p-3 text-sm resize-none"></textarea>
                        <p class="mt-1 flex justify-between gap-3 text-[11px] text-black/50"><span>Say where you'd like to be. We add the photographer's touch — the light, the camera, the lens. Only the place changes, never you.</span><span class="tabular-nums shrink-0">{{ words.length }}/{{ custom.max }}</span></p>
                    </template>
                    <p v-else class="mt-1.5 text-[11px] text-black/50">{{ look === 'mine' ? 'Your photo stays as it is — only the clothes change. The truest to you.' : 'Still you — in a new place.' }}</p>

                    <template v-if="canFilm">
                        <h2 class="mt-4 flex items-center gap-2 font-display tracking-widest uppercase"><span :class="['w-6 h-6 rounded-full text-[11px] font-sans font-semibold flex items-center justify-center', photo && chosen.length ? 'bg-gold text-white' : 'border border-black/20 text-black/40']">4</span>What to make</h2>
                        <div class="relative mt-3">
                            <select v-model="make" aria-label="What to make" class="w-full appearance-none min-h-12 border border-black/25 hover:border-black focus:border-gold outline-none bg-white pl-3 pr-9 text-sm">
                                <option value="picture">A picture · {{ price }}</option>
                                <option v-for="e in video.engines" :key="e.id" :value="e.id">A picture + {{ video.seconds }}s video, {{ e.name }} · ${{ ((pictureCents + e.price_cents) / 100).toFixed(2) }}</option>
                            </select>
                            <ChevronDown class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                        </div>
                        <template v-if="madeVideo">
                            <div class="relative mt-2">
                                <select v-model="move" aria-label="How you move in the video" class="w-full appearance-none min-h-12 border border-black/25 hover:border-black focus:border-gold outline-none bg-white pl-3 pr-9 text-sm">
                                    <option v-for="m in video.moves" :key="m.id" :value="m.id">You move: {{ m.name }}</option>
                                </select>
                                <ChevronDown class="w-4 h-4 absolute right-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                            </div>
                            <p class="mt-1.5 text-[11px] text-black/50">The picture comes first; the video is made from it in about two minutes ({{ madeVideo.price_label }}, charged only if it is made). You can also make a video of any fitting later.</p>
                        </template>
                    </template>

                    <!-- The money -->
                    <div class="mt-4 pt-3 border-t border-black/10 text-sm space-y-2">
                        <div v-if="free > 0" class="flex items-center justify-between gap-3 bg-gold/10 border border-gold/30 px-3 py-2">
                            <span class="inline-flex items-center gap-2 text-gold-dark"><Sparkles class="w-4 h-4" /> Free AI credit</span>
                            <strong class="tabular-nums">{{ room.credit.free_label }}</strong>
                        </div>
                        <p v-else-if="room.credit.verify_for" class="text-xs bg-gold/10 border border-gold/30 px-3 py-2">
                            <strong>{{ room.credit.verify_for }} of free AI credit</strong> is waiting for you — confirm your email with the link we sent, then open this page again.
                        </p>
                        <template v-if="creditOn">
                            <div class="flex items-center justify-between gap-3">
                                <span class="inline-flex items-center gap-2 text-black/70"><Wallet class="w-4 h-4" /> Store credit</span>
                                <strong class="tabular-nums">{{ room.credit.paid_label }}</strong>
                            </div>
                            <p v-if="!enoughForAll" class="text-xs text-red-600">{{ enough ? `That is less than the picture and the video together (${totalLabel}).` : `That is less than one fitting (${price}).` }} <router-link :to="topUpLink" class="underline">Top up</router-link></p>
                        </template>
                        <p v-else-if="!enough && !room.credit.verify_for" class="text-xs text-black/60">{{ free > 0 ? `That is less than one fitting (${price}).` : 'Your free AI credit is used up.' }} Topping up isn't open yet — please check back soon.</p>
                        <details class="text-[11px] text-black/55">
                            <summary class="cursor-pointer py-1 hover:text-black">How paying works</summary>
                            <p v-if="free > 0" class="mt-1">Your free credit is used first. Free AI credit is ours to give: it pays for fittings and videos here only, and can't be used at checkout, sent to anyone or withdrawn.</p>
                            <p class="mt-1">You pay only for a picture that is made — if a fitting fails, nothing is charged. The picture is made by AI: it shows the look, not the exact fit. Check the size guide before you buy.</p>
                        </details>
                    </div>
                </div>

                <!-- The button never leaves the screen. -->
                <div class="p-4 border-t border-black/10 bg-cream-dark/40">
                    <button @click="fit" :disabled="!canFit" :class="['w-full bg-gold text-white px-6 py-4 text-sm tracking-widest uppercase inline-flex items-center justify-center gap-2 disabled:opacity-40 disabled:cursor-not-allowed', canFit && 'glow-gold']">
                        <Sparkles class="w-4 h-4" /> {{ fitting ? 'Fitting…' : `Fit it on me · ${totalLabel}` }}
                    </button>
                    <p v-if="error" class="mt-2 text-sm text-red-600" role="alert">{{ error }}</p>
                    <p v-else class="mt-2 text-xs text-black/55 text-center">{{ !photo ? 'Add a photo of yourself first.' : !chosen.length ? 'Choose at least one piece.' : !wordsOk ? 'Describe your setting in a few words.' : !enoughForAll ? (enough ? 'Not enough to spend for the picture and the video.' : 'Not enough to spend for a fitting.') : 'Nothing is charged if the picture can\'t be made.' }}</p>
                </div>
            </aside>

            <!-- Bottom: what was made, as one strip -->
            <div class="mt-4 lg:mt-0 min-w-0 lg:col-span-3 lg:row-start-2 border border-black/10 bg-white px-3 py-2.5 flex items-center gap-3">
                <p class="shrink-0 w-24 text-[10px] tracking-[0.2em] uppercase text-black/50 leading-snug">Your fittings<span v-if="results.some((r) => !r.saved)" class="block normal-case tracking-normal text-black/40 mt-0.5">Unsaved ones clear after two weeks</span></p>
                <p v-if="!results.length && !clips.length" class="text-sm text-black/50">Every fitting you make lines up here — save the ones you love, and turn any of them into a short video.</p>
                <div v-else class="scroll-strip flex-1 min-w-0 gap-2 scroll-px-1">
                    <button v-for="r in results" :key="r.id" @click="resultId = r.id; clipId = null" :class="['relative w-14 h-[4.6rem] border-2 overflow-hidden', resultId === r.id && !clip ? 'border-gold' : 'border-transparent hover:border-black/30']">
                        <img :src="r.url" alt="A fitting" class="w-full h-full object-cover object-top" loading="lazy" />
                        <BookmarkCheck v-if="r.saved" class="absolute top-0.5 right-0.5 w-4 h-4 text-white drop-shadow" />
                    </button>
                    <button v-for="c in clips" :key="c.id" @click="showClip(c)" :disabled="c.status !== 'ready'" :class="['w-20 h-[4.6rem] border-2 flex flex-col items-center justify-center gap-0.5 text-center px-1 bg-cream-dark', clipId === c.id ? 'border-gold' : 'border-transparent hover:border-black/30']">
                        <Film :class="['w-4 h-4', c.status === 'making' ? 'text-gold animate-pulse' : 'text-black/60']" />
                        <span class="text-[10px] tracking-widest uppercase leading-tight">{{ c.status === 'making' ? 'Being made…' : c.move }}</span>
                        <span class="text-[9px] text-black/50">{{ c.seconds }}s video</span>
                    </button>
                </div>
                <p v-if="makingClips.length" class="hidden sm:block shrink-0 text-[11px] text-black/50 max-w-[11rem]">A video takes about two minutes. It appears here by itself.</p>
            </div>
        </div>

        <!-- Making a video of a fitting -->
        <div v-if="filming" class="fixed inset-0 z-[70] bg-black/50 flex items-end sm:items-center justify-center" @click.self="filming = null">
            <div class="bg-white w-full sm:max-w-md max-h-[88dvh] overflow-y-auto p-5" role="dialog" aria-modal="true" aria-label="Make a video">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h3 class="font-display tracking-widest uppercase">Make a video</h3>
                        <p class="text-xs text-black/55 mt-1">{{ video.seconds }} seconds of you in this outfit, moving. No sound of anyone speaking.</p>
                    </div>
                    <button @click="filming = null" aria-label="Close" class="w-11 h-11 -mt-2 -mr-2 flex items-center justify-center"><X class="w-5 h-5" /></button>
                </div>

                <h4 class="mt-4 text-xs tracking-widest uppercase text-black/50">How you move</h4>
                <div class="mt-2 grid grid-cols-3 gap-2">
                    <button v-for="m in video.moves" :key="m.id" @click="move = m.id" :aria-pressed="move === m.id" :class="['min-h-11 border text-xs px-2', move === m.id ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/20 hover:border-black']">{{ m.name }}</button>
                </div>

                <h4 class="mt-4 text-xs tracking-widest uppercase text-black/50">Quality</h4>
                <div class="mt-2 space-y-2">
                    <button v-for="e in video.engines" :key="e.id" @click="engine = e.id" :aria-pressed="engine === e.id" :class="['w-full min-h-11 border px-3 flex items-center justify-between gap-3 text-sm', engine === e.id ? 'border-gold bg-gold/10' : 'border-black/20 hover:border-black']">
                        <span class="text-left">{{ e.name }}</span><strong class="tabular-nums">{{ e.price_label }}</strong>
                    </button>
                </div>
                <p class="mt-2 text-[11px] text-black/50">Each quality draws movement a little differently, and the dearer ones are usually the most lifelike. Try the first one before paying for more.</p>

                <button @click="startClip" :disabled="startingClip || !chosenEngine || balance < (chosenEngine?.price_cents || 0)" class="mt-4 w-full bg-gold text-white px-6 py-3.5 text-sm tracking-widest uppercase inline-flex items-center justify-center gap-2 disabled:opacity-40">
                    <Film class="w-4 h-4" /> {{ startingClip ? 'Starting…' : `Make the video · ${chosenEngine?.price_label || ''}` }}
                </button>
                <p v-if="chosenEngine && balance < chosenEngine.price_cents" class="mt-2 text-xs text-red-600">You have {{ room.credit.balance_label }} to spend. <router-link v-if="creditOn" to="/account?tab=credit" class="underline">Top up</router-link><template v-else>Topping up isn't open yet.</template></p>
                <p v-if="clipError" class="mt-2 text-sm text-red-600" role="alert">{{ clipError }}</p>
                <p class="mt-3 text-[11px] text-black/50">You pay only for a video that is made. It is made by AI from your fitting, so small details can differ. Your fitting picture is sent to Google's or fal.ai's AI service to make it.</p>
            </div>
        </div>

        <!-- Choosing pieces -->
        <div v-if="picking" class="fixed inset-0 z-[70] bg-black/50 flex items-end sm:items-center justify-center" @click.self="picking = false">
            <div class="bg-white w-full sm:max-w-3xl max-h-[88dvh] flex flex-col" role="dialog" aria-modal="true" aria-label="Choose pieces">
                <div class="flex items-center gap-3 p-4 border-b border-black/10">
                    <div class="relative flex-1 min-w-0">
                        <Search class="w-4 h-4 absolute left-3 top-1/2 -translate-y-1/2 text-black/40" />
                        <input v-model="q" @keyup.enter="search()" type="search" placeholder="Search pieces" class="w-full border border-black/20 pl-9 pr-3 h-11 text-sm" />
                    </div>
                    <button @click="search()" class="border border-black px-4 h-11 text-xs tracking-widest uppercase">Search</button>
                    <button @click="picking = false" aria-label="Close" class="w-11 h-11 flex items-center justify-center"><X class="w-5 h-5" /></button>
                </div>
                <div class="overflow-y-auto p-4">
                    <p v-if="!piecesLoading && !pieces.length" class="text-sm text-black/60 py-10 text-center">Nothing found. Try another word.</p>
                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                        <button v-for="p in pieces" :key="p.id" @click="toggle(p)" :class="['relative text-left border-2', isChosen(p) ? 'border-gold' : 'border-transparent hover:border-black/20']">
                            <div class="aspect-[3/4] bg-cream-dark overflow-hidden"><img :src="p.thumbnail" alt="" class="w-full h-full object-cover object-top" loading="lazy" /></div>
                            <div class="p-2">
                                <p class="text-xs truncate">{{ p.title }}</p>
                                <p v-if="p.series" class="text-[10px] tracking-widest uppercase text-gold">Series</p>
                            </div>
                            <span v-if="isChosen(p)" class="absolute top-2 right-2 w-6 h-6 rounded-full bg-gold text-white flex items-center justify-center"><Check class="w-3.5 h-3.5" /></span>
                        </button>
                    </div>
                    <button v-if="piecePage < pieceLast" @click="search(true)" :disabled="piecesLoading" class="mt-4 w-full border border-black min-h-11 text-xs tracking-widest uppercase">{{ piecesLoading ? 'Loading…' : 'Show more' }}</button>
                </div>
                <div class="p-4 border-t border-black/10 flex items-center justify-between gap-3">
                    <span class="text-xs text-black/60">{{ chosen.length }} of {{ maxPieces }} chosen</span>
                    <button @click="picking = false" class="bg-gold text-white px-8 py-3 text-xs tracking-widest uppercase">Done</button>
                </div>
            </div>
        </div>
    </div>
</template>
