<script>
import { api } from '../../lib/api.js';
import { toast } from '../../lib/dialog.js';
import { resizeImage } from '../../lib/image-resize.js';
import { Sparkles, Upload, X, ArrowLeft, ArrowRight, Plus, Video, Check } from 'lucide-vue-next';
import PhotoCover from './PhotoCover.vue';

const VIDEO_TYPES = ['video/mp4', 'video/webm', 'video/quicktime'];
const YOUTUBE = /^https?:\/\/(www\.|m\.)?(youtube\.com|youtu\.be)\/\S+$/i;

/**
 * A supplier's post (Telegram / WhatsApp) → a live series, or (mode="product")
 * a single piece sold one at a time, in seven steps.
 * Drop or paste a screenshot of the post and the AI reader fills everything
 * except the photos; every field stays editable, nothing is saved until
 * Publish.
 */
const PRESETS = [
    { label: 'S – XL',       runs: [['S', 'M', 'L', 'XL']] },
    { label: 'XS – XXL',     runs: [['XS', 'S', 'M', 'L', 'XL', 'XXL']] },
    { label: '36 – 44',      runs: [['36', '38', '40', '42', '44']] },
    { label: '38–44 · 44–50', runs: [['38', '40', '42', '44'], ['44', '46', '48', '50']] },
    { label: '46 – 60',      runs: [['46', '48', '50', '52', '54', '56', '58', '60']] },
    { label: 'Baby 0–9M',    runs: [['0-3M', '3-6M', '6-9M']] },
];

function blank(defaults = {}) {
    return {
        title: '', description: '', reference: '', catalogue_ids: [],
        cost: '', single_price: '', margin: defaults.margin ?? 40, fixed: defaults.fixed || '',
        // Shipping: what ONE piece weighs and what the transporter charges a kilo. NOT in the price shown —
        // added at checkout (in a series, each size's share of the run's transport). No markup on it.
        weight: '', ship_rate: defaults.ship_rate ?? 15, run_weight: '',
        // Series only: when the supplier gives a single-piece price, the piece is ALSO put on
        // sale one at a time. Its markup follows the series' until one of these is typed.
        single_too: true, single_margin: '', single_fixed: '',
        // Series only: the colours it comes in. Each { name, photo } — `photo` is that photo's
        // preview address (it survives re-ordering; it becomes a position when saved).
        colours: [], colour_mode: 'pick',        // pick = ONE series, buyers choose their colour (the default) · series = each colour its own series
        supplier: { id: null, name: '', phone: '', link: '' },
        origin: 'TR',
        size_runs: [[]],
        open_days: defaults.open_days ?? 14,
        sourcing: 'local',   // products only: stock here, or imported to order
        stock: {},           // products only: size => how many on the shelf
        ai_cost: 0,          // USD spent reading this post, summed over every read
    };
}

export default {
    name: 'QuickSeriesForm',
    components: { Sparkles, Upload, X, ArrowLeft, ArrowRight, Plus, Video, Check, PhotoCover },
    props: {
        // 'series' — a size run strangers fill together; 'product' — sold piece by piece.
        mode: { type: String, default: 'series' },
        // Going back to one the form already made: `editId` changes it, `copyId` starts a new
        // one from it. Either way the form opens filled in (GET /api/admin/quick/form/{id}).
        editId: { type: String, default: '' },
        copyId: { type: String, default: '' },
        // An AFFILIATE listing their own stock uses this same form from their dashboard: `api` is where
        // it talks to, `seller` hides what is staff's (new sub-categories, the video upload) and asks for
        // a courier, and `aiPrice` is what each AI helper costs them.
        api: { type: String, default: '/api/admin/quick' },
        seller: { type: Boolean, default: false },
        aiPrice: { type: String, default: '' },
        // What pays for those helpers, in the seller's words ("$0.95 of free AI credit left").
        aiNote: { type: String, default: '' },
        // One step at a time (the affiliate's dashboard, where it is mostly filled in on a phone):
        // the same sections and the same save, shown as The piece → Photos → Price → Sizes → Check.
        stepper: { type: Boolean, default: false },
    },
    emits: ['saved', 'ai'],
    data() {
        return {
            courierId: '',
            step: 0, maxStep: 0,
            opts: { catalogues: [], headings: [], suppliers: [], origins: [], open_days: [], defaults: {}, reader: true },
            cat: { open: false, heading_id: '', name: '', saving: false },
            form: blank(),
            shots: [],            // screenshots for the reader: { file, url }
            photos: [],           // the product photos: { file, url }
            covering: null,       // the photo whose logo is being covered (PhotoCover), or null
            lastCover: [],        // where the last cover was drawn — a supplier's label is usually in the same place
            weighing: false, weightNote: '',   // the AI's rough weight for one piece
            video: null,          // the piece's one clip: { file, url }
            videoLink: '',        // …or a YouTube link instead
            videoNote: '',
            sizeDraft: [''],      // what's being typed into each run
            reading: false,
            findingColours: false, colourNote: '',
            loadingSource: false,
            source: null,          // what was loaded for an edit or a duplicate: its series, whether it has colours, a twin…
            lastReadCost: null,
            readNote: '',
            saving: false,
            pasteTarget: 'shots',
            presets: PRESETS,
        };
    },
    computed: {
        isProduct() { return this.mode === 'product'; },
        editing() { return !!this.editId; },
        /** An edit of a series that is still a DRAFT: its sizes may change and it can be published from here. */
        draftEdit() { return this.editing && !this.isProduct && this.source?.status === 'draft' && !(this.source?.series?.length); },
        /** Sizes the piece already had when an edit began: they stay (orders and holds point at them). */
        keptSizes() { return this.editing ? (this.source?.sizes || []) : []; },
        noun() { return this.isProduct ? 'product' : 'series'; },
        units() { return Object.values(this.form.stock).reduce((n, q) => n + (Number(q) || 0), 0); },
        cost() { return parseFloat(this.form.cost) || 0; },
        fixed() { return parseFloat(this.form.fixed) || 0; },
        /**
         * Cost + the percentage + the fixed amount, to the cent ($90 + 5% = $94.50) —
         * worked in whole cents so floating point can't add a stray cent.
         */
        price() { return this.cost ? Math.round(this.cost * (100 + (Number(this.form.margin) || 0)) + this.fixed * 100) / 100 : 0; },
        /** One piece's shipping — in a series, one buyer's share of the run's. To the cent. */
        shipping() {
            const kg = parseFloat(this.form.weight) || 0; const rate = parseFloat(this.form.ship_rate) || 0;
            return kg > 0 && rate > 0 ? Math.round(kg * rate * 100) / 100 : 0;
        },
        /** How many sizes share one run's transport. */
        runSize() { return this.runs[0]?.length || 0; },
        /** Where the profit comes from, so the rounding never looks like a mistake. */
        profitParts() {
            if (!this.cost) return '';
            const pct = Math.round(this.cost * (Number(this.form.margin) || 0)) / 100;
            const parts = [];
            if (pct) parts.push(`${this.money(pct)} from ${this.form.margin}%`);
            if (this.fixed) parts.push(`${this.money(this.fixed)} fixed`);
            return parts.length > 1 ? parts.join(' + ') : '';
        },
        // Shipping is passed on, not earned, and added at checkout: the profit is price − cost.
        profit() { return Math.round((this.price - this.cost) * 100) / 100; },
        /** Their own single-piece price is what a shopper could pay going direct. */
        single_price_note() {
            const single = parseFloat(this.form.single_price) || 0;
            if (!single || !this.price) return '';
            return this.price <= single
                ? `Below their own single-piece price of ${this.money(single)} — a buyer saves by joining.`
                : `Above their single-piece price of ${this.money(single)} — buyers could find it cheaper.`;
        },
        /** The single-sale twin: their single price plus its own markup (the series' unless changed). */
        singleCost() { return parseFloat(this.form.single_price) || 0; },
        singleMargin() { return this.form.single_margin === '' || this.form.single_margin == null ? (Number(this.form.margin) || 0) : (Number(this.form.single_margin) || 0); },
        singleFixed() { return this.form.single_fixed === '' || this.form.single_fixed == null ? this.fixed : (parseFloat(this.form.single_fixed) || 0); },
        singlePrice() { return this.singleCost ? Math.round(this.singleCost * (100 + this.singleMargin) + this.singleFixed * 100) / 100 : 0; },
        sellSingly() { return !this.isProduct && this.form.single_too && this.singleCost > 0; },
        runs() { return this.form.size_runs.filter((r) => r.length); },
        colourNames() { return this.isProduct ? [] : this.form.colours.map((c) => c.name.trim()).filter(Boolean); },
        /** One series per run — times the colours, when each colour is its own series. */
        seriesCount() { return this.runs.length * (this.colourNames.length && this.form.colour_mode === 'series' ? this.colourNames.length : 1); },
        slots() { return this.runs.reduce((n, r) => n + r.length, 0) * (this.runs.length ? this.seriesCount / this.runs.length : 1); },
        supplierMatch() {
            const n = this.form.supplier.name.trim().toLowerCase();
            return n ? this.opts.suppliers.find((s) => s.name.toLowerCase() === n) : null;
        },
        missing() {
            const m = [];
            if (!this.form.title.trim()) m.push('a name');
            if (!this.photos.length) m.push('a photo');
            if (!this.cost) m.push('the cost');
            if (!this.isProduct && !this.runs.some((r) => r.length >= 2)) m.push('at least two sizes');
            if (this.seller && !this.form.supplier.name.trim()) m.push('who supplies it');
            return m;
        },
        /** The stepper's steps, each saying what it still needs (nothing = done). */
        steps() {
            const sizes = !this.isProduct && !this.runs.some((r) => r.length >= 2) ? 'at least two sizes' : '';
            const who = this.seller && !this.form.supplier.name.trim() ? 'who supplies it' : '';
            return [
                { id: 'start', name: 'The piece', needs: this.form.title.trim() ? '' : 'a name' },
                { id: 'photos', name: this.isProduct ? 'Photos' : 'Photos and colours', needs: this.photos.length ? '' : 'a photo' },
                { id: 'price', name: 'Price', needs: this.cost ? '' : 'the cost' },
                { id: 'supply', name: this.isProduct ? 'Sizes and stock' : 'Sizes', needs: [sizes, who].filter(Boolean).join(' and ') },
                { id: 'check', name: 'Check and publish', needs: '' },
            ];
        },
        at() { return this.steps[this.step].id; },
        lastStep() { return this.step === this.steps.length - 1; },
    },
    async mounted() {
        try {
            this.opts = await api.get(`${this.api}/series/options`);
            this.form = blank(this.opts.defaults);
        } catch { toast('Could not load the form options.', { tone: 'error' }); }
        if (this.editId || this.copyId) await this.fillFrom(this.editId || this.copyId);
        window.addEventListener('paste', this.onPaste);
    },
    beforeUnmount() {
        window.removeEventListener('paste', this.onPaste);
        [...this.shots, ...this.photos].forEach((x) => URL.revokeObjectURL(x.url));
        if (this.video) URL.revokeObjectURL(this.video.url);
    },
    methods: {
        /** Is this section on screen? Always, unless the form is being walked through a step at a time. */
        on(id) { return !this.stepper || this.at === id; },
        stepDone(i) { return i < this.steps.length - 1 && !this.steps[i].needs && (i < this.step || this.touched(i)); },
        /** A step with nothing required (none today) would tick itself before it was seen. */
        touched(i) { return i <= this.maxStep; },
        go(i) {
            // Sizes typed but not yet entered count.
            this.form.size_runs.forEach((_, r) => this.addSizes(r));
            this.step = Math.max(0, Math.min(this.steps.length - 1, i));
            this.maxStep = Math.max(this.maxStep, this.step);
            // A paste goes where the step is: screenshots at the start, photos on the photos step.
            if (this.at === 'photos') this.pasteTarget = 'photos'; else if (this.at === 'start') this.pasteTarget = 'shots';
            this.$nextTick(() => this.$el?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }));
        },
        /** Open filled in from a series or product the form made before. */
        async fillFrom(id) {
            this.loadingSource = true;
            try {
                const { form: s } = await api.get(`${this.api}/form/${id}`);
                this.source = s;
                const f = this.form;
                for (const k of ['title', 'description', 'reference', 'catalogue_ids', 'cost', 'single_price', 'margin', 'fixed', 'origin', 'weight', 'ship_rate']) f[k] = s[k] ?? f[k];
                f.supplier = { ...s.supplier };
                // Existing pictures are kept by their address; only new ones are uploaded.
                this.photos = (s.photos || []).map((url) => ({ url, file: null }));
                if (this.isProduct) {
                    f.size_runs = [[...(s.sizes || [])]]; this.sizeDraft = [''];
                    f.sourcing = s.sourcing || 'local'; f.stock = { ...(s.stock || {}) };
                } else {
                    f.size_runs = (s.size_runs?.length ? s.size_runs : [[]]).map((r) => [...r]); this.sizeDraft = f.size_runs.map(() => '');
                    f.colours = (s.colours || []).map((c) => ({ name: c.name, photo: this.photos.some((p) => p.url === c.photo) ? c.photo : null }));
                    f.colour_mode = s.colour_mode || 'pick';
                    f.single_too = this.editing ? !!s.has_twin : !!s.single_too;
                    f.single_margin = s.has_twin ? s.single_margin : ''; f.single_fixed = s.has_twin ? s.single_fixed : '';
                    f.open_days = s.open_days ?? f.open_days;
                }
                this.pasteTarget = 'photos';
            } catch { toast('Could not load that one — it may have been deleted.', { tone: 'error' }); }
            finally { this.loadingSource = false; }
        },
        money(n) { return '$' + (Math.round(n * 100) / 100).toFixed(2); },
        /** AI costs are fractions of a cent — shown in dollars to four places so they don't read as $0.00. */
        aiMoney(n) { return '$' + Number(n || 0).toFixed(4).replace(/(\.\d\d\d*?)0+$/, '$1'); },   // always US dollars, to the hundredth of a cent: $0.0019, $0.039, $0.067

        // ── Pictures ────────────────────────────────────────────────────
        addFiles(list, files, max) {
            for (const file of [...files].filter((f) => f.type.startsWith('image/')).slice(0, max - list.length)) {
                list.push({ file, url: URL.createObjectURL(file) });
            }
        },
        onPick(target, e) { this.addFiles(this[target], e.target.files || [], target === 'shots' ? 4 : 10); e.target.value = ''; },
        onDrop(target, e) {
            this.pasteTarget = target;
            const files = e.dataTransfer?.files || [];
            this.takeVideo(files);                 // a clip dropped anywhere on the form is the piece's video
            this.addFiles(this[target], files, target === 'shots' ? 4 : 10);
        },

        // ── The video ───────────────────────────────────────────────────
        mb(bytes) { return Math.round(bytes / 1048576); },
        /** Keep the first video among these files as the piece's clip. One per piece, checked before any upload. */
        takeVideo(files) {
            const file = [...files].find((f) => f.type.startsWith('video/'));
            if (!file) return false;
            const max = this.opts.video_max_bytes || 100 * 1048576;
            if (!VIDEO_TYPES.includes(file.type)) { this.videoNote = 'That video format isn\'t supported. Use MP4, MOV or WebM.'; return true; }
            if (file.size > max) { this.videoNote = `That clip is ${this.mb(file.size)} MB. The most this server takes is ${this.mb(max)} MB — trim it or send it through WhatsApp to yourself first, which shrinks it.`; return true; }
            this.dropVideo();
            this.video = { file, url: URL.createObjectURL(file) };
            this.videoLink = ''; this.videoNote = '';
            return true;
        },
        onPickVideo(e) { this.takeVideo(e.target.files || []); e.target.value = ''; },
        dropVideo() { if (this.video) URL.revokeObjectURL(this.video.url); this.video = null; },
        /** After the piece exists: attach its clip through the product's own video endpoint. Never fails the save. */
        async attachVideo(productId) {
            const link = this.videoLink.trim();
            if (this.seller || (!this.video && !link)) return;
            try {
                let body;
                if (this.video) { body = new FormData(); body.append('video', this.video.file); } else body = { youtube_url: link };
                await api.post(`/api/admin/products/${productId}/video`, body);
            } catch (e) {
                const p = e?.payload || {};
                toast(`Saved, but the video didn't go up: ${p.error || Object.values(p.errors || {})[0]?.[0] || 'the upload failed'}. Add it from the product's own page.`, { tone: 'error' });
            }
        },
        /** Ctrl/⌘+V a screenshot straight from Telegram or WhatsApp Web. */
        onPaste(e) {
            if (/^(INPUT|TEXTAREA)$/.test(document.activeElement?.tagName)) return;
            const files = [...(e.clipboardData?.files || [])];
            // A copied YouTube link pasted onto the page (not into a field) is the piece's video.
            const text = (e.clipboardData?.getData('text') || '').trim();
            if (!files.length && YOUTUBE.test(text)) { e.preventDefault(); this.dropVideo(); this.videoLink = text; this.videoNote = ''; return; }
            if (!files.length) return;
            e.preventDefault();
            this.takeVideo(files);
            this.addFiles(this[this.pasteTarget], files, this.pasteTarget === 'shots' ? 4 : 10);
        },
        removeFrom(list, i) {
            // A colour that was shown by this photo is no longer shown by anything.
            for (const c of this.form.colours) if (c.photo === list[i].url) c.photo = null;
            URL.revokeObjectURL(list[i].url); list.splice(i, 1);
        },

        // ── Colours ─────────────────────────────────────────────────────
        addColour() { if (this.form.colours.length < 12) this.form.colours.push({ name: '', photo: null }); },
        /** Tap a colour's picture to move on to the next photo (and round to none). */
        nextPhoto(c) {
            const urls = [null, ...this.photos.map((p) => p.url)];
            c.photo = urls[(urls.indexOf(c.photo) + 1) % urls.length];
        },
        /** Ask the AI which colour each product photo shows. Fills the list; saves nothing. */
        async findColours() {
            if (!this.photos.length || this.findingColours) return;
            this.findingColours = true; this.colourNote = '';
            try {
                const fd = new FormData();
                // Small copies: naming a colour doesn't need the detail, and it keeps the read cheap.
                // A picture the piece already has is fetched back; a new one is still on this computer.
                for (const p of this.photos) fd.append('photos[]', await resizeImage(p.file || new File([await (await fetch(p.url)).blob()], 'photo.jpg', { type: 'image/jpeg' }), { max: 768, quality: 0.8 }), 'photo.jpg');
                const r = await api.post(`${this.api}/series/colours`, fd);
                this.form.ai_cost = Math.round(((this.form.ai_cost || 0) + (r.ai_cost || 0)) * 1e5) / 1e5;
                if (!r.colours.length) { this.colourNote = 'No separate colours could be told apart in these photos — type them in if there are any.'; return; }
                this.form.colours = r.colours.map((c) => ({ name: c.name, photo: this.photos[c.photo]?.url || null }));
                this.colourNote = `Found ${r.colours.length} colour${r.colours.length === 1 ? '' : 's'}${this.seller ? '' : ` (cost ${this.aiMoney(r.ai_cost)})`}. Check the names and that each has the right picture.`;
            } catch (e) {
                this.colourNote = e?.payload?.error || 'The colours couldn\'t be read just now — type them in.';
            } finally { this.findingColours = false; this.$emit('ai'); }
        },
        /** The covered picture takes the original's place (and its colour, if it showed one); the original is never uploaded. */
        covered(file, boxes) {
            const i = this.photos.indexOf(this.covering);
            this.covering = null;
            if (i < 0) return;
            const old = this.photos[i], url = URL.createObjectURL(file);
            for (const c of this.form.colours) if (c.photo === old.url) c.photo = url;
            if (old.file) URL.revokeObjectURL(old.url);
            this.photos.splice(i, 1, { file, url });
            this.lastCover = boxes;
        },
        move(list, i, by) { const [x] = list.splice(i, 1); list.splice(i + by, 0, x); },
        /** The post's own pictures are often the product photos too. */
        useShotsAsPhotos() { this.addFiles(this.photos, this.shots.map((s) => s.file), 10); this.pasteTarget = 'photos'; },

        // ── The reader ──────────────────────────────────────────────────
        /**
         * A rough packed weight for one piece from its name, description and first photo. An estimate to
         * check — the supplier's own figure always wins. Saves nothing; a fraction of a cent, added to the AI cost.
         */
        async estimateWeight() {
            if (this.weighing || !this.form.title.trim()) return;
            this.weighing = true; this.weightNote = '';
            try {
                const fd = new FormData();
                fd.append('title', this.form.title);
                fd.append('description', this.form.description || '');
                const first = this.photos.find((p) => p.file);
                if (first) fd.append('photo', first.file);
                const r = await api.post(`${this.api}/series/weight`, fd);
                this.form.weight = r.weight; this.form.run_weight = '';
                this.form.ai_cost = (this.form.ai_cost || 0) + (r.ai_cost || 0);
                this.weightNote = `AI estimate: about ${r.weight} kg${r.why ? ` — ${r.why}` : ''} Check it against the supplier's figure if you have one.`;
            } catch (e) { this.weightNote = e?.payload?.error || 'The weight could not be estimated — type it in.'; }
            finally { this.weighing = false; this.$emit('ai'); }
        },
        async read() {
            if (!this.shots.length || this.reading) return;
            this.reading = true; this.readNote = '';
            try {
                const fd = new FormData();
                for (const s of this.shots) fd.append('shots[]', await resizeImage(s.file, { max: 1600, quality: 0.85 }), 'shot.jpg');
                const { draft } = await api.post(`${this.api}/series/read`, fd);
                const f = this.form;
                f.ai_cost = Math.round(((f.ai_cost || 0) + (draft.ai_cost || 0)) * 1e5) / 1e5;
                this.lastReadCost = this.seller ? null : (draft.ai_cost || 0);
                if (draft.title) f.title = draft.title;
                if (draft.description) f.description = draft.description + (this.isProduct && draft.colours?.length > 1 ? `\n\nColours: ${draft.colours.join(', ')}.` : '');
                // Colours named in the post go into the colours step (a series can be built from them);
                // "Find the colours in the photos" then matches each to its picture.
                if (!this.isProduct && draft.colours?.length && !f.colours.length) f.colours = draft.colours.slice(0, 12).map((name) => ({ name, photo: null }));
                if (draft.reference) f.reference = draft.reference;
                // The reader's rough weight for one piece — shown as an estimate to check, never over a figure already typed.
                if (draft.weight && !f.weight) { f.weight = draft.weight; this.weightNote = `AI estimate: about ${draft.weight} kg a piece. Check it against the supplier's figure if you have one.`; }
                if (draft.catalogue_ids?.length) f.catalogue_ids = draft.catalogue_ids;
                if (this.isProduct) {
                    // Bought one at a time, so the single-piece price is what we pay;
                    // their whole-run price is kept as the reference instead.
                    const one = draft.single_price ?? draft.cost;
                    if (one != null) f.cost = one;
                    f.single_price = draft.single_price != null && draft.cost != null ? draft.cost : '';
                } else {
                    if (draft.cost != null) f.cost = draft.cost;
                    if (draft.single_price != null) f.single_price = draft.single_price;
                }
                if (draft.supplier?.name) f.supplier = { ...f.supplier, ...draft.supplier, link: draft.supplier.link || f.supplier.link };
                if (draft.origin) f.origin = draft.origin;
                if (draft.size_runs?.length) {
                    // A product has one list of sizes: every size any run offered.
                    f.size_runs = this.isProduct ? [[...new Set(draft.size_runs.flat())]] : draft.size_runs;
                    this.sizeDraft = f.size_runs.map(() => '');
                }
                const notes = [];
                if (draft.currency && draft.currency !== 'USD') notes.push(`Prices were in ${draft.currency} — convert the cost to US dollars.`);
                if (draft.note) notes.push(draft.note);
                this.readNote = notes.join(' ');
                toast('Filled from the post — check each step, then add the photos');
                this.pasteTarget = 'photos';
            } catch (e) {
                toast(e?.payload?.error || 'Could not read that picture.', { tone: 'error' });
            } finally { this.reading = false; this.$emit('ai'); }
        },

        // ── Sizes ───────────────────────────────────────────────────────
        /** Typing "46 48 50" or "38-40-42" and Enter adds each size. */
        addSizes(r) {
            const raw = (this.sizeDraft[r] || '').trim();
            if (!raw) return;
            const parts = /^\d+-\d+M?$/i.test(raw) ? [raw] : raw.split(/[\s,;/]+|(?<=\d)-(?=\d)/).filter(Boolean);
            for (const p of parts) if (!this.form.size_runs[r].includes(p.toUpperCase())) this.form.size_runs[r].push(p.toUpperCase());
            this.sizeDraft[r] = '';
        },
        sizeKey(r, e) {
            if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); this.addSizes(r); }
            else if (e.key === 'Backspace' && !this.sizeDraft[r] && this.form.size_runs[r].length) this.form.size_runs[r].pop();
        },
        addRun() { this.form.size_runs.push([]); this.sizeDraft.push(''); },
        removeRun(r) { this.form.size_runs.splice(r, 1); this.sizeDraft.splice(r, 1); if (!this.form.size_runs.length) this.addRun(); },
        usePreset(p) { this.form.size_runs = p.runs.map((r) => [...r]); this.sizeDraft = p.runs.map(() => ''); },

        /** A new sub-category under a department, made here and chosen straight away. */
        async addCatalogue() {
            if (this.cat.saving || !this.cat.heading_id || this.cat.name.trim().length < 2) return;
            this.cat.saving = true;
            try {
                const r = await api.post('/api/admin/quick/catalogues', { heading_id: this.cat.heading_id, name: this.cat.name.trim() });
                this.opts.catalogues = r.catalogues;
                this.form.catalogue_ids = [r.catalogue.id];
                this.cat = { open: false, heading_id: '', name: '', saving: false };
                toast(`${r.catalogue.label} is ready`);
            } catch (e) {
                toast((e.payload?.errors && Object.values(e.payload.errors)[0]?.[0]) || 'Could not add that sub-category.', { tone: 'error' });
                this.cat.saving = false;
            }
        },
        pickSupplier(s) { this.form.supplier = { id: s.id, name: s.name, phone: s.phone || '', link: s.link || '' }; if (s.country) this.form.origin = s.country; },
        onSupplierName() {
            const m = this.supplierMatch;
            if (m) this.pickSupplier(m); else this.form.supplier.id = null;
        },

        // ── Save ────────────────────────────────────────────────────────
        async save(publish) {
            this.form.size_runs.forEach((_, r) => this.addSizes(r));
            if (publish && this.missing.length) { toast(`Still needed: ${this.missing.join(', ')}.`, { tone: 'error' }); return; }
            this.saving = true;
            try {
                const fd = new FormData();
                const f = this.form;
                for (const k of ['title', 'description', 'reference', 'cost', 'margin', 'fixed', 'single_price', 'origin', 'open_days', 'ai_cost', 'weight', 'ship_rate']) fd.append(k, f[k] ?? '');
                fd.append('supplier', JSON.stringify(f.supplier));
                if (this.seller && this.courierId) fd.append('courier_id', this.courierId);
                if (this.isProduct) {
                    const sizes = this.runs[0] || [];
                    fd.append('sizes', JSON.stringify(sizes));
                    fd.append('sourcing', f.sourcing);
                    const stock = {};
                    for (const sz of (sizes.length ? sizes : ['One Size'])) stock[sz] = Number(f.stock[sz]) || 0;
                    fd.append('stock', JSON.stringify(stock));
                } else {
                    fd.append('size_runs', JSON.stringify(this.runs));
                    const colours = this.form.colours.filter((c) => c.name.trim()).map((c) => {
                        const at = this.photos.findIndex((p) => p.url === c.photo);
                        return { name: c.name.trim(), photo: at >= 0 ? at : null };
                    });
                    if (colours.length) { fd.append('colours', JSON.stringify(colours)); fd.append('colour_mode', f.colour_mode); }
                }
                fd.append('catalogue_ids', JSON.stringify(f.catalogue_ids));
                fd.append('publish', publish ? '1' : '0');
                if (this.sellSingly) {
                    fd.append('single_too', '1');
                    fd.append('single_margin', this.singleMargin);
                    fd.append('single_fixed', this.singleFixed);
                }
                // New pictures are uploaded; ones the piece already has (an edit) or that are being
                // copied from another piece (a duplicate) are named by their address, in the form's order.
                const order = []; let uploads = 0;
                for (const p of this.photos) {
                    if (p.file) { fd.append('images[]', await resizeImage(p.file, { max: 1600, quality: 0.86 }), 'photo.jpg'); order.push({ file: uploads++ }); }
                    else order.push({ url: p.url });
                }
                if (this.editing || order.some((o) => o.url)) fd.append('photo_order', JSON.stringify(order));
                const r = await api.post(this.editing ? `${this.api}/edit/${this.editId}` : `${this.api}/${this.isProduct ? 'products' : 'series'}`, fd);
                if (this.editing) {
                    if (this.video) toast('Saved — now uploading the video, keep this page open…');
                    await this.attachVideo(r.product_id);
                    if (r.single && this.video) await this.attachVideo(r.single.product_id);
                    toast(r.published ? `Published — ${r.codes.length === 1 ? 'series ' + r.codes[0] : r.codes.length + ' series'} open at ${this.money(r.price / 100)} a piece` : r.codes?.length ? `Saved — ${r.codes.length} new series opened for the new colour${r.codes.length === 1 ? '' : 's'}` : 'Changes saved');
                    this.$emit('saved', { ...r, publish: true, edited: true });
                    return;
                }
                if (this.video) toast('Saved — now uploading the video, keep this page open…');
                await this.attachVideo(r.product_id);
                // The single-sale twin is the same piece: it shows the same clip.
                if (r.single) { await this.attachVideo(r.single.product_id); toast(`Also on sale singly at ${this.money(r.single.price / 100)}`); }
                toast(publish ? `Published — selling at ${this.money(r.price / 100)} a piece` : this.isProduct ? 'Saved as a draft — publish it from the table when ready' : 'Saved as a draft — launch it from Series when ready');
                this.$emit('saved', { ...r, publish });
            } catch (e) {
                const p = e?.payload || {};
                toast(p.error || Object.values(p.errors || {})[0]?.[0] || p.message || 'Could not save that.', { tone: 'error' });
            } finally { this.saving = false; }
        },
    },
};
</script>

<template>
    <div class="grid lg:grid-cols-[minmax(0,1fr)_320px] gap-y-6 gap-x-0 lg:gap-x-6 items-start">
        <div class="space-y-4 min-w-0 scroll-mt-32">
            <!-- The steps: free to jump between, each ticked once it has what it needs. -->
            <nav v-if="stepper" aria-label="Steps" class="bg-white border border-zinc-200">
                <ol class="scroll-strip">
                    <li v-for="(st, i) in steps" :key="st.id" class="flex-1 min-w-max">
                        <button type="button" @click="go(i)" :aria-current="step === i ? 'step' : null"
                            :class="['w-full min-h-11 px-3 py-2.5 text-xs inline-flex items-center justify-center gap-2 border-b-2 whitespace-nowrap', step === i ? 'border-gold text-gold-dark font-semibold' : 'border-transparent text-zinc-500 hover:text-zinc-800']">
                            <span :class="['w-5 h-5 rounded-full inline-flex items-center justify-center text-[11px] shrink-0', stepDone(i) && step !== i ? 'bg-emerald-600 text-white' : step === i ? 'bg-gold text-white' : 'bg-zinc-200 text-zinc-600']">
                                <Check v-if="stepDone(i) && step !== i" class="w-3 h-3" /><template v-else>{{ i + 1 }}</template>
                            </span>
                            {{ st.name }}
                        </button>
                    </li>
                </ol>
            </nav>
            <p v-if="seller" v-show="on('start')" class="border border-gold/40 bg-gold/5 px-4 py-3 text-sm text-zinc-700">
                This piece is yours: it shows in your shop only, BLESSLUXE sells it through its checkout, and the whole price is paid out to you.
                Everything here can be typed in by hand for free. <template v-if="aiPrice">The AI helpers — reading a post, finding colours, estimating weight — cost <strong>{{ aiPrice }}</strong> each{{ aiNote ? '' : ' from your store credit' }}.</template>
                <strong v-if="aiNote" class="font-medium text-gold-dark"> {{ aiNote }}</strong>
            </p>
            <!-- 0. Read a post -->
            <section
                v-show="on('start')"
                :class="['border-2 border-dashed p-5 transition-colors', pasteTarget === 'shots' ? 'border-gold bg-gold/5' : 'border-zinc-300 bg-white']"
                @click="pasteTarget = 'shots'"
                @dragover.prevent="pasteTarget = 'shots'"
                @drop.prevent="onDrop('shots', $event)"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold inline-flex items-center gap-2"><Sparkles class="w-4 h-4 text-gold" /> Fill it from a post</p>
                        <p class="text-xs text-zinc-500 mt-1 max-w-xl">Screenshot the Telegram or WhatsApp post — the pictures <em>and</em> the caption with the prices and sizes — then paste it here (Ctrl/⌘+V), drop it, or choose it. Up to 4 screenshots.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <label class="inline-flex items-center gap-1.5 border border-zinc-300 bg-white px-3 py-2 text-xs cursor-pointer hover:border-zinc-500">
                            <Upload class="w-4 h-4" /> Choose
                            <input type="file" multiple accept="image/*" class="hidden" @change="onPick('shots', $event)" />
                        </label>
                        <button @click.stop="read" :disabled="!shots.length || reading || !opts.reader" class="inline-flex items-center gap-1.5 bg-black text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase disabled:opacity-40">
                            <Sparkles :class="['w-4 h-4', reading && 'animate-pulse']" /> {{ reading ? 'Reading…' : 'Read with AI' }}
                        </button>
                    </div>
                </div>
                <div v-if="shots.length" class="flex flex-wrap gap-2 mt-4">
                    <div v-for="(s, i) in shots" :key="s.url" class="relative w-20 h-24 border border-zinc-200 bg-zinc-100">
                        <img :src="s.url" alt="" class="w-full h-full object-cover object-top" />
                        <button @click.stop="removeFrom(shots, i)" class="absolute -top-2 -right-2 w-6 h-6 rounded-full bg-black text-white inline-flex items-center justify-center" aria-label="Remove screenshot"><X class="w-3.5 h-3.5" /></button>
                    </div>
                    <button @click.stop="useShotsAsPhotos" class="self-end text-xs text-zinc-500 underline hover:text-black">Use these as the photos too</button>
                </div>
                <p v-if="!opts.reader" class="text-xs text-amber-700 mt-3">{{ seller ? 'The AI reader is not available at the moment. Fill the steps in by hand.' : "The AI reader isn't set up on this server (no GOOGLE_AI_API_KEY). Fill the steps by hand." }}</p>
                <p v-if="lastReadCost != null && !seller" class="text-xs text-zinc-500 mt-3">
                    This read cost <strong class="text-zinc-700">{{ aiMoney(lastReadCost) }}</strong><template v-if="form.ai_cost > lastReadCost"> · {{ aiMoney(form.ai_cost) }} for this series so far</template>
                    — included in the totals on the right.
                </p>
                <p v-if="readNote" class="text-xs text-amber-800 bg-amber-50 border border-amber-200 px-3 py-2 mt-3">{{ readNote }}</p>
            </section>

            <!-- 1. Name and description -->
            <section v-show="on('start')" class="bg-white border border-zinc-200 p-5">
                <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-3"><template v-if="!stepper"><span class="text-gold font-semibold">1</span> · </template>Name and description</h3>
                <div class="grid sm:grid-cols-2 gap-3">
                    <label class="sm:col-span-2 flex flex-col gap-1">
                        <span class="text-xs text-zinc-600">Name shoppers see</span>
                        <input v-model="form.title" maxlength="120" placeholder="e.g. Three-Piece Check Suit" class="border border-zinc-300 px-3 py-2 text-sm" />
                    </label>
                    <label class="sm:col-span-2 flex flex-col gap-1">
                        <span class="text-xs text-zinc-600">Description</span>
                        <textarea v-model="form.description" rows="4" maxlength="3000" class="border border-zinc-300 px-3 py-2 text-sm"></textarea>
                    </label>
                    <div class="flex flex-col gap-1">
                        <label for="quick-where" class="text-xs text-zinc-600">Where it goes in the shop</label>
                        <select id="quick-where" :value="form.catalogue_ids[0] || ''" @change="form.catalogue_ids = $event.target.value ? [$event.target.value] : []" class="border border-zinc-300 px-3 py-2 text-sm bg-white">
                            <option value="">— Choose —</option>
                            <option v-for="c in opts.catalogues" :key="c.id" :value="c.id">{{ c.label }}</option>
                        </select>
                        <button v-if="!cat.open && !seller" type="button" @click="cat.open = true" class="self-start text-xs text-gold-dark underline hover:text-black">+ New sub-category</button>
                        <div v-else class="border border-zinc-200 bg-zinc-50 p-2 flex flex-col gap-2">
                            <select v-model="cat.heading_id" class="border border-zinc-300 px-2 py-2 text-sm bg-white" aria-label="Department">
                                <option value="">Department…</option>
                                <option v-for="h in opts.headings" :key="h.id" :value="h.id">{{ h.name }}</option>
                            </select>
                            <input v-model="cat.name" @keydown.enter.prevent="addCatalogue" maxlength="60" placeholder="e.g. Tracksuits" class="border border-zinc-300 px-2 py-2 text-sm" aria-label="Sub-category name" />
                            <div class="flex items-center gap-3">
                                <button type="button" @click="addCatalogue" :disabled="cat.saving || !cat.heading_id || cat.name.trim().length < 2" class="bg-black text-white px-3 py-2 text-xs tracking-widest uppercase disabled:opacity-40">{{ cat.saving ? 'Adding…' : 'Add' }}</button>
                                <button type="button" @click="cat.open = false" class="text-xs text-zinc-500 underline">Cancel</button>
                            </div>
                            <p class="text-[11px] text-zinc-500">It appears in the shop menu and as a filter on the Series page as soon as something open is filed in it.</p>
                        </div>
                    </div>
                    <label class="flex flex-col gap-1">
                        <span class="text-xs text-zinc-600">Supplier's code <span class="text-zinc-400">(optional)</span></span>
                        <input v-model="form.reference" maxlength="60" placeholder="e.g. 2095" class="border border-zinc-300 px-3 py-2 text-sm" />
                    </label>
                </div>
            </section>

            <!-- 2. Photos -->
            <section
                v-show="on('photos')"
                :class="['bg-white border p-5 transition-colors', pasteTarget === 'photos' ? 'border-gold' : 'border-zinc-200']"
                @click="pasteTarget = 'photos'"
                @dragover.prevent="pasteTarget = 'photos'"
                @drop.prevent="onDrop('photos', $event)"
            >
                <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1"><template v-if="!stepper"><span class="text-gold font-semibold">2</span> · </template>Photos</h3>
                <p class="text-xs text-zinc-500 mb-3">The first is the cover. Drop, paste or choose — up to 10. A supplier's logo or label on a photo? Press "Hide a logo" on it.</p>
                <PhotoCover v-if="covering" :photo="covering" :start="lastCover" @done="covered" @close="covering = null" />
                <div class="flex flex-wrap gap-3">
                    <div v-for="(p, i) in photos" :key="p.url" class="w-24">
                        <div class="relative aspect-[3/4] bg-zinc-100 border border-zinc-200 overflow-hidden">
                            <img :src="p.url" alt="" class="w-full h-full object-cover object-top" />
                            <span v-if="i === 0" class="absolute top-1 left-1 bg-black/70 text-white text-[9px] tracking-widest uppercase px-1.5 py-0.5">Cover</span>
                            <button class="absolute bottom-0 inset-x-0 bg-black/70 hover:bg-black text-white text-[10px] py-1.5" title="Cover a supplier's logo, label or price on this photo" @click.stop="covering = p">Hide a logo</button>
                        </div>
                        <div class="flex justify-between mt-1 text-zinc-500">
                            <button :disabled="i === 0" @click.stop="move(photos, i, -1)" class="w-8 h-8 inline-flex items-center justify-center hover:text-black disabled:opacity-30" aria-label="Earlier"><ArrowLeft class="w-4 h-4" /></button>
                            <button @click.stop="removeFrom(photos, i)" class="w-8 h-8 inline-flex items-center justify-center hover:text-red-600" aria-label="Remove"><X class="w-4 h-4" /></button>
                            <button :disabled="i === photos.length - 1" @click.stop="move(photos, i, 1)" class="w-8 h-8 inline-flex items-center justify-center hover:text-black disabled:opacity-30" aria-label="Later"><ArrowRight class="w-4 h-4" /></button>
                        </div>
                    </div>
                    <label v-if="photos.length < 10" class="w-24 aspect-[3/4] border-2 border-dashed border-zinc-300 flex flex-col items-center justify-center gap-1 text-xs text-zinc-500 cursor-pointer hover:border-zinc-500 hover:text-black">
                        <Upload class="w-5 h-5" /> Add
                        <input type="file" multiple accept="image/*" class="hidden" @change="onPick('photos', $event)" />
                    </label>
                </div>

                <!-- The piece's video: one clip or a YouTube link, optional -->
                <div v-if="!seller" class="mt-5 pt-4 border-t border-zinc-100">
                    <p class="text-xs text-zinc-600 mb-2"><span class="font-medium text-zinc-800">Video</span> (optional) — drop, paste or choose the supplier's clip, or paste a YouTube link. It plays on the product page and when a shopper hovers the card.</p>
                    <div class="flex flex-wrap items-start gap-3">
                        <div v-if="video" class="w-24">
                            <video :src="video.url" muted playsinline preload="metadata" controls class="w-24 aspect-[3/4] object-cover bg-black"></video>
                            <button class="mt-1 text-xs text-zinc-500 hover:text-red-600 flex items-center gap-1" @click.stop="dropVideo"><X class="w-3.5 h-3.5" /> Remove · {{ mb(video.file.size) || 1 }} MB</button>
                        </div>
                        <label v-else class="w-24 aspect-[3/4] border-2 border-dashed border-zinc-300 flex flex-col items-center justify-center gap-1 text-xs text-zinc-500 cursor-pointer hover:border-zinc-500 hover:text-black">
                            <Video class="w-5 h-5" /> Add clip
                            <input type="file" accept="video/mp4,video/webm,video/quicktime" class="hidden" @change="onPickVideo" />
                        </label>
                        <div v-if="!video" class="flex-1 min-w-[220px]">
                            <input v-model="videoLink" type="url" placeholder="…or a YouTube link" class="w-full sm:w-80 border border-zinc-300 px-3 py-2 text-sm" @click.stop />
                            <p class="text-[11px] text-zinc-500 mt-1">MP4, MOV or WebM, up to {{ mb(opts.video_max_bytes || 104857600) }} MB.</p>
                        </div>
                    </div>
                    <p v-if="videoNote" class="text-xs text-red-700 mt-2">{{ videoNote }}</p>
                </div>
            </section>

            <!-- Colours: series only. Suppliers sell a run in one colour, or in any mix. -->
            <section v-if="!isProduct" v-show="on('photos')" class="bg-white border border-zinc-200 p-5">
                <div class="flex flex-wrap items-start justify-between gap-3 mb-1">
                    <h3 class="text-xs tracking-widest uppercase text-zinc-500">Colours <span class="normal-case tracking-normal text-zinc-400">(optional — leave empty if it comes in one colour)</span></h3>
                    <button v-if="opts.reader" class="border border-zinc-300 px-3 py-1.5 text-xs flex items-center gap-1.5 hover:border-zinc-500 disabled:opacity-40" :disabled="!photos.length || findingColours" @click="findColours">
                        <Sparkles class="w-3.5 h-3.5 text-gold" /> {{ findingColours ? 'Looking at the photos…' : 'Find the colours in the photos' }}
                    </button>
                </div>
                <p class="text-xs text-zinc-500 mb-3">The colour a buyer gets is written on their order and on the supplier's list. Tap a colour's picture to change which photo shows it.</p>
                <p v-if="colourNote" class="text-xs text-zinc-700 bg-zinc-50 border border-zinc-200 px-3 py-2 mb-3">{{ colourNote }}</p>

                <div class="flex flex-wrap gap-3">
                    <div v-for="(c, i) in form.colours" :key="i" class="w-28">
                        <button class="block w-28 aspect-[3/4] bg-zinc-100 border border-zinc-200 overflow-hidden text-[11px] text-zinc-500" :title="photos.length ? 'Tap to choose which photo shows this colour' : 'Add photos first'" @click="nextPhoto(c)">
                            <img v-if="c.photo" :src="c.photo" alt="" class="w-full h-full object-cover object-top" />
                            <span v-else class="flex items-center justify-center h-full px-2 text-center">No picture — tap to choose</span>
                        </button>
                        <div class="flex items-center gap-1 mt-1">
                            <input v-model="c.name" type="text" maxlength="30" placeholder="Colour" class="min-w-0 flex-1 border border-zinc-300 px-2 py-1.5 text-sm" />
                            <button class="w-8 h-8 inline-flex items-center justify-center text-zinc-500 hover:text-red-600" :aria-label="`Remove ${c.name || 'this colour'}`" @click="form.colours.splice(i, 1)"><X class="w-4 h-4" /></button>
                        </div>
                    </div>
                    <button v-if="form.colours.length < 12" class="w-28 aspect-[3/4] border-2 border-dashed border-zinc-300 flex flex-col items-center justify-center gap-1 text-xs text-zinc-500 hover:border-zinc-500 hover:text-black" @click="addColour">
                        <Plus class="w-5 h-5" /> Add a colour
                    </button>
                </div>

                <div v-if="colourNames.length" class="mt-4 pt-4 border-t border-zinc-100">
                    <p v-if="editing && source?.series?.length" class="text-xs text-zinc-600">
                        <template v-if="source.has_colours && form.colour_mode === 'series'">Each colour here is its own series. A colour you add opens a new series for it; to stop one, cancel that series from the table.</template>
                        <template v-else>Buyers choose their colour on the series. Add any you forgot — they can be picked straight away. A colour can only be taken off while nobody holds or has paid for a size in it.</template>
                    </p>
                    <p v-else class="text-xs text-zinc-600 mb-2">How should the colours be sold?</p>
                    <div v-if="!(editing && source?.series?.length)" class="grid sm:grid-cols-2 gap-2">
                        <button :class="['px-3 py-2.5 text-left border', form.colour_mode === 'pick' ? 'border-gold bg-gold/10' : 'border-zinc-300 hover:border-zinc-500']" @click="form.colour_mode = 'pick'">
                            <span class="block text-sm font-medium">One series — buyers choose their colour</span>
                            <span class="block text-xs text-zinc-500 mt-0.5">The usual way. Everyone joins the same series and picks a colour with their size. It ships when all the sizes are paid, whatever colours were chosen.</span>
                        </button>
                        <button :class="['px-3 py-2.5 text-left border', form.colour_mode === 'series' ? 'border-gold bg-gold/10' : 'border-zinc-300 hover:border-zinc-500']" @click="form.colour_mode = 'series'">
                            <span class="block text-sm font-medium">A separate series for each colour</span>
                            <span class="block text-xs text-zinc-500 mt-0.5">Only when the supplier insists a whole run is ONE colour. Each colour then fills and ships on its own.</span>
                        </button>
                    </div>
                    <p v-if="!(editing && source?.series?.length)" class="text-xs text-zinc-600 mt-2">
                        <template v-if="form.colour_mode === 'series'">This will make <strong>{{ seriesCount || colourNames.length }} series</strong>: {{ colourNames.join(', ') }}<template v-if="runs.length > 1">, each in {{ runs.length }} size runs</template>.</template>
                        <template v-else>This will make <strong>{{ seriesCount || 1 }} series</strong>{{ runs.length > 1 ? ' (one per size run)' : '' }}. Buyers will choose from: {{ colourNames.join(', ') }}.</template>
                    </p>
                </div>
            </section>

            <!-- 3 + 4. Cost and margin -->
            <section v-show="on('price')" class="bg-white border border-zinc-200 p-5 grid sm:grid-cols-2 gap-x-6 gap-y-5">
                <div>
                    <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-3"><template v-if="!stepper"><span class="text-gold font-semibold">3</span> · </template>Cost price</h3>
                    <label class="flex flex-col gap-1 mb-3">
                        <span class="text-xs text-zinc-600">{{ isProduct ? 'Price per piece' : 'Series price per piece' }} ({{ seller ? 'what you pay for it' : 'what we pay' }}) · USD</span>
                        <input v-model="form.cost" type="number" min="0" step="0.01" inputmode="decimal" placeholder="60" class="border border-zinc-300 px-3 py-2 text-sm" />
                    </label>
                    <label class="flex flex-col gap-1">
                        <span class="text-xs text-zinc-600">{{ isProduct ? 'Their whole-run (series) price' : 'Their single-piece price' }} <span class="text-zinc-400">(for reference)</span></span>
                        <input v-model="form.single_price" type="number" min="0" step="0.01" inputmode="decimal" placeholder="85" class="border border-zinc-300 px-3 py-2 text-sm" />
                    </label>
                </div>
                <div>
                    <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-3"><template v-if="!stepper"><span class="text-gold font-semibold">4</span> · </template>Profit</h3>
                    <div class="flex flex-wrap items-end gap-3 mb-2">
                        <label class="flex flex-col gap-1">
                            <span class="text-xs text-zinc-600">Percentage on cost</span>
                            <span class="flex items-center gap-1.5">
                                <input v-model.number="form.margin" type="number" min="0" max="500" class="border border-zinc-300 px-3 py-2 text-sm w-20" />
                                <span class="text-sm text-zinc-500">%</span>
                            </span>
                        </label>
                        <span class="text-sm text-zinc-400 pb-2">+</span>
                        <label class="flex flex-col gap-1">
                            <span class="text-xs text-zinc-600">Fixed profit a piece</span>
                            <span class="flex items-center gap-1.5">
                                <span class="text-sm text-zinc-500">$</span>
                                <input v-model="form.fixed" type="number" min="0" step="0.5" inputmode="decimal" placeholder="0" class="border border-zinc-300 px-3 py-2 text-sm w-24" />
                            </span>
                        </label>
                    </div>
                    <p class="text-xs text-zinc-500 mb-2">Use either or both — set the % to 0 for a fixed amount only.</p>
                    <div class="flex flex-wrap gap-1.5 mb-3">
                        <button v-for="m in [25, 30, 40, 50, 60, 80]" :key="m" @click="form.margin = m" :class="['px-2.5 py-1 text-xs border', form.margin === m ? 'border-gold bg-gold/10 text-gold-dark' : 'border-zinc-300 hover:border-zinc-500']">{{ m }}%</button>
                    </div>
                    <!-- Shipping: weight × the transporter's rate, added at checkout with no markup. Not in the price shown. -->
                    <div class="border border-zinc-200 bg-zinc-50 p-3 mb-3">
                        <p class="text-xs font-semibold text-zinc-700 mb-2">Shipping, added at checkout</p>
                        <div class="flex flex-wrap items-end gap-3">
                            <label class="text-xs text-zinc-600">One piece weighs
                                <span class="flex items-center gap-1 mt-1"><input v-model="form.weight" type="number" min="0" max="50" step="0.05" inputmode="decimal" placeholder="1.5" class="w-20 border border-zinc-300 bg-white px-3 py-2 text-sm" @input="form.run_weight = ''; weightNote = ''" /> kg</span>
                            </label>
                            <label v-if="!isProduct && runSize > 1" class="text-xs text-zinc-600">or the whole run of {{ runSize }} weighs
                                <span class="flex items-center gap-1 mt-1"><input v-model="form.run_weight" type="number" min="0" step="0.1" inputmode="decimal" placeholder="6" class="w-20 border border-zinc-300 bg-white px-3 py-2 text-sm"
                                    @input="form.weight = parseFloat(form.run_weight) > 0 ? Math.round(parseFloat(form.run_weight) / runSize * 1000) / 1000 : ''; weightNote = ''" /> kg</span>
                            </label>
                            <label class="text-xs text-zinc-600">Shipping a kilo
                                <span class="flex items-center gap-1 mt-1">$ <input v-model="form.ship_rate" type="number" min="0" max="500" step="0.5" inputmode="decimal" class="w-20 border border-zinc-300 bg-white px-3 py-2 text-sm" /></span>
                            </label>
                            <button v-if="opts.reader" type="button" class="border border-zinc-300 bg-white px-3 py-2 text-xs flex items-center gap-1.5 hover:border-zinc-500 disabled:opacity-40" :disabled="weighing || !form.title.trim()" :title="form.title.trim() ? 'A rough weight from the name, description and first photo' : 'Give the piece a name first'" @click="estimateWeight">
                                <Sparkles class="w-3.5 h-3.5" /> {{ weighing ? 'Estimating…' : 'Estimate the weight with AI' }}
                            </button>
                        </div>
                        <p v-if="weightNote" class="text-xs text-zinc-600 mt-2">{{ weightNote }}</p>
                        <p v-if="shipping && !isProduct && runSize > 1" class="text-xs text-zinc-700 mt-2">
                            The run of {{ runSize }} weighs about {{ Math.round((parseFloat(form.weight) || 0) * runSize * 100) / 100 }} kg and costs {{ money(shipping * runSize) }} to bring in — shared equally, <strong>{{ money(shipping) }} on each size</strong>, added at checkout with no profit on it.
                        </p>
                        <p v-else-if="shipping" class="text-xs text-zinc-700 mt-2">{{ money(shipping) }} a piece, added at checkout with no profit on it.</p>
                        <p v-else class="text-xs text-amber-800 mt-2">With no weight, nothing is added at checkout — the page will tell the buyer shipping is paid on collection.</p>
                    </div>
                    <p v-if="cost" class="text-sm">Sells at <strong class="text-lg">{{ money(price) }}</strong> <span class="text-zinc-500">· {{ money(profit) }} profit a piece<template v-if="shipping"> · + {{ money(shipping) }} shipping at checkout</template></span></p>
                    <p v-if="profitParts" class="text-xs text-zinc-500 mt-0.5">{{ profitParts }}</p>
                    <p v-if="cost && single_price_note && !isProduct" class="text-xs text-zinc-500 mt-1">{{ single_price_note }}</p>
                </div>

                <!-- Their single-piece price is filled in: also sell it one at a time -->
                <div v-if="!isProduct && singleCost" class="sm:col-span-2 border-t border-zinc-100 pt-4">
                    <label class="flex items-start gap-3 cursor-pointer">
                        <input v-model="form.single_too" type="checkbox" class="mt-1 w-4 h-4" :disabled="editing && source?.has_twin" />
                        <span>
                            <span class="text-sm font-medium">Also sell it singly</span>
                            <span class="block text-xs text-zinc-500">For the shopper who won't wait for a series: the same piece as its own product, bought one at a time and imported to order. The series page offers it, and its page offers the series.</span>
                        </span>
                    </label>
                    <div v-if="form.single_too" class="mt-3 flex flex-wrap items-end gap-x-4 gap-y-2">
                        <label class="text-xs text-zinc-600">Percentage on their single price
                            <span class="flex items-center gap-1 mt-1"><input v-model="form.single_margin" type="number" min="0" max="500" :placeholder="String(Number(form.margin) || 0)" class="w-20 border border-zinc-300 px-3 py-2 text-sm" /> %</span>
                        </label>
                        <label class="text-xs text-zinc-600">Fixed profit a piece
                            <span class="flex items-center gap-1 mt-1">$ <input v-model="form.single_fixed" type="number" min="0" step="0.01" :placeholder="String(fixed || 0)" class="w-24 border border-zinc-300 px-3 py-2 text-sm" /></span>
                        </label>
                        <p class="text-sm pb-2">Sells singly at <strong class="text-lg">{{ money(singlePrice) }}</strong> <span class="text-zinc-500">· {{ money(singlePrice - singleCost) }} profit a piece</span></p>
                    </div>
                    <p v-if="form.single_too && price && singlePrice <= price" class="text-xs text-red-700 mt-2">That is not more than the series price of {{ money(price) }} — nobody would join the series. Check the two prices.</p>
                    <p v-else-if="form.single_too" class="text-xs text-zinc-500 mt-2">Left empty, the markup is the same as the series'. A shopper saves {{ money(singlePrice - price) }} by joining the series.</p>
                </div>
            </section>

            <!-- 5 + 6. Supplier and where from -->
            <section v-show="on('supply')" class="bg-white border border-zinc-200 p-5 grid sm:grid-cols-2 gap-x-6 gap-y-5">
                <div>
                    <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-3"><template v-if="!stepper"><span class="text-gold font-semibold">5</span> · </template>Supplier</h3>
                    <label class="flex flex-col gap-1 mb-3">
                        <span class="text-xs text-zinc-600">Name <span v-if="supplierMatch" class="text-emerald-700">· already on file</span><span v-else-if="form.supplier.name" class="text-zinc-400">· new — will be saved</span></span>
                        <input v-model="form.supplier.name" @change="onSupplierName" list="quick-suppliers" maxlength="120" placeholder="e.g. Mario casas mens wear" class="border border-zinc-300 px-3 py-2 text-sm" />
                        <datalist id="quick-suppliers"><option v-for="s in opts.suppliers" :key="s.id" :value="s.name" /></datalist>
                    </label>
                    <div class="grid grid-cols-2 gap-2">
                        <input v-model="form.supplier.phone" maxlength="40" placeholder="Phone / WhatsApp" class="border border-zinc-300 px-3 py-2 text-sm min-w-0" />
                        <input v-model="form.supplier.link" maxlength="300" placeholder="Channel or group link" class="border border-zinc-300 px-3 py-2 text-sm min-w-0" />
                    </div>
                    <template v-if="seller">
                        <label class="flex flex-col gap-1 mt-3">
                            <span class="text-xs text-zinc-600">Courier you prefer for this piece</span>
                            <select v-model="courierId" class="border border-zinc-300 px-3 py-2 text-sm bg-white">
                                <option value="">— No preference —</option>
                                <option v-for="c in opts.couriers || []" :key="c.id" :value="c.id">{{ c.name }}</option>
                            </select>
                        </label>
                        <p class="text-[11px] text-zinc-500 mt-2">You order from and pay your supplier yourself. For an import, BLESSLUXE pays the courier from the shipping the buyer paid at checkout.</p>
                    </template>
                </div>
                <div>
                    <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-3"><template v-if="!stepper"><span class="text-gold font-semibold">6</span> · </template>Ships from</h3>
                    <div class="flex flex-wrap gap-2">
                        <button v-for="o in opts.origins" :key="o.code" @click="form.origin = o.code" :class="['px-3 py-2 text-sm border', form.origin === o.code ? 'border-gold bg-gold/10 text-gold-dark font-medium' : 'border-zinc-300 hover:border-zinc-500']">{{ o.label }}</button>
                    </div>
                </div>
            </section>

            <!-- 7. Sizes — fixed once a series exists: a size someone may be holding can't quietly change. -->
            <section v-if="!isProduct && editing && !draftEdit" v-show="on('supply')" class="bg-white border border-zinc-200 p-5">
                <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1"><template v-if="!stepper"><span class="text-gold font-semibold">7</span> · </template>Sizes</h3>
                <p class="text-xs text-zinc-500 mb-3">The sizes of a series can't be changed here once it exists — someone may already hold one. For a different size run, go back and duplicate this series.</p>
                <p v-for="(run, r) in form.size_runs" :key="r" class="text-sm mb-1"><span v-if="form.size_runs.length > 1" class="text-xs text-zinc-500 mr-2">Run {{ r + 1 }}</span>{{ run.join(' · ') }}</p>
                <ul v-if="source?.series?.length" class="mt-3 pt-3 border-t border-zinc-100 text-xs text-zinc-600 space-y-1">
                    <li v-for="s in source.series" :key="s.code">{{ s.title }} — {{ s.status }}, {{ s.paid }} of {{ s.slots }} paid</li>
                </ul>
            </section>

            <!-- 7. Sizes -->
            <section v-else-if="!isProduct" v-show="on('supply')" class="bg-white border border-zinc-200 p-5">
                <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1"><template v-if="!stepper"><span class="text-gold font-semibold">7</span> · </template>Sizes</h3>
                <p class="text-xs text-zinc-500 mb-3">One size run = one series: a buyer takes each size. Type sizes and press Enter ("46 48 50" adds three). A post with two runs ("38–44 and 44–50") becomes two series.</p>
                <div class="flex flex-wrap gap-1.5 mb-4">
                    <button v-for="p in presets" :key="p.label" @click="usePreset(p)" class="px-2.5 py-1 text-xs border border-zinc-300 hover:border-zinc-500">{{ p.label }}</button>
                </div>
                <div v-for="(run, r) in form.size_runs" :key="r" class="flex items-start gap-2 mb-2">
                    <span v-if="form.size_runs.length > 1" class="text-xs text-zinc-500 pt-2.5 w-12 flex-shrink-0">Run {{ r + 1 }}</span>
                    <div class="flex-1 min-w-0 flex flex-wrap items-center gap-1.5 border border-zinc-300 px-2 py-1.5 focus-within:border-zinc-500">
                        <span v-for="(s, k) in run" :key="s" class="inline-flex items-center gap-1 bg-zinc-100 px-2 py-1 text-sm font-medium">
                            {{ s }} <button @click="run.splice(k, 1)" class="text-zinc-400 hover:text-red-600" :aria-label="`Remove ${s}`"><X class="w-3 h-3" /></button>
                        </span>
                        <input v-model="sizeDraft[r]" @keydown="sizeKey(r, $event)" @blur="addSizes(r)" placeholder="Add sizes…" class="flex-1 min-w-[6rem] px-1 py-1 text-sm outline-none" />
                    </div>
                    <button @click="removeRun(r)" class="w-10 h-10 inline-flex items-center justify-center text-zinc-400 hover:text-red-600 flex-shrink-0" aria-label="Remove this run"><X class="w-4 h-4" /></button>
                </div>
                <button @click="addRun" class="inline-flex items-center gap-1 text-xs text-zinc-600 hover:text-black mt-1"><Plus class="w-3.5 h-3.5" /> Another size run</button>
            </section>

            <!-- 7. Sizes and stock (products) -->
            <section v-else v-show="on('supply')" class="bg-white border border-zinc-200 p-5">
                <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-3"><template v-if="!stepper"><span class="text-gold font-semibold">7</span> · </template>Sizes and stock</h3>
                <div class="flex flex-wrap gap-2 mb-4">
                    <button @click="form.sourcing = 'local'" :class="['px-3 py-2 text-sm border text-left', form.sourcing === 'local' ? 'border-gold bg-gold/10' : 'border-zinc-300 hover:border-zinc-500']">
                        <span class="font-medium">In stock here</span><span class="block text-xs text-zinc-500">Counted per size · "Ready in a day"</span>
                    </button>
                    <button @click="form.sourcing = 'import'" :class="['px-3 py-2 text-sm border text-left', form.sourcing === 'import' ? 'border-gold bg-gold/10' : 'border-zinc-300 hover:border-zinc-500']">
                        <span class="font-medium">Import to order</span><span class="block text-xs text-zinc-500">No stock kept · "About 7 days"</span>
                    </button>
                </div>
                <div class="flex flex-wrap gap-1.5 mb-3">
                    <button v-for="p in presets.filter((p) => p.runs.length === 1)" :key="p.label" @click="usePreset(p)" class="px-2.5 py-1 text-xs border border-zinc-300 hover:border-zinc-500">{{ p.label }}</button>
                </div>
                <div class="flex flex-wrap items-center gap-1.5 border border-zinc-300 px-2 py-1.5 focus-within:border-zinc-500 mb-3">
                    <span v-for="(s, k) in form.size_runs[0]" :key="s" class="inline-flex items-center gap-1 bg-zinc-100 px-2 py-1 text-sm font-medium">
                        {{ s }} <button v-if="!keptSizes.includes(s)" @click="form.size_runs[0].splice(k, 1)" class="text-zinc-400 hover:text-red-600" :aria-label="`Remove ${s}`"><X class="w-3 h-3" /></button>
                    </span>
                    <input v-model="sizeDraft[0]" @keydown="sizeKey(0, $event)" @blur="addSizes(0)" placeholder="Add sizes… (none = One Size)" class="flex-1 min-w-[10rem] px-1 py-1 text-sm outline-none" />
                </div>
                <div v-if="form.sourcing === 'local'" class="flex flex-wrap gap-2">
                    <label v-for="sz in (form.size_runs[0].length ? form.size_runs[0] : ['One Size'])" :key="sz" class="flex flex-col items-center gap-1 w-20">
                        <span class="text-xs font-medium">{{ sz }}</span>
                        <input v-model.number="form.stock[sz]" type="number" min="0" inputmode="numeric" placeholder="0" class="border border-zinc-300 px-2 py-1.5 text-sm w-full text-center" :aria-label="`How many in ${sz}`" />
                    </label>
                    <p class="w-full text-xs text-zinc-500 mt-1">How many of each size are here now. A size at 0 shows as sold out.</p>
                </div>
            </section>

            <!-- Last step: what each step still needs, each a way back to it. -->
            <section v-if="stepper" v-show="on('check')" class="bg-white border border-zinc-200 p-5">
                <h3 class="text-xs tracking-widest uppercase text-zinc-500 mb-1">Check it over</h3>
                <p class="text-xs text-zinc-500 mb-3">{{ missing.length ? 'A few things are still needed before it can go on sale.' : 'Everything needed is here. Look it over, then publish.' }}</p>
                <ul class="divide-y divide-zinc-100">
                    <li v-for="(st, i) in steps.slice(0, -1)" :key="st.id">
                        <button type="button" @click="go(i)" class="w-full min-h-11 py-2.5 flex items-center gap-3 text-left text-sm hover:bg-zinc-50">
                            <span :class="['w-5 h-5 rounded-full inline-flex items-center justify-center shrink-0', st.needs ? 'bg-amber-100 text-amber-700 text-[11px]' : 'bg-emerald-600 text-white']"><Check v-if="!st.needs" class="w-3 h-3" /><template v-else>!</template></span>
                            <span class="flex-1 min-w-0">{{ st.name }}<span v-if="st.needs" class="block text-xs text-amber-700">Still needs {{ st.needs }}</span></span>
                            <span class="text-xs underline text-zinc-500 shrink-0">{{ st.needs ? 'Add it' : 'Change' }}</span>
                        </button>
                    </li>
                </ul>
            </section>

            <!-- Back and Next. Nothing is blocked — a step can be left and come back to. -->
            <div v-if="stepper" class="flex items-center gap-3">
                <button v-if="step > 0" type="button" @click="go(step - 1)" class="border border-zinc-300 bg-white px-4 min-h-11 text-xs tracking-widest uppercase inline-flex items-center gap-2 hover:border-zinc-500"><ArrowLeft class="w-4 h-4" /> Back</button>
                <p v-if="!lastStep && steps[step].needs" class="flex-1 text-xs text-amber-700 text-right">Still needs {{ steps[step].needs }}</p>
                <span v-else class="flex-1"></span>
                <button v-if="!lastStep" type="button" @click="go(step + 1)" class="bg-gold text-white px-6 min-h-11 text-xs font-semibold tracking-widest uppercase inline-flex items-center gap-2">Next <ArrowRight class="w-4 h-4" /></button>
            </div>
        </div>

        <!-- Summary: what's about to go live, and the two buttons. -->
        <aside :class="['bg-white border border-zinc-200 p-5 lg:sticky lg:top-6 space-y-4', stepper && !lastStep && 'hidden lg:block']">
            <div class="flex gap-3">
                <div class="w-20 aspect-[3/4] bg-zinc-100 border border-zinc-200 flex-shrink-0 overflow-hidden">
                    <img v-if="photos[0]" :src="photos[0].url" alt="" class="w-full h-full object-cover object-top" />
                </div>
                <div class="min-w-0">
                    <p class="text-sm font-semibold line-clamp-2">{{ form.title || `Untitled ${noun}` }}</p>
                    <p class="text-lg font-semibold text-gold-dark mt-1">{{ price ? money(price) : '—' }}</p>
                    <p class="text-xs text-zinc-500">{{ isProduct && form.sourcing === 'local' ? `In stock · ${units} piece${units === 1 ? '' : 's'}` : 'Imported · no stock kept' }}</p>
                </div>
            </div>
            <dl v-if="isProduct" class="text-xs space-y-1.5 border-t border-zinc-100 pt-3">
                <div class="flex justify-between"><dt class="text-zinc-500">Sizes</dt><dd>{{ runs[0]?.length || 'One Size' }}</dd></div>
                <div class="flex justify-between"><dt class="text-zinc-500">Profit a piece</dt><dd>{{ cost ? money(profit) : '—' }}</dd></div>
                <div v-if="shipping" class="flex justify-between"><dt class="text-zinc-500">Shipping at checkout</dt><dd>{{ money(shipping) }}</dd></div>
                <template v-if="form.sourcing === 'local' && units">
                    <div class="flex justify-between"><dt class="text-zinc-500">Stock at cost</dt><dd>{{ cost ? money(cost * units) : '—' }}</dd></div>
                    <div class="flex justify-between"><dt class="text-zinc-500">If it all sells</dt><dd>{{ price ? money(price * units) : '—' }}</dd></div>
                </template>
                <div v-if="form.ai_cost && !seller" class="flex justify-between"><dt class="text-zinc-500">AI reading</dt><dd>{{ aiMoney(form.ai_cost) }}</dd></div>
                <div v-if="form.sourcing === 'local' && units" class="flex justify-between font-semibold"><dt>Profit if it all sells</dt><dd class="text-emerald-700">{{ cost ? money(profit * units - (form.ai_cost || 0)) : '—' }}</dd></div>
            </dl>
            <dl v-else class="text-xs space-y-1.5 border-t border-zinc-100 pt-3">
                <div class="flex justify-between"><dt class="text-zinc-500">Series</dt><dd>{{ seriesCount || '—' }}</dd></div>
                <div class="flex justify-between"><dt class="text-zinc-500">Sizes to fill</dt><dd>{{ slots || '—' }}</dd></div>
                <div class="flex justify-between"><dt class="text-zinc-500">{{ seller ? 'You pay your supplier when all fill' : 'We pay when all fill' }}</dt><dd>{{ cost && slots ? money(cost * slots) : '—' }}</dd></div>
                <div v-if="shipping" class="flex justify-between"><dt class="text-zinc-500">Shipping, paid by the buyers at checkout</dt><dd>{{ slots ? money(shipping * slots) : '—' }}<span class="text-zinc-400"> · {{ money(shipping) }} each</span></dd></div>
                <div v-if="form.ai_cost && !seller" class="flex justify-between"><dt class="text-zinc-500">AI reading</dt><dd>{{ aiMoney(form.ai_cost) }}<span v-if="slots" class="text-zinc-400"> · {{ aiMoney(form.ai_cost / slots) }}/piece</span></dd></div>
                <div class="flex justify-between"><dt class="text-zinc-500">Shoppers pay</dt><dd>{{ price && slots ? money(price * slots) : '—' }}</dd></div>
                <div class="flex justify-between font-semibold"><dt>Profit when full</dt><dd class="text-emerald-700">{{ cost && slots ? money(profit * slots - (form.ai_cost || 0)) : '—' }}</dd></div>
            </dl>
            <label v-if="!isProduct && (!editing || draftEdit)" class="flex flex-col gap-1 border-t border-zinc-100 pt-3">
                <span class="text-xs text-zinc-600">Open for</span>
                <select v-model.number="form.open_days" class="border border-zinc-300 px-3 py-2 text-sm bg-white">
                    <option v-for="d in opts.open_days" :key="d" :value="d">{{ d }} days</option>
                    <option :value="0">No deadline</option>
                </select>
            </label>
            <p v-if="missing.length" class="text-xs text-zinc-500">Still needed: {{ missing.join(', ') }}.</p>
            <div v-if="draftEdit" class="flex flex-col gap-2">
                <p class="text-xs text-amber-800 bg-amber-50 border border-amber-200 px-2 py-1.5">A draft — not on the shop. Check the name, price and sizes, then publish.</p>
                <button @click="save(true)" :disabled="saving || loadingSource" class="bg-gold text-white px-5 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark disabled:opacity-50">
                    {{ saving ? 'Saving…' : seriesCount > 1 ? `Publish ${seriesCount} series` : 'Publish series' }}
                </button>
                <button @click="save(false)" :disabled="saving || loadingSource || !form.title.trim()" class="border border-zinc-300 px-5 py-2.5 text-xs font-semibold tracking-[0.2em] uppercase hover:border-zinc-500 disabled:opacity-40">Save, keep as draft</button>
                <router-link v-if="!seller" :to="`/admin/products/${editId}`" class="text-xs text-zinc-600 underline">Open the full product editor</router-link>
            </div>
            <div v-else-if="editing" class="flex flex-col gap-2">
                <button @click="save(false)" :disabled="saving || loadingSource || !form.title.trim()" class="bg-gold text-white px-5 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark disabled:opacity-50">
                    {{ saving ? 'Saving…' : 'Save changes' }}
                </button>
                <p class="text-xs text-zinc-500">A new price is what the next buyer pays; anyone who has paid keeps what they paid.</p>
                <router-link :to="`/admin/products/${editId}`" class="text-xs text-zinc-600 underline">Open the full product editor</router-link>
            </div>
 <p v-else-if="stepper && !lastStep" class="text-xs text-zinc-500 border-t border-zinc-100 pt-3">This is how it will look. Publish is on the last step.</p>
            <div v-else class="flex flex-col gap-2">
                <button @click="save(true)" :disabled="saving || loadingSource" class="bg-gold text-white px-5 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark disabled:opacity-50">
                    {{ saving ? 'Saving…' : isProduct ? 'Publish product' : seriesCount > 1 ? `Publish ${seriesCount} series` : 'Publish series' }}
                </button>
                <button @click="save(false)" :disabled="saving || !form.title.trim()" class="border border-zinc-300 px-5 py-2.5 text-xs font-semibold tracking-[0.2em] uppercase hover:border-zinc-500 disabled:opacity-40">Save as draft</button>
            </div>
        </aside>
    </div>
</template>
