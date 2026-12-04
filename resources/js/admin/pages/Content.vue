<script>
import { api } from '../../lib/api.js';
import { confirmDialog, toast } from '../../lib/dialog.js';
import IconButton from '../components/IconButton.vue';
import SitePictures from '../components/SitePictures.vue';
import { Pencil, Trash2, Plus, Image as ImageIcon, Upload, ArrowLeft, ArrowRight, Sparkles } from 'lucide-vue-next';

export default {
    name: 'AdminContent',
    components: { IconButton, SitePictures, Pencil, Trash2, Plus, ImageIcon, Upload, ArrowLeft, ArrowRight, Sparkles },
    data() {
        return {
            tab: 'hero',
            siteLinks: [],           // every fixed nav/footer link with its state
            savingLinks: false,
            shopInfo: [],            // the details the Contact and policy pages quote
            savingInfo: false,
            homeTiles: [],           // the home page's department tiles and their pictures
            tileMax: 6,
            tileBusy: '',
            aiTile: '',              // the tile whose AI panel is open
            aiSlide: false,          // the hero form's AI panel
            announcements: [],
            loading: true,
            showForm: false,
            editingId: null,
            form: this.emptyForm(),
            file: null,
            saving: false,
            error: '',
        };
    },
    computed: {
        forTab() {
            return this.announcements.filter((a) => a.position === this.tab);
        },
    },
    mounted() { this.fetchAll(); },
    methods: {
        /** One switch at a time — there is no Save button to forget. */
        async toggleLink(l) {
            this.savingLinks = true;
            try {
                const d = await api.put('/api/admin/site-links', { links: { [l.key]: !l.shown } });
                this.siteLinks = d.links || this.siteLinks;
                toast(`${l.label} is now ${l.shown ? 'hidden' : 'showing'}`);
            } catch { toast('Could not change that.', { tone: 'error' }); }
            finally { this.savingLinks = false; }
        },
        linksIn(group) { return this.siteLinks.filter((l) => l.group === group); },
        /** Several pictures at once; each is its own upload so one bad file doesn't sink the rest. */
        async addTileImages(t, e) {
            const files = [...(e.target.files || [])].slice(0, this.tileMax - t.images.length);
            e.target.value = '';
            if (!files.length) return;
            this.tileBusy = t.key;
            let failed = 0;
            for (const file of files) {
                try {
                    const fd = new FormData();
                    fd.append('key', t.key);
                    fd.append('image', file);
                    this.homeTiles = (await api.post('/api/admin/home-tiles/images', fd)).tiles || this.homeTiles;
                } catch (err) { failed++; if (failed === 1) toast(err?.payload?.error || err?.payload?.message || 'Could not upload a picture.', { tone: 'error' }); }
            }
            if (files.length > failed) toast(`${files.length - failed} picture${files.length - failed === 1 ? '' : 's'} added to ${t.label}`);
            this.tileBusy = '';
        },
        async setTileImages(t, images) {
            this.tileBusy = t.key;
            try { this.homeTiles = (await api.put('/api/admin/home-tiles', { key: t.key, images })).tiles || this.homeTiles; }
            catch { toast('Could not change that.', { tone: 'error' }); }
            finally { this.tileBusy = ''; }
        },
        /** A starting description for a tile's AI picture — staff change it as they like. */
        tileIdea(t) {
            const name = t.label.toLowerCase();
            if (t.key === 'series') return 'A stylish woman in an elegant occasion outfit, outdoors at golden hour, confident and joyful.';
            if (t.key === 'hive') return 'Three stylish friends in elegant outfits laughing together, a candid moment in warm evening light.';
            if (name.includes('child') || name.includes('kid')) return "A neatly styled flat-lay of children's occasion clothes and small shoes on cream linen, soft daylight.";
            if (name.includes('men') && !name.includes('women')) return 'A well-dressed man in a tailored suit, standing in a bright modern interior, calm and assured.';
            return 'A stylish woman in an elegant dress, standing in a sunlit interior, poised and graceful.';
        },
        /** Put a library picture on a tile. The server looks the picture up by id — no address is sent. */
        async useOnTile(t, picture) {
            this.tileBusy = t.key;
            try {
                this.homeTiles = (await api.post(`/api/admin/site-pictures/${picture.id}/tile`, { key: t.key })).tiles || this.homeTiles;
                toast(`Added to ${t.label}`);
                this.aiTile = '';
            } catch (err) { toast(err?.payload?.error || 'Could not add that picture.', { tone: 'error' }); }
            finally { this.tileBusy = ''; }
        },
        useOnSlide(picture) {
            this.form.media_url = picture.url;
            this.form.media_type = 'image';
            this.file = null;
            this.aiSlide = false;
        },
        moveTileImage(t, i, by) {
            const next = [...t.images];
            const [img] = next.splice(i, 1);
            next.splice(i + by, 0, img);
            this.setTileImages(t, next);
        },
        async removeTileImage(t, i) {
            if (!(await confirmDialog({ title: 'Remove this picture?', body: t.images[i].includes('/ai/site/') ? `It comes off the ${t.label} tile. It stays in the AI pictures made before, so it can be used again.` : `It comes off the ${t.label} tile and is deleted.`, confirmLabel: 'Remove', tone: 'danger' }))) return;
            this.setTileImages(t, t.images.filter((_, k) => k !== i));
        },
        /** Saved together — they're one set of facts, not eight settings. */
        async saveInfo() {
            this.savingInfo = true;
            try {
                const info = {};
                for (const f of this.shopInfo) info[f.key] = f.value ?? '';
                this.shopInfo = (await api.put('/api/admin/shop-info', { info })).fields || this.shopInfo;
                toast('Contact details saved');
            } catch { toast('Could not save those.', { tone: 'error' }); }
            finally { this.savingInfo = false; }
        },
        emptyForm() {
            return {
                position: 'hero', media_type: 'image', media_url: '',
                poster_url: '', heading: '', subheading: '', cta_label: '', cta_href: '',
                text_align: 'center', sort_order: 0, is_active: true,
                starts_at: '', ends_at: '',
            };
        },
        async fetchAll() {
            this.loading = true;
            try {
                try {
                    this.siteLinks = (await api.get('/api/admin/site-links')).links || [];
                    this.shopInfo = (await api.get('/api/admin/shop-info')).fields || [];
                    const t = await api.get('/api/admin/home-tiles');
                    this.homeTiles = t.tiles || [];
                    this.tileMax = t.max || 6;
                } catch { this.siteLinks = []; }
                const d = await api.get('/api/admin/announcements');
                this.announcements = d.announcements;
            } finally { this.loading = false; }
        },
        startNew() {
            this.editingId = null;
            this.form = this.emptyForm();
            this.form.position = this.tab;
            this.form.sort_order = (this.forTab.at(-1)?.sort_order ?? 0) + 1;
            this.file = null;
            this.aiSlide = false;
            this.showForm = true; this.error = '';
        },
        startEdit(a) {
            this.editingId = a.id;
            this.form = {
                ...a,
                starts_at: a.starts_at?.slice(0, 16) || '',
                ends_at:   a.ends_at?.slice(0, 16)   || '',
            };
            this.file = null;
            this.showForm = true; this.error = '';
        },
        cancel() { this.showForm = false; this.error = ''; },
        async save() {
            this.saving = true; this.error = '';
            try {
                const fd = new FormData();
                for (const [k, v] of Object.entries(this.form)) {
                    if (v === null || v === undefined || v === '') continue;
                    fd.append(k, typeof v === 'boolean' ? (v ? '1' : '0') : v);
                }
                if (this.file) fd.append('media_file', this.file);
                // Laravel doesn't honour FormData for PUT — use POST + _method override.
                if (this.editingId) fd.append('_method', 'PUT');
                const path = this.editingId
                    ? `/api/admin/announcements/${this.editingId}`
                    : '/api/admin/announcements';
                await api.post(path, fd);
                this.showForm = false;
                await this.fetchAll();
            } catch (e) {
                this.error = e.payload?.error
                    || (e.payload?.errors && Object.values(e.payload.errors)[0]?.[0])
                    || 'Could not save.';
            } finally { this.saving = false; }
        },
        async remove(a) {
            if (!await confirmDialog({ title: `Delete this ${a.position} slide?`, confirmLabel: 'Delete', tone: 'danger' })) return;
            await api.del(`/api/admin/announcements/${a.id}`);
            await this.fetchAll();
        },
        fmtDate(iso) { return iso ? new Date(iso).toLocaleDateString() : '—'; },
    },
};
</script>

<template>
    <div>
        <header class="flex flex-wrap items-center justify-between gap-3 mb-8">
            <div>
                <p class="text-xs tracking-widest uppercase text-zinc-500">Storefront content</p>
                <h1 class="text-2xl font-semibold">Announcements & Hero Slides</h1>
            </div>
            <button v-if="tab === 'hero' || tab === 'top_bar'" @click="startNew" class="bg-gold text-white px-5 py-2 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark inline-flex items-center gap-2">
                <Plus class="w-4 h-4" /> New {{ tab === 'hero' ? 'Slide' : 'Bar' }}
            </button>
        </header>

        <div class="flex gap-1 mb-6 text-xs tracking-widest uppercase border-b border-zinc-200">
            <button @click="tab = 'hero'" :class="['px-4 py-2', tab === 'hero' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']">Hero slides</button>
            <button @click="tab = 'top_bar'" :class="['px-4 py-2', tab === 'top_bar' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']">Top bar</button>
            <button @click="tab = 'links'" :class="['px-4 py-2', tab === 'links' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']">Menu & footer links</button>
            <button @click="tab = 'tiles'" :class="['px-4 py-2', tab === 'tiles' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']">Home tiles</button>
            <button @click="tab = 'info'" :class="['px-4 py-2', tab === 'info' ? 'border-b-2 border-gold text-gold' : 'text-zinc-500 hover:text-black']">Contact details</button>
        </div>

        <!-- The home page's "Shop by department" tiles. More than one picture
             and the tile cross-fades between them, first picture first. -->
        <section v-if="tab === 'tiles'" class="bg-white border border-zinc-200">
            <p class="px-5 py-4 text-sm text-zinc-600 border-b border-zinc-200 max-w-3xl">
                Pictures for the tiles under "Shop by department" on the home page. Give a tile two or more and it slowly cross-fades between them. Portrait <strong>3:4</strong> fits exactly; keep faces in the top two-thirds — the name sits across the bottom. Up to {{ tileMax }} per tile.
            </p>
            <div class="divide-y divide-zinc-200">
                <div v-for="t in homeTiles" :key="t.key" class="p-5">
                    <div class="flex flex-wrap items-baseline justify-between gap-2 mb-3">
                        <div>
                            <p class="text-sm font-semibold">{{ t.label }}</p>
                            <p class="text-xs text-zinc-500">{{ t.hint }}</p>
                        </div>
                        <span class="text-xs text-zinc-500">{{ t.images.length }} / {{ tileMax }}</span>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <div v-for="(img, i) in t.images" :key="img" class="w-28">
                            <div class="relative aspect-[3/4] bg-zinc-100 border border-zinc-200 overflow-hidden">
                                <img :src="img" :alt="`${t.label} picture ${i + 1}`" class="w-full h-full object-cover object-top" />
                                <span v-if="i === 0" class="absolute top-1 left-1 bg-black/70 text-white text-[9px] tracking-widest uppercase px-1.5 py-0.5">First</span>
                            </div>
                            <div class="flex items-center justify-between mt-1">
                                <IconButton label="Show earlier" :disabled="i === 0 || tileBusy === t.key" @click="moveTileImage(t, i, -1)"><ArrowLeft class="w-4 h-4" /></IconButton>
                                <IconButton label="Remove" tone="danger" :disabled="tileBusy === t.key" @click="removeTileImage(t, i)"><Trash2 class="w-4 h-4" /></IconButton>
                                <IconButton label="Show later" :disabled="i === t.images.length - 1 || tileBusy === t.key" @click="moveTileImage(t, i, 1)"><ArrowRight class="w-4 h-4" /></IconButton>
                            </div>
                        </div>
                        <label v-if="t.images.length < tileMax" :class="['w-28 aspect-[3/4] border-2 border-dashed border-zinc-300 flex flex-col items-center justify-center gap-1 text-xs text-zinc-500 text-center px-2', tileBusy ? 'opacity-50' : 'cursor-pointer hover:border-zinc-500 hover:text-black']">
                            <Upload class="w-5 h-5" />
                            {{ tileBusy === t.key ? 'Uploading…' : 'Add pictures' }}
                            <input type="file" multiple accept="image/jpeg,image/png,image/webp" class="hidden" :disabled="!!tileBusy" @change="addTileImages(t, $event)" />
                        </label>
                        <button v-if="t.images.length < tileMax && aiTile !== t.key" @click="aiTile = t.key" :disabled="!!tileBusy"
                            class="w-28 aspect-[3/4] border-2 border-dashed border-gold/50 flex flex-col items-center justify-center gap-1 text-xs text-gold-dark text-center px-2 hover:border-gold disabled:opacity-50">
                            <Sparkles class="w-5 h-5" />
                            Make with AI or reuse one
                        </button>
                    </div>
                    <SitePictures v-if="aiTile === t.key" class="mt-4" shape="3:4" :suggestion="tileIdea(t)" :for-label="`the ${t.label} tile`" :tile-key="t.key" :busy="tileBusy === t.key"
                        @pick="useOnTile(t, $event)" @close="aiTile = ''" />
                </div>
            </div>
        </section>

        <!-- What the Contact page offers and the policy pages quote. A blank
             field is simply not shown to shoppers: a phone number that rings
             out is worse than no phone number. -->
        <section v-if="tab === 'info'" class="bg-white border border-zinc-200">
            <p class="px-5 py-4 text-sm text-zinc-600 border-b border-zinc-200 max-w-3xl">
                These appear on the Contact page and in the terms. Leave anything blank that you don't want offered — shoppers only see what's filled in.
            </p>
            <div class="p-5 grid sm:grid-cols-2 gap-4">
                <label v-for="f in shopInfo" :key="f.key" class="flex flex-col gap-1">
                    <span class="text-xs tracking-widest uppercase text-zinc-500">{{ f.label }}</span>
                    <input v-model="f.value" type="text" maxlength="300" class="border border-zinc-300 px-3 py-2 text-sm" />
                    <span class="text-xs text-zinc-500">{{ f.hint }}</span>
                </label>
            </div>
            <div class="px-5 pb-5 flex justify-end">
                <button @click="saveInfo" :disabled="savingInfo" class="bg-gold text-white px-5 py-2 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark disabled:opacity-50">
                    {{ savingInfo ? 'Saving…' : 'Save details' }}
                </button>
            </div>
        </section>

        <!-- Which fixed links the shop shows. Everything optional ships hidden:
             most of these point at pages that don't exist yet, and Hive and the
             Show Room are the owner's to launch. -->
        <section v-if="tab === 'links'" class="bg-white border border-zinc-200">
            <p class="px-5 py-4 text-sm text-zinc-600 border-b border-zinc-200 max-w-3xl">
                Switch a link on when its page is ready. Hiding one only takes it out of the menu — anyone with the address can still open it.
            </p>
            <div v-for="group in ['header', 'help', 'company']" :key="group">
                <h2 class="px-5 py-3 border-b border-zinc-200 text-xs tracking-widest uppercase text-zinc-500 bg-zinc-50">
                    {{ group === 'header' ? 'Main menu' : group === 'help' ? 'Footer · Help' : 'Footer · Company' }}
                </h2>
                <label
                    v-for="l in linksIn(group)"
                    :key="l.key"
                    class="flex items-center gap-4 px-5 py-3 border-b border-zinc-100 last:border-0 cursor-pointer hover:bg-zinc-50"
                >
                    <input type="checkbox" :checked="l.shown" :disabled="savingLinks" @change="toggleLink(l)" class="accent-gold w-4 h-4" />
                    <span class="text-sm font-medium min-w-[12rem]">{{ l.label }}</span>
                    <code class="text-xs text-zinc-500">{{ l.href }}</code>
                    <span :class="['ml-auto text-[10px] tracking-widest uppercase px-2 py-1', l.shown ? 'bg-emerald-100 text-emerald-700' : 'bg-zinc-100 text-zinc-500']">
                        {{ l.shown ? 'Showing' : 'Hidden' }}
                    </span>
                </label>
            </div>
        </section>

        <section v-if="showForm" class="bg-white border border-gold/30 p-5 mb-6">
            <h2 class="font-semibold mb-3">{{ editingId ? 'Edit slide' : 'New slide' }}</h2>
            <div class="grid grid-cols-2 gap-3">
                <select v-model="form.position" class="border border-zinc-300 px-3 py-2">
                    <option value="hero">Hero</option>
                    <option value="top_bar">Top bar</option>
                </select>
                <select v-model="form.media_type" class="border border-zinc-300 px-3 py-2">
                    <option value="image">Image</option>
                    <option value="video">Video</option>
                    <option value="gif">GIF</option>
                </select>
                <div class="col-span-2">
                    <label class="text-xs tracking-widest uppercase text-zinc-500 mb-1 block">Media URL or upload</label>
                    <input v-model="form.media_url" placeholder="https://… or /storage/announcements/…" class="border border-zinc-300 px-3 py-2 w-full font-mono text-xs" />
                    <label class="mt-1 inline-flex items-center gap-2 text-xs text-zinc-500 cursor-pointer">
                        <Upload class="w-3 h-3" /> Upload from disk
                        <input type="file" accept="image/*,video/*" class="hidden" @change="file = $event.target.files[0]" />
                        <span v-if="file" class="text-emerald-600">· {{ file.name }}</span>
                    </label>
                    <button v-if="form.position === 'hero' && !aiSlide" type="button" @click="aiSlide = true" class="mt-1 ml-4 inline-flex items-center gap-2 text-xs text-gold-dark hover:underline">
                        <Sparkles class="w-3 h-3" /> Make with AI or reuse one
                    </button>
                    <SitePictures v-if="form.position === 'hero' && aiSlide" class="mt-3" shape="16:9" for-label="this slide"
                        suggestion="A stylish woman in a flowing gown walking through a sunlit colonnade, seen from the side, with calm open space beside her."
                        @pick="useOnSlide" @close="aiSlide = false" />
                    <img v-if="form.media_url && form.media_type !== 'video' && !file" :src="form.media_url" alt="The slide's picture" class="mt-3 w-full max-w-md aspect-video object-cover object-top border border-zinc-200" />
                </div>
                <input v-model="form.heading" placeholder="Heading" class="border border-zinc-300 px-3 py-2 col-span-2" />
                <input v-model="form.subheading" placeholder="Subheading" class="border border-zinc-300 px-3 py-2 col-span-2" />
                <input v-model="form.cta_label" placeholder="CTA label (e.g. Shop Collection)" class="border border-zinc-300 px-3 py-2" />
                <input v-model="form.cta_href" placeholder="CTA link (e.g. /shop?heading=women)" class="border border-zinc-300 px-3 py-2" />
                <select v-model="form.text_align" class="border border-zinc-300 px-3 py-2">
                    <option value="left">Left aligned</option>
                    <option value="center">Centred</option>
                    <option value="right">Right aligned</option>
                </select>
                <input v-model.number="form.sort_order" type="number" placeholder="Sort order" class="border border-zinc-300 px-3 py-2" />
                <input v-model="form.starts_at" type="datetime-local" class="border border-zinc-300 px-3 py-2" />
                <input v-model="form.ends_at" type="datetime-local" class="border border-zinc-300 px-3 py-2" />
                <label class="col-span-2 flex items-center gap-2 text-sm">
                    <input type="checkbox" v-model="form.is_active" /> Active
                </label>
            </div>
            <p v-if="error" class="text-sm text-red-600 mt-3">{{ error }}</p>
            <div class="flex justify-end gap-2 mt-4">
                <button @click="cancel" class="px-4 py-2 text-xs tracking-widest uppercase text-zinc-600">Cancel</button>
                <button @click="save" :disabled="saving" class="bg-gold text-white px-4 py-2 text-xs font-semibold tracking-widest uppercase hover:bg-gold-dark disabled:opacity-50">
                    {{ saving ? 'Saving…' : 'Save' }}
                </button>
            </div>
        </section>

        <div v-if="loading" class="text-zinc-400 text-sm">Loading…</div>

        <div v-else-if="!forTab.length" class="bg-white border border-zinc-200 p-12 text-center text-zinc-400">
            No {{ tab === 'hero' ? 'hero slides' : 'top-bar messages' }} yet.
        </div>

        <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div v-for="a in forTab" :key="a.id" class="bg-white border border-zinc-200 overflow-hidden">
                <div v-if="a.media_url" class="aspect-[16/7] bg-zinc-100 overflow-hidden">
                    <video v-if="a.media_type === 'video'" :src="a.media_url" :poster="a.poster_url" class="w-full h-full object-cover" muted loop />
                    <img v-else :src="a.media_url" :alt="a.heading || ''" class="w-full h-full object-cover object-top" />
                </div>
                <div class="p-4">
                    <div class="flex items-center gap-2 mb-2 flex-wrap">
                        <span class="text-[10px] tracking-widest uppercase bg-zinc-100 px-2 py-0.5">{{ a.position }}</span>
                        <span :class="['text-[10px] tracking-widest uppercase px-2 py-0.5', a.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-zinc-100 text-zinc-600']">
                            {{ a.is_active ? 'active' : 'hidden' }}
                        </span>
                        <span class="text-[10px] text-zinc-500">#{{ a.sort_order }}</span>
                    </div>
                    <p class="font-medium">{{ a.heading || '(no heading)' }}</p>
                    <p class="text-xs text-zinc-500">{{ a.subheading || '—' }}</p>
                    <p v-if="a.cta_label" class="text-xs text-gold-dark mt-1">
                        {{ a.cta_label }}<span v-if="a.cta_href" class="text-zinc-400 ml-1 font-mono">→ {{ a.cta_href }}</span>
                    </p>
                    <p class="text-[10px] tracking-widest uppercase text-zinc-400 mt-2">
                        {{ a.starts_at ? `from ${fmtDate(a.starts_at)}` : '' }}
                        {{ a.ends_at ? `to ${fmtDate(a.ends_at)}` : '' }}
                    </p>
                    <div class="flex justify-end gap-1 mt-3">
                        <IconButton label="Edit slide" @click="startEdit(a)">
                            <Pencil class="w-4 h-4" />
                        </IconButton>
                        <IconButton label="Delete slide" tone="danger" @click="remove(a)">
                            <Trash2 class="w-4 h-4" />
                        </IconButton>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
