<script>
/**
 * The tutorial library — the finished how-to videos LUXE may send on WhatsApp when someone asks
 * how something works. Add an MP4 (an animated guide made from docs/tutorials, at most 16 MB) or
 * one of the finished AI tutorials on this page. Who gets which video is decided by its audience:
 * customers → anyone; affiliates → while the affiliate programme is shown; staff → only numbers
 * linked as staff. A video is sent only as a reply, after LUXE's own words.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import { Film, Plus, Trash2, Upload } from 'lucide-vue-next';

export default {
    name: 'TutorialLibrary',
    components: { Film, Plus, Trash2, Upload },
    props: { tutorials: { type: Array, default: () => [] } },
    data() {
        return { items: [], audiences: {}, maxBytes: 16 * 1048576, whatsapp: true, loading: true, error: '', adding: false, saving: false,
            form: this.blank(), open: null };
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
            <h2 class="text-xs tracking-widest uppercase text-zinc-500 flex-1">Library — videos LUXE sends on WhatsApp</h2>
            <button v-if="!adding" class="inline-flex items-center gap-1.5 border border-zinc-300 px-3 py-1.5 text-sm hover:border-zinc-500" @click="adding = true"><Plus class="w-4 h-4" /> Add a video</button>
        </div>
        <div class="p-4 text-sm">
            <p class="text-zinc-600 max-w-3xl">When someone on WhatsApp asks how something works, LUXE can send the video that answers it, right after her reply. <b>Customers</b> videos can go to anyone; <b>Affiliates</b> only while the affiliate programme is in the menu; <b>Staff</b> only to numbers linked as staff (Quick process → Series → Link my WhatsApp). It is a reply inside WhatsApp's 24 hours, so it costs nothing to send. MP4 only, at most 16 MB — portrait plays best on a phone.</p>
            <p v-if="!whatsapp" class="mt-2 text-amber-800">WhatsApp is not connected on this server, so nothing is sent from here.</p>
            <p v-if="error" class="mt-2 text-red-700" role="alert">{{ error }}</p>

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
