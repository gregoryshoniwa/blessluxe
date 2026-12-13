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
 *
 * A finished video can be POSTED from here — to the Facebook Page, Instagram, TikTok and
 * YouTube — one channel per press, with the words shown first. TikTok opens its own posting
 * screen (its rules need a person to make every choice for every post). YouTube is connected
 * here: a person signs the shop's channel in with Google.
 */
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import { Check, ChevronDown, Clapperboard, Copy, Download, ExternalLink, RefreshCw, Send, Trash2 } from 'lucide-vue-next';
import TikTokPost from '../components/TikTokPost.vue';
import TutorialLibrary from '../components/TutorialLibrary.vue';

const STYLES = [
    { id: 'presenter', label: 'Presenter', hint: 'A real-looking presenter (your stylist, if you have one) shows it while a narrator explains.' },
    { id: 'talking', label: 'Talks to camera', hint: 'Your stylist says the script herself, to the camera, like a creator on her phone. Made by the other engines only.' },
    { id: 'cartoon', label: 'Cartoon', hint: 'A bright animated explainer in the brand colours.' },
    { id: 'website', label: 'The website', hint: 'Your own screenshots on a phone or laptop, scrolled and tapped. Add 1–4 screenshots.' },
];

export default {
    name: 'AdminTutorials',
    components: { Check, ChevronDown, Clapperboard, Copy, Download, ExternalLink, RefreshCw, Send, Trash2, TikTokPost, TutorialLibrary },
    data() {
        return { tutorials: [], enabled: true, left: 0, loading: true, error: '', note: '', open: {}, editing: {}, choose: {}, busy: {}, timers: {}, STYLES,
            // Posting: the channels' connections, the one open posting panel, and what is being sent.
            channels: null, presenters: [], posting: null, sending: '', postError: '', postTimers: {}, showSetup: false };
    },
    mounted() {
        this.load();
        // Back from Google's sign-in: say how it went, once, and tidy the address.
        const yt = this.$route.query.youtube;
        if (yt) {
            if (String(yt).startsWith('connected:')) this.note = `YouTube is connected: ${String(yt).slice(10)}. A finished video now has a YouTube button.`;
            else { this.error = String(yt); this.showSetup = true; }
            this.$router.replace({ query: {} }).catch(() => {});
        }
    },
    beforeUnmount() { [...Object.values(this.timers), ...Object.values(this.postTimers)].forEach(clearTimeout); },
    methods: {
        money(n) { return `$${Number(n || 0).toFixed(2)}`; },
        async load() {
            this.loading = true;
            try {
                const d = await api.get('/api/admin/tutorials');
                this.tutorials = d.tutorials; this.enabled = d.enabled; this.left = d.left; this.channels = d.channels; this.presenters = d.presenters || [];
                for (const t of this.tutorials) { this.ensure(t); this.watch(t); t.videos.forEach((v) => this.watchPosts(v)); }
            } catch { this.error = 'Could not load the tutorials.'; } finally { this.loading = false; }
        },
        ensure(t) {
            if (!this.choose[t.id]) this.choose[t.id] = { formats: ['portrait'], style: 'presenter', engine: 'google', presenter: '', files: [] };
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
            if (this.choose[t.id].style === 'talking') {
                if (!e.one_pass) return 'Talking to the camera is made by the other engines — choose MiniMax, Happy Horse or Seedance under "Made by". A full 30-second script fits Seedance only.';
                if (!this.presenters.length) return 'Talking to the camera needs an approved stylist to be the face — add or upload one on the Marketing agents page.';
                if (this.choose[t.id].presenter === 'none') return 'Talking to the camera needs one of your stylists — choose who presents it.';
            }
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
                if (['presenter', 'talking'].includes(c.style) && c.presenter) fd.append('presenter', c.presenter);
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
        // ── Posting ──────────────────────────────────────────────────────
        /** Open the posting panel for one video and one channel, with the words ready to change. */
        openPost(t, v, platform) {
            this.postError = '';
            this.posting = { video: v.id, platform, caption: t.caption || '', title: t.title, privacy: '' };
        },
        postOf(v, platform) { return (v.posts || {})[platform] || null; },
        /** TikTok's screen is the drafts' own: it is handed the video as if it were a draft's reel. */
        asItem(t, v) { return { id: v.id, video_status: 'ready', video_url: v.url, caption: t.caption, variants: { tiktok: t.caption } }; },
        async sendPost(v) {
            const p = this.posting;
            if (!p || this.sending) return;
            if (p.platform === 'youtube' && !p.privacy) { this.postError = 'Choose who can see the video on YouTube.'; return; }
            this.sending = p.platform; this.postError = '';
            try {
                const r = await api.post(`/api/admin/tutorials/videos/${v.id}/post`, { platform: p.platform, caption: p.caption, title: p.title, privacy: p.privacy || null });
                v.posts = r.posts; this.posting = null;
                if (r.result.status === 'posted') toast(`Posted to ${this.channels[p.platform].name}`);
                this.watchPosts(v);
            } catch (e) {
                if (e?.payload?.posts) v.posts = e.payload.posts;
                this.postError = e?.payload?.result?.error || e?.payload?.error || Object.values(e?.payload?.errors || {})[0]?.[0] || 'It could not be posted.';
            } finally { this.sending = ''; }
        },
        tiktokDone(v, e) {
            if (e.post) v.posts = { ...(v.posts || {}), tiktok: e.post };
            if (!e.keepOpen) this.posting = null;
            this.watchPosts(v);
        },
        /** A platform still preparing a post (Instagram, TikTok) is asked again every 8 s. */
        watchPosts(v) {
            if (this.postTimers[v.id] || !Object.values(v.posts || {}).some((p) => p.status === 'posting')) return;
            const ask = async () => {
                delete this.postTimers[v.id];
                if (document.hidden) { this.postTimers[v.id] = setTimeout(ask, 8000); return; }
                try { v.posts = (await api.get(`/api/admin/tutorials/videos/${v.id}/posts`)).posts; } catch { /* asked again below */ }
                if (Object.values(v.posts || {}).some((p) => p.status === 'posting')) this.postTimers[v.id] = setTimeout(ask, 8000);
            };
            this.postTimers[v.id] = setTimeout(ask, 8000);
        },
        async disconnectYouTube() {
            if (!(await confirmDialog({ title: 'Disconnect YouTube?', body: 'Videos already posted stay on the channel. Nothing more can be posted until it is connected again.', confirmLabel: 'Disconnect' }))) return;
            try { await api.del('/api/admin/agents/youtube'); this.channels = (await api.get('/api/admin/tutorials/channels')).channels; } catch { this.error = 'Could not do that.'; }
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

        <TutorialLibrary v-if="!loading" :tutorials="tutorials" />

        <!-- Where a finished video can be posted -->
        <section v-if="channels" class="bg-white border border-zinc-200 mb-4">
            <h2 class="px-4 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500">Where a finished video can be posted</h2>
            <div class="p-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div v-for="(c, id) in channels" :key="id" class="border border-zinc-200 p-3 text-sm">
                    <p class="font-medium flex items-center gap-2"><span :class="['w-2 h-2 rounded-full shrink-0', c.connected ? 'bg-emerald-500' : 'bg-zinc-300']"></span>{{ c.name }}</p>
                    <p v-if="c.connected" class="text-xs text-zinc-600 mt-1 break-words">{{ c.account }}</p>
                    <p v-else class="text-xs text-amber-800 mt-1 break-words">{{ c.error }}</p>
                    <template v-if="id === 'youtube'">
                        <a v-if="!c.connected && c.configured" href="/api/admin/agents/youtube/connect" class="mt-2 inline-block bg-zinc-900 text-white px-3 py-2 text-xs">Connect YouTube</a>
                        <button v-if="c.connected" class="mt-2 text-xs underline text-zinc-500" @click="disconnectYouTube">Disconnect</button>
                        <button class="mt-2 ml-3 text-xs underline text-zinc-500" @click="showSetup = !showSetup">{{ showSetup ? 'Hide the set-up steps' : 'How to set it up' }}</button>
                    </template>
                    <router-link v-else-if="!c.connected" to="/admin/agents" class="mt-2 inline-block text-xs underline text-zinc-600">Set it up on Marketing agents</router-link>
                </div>
            </div>
            <div v-if="showSetup" class="px-4 pb-4 text-sm text-zinc-700 max-w-3xl">
                <p class="font-medium mb-2">Setting up YouTube (once)</p>
                <ol class="list-decimal pl-5 space-y-1.5">
                    <li>The shop needs a YouTube <b>channel</b>: sign in to youtube.com with the shop's Google account and create one if it has none.</li>
                    <li>In <b>console.cloud.google.com</b>, open the project the shop's "Sign in with Google" uses (or make one) → <b>APIs &amp; Services → Library</b> → enable <b>YouTube Data API v3</b>.</li>
                    <li><b>APIs &amp; Services → Credentials</b> → the OAuth client (type "Web application") → under <b>Authorised redirect URIs</b> add exactly: <code class="bg-zinc-100 px-1 break-all">{{ channels.youtube.redirect_uri }}</code>
                        <button class="ml-1 underline text-xs" @click="copy(channels.youtube.redirect_uri)">copy</button></li>
                    <li><b>OAuth consent screen</b>: add the scopes <code class="bg-zinc-100 px-1">youtube.upload</code> and <code class="bg-zinc-100 px-1">youtube.readonly</code>. While the app is in "Testing", add the shop's Google account under <b>Test users</b>.</li>
                    <li v-if="!channels.youtube.configured">On the server, set <code class="bg-zinc-100 px-1">YOUTUBE_CLIENT_ID</code> and <code class="bg-zinc-100 px-1">YOUTUBE_CLIENT_SECRET</code> (the same pair as GOOGLE_CLIENT_ID/SECRET works) and redeploy.</li>
                    <li>Press <b>Connect YouTube</b> above, choose the shop's channel and tick every box Google shows.</li>
                </ol>
                <p class="text-xs text-zinc-500 mt-3">A portrait video under three minutes becomes a <b>Short</b> by itself — there is no separate switch. Every upload is marked as AI-made and "not made for kids". If an upload stays locked as private, YouTube has restricted the Google project until it passes YouTube's API audit (requested from the Google Cloud console); until then, post it as "Only me" and make it public in YouTube Studio.</p>
            </div>
        </section>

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
                        <p class="text-xs text-zinc-500">About 2 spoken words a second, or the line is cut off when the clip ends — a 5-second scene holds about 11 words. A video over 15 seconds is made in parts — the first up to 15 seconds, each one after it up to 10 — joined where a scene ends, so keep scenes ending at 15 and 23 in a 30-second script. Say only what the shop really does.</p>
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
                        <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            <label v-for="s in STYLES" :key="s.id" :class="['border px-3 py-2 text-sm cursor-pointer', choose[t.id].style === s.id ? 'border-gold bg-gold/5' : 'border-zinc-300 hover:bg-zinc-50']">
                                <span class="flex items-center gap-2 font-medium"><input v-model="choose[t.id].style" type="radio" :value="s.id" class="w-4 h-4" /> {{ s.label }}</span>
                                <span class="block text-xs text-zinc-500 mt-0.5">{{ s.hint }}</span>
                            </label>
                        </div>
                        <!-- Who presents it: one of the approved stylists, by choice -->
                        <div v-if="['presenter', 'talking'].includes(choose[t.id].style)" class="text-xs text-zinc-600">
                            <p class="mb-1.5">Who presents it</p>
                            <div class="flex flex-wrap gap-2">
                                <button v-if="presenters.length" type="button" :aria-pressed="choose[t.id].presenter === ''" :class="['border px-3 py-2 text-sm text-left min-h-11', choose[t.id].presenter === '' ? 'border-gold bg-gold/5' : 'border-zinc-300 hover:bg-zinc-50']" @click="choose[t.id].presenter = ''">
                                    <span class="block font-medium text-zinc-900">Take turns</span><span class="block text-zinc-500">whoever is next</span>
                                </button>
                                <button v-for="p in presenters" :key="p.id" type="button" :aria-pressed="choose[t.id].presenter === p.id" :class="['border p-1.5 pr-3 text-sm text-left flex items-center gap-2 min-h-11', choose[t.id].presenter === p.id ? 'border-gold bg-gold/5' : 'border-zinc-300 hover:bg-zinc-50']" @click="choose[t.id].presenter = p.id">
                                    <img :src="p.portrait" :alt="p.name" class="w-10 h-12 object-cover object-top bg-zinc-100" loading="lazy" />
                                    <span class="font-medium text-zinc-900">{{ p.name }}</span>
                                </button>
                                <button v-if="presenters.length && choose[t.id].style === 'presenter'" type="button" :aria-pressed="choose[t.id].presenter === 'none'" :class="['border px-3 py-2 text-sm text-left min-h-11', choose[t.id].presenter === 'none' ? 'border-gold bg-gold/5' : 'border-zinc-300 hover:bg-zinc-50']" @click="choose[t.id].presenter = 'none'">
                                    <span class="block font-medium text-zinc-900">A new face</span><span class="block text-zinc-500">invented for this video</span>
                                </button>
                            </div>
                            <p class="text-zinc-500 mt-1.5">
                                <template v-if="!presenters.length">{{ choose[t.id].style === 'talking' ? 'No stylist is approved yet, and talking to the camera needs one. ' : 'No stylist is approved yet, so the presenter is invented each time. ' }}</template>
                                <template v-else-if="choose[t.id].style === 'talking'">She says the whole script herself — listen to it right through before posting. </template>
                                <router-link to="/admin/agents" class="underline">Add a presenter on the Marketing agents page</router-link> — an invented AI stylist, or a real person who has agreed to it. The scripts say "she"; a man you choose is shown in her place.
                            </p>
                        </div>
                        <label v-if="choose[t.id].style === 'website'" class="block text-xs text-zinc-600">Screenshots of the page this explains (from your phone or computer)
                            <input type="file" multiple accept="image/jpeg,image/png,image/webp" class="mt-1 block text-sm" @change="choose[t.id].files = [...($event.target.files || [])].slice(0, 4)" />
                            <span class="block text-zinc-500 mt-0.5">The video shows these on a phone or laptop. Small text can come out blurred or changed — watch it before posting.</span>
                        </label>
                        <label v-if="(t.engines || []).length > 1" class="block text-xs text-zinc-600">Made by
                            <select v-model="choose[t.id].engine" class="mt-1 block w-full sm:w-96 min-w-0 border border-zinc-300 px-3 py-2 text-sm bg-white">
                                <option v-for="e in t.engines" :key="e.id" :value="e.id">{{ e.name }} · about {{ money(e.estimate) }}{{ e.one_pass ? ' · one pass' : (t.seconds > 25 ? ' · three parts' : t.seconds > 15 ? ' · two parts' : '') }}{{ e.problem && e.id !== 'google' ? ' — not for this one' : '' }}</option>
                            </select>
                            <span class="block text-zinc-500 mt-0.5">The other engines make the whole video in one go from a picture (a stylist's portrait, or your screenshots), and each has a longest length.</span>
                        </label>
                        <p v-if="engineProblem(t)" class="text-xs text-red-700">{{ engineProblem(t) }}</p>
                        <div class="flex flex-wrap items-center gap-3">
                            <button class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase disabled:opacity-40 inline-flex items-center gap-2" :disabled="!enabled || !!busy[t.id] || !choose[t.id].formats.length || !!engineProblem(t)" @click="create(t)">
                                <Clapperboard class="w-4 h-4" /> {{ busy[t.id] || 'Create' }}
                            </button>
                            <span class="text-xs text-zinc-500">{{ t.seconds }} seconds · about {{ money(cost(t)) }}{{ engineOf(t)?.one_pass ? ' · one pass, a few minutes' : (t.seconds > 25 ? ' · made in three parts, about six minutes' : t.seconds > 15 ? ' · made in two parts, about three minutes' : ' · about a minute') }}</span>
                        </div>
                    </div>

                    <!-- Videos made -->
                    <div v-if="t.videos.length" class="space-y-2">
                        <p class="text-xs tracking-widest uppercase text-zinc-500">Videos</p>
                        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div v-for="v in t.videos" :key="v.id" class="border border-zinc-200 p-2 text-xs">
                                <p class="font-medium mb-1">{{ v.format === 'portrait' ? 'Portrait' : 'Landscape' }} · {{ v.style }}<template v-if="v.presenter"> · with {{ v.presenter }}</template> · {{ v.seconds }}s<span v-if="v.engine" class="font-normal text-zinc-500"> · {{ v.engine }}</span></p>
                                <p v-if="v.status === 'making'" class="flex items-center gap-1.5 text-zinc-600 py-6 justify-center"><RefreshCw class="w-3.5 h-3.5 animate-spin" /> {{ v.stage === 2 ? 'Making the second part…' : 'Making it…' }}</p>
                                <video v-else-if="v.url" :src="v.url" controls playsinline preload="metadata" :class="['w-full bg-black', v.format === 'portrait' ? 'aspect-[9/16] max-h-96 object-contain' : 'aspect-video']"></video>
                                <p v-if="v.error" :class="['mt-1', v.status === 'failed' ? 'text-red-700' : 'text-amber-800']">{{ v.error }}</p>
                                <div class="flex items-center gap-3 mt-1.5">
                                    <a v-if="v.url" :href="v.url" :download="`blessluxe-${t.key}-${v.format}.mp4`" target="_blank" rel="noopener" class="underline inline-flex items-center gap-1"><Download class="w-3 h-3" /> Download</a>
                                    <span class="text-zinc-400">{{ money(v.cost) }}</span>
                                    <button v-if="v.status !== 'making'" class="ml-auto text-zinc-400 hover:text-red-700" :aria-label="'Delete this video'" @click="removeVideo(t, v)"><Trash2 class="w-3.5 h-3.5" /></button>
                                </div>

                                <!-- Post it: one channel per press -->
                                <div v-if="v.status === 'ready' && v.url && channels" class="mt-2 pt-2 border-t border-zinc-100">
                                    <p class="text-[11px] text-zinc-500 mb-1.5">Post it to</p>
                                    <div class="flex flex-wrap gap-1.5">
                                        <template v-for="(c, id) in channels" :key="id">
                                            <a v-if="postOf(v, id)?.status === 'posted'" :href="postOf(v, id).permalink || '#'" target="_blank" rel="noopener" class="inline-flex items-center gap-1 border border-emerald-300 bg-emerald-50 text-emerald-800 px-2 py-1.5"><Check class="w-3 h-3" /> {{ c.name }} <ExternalLink v-if="postOf(v, id).permalink" class="w-3 h-3" /></a>
                                            <span v-else-if="postOf(v, id)?.status === 'posting'" class="inline-flex items-center gap-1 border border-zinc-300 px-2 py-1.5 text-zinc-600"><RefreshCw class="w-3 h-3 animate-spin" /> {{ c.name }}…</span>
                                            <button v-else :disabled="!c.connected" :title="c.connected ? '' : c.error" @click="openPost(t, v, id)"
                                                :class="['inline-flex items-center gap-1 border px-2 py-1.5 disabled:opacity-40 disabled:cursor-not-allowed', posting?.video === v.id && posting.platform === id ? 'border-zinc-900 bg-zinc-900 text-white' : postOf(v, id)?.status === 'failed' ? 'border-red-300 text-red-800' : 'border-zinc-300 hover:border-zinc-600']">
                                                <Send class="w-3 h-3" /> {{ c.name }}{{ postOf(v, id)?.status === 'failed' ? ' — try again' : '' }}
                                            </button>
                                        </template>
                                    </div>
                                    <p v-for="(p, id) in v.posts || {}" :key="id" v-show="p.error && p.status !== 'posted'" :class="['mt-1', p.status === 'failed' ? 'text-red-700' : 'text-zinc-600']">{{ channels[id]?.name }}: {{ p.error }}</p>

                                    <!-- TikTok: its own screen, every choice a person's -->
                                    <TikTokPost v-if="posting?.video === v.id && posting.platform === 'tiktok'" class="mt-2" :item="asItem(t, v)" :post-url="`/api/admin/tutorials/videos/${v.id}/tiktok`" @close="posting = null" @done="tiktokDone(v, $event)" />

                                    <!-- Facebook, Instagram, YouTube: the words, then the button -->
                                    <div v-else-if="posting?.video === v.id" class="mt-2 border border-zinc-300 bg-zinc-50 p-3 space-y-2">
                                        <p class="font-medium text-sm">Post to {{ channels[posting.platform].name }} <span class="font-normal text-zinc-500">· {{ channels[posting.platform].account }}</span></p>
                                        <template v-if="posting.platform === 'youtube'">
                                            <label class="block"><span class="block text-zinc-600 mb-1">Title ({{ posting.title.length }}/100)</span>
                                                <input v-model="posting.title" maxlength="100" class="w-full border border-zinc-300 px-2 py-1.5 text-sm bg-white" /></label>
                                            <label class="block"><span class="block text-zinc-600 mb-1">Who can see it</span>
                                                <select v-model="posting.privacy" class="w-full border border-zinc-300 px-2 py-1.5 text-sm bg-white">
                                                    <option value="" disabled>Choose…</option>
                                                    <option v-for="(label, val) in channels.youtube.privacy" :key="val" :value="val">{{ label }}</option>
                                                </select></label>
                                        </template>
                                        <label class="block"><span class="block text-zinc-600 mb-1">{{ posting.platform === 'youtube' ? 'Description' : 'Caption' }}</span>
                                            <textarea v-model="posting.caption" rows="6" maxlength="2200" class="w-full border border-zinc-300 px-2 py-1.5 text-sm bg-white"></textarea></label>
                                        <p class="text-[11px] text-zinc-500">
                                            <template v-if="posting.platform === 'youtube'">{{ v.format === 'portrait' ? 'Portrait: it goes up as a Short.' : 'Landscape: it goes up as an ordinary video.' }} Marked as AI-made and not made for kids.</template>
                                            <template v-else>"Video made with AI." is added at the end. {{ posting.platform === 'instagram' ? 'Instagram takes a minute or two to prepare a reel — this page keeps asking.' : '' }}</template>
                                        </p>
                                        <p v-if="postError" class="text-red-700" role="alert">{{ postError }}</p>
                                        <div class="flex gap-2">
                                            <button :disabled="!!sending || !posting.caption.trim()" @click="sendPost(v)" class="bg-zinc-900 text-white px-4 py-2 text-xs disabled:opacity-50 inline-flex items-center gap-1.5"><Send class="w-3 h-3" /> {{ sending ? 'Posting…' : 'Post now' }}</button>
                                            <button :disabled="!!sending" @click="posting = null" class="border border-zinc-300 px-4 py-2 text-xs">Cancel</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <p class="text-[11px] text-zinc-500">Watch and listen before posting: nothing checks a video for you. Posting from here marks it as AI-made; if you download it and post by hand, switch on the platform's "AI-generated" label yourself.</p>
                    </div>
                </div>
            </article>
        </div>
    </div>
</template>
