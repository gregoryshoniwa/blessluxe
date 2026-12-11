<script>
import { api } from '../../lib/api.js';
import { checkoutStore } from '../checkout-store.js';
import { Lock, ArrowRight, Mail, MapPin, Truck } from 'lucide-vue-next';
import CheckoutSection from '../components/CheckoutSection.vue';

/**
 * Step 1 of checkout. A returning customer's details are already known, so
 * Contact and Shipping open COLLAPSED — each a summary card in the same
 * treatment as Delivery method, with "Change" to open it. A section only
 * starts open when there is nothing to confirm (a guest, or details we don't
 * have yet). Saved addresses are radio cards; the last one is "Ship to a
 * different address", which reveals the fields. The contact block doubles as
 * the recipient, so it's where a different contact person is typed. Delivery
 * always has a choice made, so it is the one card that never starts open.
 */
export default {
    name: 'CheckoutInfo',
    components: { Lock, ArrowRight, Mail, MapPin, Truck, CheckoutSection },
    data() {
        const draft = checkoutStore.draft;
        return {
            email: draft.email,
            first_name: draft.first_name,
            last_name: draft.last_name,
            phone: draft.phone,
            whatsappUpdates: !!draft.whatsapp_updates,
            whatsappOffered: false,     // only when the shop's WhatsApp number is connected
            // The typed address. A saved address is never edited in place —
            // picking one just points `selectedAddressId` at it.
            addr: {
                address1: draft.shipping_address.address1,
                address2: draft.shipping_address.address2,
                city: draft.shipping_address.city,
                province: draft.shipping_address.province,
                postal_code: draft.shipping_address.postal_code,
                country: draft.shipping_address.country || 'Zimbabwe',
            },
            shipping_method: ['collect', 'harare', 'other'].includes(draft.shipping_method) ? draft.shipping_method : 'collect',
            delivery_town: draft.delivery_town || '',
            deliveryOptions: [],        // collect · a motorbike in Harare · another town (from the server)
            deliverTo: [{ code: 'ZW', name: 'Zimbabwe' }],   // where an order may go (the server's list)
            cart: null,
            savedAddresses: [],
            selectedAddressId: '',      // '' = the typed address below
            open: { contact: false, shipping: false, delivery: false },
            loading: true,
            saving: false,
            error: '',
        };
    },
    computed: {
        subtotal() {
            return ((this.cart?.subtotal || 0) / 100).toFixed(2);
        },
        itemCount() {
            return this.cart?.item_count || 0;
        },
        chosenAddress() {
            return this.savedAddresses.find((a) => a.id === this.selectedAddressId) || null;
        },
        /** What actually gets submitted — the order's key shape, not the address book's. */
        shippingAddress() {
            const a = this.chosenAddress;
            if (!a) return { ...this.addr };

            return {
                address1: a.line1 || '',
                address2: a.line2 || '',
                city: a.city || '',
                province: a.region || '',
                postal_code: a.postal_code || '',
                country: a.country || this.addr.country,
            };
        },
        // How it reaches them once it is ready: collect, a motorbike in Harare, or another town by arrangement.
        deliveryMethods() {
            return this.deliveryOptions.map((o) => ({ id: o.id, label: o.label, detail: o.detail, price: o.fee_label, fee: o.fee }));
        },
        /** What is said about SHIPPING (bringing an import in) — a separate thing from delivery. */
        shippingNote() {
            const sh = this.cart?.shipping;
            const amount = sh?.charge ? `$${(sh.charge / 100).toFixed(2)}` : '';
            if (this.contactOnly) return amount ? `Shipping for your series size (${amount}) is added on the next step.` : 'Shipping for your series size is paid on collection.';
            if (!sh?.needs_shipping) return '';
            return amount
                ? `Imported pieces arrive in about 7 days. Their shipping (${amount}) is added on the next step${sh.on_collection ? '; for some, shipping is paid on collection' : ''}.`
                : 'Imported pieces arrive in about 7 days. Their shipping is paid on collection.';
        },
        /** Does this order need a street address? A series size collected (or arranged by phone) doesn't. */
        needsAddress() { return !this.contactOnly || this.shipping_method === 'harare'; },
        chosenDelivery() {
            return this.deliveryMethods.find((m) => m.id === this.shipping_method) || this.deliveryMethods[0];
        },
        deliverySummary() {
            const m = this.chosenDelivery;

            return m ? [m.label, m.detail, m.price].filter(Boolean).join(' · ') : '';
        },
        /**
         * A bag of nothing but series sizes needs no address: the run is imported
         * as one consignment and each buyer is told when their piece has landed.
         * So it asks for a name and a number to reach them on, and that's all.
         */
        contactOnly() { return !!this.cart?.series_only; },
        contactComplete() {
            return !!(this.email && this.first_name && this.last_name && (!this.contactOnly || this.phone.trim()));
        },
        addressComplete() {
            const a = this.shippingAddress;
            return !!(a.address1 && a.city) && this.deliversTo(a.country);
        },
        deliveryPlaces() {
            const names = this.deliverTo.map((c) => c.name);
            return names.length > 1 ? `${names.slice(0, -1).join(', ')} and ${names.at(-1)}` : names[0];
        },
        contactSummary() {
            const name = [this.first_name, this.last_name].filter(Boolean).join(' ');
            return [name, this.email, this.phone].filter(Boolean).join(' · ');
        },
        addressSummary() {
            const a = this.shippingAddress;
            const line = [a.address1, a.address2, a.city, a.province, a.country].filter(Boolean).join(', ');

            return this.chosenAddress?.label ? `${this.chosenAddress.label} · ${line}` : line;
        },
    },
    async mounted() {
        const [meRes, cartRes, shop] = await Promise.all([
            api.get('/api/account/me').catch(() => ({ customer: null })),
            api.get('/api/store/cart').catch(() => ({ cart: null })),
            api.get('/api/store/shop-info').catch(() => null),
        ]);
        if (shop?.policy?.deliver_to?.length) this.deliverTo = shop.policy.deliver_to;
        this.deliveryOptions = shop?.policy?.delivery_options || [{ id: 'collect', label: 'Collect in Harare', detail: "We'll tell you the moment it is ready.", fee: 0, fee_label: 'Free' }];
        if (!this.deliveryOptions.some((o) => o.id === this.shipping_method)) this.shipping_method = this.deliveryOptions[0].id;
        // A typed country we don't deliver to (an old draft, or autofill) goes back to the first we do.
        if (!this.deliversTo(this.addr.country)) this.addr.country = this.deliverTo[0].name;
        const c = meRes.customer;
        if (c) {
            this.email = this.email || c.email || '';
            this.first_name = this.first_name || c.first_name || '';
            this.last_name = this.last_name || c.last_name || '';
            this.phone = this.phone || c.phone || '';
            try {
                const r = await api.get('/api/account/addresses');
                this.savedAddresses = r.addresses || [];
                // Coming back from payment, the draft already holds the address
                // they chose — match it to its card so the same one stays ticked.
                const same = this.addr.address1
                    ? this.savedAddresses.find((a) => (a.line1 || '') === this.addr.address1 && (a.city || '') === this.addr.city)
                    : null;
                // Never start on an address we can't deliver to.
                const here = this.savedAddresses.filter((a) => this.deliversTo(a.country));
                const pick = (same && this.deliversTo(same.country) ? same : null) || (this.addr.address1 ? null : here.find((a) => a.is_default_shipping) || here[0]);
                if (pick) this.useAddress(pick);
            } catch { /* no address book */ }
        }
        // Offered only once the shop's WhatsApp number is connected; never blocks checkout.
        api.get('/api/store/whatsapp').then((r) => { this.whatsappOffered = !!r.updates; }).catch(() => {});
        this.cart = cartRes.cart;
        if (!this.cart?.items?.length) {
            this.$router.replace('/cart');
        }
        // Nothing to confirm? Then there's nothing to collapse.
        this.open.contact = !this.contactComplete;
        this.open.shipping = this.needsAddress && !this.addressComplete;
        this.open.delivery = true;
        this.loading = false;
    },
    methods: {
        money(cents) { return `$${(cents / 100).toFixed(2)}`; },
        /** Is this country (a code or a name) one we deliver to? No country at all counts as home. */
        deliversTo(country) {
            const c = String(country || '').trim().toLowerCase();
            return !c || this.deliverTo.some((d) => d.code.toLowerCase() === c || d.name.toLowerCase() === c);
        },
        addressLine(a) {
            return [a.line1, a.line2, a.city, a.region, a.country].filter(Boolean).join(', ');
        },
        recipient(a) {
            return [[a.first_name, a.last_name].filter(Boolean).join(' '), a.phone].filter(Boolean).join(' · ');
        },
        /**
         * Point at a saved address. Its recipient fills the contact block only
         * where we have nothing — never overwriting what the customer typed.
         */
        useAddress(a) {
            this.selectedAddressId = a.id;
            this.first_name = this.first_name || a.first_name || '';
            this.last_name  = this.last_name  || a.last_name  || '';
            this.phone      = this.phone      || a.phone      || '';
        },
        onAddressPick(id) {
            const a = this.savedAddresses.find((x) => x.id === id);
            if (a) this.useAddress(a);
            else this.selectedAddressId = '';
        },
        async next() {
            this.error = '';
            if (!this.contactComplete) {
                this.open.contact = true;
                this.error = this.contactOnly ? 'Please add your email, name and a phone number we can reach you on.' : 'Please add your email and name.';
                return;
            }
            if (this.shipping_method === 'other' && !this.delivery_town.trim()) {
                this.open.delivery = true;
                this.error = 'Tell us which town, so we can call you about delivery there.';
                return;
            }
            if (this.needsAddress && !this.addressComplete) {
                this.open.shipping = true;
                this.error = this.deliversTo(this.shippingAddress.country)
                    ? 'Please add a street address and city.'
                    : `We deliver within ${this.deliveryPlaces} only for now. Please choose or add an address there.`;
                return;
            }
            this.saving = true;
            const a = this.shippingAddress;
            checkoutStore.mutate({
                email: this.email.trim(),
                first_name: this.first_name.trim(),
                last_name: this.last_name.trim(),
                phone: this.phone.trim(),
                whatsapp_updates: this.whatsappOffered && this.whatsappUpdates && !!this.phone.trim(),
                // No address travels with a series size that is collected or arranged by phone.
                contact_only: !this.needsAddress,
                // A contact-only order still keeps whatever address was typed
                // before (for the next ordinary order); payment just doesn't send it.
                shipping_address: {
                    address1: (a.address1 || '').trim(),
                    address2: (a.address2 || '').trim(),
                    city: (a.city || '').trim(),
                    province: (a.province || '').trim(),
                    postal_code: (a.postal_code || '').trim(),
                    country: (a.country || '').trim(),
                },
                shipping_method: this.shipping_method,
                delivery_town: this.shipping_method === 'other' ? this.delivery_town.trim() : '',
            });
            // Skip the standalone /checkout/shipping step entirely — it's now
            // part of this page. Go straight to payment for a 2-step flow.
            this.$router.push('/checkout/payment');
        },
    },
};
</script>

<template>
    <div class="min-h-screen bg-white">
        <!-- Slim secure header -->
        <header class="border-b border-gold/15">
            <div class="max-w-[1600px] mx-auto px-[5%] py-4 flex items-center justify-between">
                <router-link to="/" class="font-display text-lg tracking-widest">BLESSLUXE</router-link>
                <div class="flex items-center gap-2 text-xs text-black/55">
                    <Lock class="w-4 h-4" /> Secure Checkout
                </div>
            </div>
        </header>

        <div class="max-w-[1600px] mx-auto px-[5%] py-10">
            <!-- Progress -->
            <ol class="flex items-center justify-center gap-3 text-[10px] tracking-[0.3em] uppercase mb-10 text-black/40">
                <li class="text-gold flex items-center gap-2">
                    <span class="w-7 h-7 rounded-full bg-gold text-white flex items-center justify-center">1</span>
                    Information
                </li>
                <li class="w-12 h-px bg-gold/30"></li>
                <li class="flex items-center gap-2">
                    <span class="w-7 h-7 rounded-full bg-black/10 flex items-center justify-center">2</span>
                    Payment
                </li>
                <li class="w-12 h-px bg-black/10"></li>
                <li class="flex items-center gap-2">
                    <span class="w-7 h-7 rounded-full bg-black/10 flex items-center justify-center">3</span>
                    Confirm
                </li>
            </ol>

            <div class="lg:grid lg:grid-cols-12 lg:gap-12">
                <!-- Form column -->
                <form @submit.prevent="next" class="lg:col-span-7 space-y-4">
                    <!-- ─── Contact ─────────────────────────────────────── -->
                    <CheckoutSection
                        title="Contact"
                        :summary="contactSummary || 'Add your email and name'"
                        :hint="contactComplete && !phone ? 'No phone number — add one for delivery updates' : ''"
                        :complete="contactComplete"
                        v-model:open="open.contact"
                    >
                        <template #icon><Mail class="w-4 h-4 text-gold flex-shrink-0" /></template>
                        <div class="space-y-3">
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <input v-model="email" type="email" placeholder="Email address" required autocomplete="email"
                                    class="sm:col-span-2 border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="first_name" type="text" placeholder="First name" required autocomplete="given-name"
                                    class="border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="last_name" type="text" placeholder="Last name" required autocomplete="family-name"
                                    class="border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="phone" type="tel" :placeholder="contactOnly ? 'Phone or WhatsApp number' : 'Phone (delivery updates)'" :required="contactOnly" autocomplete="tel"
                                    class="sm:col-span-2 border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <label v-if="whatsappOffered" class="sm:col-span-2 flex items-start gap-3 min-h-11 py-1 text-sm text-black/75 cursor-pointer">
                                    <input v-model="whatsappUpdates" type="checkbox" class="mt-1 w-4 h-4 accent-[var(--color-gold)] shrink-0" />
                                    <span>Send my order updates on WhatsApp to this number<span class="block text-xs text-black/50">Payment received{{ contactOnly ? ', and the moment the series is full' : '' }}. Reply STOP there at any time.</span></span>
                                </label>
                            </div>
                            <p v-if="contactOnly" class="text-xs text-black/50">Your size is imported with the rest of the series — we'll message you on this number when it lands. Choose below whether you'll collect it or have it delivered.</p>
                            <p v-else class="text-xs text-black/50">Sending this to someone else? Put the person receiving it here — we'll use their name and number for the delivery.</p>
                        </div>
                    </CheckoutSection>

                    <!-- ─── How it reaches them: collect, a motorbike in Harare, or another town by arrangement ─── -->
                    <CheckoutSection
                        title="Collection or delivery"
                        :summary="deliverySummary"
                        :complete="!!chosenDelivery && (shipping_method !== 'other' || !!delivery_town.trim())"
                        v-model:open="open.delivery"
                    >
                        <template #icon><Truck class="w-4 h-4 text-gold flex-shrink-0" /></template>
                        <div class="space-y-2">
                            <label
                                v-for="m in deliveryMethods"
                                :key="m.id"
                                :class="['flex items-center gap-3 border px-4 py-3 cursor-pointer transition-colors', shipping_method === m.id ? 'border-gold bg-cream-dark/40' : 'border-black/15 hover:border-black/25']"
                            >
                                <input type="radio" v-model="shipping_method" :value="m.id" class="accent-gold" />
                                <div class="flex-1 min-w-0">
                                    <p class="font-medium">{{ m.label }}</p>
                                    <p class="text-xs text-black/60">{{ m.detail }}</p>
                                </div>
                                <span class="text-gold font-semibold flex-shrink-0 text-right">{{ m.price }}</span>
                            </label>
                            <label v-if="shipping_method === 'other'" class="block pt-1 text-xs text-black/60">Which town?
                                <input v-model="delivery_town" type="text" maxlength="80" placeholder="Bulawayo, Mutare, Gweru…" autocomplete="address-level2"
                                    class="mt-1 w-full border border-black/15 px-4 py-3 text-base text-black focus:outline-none focus:border-gold" />
                            </label>
                            <p v-if="shippingNote" class="text-xs text-black/55 pt-1">{{ shippingNote }}</p>
                        </div>
                    </CheckoutSection>

                    <!-- ─── The address: for delivery, or to know who is collecting ─── -->
                    <CheckoutSection
                        v-if="needsAddress"
                        :title="shipping_method === 'harare' ? 'Delivery address in Harare' : 'Your address'"
                        :summary="addressSummary || 'Add a delivery address'"
                        :complete="addressComplete"
                        v-model:open="open.shipping"
                    >
                        <template #icon><MapPin class="w-4 h-4 text-gold flex-shrink-0" /></template>
                        <div class="space-y-2">
                            <template v-if="savedAddresses.length">
                                <label
                                    v-for="a in savedAddresses"
                                    :key="a.id"
                                    :class="['flex items-start gap-3 border px-4 py-3 transition-colors', !deliversTo(a.country) ? 'border-black/10 opacity-60' : selectedAddressId === a.id ? 'border-gold bg-cream-dark/40 cursor-pointer' : 'border-black/15 hover:border-black/25 cursor-pointer']"
                                >
                                    <input type="radio" :checked="selectedAddressId === a.id" :disabled="!deliversTo(a.country)" @change="onAddressPick(a.id)" class="mt-1 accent-gold" />
                                    <div class="flex-1 min-w-0">
                                        <p class="font-medium text-sm">
                                            {{ a.label || 'Saved address' }}
                                            <span v-if="a.is_default_shipping" class="text-[10px] tracking-widest uppercase text-gold-dark ml-1">Default</span>
                                        </p>
                                        <p class="text-xs text-black/60 mt-0.5">{{ addressLine(a) }}</p>
                                        <p v-if="recipient(a)" class="text-xs text-black/45 mt-0.5">{{ recipient(a) }}</p>
                                        <p v-if="!deliversTo(a.country)" class="text-xs text-red-700 mt-0.5">We don't deliver there yet.</p>
                                    </div>
                                </label>
                                <label :class="['flex items-start gap-3 border px-4 py-3 cursor-pointer transition-colors', !selectedAddressId ? 'border-gold bg-cream-dark/40' : 'border-black/15 hover:border-black/25']">
                                    <input type="radio" :checked="!selectedAddressId" @change="onAddressPick('')" class="mt-1 accent-gold" />
                                    <div class="flex-1 min-w-0">
                                        <p class="font-medium text-sm">Ship to a different address</p>
                                        <p class="text-xs text-black/60 mt-0.5">A one-off address for this order</p>
                                    </div>
                                </label>
                            </template>

                            <div v-if="!selectedAddressId" class="grid grid-cols-1 sm:grid-cols-2 gap-3 pt-1">
                                <input v-model="addr.address1" type="text" placeholder="Street address" required autocomplete="address-line1"
                                    class="sm:col-span-2 border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="addr.address2" type="text" placeholder="Apartment, suite (optional)" autocomplete="address-line2"
                                    class="sm:col-span-2 border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="addr.city" type="text" placeholder="City" required autocomplete="address-level2"
                                    class="border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="addr.province" type="text" placeholder="Province" autocomplete="address-level1"
                                    class="border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <input v-model="addr.postal_code" type="text" placeholder="Postal code" autocomplete="postal-code"
                                    class="border border-black/15 px-4 py-3 focus:outline-none focus:border-gold" />
                                <!-- Only where we deliver: a list, never a box to type any country into. -->
                                <select v-model="addr.country" required autocomplete="country-name" aria-label="Country" :disabled="deliverTo.length === 1"
                                    class="border border-black/15 px-4 py-3 bg-white focus:outline-none focus:border-gold disabled:bg-cream-dark/40 disabled:text-black/70">
                                    <option v-for="c in deliverTo" :key="c.code" :value="c.name">{{ c.name }}</option>
                                </select>
                            </div>
                            <p class="text-xs text-black/55 pt-1">We deliver within {{ deliveryPlaces }} only for now. Buying from abroad? Give the address of the person receiving it in {{ deliveryPlaces }}.</p>
                        </div>
                    </CheckoutSection>

                    <p v-if="error" class="text-sm text-red-600">{{ error }}</p>

                    <button
                        type="submit"
                        :disabled="saving"
                        class="flex items-center justify-center gap-2 w-full bg-gold text-white py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors disabled:opacity-50"
                    >
                        {{ saving ? 'One moment…' : 'Continue to Payment' }}
                        <ArrowRight class="w-4 h-4" />
                    </button>
                </form>

                <!-- Sticky summary -->
                <aside class="lg:col-span-5 mt-10 lg:mt-0">
                    <div class="bg-cream-dark/50 p-6 sticky top-24">
                        <h3 class="font-display text-lg tracking-widest uppercase mb-4">Order Summary</h3>
                        <div v-if="loading" class="text-xs text-black/55">Loading cart…</div>
                        <div v-else>
                            <ul class="space-y-3 max-h-72 overflow-y-auto mb-4">
                                <li v-for="line in cart?.items || []" :key="line.id" class="flex gap-3">
                                    <div class="relative w-14 h-16 bg-cream-dark flex-shrink-0 overflow-hidden">
                                        <img v-if="line.thumbnail" :src="line.thumbnail" :alt="line.title" class="absolute inset-0 w-full h-full object-cover" />
                                        <span class="absolute -top-1 -right-1 bg-gold text-white text-[10px] w-5 h-5 rounded-full flex items-center justify-center">
                                            {{ line.quantity }}
                                        </span>
                                    </div>
                                    <div class="flex-1 min-w-0">
                                        <p class="text-sm font-medium line-clamp-1">{{ line.title }}</p>
                                        <p class="text-xs text-black/60">{{ line.variant_title || '' }}</p>
                                    </div>
                                    <p class="text-sm">{{ money(line.line_total) }}</p>
                                </li>
                            </ul>
                            <div class="border-t border-gold/20 pt-3 space-y-2 text-sm">
                                <div class="flex justify-between">
                                    <span class="text-black/60">Subtotal · {{ itemCount }} item{{ itemCount === 1 ? '' : 's' }}</span>
                                    <span>${{ subtotal }}</span>
                                </div>
                                <div class="flex justify-between">
                                    <span class="text-black/60">Shipping</span>
                                    <!-- The same three answers as the bag and the payment step. Never "free". -->
                                    <span v-if="cart?.shipping?.charge">${{ (cart.shipping.charge / 100).toFixed(2) }}</span>
                                    <span v-else-if="cart?.shipping?.on_collection" class="text-black/70">Paid on collection</span>
                                    <span v-else class="text-black/70">Nothing to pay</span>
                                </div>
                                <div class="flex justify-between pt-2 border-t border-gold/20 text-base font-semibold">
                                    <span>Total</span>
                                    <span>${{ (((cart?.subtotal || 0) + (cart?.shipping?.charge || 0)) / 100).toFixed(2) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </aside>
            </div>
        </div>
    </div>
</template>
