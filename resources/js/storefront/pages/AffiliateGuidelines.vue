<script>
import { api } from '../../lib/api.js';

/**
 * The affiliate guide: how an affiliate may promote the shop. The terms page (§9)
 * says "separate terms apply to becoming one" — these are they. Applying is agreeing
 * to it (the version agreed is kept on the application).
 *
 * Every rule about the SHOP here is one the software or the terms already keep
 * (no "free shipping", series come back as credit or a voucher, no promo codes) —
 * when one of those changes, this page changes in the same commit. The owner chose
 * (Dec 2026): no profit share on an affiliate's own orders; paid adverts allowed
 * with limits; a warning first, then suspension. NOT legal advice.
 *
 * Bump GUIDE_VERSION in App\Models\Affiliate when the rules change in substance.
 */
export default {
    name: 'AffiliateGuidelinesPage',
    data() {
        return { policy: null, info: {} };
    },
    computed: {
        days() { return this.policy?.return_window_days ?? 30; },
    },
    async mounted() {
        try {
            const d = await api.get('/api/store/shop-info');
            this.policy = d.policy;
            this.info = d.info || {};
        } catch { /* the page reads the same without them */ }
    },
};
</script>

<template>
    <div class="max-w-3xl mx-auto px-[5%] py-14">
        <header class="text-center mb-10">
            <p class="font-script text-3xl text-gold mb-2">Selling with us, honestly</p>
            <h1 class="font-display text-3xl md:text-4xl tracking-widest uppercase">Affiliate guide</h1>
            <p class="text-xs tracking-widest uppercase text-black/45 mt-4">Version of 13 December 2026</p>
        </header>

        <!-- The whole guide in four lines, for someone deciding whether to apply. -->
        <div class="bg-white border border-gold/20 p-5 mb-10">
            <p class="text-[10px] tracking-widest uppercase text-black/55 mb-3">The short version</p>
            <ol class="list-decimal pl-5 space-y-1.5 text-sm text-black/80">
                <li><strong class="text-black">Say you earn from it.</strong> Every post that promotes your link says so, where people can see it.</li>
                <li><strong class="text-black">Say only what the shop says.</strong> The price, the shipping and the delivery time as the site shows them.</li>
                <li><strong class="text-black">No spam, no fake reviews.</strong> Share with people who want to hear it, and speak only from your own experience.</li>
                <li><strong class="text-black">Be yourself, not us.</strong> Your page is yours — never the "official" BLESSLUXE page.</li>
            </ol>
            <p class="text-xs text-black/55 mt-3">Follow these and you have nothing to worry about. Applying to be an affiliate means you agree to this guide.</p>
        </div>

        <div class="space-y-9 text-sm leading-relaxed text-black/75">
            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">1. Always say you earn from it</h2>
                <p>When you promote your shop link you earn if someone buys. People have a right to know that before they decide, and Facebook, Instagram, TikTok, YouTube and WhatsApp all require it — a post that hides it can be taken down and the account restricted.</p>
                <p class="mt-3"><strong class="text-black">Every post, status, story, reel, video, live or message that promotes your link carries a clear line</strong>, such as:</p>
                <ul class="list-disc pl-5 mt-2 space-y-1">
                    <li>"Affiliate link — I earn when you buy."</li>
                    <li>"I'm a BLESSLUXE affiliate."</li>
                    <li>"#ad" or "#affiliate"</li>
                </ul>
                <p class="mt-3"><strong class="text-black">Put it where it is seen:</strong> at the start of the caption, not after "…more" and not lost among other hashtags. In a video or a live, say it or show it on screen. Where the platform has its own label — Instagram's and Facebook's "Paid partnership", TikTok's "Promotional content" switch, YouTube's "Includes paid promotion" — switch it on as well.</p>
                <p class="mt-3"><strong class="text-black">Not enough:</strong> "#sp", "#collab", "#partner" on their own, a line only in your bio, or telling people privately afterwards.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">2. Say only what the shop says</h2>
                <p>You cannot make a promise for BLESSLUXE. What you tell a buyer must be what they will find on the site:</p>
                <ul class="list-disc pl-5 mt-2 space-y-2">
                    <li><strong class="text-black">The price</strong> is the one your shop shows. Don't quote an old price or one from a screenshot.</li>
                    <li><strong class="text-black">Shipping is never "free".</strong> Each piece says which applies: shipping added at checkout, paid on collection, or — for a piece already in Zimbabwe — nothing to pay.</li>
                    <li><strong class="text-black">Delivery times are the site's.</strong> An imported piece takes about 7 days; that is an estimate, not a date you can guarantee.</li>
                    <li><strong class="text-black">A series (group buy):</strong> holding a size costs nothing, and a buyer pays only once every size is taken and we have confirmed the run with the supplier. If a paid series does not go ahead, the money comes back as BLESSLUXE credit or a voucher — never say "money back", "refund to your card" or "refunded in full".</li>
                    <li><strong class="text-black">There are no promo codes or discounts.</strong> Don't offer one, and don't invent a sale.</li>
                    <li><strong class="text-black">No made-up urgency.</strong> "Only 2 left", "ends tonight" or "selling fast" only when the site itself shows it at that moment.</li>
                    <li><strong class="text-black">Returns</strong> are within {{ days }} days under our <router-link to="/help/returns" class="text-gold-dark underline">returns policy</router-link> — point people to it rather than describing it from memory.</li>
                </ul>
                <p class="mt-3">Not sure? Send the buyer the link to the piece, or ask us in your dashboard's Messages.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">3. Reviews and recommendations</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li>Speak only from <strong class="text-black">your own real experience</strong>. If you have not worn or held the piece, show it and describe it — don't say you love how it fits.</li>
                    <li>If we gave you a piece or you got it at a special price, say so.</li>
                    <li>Never write a review, rating or comment posing as a customer, and never ask friends or family to.</li>
                    <li>Never present an AI-made person as a real customer.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">4. Pictures and words</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li>Use the shop's own photos and videos of the piece, or ones you took yourself. Not another seller's, and not someone else's photo from the internet.</li>
                    <li>Don't edit a picture so the piece looks different from what the buyer will receive — colour, fabric, fit or detail.</li>
                    <li>A picture or video made or changed with AI is labelled as AI. <strong class="text-black">Never make AI pictures of children.</strong></li>
                    <li>Don't use a real person's face, name or words without their clear yes.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">5. No spam</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li>No bulk messages to people who did not ask to hear from you — on WhatsApp, SMS, email or DMs.</li>
                    <li>Don't add people to groups or broadcast lists without asking them first.</li>
                    <li>When someone says stop, stop — at once and for good.</li>
                    <li>Don't drop your link under other people's posts, in other sellers' groups, or on our own pages' comments.</li>
                    <li>Follow the rules of each platform you post on. They can ban a number or an account, and a ban there is not something we can undo.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">6. Be yourself, not BLESSLUXE</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li>Your page and your shop are yours. Name them as yours — not "BLESSLUXE", "BLESSLUXE Official" or anything a buyer could take for us.</li>
                    <li>Don't use our logo as your profile picture. You may say "BLESSLUXE affiliate" and show our pieces.</li>
                    <li>You are not our employee or agent. A question about an order, a payment, a return or a complaint goes to us<template v-if="info.email"> — <a :href="`mailto:${info.email}`" class="text-gold-dark underline">{{ info.email }}</a> or</template> through the <router-link to="/contact" class="text-gold-dark underline">Contact page</router-link>. Never take a customer's money yourself: every payment goes through the BLESSLUXE checkout.</li>
                </ul>
                <p class="mt-4"><strong class="text-black">Paid adverts are allowed, with limits.</strong> You may pay to promote your shop link on Facebook, Instagram, TikTok or Google, provided that:</p>
                <ul class="list-disc pl-5 mt-2 space-y-1">
                    <li>the advert runs from your own page or account, in your own name;</li>
                    <li>it carries the same "I earn from this" line as any other post;</li>
                    <li>on Google or any search advert, you do not target the word "BLESSLUXE" or misspellings of it;</li>
                    <li>it says nothing this guide forbids, and follows the platform's own advertising rules.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">7. A buyer's details are not yours to keep</h2>
                <p>For a piece you hand over yourself, you see the buyer's first name and phone number so the hand-over can happen. Use them for that and nothing else — never add a buyer to a list, a group or a broadcast, and never pass their details on.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">8. Your own orders</h2>
                <p>Your share is for selling to other people. <strong class="text-black">An order you place for yourself earns no profit share</strong>, whether through your own link or another account, and neither does one a relative or friend places for you to get round this. You are welcome to shop with us like anyone else.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">9. Getting paid</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li>You earn a share of the profit on each sale made through your link. Your share is agreed with you when you are approved and shown on your dashboard.</li>
                    <li>Nothing is paid until your payout details, contact address and ID are checked, under <strong class="text-black">Getting paid</strong> on your dashboard. Changing those details means they are checked again first.</li>
                    <li>A sale that is returned, refunded or cancelled earns nothing; if it was already paid out, it is taken back from later payouts.</li>
                    <li><strong class="text-black">A payout arrives less the cost of sending it</strong>: the bank's transfer fee or the EcoCash charge, and any transaction tax the law puts on that transfer.</li>
                    <li>Any tax on what you earn is yours to declare and pay.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">10. If the guide is not followed</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li><strong class="text-black">The first time:</strong> we write to you, say what was wrong, and ask you to fix or remove the post.</li>
                    <li><strong class="text-black">If it happens again, or it is serious</strong> — fake reviews, spam, deceiving a buyer, posing as BLESSLUXE, taking a customer's money yourself — your shop is suspended, and the share on sales won that way is not paid.</li>
                    <li>We always tell you why, and you can answer in your dashboard's Messages.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">11. Changes, and questions</h2>
                <p>If this guide changes, the date at the top changes, and we tell affiliates about any change that matters. It sits alongside our <router-link to="/terms" class="text-gold-dark underline">Terms &amp; Conditions</router-link> (section 9) and <router-link to="/privacy" class="text-gold-dark underline">Privacy Policy</router-link>.</p>
                <p class="mt-3">Not sure whether something is allowed? Ask first — in Messages on your dashboard, or through the <router-link to="/contact" class="text-gold-dark underline">Contact page</router-link>.</p>
            </section>
        </div>

        <div class="text-center mt-12">
            <router-link to="/affiliate/apply" class="inline-block bg-gold text-white px-10 py-4 text-xs font-semibold tracking-[0.3em] uppercase hover:bg-gold-dark transition-colors">
                Apply to be an affiliate
            </router-link>
        </div>
    </div>
</template>
