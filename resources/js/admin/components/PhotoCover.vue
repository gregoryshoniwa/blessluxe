<script>
/**
 * Cover part of a product photo before it is uploaded — a supplier's logo, a size
 * label, a price sticker. Staff drag a box over it and choose what goes there: our
 * own logo on a cream plate, or a soft blur of what was underneath.
 *
 * It is done in the browser on the photo's own pixels, so it is free, instant and
 * exact — nothing else in the picture changes (the AI "restore" in the product
 * editor can also remove a logo, but it redraws the whole photo and costs money).
 * The covered picture replaces the original in the form; the original is never
 * uploaded.
 */
import { X } from 'lucide-vue-next';

const CREAM = '#FDF8F3';
const MAX = 2000;   // the longest edge kept (the form shrinks to 1600 on upload anyway)

export default {
    name: 'PhotoCover',
    components: { X },
    props: {
        photo: { type: Object, required: true },        // { file, url }
        start: { type: Array, default: () => [] },      // the boxes used on the last photo, as fractions
    },
    emits: ['done', 'close'],
    data() {
        return { boxes: this.start.map((b) => ({ ...b })), drawing: null, mode: 'logo', busy: false, error: '', blob: null, shown: '' };
    },
    async mounted() {
        try {
            // A new photo is a File; one already saved is fetched, so the canvas can read it.
            this.blob = this.photo.file || await (await fetch(this.photo.url)).blob();
            this.shown = URL.createObjectURL(this.blob);
        } catch { this.error = 'This photo could not be opened.'; }
        window.addEventListener('keydown', this.onKey);
    },
    beforeUnmount() {
        if (this.shown) URL.revokeObjectURL(this.shown);
        window.removeEventListener('keydown', this.onKey);
    },
    methods: {
        onKey(e) { if (e.key === 'Escape') this.$emit('close'); },
        at(e) {
            const r = this.$refs.pad.getBoundingClientRect();
            return { x: Math.min(1, Math.max(0, (e.clientX - r.left) / r.width)), y: Math.min(1, Math.max(0, (e.clientY - r.top) / r.height)) };
        },
        down(e) {
            if (e.target.closest('button')) return;
            const p = this.at(e);
            this.drawing = { ax: p.x, ay: p.y, x: p.x, y: p.y, w: 0, h: 0 };
            this.$refs.pad.setPointerCapture?.(e.pointerId);
        },
        moveTo(e) {
            if (!this.drawing) return;
            const p = this.at(e), d = this.drawing;
            Object.assign(d, { x: Math.min(d.ax, p.x), y: Math.min(d.ay, p.y), w: Math.abs(p.x - d.ax), h: Math.abs(p.y - d.ay) });
        },
        up() {
            const d = this.drawing;
            this.drawing = null;
            if (d && d.w > 0.02 && d.h > 0.02) this.boxes.push({ x: d.x, y: d.y, w: d.w, h: d.h });
        },
        style(b) { return { left: b.x * 100 + '%', top: b.y * 100 + '%', width: b.w * 100 + '%', height: b.h * 100 + '%' }; },
        async apply() {
            if (!this.boxes.length || this.busy) return;
            this.busy = true; this.error = '';
            try {
                const bitmap = await createImageBitmap(this.blob, { imageOrientation: 'from-image' });
                const scale = Math.min(1, MAX / Math.max(bitmap.width, bitmap.height));
                const W = Math.round(bitmap.width * scale), H = Math.round(bitmap.height * scale);
                const canvas = document.createElement('canvas');
                canvas.width = W; canvas.height = H;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(bitmap, 0, 0, W, H);
                bitmap.close?.();

                let logo = null;
                if (this.mode === 'logo') {
                    logo = new Image();
                    logo.src = '/logo-header.png';
                    await logo.decode();
                }
                for (const b of this.boxes) {
                    const x = Math.round(b.x * W), y = Math.round(b.y * H), w = Math.max(2, Math.round(b.w * W)), h = Math.max(2, Math.round(b.h * H));
                    if (logo) {
                        ctx.fillStyle = CREAM;
                        ctx.fillRect(x, y, w, h);
                        const pad = Math.min(w, h) * 0.12;
                        const k = Math.min((w - pad * 2) / logo.naturalWidth, (h - pad * 2) / logo.naturalHeight);
                        const lw = logo.naturalWidth * k, lh = logo.naturalHeight * k;
                        ctx.drawImage(logo, x + (w - lw) / 2, y + (h - lh) / 2, lw, lh);
                    } else {
                        // A blur without canvas filters (Safari): shrink the patch to a few pixels and stretch it back.
                        const tiny = document.createElement('canvas');
                        tiny.width = Math.max(2, Math.round(w / Math.max(w, h) * 6)); tiny.height = Math.max(2, Math.round(h / Math.max(w, h) * 6));
                        tiny.getContext('2d').drawImage(canvas, x, y, w, h, 0, 0, tiny.width, tiny.height);
                        ctx.imageSmoothingEnabled = true; ctx.imageSmoothingQuality = 'high';
                        ctx.drawImage(tiny, 0, 0, tiny.width, tiny.height, x, y, w, h);
                    }
                }
                const out = await new Promise((ok) => canvas.toBlob(ok, 'image/jpeg', 0.92));
                if (!out) throw new Error('no picture');
                this.$emit('done', new File([out], 'photo.jpg', { type: 'image/jpeg' }), this.boxes.map((b) => ({ ...b })));
            } catch { this.error = 'The photo could not be covered in this browser. Try another photo or browser.'; }
            finally { this.busy = false; }
        },
    },
};
</script>

<template>
    <div class="fixed inset-0 z-50 bg-black/70 flex items-center justify-center p-3" @click.self="$emit('close')">
        <div class="bg-white w-full max-w-2xl max-h-[94dvh] flex flex-col" role="dialog" aria-label="Cover part of the photo">
            <div class="flex items-center justify-between px-4 py-3 border-b border-zinc-200">
                <div>
                    <h3 class="text-sm font-medium">Cover a logo or label</h3>
                    <p class="text-xs text-zinc-500">Drag a box over what should not be seen. You can draw more than one.</p>
                </div>
                <button class="w-10 h-10 inline-flex items-center justify-center text-zinc-500 hover:text-black" aria-label="Close" @click="$emit('close')"><X class="w-5 h-5" /></button>
            </div>

            <div class="flex-1 min-h-0 overflow-auto bg-zinc-100 p-3 flex justify-center">
                <div v-if="shown" ref="pad" class="relative inline-block self-start select-none cursor-crosshair" style="touch-action: none"
                    @pointerdown.prevent="down" @pointermove="moveTo" @pointerup="up" @pointercancel="up">
                    <img :src="shown" alt="" draggable="false" class="block max-w-full max-h-[62dvh] pointer-events-none" />
                    <div v-for="(b, i) in boxes" :key="i" class="absolute overflow-hidden outline outline-1 outline-black/40" :style="style(b)">
                        <div v-if="mode === 'logo'" class="w-full h-full flex items-center justify-center p-[12%]" style="background: #FDF8F3"><img src="/logo-header.png" alt="" class="max-w-full max-h-full object-contain pointer-events-none" /></div>
                        <div v-else class="w-full h-full backdrop-blur-xl bg-white/10"></div>
                        <button class="absolute top-0 right-0 w-7 h-7 bg-black text-white inline-flex items-center justify-center" aria-label="Remove this box" @click.stop="boxes.splice(i, 1)"><X class="w-3.5 h-3.5" /></button>
                    </div>
                    <div v-if="drawing" class="absolute border-2 border-dashed border-gold bg-gold/20" :style="style(drawing)"></div>
                </div>
                <p v-else-if="!error" class="text-xs text-zinc-500 py-10">Opening the photo…</p>
            </div>

            <div class="px-4 py-3 border-t border-zinc-200 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                <label class="flex items-center gap-1.5"><input v-model="mode" type="radio" value="logo" /> Our logo</label>
                <label class="flex items-center gap-1.5"><input v-model="mode" type="radio" value="blur" /> Blur it out</label>
                <button v-if="boxes.length" class="text-xs text-zinc-500 underline hover:text-black" @click="boxes = []">Clear the boxes</button>
                <span v-if="error" class="text-xs text-red-700">{{ error }}</span>
                <span class="ml-auto flex gap-2">
                    <button class="border border-zinc-300 px-4 py-2 hover:bg-zinc-50" @click="$emit('close')">Cancel</button>
                    <button class="bg-gold text-white px-4 py-2 disabled:opacity-40" :disabled="!boxes.length || busy || !shown" @click="apply">{{ busy ? 'Covering…' : 'Cover it' }}</button>
                </span>
            </div>
        </div>
    </div>
</template>
