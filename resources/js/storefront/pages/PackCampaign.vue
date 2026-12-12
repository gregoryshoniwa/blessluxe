<script>
import { api } from '../../lib/api.js';
import { toast, confirmDialog } from '../../lib/dialog.js';
import SeriesTalk from '../components/SeriesTalk.vue';
import { setCrumbs } from '../crumbs.js';
import {
    Clock, Lock, Check, X, ShoppingBag, LoaderCircle, Sparkles, Star, Heart, MapPin, Plane,
    Link2, Share2, MessageCircle, Send, ShieldCheck, Users, Eye, RotateCcw, ArrowRight, ChevronLeft, ChevronRight, ChevronDown, Play,
} from 'lucide-vue-next';

/**
 * One series, built for a stranger who was sent the link.
 *
 * Group buys already happen in WhatsApp groups, and the same things go wrong in
 * every one of them: money goes to a person who might vanish, nobody can tell
 * who has paid without scrolling for screenshots, two people claim the same
 * size, someone promises and never pays so the group stalls, "how many are we
 * now?" is asked forty times, and when it fills nobody says so. Each of those
 * is answered here, on the page, before anyone is asked to pay.
 *
 * HOLD FIRST, PAY LAST (the owner's rule, Dec 2026): taking a size is free and
 * asks only who you are. When every size is held the shop confirms the run with
 * the supplier; only then is anyone asked to pay, and they have `pay_hours` to.
 * `campaign.phase` — collecting · checking · paying · filled · closed — is the
 * server's word for where the series is on that road.
 *
 * The page is also how a series FILLS: the share block writes the WhatsApp
 * message for them, with the sizes still open and the link.
 */
export default {
    name: 'PackCampaign',
    components: {
        SeriesTalk,
        Clock, Lock, Check, X, ShoppingBag, LoaderCircle, Sparkles, Star, Heart, MapPin, Plane,
        Link2, Share2, MessageCircle, Send, ShieldCheck, Users, Eye, RotateCcw, ArrowRight, ChevronLeft, ChevronRight, ChevronDown, Play,
    },
    data() {
        return {
            data: null,
            loading: true,
            notFound: false,
            error: '',
            customer: null,
            tickInterval: null,
            now: Date.now(),
            actingOnSlotId: null,
            nudging: false,          // the size board is being pointed at: nobody has picked a size yet
            colour: '',              // a pick-your-colour series: the colour chosen for the size about to be taken
            colourNudge: false,
            image: 0,                // which gallery picture is up
            copied: false,
            holding: null,           // the size whose "who are you" form is open
            holdingNext: false,      // …and it is TAKEN here: the hold is for the series' next run
            who: { name: '', phone: '', email: '', whatsapp: false }, savingWhatsapp: false, savingTelegram: false,
        };
    },
    watch: {
        // Another run of the same series is the same page with another code.
        code(now, before) { if (now && before && now !== before) { this.holding = null; this.holdingNext = false; this.image = 0; this.fetch(); window.scrollTo({ top: 0 }); } },
        title: { handler(t) { if (this.campaign || this.product) setCrumbs([{ label: 'Series', to: '/shop/series' }, { label: t }]); } },
    },
    computed: {
        code() { return (this.$route.params.code || '').toUpperCase(); },
        campaign() { return this.data?.campaign || null; },
        product() { return this.campaign?.product || null; },
        slots() { return this.data?.slots || []; },
        totals() { return this.data?.totals || { total: 0, available: 0, reserved: 0, paid: 0, taken: 0, needs: 0, fill_percent: 0 }; },
        /** collecting (sizes open) · checking (all held, we ask the supplier) · paying (confirmed) · filled · closed */
        phase() { return this.campaign?.phase || 'collecting'; },
        payHours() { return this.campaign?.pay_hours || 48; },
        me() { return this.data?.me || null; },
        runNo() { return this.campaign?.run_no || 1; },
        siblingRuns() { return this.campaign?.sibling_runs || []; },
        /** A taken size can be held in the next run — the series opens one by itself. */
        canNext() { return !!this.campaign?.next_run; },
        images() { return this.product?.images?.length ? this.product.images : []; },
        /**
         * The gallery: every picture, then the clip if there is one. The clip
         * is a slide like the others — nothing plays until it's chosen.
         */
        media() {
            const out = this.images.map((src) => ({ kind: 'image', src }));
            const v = this.product?.video;
            if (v) out.push({ kind: 'video', video: v, src: v.thumbnail || this.images[0] || null });

            return out;
        },
        current() { return this.media[this.image] || null; },
        youtubeSrc() {
            const v = this.current?.video;
            if (!v?.embed_url) return null;

            return `${v.embed_url}?autoplay=1&playsinline=1&rel=0&modestbranding=1`;
        },
        title() { return this.campaign?.title || this.campaign?.definition?.title || this.product?.title || 'Series'; },
        price() { return this.product?.price_label || this.slots[0]?.variant?.price_label || null; },
        reputation() { return this.campaign?.reputation || null; },
        people() { return this.campaign?.people || []; },

        /** The sizes this person holds and hasn't paid for yet. */
        myHeld() { return this.slots.filter((s) => s.is_mine && s.status === 'reserved'); },
        myReservedSlot() { return this.myHeld[0] || null; },
        /** Only once the shop has confirmed the run with the supplier. */
        /** WhatsApp updates for my own sizes: true | false; null = can't be offered here. */
        myWhatsapp() { return this.campaign?.my_whatsapp ?? null; },
        /** The same news on Telegram: true once they pressed Start on our bot; null = not offered. */
        myTelegram() { return this.campaign?.my_telegram ?? null; },
        canPay() { return this.open && this.phase === 'paying' && this.myHeld.length > 0; },
        payByLabel() {
            const at = this.myHeld.map((s) => s.pay_by).filter(Boolean).sort()[0];
            if (!at) return null;

            return new Date(at).toLocaleString(undefined, { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
        },
        myTotalLabel() {
            const cents = this.myHeld.reduce((n, s) => n + (s.variant?.price || 0), 0);

            return cents ? `$${(cents / 100).toFixed(2)}` : null;
        },
        openSlots() { return this.open ? this.slots.filter((s) => s.status === 'available') : []; },
        /** Colours a buyer chooses from as they take a size. Empty when the run is one colour, or has none. */
        colourChoices() { return this.campaign?.colours || []; },
        myPaidSlots() { return this.slots.filter((s) => s.is_mine && s.status === 'paid'); },
        iAmIn() { return this.myPaidSlots.length > 0; },

        /** The deadline, if the host set one. Past it, nothing can be claimed. */
        deadline() { return this.campaign?.expires_at ? new Date(this.campaign.expires_at) : null; },
        expired() { return this.deadline ? this.deadline.getTime() <= this.now : false; },
        open() { return this.campaign?.status === 'open' && !this.expired; },
        full() { return this.totals.total > 0 && this.totals.paid >= this.totals.total; },
        closesIn() {
            if (!this.deadline) return null;
            const ms = this.deadline.getTime() - this.now;
            if (ms <= 0) return 'Closed';
            const d = Math.floor(ms / 86400000), h = Math.floor((ms % 86400000) / 3600000), m = Math.floor((ms % 3600000) / 60000);
            if (d >= 2) return `Closes in ${d} days`;
            if (d === 1) return `Closes tomorrow`;
            if (h >= 1) return `Closes in ${h}h ${m}m`;

            return `Closes in ${m} min`;
        },

        /**
         * Sizes, grouped by the piece they're for. Nearly every series is one
         * piece in several sizes; a mixed one just gets a row per piece.
         */
        groups() {
            const map = new Map();
            for (const s of this.slots) {
                const key = s.product?.id || 'piece';
                if (!map.has(key)) map.set(key, { product: s.product, slots: [] });
                map.get(key).slots.push(s);
            }

            return [...map.values()];
        },
        openSizes() { return this.slots.filter((s) => s.status === 'available').map((s) => s.size_label || s.variant?.title).filter(Boolean); },

        /** The message someone would have typed by hand into the group. */
        shareUrl() { return `${window.location.origin}/shop/series/${this.code}`; },
        shareText() {
            const t = this.totals;
            const lead = this.iAmIn
                ? `I'm in the ${this.title} series on BLESSLUXE.`
                : `${this.title} — a BLESSLUXE series.`;
            const state = !t.needs
                ? 'Every size is taken.'
                : `${t.taken} of ${t.total} sizes taken, ${t.needs} more needed.`;
            const sizes = this.openSizes.length ? ` Still open: ${this.openSizes.join(', ')}.` : '';
            const price = this.price ? ` ${this.price} each.` : '';

            return `${lead} ${state}${sizes}${price} Hold your size now — nothing to pay until every size is taken and the supplier has confirmed it: ${this.shareUrl}`;
        },
        whatsappHref() { return `https://wa.me/?text=${encodeURIComponent(this.shareText)}`; },
        /** Why this beats a group chat — one line each, the detail behind a tap. */
        reasons() {
            return [
                { icon: 'ShieldCheck', title: 'Nobody pays until it is certain', body: 'You hold your size for free. Money is asked for only when every size is taken and we have confirmed with the supplier that the run is still there — so nobody pays for something that never comes.' },
                { icon: 'Eye', title: 'Everyone sees who is in', body: 'Every size on this page shows whether it\'s open, held or paid — no scrolling back for screenshots, no "did you get mine?"' },
                { icon: 'Lock', title: 'A size can\'t be taken twice', body: 'The moment you take it, it\'s yours. Nobody can post "I\'ll take M" over you.' },
                { icon: 'Clock', title: 'Nobody can stall it', body: `Once the run is confirmed everyone has ${this.payHours} hours to pay. A size that isn't paid for by then opens again for someone else.` },
                { icon: 'Users', title: 'You pay the shop, not a person', body: 'Not someone who might go quiet. And you don\'t need to know anyone — strangers fill a series as well as friends do.' },
            ];
        },
        canNativeShare() { return typeof navigator !== 'undefined' && !!navigator.share; },
    },
    async mounted() {
        // Arrived from a "pay for your size" link: this browser now answers for that hold.
        const key = this.$route.query.hold;
        if (key) {
            try { await api.post(`/api/store/series/${encodeURIComponent(this.code)}/claim`, { hold: String(key) }); } catch { /* the page says what can be done */ }
            const { hold, ...rest } = this.$route.query;
            this.$router.replace({ query: rest });
        }
        try { Object.assign(this.who, JSON.parse(localStorage.getItem('blessluxe:series-who') || '{}')); } catch { /* nothing kept */ }
        await Promise.all([this.fetch(), this.fetchMe()]);
        // Tick once a second so hold countdowns and the deadline stay live.
        this.tickInterval = setInterval(() => { this.now = Date.now(); }, 1000);
    },
    beforeUnmount() {
        clearInterval(this.tickInterval);
        clearTimeout(this.nudgeTimer);
        clearTimeout(this.colourTimer);
    },
    methods: {
        async fetch() {
            this.loading = true;
            try {
                this.data = await api.get(`/api/store/series/${encodeURIComponent(this.code)}`);
            } catch (e) {
                if (e.status === 404) this.notFound = true;
                else this.error = e.payload?.error || 'Could not load this series.';
            } finally { this.loading = false; }
        },
        async fetchMe() {
            try {
                this.customer = (await api.get('/api/account/me')).customer;
            } catch { this.customer = null; }
        },
        sizeOf(slot) { return slot.size_label || slot.variant?.title || '—'; },
        /**
         * The main button, pressed before a size is chosen. With one size left
         * there is nothing to choose, so it takes it. Otherwise it must not look
         * like nothing happened: the board is brought into view, the open sizes
         * nod, and a line says what to do.
         */
        /** No colour chosen yet in a series that needs one: point at the colours, and say so. */
        needsColour() {
            if (!this.colourChoices.length || this.colour) return false;
            document.getElementById('colours')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            this.colourNudge = false;
            this.$nextTick(() => { this.colourNudge = true; });
            clearTimeout(this.colourTimer);
            this.colourTimer = setTimeout(() => { this.colourNudge = false; }, 6000);
            toast('Choose your colour first, then tap your size.');
            return true;
        },
        toSizes() {
            if (this.needsColour()) return;
            if (this.openSlots.length === 1) { this.pick(this.openSlots[0]); return; }
            if (!this.openSlots.length && this.canNext) {
                document.getElementById('sizes')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                toast('Tap your size — we hold it for you in the next run.');
                return;
            }
            document.getElementById('sizes')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            this.nudging = false;
            this.$nextTick(() => { this.nudging = true; });
            clearTimeout(this.nudgeTimer);
            this.nudgeTimer = setTimeout(() => { this.nudging = false; }, 6000);
            toast('Choose your size first — tap one of the open sizes.');
        },
        /**
         * A size was tapped. Holding it asks who you are — an account already
         * says, so it is held at once; a guest gets a three-field form.
         */
        pick(slot) {
            const next = slot.status !== 'available';
            if (next ? (!this.canNext || slot.is_mine) : !this.open) return;
            if (this.needsColour()) return;
            this.error = '';
            this.nudging = false;
            this.holdingNext = next;
            if (this.me) Object.assign(this.who, { name: this.who.name || this.me.name, phone: this.who.phone || this.me.phone, email: this.me.email });
            // Signed in with a phone on the account: nothing to fill in, in this run or the next.
            // Without one, the form asks for the phone alone — and the server keeps it on the profile.
            if (this.me && this.me.phone) { this.reserve(slot); return; }
            this.holding = slot;
            this.$nextTick(() => {
                document.getElementById('hold-form')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                (document.getElementById('hold-name') || document.getElementById('hold-phone'))?.focus({ preventScroll: true });
            });
        },
        /** The size is taken in this run: hold it in the next one, which opens by itself, and go there. */
        async reserveNext(slot) {
            if (this.needsColour()) return;
            this.actingOnSlotId = slot.id;
            this.error = '';
            try {
                const r = await api.post(`/api/store/series/${encodeURIComponent(this.code)}/slots/${slot.id}/next`, {
                    name: this.who.name, phone: this.who.phone, email: this.who.email, whatsapp_updates: !!this.who.whatsapp,
                    ...(this.colourChoices.length ? { colour: this.colour } : {}),
                });
                try { localStorage.setItem('blessluxe:series-who', JSON.stringify({ name: this.who.name, phone: this.who.phone, email: this.who.email })); } catch { /* private mode */ }
                this.holding = null; this.holdingNext = false;
                toast(`You're number ${r.place || r.run_no} in line for size ${this.sizeOf(slot)} — it's yours in run ${r.run_no} of this series. Nothing to pay yet — we'll tell you when that run is complete and confirmed.`, { tone: 'success' });
                await this.$router.push(`/shop/series/${r.code}`);      // the watcher on `code` loads that run
            } catch (e) {
                this.error = e.payload?.error || 'Could not hold that size.';
                toast(this.error, { tone: 'error' });
                if (e.payload?.needs === 'here') { this.holding = null; this.holdingNext = false; await this.fetch(); }   // it came free here meanwhile
            } finally { this.actingOnSlotId = null; }
        },
        async reserve(slot) {
            if (this.holdingNext) return this.reserveNext(slot);
            if (!this.open || slot.status !== 'available') return;
            if (this.needsColour()) return;
            this.actingOnSlotId = slot.id;
            this.error = '';
            try {
                const r = await api.post(`/api/store/series/${encodeURIComponent(this.code)}/slots/${slot.id}/reserve`, {
                    name: this.who.name, phone: this.who.phone, email: this.who.email, whatsapp_updates: !!this.who.whatsapp,
                    ...(this.colourChoices.length ? { colour: this.colour } : {}),
                });
                try { localStorage.setItem('blessluxe:series-who', JSON.stringify({ name: this.who.name, phone: this.who.phone, email: this.who.email })); } catch { /* private mode */ }
                this.holding = null;
                await this.fetch();
                const what = `Size ${this.sizeOf(slot)}${this.colourChoices.length ? ` in ${this.colour}` : ''}`;
                toast(r.phase === 'paying'
                    ? `${what} is yours. This series is already confirmed — pay within ${this.payHours} hours to keep it.`
                    : `${what} is yours. Nothing to pay yet — we'll tell you the moment the series is complete and confirmed.`, { tone: 'success' });
            } catch (e) {
                this.error = e.payload?.error || 'Could not hold that size.';
                toast(this.error, { tone: 'error' });
                if (e.payload?.needs === 'contact') this.holding = slot;
                if (e.status === 409) { this.holding = null; await this.fetch(); }        // someone was quicker; show the truth
            } finally { this.actingOnSlotId = null; }
        },
        /** The series is confirmed: every size this person holds goes into the bag, and on to pay. */
        /**
         * Telegram only lets a bot write to someone who pressed Start on it — so "on" opens the bot with a
         * one-time code, and the page looks again a few times to see that they did.
         */
        async setTelegram(on) {
            if (this.savingTelegram) return;
            this.savingTelegram = true;
            // Opened inside the tap, or a phone's browser blocks it.
            const tab = on ? window.open('', '_blank') : null;
            try {
                const r = await api.post(`/api/store/series/${encodeURIComponent(this.code)}/telegram`, { on });
                if (r.url) {
                    if (tab) tab.location = r.url; else window.location.href = r.url;
                    toast('Press START in Telegram — then your series news arrives there.', { tone: 'success' });
                    [6000, 15000, 30000].forEach((ms) => setTimeout(() => { if (!this.myTelegram) this.fetch(); }, ms));
                } else {
                    tab?.close();
                    if (this.data?.campaign) this.data.campaign.my_telegram = r.my_telegram;
                    toast('Telegram news is off.', { tone: 'success' });
                }
            } catch (e) { tab?.close(); toast(e.message || 'That did not work.'); }
            finally { this.savingTelegram = false; }
        },
        /** Switch WhatsApp updates on or off for the number on my own sizes. */
        async setWhatsapp(on) {
            if (this.savingWhatsapp) return;
            this.savingWhatsapp = true;
            try {
                const r = await api.post(`/api/store/series/${encodeURIComponent(this.code)}/whatsapp`, { on });
                if (this.data?.campaign) this.data.campaign.my_whatsapp = r.my_whatsapp;
                toast(r.my_whatsapp ? 'We\'ll tell you on WhatsApp too.' : 'WhatsApp updates are off. We\'ll still email you.', { tone: 'success' });
            } catch (e) { toast(e.message || 'That did not save.'); }
            finally { this.savingWhatsapp = false; }
        },
        async pay() {
            if (!this.canPay) return;
            this.actingOnSlotId = 'pay'; this.error = '';
            try {
                for (const s of this.myHeld) await api.post(`/api/store/series/${encodeURIComponent(this.code)}/slots/${s.id}/pay`);
                window.dispatchEvent(new CustomEvent('blessluxe:cart-updated'));
                this.$router.push('/cart');
            } catch (e) {
                this.error = e.payload?.error || 'Could not start that payment.';
                toast(this.error, { tone: 'error' });
                await this.fetch();
            } finally { this.actingOnSlotId = null; }
        },
        /** Give back a size that is already paid, while the series is still filling. */
        async leave(slot) {
            const ok = await confirmDialog({
                title: `Give back size ${this.sizeOf(slot)}?`,
                body: 'What you paid for it comes straight back as BLESSLUXE credit — or a voucher by email if you have no account — to spend on another series or anything in the shop. It does not go back to your card or wallet. The size opens up for someone else.',
                confirmLabel: 'Give it back', tone: 'danger',
            });
            if (!ok) return;
            this.actingOnSlotId = slot.id; this.error = '';
            try {
                const r = await api.post(`/api/store/series/${encodeURIComponent(this.code)}/slots/${slot.id}/leave`);
                const back = r.refund?.kind === 'credit' ? `${r.refund.amount} is in your store credit.`
                    : r.refund?.kind === 'voucher' ? `A ${r.refund.amount} voucher is on its way to your email.` : 'What you paid has gone back the way you paid it.';
                toast(`Size ${this.sizeOf(slot)} is given back. ${back}`, { tone: 'success' });
                await this.fetch();
            } catch (e) {
                this.error = e.payload?.error || 'Could not give that size back.';
                toast(this.error, { tone: 'error' });
            } finally { this.actingOnSlotId = null; }
        },
        async release(slot) {
            const ok = await confirmDialog({ title: `Let go of size ${this.sizeOf(slot)}?`, body: 'It opens up for someone else. You have not paid anything, so there is nothing to return.', confirmLabel: 'Let it go', tone: 'danger' });
            if (!ok) return;
            this.actingOnSlotId = slot.id;
            try {
                await api.post(`/api/store/series/${encodeURIComponent(this.code)}/slots/${slot.id}/release`);
                window.dispatchEvent(new CustomEvent('blessluxe:cart-updated'));
                await this.fetch();
            } finally { this.actingOnSlotId = null; }
        },
        async copyLink() {
            try {
                await navigator.clipboard.writeText(this.shareText);
                this.copied = true;
                toast('Copied — paste it into any chat', { tone: 'success' });
                setTimeout(() => { this.copied = false; }, 2000);
            } catch {
                toast('Could not copy that.', { tone: 'error' });
            }
        },
        async nativeShare() {
            try {
                await navigator.share({ title: this.title, text: this.shareText, url: this.shareUrl });
            } catch (e) {
                if (e?.name !== 'AbortError') toast('Could not share that.', { tone: 'error' });
            }
        },
        prev() { this.image = (this.image - 1 + this.media.length) % this.media.length; },
        next() { this.image = (this.image + 1) % this.media.length; },
    },
};
</script>

<template>
    <div class="min-h-[60vh]">
        <div v-if="loading" class="text-center py-32 text-[10px] tracking-widest uppercase text-black/55 animate-pulse">Loading series</div>

        <div v-else-if="notFound" class="text-center py-32 max-w-md mx-auto px-[5%]">
            <p class="font-script text-3xl text-gold">404</p>
            <h1 class="font-display text-2xl tracking-widest uppercase mb-2">Series not found</h1>
            <router-link to="/shop/series" class="text-gold underline">Back to series</router-link>
        </div>

        <div v-else-if="campaign" class="max-w-[1600px] mx-auto px-[5%] pt-6 pb-28 lg:pb-16">
            <!-- ─── Top: the piece, and the way in ───────────────────────── -->
            <div class="lg:grid lg:grid-cols-12 lg:gap-12">

                <!-- Gallery -->
                <div class="lg:col-span-7">
                    <div class="relative bg-cream-dark overflow-hidden aspect-[3/4] sm:aspect-[4/5] lg:aspect-[3/4]">
                        <template v-if="current?.kind === 'video'">
                            <video v-if="current.video.kind === 'upload'" :src="current.video.url" :poster="current.src || undefined" controls autoplay muted playsinline class="absolute inset-0 w-full h-full object-cover object-top bg-black" />
                            <iframe v-else-if="youtubeSrc" :src="youtubeSrc" class="absolute inset-0 w-full h-full" frameborder="0" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen title="Video of the piece" />
                        </template>
                        <img
                            v-else-if="current"
                            :src="current.src"
                            :alt="title"
                            class="absolute inset-0 w-full h-full object-cover object-top"
                        />
                        <!-- What's open, on the picture itself — the first thing a shared link lands on. -->
                        <div class="absolute top-0 left-0 right-0 flex items-start justify-between p-4 pointer-events-none">
                            <span v-if="full" class="bg-emerald-600 text-white text-[10px] font-semibold tracking-[0.2em] uppercase px-3 py-1.5">Full · being ordered</span>
                            <span v-else-if="!open" class="bg-black/70 text-white text-[10px] font-semibold tracking-[0.2em] uppercase px-3 py-1.5">Closed</span>
                            <span v-else-if="phase === 'checking'" class="bg-black/75 text-white text-[10px] font-semibold tracking-[0.2em] uppercase px-3 py-1.5">Every size held · confirming</span>
                            <span v-else-if="phase === 'paying' && !totals.needs" class="bg-emerald-600 text-white text-[10px] font-semibold tracking-[0.2em] uppercase px-3 py-1.5">Confirmed · being paid</span>
                            <span v-else class="bg-gold text-white text-[10px] font-semibold tracking-[0.2em] uppercase px-3 py-1.5">Needs {{ totals.needs }} more</span>
                            <span v-if="closesIn && open" class="bg-white/90 backdrop-blur text-[10px] font-semibold tracking-[0.15em] uppercase px-3 py-1.5 inline-flex items-center gap-1.5">
                                <Clock class="w-3 h-3 text-gold" /> {{ closesIn }}
                            </span>
                        </div>
                        <template v-if="media.length > 1">
                            <button @click="prev" class="absolute left-2 top-1/2 -translate-y-1/2 w-11 h-11 rounded-full bg-white/85 backdrop-blur inline-flex items-center justify-center hover:bg-white transition-colors" aria-label="Previous picture"><ChevronLeft class="w-5 h-5" /></button>
                            <button @click="next" class="absolute right-2 top-1/2 -translate-y-1/2 w-11 h-11 rounded-full bg-white/85 backdrop-blur inline-flex items-center justify-center hover:bg-white transition-colors" aria-label="Next picture"><ChevronRight class="w-5 h-5" /></button>
                        </template>
                    </div>
                    <div v-if="media.length > 1" class="scroll-strip flex gap-2 mt-2 scroll-px-0">
                        <button
                            v-for="(m, i) in media"
                            :key="m.kind + (m.src || i)"
                            @click="image = i"
                            :class="['relative w-16 h-20 flex-shrink-0 overflow-hidden border-2 transition-colors bg-cream-dark', image === i ? 'border-gold' : 'border-transparent hover:border-black/20']"
                            :aria-label="m.kind === 'video' ? 'Video' : `Picture ${i + 1}`"
                        >
                            <img v-if="m.src" :src="m.src" :alt="''" class="w-full h-full object-cover object-top" />
                            <span v-if="m.kind === 'video'" class="absolute inset-0 flex items-center justify-center"><span class="w-7 h-7 rounded-full bg-black/55 flex items-center justify-center"><Play class="w-3 h-3 text-white fill-white" /></span></span>
                        </button>
                    </div>
                </div>

                <!-- The way in: stays beside the pictures as they scroll on desktop -->
                <div class="lg:col-span-5 mt-8 lg:mt-0">
                    <div class="lg:sticky lg:top-24 space-y-6">
                        <header>
                            <p class="font-script text-2xl text-gold">{{ campaign.host_kind === 'customer' ? 'Hosted by a member' : 'Buy it together' }}</p>
                            <h1 class="font-display text-2xl md:text-3xl tracking-widest uppercase leading-tight">{{ title }}</h1>
                            <div v-if="reputation" class="flex flex-wrap items-center gap-x-4 gap-y-1 mt-3 text-sm text-black/60">
                                <span v-if="reputation.rating" class="inline-flex items-center gap-1.5" :title="`Rated ${reputation.rating.average_label} out of 5`">
                                    <span class="flex items-center"><Star v-for="n in 5" :key="n" class="w-3.5 h-3.5" :class="n <= Math.round(reputation.rating.average) ? 'text-gold fill-gold' : 'text-black/15'" /></span>
                                    <span class="font-medium text-black/80">{{ reputation.rating.average_label }}</span>
                                </span>
                                <span v-if="reputation.likes" class="inline-flex items-center gap-1.5" :title="`Loved by ${reputation.likes}`"><Heart class="w-3.5 h-3.5 text-gold fill-gold" /> {{ reputation.likes }}</span>
                                <span v-if="reputation.purchases" class="inline-flex items-center gap-1.5" :title="`${reputation.purchases} bought`"><ShoppingBag class="w-3.5 h-3.5 text-gold" /> {{ reputation.purchases }}</span>
                                <span v-if="reputation.sourcing" class="inline-flex items-center gap-1.5" :title="reputation.sourcing.note">
                                    <component :is="reputation.sourcing.kind === 'local' ? 'MapPin' : 'Plane'" class="w-3.5 h-3.5" :class="reputation.sourcing.kind === 'local' ? 'text-emerald-600' : 'text-black/50'" />
                                    {{ reputation.sourcing.eta }}
                                </span>
                            </div>
                            <p v-if="price" class="mt-3 text-xl"><span class="font-semibold">{{ price }}</span> <span class="text-sm text-black/55">per piece</span></p>
                            <!-- Shipping isn't in the price: what a run costs to bring in is only known once it has travelled. -->
                            <p v-if="campaign.shipping" class="mt-1 text-xs text-black/55">+ {{ campaign.shipping.share_label }} shipping, added at checkout — your share of bringing the run in, split equally between everyone in it.</p>
                            <p v-else class="mt-1 text-xs text-black/55">Shipping will be paid on collection.</p>
                            <!-- The supplier also sells it one at a time: the way to have it without waiting. -->
                            <p v-if="campaign.single" class="mt-2 text-sm text-black/65">
                                {{ full || !open ? 'Still want it?' : 'Can\'t wait for it to fill?' }}
                                <router-link :to="campaign.single.path" class="text-gold-dark underline underline-offset-2 hover:text-gold">Buy one on its own for {{ campaign.single.price_label }}</router-link>
                                <span class="text-black/45">— ordered for you straight away.</span>
                            </p>
                        </header>

                        <!-- The meter: the question everyone asks, answered without asking -->
                        <section class="border border-gold/30 bg-cream-dark/30 p-5">
                            <div class="flex items-end justify-between gap-3 mb-3">
                                <p>
                                    <span class="font-display text-4xl leading-none">{{ totals.taken }}</span>
                                    <span class="text-sm text-black/55"> of {{ totals.total }} sizes taken<template v-if="phase === 'paying' && !full"> · {{ totals.paid }} paid</template></span>
                                </p>
                                <p v-if="full" class="text-[10px] font-semibold tracking-[0.2em] uppercase text-emerald-700">Full</p>
                                <p v-else-if="open && totals.needs" class="text-[10px] font-semibold tracking-[0.2em] uppercase text-gold-dark">Needs {{ totals.needs }} more</p>
                                <p v-else-if="open && phase === 'checking'" class="text-[10px] font-semibold tracking-[0.2em] uppercase text-gold-dark">Confirming</p>
                                <p v-else-if="open" class="text-[10px] font-semibold tracking-[0.2em] uppercase text-emerald-700">Confirmed</p>
                            </div>
                            <div class="h-2 bg-black/10 overflow-hidden">
                                <div class="h-full bg-gold transition-all duration-700" :style="{ width: totals.fill_percent + '%' }"></div>
                            </div>

                            <!-- Who's in. Two initials each (holding a size, or paid) — enough for a stranger to see it's real. -->
                            <div class="flex items-center gap-3 mt-4">
                                <div class="flex -space-x-2">
                                    <span
                                        v-for="(p, i) in people.slice(0, 6)"
                                        :key="i"
                                        class="w-9 h-9 rounded-full bg-gold text-white text-[11px] font-semibold inline-flex items-center justify-center ring-2 ring-cream"
                                        :title="'In this series'"
                                    >{{ p }}</span>
                                    <span v-if="people.length > 6" class="w-9 h-9 rounded-full bg-black/10 text-black/60 text-[11px] font-semibold inline-flex items-center justify-center ring-2 ring-cream">+{{ people.length - 6 }}</span>
                                    <button
                                        v-if="open && totals.needs && !iAmIn && !myHeld.length"
                                        @click="toSizes"
                                        class="w-9 h-9 rounded-full border-2 border-dashed border-gold text-gold text-sm inline-flex items-center justify-center ring-2 ring-cream hover:bg-gold hover:text-white transition-colors"
                                        title="Take a size"
                                        aria-label="Take a size"
                                    >+</button>
                                </div>
                                <p class="text-sm text-black/65">
                                    <template v-if="iAmIn || myHeld.length">You're in<template v-if="people.length > 1">, with {{ people.length - 1 }} other{{ people.length - 1 === 1 ? '' : 's' }}</template>.</template>
                                    <template v-else-if="people.length">{{ people.length }} {{ people.length === 1 ? 'person is' : 'people are' }} in<template v-if="open && totals.needs"> — and you?</template></template>
                                    <template v-else-if="open">Be the first in.</template>
                                </p>
                            </div>
                        </section>

                        <!-- A run that comes in any colour: the buyer's choice, made before the size. -->
                        <section v-if="colourChoices.length && ((open && totals.needs) || canNext)" id="colours" class="scroll-mt-28">
                            <p class="text-[10px] tracking-widest uppercase text-black/55 mb-1">Choose your colour<template v-if="colour"> · {{ colour }}</template></p>
                            <p :class="['text-sm mb-3 transition-colors', colourNudge ? 'text-gold-dark font-semibold' : 'text-black/60']" aria-live="polite">Pick the colour you want, then take your size. It is written on your order.</p>
                            <div class="flex flex-wrap gap-2">
                                <button v-for="c in colourChoices" :key="c.name" :aria-pressed="colour === c.name"
                                    :class="['flex items-center gap-2 min-h-11 pr-3 border-2 text-sm transition-colors', c.cover ? 'pl-1' : 'pl-3',
                                        colour === c.name ? 'border-gold bg-gold/10 text-gold-dark' : (colourNudge ? 'border-gold bg-white nudge-once' : 'border-black/15 bg-white hover:border-gold')]"
                                    @click="colour = c.name; colourNudge = false">
                                    <img v-if="c.cover" :src="c.cover" alt="" class="w-8 h-10 object-cover object-top" loading="lazy" />
                                    {{ c.name }}
                                </button>
                            </div>
                        </section>

                        <!-- Sizes -->
                        <section id="sizes" class="scroll-mt-28">
                            <p class="text-[10px] tracking-widest uppercase text-black/55 mb-1">{{ open ? 'Take your size' : 'Sizes' }}</p>
                            <p v-if="open && totals.needs" :class="['text-sm mb-3 transition-colors', nudging ? 'text-gold-dark font-semibold' : 'text-black/60']" aria-live="polite">
                                Tap a size to hold it. <strong class="font-semibold">Nothing to pay now</strong> — you pay only once every size is taken and we've confirmed the run with the supplier.
                            </p>
                            <div v-else class="mb-3"></div>
                            <div v-for="g in groups" :key="g.product?.id || 'piece'" class="mb-4 last:mb-0">
                                <p v-if="groups.length > 1" class="text-sm font-medium mb-2">{{ g.product?.title }}</p>
                                <div class="flex flex-wrap gap-2">
                                    <button
                                        v-for="slot in g.slots"
                                        :key="slot.id"
                                        @click="pick(slot)"
                                        :disabled="actingOnSlotId === slot.id || (slot.status === 'available' ? !open : (!canNext || slot.is_mine))"
                                        :class="[
                                            'relative min-w-[4.5rem] min-h-[4.5rem] px-3 py-2 border-2 text-center transition-colors',
                                            slot.status === 'paid' && 'bg-emerald-50 border-emerald-200 text-emerald-800',
                                            slot.status !== 'available' && !slot.is_mine && canNext && 'hover:border-gold cursor-pointer',
                                            holding?.id === slot.id && holdingNext && 'ring-2 ring-gold',
                                            slot.status === 'reserved' && slot.is_mine && 'bg-gold/10 border-gold text-gold-dark cursor-default',
                                            slot.status === 'reserved' && !slot.is_mine && 'bg-amber-50 border-amber-200 text-amber-800',
                                            slot.status === 'available' && open && holding?.id === slot.id && 'bg-gold/10 border-gold text-gold-dark',
                                            slot.status === 'available' && open && holding?.id !== slot.id && (nudging ? 'bg-white border-gold text-gold-dark nudge-once' : 'bg-white border-black/15 hover:border-gold hover:text-gold'),
                                            slot.status === 'available' && !open && 'bg-white border-black/10 text-black/35 cursor-default',
                                        ]"
                                        :title="slot.status === 'paid' ? (slot.is_mine ? 'Yours — paid' : 'Paid') : slot.status === 'reserved' ? (slot.is_mine ? (canPay ? 'Yours — ready to pay for' : 'Yours — nothing to pay yet') : (canNext ? 'Taken in this run — tap to hold it in the next run' : 'Someone is holding this one')) : open ? 'Hold this size' : 'Closed'"
                                    >
                                        <!-- How many have tapped in for this size after the one who has it here. -->
                                        <span v-if="slot.line?.behind" class="absolute -top-2 -right-2 min-w-5 h-5 px-1 rounded-full bg-black text-white text-[10px] font-semibold inline-flex items-center justify-center tabular-nums" :title="`${slot.line.behind} more ${slot.line.behind === 1 ? 'person has' : 'people have'} tapped in for size ${sizeOf(slot)}`">+{{ slot.line.behind }}</span>
                                        <span class="block font-display text-lg leading-none">{{ sizeOf(slot) }}</span>
                                        <span class="block text-[10px] tracking-wider uppercase mt-1.5">
                                            <template v-if="slot.status === 'paid'"><Check class="w-3 h-3 inline -mt-0.5" /> {{ slot.is_mine ? (slot.colour || 'Yours') : slot.buyer || 'Paid' }}</template>
                                            <template v-else-if="slot.status === 'reserved' && slot.is_mine"><Lock class="w-3 h-3 inline -mt-0.5" /> Yours</template>
                                            <template v-else-if="slot.status === 'reserved'"><Lock class="w-3 h-3 inline -mt-0.5" /> {{ slot.buyer || 'Held' }}</template>
                                            <template v-else-if="actingOnSlotId === slot.id"><LoaderCircle class="w-3 h-3 inline animate-spin" /></template>
                                            <template v-else>{{ open ? 'Open' : '—' }}</template>
                                        </span>
                                    </button>
                                </div>
                            </div>
                            <!-- One of each size, like a rail in a shop — but nobody is turned away. -->
                            <p v-if="canNext && totals.taken" class="text-sm text-black/65 mt-3">
                                <strong class="font-semibold text-black/80">Your size is taken?</strong> Tap it to join the line — we hold it for you in the next run of this series, which opens by itself. Same piece, same price. The small number on a size is how many have already tapped in.
                            </p>
                            <p v-if="runNo > 1 || siblingRuns.length" class="text-xs text-black/55 mt-2">
                                This is run {{ runNo }} of this series.
                                <template v-if="siblingRuns.length">Also open:
                                    <template v-for="(r, i) in siblingRuns" :key="r.code"><template v-if="i">, </template><router-link :to="`/shop/series/${r.code}`" class="text-gold-dark underline underline-offset-2">run {{ r.run_no }} ({{ r.taken }}/{{ r.total }} taken)</router-link></template>.
                                </template>
                            </p>
                            <p class="flex flex-wrap gap-x-4 gap-y-1 mt-3 text-[11px] text-black/55">
                                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 border border-black/25 bg-white"></span> Open</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 border border-amber-300 bg-amber-50"></span> Held — not paid yet</span>
                                <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 border border-emerald-300 bg-emerald-50"></span> Paid</span>
                            </p>

                            <!-- Holding a size asks who you are: it is how we tell you the series is ready to pay for. -->
                            <form v-if="holding && (open || holdingNext)" id="hold-form" class="mt-4 border border-gold/40 bg-cream-dark/30 p-4 space-y-3 scroll-mt-28" @submit.prevent="reserve(holding)">
                                <div>
                                    <p class="font-display text-sm tracking-widest uppercase">Hold size {{ sizeOf(holding) }}<template v-if="colour"> in {{ colour }}</template><template v-if="holdingNext"> — next run</template></p>
                                    <p v-if="holdingNext && holding.line" class="text-sm text-black/85 mt-1.5">
                                        <strong class="font-semibold">{{ holding.line.total }} {{ holding.line.total === 1 ? 'person is' : 'people are' }} in line for size {{ sizeOf(holding) }}.</strong> You would be <strong class="font-semibold text-gold-dark">number {{ holding.line.next }}</strong>.
                                    </p>
                                    <p v-if="holdingNext" class="text-xs text-black/70 mt-1">Size {{ sizeOf(holding) }} is taken in this run, so we hold it for you in the next run of the same series. That run fills, is confirmed with the supplier and is paid for on its own — it may take longer than this one.</p>
                                    <p class="text-xs text-black/60 mt-1">No payment now. Tell us where to reach you — we write to you the moment the series is complete and confirmed, with your link to pay.</p>
                                </div>
                                <label v-if="!me || !me.name" class="block text-xs text-black/60">Your name
                                    <input id="hold-name" v-model.trim="who.name" required minlength="2" maxlength="80" autocomplete="name" class="mt-1 w-full border border-black/20 bg-white px-3 py-2.5 text-base focus:border-gold outline-none" />
                                </label>
                                <label class="block text-xs text-black/60">Phone (WhatsApp if you have it)
                                    <input id="hold-phone" v-model.trim="who.phone" required type="tel" inputmode="tel" autocomplete="tel" placeholder="077 123 4567" class="mt-1 w-full border border-black/20 bg-white px-3 py-2.5 text-base focus:border-gold outline-none" />
                                </label>
                                <p v-if="me" class="text-xs text-black/60">We save it to your account, so you are only asked once.</p>
                                <label v-if="!me" class="block text-xs text-black/60">Email
                                    <input v-model.trim="who.email" required type="email" autocomplete="email" class="mt-1 w-full border border-black/20 bg-white px-3 py-2.5 text-base focus:border-gold outline-none" />
                                </label>
                                <label class="flex items-start gap-2 text-xs text-black/65 min-h-11 cursor-pointer">
                                    <input v-model="who.whatsapp" type="checkbox" class="mt-0.5 w-4 h-4 accent-[var(--color-gold)]" />
                                    <span>Tell me on WhatsApp too — that my size is held, each time another size is taken, when it's time to pay, a reminder before my time runs out, and if the series closes. Send STOP there to end it.</span>
                                </label>
                                <div class="flex flex-wrap items-center gap-3">
                                    <button type="submit" :disabled="actingOnSlotId === holding.id" class="inline-flex items-center justify-center gap-2 min-h-11 bg-gold text-white px-6 py-3 text-[10px] font-semibold tracking-[0.25em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-60">
                                        <LoaderCircle v-if="actingOnSlotId === holding.id" class="w-4 h-4 animate-spin" /><Lock v-else class="w-4 h-4" /> Hold it — nothing to pay yet
                                    </button>
                                    <button type="button" class="min-h-11 text-xs text-black/55 underline" @click="holding = null; holdingNext = false">Not now</button>
                                </div>
                                <p class="text-[11px] text-black/45">Used only for this series. See our <router-link to="/privacy" class="underline">privacy page</router-link>.</p>
                            </form>
                            <p v-if="error" class="text-sm text-red-600 mt-3">{{ error }}</p>
                            <!-- The same piece in its other size runs: each is its own series. -->
                            <p v-if="campaign.other_runs?.length" class="text-sm text-black/65 mt-4">
                                Need a different size? This piece is also running in
                                <template v-for="(o, i) in campaign.other_runs" :key="o.code"><template v-if="i"> and </template><router-link :to="`/shop/series/${o.code}`" class="text-gold-dark underline underline-offset-2 hover:text-gold">sizes {{ o.sizes }}</router-link></template>.
                            </p>
                        </section>

                        <!-- The one thing to do next -->
                        <section>
                            <!-- Confirmed, and this person holds a size: now — and only now — they pay. -->
                            <template v-if="canPay">
                                <button
                                    @click="pay" :disabled="actingOnSlotId === 'pay'"
                                    class="flex items-center justify-center gap-2 w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-60"
                                >
                                    <LoaderCircle v-if="actingOnSlotId === 'pay'" class="w-4 h-4 animate-spin" />
                                    Pay for size {{ myHeld.map(sizeOf).join(', ') }}<template v-if="myTotalLabel"> · {{ myTotalLabel }}</template>
                                    <ArrowRight class="w-4 h-4" />
                                </button>
                                <div class="mt-2 border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                                    <p><Check class="w-4 h-4 inline -mt-0.5" /> Every size was taken and the supplier has confirmed the run.<template v-if="payByLabel"> Please pay by <strong class="font-semibold">{{ payByLabel }}</strong> — after that your size is offered to someone else.</template></p>
                                </div>
                                <label v-if="myWhatsapp !== null" class="mt-2 flex items-start gap-2 text-xs text-black/70 min-h-11 cursor-pointer border border-black/10 bg-white px-3 py-2.5">
                                    <input type="checkbox" :checked="myWhatsapp" :disabled="savingWhatsapp" @change="setWhatsapp($event.target.checked)" class="mt-0.5 w-4 h-4 accent-[var(--color-gold)]" />
                                    <span><strong class="font-medium text-black">Tell me on WhatsApp too</strong> — that my size is held, each time another size is taken, when it's time to pay, a reminder before my time runs out, and if the series closes. We use the number on your size.</span>
                                </label>
                                <div v-if="myTelegram !== null" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-black/70 border border-black/10 bg-white px-3 py-2.5">
                                    <Send class="w-4 h-4 text-gold-dark shrink-0" />
                                    <template v-if="myTelegram">
                                        <span class="flex-1 min-w-[10rem]"><strong class="font-medium text-black">Telegram is on</strong> — this series' news reaches you there, with the photo and the sizes.</span>
                                        <button type="button" :disabled="savingTelegram" @click="setTelegram(false)" class="min-h-11 underline text-black/55 hover:text-red-600">Turn off</button>
                                    </template>
                                    <template v-else>
                                        <span class="flex-1 min-w-[10rem]"><strong class="font-medium text-black">Prefer Telegram?</strong> Get the same news there, free — it opens our bot; press Start.</span>
                                        <button type="button" :disabled="savingTelegram" @click="setTelegram(true)" class="min-h-11 inline-flex items-center gap-2 border border-black px-4 text-[10px] font-semibold tracking-[0.2em] uppercase hover:bg-black hover:text-white transition-colors">Tell me on Telegram</button>
                                    </template>
                                </div>
                                <button v-for="s in myHeld" :key="s.id" @click="release(s)" :disabled="actingOnSlotId === s.id" class="min-h-11 mr-4 inline-flex items-center gap-1 text-xs text-black/55 hover:text-red-600 transition-colors">
                                    <X class="w-3.5 h-3.5" /> Let size {{ sizeOf(s) }} go
                                </button>
                            </template>
                            <!-- Holding, and nothing to pay yet. -->
                            <template v-else-if="myHeld.length && open">
                                <div class="border border-gold/40 bg-gold/10 px-4 py-4 text-sm text-black/80">
                                    <p class="font-medium"><Lock class="w-4 h-4 inline -mt-0.5 text-gold-dark" /> You're holding size {{ myHeld.map(sizeOf).join(', ') }}. Nothing to pay yet.</p>
                                    <p v-for="s in myHeld.filter((x) => x.line && (x.line.place > 1 || x.line.behind))" :key="'line-' + s.id" class="mt-1.5 text-black/75">
                                        You are <strong class="font-semibold text-gold-dark">number {{ s.line.place }}</strong> in line for size {{ sizeOf(s) }}<template v-if="s.line.behind"> — {{ s.line.behind }} more {{ s.line.behind === 1 ? 'person has' : 'people have' }} tapped in after you</template>. <template v-if="runNo > 1">Your size is in run {{ runNo }}, which fills and is confirmed on its own.</template>
                                    </p>
                                    <p v-if="phase === 'checking'" class="mt-1.5 text-black/65">Every size is now taken. We're confirming with the supplier that the run is still available — we'll write to you the moment it is, with your link to pay.</p>
                                    <p v-else class="mt-1.5 text-black/65">{{ totals.needs }} more size{{ totals.needs === 1 ? '' : 's' }} to go. When every size is taken we confirm the run with the supplier, then write to you to pay — you'll have {{ payHours }} hours.</p>
                                </div>
                                <label v-if="myWhatsapp !== null" class="mt-2 flex items-start gap-2 text-xs text-black/70 min-h-11 cursor-pointer border border-black/10 bg-white px-3 py-2.5">
                                    <input type="checkbox" :checked="myWhatsapp" :disabled="savingWhatsapp" @change="setWhatsapp($event.target.checked)" class="mt-0.5 w-4 h-4 accent-[var(--color-gold)]" />
                                    <span><strong class="font-medium text-black">Tell me on WhatsApp too</strong> — that my size is held, each time another size is taken, when it's time to pay, a reminder before my time runs out, and if the series closes. We use the number on your size.</span>
                                </label>
                                <div v-if="myTelegram !== null" class="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-black/70 border border-black/10 bg-white px-3 py-2.5">
                                    <Send class="w-4 h-4 text-gold-dark shrink-0" />
                                    <template v-if="myTelegram">
                                        <span class="flex-1 min-w-[10rem]"><strong class="font-medium text-black">Telegram is on</strong> — this series' news reaches you there, with the photo and the sizes.</span>
                                        <button type="button" :disabled="savingTelegram" @click="setTelegram(false)" class="min-h-11 underline text-black/55 hover:text-red-600">Turn off</button>
                                    </template>
                                    <template v-else>
                                        <span class="flex-1 min-w-[10rem]"><strong class="font-medium text-black">Prefer Telegram?</strong> Get the same news there, free — it opens our bot; press Start.</span>
                                        <button type="button" :disabled="savingTelegram" @click="setTelegram(true)" class="min-h-11 inline-flex items-center gap-2 border border-black px-4 text-[10px] font-semibold tracking-[0.2em] uppercase hover:bg-black hover:text-white transition-colors">Tell me on Telegram</button>
                                    </template>
                                </div>
                                <button v-for="s in myHeld" :key="s.id" @click="release(s)" :disabled="actingOnSlotId === s.id" class="min-h-11 mr-4 inline-flex items-center gap-1 text-xs text-black/55 hover:text-red-600 transition-colors">
                                    <X class="w-3.5 h-3.5" /> Let size {{ sizeOf(s) }} go
                                </button>
                                <button v-if="totals.needs" @click="toSizes" class="min-h-11 text-xs text-gold-dark underline underline-offset-2">Hold another size</button>
                            </template>
                            <template v-else-if="full">
                                <div class="border border-emerald-200 bg-emerald-50 px-4 py-4 text-sm text-emerald-800 text-center">
                                    <Check class="w-4 h-4 inline -mt-0.5" /> Every size is paid. The series is being ordered.
                                </div>
                                <button v-if="canNext" @click="toSizes" class="mt-2 flex items-center justify-center gap-2 w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                                    Want one? Hold your size in the next run <ArrowRight class="w-4 h-4" />
                                </button>
                            </template>
                            <template v-else-if="!open">
                                <div class="border border-black/10 bg-cream-dark/30 px-4 py-4 text-sm text-black/60 text-center">
                                    <template v-if="campaign.status === 'cancelled'">This series is not going ahead. Nobody who was holding a size paid anything; anyone who had already paid has it back as BLESSLUXE credit, or a voucher by email.</template>
                                    <template v-else-if="expired || campaign.status === 'closed'">This series didn't fill in time, so nothing was ordered. Nobody who was holding a size paid anything; anyone who had already paid has it back as BLESSLUXE credit, or a voucher by email.</template>
                                    <template v-else>This series is closed.</template>
                                </div>
                            </template>
                            <template v-else-if="!totals.needs">
                                <div class="border border-black/10 bg-cream-dark/30 px-4 py-4 text-sm text-black/70 text-center">
                                    <template v-if="phase === 'checking'">Every size is held. We're confirming the run with the supplier before anyone pays.</template>
                                    <template v-else>Every size is taken and the run is confirmed — the people holding sizes are paying now. A size nobody pays for in time opens here again.</template>
                                </div>
                                <button v-if="canNext" @click="toSizes" class="mt-2 flex items-center justify-center gap-2 w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                                    Hold your size in the next run <ArrowRight class="w-4 h-4" />
                                </button>
                            </template>
                            <template v-else>
                                <button
                                    @click="toSizes"
                                    class="flex items-center justify-center gap-2 w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors"
                                >
                                    <template v-if="openSlots.length === 1">Hold size {{ sizeOf(openSlots[0]) }} — the last one</template>
                                    <template v-else>Hold your size</template>
                                    <ArrowRight class="w-4 h-4" />
                                </button>
                                <p class="text-xs text-black/55 text-center mt-2">
                                    <template v-if="phase === 'paying'">This series is already confirmed — hold a size and you can pay for it straight away.</template>
                                    <template v-else>No payment now. You pay only when every size is taken and we've confirmed the run with the supplier.</template>
                                </p>
                            </template>

                            <!-- In, and it hasn't filled yet: the way out is here, not in an email to support. -->
                            <div v-if="iAmIn && open && !full" class="mt-4 border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                                <p><Check class="w-4 h-4 inline -mt-0.5" /> You've paid for size {{ myPaidSlots.map(sizeOf).join(', ') }}. We'll tell you the moment every size is paid and the run is ordered.</p>
                                <button v-for="s in myPaidSlots" :key="s.id" class="min-h-11 text-xs text-emerald-900/70 underline hover:text-red-700 mr-4 disabled:opacity-50" :disabled="actingOnSlotId === s.id" @click="leave(s)">
                                    Changed your mind? Give back size {{ sizeOf(s) }}
                                </button>
                            </div>

                            <!-- The three worries, answered where the money is asked for. -->
                            <ul class="mt-4 space-y-1.5 text-xs text-black/60">
                                <li class="flex items-start gap-2"><Lock class="w-3.5 h-3.5 text-emerald-600 mt-0.5 flex-shrink-0" /> Holding a size costs nothing. You pay only when every size is taken and we have confirmed the run with the supplier.</li>
                                <li class="flex items-start gap-2"><ShieldCheck class="w-3.5 h-3.5 text-emerald-600 mt-0.5 flex-shrink-0" /> Paid to BLESSLUXE, never to a person.</li>
                                <li class="flex items-start gap-2"><ShieldCheck class="w-3.5 h-3.5 text-emerald-600 mt-0.5 flex-shrink-0" /> {{ campaign.shipping ? `Shipping (${campaign.shipping.share_label}) is added at checkout — shown before you pay.` : 'Shipping will be paid on collection — it is not in this price.' }}</li>
                                <li class="flex items-start gap-2"><Clock class="w-3.5 h-3.5 text-emerald-600 mt-0.5 flex-shrink-0" /> Once it's confirmed you have {{ payHours }} hours to pay. A size not paid for by then is offered to someone else.</li>
                                <li class="flex items-start gap-2"><RotateCcw class="w-3.5 h-3.5 text-emerald-600 mt-0.5 flex-shrink-0" /> If the supplier no longer has it, the series is closed and nobody has paid a cent.</li>
                            </ul>
                        </section>

                        <!-- Share: the series fills because someone passes it on -->
                        <section v-if="open && totals.needs" class="border-t border-gold/15 pt-5">
                            <p class="font-display text-sm tracking-widest uppercase mb-1">Help it fill</p>
                            <p class="text-xs text-black/55 mb-3">
                                Send it to a friend who's your size — or isn't. The message is written for you<template v-if="openSizes.length">, with the sizes still open</template>.
                            </p>
                            <div class="grid grid-cols-2 gap-2">
                                <a
                                    :href="whatsappHref"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex items-center justify-center gap-2 min-h-11 bg-emerald-600 text-white px-4 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase hover:bg-emerald-700 transition-colors"
                                >
                                    <MessageCircle class="w-4 h-4" /> WhatsApp
                                </a>
                                <button
                                    @click="copyLink"
                                    class="inline-flex items-center justify-center gap-2 min-h-11 border border-black/20 px-4 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase hover:border-black/50 transition-colors"
                                >
                                    <Check v-if="copied" class="w-4 h-4 text-emerald-600" /><Link2 v-else class="w-4 h-4" /> {{ copied ? 'Copied' : 'Copy' }}
                                </button>
                                <button
                                    v-if="canNativeShare"
                                    @click="nativeShare"
                                    class="col-span-2 inline-flex items-center justify-center gap-2 min-h-11 text-[10px] font-semibold tracking-[0.2em] uppercase text-black/60 hover:text-gold transition-colors"
                                >
                                    <Share2 class="w-4 h-4" /> More ways to share
                                </button>
                            </div>
                            <p class="mt-3 text-xs text-black/45 border-l-2 border-gold/40 pl-3 italic leading-relaxed">{{ shareText }}</p>
                        </section>
                    </div>
                </div>
            </div>

            <!-- ─── Below: the group, the piece, and how this works ───────── -->
            <div class="lg:grid lg:grid-cols-12 lg:gap-12 mt-14">
                <div class="lg:col-span-7">
                    <!-- The group chat a WhatsApp series would have — minus the screenshots. -->
                    <SeriesTalk :code="code" :campaign="campaign" :customer="customer" :i-am-in="iAmIn" />
                </div>

                <!-- Beside the chat: the piece, and how all of this works. -->
                <aside class="lg:col-span-5 mt-12 lg:mt-0 space-y-10">
                    <section v-if="product?.description">
                        <h2 class="font-display text-lg tracking-widest uppercase mb-3">About the piece</h2>
                        <p class="text-sm text-black/75 leading-relaxed whitespace-pre-line">{{ product.description }}</p>
                        <router-link v-if="product.handle" :to="`/shop/${product.handle}`" class="inline-flex items-center gap-1.5 mt-4 text-[10px] tracking-widest uppercase text-gold-dark underline underline-offset-4 hover:text-gold min-h-11">
                            <Eye class="w-3.5 h-3.5" /> See the piece, its reviews and how it fits
                        </router-link>
                    </section>
                    <section v-else-if="product?.handle">
                        <router-link :to="`/shop/${product.handle}`" class="inline-flex items-center gap-1.5 text-[10px] tracking-widest uppercase text-gold-dark underline underline-offset-4 hover:text-gold min-h-11">
                            <Eye class="w-3.5 h-3.5" /> See the piece, its reviews and how it fits
                        </router-link>
                    </section>

                    <section>
                        <h2 class="font-display text-lg tracking-widest uppercase mb-4">How a series works</h2>
                        <ol class="border border-gold/20 bg-cream-dark/30 divide-y divide-gold/15">
                            <li class="flex gap-4 p-4">
                                <p class="font-script text-2xl text-gold leading-none w-5 flex-shrink-0">1</p>
                                <div><p class="font-medium text-sm mb-0.5">Hold your size</p><p class="text-xs text-black/60 leading-relaxed">Free. Signed in, it is one tap; without an account it takes a name, a phone and an email. It's yours — nobody else can take it. Nothing is paid yet.</p></div>
                            </li>
                            <li class="flex gap-4 p-4">
                                <p class="font-script text-2xl text-gold leading-none w-5 flex-shrink-0">2</p>
                                <div><p class="font-medium text-sm mb-0.5">We confirm it with the supplier</p><p class="text-xs text-black/60 leading-relaxed">When every size is held, we check that the run is still available. If it isn't, the series is closed and nobody has paid anything.</p></div>
                            </li>
                            <li class="flex gap-4 p-4">
                                <p class="font-script text-2xl text-gold leading-none w-5 flex-shrink-0">3</p>
                                <div><p class="font-medium text-sm mb-0.5">Then everyone pays BLESSLUXE</p><p class="text-xs text-black/60 leading-relaxed">We write to you with your link. You have {{ payHours }} hours to pay by EcoCash or card — to us, not to whoever started the group. Your size turns green for everyone to see; one that isn't paid for in time is offered to someone else.</p></div>
                            </li>
                            <li class="flex gap-4 p-4">
                                <p class="font-script text-2xl text-gold leading-none w-5 flex-shrink-0">4</p>
                                <div><p class="font-medium text-sm mb-0.5">It ships together</p><p class="text-xs text-black/60 leading-relaxed">When the last size is paid, everyone is told and the run is ordered as one. {{ campaign.shipping ? 'The cost of bringing it in is shared equally and added at checkout.' : 'Shipping will be paid on collection.' }} If a paid series ever can't go ahead, what was paid comes back at once as BLESSLUXE credit, or a voucher for a buyer without an account.</p></div>
                            </li>
                        </ol>
                    </section>

                    <section>
                        <h2 class="font-display text-lg tracking-widest uppercase mb-4">Why it's better than a group chat</h2>
                        <!-- Native <details>: opens with a keyboard, reads to a screen reader,
                             needs no state. The headings alone say enough; the detail is there
                             for whoever wants it. -->
                        <div class="border border-gold/20 divide-y divide-gold/15 text-sm">
                            <details v-for="(r, i) in reasons" :key="i" class="group/why">
                                <summary class="flex items-center gap-3 px-4 min-h-12 py-3 cursor-pointer list-none select-none hover:bg-cream-dark/30 transition-colors [&::-webkit-details-marker]:hidden">
                                    <component :is="r.icon" class="w-4 h-4 text-gold flex-shrink-0" />
                                    <span class="flex-1 font-medium">{{ r.title }}</span>
                                    <ChevronDown class="w-4 h-4 text-black/40 flex-shrink-0 transition-transform group-open/why:rotate-180" />
                                </summary>
                                <p class="px-4 pb-4 pl-11 -mt-1 text-black/65 leading-relaxed">{{ r.body }}</p>
                            </details>
                        </div>
                    </section>
                </aside>
            </div>
        </div>

        <!-- Phone: the state and the next step ride along the bottom, clear of the LUXE launcher. -->
        <div v-if="campaign && !loading && !notFound" class="lg:hidden fixed bottom-0 inset-x-0 z-40 bg-cream border-t border-gold/20 px-4 py-3 pr-24 flex items-center gap-3">
            <div class="min-w-0">
                <p class="text-sm font-semibold leading-tight">{{ totals.taken }}/{{ totals.total }} <span class="font-normal text-black/55">taken</span></p>
                <p class="text-[10px] tracking-widest uppercase" :class="full ? 'text-emerald-700' : 'text-gold-dark'">
                    <template v-if="canPay">Confirmed · pay now</template>
                    <template v-else-if="myHeld.length && open">Yours · nothing to pay yet</template>
                    <template v-else-if="full">Full</template>
                    <template v-else-if="open && totals.needs">Needs {{ totals.needs }} more</template>
                    <template v-else-if="open">{{ phase === 'checking' ? 'Confirming' : 'Confirmed' }}</template>
                    <template v-else>Closed</template>
                </p>
            </div>
            <button v-if="canPay" @click="pay" class="ml-auto bg-gold text-white px-5 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase whitespace-nowrap">Pay now</button>
            <button v-else-if="open && totals.needs && !myHeld.length" @click="toSizes" class="ml-auto bg-gold text-white px-5 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase whitespace-nowrap">{{ openSlots.length === 1 ? `Hold size ${sizeOf(openSlots[0])}` : 'Hold a size' }}</button>
            <a v-else-if="open" :href="whatsappHref" target="_blank" rel="noopener" class="ml-auto border border-black/20 px-5 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase whitespace-nowrap">Share</a>
        </div>
    </div>
</template>
