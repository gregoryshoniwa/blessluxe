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
 *    WhatsApp"). About 2½ spoken words a second.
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
    /** A ~22-second tutorial: four scenes, about 55 spoken words. */
    public const DEFINITIONS = [
        'group-chats' => [
            'title' => 'Why not just buy from the group chat?',
            'goal' => 'Win the WhatsApp-group buyer: why buying a series here is safer than paying a person.',
            'hook' => 'Group chats are the worst way to buy clothes. Here’s why.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Group chats are the worst way to buy clothes. Here’s why.', 'visual' => 'A woman scrolls a chaotic group chat full of photos and “who has paid?” messages, frowns, and puts the phone down. Quick, punchy cut.'],
                ['from' => 4, 'to' => 11, 'voice' => 'You send money to a person, you can’t see who else is in, and if it never fills — good luck.', 'visual' => 'She shrugs at the camera; a phone shows money being sent to an unknown number, then a long wait with nothing happening.'],
                ['from' => 11, 'to' => 18, 'voice' => 'At BLESSLUXE you pay the shop, you see every size that’s taken, and if a series doesn’t fill, it comes back as BLESSLUXE credit or a voucher.', 'visual' => 'The same woman, relieved, on a phone showing a clean series page: a ring filling up and sizes marked as taken. She nods, smiling.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Same pieces, no stress. blessluxe dot com, slash series.', 'visual' => 'She holds up an elegant outfit to the camera and smiles; warm, confident final pose.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "Group chats are the worst way to buy clothes. 😅\n\nAt BLESSLUXE you pay the shop — not a person — you see every size that’s taken, and if a series doesn’t fill, what you paid comes back as BLESSLUXE credit or a voucher.\n\nSee what’s filling now: blessluxe.com/shop/series\n\n#BLESSLUXE #HarareFashion #ZimbabweStyle #GroupBuy #ShopZimbabwe",
        ],
        'what-is-a-series' => [
            'title' => 'What is a series?',
            'goal' => 'Explain the group buy in one go: one size each, ordered when every size is paid, the lower price.',
            'hook' => 'Want designer pieces for less? It’s called a series.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Want imported pieces for less? It’s called a series.', 'visual' => 'A stylish woman holds up a beautiful occasion dress on a hanger and raises an eyebrow at the camera.'],
                ['from' => 4, 'to' => 11, 'voice' => 'A series is a group buy. Each person claims one size and pays for it.', 'visual' => 'Six friends in different sizes each point to one size on a board of sizes; each size lights up gold as it is claimed.'],
                ['from' => 11, 'to' => 18, 'voice' => 'When every size is paid, the whole run is ordered together — so everyone gets the lower series price.', 'visual' => 'The last size lights up; a delivery box is packed and sealed; the friends cheer.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Find one that’s filling at blessluxe dot com.', 'visual' => 'The woman wearing the dress, smiling, turning once for the camera.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "What’s a series? 🤔\n\nIt’s a group buy: each person claims one size and pays for it. When every size is paid, the whole run is ordered together — so everyone pays the lower series price.\n\nSee what’s filling: blessluxe.com/shop/series\n\n#BLESSLUXE #GroupBuy #HarareFashion #ZimbabweStyle",
        ],
        'join-a-series' => [
            'title' => 'How to join a series — step by step',
            'goal' => 'Take a first-time buyer from the series page to paid, in three steps.',
            'hook' => 'Here’s how to claim your size in under a minute.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Here’s how to claim your size in under a minute.', 'visual' => 'A hand holds a phone showing the BLESSLUXE series page; a thumb is ready to tap.'],
                ['from' => 4, 'to' => 10, 'voice' => 'Open the series, choose your size and colour, and tap to take it. It’s held for you while you pay.', 'visual' => 'The thumb taps one size, a colour swatch, then a gold button; the size turns to “held”.'],
                ['from' => 10, 'to' => 17, 'voice' => 'Add your name, email and number — no account needed — and pay securely.', 'visual' => 'A short form is filled in and a secure payment screen appears; a green tick.'],
                ['from' => 17, 'to' => 22, 'voice' => 'When the last size is paid, we tell everyone. blessluxe dot com, slash series.', 'visual' => 'The phone buzzes with a happy notification; the buyer smiles and does a small celebration.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "How to join a series:\n1️⃣ Open the series and choose your size and colour\n2️⃣ Tap to take it — it’s held while you pay\n3️⃣ Add your name, email and number (no account needed) and pay securely\n\nWhen the last size is paid, everyone is told. blessluxe.com/shop/series\n\n#BLESSLUXE #HowTo #GroupBuy #ZimbabweStyle",
        ],
        'series-doesnt-fill' => [
            'title' => 'What if a series doesn’t fill?',
            'goal' => 'Remove the biggest fear about paying early: say exactly what happens to the money.',
            'hook' => 'What happens to your money if a series doesn’t fill?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'What happens to your money if a series doesn’t fill?', 'visual' => 'A man looks at his phone with a worried face; a calendar page flips to a deadline.'],
                ['from' => 4, 'to' => 11, 'voice' => 'Every series has a real deadline. If it isn’t full by then, it closes by itself.', 'visual' => 'A countdown reaches zero calmly; the series ring stops short of full; a gentle chime.'],
                ['from' => 11, 'to' => 18, 'voice' => 'What you paid comes back at once — as BLESSLUXE credit if you have an account, or a voucher by email if you don’t.', 'visual' => 'His worried face turns to relief as a gold voucher card slides onto his phone screen.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Spend it on anything in the shop. Browse at blessluxe dot com.', 'visual' => 'He browses suits on his phone and smiles, choosing one.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "What if a series doesn’t fill? 🤝\n\nEvery series has a real deadline. If it isn’t full by then, what you paid comes back at once — as BLESSLUXE credit if you have an account, or a voucher code by email if you don’t. Spend it on anything in the shop.\n\nblessluxe.com\n\n#BLESSLUXE #GroupBuy #ShopWithConfidence #ZimbabweStyle",
        ],
        'buy-a-piece' => [
            'title' => 'Buying a single piece',
            'goal' => 'Show the plain path for someone who just wants one piece now.',
            'hook' => 'Don’t want to wait for a series? Buy just one.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Don’t want to wait for a series? Buy just one.', 'visual' => 'A woman holds up a dress on a hanger in a bright room and smiles at the camera.'],
                ['from' => 4, 'to' => 11, 'voice' => 'Open the piece, choose your size, and add it to your bag.', 'visual' => 'A phone shows a product page; a thumb taps a size and an “add to bag” button; the bag icon pops.'],
                ['from' => 11, 'to' => 18, 'voice' => 'At checkout, pick collection or delivery, and pay securely. You’ll get a receipt straight away.', 'visual' => 'A clean checkout screen; a choice between collecting and delivery; a green tick and a receipt email arriving.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Every piece is at blessluxe dot com.', 'visual' => 'The woman wearing the dress, turning once, delighted.'],
            ],
            'cta' => 'blessluxe.com/shop',
            'caption' => "Just want one piece? Easy.\n1️⃣ Choose your size and add it to your bag\n2️⃣ Pick collection or delivery\n3️⃣ Pay securely — your receipt arrives straight away\n\nblessluxe.com/shop\n\n#BLESSLUXE #ShopOnline #HarareFashion #ZimbabweStyle",
        ],
        'delivery' => [
            'title' => 'Collection and delivery',
            'goal' => 'Explain the three ways to get an order, so nobody is surprised at checkout.',
            'hook' => 'Collect it, or have it brought to your door — your choice.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Collect it, or have it brought to your door — your choice.', 'visual' => 'A smiling courier on a motorbike pulls up outside a Harare home with a neat gold-and-black parcel.'],
                ['from' => 4, 'to' => 10, 'voice' => 'Collect in Harare for free — we’ll tell you the moment it’s ready.', 'visual' => 'A customer collects a parcel from a friendly counter and waves.'],
                ['from' => 10, 'to' => 17, 'voice' => 'In Harare, a motorbike can bring it to your door for a small fee. Somewhere else? Tell us your town and we’ll call you to arrange it.', 'visual' => 'The motorbike rides through a leafy Harare street; then a phone call to a customer in another town, both smiling.'],
                ['from' => 17, 'to' => 22, 'voice' => 'You choose at checkout. blessluxe dot com.', 'visual' => 'The customer opens the parcel at home and lifts out a beautiful garment.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "How your order reaches you 🛵\n• Collect in Harare — free, we tell you when it’s ready\n• Motorbike to your door in Harare — a small fee, paid at checkout\n• Another town — tell us where and we’ll call you to arrange it\n\nWe deliver within Zimbabwe. blessluxe.com\n\n#BLESSLUXE #HarareFashion #Delivery #ZimbabweStyle",
        ],
        'imported-pieces' => [
            'title' => 'How imported pieces reach you',
            'goal' => 'Set honest expectations for imports: about a week, and where shipping is paid.',
            'hook' => 'Wondering how long imported pieces take?',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Wondering how long imported pieces take?', 'visual' => 'A woman looks at a beautiful suit on her phone and tilts her head, curious.'],
                ['from' => 4, 'to' => 11, 'voice' => 'Shipments leave twice a week, and a piece takes about seven days to reach Zimbabwe.', 'visual' => 'A cargo plane takes off at sunrise; a calendar pages forward gently through a week.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Each piece shows its shipping before you pay — added at checkout, or paid when you collect.', 'visual' => 'A phone shows a product page and then a checkout with a separate shipping line; a nod of understanding.'],
                ['from' => 18, 'to' => 22, 'voice' => 'No surprises. See what’s new at blessluxe dot com.', 'visual' => 'The parcel arrives and the woman holds the suit up against herself in a mirror, smiling.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "How long do imported pieces take? ✈️\n\nShipments leave twice a week and a piece takes about 7 days. Each piece shows its shipping before you pay — added at checkout, or paid when you collect. No surprises.\n\nblessluxe.com\n\n#BLESSLUXE #ZimbabweStyle #HarareFashion",
        ],
        'paying-safely' => [
            'title' => 'Paying safely',
            'goal' => 'Reassure first-time online buyers about paying.',
            'hook' => 'Scared to pay online for clothes? Watch this.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Scared to pay online for clothes? Watch this.', 'visual' => 'A man hesitates, thumb hovering over a pay button, then looks at the camera.'],
                ['from' => 4, 'to' => 11, 'voice' => 'You pay BLESSLUXE through a secure payment page — never a person, and we never see your PIN or card details.', 'visual' => 'A secure payment screen with a padlock; a mobile phone shows a prompt to approve; the man approves it.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Your order exists the moment it’s paid, and your receipt arrives straight away.', 'visual' => 'A green tick and a receipt email; he relaxes and smiles.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Shop with confidence at blessluxe dot com.', 'visual' => 'He puts on the jacket he just bought and adjusts the cuffs confidently.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "Paying online, safely 🔒\n\nYou pay BLESSLUXE through a secure payment page — never a person — and we never see your PIN or card details. Your receipt arrives the moment it’s paid.\n\nblessluxe.com\n\n#BLESSLUXE #ShopWithConfidence #ZimbabweStyle",
        ],
        'luxe-whatsapp' => [
            'title' => 'Shop on WhatsApp with LUXE',
            'goal' => 'Get people to message the shop’s WhatsApp number and use LUXE.',
            'hook' => 'You can shop BLESSLUXE without leaving WhatsApp.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'You can shop BLESSLUXE without leaving WhatsApp.', 'visual' => 'A woman on a sofa smiles at her phone, which shows a WhatsApp chat.'],
                ['from' => 4, 'to' => 11, 'voice' => 'Message us and LUXE, our AI shopping assistant, answers — what’s new, what’s in your size, how a series works.', 'visual' => 'Chat bubbles appear quickly; a reply with three outfit photos and links slides in.'],
                ['from' => 11, 'to' => 18, 'voice' => 'She remembers your sizes, follows your order, and a real person steps in whenever you ask.', 'visual' => 'The woman types “where is my order?” and gets a cheerful answer; then a friendly team member waves from a shop counter.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Say hi on WhatsApp — the number’s at blessluxe dot com.', 'visual' => 'She taps a dress link from the chat and holds the dress up, delighted.'],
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
                ['from' => 4, 'to' => 11, 'voice' => 'LUXE, our AI stylist, finds pieces in your size and budget — type or simply talk to her.', 'visual' => 'She speaks into the phone; a few elegant outfits appear in a neat row.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Ask her to add one to your bag, or tell you when something new arrives.', 'visual' => 'A dress slides into a shopping bag icon with a little pop; a calendar reminder bell rings softly.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Tap the sparkle at blessluxe dot com.', 'visual' => 'She smiles and closes the phone, satisfied.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "Too busy to scroll? Ask LUXE ✨\n\nOur AI stylist finds pieces in your size and budget — type or simply talk to her. She can add one to your bag or tell you when something new arrives.\n\nTap the sparkle at blessluxe.com\n\n#BLESSLUXE #AIStylist #ZimbabweStyle",
        ],
        'track-order' => [
            'title' => 'Following your order',
            'goal' => 'Cut “where is my order?” messages by showing where to look.',
            'hook' => '“Where’s my order?” — here’s the quickest way to know.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Where’s my order? Here’s the quickest way to know.', 'visual' => 'A man looks out of a window, waiting, then checks his phone.'],
                ['from' => 4, 'to' => 11, 'voice' => 'Your receipt has a tracking code. Enter it on the tracking page and see exactly where it is.', 'visual' => 'He taps a code into a simple page; a map-like progress line moves forward a step.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Got an account? Every order is in one place. Or just ask LUXE on WhatsApp from the number you ordered with.', 'visual' => 'A tidy list of orders on a phone; then a WhatsApp chat answering “out for delivery”.'],
                ['from' => 18, 'to' => 22, 'voice' => 'blessluxe dot com, slash track.', 'visual' => 'A motorbike courier arrives and hands over the parcel; the man smiles.'],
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
                ['from' => 4, 'to' => 11, 'voice' => 'You have thirty days from payment to return it — unworn, with the tags still on.', 'visual' => 'A calendar shows 30 days; the blazer is folded neatly with its tag visible.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Start it yourself from your account in two taps, and we’ll let you know the outcome.', 'visual' => 'A phone shows an account page; two taps; a friendly confirmation and a notification later.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Shop with confidence at blessluxe dot com.', 'visual' => 'She tries a different size and it fits perfectly; she smiles at the mirror.'],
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
                ['from' => 4, 'to' => 11, 'voice' => 'With a free account you earn Bees on every order — and a few more for rating and reviewing what you bought.', 'visual' => 'Gold bees fill up a little honeycomb as a customer checks out and leaves a star rating.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Spend them at checkout as money off your next piece.', 'visual' => 'At checkout, the honeycomb empties and the total goes down; the customer smiles.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Start earning at blessluxe dot com.', 'visual' => 'The customer twirls in a new outfit while the bee flies away happily.'],
            ],
            'cta' => 'blessluxe.com/account/signup',
            'caption' => "Your orders pay you back 🐝\n\nWith a free BLESSLUXE account you earn Bees on every order, plus a few for rating and reviewing. Spend them at checkout as money off your next piece.\n\nblessluxe.com/account/signup\n\n#BLESSLUXE #Rewards #ZimbabweStyle",
        ],
        'free-account' => [
            'title' => 'Why make a free account?',
            'goal' => 'Turn guests into account holders, honestly — buying never needs one.',
            'hook' => 'You don’t need an account to shop. But here’s why you’ll want one.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'You don’t need an account to shop. But here’s why you’ll want one.', 'visual' => 'A woman shrugs at the camera with a playful smile, phone in hand.'],
                ['from' => 4, 'to' => 11, 'voice' => 'Bees on every order, all your orders and tracking in one place, and saved addresses.', 'visual' => 'Quick cuts: gold bees, a list of orders, an address filled in automatically.'],
                ['from' => 11, 'to' => 18, 'voice' => 'If a series doesn’t fill, your money comes straight back as credit — and LUXE remembers your size.', 'visual' => 'A credit balance appears on screen; the AI assistant suggests the right size.'],
                ['from' => 18, 'to' => 22, 'voice' => 'It’s free at blessluxe dot com.', 'visual' => 'She taps “create account” and gives a thumbs up.'],
            ],
            'cta' => 'blessluxe.com/account/signup',
            'caption' => "No account needed to shop — but here’s why you’ll want one:\n🐝 Bees on every order\n📦 Every order and its tracking in one place\n🏠 Saved addresses\n💳 Series money back straight to your credit\n✨ LUXE remembers your size\n\nFree at blessluxe.com/account/signup\n\n#BLESSLUXE #ZimbabweStyle",
        ],
        'affiliate' => [
            'title' => 'Earn as a BLESSLUXE affiliate',
            'goal' => 'Recruit people with a following to sell through their own link.',
            'hook' => 'Your friends always ask where you got it? Get paid for it.',
            'scenes' => [
                ['from' => 0, 'to' => 4, 'voice' => 'Your friends always ask where you got it? Get paid for it.', 'visual' => 'A stylish woman is complimented by friends at a café; she smiles knowingly.'],
                ['from' => 4, 'to' => 11, 'voice' => 'As a BLESSLUXE affiliate you get your own link and shop, and earn on every sale it brings.', 'visual' => 'She shares a link from her phone; little notifications of sales pop up with a gold glow.'],
                ['from' => 11, 'to' => 18, 'voice' => 'Pick your pieces, design your shop, and follow your sales and payouts on your dashboard.', 'visual' => 'A clean dashboard with her own shop; she chooses outfits and changes a colour.'],
                ['from' => 18, 'to' => 22, 'voice' => 'Apply at blessluxe dot com, slash affiliate.', 'visual' => 'She raises a glass with her friends, confident.'],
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
            if (! DB::table('tutorials')->where('key', $key)->exists()) {
                DB::table('tutorials')->insert(self::row($key, $d) + ['id' => (string) Str::ulid(), 'sort' => $sort, 'created_at' => now(), 'updated_at' => now()]);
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
