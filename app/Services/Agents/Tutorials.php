<?php

namespace App\Services\Agents;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The tutorial adverts: one idea each, written to the rules the hook research
 * gave (Dec 2026) and to what the shop REALLY does.
 *
 * HOW EACH SCRIPT IS BUILT (rewritten Dec 2026 — the owner found the first set "robotic, not
 * exciting or hooking" — against TikTok's own creative guidance and the hook research)
 *  - THE HOOK IS THE FIRST THREE SECONDS AND AT MOST SEVEN WORDS: the big question the viewer
 *    is already asking ("What if it doesn't fit?"), a stop ("Stop. Don't send that money yet."),
 *    or a line aimed at a buying HABIT ("group chats", "boutique prices") — never at a named
 *    competitor, never an unprovable absolute ("best", "cheapest in Zimbabwe"). No greeting and
 *    no brand name first. Its VISUAL is a pattern interrupt too: a hand or face at the lens,
 *    mid-action, eye contact.
 *  - IT IS SAID THE WAY A CREATOR TALKS TO HER PHONE (second pass, Dec 2026: the owner read the
 *    clipped version — "No list. No proof." — and it still sounded like ad copy): whole
 *    sentences that run into each other ("And then what?", "Look,", "Okay, so", "Honestly?"),
 *    "you" and "we", contractions — using the word room each scene has instead of slogans.
 *  - THEN IT TALKS LIKE A PERSON: the problem in the viewer's words (3–9 s), the turn (9–15 s),
 *    the payoff (15–23 s), ONE call to action (23–30 s). Short sentences, contractions, a
 *    question answered ("Fair question."), things counted on fingers. Never a read-out list.
 *  - STILL NEVER A TESTIMONIAL and never fake urgency: nobody "bought it and loved it", and
 *    nothing says a size "will be gone".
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
     * A 30-second tutorial: five scenes at 0-3 · 3-9 · 9-15 · 15-23 · 23-30. Scenes end exactly at 15
     * and 23 s, where the video is joined (Google makes up to 15 s, then adds up to 10 at a time), and
     * every line fits its scene and its part at Speech::WORDS_PER_SECOND — about 55 spoken words:
     * a hook of at most 7, at most 29 by 15 s, 14 in the fourth scene, 12 in the last.
     */
    public const DEFINITIONS = [
        'group-chats' => [
            'title' => 'Why not just buy from the group chat?',
            'goal' => 'Win the WhatsApp-group buyer: why buying a series here is safer than paying a person.',
            'hook' => 'Wait. Don\'t send that money yet.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Wait. Don\'t send that money yet.', 'visual' => 'Extreme close-up: a woman\'s thumb is about to press send on a phone payment. Her other hand shoots up, palm to the camera — stop. She looks straight into the lens, eyebrows raised.'],
                ['from' => 3, 'to' => 9, 'voice' => 'You\'re about to pay somebody in a group chat you\'ve never even met.', 'visual' => 'Quick cuts: a chaotic group chat scrolling too fast to read, voice notes piling up, her confused face lit by the phone. Handheld, urgent.'],
                ['from' => 9, 'to' => 15, 'voice' => 'And then what? You just sit there and hope?', 'visual' => 'She shrugs at the camera, eyebrows up, as if waiting for an answer that never comes, then drops the phone onto a sofa with a sigh.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Look, pay the shop instead. You can watch every size get taken.', 'visual' => 'The mood lifts: bright daylight, she picks the phone back up. On it a clean page with a gold ring filling and sizes lighting up one by one. She nods along, starting to smile.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Doesn\'t fill? You get credit or a voucher. blessluxe dot com.', 'visual' => 'She holds an elegant outfit up to the camera, then points down at the lens with a confident smile. Warm final pose.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "Group chats are the worst way to buy clothes. 😅\n\nAt BLESSLUXE you pay the shop — not a person — you see every size that’s taken, and nobody pays a cent until every size is taken and we’ve confirmed it with the supplier.\n\nSee what’s filling now: blessluxe.com/shop/series\n\n#BLESSLUXE #HarareFashion #ZimbabweStyle #GroupBuy #ShopZimbabwe",
        ],
        'what-is-a-series' => [
            'title' => 'What is a series?',
            'goal' => 'Explain the group buy in one go: one size each, held without paying, paid only once every size is taken and the supplier confirms, the lower price.',
            'hook' => 'Why pay boutique prices for imports?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Why pay boutique prices for imports?', 'visual' => 'A stylish woman pulls a beautiful occasion dress into frame, fast, right up to the lens, then peeks out from behind it with a raised eyebrow.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Okay, so a series is a group buy. Same piece, lots of sizes.', 'visual' => 'She steps back to show a row of the same dress in several sizes on a rail, running her hand along them as she talks to the camera.'],
                ['from' => 9, 'to' => 15, 'voice' => 'You hold your size without paying. Other people hold theirs.', 'visual' => 'Fast cuts of different people in different places each tapping a phone; with every tap one dress on the rail glows gold.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Nobody pays until every size is taken and the supplier says yes.', 'visual' => 'The last dress glows; she holds up her phone showing a single gold tick, then all of them are packed into one large box and sealed. She pats the box.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Then we order together, so it\'s cheaper. blessluxe dot com.', 'visual' => 'She is wearing the dress now, turns once, and points at the camera with a grin.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "What’s a series? 🤔\n\nIt’s a group buy: each person holds one size — nothing to pay yet. When every size is taken and we’ve confirmed it with the supplier, everyone pays and the whole run is ordered together — so everyone pays the lower series price.\n\nSee what’s filling: blessluxe.com/shop/series\n\n#BLESSLUXE #GroupBuy #HarareFashion #ZimbabweStyle",
        ],
        'join-a-series' => [
            'title' => 'How to join a series — step by step',
            'goal' => 'Take a first-time buyer from the series page to holding a size, and say when they will pay.',
            'hook' => 'Give me one minute. Hold your size.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Give me one minute. Hold your size.', 'visual' => 'A woman holds one finger up close to the lens, then flips her phone round in her other hand like a challenge. Playful, direct eye contact.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Open the series you like, then tap your size and colour.', 'visual' => 'Over her shoulder: her thumb taps once, then again, on a softly blurred gold-and-cream screen. Each tap lands with a small flash of gold light.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Name and number. That\'s it. You pay nothing yet.', 'visual' => 'She counts three quick beats on her fingers to the camera, then shrugs happily — that easy.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Your size is yours. When every size is taken, we confirm with the supplier.', 'visual' => 'She hugs the phone to her chest protectively and wags a finger at someone off-screen, laughing; a gold glow holds around the phone.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Then we message you to pay. blessluxe dot com.', 'visual' => 'Her phone buzzes; she reads it, punches the air and shows the glowing phone to the camera.'],
            ],
            'cta' => 'blessluxe.com/shop/series',
            'caption' => "How to join a series:\n1️⃣ Open the series and choose your size and colour\n2️⃣ Add your name, email and number to hold it (no account needed) — nothing to pay yet\n3️⃣ When every size is taken and we’ve confirmed it with the supplier, we message you to pay securely\n\nWhen the last size is paid, everyone is told and it’s ordered. blessluxe.com/shop/series\n\n#BLESSLUXE #HowTo #GroupBuy #ZimbabweStyle",
        ],
        'series-doesnt-fill' => [
            'title' => 'What if a series doesn’t fill?',
            'goal' => 'Remove the biggest fear: nothing is paid until the series is complete and confirmed, so a series that does not fill costs nobody anything.',
            'hook' => 'Okay, but what if nobody else joins?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Okay, but what if nobody else joins?', 'visual' => 'Tight on a man\'s worried face, lit by his phone in a dim room. He looks up into the lens as if asking you directly.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Fair question. Here\'s the thing: you haven\'t paid anything yet.', 'visual' => 'He paces a step, phone in hand, gesturing to the camera — thinking it through out loud. Natural, handheld.'],
                ['from' => 9, 'to' => 15, 'voice' => 'You only hold your size. If it doesn\'t fill, it closes.', 'visual' => 'A wall calendar: his hand circles a date. Cut to a gold ring on his phone stopping short of full, calmly, with a soft chime.'],
                ['from' => 15, 'to' => 23, 'voice' => 'No money was taken, so there\'s nothing to get back. Simple.', 'visual' => 'His shoulders drop with relief. He turns his empty palms up to the camera, smiles, and breathes out.'],
                ['from' => 23, 'to' => 30, 'voice' => 'You pay only once it\'s confirmed. blessluxe dot com.', 'visual' => 'He scrolls through suits with a grin, taps one size, and gives the camera a small nod.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "What if a series doesn’t fill? 🤝\n\nYou don’t pay to join — you hold your size. We ask for payment only when every size is taken and we’ve confirmed the run with the supplier. If a series never fills, it closes and nobody has paid anything.\n\nblessluxe.com\n\n#BLESSLUXE #GroupBuy #ShopWithConfidence #ZimbabweStyle",
        ],
        'buy-a-piece' => [
            'title' => 'Buying a single piece',
            'goal' => 'Show the plain path for someone who just wants one piece now.',
            'hook' => 'Don\'t want to wait for a group?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Don\'t want to wait for a group?', 'visual' => 'A woman taps her wrist where a watch would be, impatient, looking straight at the camera — then breaks into a smile.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Then don\'t. Lots of pieces you can just buy on their own.', 'visual' => 'She whips a single dress off a rail and holds it up proudly to the lens. Bright room, quick energy.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Pick your size, add it to your bag.', 'visual' => 'Close on her thumb: two decisive taps on a softly blurred screen; a little gold pop of light as it lands.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Collect it in Harare, or have it brought to your door.', 'visual' => 'Split moment: she picks up a neat gold-and-black parcel at a friendly counter; then a courier hands the same parcel over at a front door.'],
                ['from' => 23, 'to' => 30, 'voice' => 'That\'s it. A few taps. blessluxe dot com.', 'visual' => 'She is wearing the dress, spins once, and blows a kiss to the camera.'],
            ],
            'cta' => 'blessluxe.com/shop',
            'caption' => "Just want one piece? Easy.\n1️⃣ Choose your size and add it to your bag\n2️⃣ Pick collection or delivery\n3️⃣ Pay securely — your receipt arrives straight away\n\nblessluxe.com/shop\n\n#BLESSLUXE #ShopOnline #HarareFashion #ZimbabweStyle",
        ],
        'delivery' => [
            'title' => 'Collection and delivery',
            'goal' => 'Explain the three ways to get an order, so nobody is surprised at checkout.',
            'hook' => 'Paid. Now how does it reach you?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Paid. Now how does it reach you?', 'visual' => 'A woman taps her phone with a flourish — done — then spreads her hands to the camera: so, now what?'],
                ['from' => 3, 'to' => 9, 'voice' => 'You\'ve got three options. Collect it in Harare, and that\'s free.', 'visual' => 'She holds up three fingers, folds down to one. Cut to her picking up a gold-and-black parcel at a bright counter, waving.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Or a motorbike brings it to your Harare door, small fee.', 'visual' => 'Two fingers. A courier on a motorbike rides down a leafy Harare street and pulls up at a gate with the parcel.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Another town? We\'ll call you and sort out the courier together.', 'visual' => 'Three fingers. A friendly team member on a phone call, nodding and writing; a customer in another town on her phone, smiling.'],
                ['from' => 23, 'to' => 30, 'voice' => 'You pick at checkout. blessluxe dot com.', 'visual' => 'At home, she lifts a beautiful garment out of the parcel and holds it up to the light.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "How your order reaches you 🛵\n• Collect in Harare — free, we tell you when it’s ready\n• Motorbike to your door in Harare — a small fee, paid at checkout\n• Another town — tell us where and we’ll call you to arrange it\n\nWe deliver within Zimbabwe. blessluxe.com\n\n#BLESSLUXE #HarareFashion #Delivery #ZimbabweStyle",
        ],
        'imported-pieces' => [
            'title' => 'How imported pieces reach you',
            'goal' => 'Set honest expectations for imports: about a week, and where shipping is paid.',
            'hook' => 'How long does an import really take?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'How long does an import really take?', 'visual' => 'A woman drums her fingers on a table beside her phone, looks up at the camera and tilts her head — well?'],
                ['from' => 3, 'to' => 9, 'voice' => 'Honestly? About seven days to get to Zimbabwe.', 'visual' => 'She holds up seven fingers, then tears a page off a desk calendar with a decisive flick.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Our shipments fly out twice a week, so it keeps moving.', 'visual' => 'A cargo plane lifts off at sunrise; a quick cut to a second take-off under an evening sky.'],
                ['from' => 15, 'to' => 23, 'voice' => 'And shipping? Every piece tells you before you pay. No surprises.', 'visual' => 'Back with her: she looks at her phone, nods slowly, then shows the camera a calm open-palm gesture — nothing hidden.'],
                ['from' => 23, 'to' => 30, 'voice' => 'See this week\'s arrivals at blessluxe dot com.', 'visual' => 'A parcel lands in her hands; she holds a sharp suit up against herself in a mirror and grins.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "How long do imported pieces take? ✈️\n\nShipments leave twice a week and a piece takes about 7 days. Each piece shows its shipping before you pay — added at checkout, or paid when you collect. No surprises.\n\nblessluxe.com\n\n#BLESSLUXE #ZimbabweStyle #HarareFashion",
        ],
        'paying-safely' => [
            'title' => 'Paying safely',
            'goal' => 'Reassure first-time online buyers about paying.',
            'hook' => 'Scared to pay online? Good. Stay careful.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Scared to pay online? Good. Stay careful.', 'visual' => 'A man\'s thumb hovers over a pay button and pulls back. He looks into the lens, serious — then gives a small approving nod.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Here\'s what safe looks like. You pay the shop, never a person.', 'visual' => 'He leans in to the camera like he is sharing a tip, pointing at his phone, then shaking his head and waving away an imaginary stranger.'],
                ['from' => 9, 'to' => 15, 'voice' => 'It\'s a secure page, and we never see your PIN.', 'visual' => 'He shields his phone with one hand as he types, glancing over his shoulder with a half-smile; a soft gold padlock-shaped glow on the screen.'],
                ['from' => 15, 'to' => 23, 'voice' => 'You approve it on your own phone, and your receipt lands straight away.', 'visual' => 'He presses once, firmly. The phone buzzes almost at once; he turns it to the camera, relaxed, and exhales.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Shop without the worry. blessluxe dot com.', 'visual' => 'He shrugs on the jacket he just bought, adjusts the cuffs and points at the camera.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "Paying online, safely 🔒\n\nYou pay BLESSLUXE through a secure payment page — never a person — and we never see your PIN or card details. Your receipt arrives the moment it’s paid.\n\nblessluxe.com\n\n#BLESSLUXE #ShopWithConfidence #ZimbabweStyle",
        ],
        'luxe-whatsapp' => [
            'title' => 'Shop on WhatsApp with LUXE',
            'goal' => 'Get people to message the shop’s WhatsApp number and use LUXE.',
            'hook' => 'You can literally shop from WhatsApp.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'You can literally shop from WhatsApp.', 'visual' => 'A woman lying on a sofa holds her phone above her face, then turns it to the camera with a look of happy disbelief.'],
                ['from' => 3, 'to' => 9, 'voice' => 'I\'m serious. Message us and LUXE, our AI assistant, answers you.', 'visual' => 'She types fast with both thumbs; a reply arrives almost at once — her eyebrows jump and she laughs.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Ask what\'s new, ask for your size, ask about your order.', 'visual' => 'Quick cuts of her asking three things, counting them on her fingers; each time the phone lights up gold with an answer.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Rather talk to a human? Just say so, and a real person steps in.', 'visual' => 'A friendly team member at a shop counter picks up a phone, smiles and waves to the camera; back on the sofa she waves back.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Our number\'s on blessluxe dot com. Say hi.', 'visual' => 'She holds up a dress that has just arrived, delighted, and mimes typing a message to the camera.'],
            ],
            'cta' => 'WhatsApp the shop (number at blessluxe.com/contact)',
            'caption' => "Shop without leaving WhatsApp 💬\n\nMessage us and LUXE, our AI shopping assistant, answers any time — what’s new, what’s in your size, how a series works, where your order is. A real person steps in whenever you ask.\n\nThe number is at blessluxe.com/contact\n\n#BLESSLUXE #WhatsAppShopping #ZimbabweStyle",
        ],
        'luxe-website' => [
            'title' => 'Meet LUXE on the website',
            'goal' => 'Show the website assistant: chat or talk, and she can add to the bag.',
            'hook' => 'Stop scrolling. Just say what you want.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Stop scrolling. Just say what you want.', 'visual' => 'A busy woman scrolls her phone faster and faster on her lunch break; her other hand slaps down over the screen. She looks up at the camera, done.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Tap the gold sparkle and meet LUXE, our AI stylist.', 'visual' => 'Her thumb taps a small gold sparkle on a softly blurred screen; a warm gold glow spreads over her face. She smiles, intrigued.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Type it, or just say it out loud.', 'visual' => 'She brings the phone to her mouth and speaks into it, gesturing as if describing an outfit.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Tell her your size, your budget, the occasion. She finds it for you.', 'visual' => 'Three quick nods as outfits seem to arrive on her screen; a little gold pop — and she mimes dropping something into a bag.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Try her now at blessluxe dot com.', 'visual' => 'She pockets the phone with time to spare, picks up her coffee and winks at the camera.'],
            ],
            'cta' => 'blessluxe.com',
            'caption' => "Too busy to scroll? Ask LUXE ✨\n\nOur AI stylist finds pieces in your size and budget — type or simply talk to her. She can add one to your bag or tell you when something new arrives.\n\nTap the sparkle at blessluxe.com\n\n#BLESSLUXE #AIStylist #ZimbabweStyle",
        ],
        'track-order' => [
            'title' => 'Following your order',
            'goal' => 'Cut “where is my order?” messages by showing where to look.',
            'hook' => 'Wondering where your order is?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Wondering where your order is?', 'visual' => 'A man stares out of a window, arms crossed, waiting. He turns to the camera and holds up both hands, ten fingers spread.'],
                ['from' => 3, 'to' => 9, 'voice' => 'There\'s a tracking code on your receipt. Grab that.', 'visual' => 'He pulls up something on his phone and taps it with one finger, nodding — there it is.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Type it in at blessluxe dot com, slash track.', 'visual' => 'Close on his thumbs typing quickly; a gold progress line glows and moves forward a step on the softly blurred screen.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Or just ask LUXE on WhatsApp, from the number you ordered with.', 'visual' => 'He switches apps, sends one short message, and the phone lights up with a reply almost at once. He raises his eyebrows, impressed.'],
                ['from' => 23, 'to' => 30, 'voice' => 'No more wondering. blessluxe dot com, slash track.', 'visual' => 'A motorbike courier pulls up at his gate and hands over a parcel; he lifts it to the camera with a grin.'],
            ],
            'cta' => 'blessluxe.com/track',
            'caption' => "Where’s my order? 📦\n\nYour receipt has a tracking code — enter it at blessluxe.com/track. With an account, every order is in one place. Or ask LUXE on WhatsApp from the number you ordered with.\n\n#BLESSLUXE #OrderTracking #ZimbabweStyle",
        ],
        'returns' => [
            'title' => 'Returns made easy',
            'goal' => 'Explain the 30-day return so people buy with confidence.',
            'hook' => 'What if it doesn\'t fit?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'What if it doesn\'t fit?', 'visual' => 'A woman tugs at a blazer that is clearly a size too small in front of a mirror, then turns to the camera with a pained, funny face.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Then you send it back. You\'ve got thirty days.', 'visual' => 'She slips the blazer off, relaxed now, and flips through a wall calendar with an easy shrug.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Unworn, tags still on. Honestly, that\'s the whole rule.', 'visual' => 'She folds the blazer neatly, lifting the tag between two fingers to show it to the camera.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Start the return from your account, in two taps. We tell you what\'s next.', 'visual' => 'Two taps on her phone, counted with a nod each; the phone buzzes back and she gives a thumbs up.'],
                ['from' => 23, 'to' => 30, 'voice' => 'So go on, try it. blessluxe dot com.', 'visual' => 'She tries the next size — it fits perfectly. She pops the collar and points at the mirror, then at the camera.'],
            ],
            'cta' => 'blessluxe.com/help/returns',
            'caption' => "What if it doesn’t fit? 👗\n\nYou have 30 days from payment to return it — unworn, tags on. Start it yourself from your account and we’ll let you know the outcome.\n\nblessluxe.com/help/returns\n\n#BLESSLUXE #EasyReturns #ZimbabweStyle",
        ],
        'bees' => [
            'title' => 'Earn Bees on every order',
            'goal' => 'Explain the loyalty points simply, so accounts sign up and come back.',
            'hook' => 'Your shopping should pay you back.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Your shopping should pay you back.', 'visual' => 'A friendly animated gold bee zooms straight at the lens and stops nose to nose with the camera, then spins and lands on a shopping bag.'],
                ['from' => 3, 'to' => 9, 'voice' => 'And here it actually does. They\'re called Bees.', 'visual' => 'A woman holding the bag laughs as more little gold bees circle it; she presents them to the camera like a magician.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Every order on a free account earns you some.', 'visual' => 'She taps her phone to check out; a gold honeycomb beside her fills up cell by cell.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Rate or review what you bought, earn more. Then spend them as money off.', 'visual' => 'She gives a big star-shaped gesture with her hand, more bees arrive; then the honeycomb empties as she pays again and she grins at the saving.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Start earning at blessluxe dot com.', 'visual' => 'She twirls in a new outfit while the first bee does a loop and flies off.'],
            ],
            'cta' => 'blessluxe.com/account/signup',
            'caption' => "Your orders pay you back 🐝\n\nWith a free BLESSLUXE account you earn Bees on every order, plus a few for rating and reviewing. Spend them at checkout as money off your next piece.\n\nblessluxe.com/account/signup\n\n#BLESSLUXE #Rewards #ZimbabweStyle",
        ],
        'free-account' => [
            'title' => 'Why make a free account?',
            'goal' => 'Turn guests into account holders, honestly — buying never needs one.',
            'hook' => 'You don\'t need an account here. But…',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'You don\'t need an account here. But…', 'visual' => 'A woman shrugs at the camera, phone in hand — then lifts one finger and leans in with a knowing smile.'],
                ['from' => 3, 'to' => 9, 'voice' => 'But with one, every single order earns you Bees.', 'visual' => 'Little gold bees swirl up around her phone as she taps; she watches them, pleased.'],
                ['from' => 9, 'to' => 15, 'voice' => 'And your orders and addresses all stay in one place.', 'visual' => 'She swipes through her phone with one easy thumb, relaxed on a sofa, nodding — everything where she left it.'],
                ['from' => 15, 'to' => 23, 'voice' => 'And if a series doesn\'t fill, your money returns as credit, ready to spend.', 'visual' => 'A gold glow pulses on her phone; she raises her eyebrows, pleasantly surprised, and shows the camera.'],
                ['from' => 23, 'to' => 30, 'voice' => 'It\'s free. Make yours at blessluxe dot com.', 'visual' => 'She taps once with a flourish and gives the camera a thumbs up.'],
            ],
            'cta' => 'blessluxe.com/account/signup',
            'caption' => "No account needed to shop — but here’s why you’ll want one:\n🐝 Bees on every order\n📦 Every order and its tracking in one place\n🏠 Saved addresses\n💳 Series money back straight to your credit\n✨ LUXE remembers your size\n\nFree at blessluxe.com/account/signup\n\n#BLESSLUXE #ZimbabweStyle",
        ],
        'fitting-room' => [
            'title' => 'The Fitting Room: see it on you first',
            'goal' => 'Send unsure shoppers to the Fitting Room: their own photo, our pieces, before they buy.',
            'hook' => 'Will it actually look good on you?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Will it actually look good on you?', 'visual' => 'A woman holds a dress against herself at a mirror, squints, turns to the camera and pulls an unsure face.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Stop guessing. Just open the Fitting Room.', 'visual' => 'She tosses the dress onto a chair, grabs her phone and holds it up to the lens with a decisive look.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Add a photo of yourself, then pick a piece, or three.', 'visual' => 'She props the phone up, steps back and takes a full-length photo of herself; then three quick taps.'],
                ['from' => 15, 'to' => 23, 'voice' => 'AI puts it on you, in your photo or a setting you choose.', 'visual' => 'On the phone, her own picture now shows her in the dress; she swipes and the background becomes a studio, then a city street. Her jaw drops.'],
                ['from' => 23, 'to' => 30, 'voice' => 'See it before you buy. blessluxe dot com.', 'visual' => 'She runs to show a friend, both laughing; then she is wearing the real dress, turning once.'],
            ],
            'cta' => 'blessluxe.com/fitting-room',
            'caption' => "Not sure how it will look on you? 👗\n\nIn the BLESSLUXE Fitting Room you add your own photo, choose a piece — single or from a series — and AI shows it on you, in your photo or in a new setting. Each fitting is paid from your store credit, and your photos stay private to your account.\n\nIt shows the look, not the exact fit — check the sizes before you buy.\n\nblessluxe.com/fitting-room\n\n#BLESSLUXE #FittingRoom #VirtualTryOn #ZimbabweStyle #HarareFashion",
        ],
        // The Fitting Room sold as what people want from it: a striking picture of themselves. It says out loud that the
        // picture is made with AI — an AI picture passed off as a photograph is the one thing this advert must not sell.
        'fitting-room-photo' => [
            'title' => 'Your next great photo — from the Fitting Room',
            'goal' => 'Bring people to the Fitting Room for the picture itself: one photo of you, any piece, three settings — said honestly as made with AI — and the real piece one tap away.',
            'hook' => 'Need a stunning photo for Instagram?',
            'music' => 'a bright Afro-pop style instrumental from Southern Africa — clean guitar licks, a bouncing bassline, hand claps and soft marimba at an easy, feel-good tempo',
            'tight' => true,
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Need a stunning photo for Instagram?', 'visual' => 'Close on a woman scrolling her own plain photos with a sigh; she looks up into the lens, tilts her head and raises one eyebrow — an idea. Bright daylight, on the first beat of the music.'],
                ['from' => 3, 'to' => 9, 'voice' => 'No photographer, no studio, no new outfit. Just one photo of you.', 'visual' => 'Three quick cuts in time with the music — she waves away a big camera, a studio light, a pile of shopping bags — then props her phone on a shelf, steps back in her everyday clothes and takes one full-length photo of herself, smiling.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Open the BLESSLUXE Fitting Room and pick any piece.', 'visual' => 'Over her shoulder: her thumb flicks through a rail of elegant pieces on the phone — shown as soft gold and cream shapes — and stops with a decisive tap. She bites her lip, excited.'],
                ['from' => 15, 'to' => 23, 'voice' => 'AI dresses you in it: a studio, a city street, an evening out.', 'visual' => 'The pay-off, one beat each: the SAME woman, now in a stunning dress, in a clean cream photographer\'s studio; then on a quiet sunlit city pavement; then in a warm lamp-lit evening interior. Same face, same dress, three settings. She gasps, hand to her chest.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Still you, made with AI. Love the look? Order the real one.', 'visual' => 'She shows the phone to a friend and they both laugh; cut — she opens a parcel and lifts out the real dress, holds it against herself, then spins once in it and points down at the lens. Warm final pose, held to the last beat.'],
            ],
            'cta' => 'blessluxe.com/fitting-room',
            'caption' => "Your next great photo doesn’t need a photographer. 📸\n\nIn the BLESSLUXE Fitting Room:\n1️⃣ Add one photo of yourself — standing, facing the camera, in good light.\n2️⃣ Choose up to three pieces from the shop — single pieces or series.\n3️⃣ Pick the setting: your own photo, a studio, a city street or an evening out.\n\nAI puts the pieces on you in about twenty seconds. Save it, download it, or turn it into a short video. Your photos and fittings are private to your account, and a fitting is paid from your credit — nothing is charged if the picture can’t be made.\n\nThe picture is made with AI: it shows the look, not the exact fit, so check the sizes before you order the real one. For adults, with your own photo only.\n\nblessluxe.com/fitting-room\n\n#BLESSLUXE #FittingRoom #HarareFashion #ZimbabweStyle #OOTD",
        ],
        'fitting-video' => [
            'title' => 'Turn your fitting into a video',
            'goal' => 'Show that a fitting can become a short video of the shopper in the outfit.',
            'hook' => 'Photos are nice. Watch this move.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Photos are nice. Watch this move.', 'visual' => 'A woman shows the camera a still picture of herself in an elegant outfit on her phone — then the picture comes alive and turns. She gasps.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Any fitting can become a five-second video of you.', 'visual' => 'Close on the phone: she, in the outfit, turns slowly, fabric swaying. She watches with a hand over her mouth.'],
                ['from' => 9, 'to' => 15, 'voice' => 'You pick: a turn, a little walk, or poses.', 'visual' => 'Three quick clips: a slow turn, a few steps toward the camera, a change of pose. She taps one with a flourish.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Then choose who makes it. Each one shows its price before you start.', 'visual' => 'She weighs two options with her hands like a scale, nods at one, and presses firmly.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Save it. Share it. blessluxe dot com.', 'visual' => 'She sends it to a friend, who answers with a heart; she laughs and spins once, copying her own video.'],
            ],
            'cta' => 'blessluxe.com/fitting-room',
            'caption' => "Your fitting, moving. 🎬\n\nIn the BLESSLUXE Fitting Room, any fitting can become a short video of you in the outfit — a slow turn, a few steps or a change of pose. You choose how it is made and see the price before you pay, from your store credit. Made by AI, so small details can differ.\n\nblessluxe.com/fitting-room\n\n#BLESSLUXE #FittingRoom #VirtualTryOn #ZimbabweStyle",
        ],
        'collection-reference' => [
            'title' => 'Your collection reference',
            'goal' => 'Teach buyers who collect a piece in person to give the reference only once they hold the piece.',
            'hook' => 'Collecting in person? Remember one rule.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Collecting in person? Remember one rule.', 'visual' => 'A woman walking down a street stops dead, turns to the camera and holds one finger right up to the lens.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Every order has a six-digit collection reference.', 'visual' => 'She taps her phone and holds it against her chest so nobody can see the screen, with a secretive smile.'],
                ['from' => 9, 'to' => 15, 'voice' => 'You\'ll find it on your order page and your receipt.', 'visual' => 'She points at the phone twice, quick and clear, still keeping it turned away.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Check the piece first. Give the number only when it\'s in your hands.', 'visual' => 'She meets someone holding a garment bag, opens it, feels the fabric and nods — and only then reads from her phone to them.'],
                ['from' => 23, 'to' => 30, 'voice' => 'That number says you\'ve got it. blessluxe dot com.', 'visual' => 'She walks off with the bag over her shoulder and gives the camera a wink.'],
            ],
            'cta' => 'blessluxe.com/account',
            'caption' => "Collecting a piece in person? One rule. ☝️\n\nSome orders show a six-digit collection reference on your order page and receipt. Give it only when the piece is in your hands — never before, and never over the phone. It is how BLESSLUXE knows you received it.\n\nblessluxe.com\n\n#BLESSLUXE #ShopSafe #ZimbabweStyle #HarareFashion",
        ],
        'affiliate-own' => [
            'title' => 'Affiliates: sell your own stock',
            'goal' => 'Tell affiliates (and people who could be one) they can list their own pieces and series in their shop.',
            'hook' => 'Got clothes to sell, but no shop?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Got clothes to sell, but no shop?', 'visual' => 'A woman throws open a wardrobe packed with stock, turns to the camera and spreads her arms — look at all this.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Then use ours. Affiliates list their own pieces and series.', 'visual' => 'She pulls a dress off the rail, hangs it on a door and photographs it with her phone, moving fast.'],
                ['from' => 9, 'to' => 15, 'voice' => 'Photos, price, sizes. Honestly, it takes minutes.', 'visual' => 'Three quick taps counted on her fingers; she dusts off her hands, pleased with herself.'],
                ['from' => 15, 'to' => 23, 'voice' => 'We take the payment at our checkout. The whole price is paid to you.', 'visual' => 'A buyer pays on a phone; she hands over a garment bag with a smile, and a warm gold glow rises around her.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Apply at blessluxe dot com, slash affiliate.', 'visual' => 'She hangs a small open sign on the rail and points at the camera.'],
            ],
            'cta' => 'blessluxe.com/affiliate',
            'caption' => "Got your own stock? Sell it in your BLESSLUXE shop. 💛\n\nAffiliates can list their own pieces and series beside ours. BLESSLUXE takes the payment and looks after the buyer; the whole price of your piece is paid out to you — on payment for an import, or when you enter the buyer’s collection reference for a piece already in Zimbabwe.\n\nApply: blessluxe.com/affiliate\n\n#BLESSLUXE #Affiliate #SellOnline #ZimbabweStyle",
        ],
        // For affiliates: a supplier's post forwarded to the bot (Telegram) or to our number (WhatsApp) becomes a draft of
        // their own piece. Describes a feature that ships off — make the video once own pieces are switched on. The
        // step-by-step version, with pictures, is docs/tutorials/forward-to-draft.
        'affiliate-forward' => [
            'title' => 'Affiliates: list a piece by forwarding a post',
            'goal' => 'Show affiliates that a supplier\'s post forwarded on Telegram or WhatsApp becomes a draft listing they check and publish.',
            'hook' => 'Still typing every listing by hand?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Still typing every listing by hand?', 'visual' => 'A woman at a table, thumbs flying over her phone, a rail of clothes behind her. She stops, drops her shoulders and looks up into the camera — tired of it.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Look, your supplier already posted it. Just forward that post to us.', 'visual' => 'She holds the phone up, presses and holds on a post, and flicks it away with one finger like passing a card across a table. A relieved grin.'],
                ['from' => 9, 'to' => 15, 'voice' => 'On Telegram or on WhatsApp. The photos, the price, the sizes.', 'visual' => 'Three quick beats counted on her fingers as she nods along; she sets the phone down and picks up her tea.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Our AI reads it and saves a draft. You check it, then you publish.', 'visual' => 'Her phone buzzes. She picks it up, reads, raises her eyebrows — impressed — then taps once, firmly, and a warm gold glow rises from the screen.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Link your phone in your dashboard, under My pieces.', 'visual' => 'She hangs the dress from the post on the front of the rail, turns to the camera and points down at it, smiling.'],
            ],
            'cta' => 'blessluxe.com/affiliate',
            'caption' => "Affiliates: stop typing listings. 📲\n\nYour supplier already posted the piece — forward that post to us, on Telegram or on WhatsApp. Our AI reads the photos, the price and the sizes and saves a draft in your dashboard, under My pieces → Drafts. Nothing goes on sale until you have checked it and pressed publish. Each post read costs a few cents from your AI credit.\n\nLink your phone once: your dashboard → My pieces.\n\nblessluxe.com/affiliate\n\n#BLESSLUXE #Affiliate #SellOnline #ZimbabweStyle",
        ],
        // The whole shop in thirty seconds: the new website, why paying is safe, what a series saves you, the Telegram
        // channel. Written to be FULL — a line in every scene, no dead air (`tight`) — over an amapiano-style bed (`music`:
        // a genre, never a song). Made for Seedance's single 30-second pass; it also fits the three-part way.
        'meet-blessluxe' => [
            'title' => 'Meet BLESSLUXE — the whole shop in 30 seconds',
            'goal' => 'Launch advert: the new website, why paying here is safe, what a series does for you, and the Telegram channel — full, fast, no dead air.',
            'hook' => 'Stop paying strangers for your clothes.',
            'music' => 'a warm amapiano-style instrumental from Southern Africa — a deep log-drum bassline, soft shakers and bright, jazzy piano chords at a relaxed dance tempo',
            'tight' => true,
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'Stop paying strangers for your clothes.', 'visual' => 'On the beat: a woman\'s thumb hovers over "send" on a phone payment. Her other hand snaps up, palm to the lens — stop. She looks straight into the camera, one eyebrow up, half a smile. Sunlit street, bright colours.'],
                ['from' => 3, 'to' => 9, 'voice' => 'BLESSLUXE dot com is here. Suits, dresses and children\'s wear in one place.', 'visual' => 'Fast cuts in time with the music: she walks into a bright boutique; a sharp checked suit, a flowing dress and a child\'s outfit swing past the lens on a rail one after another; she catches the dress and holds it against herself, delighted.'],
                ['from' => 9, 'to' => 15, 'voice' => 'You pay the shop, by EcoCash or card.', 'visual' => 'She taps her phone once with confidence and holds it up beside her face, nodding; cut to a neatly wrapped parcel being handed across a counter into her hands. She hugs it and laughs.'],
                ['from' => 15, 'to' => 23, 'voice' => 'In a series you hold your size and pay nothing until the supplier confirms.', 'visual' => 'A rail of one dress in several sizes; with each tap of her phone one hanger lights up gold, one after another, quick. She pockets the phone with a relaxed shrug and a smile — nothing paid — then the whole rail glows and is packed into one large box.'],
                ['from' => 23, 'to' => 30, 'voice' => 'New series land on our Telegram channel. Join us there.', 'visual' => 'She turns her phone to the lens — a soft glowing feed with a paper-plane mark — then, wearing the dress now, spins once in the sunshine and points down at the camera, laughing. Warm final pose, held to the last beat of the music.'],
            ],
            'cta' => 'blessluxe.com · t.me/blessluxe_series',
            'caption' => "Your new fashion shop is open. 🇿🇼\n\nBLESSLUXE — suits, dresses and children’s wear in one place, at blessluxe.com.\n\n✔ You pay the shop, never a stranger — by EcoCash or card.\n✔ In a series you hold your size for nothing. Nobody pays until every size is taken and we’ve confirmed the run with the supplier.\n✔ Every new series is posted on our Telegram channel, with the sizes still open.\n\nShop: blessluxe.com\nJoin: t.me/blessluxe_series\n\n#BLESSLUXE #HarareFashion #ZimbabweStyle #Amapiano #ShopZimbabwe",
        ],
        'telegram-channel' => [
            'title' => 'Join our Telegram channel',
            'goal' => 'Get people to join the Telegram channel: every series is posted there with its price and the sizes still open, and one tap holds a size.',
            'hook' => 'You keep missing the good ones.',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'You keep missing the good ones.', 'visual' => 'Extreme close-up: a woman scrolling her phone fast, then she freezes, looks up into the lens and shakes her head slowly, half smiling. A hanger with a beautiful dress swings into frame beside her face.'],
                ['from' => 3, 'to' => 9, 'voice' => 'The best pieces come in, every size gets taken, and you hear afterwards.', 'visual' => 'Quick cuts: a rail of one dress in several sizes; hands lift them away one by one until a single empty hanger is left swinging. She watches it, mouth open, then looks back at the camera.'],
                ['from' => 9, 'to' => 15, 'voice' => 'So we opened a Telegram channel.', 'visual' => 'She turns her phone to the lens: a clean channel feed, the paper-plane mark glowing softly, a post with a dress photo sliding up. Bright daylight, the mood lifts.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Every new series goes up there, with its price and the sizes still open.', 'visual' => 'Over her shoulder, the phone: one post with a photo, a price, and a short list of sizes — some marked with a green dot, some amber. She runs her thumb down the list and nods.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Tap, hold your size, pay nothing yet. Join us on Telegram.', 'visual' => 'Her thumb taps a gold button under the post; she grins, holds the dress up against herself and points down at the lens. Warm final pose.'],
            ],
            'cta' => 't.me/blessluxe_series',
            'caption' => "Tired of hearing about a piece after every size is gone? 😅\n\nJoin our Telegram channel. Every new series is posted there — the photo, the price, and which sizes are still open. Tap the post to hold your size: holding costs nothing, and nobody pays until every size is taken and we’ve confirmed the run with the supplier.\n\nJoin here: t.me/blessluxe_series\n\n#BLESSLUXE #HarareFashion #ZimbabweStyle #Telegram #GroupBuy",
        ],
        'affiliate' => [
            'title' => 'Earn as a BLESSLUXE affiliate',
            'goal' => 'Recruit people with a following to sell through their own link.',
            'hook' => 'People keep asking where you got it?',
            'scenes' => [
                ['from' => 0, 'to' => 3, 'voice' => 'People keep asking where you got it?', 'visual' => 'At a café, two friends lean in and point at a stylish woman\'s outfit. She turns to the camera with a slow, knowing smile.'],
                ['from' => 3, 'to' => 9, 'voice' => 'Next time, just send them your own link.', 'visual' => 'She lifts her phone and taps send with one finger, eyes on the camera, playful.'],
                ['from' => 9, 'to' => 15, 'voice' => 'As an affiliate you get a shop you style your way.', 'visual' => 'She swipes through her phone choosing outfits and colours, nodding like a designer at work.'],
                ['from' => 15, 'to' => 23, 'voice' => 'Every sale through it earns you a share of the profit. Watch it grow.', 'visual' => 'Her phone buzzes, then again, each time with a small gold glow; she shows it to her friends, who cheer.'],
                ['from' => 23, 'to' => 30, 'voice' => 'Apply at blessluxe dot com, slash affiliate.', 'visual' => 'She raises her glass to the camera, confident.'],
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
