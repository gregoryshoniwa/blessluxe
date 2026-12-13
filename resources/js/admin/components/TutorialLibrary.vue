<script>
/**
 * The tutorial library — the finished how-to videos LUXE may send on WhatsApp when someone asks
 * how something works. Add an MP4 (an animated guide made from docs/tutorials, at most 16 MB) or
 * one of the finished AI tutorials on this page. Who gets which video is decided by its audience:
 * customers → anyone; affiliates → while the affiliate programme is shown; staff → only numbers
 * linked as staff. A video is sent only as a reply, after LUXE's own words.
 *
 * "Add many" takes the folder docs/tutorials/library/ at once: each file is recognised by its name
 * from the catalogue (title, question, audience filled in). Each video can also go to YouTube (a
 * Short) and Facebook (a Reel) — by a press, choosing who can see it on YouTube each time — and its
 * links then go to LUXE on every channel.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import { Copy, Film, Plus, Trash2, Upload, Youtube, Facebook, Link2 } from 'lucide-vue-next';

export default {
    name: 'TutorialLibrary',
    components: { Copy, Film, Plus, Trash2, Upload, Youtube, Facebook, Link2 },
    props: { tutorials: { type: Array, default: () => [] } },
    data() {
        return { items: [], audiences: {}, maxBytes: 16 * 1048576, whatsapp: true, loading: true, error: '', adding: false, saving: false,
            form: this.blank(), open: null,
            catalogue: {}, youtube: { connected: false, privacy: {} }, facebook: { connected: false },
            bulk: [], bulkBusy: false, posting: {}, ytPrivacy: '', allBusy: '', linkEdit: null, linkText: '' };
    },
    computed: {
        // Finished AI tutorials not yet in the library.
        ready() {
            const taken = new Set(this.items.map((i) => i.source));
            const out = [];
            for (const t of this.tutorials) for (const v of t.videos || []) {
                if (v.status === 'ready' && v.url && !taken.has('tutorial_video:' + v.id)) out.push({ id: v.id, label: `${t.title} — ${v.format === 'landscape' ? 'landscape' : 'portrait'}, ${v.seconds}s`, title: t.title, about: t.goal || '' });
            }
            return out;
        },
        canSave() {
            const f = this.form;
            return f.title.trim().length >= 3 && f.about.trim().length >= 10 && (f.kind === 'file' ? !!f.file : !!f.video) && !this.saving;
        },
    },
    mounted() { this.load(); },
    methods: {
        blank() { return { kind: 'file', file: null, video: '', title: '', about: '', audience: 'customers', format: 'portrait', seconds: 0, fileNote: '' }; },
        async load() {
            try {
                const d = await api.get('/api/admin/tutorial-library');
                this.items = d.items; this.audiences = d.audiences; this.maxBytes = d.max_bytes; this.whatsapp = d.whatsapp;
                this.catalogue = d.catalogue || {}; this.youtube = d.youtube || this.youtube; this.facebook = d.facebook || this.facebook;
            } catch { this.error = 'Could not load the library.'; } finally { this.loading = false; }
        },
        mb(b) { return (b / 1048576).toFixed(1) + ' MB'; },
        // Read the clip in the browser first: its shape and length, and whether WhatsApp will take it.
        pick(e) {
            const f = e.target.files?.[0];
            this.form.file = null; this.form.fileNote = '';
            if (!f) return;
            if (f.type && f.type !== 'video/mp4') { this.form.fileNote = 'WhatsApp only plays MP4 (H.264 with AAC sound).'; return; }
            if (f.size > this.maxBytes) { this.form.fileNote = `This is ${this.mb(f.size)} — WhatsApp takes at most ${this.mb(this.maxBytes)}.`; return; }
            const url = URL.createObjectURL(f), v = document.createElement('video');
            v.preload = 'metadata';
            v.onloadedmetadata = () => {
                this.form.format = v.videoWidth > v.videoHeight ? 'landscape' : 'portrait';
                this.form.seconds = Math.round(v.duration || 0);
                this.form.fileNote = `${this.form.format === 'portrait' ? 'Portrait' : 'Landscape'} · ${this.form.seconds}s · ${this.mb(f.size)}`;
                URL.revokeObjectURL(url);
            };
            v.src = url;
            this.form.file = f;
            if (!this.form.title) this.form.title = f.name.replace(/\.mp4$/i, '').replace(/[-_]+/g, ' ');
        },
        chooseVideo() {
            const v = this.ready.find((r) => r.id === this.form.video);
            if (v && !this.form.title) this.form.title = v.title;
            if (v && !this.form.about && v.about) this.form.about = v.about;
        },
        async save() {
            if (!this.canSave) return;
            this.saving = true; this.error = '';
            const f = this.form, body = new FormData();
            ['title', 'about', 'audience'].forEach((k) => body.append(k, f[k].trim()));
            if (f.kind === 'file') { body.append('file', f.file); body.append('format', f.format); body.append('seconds', String(f.seconds || 0)); }
            else body.append('tutorial_video_id', f.video);
            try {
                const d = await api.post('/api/admin/tutorial-library', body);
                this.items.unshift(d.item); this.form = this.blank(); this.adding = false;
                toast('Added — LUXE can send it on WhatsApp now.');
            } catch (e) { this.error = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not add it.'; } finally { this.saving = false; }
        },
        // ─── many at once, recognised from the catalogue ───
        pickMany(e) {
            const have = new Set(this.items.map((i) => i.file_name).filter(Boolean));
            this.bulk = Array.from(e.target.files || []).map((f) => {
                const c = this.catalogue[f.name];
                let why = '';
                if (!c) why = 'Not in the catalogue — add it on its own with "Add a video".';
                else if (have.has(f.name)) why = 'Already in the library.';
                else if (f.size > this.maxBytes) why = `${this.mb(f.size)} — over WhatsApp's 16 MB.`;
                return { file: f, c, why, state: why ? 'skip' : 'ready' };
            }).sort((a, b) => (a.state === 'ready' ? 0 : 1) - (b.state === 'ready' ? 0 : 1));
            e.target.value = '';
        },
        async addMany() {
            this.bulkBusy = true; this.error = '';
            for (const b of this.bulk.filter((x) => x.state === 'ready')) {
                b.state = 'adding';
                const body = new FormData();
                body.append('title', b.c.title); body.append('about', b.c.about); body.append('audience', b.c.audience);
                body.append('format', 'portrait'); body.append('seconds', String(b.c.seconds || 0)); body.append('file', b.file);
                try { const d = await api.post('/api/admin/tutorial-library', body); this.items.unshift(d.item); b.state = 'done'; }
                catch (e) { b.state = 'skip'; b.why = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not add it.'; }
            }
            this.bulkBusy = false;
            const n = this.bulk.filter((x) => x.state === 'done').length;
            if (n) toast(`${n} added — LUXE can send them on WhatsApp now.`);
        },
        // ─── YouTube and Facebook ───
        async publish(item, platform) {
            if (platform === 'youtube' && !this.ytPrivacy) { this.error = 'Choose who can see it on YouTube first.'; return false; }
            this.posting = { ...this.posting, [item.id + platform]: true }; this.error = '';
            try { Object.assign(item, (await api.post(`/api/admin/tutorial-library/${item.id}/publish`, { platform, privacy: this.ytPrivacy })).item); return true; }
            catch (e) { this.error = `${item.title}: ` + (e?.payload?.error || 'Could not post it.'); return false; }
            finally { const p = { ...this.posting }; delete p[item.id + platform]; this.posting = p; }
        },
        async publishAll(platform) {
            const todo = this.items.filter((i) => i.active && i.audience !== 'staff' && !i[platform + '_url']);
            if (!todo.length) return;
            const where = platform === 'youtube' ? `YouTube (${this.youtube.privacy[this.ytPrivacy] || '—'})` : 'the Facebook Page as Reels';
            if (platform === 'youtube' && !this.ytPrivacy) { this.error = 'Choose who can see them on YouTube first.'; return; }
            if (!(await confirmDialog({ title: `Post ${todo.length} video${todo.length > 1 ? 's' : ''}?`, body: `Each one goes to ${where}, one after another. Staff guides are left out. Watch them first.`, confirmLabel: 'Post them' }))) return;
            this.allBusy = platform;
            let n = 0;
            for (const i of todo) { if (await this.publish(i, platform)) n++; else break; }
            this.allBusy = '';
            if (n) toast(`${n} posted — LUXE has the links now.`);
        },
        copy(text) { navigator.clipboard?.writeText(text).then(() => toast('Link copied.')); },
        editLinks(item) { this.linkEdit = item.id; this.linkText = ''; },
        async saveLink(item, platform) {
            await this.patch(item, { [platform + '_url']: this.linkText.trim() || null });
            this.linkEdit = null;
        },
        async patch(item, change) {
            try { Object.assign(item, (await api.put(`/api/admin/tutorial-library/${item.id}`, change)).item); }
            catch (e) { this.error = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not save that.'; }
        },
        async remove(item) {
            if (!(await confirmDialog({ title: 'Remove from the library?', body: `LUXE will stop sending "${item.title}".${item.source === 'upload' ? ' The uploaded file is deleted.' : ' The AI tutorial itself stays on this page.'}`, confirmLabel: 'Remove' }))) return;
            try { await api.del(`/api/admin/tutorial-library/${item.id}`); this.items = this.items.filter((i) => i.id !== item.id); }
            catch { this.error = 'Could not remove it.'; }
        },
    },
};
</script>

<template>
    <section class="bg-white border border-zinc-200 mb-4">
        <div class="px-4 py-3 border-b border-zinc-200 flex flex-wrap items-center gap-2">
            <h2 class="text-xs tracking-widest uppercase text-zinc-500 flex-1">Library — videos LUXE sends and links to</h2>
            <label class="inline-flex items-center gap-1.5 border border-zinc-300 px-3 py-1.5 text-sm hover:border-zinc-500 cursor-pointer"><Upload class="w-4 h-4" /> Add many<input type="file" accept="video/mp4" multiple class="hidden" @change="pickMany" /></label>
            <button v-if="!adding" class="inline-flex items-center gap-1.5 border border-zinc-300 px-3 py-1.5 text-sm hover:border-zinc-500" @click="adding = true"><Plus class="w-4 h-4" /> Add a video</button>
        </div>
        <div class="p-4 text-sm">
            <p class="text-zinc-600 max-w-3xl">When someone on WhatsApp asks how something works, LUXE can send the video that answers it, right after her reply. <b>Customers</b> videos can go to anyone; <b>Affiliates</b> only while the affiliate programme is in the menu; <b>Staff</b> only to numbers linked as staff (Quick process → Series → Link my WhatsApp). It is a reply inside WhatsApp's 24 hours, so it costs nothing to send. MP4 only, at most 16 MB — portrait plays best on a phone.</p>
            <p v-if="!whatsapp" class="mt-2 text-amber-800">WhatsApp is not connected on this server, so nothing is sent from here.</p>
            <p v-if="error" class="mt-2 text-red-700" role="alert">{{ error }}</p>

            <!-- many at once -->
            <div v-if="bulk.length" class="mt-4 border border-zinc-200 p-4 max-w-3xl">
                <p class="font-medium mb-2">{{ bulk.filter((b) => b.state === 'ready').length }} of {{ bulk.length }} recognised from the catalogue</p>
                <ul class="text-xs divide-y divide-zinc-100 max-h-72 overflow-y-auto">
                    <li v-for="b in bulk" :key="b.file.name" class="py-1.5 flex gap-2 items-baseline">
                        <span class="w-16 flex-none" :class="{ 'text-emerald-700': b.state === 'done', 'text-zinc-400': b.state === 'skip' }">{{ { ready: 'Ready', adding: 'Adding…', done: 'Added', skip: 'Skipped' }[b.state] }}</span>
                        <span class="font-mono flex-none">{{ b.file.name }}</span>
                        <span class="text-zinc-600 truncate">{{ b.why || (b.c.title + ' · ' + (audiences[b.c.audience] || b.c.audience)) }}</span>
                    </li>
                </ul>
                <div class="flex flex-wrap gap-2 mt-3">
                    <button class="bg-zinc-900 text-white px-4 py-2 disabled:opacity-40" :disabled="bulkBusy || !bulk.some((b) => b.state === 'ready')" @click="addMany">{{ bulkBusy ? 'Adding…' : 'Add them to the library' }}</button>
                    <button class="border border-zinc-300 px-4 py-2" :disabled="bulkBusy" @click="bulk = []">Close</button>
                </div>
            </div>

            <!-- YouTube and Facebook -->
            <div v-if="items.length" class="mt-4 border border-zinc-200 p-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-xs">
                <span class="text-zinc-600 basis-full">Put them on YouTube (a Short) and Facebook (a Reel) too, and LUXE gives the link on the website, Messenger and WhatsApp.</span>
                <span class="inline-flex items-center gap-1.5"><Youtube class="w-4 h-4" />
                    <template v-if="youtube.connected">{{ youtube.name }} · who can see it:
                        <select v-model="ytPrivacy" class="border border-zinc-300 px-2 py-1"><option value="">Choose…</option><option v-for="(label, k) in youtube.privacy" :key="k" :value="k">{{ label }}</option></select>
                        <button class="border border-zinc-300 px-2 py-1 disabled:opacity-40" :disabled="!!allBusy || !ytPrivacy" @click="publishAll('youtube')">{{ allBusy === 'youtube' ? 'Posting…' : 'Post all not on YouTube' }}</button>
                    </template>
                    <span v-else class="text-amber-800">{{ youtube.error || 'Not connected' }} — connect it under Tutorials above.</span>
                </span>
                <span class="inline-flex items-center gap-1.5"><Facebook class="w-4 h-4" />
                    <button v-if="facebook.connected" class="border border-zinc-300 px-2 py-1 disabled:opacity-40" :disabled="!!allBusy" @click="publishAll('facebook')">{{ allBusy === 'facebook' ? 'Posting…' : 'Post all not on Facebook' }}</button>
                    <span v-else class="text-amber-800">The Facebook Page is not connected on this server.</span>
                </span>
            </div>

            <!-- add -->
            <div v-if="adding" class="mt-4 border border-zinc-200 p-4 grid gap-3 max-w-3xl">
                <div class="flex flex-wrap gap-4">
                    <label class="inline-flex items-center gap-2"><input v-model="form.kind" type="radio" value="file" /> Upload an MP4</label>
                    <label class="inline-flex items-center gap-2" :class="!ready.length && 'opacity-50'"><input v-model="form.kind" type="radio" value="video" :disabled="!ready.length" /> A finished AI tutorial from this page</label>
                </div>
                <div v-if="form.kind === 'file'">
                    <label class="inline-flex items-center gap-2 border border-zinc-300 px-3 py-2 cursor-pointer hover:border-zinc-500"><Upload class="w-4 h-4" /> Choose an MP4<input type="file" accept="video/mp4" class="hidden" @change="pick" /></label>
                    <span class="ml-2 text-xs text-zinc-500">{{ form.fileNote }}</span>
                </div>
                <select v-else v-model="form.video" class="border border-zinc-300 px-3 py-2 w-full" @change="chooseVideo">
                    <option value="">Choose a finished video…</option>
                    <option v-for="r in ready" :key="r.id" :value="r.id">{{ r.label }}</option>
                </select>
                <label class="grid gap-1"><span class="text-xs text-zinc-500">Title (LUXE writes it under the video)</span>
                    <input v-model="form.title" maxlength="120" class="border border-zinc-300 px-3 py-2 w-full" placeholder="How to hold a size in a series" /></label>
                <label class="grid gap-1"><span class="text-xs text-zinc-500">What question it answers — LUXE reads this to choose</span>
                    <textarea v-model="form.about" maxlength="300" rows="2" class="border border-zinc-300 px-3 py-2 w-full" placeholder="How to hold a size without paying, and when you pay" /></label>
                <label class="grid gap-1 sm:w-72"><span class="text-xs text-zinc-500">Who it is for</span>
                    <select v-model="form.audience" class="border border-zinc-300 px-3 py-2"><option v-for="(label, k) in audiences" :key="k" :value="k">{{ label }}</option></select></label>
                <div class="flex flex-wrap gap-2">
                    <button class="bg-zinc-900 text-white px-4 py-2 disabled:opacity-40" :disabled="!canSave" @click="save">{{ saving ? 'Adding…' : 'Add to the library' }}</button>
                    <button class="border border-zinc-300 px-4 py-2" @click="adding = false; form = blank()">Cancel</button>
                </div>
            </div>

            <!-- the list -->
            <p v-if="loading" class="mt-4 text-zinc-500">Loading…</p>
            <p v-else-if="!items.length && !adding" class="mt-4 text-zinc-500">Nothing in the library yet — LUXE explains in words until you add a video.</p>
            <ul v-else class="mt-4 divide-y divide-zinc-100 border-t border-zinc-100">
                <li v-for="i in items" :key="i.id" class="py-3 flex flex-wrap gap-3 items-start" :class="!i.active && 'opacity-60'">
                    <button class="w-16 h-16 bg-zinc-900 text-white flex items-center justify-center flex-none" :title="open === i.id ? 'Close' : 'Watch'" @click="open = open === i.id ? null : i.id"><Film class="w-6 h-6" /></button>
                    <div class="flex-1 min-w-0">
                        <p class="font-medium">{{ i.title }}</p>
                        <p class="text-zinc-600">{{ i.about }}</p>
                        <p class="text-xs text-zinc-500 mt-1">{{ audiences[i.audience] || i.audience }} · {{ i.format }} · {{ i.seconds }}s<template v-if="i.bytes"> · {{ mb(i.bytes) }}</template> · {{ i.source === 'upload' ? 'uploaded' : 'AI tutorial' }} · sent {{ i.sent }}×</p>
                        <div class="flex flex-wrap items-center gap-2 mt-1.5 text-xs">
                            <template v-for="pf in ['youtube', 'facebook']" :key="pf">
                                <span v-if="i[pf + '_url']" class="inline-flex items-center gap-1">
                                    <component :is="pf === 'youtube' ? 'Youtube' : 'Facebook'" class="w-3.5 h-3.5" />
                                    <a :href="i[pf + '_url']" target="_blank" rel="noopener" class="underline truncate max-w-[14rem]">{{ i[pf + '_url'].replace('https://', '') }}</a>
                                    <button class="w-7 h-7 inline-flex items-center justify-center" title="Copy the link" @click="copy(i[pf + '_url'])"><Copy class="w-3.5 h-3.5" /></button>
                                </span>
                                <button v-else-if="i.audience !== 'staff' && (pf === 'youtube' ? youtube.connected : facebook.connected)" class="inline-flex items-center gap-1 border border-zinc-300 px-2 py-1 disabled:opacity-40"
                                    :disabled="posting[i.id + pf] || (pf === 'youtube' && !ytPrivacy)" :title="pf === 'youtube' && !ytPrivacy ? 'Choose who can see it on YouTube above' : ''" @click="publish(i, pf)">
                                    <component :is="pf === 'youtube' ? 'Youtube' : 'Facebook'" class="w-3.5 h-3.5" /> {{ posting[i.id + pf] ? 'Posting…' : (pf === 'youtube' ? 'Post to YouTube' : 'Post as a Facebook Reel') }}
                                </button>
                            </template>
                            <button v-if="i.audience !== 'staff'" class="inline-flex items-center gap-1 text-zinc-500 underline" @click="editLinks(i)"><Link2 class="w-3.5 h-3.5" /> Paste a link</button>
                        </div>
                        <div v-if="linkEdit === i.id" class="flex flex-wrap gap-2 mt-2 text-xs">
                            <input v-model="linkText" class="border border-zinc-300 px-2 py-1.5 w-full sm:w-80" placeholder="https://youtube.com/shorts/… or a facebook.com link" />
                            <button class="border border-zinc-300 px-2 py-1.5" @click="saveLink(i, /facebook\.com|fb\.watch/.test(linkText) ? 'facebook' : 'youtube')">Save</button>
                            <button class="px-2 py-1.5 text-zinc-500" @click="linkEdit = null">Cancel</button>
                        </div>
                        <video v-if="open === i.id" :src="i.url" controls playsinline class="mt-2 max-h-96 bg-black" :class="i.format === 'portrait' ? 'w-56' : 'w-full max-w-xl'"></video>
                    </div>
                    <div class="flex items-center gap-2">
                        <select :value="i.audience" class="border border-zinc-300 px-2 py-1.5 text-xs" @change="patch(i, { audience: $event.target.value })"><option v-for="(label, k) in audiences" :key="k" :value="k">{{ label }}</option></select>
                        <label class="inline-flex items-center gap-1.5 text-xs"><input type="checkbox" :checked="i.active" @change="patch(i, { active: $event.target.checked })" /> LUXE may send it</label>
                        <button class="w-10 h-10 flex items-center justify-center border border-zinc-300 hover:border-red-400 hover:text-red-700" title="Remove" @click="remove(i)"><Trash2 class="w-4 h-4" /></button>
                    </div>
                </li>
            </ul>
        </div>
    </section>
</template>
