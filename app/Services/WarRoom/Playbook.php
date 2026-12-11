<?php

namespace App\Services\WarRoom;

/**
 * The market brief the War Room starts with: what the research of 11 December
 * 2026 found about how fashion sellers grow and convert on social media, and
 * what that means for a shop with few followers and no sales yet. The owner can
 * rewrite it on the page (settings key `war_room.brief`); marketing, PR and the
 * analyst are handed it as their `market` desk.
 *
 * Where a figure comes from another country or is an estimate, it says so —
 * the staff are told to repeat that caution, not to quote it as Zimbabwe's.
 */
class Playbook
{
    public const DEFAULT = <<<'TXT'
MARKET BRIEF (researched 11 Dec 2026 — the owner can edit this)

WHERE WE STAND
- The shop has almost no sales and few followers yet. Most of the range is series (group buys); nearly all single pieces are men's suits. A wall of empty series reads as an empty room.
- Our handles differ on every platform (bless_luxe, Bless-Luxe, blessluxeconnect) — one name everywhere is easier to find and trust.
- Many imported pieces say "shipping paid on collection" with no amount; a stated amount builds more trust than a blank.
- Read from Meta on 11 Dec 2026: the Facebook Page had 7 followers and Instagram none, after about 46 posts — so posting more of the same is not the answer; getting the first real people in is.
- The site now promises that LUXE answers on WhatsApp at once and a person within the hour, 8 am–8 pm. In chat selling minutes matter: that promise has to be kept.
- The Instagram account shows a person's name, not the brand's, and has no bio or link. Only its owner can change that, in the Instagram app.

WHAT WORKS FOR FASHION SELLERS (evidence, with its limits)
- Big sellers (Shein, Fashion Nova) grew on VOLUME of real people wearing the clothes — thousands of small creators paid in product and commission — not on polished brand pictures.
- A small survey of Nigerian fashion founders named Instagram/WhatsApp as the top revenue channel; word of mouth was the biggest driver; buyers trusted real customer reviews and the product on real people most. (Small survey — directional.)
- Zimbabwe: Facebook reaches about 2.6 million people, Instagram about 680 thousand (DataReportal 2026). Facebook is the main paid channel. People buy in chat and pay by EcoCash; fear of being scammed is the main reason they don't pay up front.
- Click-to-WhatsApp adverts: no Zimbabwe benchmark exists. A South African agency reports that a reply delayed 10 minutes roughly halves conversion and that a specific pre-filled message beats the default. An ESTIMATE for Zimbabwe is $0.30–1.50 per conversation — to be tested with a small budget, never assumed.
- Posting times: no Zimbabwe data; global and South African studies favour evenings (7–10 pm) and weekends, Facebook around lunchtime.
- TikTok Shop does not operate in Zimbabwe: live selling means going live and closing the sale on WhatsApp.
- Big follower counts are not sales. The two large pages the owner pointed to could not be read from outside, and one showed far smaller audiences on its other platforms. Judge a page by comments, shares and replies, not by its follower number. Never buy followers.

THE PLAN TO THE FIRST 100 SALES (ranked by impact against cost)
1. Feature 6–10 series, not all of them. Push small runs until they fill. Measure: series filled per week.
2. Seed from the owner's own network first — family, church, work groups — with a WhatsApp link to ONE series. Measure: first 10 paid sizes.
3. Answer WhatsApp within 10 minutes, 8 am–9 pm. LUXE answers first; a person closes. Measure: time to first reply.
4. Click-to-WhatsApp adverts at $3–5 a day: one piece, one video, women 22–45 in Harare and Bulawayo, a pre-filled message naming the piece. Measure: cost per conversation, then per paid order.
5. A real try-on video on a real person every day (the owner or a friend, the actual garment, fabric close-ups). AI pictures stay labelled. Measure: 3-second views and WhatsApp taps.
6. Recruit 10–20 micro-affiliates (students, stylists, church and office connectors) with a link and three ready posts each. Measure: active affiliates, sales per affiliate.
7. Show it is safe to pay: unboxings, the collection point, a receipt, the credit-or-voucher rule, a named face. Measure: checkout started → paid.
8. Give imported pieces their weight so the shipping amount shows. Measure: checkouts abandoned.
9. WhatsApp Status daily with one series and its REAL progress. Measure: views and replies.
10. Ask every first buyer for a photo and a rating (Bees already reward it); repost with permission. Measure: reviews per 10 orders.
11. Lead with men's suits for December and the wedding season — it is the stock that is ready. Measure: suits sold per week.
12. Go live on Facebook and TikTok on Saturday evening; close on WhatsApp. Measure: viewers and chats started.
13. Fix the profiles: one handle, a bio that says Harare · EcoCash/cards · WhatsApp, the brand name on Instagram.
14. Retarget video viewers at $1–2 a day (a Meta pixel changes the privacy page — raise it first).
15. Share outfit ideas in Zimbabwean wedding, church and women's Facebook groups, by the groups' rules.

NEVER: fake urgency, invented testimonials, bought followers, unlabelled AI pictures, anything posted without the owner's approval.
TXT;
}
