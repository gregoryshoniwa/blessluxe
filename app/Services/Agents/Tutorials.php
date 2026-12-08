<?php

namespace App\Services\Agents;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The tutorial adverts: one idea each, written to the rules the hook research
 * gave (Dec 2026) and to what the shop REALLY does.
 *
 * HOW EACH SCRIPT IS BUILT
 *  - A hook in the first 2 seconds: a question, a call-out ("Wedding this
 *    month?") or a contrarian line aimed at a buying HABIT ("group chats",
 *    "the mall") — never at a named competitor, never an unprovable absolute
 *    ("best", "cheapest in Zimbabwe").
 *  - The thing itself on screen within 3 seconds, one idea, three short steps,
 *    then ONE call to action said aloud ("blessluxe dot com", "message us on
 *    WhatsApp"). At most ~2.2 spoken words a second (Speech), or the line is cut off.
 *  - Only what the shop does: no prices that could go stale, no "free
 *    delivery" (delivery is free only for collection), series money comes back
 *    as "BLESSLUXE credit or a voucher" — never "refunded to your card".
 *  - The video model draws no text; captions are added when posting, and the
 *    platform's AI label is switched on (Meta, TikTok and YouTube all require it).
 *
 * The scripts below are the built-in versions. They are copied into the
 * `tutorials` table the first time it is read; staff edits live there and a
 * changed built-in never overwrites an edited one. "Back to the original"
 * restores the built-in text.
 */
class Tutorials
{
    /**
     * A 22-second tutorial: four scenes at 0-4 · 4-9 · 9-15 · 15-22. A scene ends exactly at 15 s,
     * where the video is joined (Google makes up to 15 s, then adds the rest), and every line fits
     * its scene at Speech::WORDS_PER_SECOND — about 45 spoken words in all.
     */
    public const DEFINITIONS = [
        'group-chats' => [
            'title' => 'Why not just buy from the group chat?',
            'goal' => 'Win the WhatsApp-group buyer: why buying a series here is safer than paying a person.',
            'hook' => 'Group chats: the worst way to buy clothes.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Group chats: the worst way to buy clothes.', 'visual' => 'A woman scrolls a chaotic group chat full of photos and “who has paid?” messages, frowns, and puts the phone down. Quick, punchy cut.'],
                ['from' => 4, 'to' => 9, 'voice' => 'You pay a stranger, see nothing, and hope it fills.', 'visual' => 'She shrugs at the camera; a phone shows money being sent to an unknown number, then a long wait with nothing happening.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Here you pay the shop and see every size taken.', 'visual' => 'The same woman, relieved, on a phone showing a clean series page: a ring filling up and sizes marked as taken. She nods, smiling.'],
                ['from' => 15, 'to' => 22, 'voice' => 'No fill? Credit or a voucher comes back. blessluxe dot com.', 'visual' => 'She holds up an elegant outfit to the camera and smiles; warm, confident final pose.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "Group chats are the worst way to buy clothes. 😅\n\nAt BLESSLUXE you pay the shop — not a person — you see every size that’s taken, and if a series doesn’t fill, what you paid comes back as BLESSLUXE credit or a voucher.\n\nSee what’s filling now: blessluxe.com/shop/series\n\n#BLESSLUXE #HarareFashion #ZimbabweStyle #GroupBuy #ShopZimbabwe",
        ],
        'what-is-a-series' => [
            'title' => 'What is a series?',
            'goal' => 'Explain the group buy in one go: one size each, ordered when every size is paid, the lower price.',
            'hook' => 'Want imported pieces for less? Try a series.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Want imported pieces for less? Try a series.', 'visual' => 'A stylish woman holds up a beautiful occasion dress on a hanger and raises an eyebrow at the camera.'],
                ['from' => 4, 'to' => 9, 'voice' => 'A series is a group buy: one size each.', 'visual' => 'Six friends in different sizes each point to one size on a board of sizes; each size lights up gold as it is claimed.'],
                ['from' => 9, 'to' => 15, 'voice' => 'When every size is paid, the run is ordered together.', 'visual' => 'The last size lights up; a delivery box is packed and sealed; the friends cheer.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Everyone gets the lower price. Find one at blessluxe dot com.', 'visual' => 'The woman wearing the dress, smiling, turning once for the camera.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "What’s a series? 🤔\n\nIt’s a group buy: each person claims one size and pays for it. When every size is paid, the whole run is ordered together — so everyone pays the lower series price.\n\nSee what’s filling: blessluxe.com/shop/series\n\n#BLESSLUXE #GroupBuy #HarareFashion #ZimbabweStyle",
        ],
        'join-a-series' => [
            'title' => 'How to join a series — step by step',
            'goal' => 'Take a first-time buyer from the series page to paid, in three steps.',
            'hook' => 'Claim your size in under a minute.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Claim your size in under a minute.', 'visual' => 'A hand holds a phone showing the BLESSLUXE series page; a thumb is ready to tap.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Open a series, pick your size and colour, tap.', 'visual' => 'The thumb taps one size, a colour swatch, then a gold button; the size turns to “held”.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Add your name and number, no account needed, and pay.', 'visual' => 'A short form is filled in and a secure payment screen appears; a green tick.'],
                ['from' => 15, 'to' => 22, 'voice' => 'The last size paid? We tell everyone. blessluxe dot com.', 'visual' => 'The phone buzzes with a happy notification; the buyer smiles and does a small celebration.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "How to join a series:\n1️⃣ Open the series and choose your size and colour\n2️⃣ Tap to take it — it’s held while you pay\n3️⃣ Add your name, email and number (no account needed) and pay securely\n\nWhen the last size is paid, everyone is told. blessluxe.com/shop/series\n\n#BLESSLUXE #HowTo #GroupBuy #ZimbabweStyle",
        ],
        'series-doesnt-fill' => [
            'title' => 'What if a series doesn’t fill?',
            'goal' => 'Remove the biggest fear about paying early: say exactly what happens to the money.',
            'hook' => 'What if a series doesn’t fill?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'What if a series doesn’t fill?', 'visual' => 'A man looks at his phone with a worried face; a calendar page flips to a deadline.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Every series has a real deadline. Unfilled, it closes.', 'visual' => 'A countdown reaches zero calmly; the series ring stops short of full; a gentle chime.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Your money comes back as credit or an emailed voucher.', 'visual' => 'His worried face turns to relief as a gold voucher card slides onto his phone screen.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Spend it on anything in the shop, at blessluxe dot com.', 'visual' => 'He browses suits on his phone and smiles, choosing one.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "What if a series doesn’t fill? 🤝\n\nEvery series has a real deadline. If it isn’t full by then, what you paid comes back at once — as BLESSLUXE credit if you have an account, or a voucher code by email if you don’t. Spend it on anything in the shop.\n\nblessluxe.com\n\n#BLESSLUXE #GroupBuy #ShopWithConfidence #ZimbabweStyle",
        ],
        'buy-a-piece' => [
            'title' => 'Buying a single piece',
            'goal' => 'Show the plain path for someone who just wants one piece now.',
            'hook' => 'Don’t want to wait? Buy just one.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Don’t want to wait? Buy just one.', 'visual' => 'A woman holds up a dress on a hanger in a bright room and smiles at the camera.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Open the piece, choose your size, add to bag.', 'visual' => 'A phone shows a product page; a thumb taps a size and an “add to bag” button; the bag icon pops.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Pick collection or delivery, pay securely, get your receipt.', 'visual' => 'A clean checkout screen; a choice between collecting and delivery; a green tick and a receipt email arriving.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Every single piece is waiting at blessluxe dot com.', 'visual' => 'The woman wearing the dress, turning once, delighted.'],
            ],
            'cta' => 'blessluxe.com/shop',
            'caption' => "Just want one piece? Easy.\n1️⃣ Choose your size and add it to your bag\n2️⃣ Pick collection or delivery\n3️⃣ Pay securely — your receipt arrives straight away\n\nblessluxe.com/shop\n\n#BLESSLUXE #ShopOnline #HarareFashion #ZimbabweStyle",
        ],
        'delivery' => [
            'title' => 'Collection and delivery',
            'goal' => 'Explain the three ways to get an order, so nobody is surprised at checkout.',
            'hook' => 'Collect it, or get it delivered. Your choice.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Collect it, or get it delivered. Your choice.', 'visual' => 'A smiling courier on a motorbike pulls up outside a Harare home with a neat gold-and-black parcel.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Collecting in Harare is free. We’ll tell you when.', 'visual' => 'A customer collects a parcel from a friendly counter and waves.'],
                ['from' => 9, 'to' => 15, 'voice' => 'A Harare motorbike brings it to your door for a small fee.', 'visual' => 'The motorbike rides through a leafy Harare street; then a phone call to a customer in another town, both smiling.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Another town? We’ll call to arrange it. blessluxe dot com.', 'visual' => 'The customer opens the parcel at home and lifts out a beautiful garment.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "How your order reaches you 🛵\n• Collect in Harare — free, we tell you when it’s ready\n• Motorbike to your door in Harare — a small fee, paid at checkout\n• Another town — tell us where and we’ll call you to arrange it\n\nWe deliver within Zimbabwe. blessluxe.com\n\n#BLESSLUXE #HarareFashion #Delivery #ZimbabweStyle",
        ],
        'imported-pieces' => [
            'title' => 'How imported pieces reach you',
            'goal' => 'Set honest expectations for imports: about a week, and where shipping is paid.',
            'hook' => 'How long do imported pieces take?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'How long do imported pieces take?', 'visual' => 'A woman looks at a beautiful suit on her phone and tilts her head, curious.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Shipments leave twice a week. About seven days to Zimbabwe.', 'visual' => 'A cargo plane takes off at sunrise; a calendar pages forward gently through a week.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Each piece shows its shipping before you pay. No surprises.', 'visual' => 'A phone shows a product page and then a checkout with a separate shipping line; a nod of understanding.'],
                ['from' => 15, 'to' => 22, 'voice' => 'See what’s new this week at blessluxe dot com.', 'visual' => 'The parcel arrives and the woman holds the suit up against herself in a mirror, smiling.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "How long do imported pieces take? ✈️\n\nShipments leave twice a week and a piece takes about 7 days. Each piece shows its shipping before you pay — added at checkout, or paid when you collect. No surprises.\n\nblessluxe.com\n\n#BLESSLUXE #ZimbabweStyle #HarareFashion",
        ],
        'paying-safely' => [
            'title' => 'Paying safely',
            'goal' => 'Reassure first-time online buyers about paying.',
            'hook' => 'Scared to pay online for clothes? Watch.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Scared to pay online for clothes? Watch.', 'visual' => 'A man hesitates, thumb hovering over a pay button, then looks at the camera.'],
                ['from' => 4, 'to' => 9, 'voice' => 'You pay BLESSLUXE on a secure page, never a person.', 'visual' => 'A secure payment screen with a padlock; a mobile phone shows a prompt to approve; the man approves it.'],
                ['from' => 9, 'to' => 15, 'voice' => 'We never see your PIN. Your receipt arrives straight away.', 'visual' => 'A green tick and a receipt email; he relaxes and smiles.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Shop with confidence at blessluxe dot com.', 'visual' => 'He puts on the jacket he just bought and adjusts the cuffs confidently.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "Paying online, safely 🔒\n\nYou pay BLESSLUXE through a secure payment page — never a person — and we never see your PIN or card details. Your receipt arrives the moment it’s paid.\n\nblessluxe.com\n\n#BLESSLUXE #ShopWithConfidence #ZimbabweStyle",
        ],
        'luxe-whatsapp' => [
            'title' => 'Shop on WhatsApp with LUXE',
            'goal' => 'Get people to message the shop’s WhatsApp number and use LUXE.',
            'hook' => 'Shop BLESSLUXE without leaving WhatsApp.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Shop BLESSLUXE without leaving WhatsApp.', 'visual' => 'A woman on a sofa smiles at her phone, which shows a WhatsApp chat.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Message us, and LUXE, our AI assistant, answers.', 'visual' => 'Chat bubbles appear quickly; a reply with three outfit photos and links slides in.'],
                ['from' => 9, 'to' => 15, 'voice' => 'New pieces, your size, your order, or a real person.', 'visual' => 'The woman types “where is my order?” and gets a cheerful answer; then a friendly team member waves from a shop counter.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Say hi on WhatsApp. The number’s at blessluxe dot com.', 'visual' => 'She taps a dress link from the chat and holds the dress up, delighted.'],
            ],
            'cta' => 'WhatsApp the shop (number at blessluxe.com/contact)',
            'caption' => "Shop without leaving WhatsApp 💬\n\nMessage us and LUXE, our AI shopping assistant, answers any time — what’s new, what’s in your size, how a series works, where your order is. A real person steps in whenever you ask.\n\nThe number is at blessluxe.com/contact\n\n#BLESSLUXE #WhatsAppShopping #ZimbabweStyle",
        ],
        'luxe-website' => [
            'title' => 'Meet LUXE on the website',
            'goal' => 'Show the website assistant: chat or talk, and she can add to the bag.',
            'hook' => 'Too busy to scroll? Just ask.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Too busy to scroll? Just ask.', 'visual' => 'A busy woman on her lunch break taps a small gold sparkle button on a shopping website on her phone.'],
                ['from' => 4, 'to' => 9, 'voice' => 'LUXE, our AI stylist, finds your size and budget.', 'visual' => 'She speaks into the phone; a few elegant outfits appear in a neat row.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Type or talk. She can add pieces to your bag.', 'visual' => 'A dress slides into a shopping bag icon with a little pop; a calendar reminder bell rings softly.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Tap the sparkle at blessluxe dot com.', 'visual' => 'She smiles and closes the phone, satisfied.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "Too busy to scroll? Ask LUXE ✨\n\nOur AI stylist finds pieces in your size and budget — type or simply talk to her. She can add one to your bag or tell you when something new arrives.\n\nTap the sparkle at blessluxe.com\n\n#BLESSLUXE #AIStylist #ZimbabweStyle",
        ],
        'track-order' => [
            'title' => 'Following your order',
            'goal' => 'Cut “where is my order?” messages by showing where to look.',
            'hook' => 'Where’s my order? Here’s the quickest way.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Where’s my order? Here’s the quickest way.', 'visual' => 'A man looks out of a window, waiting, then checks his phone.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Your receipt has a tracking code. Enter it online.', 'visual' => 'He taps a code into a simple page; a map-like progress line moves forward a step.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Or just ask LUXE on WhatsApp, from the number you ordered with.', 'visual' => 'A tidy list of orders on a phone; then a WhatsApp chat answering “out for delivery”.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Track yours at blessluxe dot com, slash track.', 'visual' => 'A motorbike courier arrives and hands over the parcel; the man smiles.'],
            ],
            'cta' => 'blessluxe.com/track',
            'caption' => "Where’s my order? 📦\n\nYour receipt has a tracking code — enter it at blessluxe.com/track. With an account, every order is in one place. Or ask LUXE on WhatsApp from the number you ordered with.\n\n#BLESSLUXE #OrderTracking #ZimbabweStyle",
        ],
        'returns' => [
            'title' => 'Returns made easy',
            'goal' => 'Explain the 30-day return so people buy with confidence.',
            'hook' => 'What if it doesn’t fit?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'What if it doesn’t fit?', 'visual' => 'A woman tries on a blazer in front of a mirror and makes a “hmm” face.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Return it within thirty days, unworn, tags still on.', 'visual' => 'A calendar shows 30 days; the blazer is folded neatly with its tag visible.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Start the return from your account in two taps.', 'visual' => 'A phone shows an account page; two taps; a friendly confirmation and a notification later.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Shop with confidence at blessluxe dot com.', 'visual' => 'She tries a different size and it fits perfectly; she smiles at the mirror.'],
            ],
            'cta' => 'blessluxe.com/help/returns',
            'caption' => "What if it doesn’t fit? 👗\n\nYou have 30 days from payment to return it — unworn, tags on. Start it yourself from your account and we’ll let you know the outcome.\n\nblessluxe.com/help/returns\n\n#BLESSLUXE #EasyReturns #ZimbabweStyle",
        ],
        'bees' => [
            'title' => 'Earn Bees on every order',
            'goal' => 'Explain the loyalty points simply, so accounts sign up and come back.',
            'hook' => 'Did you know your orders pay you back?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Did you know your orders pay you back?', 'visual' => 'A friendly animated gold bee flies around a shopping bag and lands on it.'],
                ['from' => 4, 'to' => 9, 'voice' => 'A free account earns Bees on every order.', 'visual' => 'Gold bees fill up a little honeycomb as a customer checks out and leaves a star rating.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Rate and review what you bought for a few more.', 'visual' => 'At checkout, the honeycomb empties and the total goes down; the customer smiles.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Spend Bees as money off. Start at blessluxe dot com.', 'visual' => 'The customer twirls in a new outfit while the bee flies away happily.'],
            ],
            'cta' => 'blessluxe.com/account/signup',
            'caption' => "Your orders pay you back 🐝\n\nWith a free BLESSLUXE account you earn Bees on every order, plus a few for rating and reviewing. Spend them at checkout as money off your next piece.\n\nblessluxe.com/account/signup\n\n#BLESSLUXE #Rewards #ZimbabweStyle",
        ],
        'free-account' => [
            'title' => 'Why make a free account?',
            'goal' => 'Turn guests into account holders, honestly — buying never needs one.',
            'hook' => 'Why you’ll want a free account.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Why you’ll want a free account.', 'visual' => 'A woman shrugs at the camera with a playful smile, phone in hand.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Bees on every order, and all your orders in one place.', 'visual' => 'Quick cuts: gold bees, a list of orders, an address filled in automatically.'],
                ['from' => 9, 'to' => 15, 'voice' => 'If a series doesn’t fill, your money returns as credit.', 'visual' => 'A credit balance appears on screen; the AI assistant suggests the right size.'],
                ['from' => 15, 'to' => 22, 'voice' => 'It’s free at blessluxe dot com.', 'visual' => 'She taps “create account” and gives a thumbs up.'],
            ],
            'cta' => 'blessluxe.com/account/signup',
            'caption' => "No account needed to shop — but here’s why you’ll want one:\n🐝 Bees on every order\n📦 Every order and its tracking in one place\n🏠 Saved addresses\n💳 Series money back straight to your credit\n✨ LUXE remembers your size\n\nFree at blessluxe.com/account/signup\n\n#BLESSLUXE #ZimbabweStyle",
        ],
        'fitting-room' => [
            'title' => 'The Fitting Room: see it on you first',
            'goal' => 'Send unsure shoppers to the Fitting Room: their own photo, our pieces, before they buy.',
            'hook' => 'Not sure how it will look on you?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Not sure how it will look on you?', 'visual' => 'A woman holds a dress on a hanger against herself in front of a mirror, tilts her head, unsure.'],
                ['from' => 4, 'to' => 9, 'voice' => 'In the Fitting Room, add your photo and a piece.', 'visual' => 'She takes a full-length photo of herself on her phone, then taps a dress from a row of outfits.'],
                ['from' => 9, 'to' => 15, 'voice' => 'AI shows it on you, in a setting you choose.', 'visual' => 'On the phone, her own photo changes: she is now wearing the dress. She swipes and the background becomes a studio, then a city street. Her eyes widen, delighted.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Try it before you buy, at blessluxe dot com.', 'visual' => 'She shows the phone to a friend, both smiling; then she is wearing the real dress, turning once.'],
            ],
            'cta' => 'blessluxe.com/fitting-room',
            'caption' => "Not sure how it will look on you? 👗\n\nIn the BLESSLUXE Fitting Room you add your own photo, choose a piece — single or from a series — and AI shows it on you, in your photo or in a new setting. Each fitting is paid from your store credit, and your photos stay private to your account.\n\nIt shows the look, not the exact fit — check the sizes before you buy.\n\nblessluxe.com/fitting-room\n\n#BLESSLUXE #FittingRoom #VirtualTryOn #ZimbabweStyle #HarareFashion",
        ],
        'fitting-video' => [
            'title' => 'Turn your fitting into a video',
            'goal' => 'Show that a fitting can become a short video of the shopper in the outfit.',
            'hook' => 'Now watch yourself wearing it, moving.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Now watch yourself wearing it, moving.', 'visual' => 'A woman looks at a still picture of herself in an elegant outfit on her phone; the picture starts to move.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Any fitting can become a short video.', 'visual' => 'On the phone, the same woman in the outfit turns slowly, the fabric swaying. She watches, smiling.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Pick a turn, a walk or poses, and who makes it.', 'visual' => 'Three quick clips side by side: a slow turn, a few steps towards the camera, a change of pose. She taps one.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Save it or share it. blessluxe dot com.', 'visual' => 'She sends the clip to a friend, who replies with a heart; both laugh.'],
            ],
            'cta' => 'blessluxe.com/fitting-room',
            'caption' => "Your fitting, moving. 🎬\n\nIn the BLESSLUXE Fitting Room, any fitting can become a short video of you in the outfit — a slow turn, a few steps or a change of pose. You choose how it is made and see the price before you pay, from your store credit. Made by AI, so small details can differ.\n\nblessluxe.com/fitting-room\n\n#BLESSLUXE #FittingRoom #VirtualTryOn #ZimbabweStyle",
        ],
        'collection-reference' => [
            'title' => 'Your collection reference',
            'goal' => 'Teach buyers who collect a piece in person to give the reference only once they hold the piece.',
            'hook' => 'Collecting your piece in person? One rule.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Collecting your piece in person? One rule.', 'visual' => 'A woman walks up to meet someone holding a neatly wrapped garment bag; she raises one finger, friendly.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Your order shows a six-digit collection reference.', 'visual' => 'She glances at her phone, held so the screen faces away from the other person.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Give it only when the piece is in your hands.', 'visual' => 'She takes the garment bag, opens it, checks the outfit and nods; only then does she read from her phone to the other person.'],
                ['from' => 15, 'to' => 22, 'voice' => 'That is how we know you got it. blessluxe dot com.', 'visual' => 'She walks away happy with the bag over her arm.'],
            ],
            'cta' => 'blessluxe.com/account',
            'caption' => "Collecting a piece in person? One rule. ☝️\n\nSome orders show a six-digit collection reference on your order page and receipt. Give it only when the piece is in your hands — never before, and never over the phone. It is how BLESSLUXE knows you received it.\n\nblessluxe.com\n\n#BLESSLUXE #ShopSafe #ZimbabweStyle #HarareFashion",
        ],
        'affiliate-own' => [
            'title' => 'Affiliates: sell your own stock',
            'goal' => 'Tell affiliates (and people who could be one) they can list their own pieces and series in their shop.',
            'hook' => 'Got your own stock? Sell it in your shop.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Got your own stock? Sell it in your shop.', 'visual' => 'A woman stands beside a rail of her own clothes at home, hands on hips, smiling at the camera.'],
                ['from' => 4, 'to' => 9, 'voice' => 'Affiliates can now list their own pieces and series.', 'visual' => 'She photographs a dress from the rail with her phone and taps a few times; the dress appears in a tidy online shop.'],
                ['from' => 9, 'to' => 15, 'voice' => 'We take the payment; the whole price is yours.', 'visual' => 'A buyer pays on a phone; then the woman hands the buyer a garment bag, and a gold glow shows her being paid.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Apply at blessluxe dot com, slash affiliate.', 'visual' => 'She hangs an “open” sign on the rail and gives a confident smile.'],
            ],
            'cta' => 'blessluxe.com/affiliate',
            'caption' => "Got your own stock? Sell it in your BLESSLUXE shop. 💛\n\nAffiliates can list their own pieces and series beside ours. BLESSLUXE takes the payment and looks after the buyer; the whole price of your piece is paid out to you — on payment for an import, or when you enter the buyer’s collection reference for a piece already in Zimbabwe.\n\nApply: blessluxe.com/affiliate\n\n#BLESSLUXE #Affiliate #SellOnline #ZimbabweStyle",
        ],
        'affiliate' => [
            'title' => 'Earn as a BLESSLUXE affiliate',
            'goal' => 'Recruit people with a following to sell through their own link.',
            'hook' => 'Always asked where you got it? Get paid.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Always asked where you got it? Get paid.', 'visual' => 'A stylish woman is complimented by friends at a café; she smiles knowingly.'],
                ['from' => 4, 'to' => 9, 'voice' => 'BLESSLUXE affiliates get their own link and shop.', 'visual' => 'She shares a link from her phone; little notifications of sales pop up with a gold glow.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Earn on every sale it brings, and follow it on your dashboard.', 'visual' => 'A clean dashboard with her own shop; she chooses outfits and changes a colour.'],
                ['from' => 15, 'to' => 22, 'voice' => 'Apply at blessluxe dot com, slash affiliate.', 'visual' => 'She raises a glass with her friends, confident.'],
            ],
            'cta' => 'blessluxe.com/affiliate',
            'caption' => "Your friends always ask where you got it? Get paid for it. 💛\n\nAs a BLESSLUXE affiliate you get your own link and shop, choose your pieces, and earn on every sale it brings — follow your sales and payouts on your dashboard.\n\nApply: blessluxe.com/affiliate\n\n#BLESSLUXE #Affiliate #EarnOnline #ZimbabweStyle",
        ],
    ];

    /** Every tutorial, in order, with built-ins copied in the first time they are needed. @return list<array> */
    public static function all(): array
    {
        $sort = 0;
        foreach (self::DEFINITIONS as $key => $d) {
            $sort++;
            $row = DB::table('tutorials')->where('key', $key)->first();
            if (! $row) {
                DB::table('tutorials')->insert(self::row($key, $d) + ['id' => (string) Str::ulid(), 'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]);
            } elseif (! $row->edited && json_decode((string) $row->scenes, true) !== $d['scenes']) {
                // A script nobody changed follows the built-in when it is rewritten; an edited one is left alone.
                DB::table('tutorials')->where('id', $row->id)->update(self::row($key, $d) + ['updated_at' => now()]);
            }
        }

        return DB::table('tutorials')->orderBy('sort')->get()->map(fn ($r) => self::shape($r))->all();
    }

    public static function find(string $id): ?array
    {
        $r = DB::table('tutorials')->where('id', $id)->first();

        return $r ? self::shape($r) : null;
    }

    public static function update(string $id, array $data): ?array
    {
        if (! DB::table('tutorials')->where('id', $id)->exists()) return null;
        $patch = array_intersect_key($data, array_flip(['title', 'hook', 'cta', 'caption']));
        if (isset($data['scenes'])) {
            $patch['scenes'] = json_encode(array_values(array_map(fn ($s) => [
                'from' => (int) $s['from'], 'to' => max((int) $s['from'] + 1, (int) $s['to']),
                'voice' => trim((string) ($s['voice'] ?? '')), 'visual' => trim((string) $s['visual']),
            ], $data['scenes'])));
        }
        DB::table('tutorials')->where('id', $id)->update($patch + ['edited' => true, 'updated_at' => now()]);

        return self::find($id);
    }

    public static function reset(string $id): ?array
    {
        $r = DB::table('tutorials')->where('id', $id)->first();
        if (! $r || ! isset(self::DEFINITIONS[$r->key])) return null;
        DB::table('tutorials')->where('id', $id)->update(self::row($r->key, self::DEFINITIONS[$r->key]) + ['updated_at' => now()]);

        return self::find($id);
    }

    private static function row(string $key, array $d): array
    {
        return ['key' => $key, 'title' => $d['title'], 'goal' => $d['goal'] ?? null, 'hook' => $d['hook'], 'scenes' => json_encode($d['scenes']),
            'cta' => $d['cta'], 'caption' => $d['caption'] ?? null, 'edited' => false];
    }

    private static function shape(object $r): array
    {
        return ['id' => (string) $r->id, 'key' => $r->key, 'title' => $r->title, 'goal' => $r->goal, 'hook' => $r->hook,
            'scenes' => (array) json_decode((string) $r->scenes, true), 'cta' => $r->cta, 'caption' => $r->caption, 'edited' => (bool) $r->edited];
    }
}
