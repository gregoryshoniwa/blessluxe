<script>
import { api } from '../../lib/api.js';
import ProductStrip from '../components/ProductStrip.vue';
import ProductTryOns from '../components/hive/ProductTryOns.vue';
import ProductRatingSummary from '../components/ProductRatingSummary.vue';
import ProductReviews from '../components/ProductReviews.vue';
import { recentlyViewed } from '../recently-viewed.js';
import { setCrumbs } from '../crumbs.js';
import { cart } from '../cart-store.js';
import { Check, ArrowRight, Plane, MapPin, ChevronLeft, ChevronRight } from 'lucide-vue-next';

export default {
    name: 'ProductDetailPage',
    components: { ProductStrip, ProductTryOns, ProductRatingSummary, ProductReviews, Check, ArrowRight, Plane, MapPin, ChevronLeft, ChevronRight },
    data() {
        return {
            product: null,
            seriesOffer: null,      // this piece also runs as a series: { path, price_label }
            imageIndex: 0,          // which photo the gallery shows
            touchX: null,
            loading: true,
            notFound: false,
            selectedVariantId: null,
            quantity: 1,
            adding: false,
            // Two different lifetimes: the button says "Added ✓" for a moment so
            // it can go back to adding another, while the ways onward STAY —
            // a confirmation that disappears is one nobody manages to click.
            flash: false,
            inBag: 0,
            addError: '',
            heroHovering: false,
            // Expose the module so the template can read `recentlyViewed.ids(...)`.
            recentlyViewed,
        };
    },
    computed: {
        handle() {
            return this.$route.params.handle;
        },
        selectedVariant() {
            if (!this.product) return null;
            return this.product.variants.find((v) => v.id === this.selectedVariantId) || this.product.variants[0] || null;
        },
        /**
         * A piece whose variants are size AND colour ("44 / Black") is offered as two
         * choices. Null for an ordinary piece, which keeps its single row of sizes.
         */
        options() {
            const vs = this.product?.variants || [];
            if (!vs.length || !vs.every((v) => String(v.title).includes(' / '))) return null;
            const parts = vs.map((v) => String(v.title).split(' / '));
            const mine = String(this.selectedVariant?.title || '').split(' / ');
            const uniq = (i) => [...new Set(parts.map((p) => p[i]))];

            return [
                { label: 'Colour', part: 1, values: uniq(1), chosen: mine[1] },
                { label: 'Size', part: 0, values: uniq(0), chosen: mine[0] },
            ];
        },
        priceLabel() {
            const cents = this.selectedVariant?.price;
            return cents != null ? '$' + (cents / 100).toFixed(2) : '—';
        },
        /** Every photo once: the primary first, then the rest in their saved order. */
        gallery() {
            if (!this.product) return [];
            const primary = (this.product.media || []).find((m) => m.is_primary && m.media_type === 'image')?.media_url;
            const urls = [primary, ...(this.product.images || []).map((i) => i.url), this.product.thumbnail].filter(Boolean);
            return [...new Set(urls)];
        },
        heroImage() { return this.gallery[this.imageIndex] || this.gallery[0] || null; },
        // Muted, looping, chrome-less YouTube embed for the hero hover.
        youtubeHoverSrc() {
            const embed = this.product?.video?.embed_url;
            if (!embed) return null;
            const id = embed.split('/').pop();
            return `${embed}?autoplay=1&mute=1&controls=0&loop=1&playlist=${id}&playsinline=1&rel=0&modestbranding=1`;
        },
        breadcrumb() {
            if (!this.product?.catalogues?.length) return null;
            const c = this.product.catalogues[0];
            return c.heading
                ? `${c.heading.name} · ${c.name}`
                : c.name;
        },
        inStock() {
            const v = this.selectedVariant;
            if (!v) return false;
            if (!v.manage_inventory) return true;
            return (v.inventory_quantity || 0) > 0;
        },
    },
    watch: {
        handle: {
            immediate: true,
            handler() { this.fetchProduct(); },
        },
    },
    beforeUnmount() { clearTimeout(this.flashTimer); },
    methods: {
        /** Change the size or the colour, keeping the other; the variant is whichever has both. */
        choose(part, value) {
            const now = String(this.selectedVariant?.title || '').split(' / ');
            now[part] = value;
            const v = this.product.variants.find((x) => x.title === now.join(' / '));
            if (v) this.selectedVariantId = v.id;
        },
        showImage(i) {
            const n = this.gallery.length;
            if (n) this.imageIndex = (i + n) % n;
        },
        onTouchStart(e) { this.touchX = e.touches[0].clientX; },
        /** A sideways swipe of 40px or more turns the page; anything less is a tap or a scroll. */
        onTouchEnd(e) {
            if (this.touchX == null) return;
            const dx = e.changedTouches[0].clientX - this.touchX;
            this.touchX = null;
            if (Math.abs(dx) >= 40) this.showImage(this.imageIndex + (dx < 0 ? 1 : -1));
        },
        async fetchProduct() {
            this.loading = true;
            this.notFound = false;
            try {
                const res = await fetch(`/api/store/products/${encodeURIComponent(this.handle)}`);
                if (res.status === 404) {
                    this.notFound = true;
                    return;
                }
                if (!res.ok) return;
                const data = await res.json();
                // A series piece is bought through its series, not here.
                if (data.redirect) { this.$router.replace(data.redirect); return; }
                this.product = data.product;
                this.seriesOffer = data.series_offer?.kind === 'series' ? data.series_offer : null;
                this.imageIndex = 0;
                const c = this.product.catalogues?.[0];
                setCrumbs([
                    c?.heading && { label: c.heading.name, to: c.heading.is_sale ? '/shop?sale=true' : `/shop?heading=${c.heading.handle}` },
                    c && !c.heading?.is_sale && { label: c.name, to: `/shop?catalogue=${c.handle}` },
                    !c && { label: 'Shop', to: '/shop' },
                    { label: this.product.title },
                ]);
                this.selectedVariantId = this.product.variants?.[0]?.id || null;
                // Stamp this view onto the recently-viewed list.
                recentlyViewed.record(this.product.id);
            } finally {
                this.loading = false;
            }
        },
        async addToCart() {
            if (!this.selectedVariant) return;
            this.adding = true;
            this.addError = '';
            this.flash = false;
            try {
                // The store adds it, tells the header, and slides the bag open
                // so the size and price can be checked without leaving the page.
                const c = await cart.add(this.selectedVariant.id, this.quantity);
                this.inBag = c?.item_count || this.inBag + this.quantity;
                this.flash = true;
                clearTimeout(this.flashTimer);
                this.flashTimer = setTimeout(() => { this.flash = false; }, 1800);
            } catch (e) {
                this.addError = e.payload?.error || 'Could not add to bag.';
            } finally {
                this.adding = false;
            }
        },
    },
};
</script>

<template>
    <div class="max-w-[1600px] mx-auto px-[5%] py-12 min-h-[60vh]">
        <div v-if="loading" class="grid grid-cols-1 lg:grid-cols-2 gap-12 animate-pulse">
            <div class="aspect-[3/4] bg-cream-dark" />
            <div class="space-y-4">
                <div class="h-3 w-1/4 bg-cream-dark" />
                <div class="h-8 w-3/4 bg-cream-dark" />
                <div class="h-4 w-1/3 bg-cream-dark" />
                <div class="h-7 w-1/4 bg-cream-dark mt-4" />
                <div class="h-16 w-full bg-cream-dark mt-6" />
                <div class="grid grid-cols-5 gap-2 mt-8">
                    <div v-for="n in 5" :key="n" class="h-10 bg-cream-dark" />
                </div>
                <div class="h-12 w-full bg-cream-dark mt-8" />
            </div>
        </div>

        <div v-else-if="notFound" class="text-center py-24">
            <p class="font-script text-3xl text-gold">404</p>
            <h1 class="font-display text-3xl tracking-widest uppercase mb-2">Product not found</h1>
            <p class="text-sm text-black/65 mb-6">We couldn't find a product with that handle.</p>
            <router-link to="/shop" class="inline-block bg-gold text-white px-8 py-3 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                Back to Shop
            </router-link>
        </div>

        <div v-else-if="product" class="grid grid-cols-1 lg:grid-cols-2 gap-12">
            <div class="min-w-0">
            <div
                class="relative aspect-[3/4] bg-cream-dark overflow-hidden group/gal"
                tabindex="0"
                aria-roledescription="carousel"
                :aria-label="`${product.title} — photo ${imageIndex + 1} of ${gallery.length}`"
                @mouseenter="heroHovering = true"
                @mouseleave="heroHovering = false"
                @touchstart.passive="onTouchStart"
                @touchend="onTouchEnd"
                @keydown.left.prevent="showImage(imageIndex - 1)"
                @keydown.right.prevent="showImage(imageIndex + 1)"
            >
                <Transition name="gal" mode="out-in">
                    <img
                        v-if="heroImage"
                        :key="heroImage"
                        :src="heroImage"
                        :alt="`${product.title} — photo ${imageIndex + 1}`"
                        class="w-full h-full object-cover object-top"
                    />
                </Transition>

                <!-- More than one photo: arrows (always on phones, on hover on desktop) and a count. -->
                <template v-if="gallery.length > 1">
                    <button @click="showImage(imageIndex - 1)" class="absolute left-3 top-1/2 -translate-y-1/2 z-10 w-11 h-11 rounded-full bg-white/85 text-black inline-flex items-center justify-center shadow-sm hover:bg-white lg:opacity-0 lg:group-hover/gal:opacity-100 focus-visible:opacity-100 transition-opacity" aria-label="Previous photo"><ChevronLeft class="w-5 h-5" /></button>
                    <button @click="showImage(imageIndex + 1)" class="absolute right-3 top-1/2 -translate-y-1/2 z-10 w-11 h-11 rounded-full bg-white/85 text-black inline-flex items-center justify-center shadow-sm hover:bg-white lg:opacity-0 lg:group-hover/gal:opacity-100 focus-visible:opacity-100 transition-opacity" aria-label="Next photo"><ChevronRight class="w-5 h-5" /></button>
                    <span class="absolute bottom-3 right-3 z-10 bg-black/55 text-white text-[10px] tracking-widest px-2 py-1 tabular-nums">{{ imageIndex + 1 }} / {{ gallery.length }}</span>
                </template>

                <!-- Video plays over the hero image on hover, same as the shop card. -->
                <template v-if="product.video && heroHovering">
                    <video
                        v-if="product.video.kind === 'upload'"
                        :src="product.video.url"
                        autoplay
                        muted
                        loop
                        playsinline
                        class="absolute inset-0 w-full h-full object-cover object-top"
                    />
                    <iframe
                        v-else-if="youtubeHoverSrc"
                        :src="youtubeHoverSrc"
                        class="absolute inset-0 w-full h-full pointer-events-none"
                        frameborder="0"
                        allow="autoplay; encrypted-media"
                        title="Product video"
                    />
                </template>

                <!-- Video badge -->
                <span
                    v-if="product.video"
                    class="absolute bottom-3 left-3 z-10 w-8 h-8 rounded-full bg-black/55 backdrop-blur flex items-center justify-center"
                    title="Hover to play video"
                >
                    <svg class="w-3.5 h-3.5 text-white fill-white" viewBox="0 0 24 24"><path d="M8 5v14l11-7z" /></svg>
                </span>
            </div>
            <!-- Every photo as a thumbnail; the one showing is outlined in gold. -->
            <div v-if="gallery.length > 1" class="scroll-strip flex gap-2 mt-3 overflow-x-auto">
                <button
                    v-for="(src, i) in gallery"
                    :key="src"
                    @click="showImage(i)"
                    :aria-label="`Show photo ${i + 1}`"
                    :aria-current="i === imageIndex ? 'true' : null"
                    :class="['flex-shrink-0 w-16 sm:w-20 aspect-[3/4] overflow-hidden border-2 transition-colors', i === imageIndex ? 'border-gold' : 'border-transparent opacity-70 hover:opacity-100']"
                >
                    <img :src="src" alt="" loading="lazy" class="w-full h-full object-cover object-top" />
                </button>
            </div>
            </div>
            <div>
                <p v-if="breadcrumb" class="text-[10px] tracking-widest uppercase text-black/55 mb-2">{{ breadcrumb }}</p>
                <h1 class="font-display text-3xl md:text-4xl mb-2">{{ product.title }}</h1>
                <p v-if="product.subtitle" class="text-sm text-black/55 mb-3">{{ product.subtitle }}</p>
                <p :class="['text-2xl text-gold-dark', seriesOffer ? 'mb-2' : 'mb-6']">{{ priceLabel }}</p>
                <!-- The same piece for less, for whoever will wait: it is filling as a series right now. -->
                <p v-if="seriesOffer" class="text-sm text-black/65 mb-6 border-l-2 border-gold pl-3">
                    Happy to wait a little? This piece is also filling as a series.
                    <router-link :to="seriesOffer.path" class="text-gold-dark underline underline-offset-2 hover:text-gold">Join it and pay {{ seriesOffer.price_label }}</router-link>.
                </p>

                <p v-if="product.description" class="text-sm text-black/70 leading-relaxed mb-8">
                    {{ product.description }}
                </p>

                <!-- Sizes AND colours ("44 / Black"): two choices, not one long row of every pair. -->
                <div v-if="options" class="mb-6 space-y-4">
                    <div v-for="o in options" :key="o.label">
                        <p class="text-xs tracking-widest uppercase text-black/55 mb-2">{{ o.label }} · {{ o.chosen || '—' }}</p>
                        <div class="flex flex-wrap gap-2">
                            <button v-for="v in o.values" :key="v" :aria-pressed="o.chosen === v" @click="choose(o.part, v)"
                                :class="['border px-4 py-2 text-sm transition-colors', o.chosen === v ? 'border-gold text-gold' : 'border-black/15 hover:border-gold']">{{ v }}</button>
                        </div>
                    </div>
                </div>
                <div v-else-if="product.variants.length" class="mb-6">
                    <p class="text-xs tracking-widest uppercase text-black/55 mb-2">
                        Size · {{ selectedVariant?.title || '—' }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <button
                            v-for="v in product.variants"
                            :key="v.id"
                            @click="selectedVariantId = v.id"
                            :class="[
                                'border px-4 py-2 text-sm transition-colors',
                                selectedVariantId === v.id ? 'border-gold text-gold' : 'border-black/15 hover:border-gold',
                            ]"
                        >
                            {{ v.title }}
                        </button>
                    </div>
                </div>

                <!-- The verdict in one line; the reviews themselves are below, full width. -->
                <ProductRatingSummary v-if="product" :handle="product.handle" :product="product" />

                <!-- Where the piece is now, and what that means for delivery. -->
                <div v-if="product.sourcing" class="flex items-start gap-2 border border-black/10 px-4 py-3 mb-6">
                    <component :is="product.sourcing.kind === 'local' ? 'MapPin' : 'Plane'" class="w-4 h-4 mt-0.5 flex-shrink-0" :class="product.sourcing.kind === 'local' ? 'text-emerald-600' : 'text-black/55'" />
                    <p class="text-sm">
                        <span class="font-medium">{{ product.sourcing.label }} · {{ product.sourcing.eta }}</span>
                        <span class="block text-xs text-black/55 mt-0.5">{{ product.sourcing.note }}</span>
                    </p>
                </div>

                <div class="flex items-center gap-3 mb-8">
                    <div class="flex border border-black/15">
                        <button @click="quantity = Math.max(1, quantity - 1)" class="px-3 py-2 hover:bg-cream-dark">−</button>
                        <span class="px-4 py-2 min-w-[40px] text-center">{{ quantity }}</span>
                        <button @click="quantity++" class="px-3 py-2 hover:bg-cream-dark">+</button>
                    </div>
                    <p v-if="!inStock" class="text-sm text-red-600">Out of stock</p>
                </div>

                <button
                    @click="addToCart"
                    :disabled="!inStock || adding"
                    class="w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-40 disabled:cursor-not-allowed"
                >
                    {{ adding ? 'Adding…' : flash ? 'Added to Bag ✓' : inStock ? 'Add to Bag' : 'Unavailable' }}
                </button>
                <p v-if="addError" class="text-sm text-red-600 mt-3">{{ addError }}</p>

                <!-- Stays put until they leave the page: carry on browsing, look
                     at the bag, or go and pay. -->
                <div v-if="inBag > 0" class="border border-gold/30 bg-cream-dark/40 p-4 mt-3">
                    <p class="flex items-center justify-center gap-2 text-sm mb-3">
                        <Check class="w-4 h-4 text-emerald-600" />
                        In your bag · {{ inBag }} item{{ inBag === 1 ? '' : 's' }}
                    </p>
                    <div class="grid grid-cols-2 gap-2">
                        <router-link to="/cart" class="flex items-center justify-center min-h-11 border border-black/20 px-3 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase hover:border-black/40 transition-colors">
                            View bag
                        </router-link>
                        <router-link to="/checkout" class="flex items-center justify-center gap-1.5 min-h-11 bg-gold text-white px-3 py-3 text-[10px] font-semibold tracking-[0.2em] uppercase hover:bg-gold-dark transition-colors">
                            Checkout
                            <ArrowRight class="w-3.5 h-3.5" />
                        </router-link>
                    </div>
                </div>

            </div>
        </div>

        <!-- Reviews get the whole width: a distribution to filter by, then the words. -->
        <ProductReviews v-if="product && !notFound" :handle="product.handle" />

        <!-- How it fits — try-ons from buyers on Bless Hive (hidden until there is one). -->
        <ProductTryOns v-if="product && !notFound" :product="product.id" />

        <!-- Related products: same catalogue with fallback to heading. -->
        <ProductStrip
            v-if="product && !notFound"
            title="You may also love"
            script="Curated"
            :endpoint="`/api/store/products/${encodeURIComponent(product.handle)}/related`"
            :limit="6"
        />

        <!-- Recently viewed strip — excludes the current product so the
             customer doesn't see what they're already looking at. -->
        <ProductStrip
            v-if="product"
            title="Recently viewed"
            script="Your edit"
            :ids="recentlyViewed.ids(product.id)"
            :limit="6"
        />
    </div>
</template>

<style scoped>
/* A quick cross-fade between photos; none at all for reduced motion. */
.gal-enter-active, .gal-leave-active { transition: opacity 0.18s ease; }
.gal-enter-from, .gal-leave-to { opacity: 0; }
@media (prefers-reduced-motion: reduce) { .gal-enter-active, .gal-leave-active { transition: none; } }
</style>
