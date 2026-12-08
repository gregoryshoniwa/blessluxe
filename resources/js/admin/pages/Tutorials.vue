<script>
/**
 * Tutorial adverts — short videos that explain the shop, one idea each.
 *
 * Every tutorial is a written script (a hook, timed scenes saying what the
 * narrator says and what is seen, a call to action, and the caption to post
 * with it). Staff can edit any of it. "Create" makes it into a video: portrait
 * for Reels/TikTok/Shorts and/or landscape for YouTube, as a presenter film, a
 * cartoon, or the shop's own screens. Paid from the marketing agents' budget,
 * only on a press, and the page says what each costs first.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import { ChevronDown, Clapperboard, Copy, Download, RefreshCw, Trash2 } from 'lucide-vue-next';

const STYLES = [
    { id: 'presenter', label: 'Presenter', hint: 'A real-looking presenter (your stylist, if you have one) shows it while a narrator explains.' },
    { id: 'cartoon', label: 'Cartoon', hint: 'A bright animated explainer in the brand colours.' },
    { id: 'website', label: 'The website', hint: 'Your own screenshots on a phone or laptop, scrolled and tapped. Add 1–4 screenshots.' },
];

export default {
    name: 'AdminTutorials',
    components: { ChevronDown, Clapperboard, Copy, Download, RefreshCw, Trash2 },
    data() {
        return { tutorials: [], enabled: true, left: 0, loading: true, error: '', note: '', open: {}, editing: {}, choose: {}, busy: {}, timers: {}, STYLES };
    },
    mounted() { this.load(); },
    beforeUnmount() { Object.values(this.timers).forEach(clearTimeout); },
    methods: {
        money(n) { return `$${Number(n || 0).toFixed(2)}`; },
        async load() {
            this.loading = true;
            try {
                const d = await api.get('/api/admin/tutorials');
                this.tutorials = d.tutorials; this.enabled = d.enabled; this.left = d.left;
                for (const t of this.tutorials) { this.ensure(t); this.watch(t); }
            } catch { this.error = 'Could not load the tutorials.'; } finally { this.loading = false; }
        },
        ensure(t) {
            if (!this.choose[t.id]) this.choose[t.id] = { formats: ['portrait'], style: 'presenter', engine: 'google', files: [] };
        },
        replace(t) {
            const at = this.tutorials.findIndex((x) => x.id === t.id);
            if (at >= 0) this.tutorials.splice(at, 1, t);
            this.ensure(t); this.watch(t);
        },
        /** Keep asking after any video still being made (every 8 s, not while the tab is hidden). */
        watch(t) {
            for (const v of t.videos.filter((x) => x.status === 'making')) {
                if (this.timers[v.id]) continue;
                const ask = async () => {
                    delete this.timers[v.id];
                    if (document.hidden) { this.timers[v.id] = setTimeout(ask, 8000); return; }
                    try {
                        const { video } = await api.get(`/api/admin/tutorials/videos/${v.id}`);
                        const live = this.tutorials.find((x) => x.id === t.id);
                        const at = live?.videos.findIndex((x) => x.id === v.id) ?? -1;
                        if (at >= 0) live.videos.splice(at, 1, video);
                        if (video.status === 'making') this.timers[v.id] = setTimeout(ask, 8000);
                        else if (video.status === 'ready') this.note = `"${t.title}" (${video.format}, ${video.style}) is ready.`;
                    } catch { this.timers[v.id] = setTimeout(ask, 15000); }
                };
                this.timers[v.id] = setTimeout(ask, 8000);
            }
        },
        startEdit(t) { this.editing[t.id] = JSON.parse(JSON.stringify({ title: t.title, hook: t.hook, cta: t.cta, caption: t.caption, scenes: t.scenes })); this.open[t.id] = true; },
        async saveEdit(t) {
            this.busy[t.id] = 'Saving…'; this.error = '';
            try { this.replace((await api.put(`/api/admin/tutorials/${t.id}`, this.editing[t.id])).tutorial); delete this.editing[t.id]; toast('Script saved'); }
            catch (e) { this.error = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not save it.'; }
            finally { delete this.busy[t.id]; }
        },
        async reset(t) {
            if (!(await confirmDialog({ title: 'Go back to the original script?', body: 'Your changes to this tutorial are replaced by the built-in script. Videos already made are kept.', confirmLabel: 'Use the original' }))) return;
            try { this.replace((await api.post(`/api/admin/tutorials/${t.id}/reset`)).tutorial); delete this.editing[t.id]; } catch { this.error = 'Could not do that.'; }
        },
        toggleFormat(t, f) {
            const c = this.choose[t.id];
            c.formats = c.formats.includes(f) ? c.formats.filter((x) => x !== f) : [...c.formats, f];
        },
        /** The engine chosen for this tutorial, as the server described it (its cost, and why it can't be used). */
        engineOf(t) { return (t.engines || []).find((e) => e.id === this.choose[t.id]?.engine) || null; },
        /** Why the chosen engine can't make this one — too long for it, no key, a line that won't fit, or no picture to work from. */
        engineProblem(t) {
            const e = this.engineOf(t);
            if (!e) return '';
            if (e.problem) return e.problem;
            if (e.one_pass && this.choose[t.id].style === 'cartoon') return `${e.name} works from a picture, and the cartoon style has none — choose Presenter or Website, or Google.`;

            return '';
        },
        cost(t) { return (this.choose[t.id]?.formats.length || 0) * (this.engineOf(t)?.estimate ?? t.estimate); },
        async create(t) {
            const c = this.choose[t.id];
            if (!c.formats.length) { this.error = 'Choose portrait, landscape or both.'; return; }
            if (c.style === 'website' && !c.files.length) { this.error = 'The website style is made from screenshots — add at least one.'; return; }
            if (!(await confirmDialog({ title: `Make "${t.title}"?`, body: `${c.formats.length === 2 ? 'Two videos' : 'One video'} (${c.formats.join(' and ')}, ${c.style}), ${t.seconds} seconds each — about ${this.money(this.cost(t))}. They take one to three minutes; you can carry on meanwhile.`, confirmLabel: 'Create' }))) return;
            this.busy[t.id] = 'Starting…'; this.error = '';
            try {
                const fd = new FormData();
                for (const f of c.formats) fd.append('formats[]', f);
                fd.append('style', c.style);
                fd.append('engine', c.engine || 'google');
                for (const file of c.files) fd.append('screenshots[]', file);
                this.replace((await api.post(`/api/admin/tutorials/${t.id}/videos`, fd)).tutorial);
                c.files = [];
                this.note = `Making "${t.title}" — it appears below when it's ready.`;
            } catch (e) {
                if (e?.payload?.tutorial) this.replace(e.payload.tutorial);
                this.error = e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'Could not start it.';
            } finally { delete this.busy[t.id]; }
        },
        async removeVideo(t, v) {
            if (!(await confirmDialog({ title: 'Delete this video?', body: 'The file is deleted. What it cost is not refunded.', confirmLabel: 'Delete', tone: 'danger' }))) return;
            try { await api.del(`/api/admin/tutorials/videos/${v.id}`); t.videos = t.videos.filter((x) => x.id !== v.id); } catch { this.error = 'Could not delete it.'; }
        },
        async copy(text) { try { await navigator.clipboard.writeText(text); toast('Copied'); } catch { /* the text is on screen to copy by hand */ } },
        voiceOf(t) { return t.scenes.map((s) => s.voice).filter(Boolean).join(' '); },
        words(t) { return this.voiceOf(t).split(/\s+/).filter(Boolean).length; },
    },
};
</script>

<template>
    <div>
        <header class="mb-6">
            <p class="text-xs tracking-widest uppercase text-zinc-500">Marketing</p>
            <h1 class="text-2xl font-semibold">Tutorial adverts</h1>
            <p class="text-sm text-zinc-500 mt-1 max-w-3xl">Short videos that explain the shop, one idea each — what a series is, how to buy, delivery, LUXE on WhatsApp and more. Every script is written and can be changed. Press <b>Create</b> to make it as a portrait video (Reels, TikTok, Shorts) and/or a landscape video (YouTube).</p>
            <p class="text-xs text-zinc-500 mt-1">Paid from the marketing agents' budget — {{ money(left) }} left this month. About 7 cents a second; nothing is made until you press Create.</p>
        </header>

        <p v-if="!enabled" class="bg-amber-50 border border-amber-200 text-amber-900 text-sm px-4 py-3 mb-4">Switch the marketing agents on (on the Marketing agents page) to make videos. You can read and edit the scripts meanwhile.</p>
        <p v-if="error" class="bg-red-50 border border-red-200 text-red-800 text-sm px-4 py-3 mb-4" role="alert">{{ error }}</p>
        <p v-if="note" class="bg-emerald-50 border border-emerald-200 text-emerald-900 text-sm px-4 py-3 mb-4">{{ note }}</p>
        <p v-if="loading" class="text-sm text-zinc-500">Loading…</p>

        <div class="space-y-2">
            <article v-for="(t, n) in tutorials" :key="t.id" class="bg-white border border-zinc-200">
                <button type="button" class="w-full flex items-center gap-3 px-4 py-3 text-left hover:bg-zinc-50" :aria-expanded="!!open[t.id]" @click="open[t.id] = !open[t.id]">
                    <span class="w-7 h-7 shrink-0 bg-zinc-100 text-zinc-600 text-xs font-semibold flex items-center justify-center tabular-nums">{{ n + 1 }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="block font-medium truncate">{{ t.title }}<span v-if="t.edited" class="ml-2 text-[10px] tracking-widest uppercase text-zinc-400">edited</span></span>
                        <span class="block text-xs text-zinc-500 truncate">“{{ t.hook }}” · {{ t.seconds }}s<span v-if="t.videos.length"> · {{ t.videos.filter((v) => v.status === 'ready').length }} video{{ t.videos.filter((v) => v.status === 'ready').length === 1 ? '' : 's' }} made</span><span v-if="t.videos.some((v) => v.status === 'making')" class="text-blue-700"> · making…</span></span>
                    </span>
                    <ChevronDown :class="['w-4 h-4 text-zinc-500 shrink-0 transition-transform', open[t.id] ? 'rotate-180' : '']" />
                </button>

                <div v-if="open[t.id]" class="border-t border-zinc-200 p-4 space-y-4">
                    <p v-if="t.goal" class="text-xs text-zinc-500"><b class="font-medium text-zinc-700">What it's for:</b> {{ t.goal }}</p>

                    <!-- The script: read, or edit. -->
                    <template v-if="!editing[t.id]">
                        <div class="grid gap-3 lg:grid-cols-[1fr_18rem]">
                            <div class="min-w-0">
                                <p class="text-xs tracking-widest uppercase text-zinc-500 mb-1">The script · {{ words(t) }} spoken words</p>
                                <p class="text-sm mb-2"><b class="font-medium">Hook:</b> {{ t.hook }}</p>
                                <table class="w-full text-sm">
                                    <thead class="text-left text-[10px] tracking-widest uppercase text-zinc-500"><tr><th class="py-1 pr-2 w-16">Time</th><th class="py-1 pr-2">The narrator says</th><th class="py-1">What is seen</th></tr></thead>
                                    <tbody class="divide-y divide-zinc-100 align-top">
                                        <tr v-for="(s, k) in t.scenes" :key="k">
                                            <td class="py-1.5 pr-2 tabular-nums text-zinc-500 whitespace-nowrap">{{ s.from }}–{{ s.to }}s</td>
                                            <td class="py-1.5 pr-2">{{ s.voice || '—' }} <span v-if="t.scene_rooms?.[k]" :class="['block text-[11px]', t.scene_rooms[k][0] > t.scene_rooms[k][1] ? 'text-red-700' : 'text-zinc-400']">{{ t.scene_rooms[k][0] }} / {{ t.scene_rooms[k][1] }} words</span></td>
                                            <td class="py-1.5 text-zinc-600">{{ s.visual }}</td>
                                        </tr>
                                    </tbody>
                                </table>
                                <p class="text-sm mt-2"><b class="font-medium">Call to action:</b> {{ t.cta }}</p>
                            </div>
                            <div class="min-w-0">
                                <p class="text-xs tracking-widest uppercase text-zinc-500 mb-1">Caption to post with it</p>
                                <p class="text-sm whitespace-pre-line bg-zinc-50 border border-zinc-200 p-2">{{ t.caption }}</p>
                                <button class="mt-1 text-xs underline text-zinc-600 inline-flex items-center gap-1" @click="copy(t.caption)"><Copy class="w-3 h-3" /> Copy the caption</button>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-3 text-xs">
                            <button class="underline text-zinc-600" @click="startEdit(t)">Edit the script</button>
                            <button v-if="t.edited" class="underline text-zinc-500" @click="reset(t)">Back to the original</button>
                        </div>
                    </template>
                    <div v-else class="space-y-2 bg-zinc-50 border border-zinc-200 p-3">
                        <label class="block text-xs text-zinc-600">Title <input v-model="editing[t.id].title" class="mt-1 w-full border border-zinc-300 px-2 py-1.5 text-sm" /></label>
                        <label class="block text-xs text-zinc-600">Hook — the first two seconds <input v-model="editing[t.id].hook" class="mt-1 w-full border border-zinc-300 px-2 py-1.5 text-sm" /></label>
                        <div v-for="(s, k) in editing[t.id].scenes" :key="k" class="grid gap-2 sm:grid-cols-[6rem_1fr_1fr]">
                            <span class="flex items-center gap-1 text-xs"><input v-model.number="s.from" type="number" min="0" max="25" class="w-12 border border-zinc-300 px-1 py-1" />–<input v-model.number="s.to" type="number" min="1" max="25" class="w-12 border border-zinc-300 px-1 py-1" />s</span>
                            <textarea v-model="s.voice" rows="2" class="border border-zinc-300 px-2 py-1 text-sm" placeholder="The narrator says"></textarea>
                            <textarea v-model="s.visual" rows="2" class="border border-zinc-300 px-2 py-1 text-sm" placeholder="What is seen"></textarea>
                        </div>
                        <label class="block text-xs text-zinc-600">Call to action <input v-model="editing[t.id].cta" class="mt-1 w-full border border-zinc-300 px-2 py-1.5 text-sm" /></label>
                        <label class="block text-xs text-zinc-600">Caption <textarea v-model="editing[t.id].caption" rows="4" class="mt-1 w-full border border-zinc-300 px-2 py-1.5 text-sm"></textarea></label>
                        <p class="text-xs text-zinc-500">About 2 spoken words a second, or the line is cut off when the clip ends — a 5-second scene holds about 11 words. The video is joined at a scene's end between 5 and 15 seconds (keep one there). Say only what the shop really does.</p>
                        <div class="flex gap-2">
                            <button class="bg-black text-white px-3 py-1.5 text-sm" :disabled="!!busy[t.id]" @click="saveEdit(t)">{{ busy[t.id] || 'Save' }}</button>
                            <button class="border border-zinc-300 px-3 py-1.5 text-sm" @click="delete editing[t.id]">Cancel</button>
                        </div>
                    </div>

                    <!-- Create -->
                    <div class="border border-zinc-200 p-3 space-y-3">
                        <p class="text-sm font-medium">Create the video</p>
                        <div class="flex flex-wrap gap-2 text-sm">
                            <button v-for="f in ['portrait', 'landscape']" :key="f" :class="['px-3 py-1.5 border', choose[t.id].formats.includes(f) ? 'bg-black text-white border-black' : 'border-zinc-300 hover:bg-zinc-50']" @click="toggleFormat(t, f)">
                                {{ f === 'portrait' ? 'Portrait 9:16 · Reels, TikTok, Shorts' : 'Landscape 16:9 · YouTube' }}
                            </button>
                        </div>
                        <div class="grid gap-2 sm:grid-cols-3">
                            <label v-for="s in STYLES" :key="s.id" :class="['border px-3 py-2 text-sm cursor-pointer', choose[t.id].style === s.id ? 'border-gold bg-gold/5' : 'border-zinc-300 hover:bg-zinc-50']">
                                <span class="flex items-center gap-2 font-medium"><input v-model="choose[t.id].style" type="radio" :value="s.id" class="w-4 h-4" /> {{ s.label }}</span>
                                <span class="block text-xs text-zinc-500 mt-0.5">{{ s.hint }}</span>
                            </label>
                        </div>
                        <label v-if="choose[t.id].style === 'website'" class="block text-xs text-zinc-600">Screenshots of the page this explains (from your phone or computer)
                            <input type="file" multiple accept="image/jpeg,image/png,image/webp" class="mt-1 block text-sm" @change="choose[t.id].files = [...($event.target.files || [])].slice(0, 4)" />
                            <span class="block text-zinc-500 mt-0.5">The video shows these on a phone or laptop. Small text can come out blurred or changed — watch it before posting.</span>
                        </label>
                        <label v-if="(t.engines || []).length > 1" class="block text-xs text-zinc-600">Made by
                            <select v-model="choose[t.id].engine" class="mt-1 block w-full sm:w-96 min-w-0 border border-zinc-300 px-3 py-2 text-sm bg-white">
                                <option v-for="e in t.engines" :key="e.id" :value="e.id">{{ e.name }} · about {{ money(e.estimate) }}{{ e.one_pass ? ' · one pass' : (t.seconds > 15 ? ' · two parts' : '') }}{{ e.problem && e.id !== 'google' ? ' — not for this one' : '' }}</option>
                            </select>
                            <span class="block text-zinc-500 mt-0.5">The other engines make the whole video in one go from a picture (a stylist's portrait, or your screenshots), and each has a longest length.</span>
                        </label>
                        <p v-if="engineProblem(t)" class="text-xs text-red-700">{{ engineProblem(t) }}</p>
                        <div class="flex flex-wrap items-center gap-3">
                            <button class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase disabled:opacity-40 inline-flex items-center gap-2" :disabled="!enabled || !!busy[t.id] || !choose[t.id].formats.length || !!engineProblem(t)" @click="create(t)">
                                <Clapperboard class="w-4 h-4" /> {{ busy[t.id] || 'Create' }}
                            </button>
                            <span class="text-xs text-zinc-500">{{ t.seconds }} seconds · about {{ money(cost(t)) }}{{ engineOf(t)?.one_pass ? ' · one pass, a few minutes' : (t.seconds > 15 ? ' · made in two parts, about three minutes' : ' · about a minute') }}</span>
                        </div>
                    </div>

                    <!-- Videos made -->
                    <div v-if="t.videos.length" class="space-y-2">
                        <p class="text-xs tracking-widest uppercase text-zinc-500">Videos</p>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div v-for="v in t.videos" :key="v.id" class="border border-zinc-200 p-2 text-xs">
                                <p class="font-medium mb-1">{{ v.format === 'portrait' ? 'Portrait' : 'Landscape' }} · {{ v.style }} · {{ v.seconds }}s<span v-if="v.engine" class="font-normal text-zinc-500"> · {{ v.engine }}</span></p>
                                <p v-if="v.status === 'making'" class="flex items-center gap-1.5 text-zinc-600 py-6 justify-center"><RefreshCw class="w-3.5 h-3.5 animate-spin" /> {{ v.stage === 2 ? 'Making the second part…' : 'Making it…' }}</p>
                                <video v-else-if="v.url" :src="v.url" controls playsinline preload="metadata" :class="['w-full bg-black', v.format === 'portrait' ? 'aspect-[9/16] max-h-96 object-contain' : 'aspect-video']"></video>
                                <p v-if="v.error" :class="['mt-1', v.status === 'failed' ? 'text-red-700' : 'text-amber-800']">{{ v.error }}</p>
                                <div class="flex items-center gap-3 mt-1.5">
                                    <a v-if="v.url" :href="v.url" :download="`blessluxe-${t.key}-${v.format}.mp4`" target="_blank" rel="noopener" class="underline inline-flex items-center gap-1"><Download class="w-3 h-3" /> Download</a>
                                    <span class="text-zinc-400">{{ money(v.cost) }}</span>
                                    <button v-if="v.status !== 'making'" class="ml-auto text-zinc-400 hover:text-red-700" :aria-label="'Delete this video'" @click="removeVideo(t, v)"><Trash2 class="w-3.5 h-3.5" /></button>
                                </div>
                            </div>
                        </div>
                        <p class="text-[11px] text-zinc-500">Watch and listen before posting: nothing checks a video for you. When posting, switch on the platform's "AI-generated" label.</p>
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>
