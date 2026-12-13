<script>
import { api } from '../../lib/api.js';
import { analytics, setAnalytics } from '../analytics.js';

/**
 * The privacy policy, written against what this application actually collects
 * and where it really sends it — the account, orders, a guest's contact
 * details, WhatsApp, LUXE (Google's model), the Hive, the payment providers.
 *
 * NOT legal advice. It is a serious draft for a Zimbabwean shop under the Cyber
 * and Data Protection Act [Chapter 12:07]; a lawyer should read it before it is
 * relied on. If the app starts collecting something new (an analytics or
 * advertising tag, a new channel), this page must say so in the same change.
 */
export default {
    name: 'PrivacyPage',
    data() {
        return { info: {}, analytics };
    },
    methods: { setAnalytics },
    computed: {
        company() { return this.info.company_name || 'BLESSLUXE'; },
        updated() { return 'December 2026'; },   // a real date: change it when the policy changes
    },
    async mounted() {
        try { this.info = (await api.get('/api/store/shop-info')).info || {}; }
        catch { /* the page reads the same without the contact details */ }
    },
};
</script>

<template>
    <div class="max-w-3xl mx-auto px-[5%] py-14">
        <header class="text-center mb-12">
            <p class="font-script text-3xl text-gold mb-2">What we know about you, and why</p>
            <h1 class="font-display text-4xl tracking-widest uppercase">Privacy Policy</h1>
            <p class="text-xs tracking-widest uppercase text-black/45 mt-4">Last updated {{ updated }}</p>
        </header>

        <div class="space-y-9 text-sm leading-relaxed text-black/75">
            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">1. Who is responsible</h2>
                <p>This shop is run by {{ company }} ("we", "us"), trading in Zimbabwe. We decide what personal information is collected here and are responsible for it under Zimbabwe's Cyber and Data Protection Act. This policy covers blessluxe.com, our WhatsApp number, our Facebook Page's messages and the emails and messages we send.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">2. What we collect</h2>
                <ul class="list-disc pl-5 space-y-2">
                    <li><strong class="text-black">Your account.</strong> Name, email address, phone number, a password (stored only in scrambled form — we cannot read it) and the addresses you save. If you sign in with Google or Facebook we receive your name, email address and profile picture from them, nothing else — we never post anything for you and never see your friends or your password there.</li>
                    <li><strong class="text-black">Your orders.</strong> What you bought, what you paid, where it went, and any return you ask for. If you buy without an account we keep the name, email and phone number you give at checkout, because it is the only way to reach you about that order.</li>
                    <li><strong class="text-black">A size you hold in a series.</strong> The name, phone number and email you give when you hold a size — before anything is paid — so that we can tell you when the series is confirmed and ready to pay for. Our staff see them; other shoppers see two initials. They are removed from the size when you let it go, when your time to pay runs out, or when the series closes.</li>
                    <li><strong class="text-black">Payments.</strong> You pay on a licensed payment provider's system. We receive whether the payment succeeded, the amount, a reference and the method used. We never see or store your card number, PIN or wallet password.</li>
                    <li><strong class="text-black">Store credit, vouchers and Bees.</strong> The balance and every movement on it, so it can be shown to you and corrected if something goes wrong.</li>
                    <li><strong class="text-black">Messages.</strong> What you write to us and what we answer — on WhatsApp, on Facebook Messenger, in the affiliate inbox and in a series' group chat — including photos you send.</li>
                    <li><strong class="text-black">LUXE, our shopping assistant.</strong> What you type or say to LUXE and what it answers, and a short memory of your preferences if you are signed in, so it does not ask twice.</li>
                    <li><strong class="text-black">The Hive.</strong> Your page, the photos, videos, comments and questions you post, who you follow, and — only if you choose to enter them — your sizes and measurements. Measurements are private unless you change that yourself.</li>
                    <li><strong class="text-black">Ratings, hearts and reviews</strong> you leave on a piece.</li>
                    <li><strong class="text-black">If you are an affiliate: how to pay you and who you are.</strong> The bank account or EcoCash number you ask to be paid on, a contact address where our team can visit to confirm you, and a copy of your national ID. We ask for these so that we pay the right person and can show who we paid. They are stored encrypted, are opened only by BLESSLUXE staff — each opening of an ID copy is logged — and are never shown to shoppers, to other affiliates or to any of the companies listed below, which hold the stored files only in encrypted form.</li>
                    <li><strong class="text-black">Technical records.</strong> The cookie that keeps you signed in and remembers your bag, and ordinary server logs (time, address of the page, IP address) kept to keep the site working and safe.</li>
                </ul>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">3. What we use it for</h2>
                <p>To take and deliver your order and tell you how it is going; to run your account, your Bees and any credit you hold; to answer you; to run a series — including writing to you, at the name, phone and email you gave when you held a size, when it is confirmed and ready to pay for, and when it fills or closes; to show you the community you chose to join; to prevent fraud and abuse; and to keep the records the law asks a business to keep.</p>
                <p class="mt-3">We send marketing messages only where you agreed — the WhatsApp tick box at checkout is unticked until you tick it. Holding a size in a series has its own tick, "Tell me on WhatsApp too", also unticked until you tick it: with it we send you, on the number you gave for that size, the news about that series — that your size is held, each time another size is taken (never who took it), that it is time to pay, one reminder before your time runs out, if the series closes, and, when your piece is ready to collect, your collection code. Each of these also comes by email. You can untick it on the series page at any time. Sending STOP on WhatsApp ends those messages at once, and you can ask us at any time to stop any other marketing message. Messages about an order you placed are not marketing and are always sent. If you message our WhatsApp number and the conversation goes quiet, LUXE may write to you once more in that chat within a day, to pick up what you asked about; she does not write again by herself after that, and STOP ends it.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">4. Who else handles it</h2>
                <p>We do not sell your information, and we do not hand it to advertisers. It is handled for us, only as far as each job needs, by:</p>
                <ul class="list-disc pl-5 space-y-2 mt-3">
                    <li><strong class="text-black">Payment providers and their banks</strong> — the order reference, the amount and, for mobile money, the phone number you pay from.</li>
                    <li><strong class="text-black">Couriers</strong> — your name, phone number and delivery address.</li>
                    <li><strong class="text-black">Our suppliers</strong> — the piece and size ordered. Never your name or contact details.</li>
                    <li><strong class="text-black">An affiliate, when the piece you bought is their own stock and is handed to you in Zimbabwe</strong> — your first name and phone number, so they can arrange the hand-over, and only until you have collected it. Nothing else, and never for any other purchase.</li>
                    <li><strong class="text-black">Meta (WhatsApp, Messenger and Facebook sign-in)</strong> — if you choose "Continue with Facebook", Facebook confirms who you are and gives us the details above. messages between you and our WhatsApp number or our Facebook Page travel through Meta's business services. If you message our Page, Meta gives us your first and last name as they appear on Facebook; LUXE answers there too, so what you write is processed by Google's AI service like any other chat with LUXE.</li>
                    <li><strong class="text-black">Google</strong> — the page visits described under Cookies (Google Analytics); what you say to LUXE is processed by Google's AI service to produce the answer; on WhatsApp and Messenger, a general style question you ask her (what to wear to an occasion, how to care for a fabric) may be looked up with Google Search — the question only, never your name or number; a photo you add to the Fitting Room is sent to the same service to check it and, with the pieces you picked, to make a fitting; a setting you describe there in your own words, and a fitting picture you ask to have made into a video, may be sent to it too; and Google sign-in, if you use it.</li>
                    <li><strong class="text-black">fal.ai</strong> — for the Fitting Room only: your photo and the pieces you picked, when it makes the fitting picture; or the fitting picture itself, when you ask for a video of it. We choose which of the two services (Google or fal.ai) makes each one. Nothing else about you.</li>
                    <li><strong class="text-black">Our hosting and storage providers</strong> — the servers, database, file storage and email delivery this site runs on.</li>
                </ul>
                <p class="mt-3">Some of these companies process information outside Zimbabwe. We use established providers that commit to protecting it. We will also disclose information where a law or a court requires it.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">5. What other people can see</h2>
                <p>Most of what we hold is seen only by you and our staff. What is public is what you choose to publish: your Hive page and what you post there, and a review, which shows a short form of your name ("Rudo M."). When you take a size in a series, others see two initials — never your name. The same two initials appear beside that size on our Telegram channel, where each series is posted; nothing else about you is sent there. If you press "Tell me on Telegram" on a series and then Start on our Telegram bot, we keep your Telegram chat's id and the first name Telegram shows, only to send you that series' news there (your size is held, another size was taken, time to pay, a reminder, the series closed, and your collection code when your piece is ready); sending /stop to the bot, or the switch on the series page, ends it. An affiliate who links their Telegram from My pieces is kept the same way (chat id and first name), and the posts they forward to the bot — photos and words — are read by Google's AI to draft their listing; /unlink or the button in My pieces ends it. An affiliate who links their WhatsApp number there is kept likewise (the number), and the photos and words they forward to our WhatsApp are read the same way; UNLINK or the button ends it. Measurements stay private unless you open them up, and how many hearts a look received is shown only to its author.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">6. Our own social media</h2>
                <p>We publish to our own pages on Facebook, Instagram, TikTok and YouTube using those platforms' official tools. That connection lets us post our content to our accounts; it does not give us information about you or your account on those platforms. If you comment on or message one of our pages, the platform's own privacy policy applies to that.</p>
                <p class="mt-3">Some of our pictures and videos are made with AI and are labelled as such. They are never made from a customer's photo.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">7. Cookies</h2>
                <p>We use the cookies the shop cannot work without: one that keeps you signed in and holds your bag, and one that protects forms from being forged. We do not use advertising cookies. <template v-if="analytics.available">We use Google Analytics to see how the shop is used: it sets its own cookies and tells Google which pages of this shop your browser visits, roughly where you are, your device and browser, and whether you added to your bag or bought. We do not use it for advertising. <template v-if="!analytics.off">You can <button type="button" class="underline" @click="setAnalytics(false)">switch it off on this device</button> at any time.</template><template v-else>It is switched off on this device — <button type="button" class="underline" @click="setAnalytics(true)">switch it back on</button>.</template></template> A video or post from another platform shown in the Hive loads nothing from that platform until you tap it.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">8. How long we keep it</h2>
                <p>Account details for as long as you have the account. Order, payment and credit records for as long as tax and consumer law require a business to keep them, even after an account is closed. Messages and LUXE conversations for as long as they are useful for helping you, after which they are deleted or stripped of your identity. Server logs for a short period. An affiliate's payout details, contact address and ID copy for as long as they are an affiliate; when an affiliate is removed they are deleted, apart from the record of payouts already made.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">9. Your rights</h2>
                <p>You can ask us what we hold about you, ask for a copy, have something wrong corrected, withdraw a consent you gave, object to a use, and ask us to delete your account and what we are not required by law to keep. Much of this you can do yourself in your account. For the rest, write to us and we will answer within a reasonable time and at no charge.</p>
                <!-- Meta's "data deletion instructions URL" points here (#delete-your-data). -->
                <div id="delete-your-data" class="mt-4 border border-gold/20 bg-white p-4 scroll-mt-32">
                    <p class="font-semibold text-black mb-2">How to delete your data</p>
                    <ol class="list-decimal pl-5 space-y-2">
                        <li>
                            <strong class="text-black">Signed in with Facebook or Google?</strong> You can disconnect us there at any time — on Facebook:
                            Settings &amp; privacy → Settings → Apps and websites → remove "BLESSLUXE Login"; on Google: your Google Account → Security →
                            Third-party connections → BLESSLUXE. From then on they share nothing more with us.
                        </li>
                        <li>
                            <strong class="text-black">To delete your BLESSLUXE account and what we hold about you,</strong> write to us
                            <template v-if="info.email">at <a :href="`mailto:${info.email}?subject=Delete my account`" class="text-gold-dark underline">{{ info.email }}</a> or</template>
                            through the <router-link to="/contact" class="text-gold-dark underline">Contact page</router-link>, from the email address on
                            your account, with "Delete my account". We confirm it is you, delete the account and everything we are not required by law to
                            keep (order and payment records — see section 8), and tell you when it is done, within 30 days.
                        </li>
                    </ol>
                </div>
                <p class="mt-3">If you are unhappy with how we handled it, you may complain to Zimbabwe's data protection authority, the Postal and Telecommunications Regulatory Authority of Zimbabwe (POTRAZ).</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">10. Children</h2>
                <p>This shop is for adults. We sell children's clothing to the adults who buy it; we do not knowingly collect information from anyone under 18, and the Hive is open only to people who confirm they are 18 or over. If you believe a child has given us information, tell us and we will remove it.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">11. Keeping it safe</h2>
                <p>The site is served over an encrypted connection, passwords are stored scrambled, payment details stay with the payment providers, and staff access is limited to people who need it. No system is perfectly secure; if something goes wrong that puts your information at risk, we will tell you and the authority as the law requires.</p>
            </section>

            <section>
                <h2 class="font-display text-lg tracking-widest uppercase text-black mb-3">12. Changes, and how to reach us</h2>
                <p>If this policy changes, the date at the top changes with it, and a change that matters will be announced on the site.</p>
                <p class="mt-3">
                    Questions or requests about your information:
                    <template v-if="info.email"> email <a :href="`mailto:${info.email}`" class="text-gold-dark underline">{{ info.email }}</a>, or</template>
                    use the <router-link to="/contact" class="text-gold-dark underline">Contact page</router-link>.
                    See also our <router-link to="/terms" class="text-gold-dark underline">Terms &amp; Conditions</router-link>.
                </p>
            </section>
        </div>
    </div>
</template>
