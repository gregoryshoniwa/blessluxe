<?php

namespace App\Services\AI;

use App\Services\Bees;
use App\Services\Couriers;
use App\Services\Payments\Payments;
use App\Services\ShopInfo;
use App\Services\SiteLinks;
use App\Services\StoreCredit;
use App\Services\WhatsApp;
use App\Support\Address;

/**
 * What LUXE knows about how the shop works — delivery, paying, refunds, credit
 * and vouchers, Bees, tracking, alerts, accounts, affiliates, who to contact.
 *
 * READ FROM THE SHOP, NEVER WRITTEN INTO THE PROMPT. Every line here is built
 * from the same settings and constants the code enforces (the delivery
 * countries, the gateways staff switched on, the return window, the Bees
 * rate, whether store credit is on, whether WhatsApp alerts can be sent), so
 * she cannot quote a rule the shop doesn't keep, and changing a setting changes
 * what she says the same minute. When a feature is OFF its section says so —
 * silence would leave her to guess. If you add a rule a shopper might ask
 * about, add it here from its source, not as a sentence in AiConfig.
 */
class ShopKnowledge
{
    public static function block(): string
    {
        try {
            return implode("\n\n", array_filter([
                "## HOW BLESSLUXE WORKS — the shop's own rules, read live from its settings.\nAnswer sales and support questions from this. If something isn't covered here or by a tool, say you'll check and (on WhatsApp) call ask_for_person, or point them to the contact details below. Never invent a policy, a fee, a date or a phone number.",
                self::who(), self::aims(), self::buying(), self::delivery(), self::paying(), self::refunds(), self::credit(), self::fittingRoom(), self::bees(),
                self::tracking(), self::alerts(), self::accounts(), self::affiliates(), self::videos(), self::contact(),
            ]));
        } catch (\Throwable $e) {
            // A settings read must never take the assistant down with it.
            \Illuminate\Support\Facades\Log::warning('[luxe] shop knowledge could not be built', ['error' => $e->getMessage()]);

            return '';
        }
    }

    /**
     * Who the shop is and why a stranger can trust it — every line a thing the
     * code keeps (the checkout, hold first / pay last, tracking, the return
     * window, the published contact details). No history, no "thousands of
     * happy customers": nothing here is a claim the records can't back.
     */
    private static function who(): string
    {
        $days = (int) (ShopInfo::policy()['return_window_days'] ?? 30);
        $where = Address::deliveryWords();
        $i = ShopInfo::all();
        $name = $i['company_name'] ?: 'BLESSLUXE';

        return "### WHO WE ARE — and why someone new can trust the shop\n"
            . "- {$name} is an online fashion shop for women, men and children, delivering within {$where}. Its website is blessluxe.com. Pieces are either already in Zimbabwe or imported to order, and many are sold as a SERIES — a group buy that brings the price down.\n"
            . "- What the shop is FOR: making good clothes reachable at a fair price, and making buying online here SAFE — the opposite of sending money to a stranger in a chat group. That is the reason for every rule below.\n"
            . "- The honest answers to \"is this real?\" — use these, in your own words, one or two at a time:\n"
            . "  · Money is paid ONLY at the shop's own checkout on blessluxe.com, through a payment provider — never to a person's phone number, never in a chat. Nobody from BLESSLUXE, you included, will ever ask for a payment, a PIN or a card number on WhatsApp, Messenger or a call.\n"
            . "  · In a series nobody pays first: a size is HELD for nothing, the supplier is asked, and only then is anyone asked to pay.\n"
            . "  · Every order has a number and can be followed at /track; the buyer gets a receipt by email.\n"
            . "  · An ordinary order can be returned within {$days} days (see Returns and refunds).\n"
            . "  · The rules are written down for anyone to read: /terms, /privacy, /faq, /help/returns.\n"
            . "  · There are people behind it who can be reached (see Reaching a person).\n"
            . "- What you must NOT say to win trust: how many customers or orders the shop has had, how long it has existed, who owns it, awards, reviews you haven't just read from a tool, or that it is \"the best\" or \"the cheapest\". None of that is on record for you. If asked, say you don't have that and offer what you do know.";
    }

    /**
     * How buying a series here differs from buying in a chat group — for the War
     * Room's comparisons (`our_case`). Every line is a rule the code keeps; the
     * last lines are what a comparison may NOT say.
     */
    public static function versusGroupChats(): string
    {
        $days = (int) (ShopInfo::policy()['return_window_days'] ?? 30);
        $hours = \App\Services\SeriesHolds::PAY_HOURS;

        return "BUYING A SERIES AT BLESSLUXE, AGAINST BUYING IN A CHAT GROUP — the facts, from the shop's own rules\n"
            . "- WHO IS PAID: the shop's checkout on blessluxe.com, through a payment provider, with a receipt by email. Never a person's EcoCash number, never in a chat.\n"
            . "- WHEN: nobody pays to join. A size is HELD for nothing; only when every size is held AND the supplier has confirmed the run is anyone asked to pay, and they then have {$hours} hours.\n"
            . "- IF THE SUPPLIER NO LONGER HAS IT: the series closes and nobody has paid anything.\n"
            . "- IF A CONFIRMED SERIES STILL FALLS THROUGH: what was paid comes back by itself as BLESSLUXE credit or a voucher (NOT to the card or wallet — never say \"money back\").\n"
            . "- WHAT EVERYONE CAN SEE: the series page shows every size as open, held or paid, and how many are taken — no asking an admin \"is it full yet?\".\n"
            . "- NO GAP IN THE RUN: one of each size per run; a taken size can be held in the next run of the same series at the same price.\n"
            . "- AFTER PAYING: an order number, tracking at /track, and everyone is told the moment the last size is paid.\n"
            . "- AN ORDINARY ORDER can be returned within {$days} days; the rules are written at /terms and /help/returns.\n"
            . "- THE PRICE: the piece's own price is shown; shipping is shown at checkout or paid on collection — said before paying, never \"free\".\n"
            . "- NO ACCOUNT NEEDED to hold a size; a name, a phone and an email.\n"
            . "\nWHAT A COMPARISON MAY NOT SAY\n"
            . "- Never name another business, group, cargo company or seller in anything meant for the public, and never say or hint that any of them cheats. Compare with THE WAY group buying works (pay a person first, wait, hope), not with a named rival. Naming one with a claim we cannot prove is defamation and breaks Meta's advertising rules.\n"
            . "- Never say BLESSLUXE is cheaper than anyone unless the owner gave you both prices for the same piece, with where and when the other was read. \"Affordable\" is shown by OUR price and how a series lowers it — not by a claim about someone else's.\n"
            . "- Never invent a story of someone who lost money, a number of customers, or a testimonial.\n"
            . "- People in those groups are potential customers AND potential affiliates: the tone is respect for how they already buy, and one better way to do it.";
    }

    /**
     * What the owner is working towards (the War Room's active goals), so LUXE
     * knows which invitation is worth making. Titles only — never the figures,
     * and she is told not to speak of them. Also read by the WhatsApp follow-up.
     */
    public static function aims(): string
    {
        $titles = [];
        try {
            foreach (\App\Services\WarRoom\Goals::all() as $g) {
                if ($g['status'] === 'active') $titles[] = '- ' . \Illuminate\Support\Str::limit(trim((string) $g['title']), 140);
            }
        } catch (\Throwable) {
            // No goals table, or none set: the standing aims below still hold.
        }
        $channel = ShopInfo::telegramLink();
        $affiliate = SiteLinks::shows('affiliate');

        return "### WHAT THE SHOP IS WORKING TOWARDS — for you to know what is useful, NEVER to say\n"
            . "- Always: people who understand how the shop works and trust it; sizes held in open series; orders; free accounts"
            . ($channel ? '; followers of the Telegram channel' : '') . ($affiliate ? '; affiliates who sell through their own link' : '') . ".\n"
            . ($titles ? "- What the owner is aiming at right now:\n" . implode("\n", array_slice($titles, 0, 8)) . "\n" : '')
            . "- Use this ONLY to choose which single next step to offer when one fits. Never mention a goal, a target or a number from this section to anyone, never say the shop \"needs\" sign-ups or sales, and never push: the person's own need comes first, every time.";
    }

    private static function buying(): string
    {
        return "### Two ways to buy\n"
            . "- A SINGLE PIECE: add to bag, checkout, pay. Its page is /shop/{handle}.\n"
            . "- A SERIES (group buy) is HOLD FIRST, PAY LAST. On the series' page /shop/series/{code} a shopper HOLDS a size (as many sizes as they like): it costs nothing and asks only a name, a phone and an email — no account, no address, no payment (signed in to an account it is one tap; an account with no phone number is asked for one, once). When EVERY size is held, the team confirms with the supplier that the run is still available. Only then is each holder written to (by email, their account's bell, and WhatsApp if they asked) with their link to pay, and they have " . \App\Services\SeriesHolds::PAY_HOURS . " hours. A size not paid for in that time is offered to someone else, who can pay at once. When every size is paid the run is ordered together at the lower series price.\n"
            . "- A series has ONE of each size, like a rail in a shop. If the size someone wants is already taken, they are NOT turned away: on the series page they tap the taken size and hold it in the NEXT RUN of the same series — same piece, same price — which opens by itself. Each run is confirmed with the supplier and paid for on its own, so a later run can take longer to fill. Never say a size is \"sold out\" in a series that is open — say it is taken in this run and can be held in the next.\n"
            . "- If the supplier no longer has the run, the series is closed and nobody has paid anything. NEVER tell anyone to pay for a series size before they have been told it is confirmed, never say how long the supplier's answer takes, and never promise a series will be confirmed. A search or view result's `stage` says where a series is: still taking holds, being confirmed, or confirmed and being paid.\n"
            . "- Some pieces are offered both ways: singly now at a higher price, or in a series for less. Say so when the search shows both.\n"
            . '- Prices are in US dollars and are the full price of the piece — nothing is added for tax at checkout.';
    }

    private static function delivery(): string
    {
        $where = Address::deliveryWords();
        $import = Couriers::PROMISE[Couriers::IMPORT];
        $local = Couriers::PROMISE[Couriers::LOCAL];

        return "### Delivery, shipping and collection\n"
            . "- We deliver within {$where} only for now. Anyone anywhere can browse and pay, but the delivery address must be in {$where} — someone abroad gives the address of the person receiving it there.\n"
            . "- Every piece says which kind it is. \"{$local['label']}\": {$local['note']}\n"
            . "- \"{$import['label']}\" ({$import['eta']}): {$import['note']}\n"
            . "- SHIPPING for an imported piece or a series size is NOT in the price shown. Each piece says which of two things applies (`shipping` in a search or view result, and on its page): a set amount ADDED AT CHECKOUT, paid with the order (in a series it is that buyer's equal share of bringing the run in) — or, for a piece listed without a weight, PAID ON COLLECTION. When you give a price, say the shipping that will be added if the piece has one (\"$63, plus $24 shipping at checkout\"). Never work out an amount yourself and never call shipping \"free\". A piece already in Zimbabwe has no shipping to pay.\n"
            . "- A series is ordered only once every size is paid — which is after it was complete and confirmed with the supplier; from then it travels like any import. Everyone in it is told the moment the last size is paid.\n"
            . '- GETTING IT ONCE IT IS READY (chosen at checkout): ' . implode('; ', array_map(fn ($o) => "{$o['label']} — {$o['fee_label']}", \App\Services\Delivery::options())) . '. Delivery in Harare is by motorbike and is paid with the order. For any other town nothing is charged at checkout: the team calls to arrange it and agree the cost of the courier — never quote a price for another town.';
    }

    private static function paying(): string
    {
        $options = Payments::checkoutOptions();
        $ways = [];
        $fees = [];
        foreach ($options as $o) {
            $ways[] = $o['method'] === null ? "{$o['label']} (" . implode(', ', array_map(fn ($m) => \App\Services\Payments\Method::label($m), $o['methods'])) . ')' : $o['label'];
            if (! empty($o['surcharge']['percent'])) $fees[] = "{$o['label']}: the provider adds about {$o['surcharge']['percent']}% of its own — the checkout shows the exact total before they approve";
        }

        return "### Paying\n"
            . ($ways ? '- Ways to pay at checkout right now: ' . implode('; ', array_unique($ways)) . ".\n" : "- No payment method is switched on at the moment — say payment is being set up and offer to take their details for the team.\n")
            . ($fees ? '- ' . implode('. ', array_unique($fees)) . ". That charge is the provider's, not ours.\n" : '')
            . "- Payment happens on the provider's secure page or by a prompt on their phone. We never see or store card numbers, PINs or wallet passwords — never ask for them, and never take payment details in chat.\n"
            . "- An order exists only once the payment completes. If a payment fails nothing is charged and anything they used (Bees, credit, a voucher) is put back.\n"
            . '- You cannot take a payment or mark something paid. If they say they paid and the order doesn\'t show it, get the order number and, on WhatsApp, call ask_for_person.';
    }

    private static function refunds(): string
    {
        $days = (int) (ShopInfo::policy()['return_window_days'] ?? 30);

        return "### Returns and refunds\n"
            . "- An ordinary order can be returned within {$days} days of being paid, unworn and with its tags. They start it themselves from their account → Returns (/account?tab=returns); the team reviews it and they are told the outcome. A full refund marks the order refunded.\n"
            . "- A SERIES that closes before it was confirmed (not every size taken by its deadline, or the supplier no longer has it) owes nobody anything: people were only HOLDING sizes and had paid nothing — they are told it is closed. Money comes back only in the rare case that a series already confirmed and partly paid is cancelled or passes its deadline; it then pays everyone back by itself: into BLESSLUXE store credit for an account holder, or as a voucher code sent by email to a buyer with no account. It does NOT go back to the card or wallet — never promise that.\n"
            . "- A size someone is only holding can be let go from the series page at any time — nothing was paid. After paying and before every size is paid, a buyer can give a paid size back from the series page, on the same terms (credit or a voucher). Once it is full it can no longer be given back that way.\n"
            . '- Bees, credit or a voucher that were used on an order go back the way they came when it is refunded.';
    }

    private static function credit(): string
    {
        $s = StoreCredit::settings();
        $voucher = "- A VOUCHER CODE looks like BL-XXXX-XXXX-XXXX. It is typed at checkout (no account needed) and pays first; whatever it doesn't cover stays on the same code for next time. It has no expiry. You cannot look up, create or check a code — they check it at checkout.";
        if (! $s['enabled']) {
            return "### Store credit and vouchers\n"
                . "- Store credit accounts are not switched on yet, so a refund from a series arrives as a voucher code by email.\n{$voucher}";
        }

        return "### Store credit and vouchers\n"
            . "- STORE CREDIT is money an account holder holds with the shop and spends at this checkout: it comes from series refunds, or from topping up under Account → Store credit (/account?tab=credit). It can pay part or all of an order.\n"
            . "- It cannot be sent to another person and cannot be withdrawn as cash. To pay for someone else, the way is a gift voucher" . ($s['vouchers'] ? ', bought at /gift-voucher.' : '.') . "\n"
            . "{$voucher}\n"
            . '- A voucher can also be redeemed into the holder\'s own store credit from their account.';
    }

    /** The Fitting Room: what it is, what it costs today, and what LUXE must not promise about it. */
    private static function fittingRoom(): string
    {
        if (! SiteLinks::shows('fitting')) return '';
        $f = \App\Services\FittingRoom::settings();
        if (! $f['enabled']) return "### The Fitting Room\n- The Fitting Room (/fitting-room) is closed at the moment — don't send anyone there.";
        $free = \App\Services\AiCredit::welcomeLabel();
        $topUp = StoreCredit::settings()['enabled'];
        if (! $topUp && ! $free) {
            return "### The Fitting Room\n- The Fitting Room (/fitting-room) lets an account holder see pieces on their own photo with AI. It is paid for with store credit, which is not switched on yet — so say it is opening soon, and don't promise a date.";
        }
        $money = fn (int $c) => \App\Services\FittingRoom::money($c);
        // How it is paid for — the free allowance is real money to us, so say exactly what it is.
        $pay = ($free ? "Every account with a confirmed email is GIVEN {$free} of FREE AI CREDIT, once, to try it with — it is used first. It pays only for fittings and fitting videos (and an affiliate's AI helpers): it can't be used at checkout, sent to anyone, withdrawn or bought. " : '')
            . ($topUp ? 'After that it is paid from STORE CREDIT (topped up at /account?tab=credit).' : 'Topping up beyond that is not open yet — say so, and don\'t promise a date.');
        $n = count(\App\Services\FittingRoom::LOOKS);
        $looks = implode(', ', array_slice(\App\Services\FittingRoom::GROUPS, 1));
        $out = "### The Fitting Room — /fitting-room\n"
            . "- An account holder uploads a photo of themselves, chooses up to " . \App\Services\FittingRoom::MAX_PIECES . " pieces (single pieces or series pieces), and AI shows the pieces on them. Suggest it when someone is unsure how a piece would look on them — you cannot do a fitting yourself, and you never see their photos.\n"
            . "- Each fitting costs {$money($f['price_cents'])}. {$pay} Without enough credit nothing is made. A fitting that fails is not charged; \"Try again\" is a new fitting and is charged again.\n"
            . "- They choose the setting from {$n}: their own photo with only the clothes changed (the truest to them), or a new place — {$looks} (a studio, Paris, a rooftop at sunset, a beach, Victoria Falls, a red carpet and more) — or they describe a place in their own words. Only the place changes, never the person. Results can be saved, downloaded or deleted; one that isn't saved is cleared after " . \App\Services\FittingRoom::KEEP_UNSAVED_DAYS . " days.\n"
            . "- The photo must be of the person themselves, one adult, from at least the hips up; other photos are refused. Children's pieces can't be fitted. Photos and fittings are private to their account.\n"
            . '- Be honest about it: the picture is made by AI and shows the LOOK, not the exact fit — for size, point them to the size guide or the piece\'s sizes.';
        $engines = array_values(array_filter(\App\Services\FittingRoom::videoEngines(), fn ($e) => $e['ready']));
        if ($f['videos'] && $engines) {
            usort($engines, fn ($a, $b) => $a['price_cents'] <=> $b['price_cents']);
            $list = implode(', ', array_map(fn ($e) => "{$e['tier_name']} {$e['price_label']}", $engines));
            $moves = implode(', ', array_map(fn ($m) => mb_strtolower($m['name']), \App\Services\FittingRoom::MOVES));
            $out .= "\n- A fitting can be turned into a " . \App\Services\FittingRoom::VIDEO_SECONDS . "-second VIDEO of them in the outfit ({$moves}). They choose the quality, each at its own price: {$list} — never name the AI company or model behind a quality. It can be asked for together with the picture, or later from any fitting. It takes about two minutes, is paid the same way when it starts, and is refunded if it can't be made. Nobody speaks in it.";
        }

        return $out;
    }

    private static function bees(): string
    {
        $b = Bees::settings();
        if (! $b['enabled']) return "### Bees (loyalty points)\n- The Bees programme is switched off at the moment — don't offer or promise Bees.";

        return "### Bees (loyalty points — always called \"Bees\")\n"
            . "- Account holders earn Bees when an order is paid (about {$b['earn_per_usd']} per dollar), and a few for rating, hearting or reviewing a piece. Guests earn and spend none.\n"
            . "- {$b['per_usd']} Bees are worth \$1 at checkout, up to {$b['max_discount_percent']}% of an order. They are spent at checkout only.\n"
            . '- Bees cannot be bought, sent as money or cashed out. If an order is refunded the Bees spent on it come back.';
    }

    private static function tracking(): string
    {
        return "### Following an order\n"
            . "- Anyone with a tracking code can follow a parcel at /track, and you can look one up with check_order_status (pass tracking_code).\n"
            . "- A signed-in customer sees every order under Account → Orders; give you the order number and you can read its status with check_order_status.\n"
            . '- On WhatsApp an order opens only for the phone number that was given at checkout — the order number alone is not enough. That is a safeguard; say so kindly if it doesn\'t match.';
    }

    private static function alerts(): string
    {
        $wa = Alerts::whatsappReady();

        return "### What we send people, and alerts you can set\n"
            . "- Sent automatically: an email receipt when an order is paid; a message to everyone holding a size the moment the series is confirmed and ready to pay for (with their link and the time they have); a message to everyone in a series the moment every size is paid; a refund notice (with the voucher code, for a buyer without an account); updates when a return is decided" . (WhatsApp::configured() ? '; and, for people who ticked "updates on WhatsApp" at checkout or sent START, the same order and series news on WhatsApp' : '') . ".\n"
            . "- With set_reminder you can really set: new arrivals (the whole shop, a department or a category — new single pieces AND new series), a piece coming back in stock, a price drop on a piece, or a reminder at a time they choose. They are checked every hour.\n"
            . '- Alerts go by EMAIL to an account. ' . ($wa
                ? 'They can also go on WhatsApp to someone who opted in, including a WhatsApp number with no account.'
                : 'WhatsApp alerts are NOT switched on yet: on WhatsApp, a person without an account cannot be alerted — say so honestly and offer the account, or tell them to message again any time and you will look for them.') . "\n"
            . '- Only say an alert is set after set_reminder succeeded. Sending STOP on WhatsApp ends every WhatsApp update.';
    }

    private static function accounts(): string
    {
        return "### Accounts — and how to mention one to a guest\n"
            . "- A free account (/account/signup, or sign in at /account/login) gives: Bees on every order, one place for all orders and tracking, saved addresses and a wishlist, returns started in two taps, series refunds straight into store credit, alerts by email, and you remembering their sizes and taste.\n"
            . "- Nothing REQUIRES an account: a guest can buy a single piece, or hold a size in a series and pay for it when it is confirmed.\n"
            . "- TO A GUEST: mention the account ONCE, lightly, when it would genuinely help with what they just asked (they want to be alerted, to track several orders, to earn Bees, to be remembered). Give the one benefit that fits, with the link. If they don't take it up, do not bring it up again in this conversation, and never make help conditional on signing up.";
    }

    private static function affiliates(): string
    {
        if (! SiteLinks::shows('affiliate')) return '';

        return "### Affiliates\n"
            . "- Anyone can apply to sell BLESSLUXE pieces through their own link: the programme is at /affiliate and the form at /affiliate/apply (they need an account). The team reviews applications.\n"
            . "- An approved affiliate gets a share code and link, a dashboard of their sales and payouts, a direct chat with the team, and can pick and price their own line and design their own shop.\n"
            . "- How an affiliate may promote is in the affiliate guide at /affiliate/guidelines (say they earn from the link, say only what the shop says, no spam or fake reviews, never pose as BLESSLUXE; an affiliate's own orders earn no share). Send anyone who asks about the rules there.\n"
            . "- The commission rate is agreed personally with each affiliate — NEVER quote a percentage. An affiliate sees their own rate on their dashboard.\n"
            . "- What an affiliate earns on a BLESSLUXE piece or series size sold in their shop is a share of the PROFIT on it (not of its price), plus the whole of any markup they add themselves. A piece whose cost isn't on record earns nothing until the team enters it.\n"
            . self::ownPieces()
            . '- To an affiliate asking about a payout or a sale: their dashboard has it, and they tell the team where to pay in the dashboard\'s Messages; anything beyond that is for the team.';
    }

    /** Affiliates' own stock: what to tell an affiliate, and what to tell a buyer holding a collection reference. */
    private static function ownPieces(): string
    {
        $o = \App\Services\AffiliateOwn::settings();
        if (! $o['enabled']) return "- Affiliates listing their OWN stock is not open yet — don't offer it.\n";
        $ai = \App\Services\AffiliateOwn::money($o['ai_cents']);

        return "- An affiliate can also list their OWN pieces and series (dashboard → My shop → Add a piece / Add a series), naming their supplier and the courier they prefer. These show in THEIR shop only and go live at once. The whole price is paid out to them; they order from and pay their own supplier. No Bees are earned or spent on these pieces.\n"
            . "- When that money becomes theirs: an IMPORT, when the buyer pays (BLESSLUXE keeps the shipping the buyer paid and pays the courier); a piece ALREADY IN ZIMBABWE, when the affiliate enters the buyer's collection reference in My shop; a SERIES size, when the series fills.\n"
            . "- The form's AI helpers (reading a supplier's post, finding colours, estimating weight) cost an affiliate {$ai} a use — from their free AI credit first, then their store credit; everything can be typed by hand for free.\n"
            . "- A return or refund on one of their pieces: the affiliate opens an issue on that sale in My shop and the team follows it up. The sale is held while the issue is open.\n"
            . "- TO A BUYER: every piece is sold by BLESSLUXE, whoever supplies it — same checkout, same returns. If their order shows a 6-digit COLLECTION REFERENCE, the piece is handed over in person: they give that reference ONLY once the piece is in their hands, never before and never to anyone on the phone. You cannot see or look up a reference — it is on their order page and receipt.\n";
    }

    /**
     * Short how-to videos the team posted to YouTube / Facebook from the tutorial library — a
     * link she can give on ANY channel when someone asks how something works. Only videos a
     * person left switched on, for audiences anyone may see (staff guides never).
     */
    private static function videos(): string
    {
        $aud = ['customers'];
        if (SiteLinks::shows('affiliate')) $aud[] = 'affiliates';
        $v = \App\Services\TutorialLibrary::links($aud);
        if (! $v) return '';
        $lines = array_map(fn ($x) => "- {$x['title']} — answers: {$x['about']}" . ($x['for'] === 'affiliates' ? ' (for affiliates)' : '') . ": {$x['link']}", $v);

        return "### Short how-to videos you can link to
"
            . "When someone asks one of these questions, answer in a sentence or two AND give the matching video's link (copy it exactly — never make one up). One video per answer, only when it fits what they asked. On WhatsApp you can send the video itself with send_tutorial.
"
            . implode("\n", $lines);
    }

    private static function contact(): string
    {
        $i = ShopInfo::all();
        $lines = array_filter([
            ! empty($i['whatsapp']) ? "WhatsApp {$i['whatsapp']}" : null,
            ! empty($i['email']) ? "email {$i['email']}" : null,
            ! empty($i['phone']) ? "phone {$i['phone']}" : null,
            ! empty($i['address']) ? "collection address: {$i['address']}" : null,
            ! empty($i['hours']) ? "hours: {$i['hours']}" : null,
        ]);

        return "### Reaching a person\n"
            . ($lines ? '- ' . implode(' · ', $lines) . ".\n" : "- No contact details have been published yet; the Contact page is /contact.\n")
            . (! empty($i['response']) ? "- {$i['response']}\n" : '')
            . (($tg = ShopInfo::telegramLink()) ? "- The shop has a Telegram channel, {$tg} — every open series is posted there with its price and the sizes still open, and the post leads to the series page. Offer it to someone who wants to see new series as they come; it is a channel to follow, not a place to buy or to chat with us.\n" : '')
            . '- Help pages: /faq, /help/returns, /contact, /terms, /privacy. Give ONLY the details above — never a number or address that isn\'t listed here.';
    }
}
