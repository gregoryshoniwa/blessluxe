<script>
/**
 * The screen a person fills in to put ONE approved draft on the shop's TikTok.
 *
 * Every control here is one TikTok's "content sharing guidelines" require of an
 * app that posts, and its reviewers check each of them — don't tidy any away:
 *   - the account it will post to, by name, asked from TikTok as the screen opens
 *   - a preview of the content
 *   - a caption the person can change
 *   - who can see it: TikTok's own list for this account, with NOTHING chosen
 *   - comments / duet / stitch: all OFF until ticked, greyed out when the account
 *     has them switched off; a picture post offers comments only
 *   - "discloses commercial content": off until switched on; then Your brand
 *     and/or Branded content, at least one, and branded content can't be private
 *   - the consent line, in TikTok's exact words, changing with those choices
 *   - nothing is sent until the Post button is pressed
 *   - afterwards: "it may take a few minutes", and the page keeps asking how it went
 */
import { api } from '../../lib/api.js';
import { RefreshCw, Send, X } from 'lucide-vue-next';

const MUSIC = 'https://www.tiktok.com/legal/page/global/music-usage-confirmation/en';
const BRANDED = 'https://www.tiktok.com/legal/page/global/bc-policy/en';

export default {
    name: 'TikTokPost',
    components: { RefreshCw, Send, X },
    // `postUrl`: where the choices are sent when the thing being posted is not a draft (a tutorial video).
    props: { item: { type: Object, required: true }, postUrl: { type: String, default: '' } },
    emits: ['close', 'done'],
    data() {
        return {
            loading: true, creator: null, problem: '',
            caption: this.item.variants?.tiktok || this.item.caption || '',
            privacy: '',                                   // deliberately nothing: the person must choose
            comment: false, duet: false, stitch: false,    // all off until ticked
            commercial: false, yourBrand: false, branded: false,
            consent: false,
            posting: false, error: '',
            MUSIC, BRANDED,
        };
    },
    computed: {
        isVideo() { return this.item.video_status === 'ready' && !!this.item.video_url; },
        isAi() { return this.isVideo || this.item.image_ai; },
        // TikTok's wording for each combination.
        label() {
            if (!this.commercial || (!this.yourBrand && !this.branded)) return '';
            return this.branded ? `Your ${this.isVideo ? 'video' : 'photo'} will be labeled as 'Paid partnership'` : `Your ${this.isVideo ? 'video' : 'photo'} will be labeled as 'Promotional content'`;
        },
        needsChoice() { return this.commercial && !this.yourBrand && !this.branded; },
        // Our reels are 4–12 seconds; every TikTok account may post at least a minute. Checked all the same, as TikTok asks.
        tooLong() { return this.isVideo && this.creator?.max_seconds > 0 && this.creator.max_seconds < 12; },
        ready() { return !!this.creator && this.caption.trim() && this.privacy && this.consent && !this.needsChoice && !this.tooLong && !this.posting; },
        why() {
            if (!this.caption.trim()) return 'Write a caption.';
            if (!this.privacy) return 'Choose who can see the post.';
            if (this.needsChoice) return 'You need to indicate if your content promotes yourself, a third party, or both.';
            if (!this.consent) return 'Tick the box to agree to TikTok\'s terms.';
            return '';
        },
    },
    watch: {
        // Branded content can't be private: if "Only me" was chosen, the choice is cleared and said so.
        branded(on) { if (on && this.privacy === 'SELF_ONLY') { this.privacy = ''; this.error = 'Branded content visibility cannot be set to private. Choose who can see the post again.'; } },
        commercial(on) { if (!on) { this.yourBrand = false; this.branded = false; } },
    },
    async mounted() {
        try {
            const r = await api.get('/api/admin/agents/tiktok?creator=1');
            if (r.creator) this.creator = r.creator;
            else this.problem = r.creator_error || r.connection?.error || 'TikTok is not connected.';
        } catch { this.problem = 'TikTok could not be reached. Try again in a moment.'; }
        finally { this.loading = false; }
    },
    methods: {
        async post() {
            if (!this.ready) return;
            this.posting = true; this.error = '';
            try {
                const r = await api.post(this.postUrl || `/api/admin/agents/items/${this.item.id}/tiktok`, {
                    caption: this.caption, privacy: this.privacy,
                    comment: this.comment, duet: this.duet, stitch: this.stitch,
                    commercial: this.commercial, your_brand: this.yourBrand, branded: this.branded,
                    consent: this.consent,
                });
                this.$emit('done', { result: r.result, post: r.post, caption: this.caption });
            } catch (e) {
                this.error = e.payload?.result?.error || e.payload?.error || Object.values(e.payload?.errors || {})[0]?.[0] || 'It could not be posted.';
                if (e.payload?.post) this.$emit('done', { result: e.payload.result, post: e.payload.post, caption: this.caption, keepOpen: true });
            } finally { this.posting = false; }
        },
    },
};
</script>

<template>
    <div class="border border-zinc-300 bg-zinc-50 p-4 space-y-4">
        <div class="flex items-start justify-between gap-3">
            <p class="font-medium">Post to TikTok</p>
            <button aria-label="Close" class="p-2 -m-2 text-zinc-500 hover:text-black" @click="$emit('close')"><X class="w-4 h-4" /></button>
        </div>

        <p v-if="loading" class="text-sm text-zinc-600 flex items-center gap-2"><RefreshCw class="w-4 h-4 animate-spin" /> Asking TikTok about the account…</p>
        <p v-else-if="problem" class="text-sm bg-red-50 border border-red-200 text-red-800 px-3 py-2">{{ problem }}</p>

        <template v-else>
            <!-- Which account this goes to -->
            <div class="flex items-center gap-3 bg-white border border-zinc-200 px-3 py-2">
                <img v-if="creator.avatar" :src="creator.avatar" alt="" class="w-10 h-10 rounded-full object-cover" />
                <p class="text-sm">Posting to <b class="font-semibold">{{ creator.nickname || creator.username }}</b><span v-if="creator.username" class="text-zinc-500"> · @{{ creator.username }}</span></p>
            </div>

            <div class="grid gap-4 sm:grid-cols-[9rem_1fr]">
                <!-- What will be posted -->
                <div>
                    <video v-if="isVideo" :src="item.video_url" controls playsinline muted class="w-full aspect-[9/16] bg-black object-contain"></video>
                    <img v-else :src="item.image_url" alt="The picture that will be posted" class="w-full bg-zinc-100 object-contain" />
                    <p class="text-[11px] text-zinc-500 mt-1">{{ isVideo ? 'The reel' : 'The picture' }} that will be posted{{ isVideo ? '' : ', with music TikTok adds' }}.</p>
                </div>

                <div class="space-y-4 min-w-0">
                    <label class="block text-xs text-zinc-600">Caption
                        <textarea v-model="caption" rows="4" maxlength="2200" class="mt-1 w-full border border-zinc-300 bg-white px-3 py-2 text-sm"></textarea>
                    </label>

                    <label class="block text-xs text-zinc-600">Who can see this post
                        <select v-model="privacy" class="mt-1 w-full border border-zinc-300 bg-white px-3 py-2 text-sm">
                            <option value="" disabled>Choose…</option>
                            <option v-for="p in creator.privacy" :key="p.value" :value="p.value" :disabled="branded && p.value === 'SELF_ONLY'"
                                :title="branded && p.value === 'SELF_ONLY' ? 'Branded content visibility cannot be set to private.' : ''">{{ p.label }}</option>
                        </select>
                    </label>

                    <fieldset>
                        <legend class="text-xs text-zinc-600 mb-1">Allow people to</legend>
                        <div class="flex flex-wrap gap-x-5 gap-y-1 text-sm">
                            <label :class="['flex items-center gap-2 min-h-9', creator.comment_off ? 'text-zinc-400' : 'cursor-pointer']" :title="creator.comment_off ? 'Comments are switched off on this TikTok account.' : ''">
                                <input v-model="comment" type="checkbox" class="w-4 h-4" :disabled="creator.comment_off" /> Comment
                            </label>
                            <template v-if="isVideo">
                                <label :class="['flex items-center gap-2 min-h-9', creator.duet_off ? 'text-zinc-400' : 'cursor-pointer']" :title="creator.duet_off ? 'Duets are switched off on this TikTok account.' : ''">
                                    <input v-model="duet" type="checkbox" class="w-4 h-4" :disabled="creator.duet_off" /> Duet
                                </label>
                                <label :class="['flex items-center gap-2 min-h-9', creator.stitch_off ? 'text-zinc-400' : 'cursor-pointer']" :title="creator.stitch_off ? 'Stitches are switched off on this TikTok account.' : ''">
                                    <input v-model="stitch" type="checkbox" class="w-4 h-4" :disabled="creator.stitch_off" /> Stitch
                                </label>
                            </template>
                        </div>
                    </fieldset>

                    <!-- Commercial content: off until a person switches it on -->
                    <div class="bg-white border border-zinc-200 px-3 py-2">
                        <label class="flex items-center justify-between gap-3 text-sm cursor-pointer min-h-9">
                            <span>Disclose commercial content<span class="block text-xs text-zinc-500">Switch on if this post promotes a brand, product or service — a post for the shop's own pieces does.</span></span>
                            <input v-model="commercial" type="checkbox" role="switch" class="w-5 h-5 shrink-0" />
                        </label>
                        <div v-if="commercial" class="mt-2 pt-2 border-t border-zinc-100 space-y-1 text-sm">
                            <label class="flex items-start gap-2 cursor-pointer min-h-9"><input v-model="yourBrand" type="checkbox" class="w-4 h-4 mt-0.5" /> <span>Your brand<span class="block text-xs text-zinc-500">You are promoting yourself or your own business.</span></span></label>
                            <label class="flex items-start gap-2 cursor-pointer min-h-9"><input v-model="branded" type="checkbox" class="w-4 h-4 mt-0.5" /> <span>Branded content<span class="block text-xs text-zinc-500">You are promoting another brand or a third party.</span></span></label>
                            <p v-if="needsChoice" class="text-xs text-amber-800">You need to indicate if your content promotes yourself, a third party, or both.</p>
                            <p v-else-if="label" class="text-xs text-zinc-700">{{ label }}</p>
                        </div>
                    </div>

                    <p v-if="isAi" class="text-xs text-zinc-600">This {{ isVideo ? 'reel' : 'picture' }} was made with AI, so it is posted with TikTok's "AI-generated" label.</p>
                    <p v-if="tooLong" class="text-sm text-red-700">This reel is longer than this TikTok account may post ({{ creator.max_seconds }} seconds).</p>

                    <!-- Consent, in TikTok's own words -->
                    <label class="flex items-start gap-2 text-sm cursor-pointer">
                        <input v-model="consent" type="checkbox" class="w-4 h-4 mt-0.5" />
                        <span v-if="commercial && branded">By posting, you agree to TikTok's <a :href="BRANDED" target="_blank" rel="noopener" class="underline">Branded Content Policy</a> and <a :href="MUSIC" target="_blank" rel="noopener" class="underline">Music Usage Confirmation</a>.</span>
                        <span v-else>By posting, you agree to TikTok's <a :href="MUSIC" target="_blank" rel="noopener" class="underline">Music Usage Confirmation</a>.</span>
                    </label>

                    <p v-if="error" class="text-sm bg-red-50 border border-red-200 text-red-800 px-3 py-2" role="alert">{{ error }}</p>

                    <div class="flex flex-wrap items-center gap-3">
                        <button class="bg-gold text-white px-4 py-2 text-sm flex items-center gap-1.5 disabled:opacity-40" :disabled="!ready" :title="why" @click="post">
                            <RefreshCw v-if="posting" class="w-4 h-4 animate-spin" /><Send v-else class="w-4 h-4" /> {{ posting ? 'Sending to TikTok…' : 'Post to TikTok' }}
                        </button>
                        <span v-if="!ready && !posting && why" class="text-xs text-zinc-500">{{ why }}</span>
                    </div>
                    <p class="text-xs text-zinc-500">Nothing is sent until you press Post. After that, TikTok may take a few minutes to process it before it shows on the profile.</p>
                </div>
            </div>
        </template>
    </div>
</template>
