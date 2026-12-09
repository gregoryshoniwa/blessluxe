<script>
import { api } from '../../lib/api.js';
import { toast } from '../../lib/dialog.js';
import { resizeImage } from '../../lib/image-resize.js';
import { authStore } from '../auth-store.js';
import { Upload, Plus, X, Search, Sparkles, Download, Bookmark, BookmarkCheck, RefreshCw, Trash2, Wallet, Check, Film } from 'lucide-vue-next';

/**
 * The Fitting Room: your photo in the middle, the pieces you chose beside it,
 * one button that puts them on you. Every fitting is paid from the free AI credit an account is given, then store credit —
 * the button always says what it costs, and "Try again" is a new fitting.
 */
export default {
    name: 'FittingRoom',
    components: { Upload, Plus, X, Search, Sparkles, Download, Bookmark, BookmarkCheck, RefreshCw, Trash2, Wallet, Check, Film },
    data() {
        return {
            auth: authStore.state,
            loading: true, offer: null, room: null,
            photoId: null, resultId: null, chosen: [],
            confirm: false, uploading: false, uploadError: '',
            picking: false, q: '', pieces: [], piecePage: 1, pieceLast: 1, piecesLoading: false,
            fitting: false, error: '', needsFunds: false,
            look: 'mine', maker: 'google', fitTimer: null,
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
        makers() { return (this.room || this.offer)?.picture_engines || []; },
        clips() { return this.room?.clips || []; },
        clip() { return this.clips.find((c) => c.id === this.clipId && c.status === 'ready') || null; },
        video() { return this.room?.videos || { enabled: false, engines: [], moves: [] }; },
        canFilm() { return this.video.enabled && this.video.engines.length > 0; },
        chosenEngine() { return this.video.engines.find((e) => e.id === this.engine) || null; },
        makingClips() { return this.clips.filter((c) => c.status === 'making'); },
        price() { return (this.room || this.offer)?.price_label || ''; },
        creditOn() { return !!this.room?.credit?.enabled; },
        balance() { return this.room?.credit?.balance || 0; },
        enough() { return this.balance >= ((this.room || this.offer)?.price_cents || 0); },
        maxPieces() { return (this.room || this.offer)?.max_pieces || 3; },
        /** Free AI credit the account was given: spendable here whether or not store credit is open. */
        free() { return this.room?.credit?.free || 0; },
        freeWelcome() { return (this.room || this.offer)?.free_welcome || ''; },
        canFit() { return this.photo && this.chosen.length && !this.fitting && this.enough; },
        topUpLink() { return '/account?tab=credit'; },
    },
    watch: {
        signedIn(v) { if (v) this.load(); },
    },
    beforeUnmount() { if (this.clipTimer) clearInterval(this.clipTimer); clearTimeout(this.fitTimer); },
    async mounted() {
        try { this.offer = await api.get('/api/store/fitting-room'); } catch { this.offer = null; }
        await authStore.refresh?.();
        await this.load();
    },
    methods: {
        async load() {
            if (!this.signedIn) { this.loading = false; return; }
            try { this.apply(await api.get('/api/account/fitting-room')); } catch { /* the page says so below */ }
            this.loading = false;
        },
        apply(d) {
            this.room = d;
            if (!this.photos.some((p) => p.id === this.photoId)) this.photoId = this.photos[0]?.id || null;
            if (!this.results.some((r) => r.id === this.resultId)) this.resultId = null;
            if (!this.chosenEngine) this.engine = this.video.engines[0]?.id || '';
            if (!this.makers.some((m) => m.id === this.maker)) this.maker = this.makers[0]?.id || 'google';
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
                    if (d.result.status === 'ready') { this.resultId = d.result.id; this.clipId = null; }
                    else this.error = 'The picture could not be made this time, so nothing was charged. Try again, or choose the other engine.';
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
                const d = await api.post('/api/account/fitting-room/fit', { photo_id: this.photoId, product_ids: this.chosen.map((c) => c.id), look: this.look, engine: this.maker });
                this.apply(d);
                // Not there yet (a queued engine): the button stays busy and the page keeps asking.
                if (d.result.status === 'making') { this.awaitFit(d.result.id); return; }
                this.resultId = d.result.id; this.clipId = null;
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
    <div class="max-w-[1600px] mx-auto px-[5%] py-8 md:py-12">
        <header class="mb-8">
            <h1 class="font-display text-3xl md:text-4xl tracking-widest uppercase text-black">Fitting Room</h1>
            <p class="mt-2 text-sm text-black/60 max-w-2xl">
                Upload a photo of yourself, choose pieces from the shop, and see them on you before you buy.
                <span v-if="price">Each fitting costs {{ price }}<template v-if="canFilm"> — and any fitting can become a short video</template>.</span>
                <strong v-if="freeWelcome && !signedIn" class="text-gold-dark font-medium"> Your first {{ freeWelcome }} is on us.</strong>
            </p>
        </header>

        <div v-if="loading" class="h-[60dvh] bg-cream-dark animate-pulse"></div>

        <div v-else-if="offer && !offer.enabled" class="border border-black/10 bg-white p-10 text-center">
            <p class="font-display text-xl tracking-widest uppercase">Opening soon</p>
            <p class="mt-2 text-sm text-black/60">The Fitting Room is closed for the moment. Please come back shortly.</p>
        </div>

        <!-- Not signed in: say what it is, then the door. -->
        <div v-else-if="!signedIn" class="border border-black/10 bg-white p-8 md:p-14 text-center">
            <Sparkles class="w-8 h-8 mx-auto text-gold" />
            <p class="mt-4 font-display text-2xl tracking-widest uppercase">Try it on before you buy</p>
            <p class="mt-3 text-sm text-black/60 max-w-xl mx-auto">
                Your photo, our pieces — single pieces and series alike. Sign in to keep your photos and fittings private to you.
                <span v-if="price">A fitting is {{ price }}.</span>
                <strong v-if="freeWelcome" class="block mt-2 text-gold-dark font-medium">New here? Your account comes with {{ freeWelcome }} of free AI credit to try it with.</strong>
            </p>
            <div class="mt-6 flex flex-wrap justify-center gap-3">
                <router-link :to="{ path: '/account/login', query: { next: '/fitting-room' } }" class="bg-gold text-white px-8 py-3 text-sm tracking-widest uppercase">Sign in</router-link>
                <router-link :to="{ path: '/account/signup', query: { next: '/fitting-room' } }" class="border border-black px-8 py-3 text-sm tracking-widest uppercase hover:bg-black hover:text-white transition-colors">Create an account</router-link>
            </div>
        </div>

        <!-- Phone: the frame, then the steps (photo → pieces → setting → fit), then what was made.
             Desktop: the frame and what was made on the left, the steps beside them. -->
        <div v-else class="lg:grid lg:grid-cols-[minmax(0,1fr)_22rem] lg:gap-x-8 lg:items-start">
            <!-- The frame -->
            <div class="min-w-0 lg:col-start-1 lg:row-start-1">
                <div class="relative bg-cream-dark border border-black/10 flex items-center justify-center h-[62dvh] min-h-[22rem] md:h-[72dvh]">
                    <video v-if="clip" :key="clip.id" :src="clip.url" controls playsinline loop class="max-w-full max-h-full"></video>
                    <img v-else-if="shown" :src="shown" alt="" class="max-w-full max-h-full object-contain" />
                    <div v-else class="text-center px-6">
                        <Upload class="w-8 h-8 mx-auto text-black/30" />
                        <p class="mt-3 text-sm text-black/60">Add a photo of yourself to begin — standing, facing the camera, in good light.</p>
                    </div>

                    <div v-if="fitting" class="absolute inset-0 bg-white/80 flex flex-col items-center justify-center text-center px-6" aria-live="polite">
                        <Sparkles class="w-8 h-8 text-gold animate-pulse" />
                        <p class="mt-3 font-display tracking-widest uppercase">Fitting…</p>
                        <p class="mt-1 text-xs text-black/60">This takes about twenty seconds. Please keep the page open.</p>
                    </div>

                    <span v-if="(result || clip) && !fitting" class="absolute top-3 left-3 bg-black text-white text-[11px] tracking-widest uppercase px-2 py-1">Fitted with AI</span>

                    <!-- What can be done with a result -->
                    <div v-if="clip" class="absolute top-3 right-3 flex gap-2">
                        <a :href="'/api/account/fitting-room/videos/' + clip.id + '/download'" class="inline-flex items-center gap-2 bg-white border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors"><Download class="w-4 h-4" /> Download</a>
                        <button @click="removeClip(clip)" class="inline-flex items-center gap-2 bg-white border border-black/30 px-3 min-h-11 text-xs tracking-widest uppercase text-black/60 hover:text-red-600"><Trash2 class="w-4 h-4" /> Delete</button>
                    </div>

                    <div v-if="result && !clip && !fitting" class="absolute bottom-0 inset-x-0 bg-white/95 border-t border-black/10 flex flex-wrap items-center justify-center gap-2 p-3">
                        <button @click="keep(result)" class="inline-flex items-center gap-2 border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors">
                            <component :is="result.saved ? 'BookmarkCheck' : 'Bookmark'" class="w-4 h-4" /> {{ result.saved ? 'Saved' : 'Save' }}
                        </button>
                        <a :href="'/api/account/fitting-room/results/' + result.id + '/download'" class="inline-flex items-center gap-2 border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors">
                            <Download class="w-4 h-4" /> Download
                        </a>
                        <button v-if="canFilm" @click="openFilm(result)" class="inline-flex items-center gap-2 border border-gold text-gold-dark px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-gold hover:text-white transition-colors">
                            <Film class="w-4 h-4" /> Make a video
                        </button>
                        <button @click="retry(result)" :disabled="!enough" class="inline-flex items-center gap-2 border border-black px-4 min-h-11 text-xs tracking-widest uppercase hover:bg-black hover:text-white transition-colors disabled:opacity-40">
                            <RefreshCw class="w-4 h-4" /> Try again · {{ price }}
                        </button>
                        <button @click="removeResult(result)" class="inline-flex items-center gap-2 px-3 min-h-11 text-xs tracking-widest uppercase text-black/60 hover:text-red-600">
                            <Trash2 class="w-4 h-4" /> Delete
                        </button>
                    </div>
                </div>
                <p v-if="result && !result.saved" class="mt-2 text-xs text-black/50">A fitting you don't save is cleared after two weeks.</p>

            </div>

            <!-- What to try on, and the button -->
            <aside class="mt-6 lg:mt-0 min-w-0 lg:col-start-2 lg:row-start-1 lg:row-span-2">
                <div class="border border-black/10 bg-white p-5 lg:sticky lg:top-28">
                    <!-- 1. Your photo -->
                <section>
                    <h2 class="font-display tracking-widest uppercase">Your photo</h2>
                    <p class="text-xs text-black/50 mt-1 mb-3">Choose the one to dress, or add a new one.</p>
                    <div class="flex flex-wrap gap-3">
                        <div v-for="p in photos" :key="p.id" class="relative">
                            <button @click="choosePhoto(p)" :class="['block w-20 h-[6.67rem] border-2 overflow-hidden', photoId === p.id && !result ? 'border-gold' : 'border-transparent hover:border-black/30']" :aria-pressed="photoId === p.id">
                                <img :src="p.url" alt="Your photo" class="w-full h-full object-cover object-top" loading="lazy" />
                            </button>
                            <button @click="removePhoto(p)" aria-label="Remove this photo" class="absolute -top-2 -right-2 w-7 h-7 rounded-full bg-white border border-black/20 flex items-center justify-center hover:bg-black hover:text-white">
                                <X class="w-3.5 h-3.5" />
                            </button>
                        </div>
                        <label v-if="photos.length < (room?.max_photos || 12)" :class="['w-20 h-[6.67rem] border border-dashed border-black/30 flex flex-col items-center justify-center text-[11px] tracking-widest uppercase text-black/60 cursor-pointer hover:border-gold hover:text-gold', uploading && 'opacity-50 pointer-events-none']">
                            <Plus class="w-5 h-5 mb-1" /> {{ uploading ? 'Checking…' : 'Add' }}
                            <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="addPhoto" :disabled="uploading" />
                        </label>
                    </div>
                    <label class="mt-3 flex items-start gap-2 text-xs text-black/70 cursor-pointer max-w-xl">
                        <input type="checkbox" v-model="confirm" class="accent-gold w-4 h-4 mt-0.5 shrink-0" />
                        <span>The photos I add are of me, and I am 18 or over. I understand a photo is sent to Google's AI service to check it and make the picture (and to fal.ai if I choose its engine), and that only I can see my photos and fittings here.</span>
                    </label>
                    <p v-if="uploadError" class="mt-2 text-sm text-red-600" role="alert">{{ uploadError }}</p>
                </section>

                    <h2 class="mt-6 pt-5 border-t border-black/10 font-display tracking-widest uppercase">Pieces to try on</h2>
                    <p class="text-xs text-black/50 mt-1">Up to {{ maxPieces }} — a top and a skirt, say.</p>

                    <ul class="mt-4 space-y-2">
                        <li v-for="p in chosen" :key="p.id" class="flex items-center gap-3 border border-black/10 p-2">
                            <img :src="p.thumbnail" alt="" class="w-12 h-16 object-cover object-top shrink-0" />
                            <div class="min-w-0 flex-1">
                                <router-link :to="pieceLink(p)" target="_blank" class="block text-sm truncate hover:text-gold">{{ p.title }}</router-link>
                                <span v-if="p.series" class="text-[11px] tracking-widest uppercase text-gold">Series</span>
                            </div>
                            <button @click="toggle(p)" aria-label="Take this piece off the list" class="w-11 h-11 flex items-center justify-center text-black/50 hover:text-black shrink-0"><X class="w-4 h-4" /></button>
                        </li>
                    </ul>
                    <button v-if="chosen.length < maxPieces" @click="openPicker" class="mt-2 w-full border border-dashed border-black/30 min-h-11 text-xs tracking-widest uppercase inline-flex items-center justify-center gap-2 hover:border-gold hover:text-gold">
                        <Plus class="w-4 h-4" /> Add a piece
                    </button>

                    <template v-if="looks.length > 1">
                        <h3 class="mt-5 text-xs tracking-widest uppercase text-black/50">The setting</h3>
                        <div class="mt-2 grid grid-cols-2 gap-2">
                            <button v-for="l in looks" :key="l.id" @click="look = l.id" :aria-pressed="look === l.id" :class="['min-h-11 border text-xs tracking-widest uppercase px-2', look === l.id ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/20 hover:border-black']">{{ l.name }}</button>
                        </div>
                        <p class="mt-1 text-[11px] text-black/50">{{ look === 'mine' ? 'Your photo stays as it is — only the clothes change.' : 'Still you — in a new place.' }}</p>
                    </template>

                    <template v-if="makers.length > 1">
                        <h3 class="mt-5 text-xs tracking-widest uppercase text-black/50">Made by</h3>
                        <div class="mt-2 grid grid-cols-2 gap-2">
                            <button v-for="m in makers" :key="m.id" @click="maker = m.id" :aria-pressed="maker === m.id" :class="['min-h-11 border text-xs tracking-widest uppercase px-2', maker === m.id ? 'border-gold bg-gold/10 text-gold-dark' : 'border-black/20 hover:border-black']">{{ m.name }}</button>
                        </div>
                        <p class="mt-1 text-[11px] text-black/50">{{ maker === 'google' ? 'The quicker one — about twenty seconds.' : 'Takes up to a minute. Your photo is sent to fal.ai to make it.' }} The same price either way.</p>
                    </template>

                    <button @click="fit" :disabled="!canFit" class="mt-5 w-full bg-gold text-white px-6 py-3.5 text-sm tracking-widest uppercase inline-flex items-center justify-center gap-2 disabled:opacity-40 disabled:cursor-not-allowed">
                        <Sparkles class="w-4 h-4" /> {{ fitting ? 'Fitting…' : `Fit it on me · ${price}` }}
                    </button>
                    <p v-if="!photo" class="mt-2 text-xs text-black/50">Add a photo of yourself first.</p>
                    <p v-else-if="!chosen.length" class="mt-2 text-xs text-black/50">Choose at least one piece.</p>
                    <p v-if="error" class="mt-3 text-sm text-red-600" role="alert">{{ error }}</p>

                    <!-- The money -->
                    <div class="mt-5 pt-4 border-t border-black/10 text-sm">
                        <div v-if="free > 0" class="flex items-center justify-between gap-3 bg-gold/10 border border-gold/30 px-3 py-2 mb-3">
                            <span class="inline-flex items-center gap-2 text-gold-dark"><Sparkles class="w-4 h-4" /> Free AI credit</span>
                            <strong class="tabular-nums">{{ room.credit.free_label }}</strong>
                        </div>
                        <p v-else-if="room.credit.verify_for" class="text-xs bg-gold/10 border border-gold/30 px-3 py-2 mb-3">
                            <strong>{{ room.credit.verify_for }} of free AI credit</strong> is waiting for you — confirm your email with the link we sent, then open this page again.
                        </p>
                        <template v-if="creditOn">
                            <div class="flex items-center justify-between gap-3">
                                <span class="inline-flex items-center gap-2 text-black/70"><Wallet class="w-4 h-4" /> Store credit</span>
                                <strong class="tabular-nums">{{ room.credit.paid_label }}</strong>
                            </div>
                            <p v-if="free > 0" class="mt-1 text-[11px] text-black/50">Your free credit is used first.</p>
                            <p v-if="!enough" class="mt-2 text-xs text-red-600">That is less than one fitting ({{ price }}).</p>
                            <router-link :to="topUpLink" :class="['mt-3 block text-center min-h-11 leading-[2.75rem] text-xs tracking-widest uppercase border', (!enough || needsFunds) ? 'bg-black text-white border-black' : 'border-black hover:bg-black hover:text-white transition-colors']">
                                Top up
                            </router-link>
                        </template>
                        <p v-else-if="!enough && !room.credit.verify_for" class="text-xs text-black/60">{{ free > 0 ? `That is less than one fitting (${price}).` : 'Your free AI credit is used up.' }} Topping up isn't open yet — please check back soon.</p>
                        <p v-if="free > 0" class="mt-2 text-[11px] text-black/50">Free AI credit is ours to give: it pays for fittings and videos here only, and can't be used at checkout, sent to anyone or withdrawn.</p>
                        <p class="mt-3 text-xs text-black/50">You pay only for a picture that is made — if a fitting fails, nothing is charged. The picture is made by AI: it shows the look, not the exact fit. Check the size guide before you buy.</p>
                    </div>
                </div>
            </aside>

            <!-- What was made -->
            <div class="min-w-0 lg:col-start-1 lg:row-start-2">
                <!-- Your fittings -->
                <section v-if="results.length" class="mt-8">
                    <h2 class="text-xs tracking-widest uppercase text-black/50 mb-2">Your fittings</h2>
                    <div class="grid grid-cols-3 sm:grid-cols-4 md:grid-cols-6 gap-3">
                        <button v-for="r in results" :key="r.id" @click="resultId = r.id; clipId = null" :class="['relative aspect-[3/4] border-2 overflow-hidden', resultId === r.id && !clip ? 'border-gold' : 'border-transparent hover:border-black/30']">
                            <img :src="r.url" alt="A fitting" class="w-full h-full object-cover object-top" loading="lazy" />
                            <BookmarkCheck v-if="r.saved" class="absolute top-1 right-1 w-4 h-4 text-white drop-shadow" />
                        </button>
                    </div>
                </section>

                <!-- Your videos -->
                <section v-if="clips.length" class="mt-8">
                    <h2 class="text-xs tracking-widest uppercase text-black/50 mb-2">Your videos</h2>
                    <ul class="flex flex-wrap gap-3">
                        <li v-for="c in clips" :key="c.id">
                            <button @click="showClip(c)" :disabled="c.status !== 'ready'" :class="['w-28 h-[9.3rem] border-2 flex flex-col items-center justify-center gap-1 text-center px-2 bg-cream-dark', clipId === c.id ? 'border-gold' : 'border-transparent hover:border-black/30']">
                                <Film :class="['w-5 h-5', c.status === 'making' ? 'text-gold animate-pulse' : 'text-black/60']" />
                                <span class="text-[11px] tracking-widest uppercase">{{ c.status === 'making' ? 'Being made…' : c.move }}</span>
                                <span class="text-[10px] text-black/50">{{ c.engine }} · {{ c.seconds }}s</span>
                            </button>
                        </li>
                    </ul>
                    <p v-if="makingClips.length" class="mt-2 text-xs text-black/50">A video takes about two minutes. It appears here by itself.</p>
                </section>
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

                <h4 class="mt-4 text-xs tracking-widest uppercase text-black/50">Made by</h4>
                <div class="mt-2 space-y-2">
                    <button v-for="e in video.engines" :key="e.id" @click="engine = e.id" :aria-pressed="engine === e.id" :class="['w-full min-h-11 border px-3 flex items-center justify-between gap-3 text-sm', engine === e.id ? 'border-gold bg-gold/10' : 'border-black/20 hover:border-black']">
                        <span class="text-left">{{ e.name }}</span><strong class="tabular-nums">{{ e.price_label }}</strong>
                    </button>
                </div>
                <p class="mt-2 text-[11px] text-black/50">Each engine draws movement a little differently, and the dearer ones are usually the most lifelike. Try the first one before paying for more.</p>

                <button @click="startClip" :disabled="startingClip || !chosenEngine || balance < (chosenEngine?.price_cents || 0)" class="mt-4 w-full bg-gold text-white px-6 py-3.5 text-sm tracking-widest uppercase inline-flex items-center justify-center gap-2 disabled:opacity-40">
                    <Film class="w-4 h-4" /> {{ startingClip ? 'Starting…' : `Make the video · ${chosenEngine?.price_label || ''}` }}
                </button>
                <p v-if="chosenEngine && balance < chosenEngine.price_cents" class="mt-2 text-xs text-red-600">You have {{ room.credit.balance_label }} to spend. <router-link v-if="creditOn" to="/account?tab=credit" class="underline">Top up</router-link><template v-else>Topping up isn't open yet.</template></p>
                <p v-if="clipError" class="mt-2 text-sm text-red-600" role="alert">{{ clipError }}</p>
                <p class="mt-3 text-[11px] text-black/50">You pay only for a video that is made. It is made by AI from your fitting, so small details can differ.</p>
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
