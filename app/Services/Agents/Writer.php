<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use Illuminate\Support\Str;

/**
 * Writes the post. It is handed the facts (Brief::facts) and the Director's
 * angle, and writes one caption plus a shorter version for each place it will
 * be posted. Links, hashtags and the AI-picture line are put on by `assemble()`,
 * not by the model, so a link is never mistyped and a label is never forgotten.
 */
class Writer
{
    public const MAX_HASHTAGS = 10;

    /** Said under any post whose picture the Studio made. The platforms' own AI label is switched on by hand as well. */
    public const AI_LINE = 'Image styled with AI. The piece itself is real.';

    /** Writes caption, hashtags and the picture brief onto the item. Returns what it cost. */
    public static function write(ContentItem $item): float
    {
        $facts = collect($item->facts)->except(['photo', 'price_cents', 'shipping_cents'])->all();
        $persona = Personas::of($item);
        // A real person appearing with their permission is never called an AI stylist — but the picture
        // of her IS made by AI, so she no more bought or wore the piece than an invented one did.
        $as = $persona?->real ? "\n\nWHO IS SHOWING IT: {$persona->name}, of BLESSLUXE, appears in the picture wearing it — an AI-made picture of a real person, made with her permission. You may mention her by first name, once, as the one showing it (\"{$persona->name} wears it with…\"). Do NOT call her an AI stylist or an AI model. The picture is AI-made: never write as if she bought it, owns it, reviewed it or felt the fabric, and never write in her voice as \"I\". You have NOT seen the picture: do not say what she is holding, doing, standing on or wearing with it. FOR talk_line ONLY: she introduces herself by her first name, \"from BLESSLUXE\" — NOT as an AI stylist; every other rule of talk_line stands." . ($persona->voice ? " Her style: {$persona->voice}" : '') : null;
        $as ??= $persona ? "\n\nWHO IS SHOWING IT: {$persona->name}, BLESSLUXE's AI stylist, is pictured wearing it. You may mention her by first name, once, as the one styling it (\"{$persona->name} wears it with…\"). She is an AI model: never write as if she bought it, owns it, reviewed it or felt the fabric, and never write in her voice as \"I\". You have NOT seen the picture: do not say what she is holding, doing, standing on or wearing with it." . ($persona->voice ? " Her style: {$persona->voice}" : '') : '';
        [$a, $cost] = Agents::ask(self::system(), "THE ANGLE (from the director): {$item->angle}{$as}\n\nTHE FACTS (the only things you may state):\n" . json_encode($facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $caption = self::clean($a['caption'] ?? '', 1200);
        if ($caption === '') throw new \RuntimeException('The writer returned nothing.');

        $item->caption = $caption;
        $item->hashtags = self::hashtags((array) ($a['hashtags'] ?? []));
        $item->image_brief = self::clean($a['image_brief'] ?? '', 400) ?: null;
        // What a reel's voice-over says. Checked by the Guard with the rest; staff can change it.
        $item->reel_script = Speech::fit(self::clean($a['reel_line'] ?? '', 220), self::lineRoom()) ?: null;
        // What the stylist says to her phone in an influencer-style reel. Checked by the Guard (never "I bought it").
        $item->reel_talk = Speech::fit(self::clean($a['talk_line'] ?? '', 260), self::talkRoom()) ?: null;
        // Held raw until the picture exists; assemble() turns them into the finished versions.
        $item->variants = ['_raw' => [
            'tiktok'   => self::clean($a['tiktok'] ?? '', 300) ?: Str::limit($caption, 150, '…'),
            'facebook' => self::clean($a['facebook'] ?? '', 1200) ?: $caption,
            'whatsapp' => self::clean($a['whatsapp'] ?? '', 500) ?: Str::limit($caption, 300, '…'),
        ]];

        return $cost;
    }

    /** The finished text for each platform the shop posts on: ready to copy, nothing left to add. */
    public static function assemble(ContentItem $item): void
    {
        $raw = (array) (($item->variants ?? [])['_raw'] ?? []);
        $tags = implode(' ', (array) $item->hashtags);
        // A stylist's picture names her and says what she is; any other AI picture says it is one.
        $persona = $item->image_ai ? Personas::of($item) : null;
        $ai = $item->image_ai ? "\n\n" . ($persona ? Personas::line($persona) : self::AI_LINE) : '';
        $link = fn (string $where) => $item->link . '?utm_source=' . $where . '&utm_medium=agents&utm_campaign=' . $item->id;
        $bare = preg_replace('~^https?://~', '', (string) $item->link);
        // Every post ends with the shop's WhatsApp, so a shopper can ask before buying. Facebook and
        // WhatsApp get a link that opens a chat already saying which piece; Instagram and TikTok
        // can't link in a caption, so they get the short address to read and type.
        $wa = \App\Services\ShopInfo::whatsappLink();
        $waAsk = $wa ? \App\Services\ShopInfo::whatsappLink('Hi BLESSLUXE, I\'m interested in: ' . ($item->facts['title'] ?? 'this piece')) : null;
        $waShort = $wa ? "\n\n💬 Questions? WhatsApp us: " . preg_replace('~^https://~', '', $wa) : '';
        $waLink = $waAsk ? "\n\n💬 Questions? WhatsApp us: " . $waAsk : '';
        // …and with the shop's Telegram channel, so people can join it (ShopInfo → Telegram channel; nothing when blank).
        $waShort .= \App\Services\ShopInfo::telegramLine(true, $waShort !== '' ? "\n" : "\n\n");
        $waLink .= \App\Services\ShopInfo::telegramLine(false, $waLink !== '' ? "\n" : "\n\n");

        $all = [
            // Instagram captions don't link: the address is written so it can be typed, the real link goes in the bio/story.
            'instagram' => trim($item->caption . "\n\n" . $bare . $waShort . $ai . ($tags ? "\n\n" . $tags : '')),
            'facebook'  => trim(($raw['facebook'] ?? $item->caption) . "\n\n" . $link('facebook') . $waLink . $ai),
            // TikTok captions don't link either: the address is written to be read and typed, like Instagram's.
            'tiktok'    => trim(($raw['tiktok'] ?? Str::limit($item->caption, 150, '…')) . ' ' . implode(' ', array_slice((array) $item->hashtags, 0, 5)) . ($bare !== '' ? "\n\n" . $bare : '') . $waShort . $ai),
            'whatsapp'  => trim(($raw['whatsapp'] ?? Str::limit($item->caption, 300, '…')) . "\n\n" . $link('whatsapp') . $waLink),
        ];
        $item->variants = array_intersect_key($all, array_flip(Agents::settings()['platforms']));
    }

    /** The most words a reel's voice-over may have: it is said inside the first part (≤ 15 s). */
    public static function lineRoom(): int
    {
        return Speech::room(min(15, Agents::settings()['reel_seconds']));
    }

    /** The most words she may say to camera: her part is at most 10 s, the longest Google adds. */
    public static function talkRoom(): int
    {
        return Speech::room(10);
    }

    private static function system(): string
    {
        $voice = Agents::settings()['voice'];
        $line = self::lineRoom();
        $lineMin = max(5, min(12, $line - 4));
        $talk = self::talkRoom() - 2;                 // a little slack: she speaks with feeling

        return <<<TXT
You write social media posts for BLESSLUXE, a luxury fashion shop in Zimbabwe that sells online. Your reader is a stylish Zimbabwean shopper on her phone.

HOW TO WRITE
- Warm, confident, specific. Short sentences. Write the way a good boutique owner talks to a customer she likes — not like an advert.
- Open with a line that earns the next one. No "Introducing…", no "Elevate your wardrobe", no "Look no further".
- At most two emoji in a post, and none is fine.
- British spelling.

WHAT YOU MAY SAY — THIS IS A HARD RULE
- State ONLY what is in THE FACTS. If the fabric, the lining, the fit or the occasion is not there, do not invent it; write about the feeling and the moment instead.
- Write the price exactly as given, once. Never mention a discount, a sale, free delivery, a guarantee, "limited stock" or how many are left unless THE FACTS say so.
- Delivery: use the words in "delivery" and nothing more precise.
- For a series: say plainly that it is a group buy — one size each, you HOLD your size and pay nothing until every size is taken and we have confirmed the run with the supplier, then it is ordered together (never tell people to "pay now" or "pay to secure" a series size; never say "refund to your card", and never "money back" without "as BLESSLUXE credit or a voucher" in the same sentence) — and where it stands now ("claimed").
- The shop's loyalty points are called Bees. You have no reason to mention them.
- Do NOT write any link, web address or "link in bio": the link is added for you.
- Do NOT write hashtags inside the texts: give them separately.

WHAT TO RETURN — JSON only
{
  "caption": "the main post, 2–5 short paragraphs, for Instagram",
  "facebook": "the same post, a little more conversational, for Facebook",
  "tiktok": "one or two lines, under 150 characters, for a TikTok caption",
  "whatsapp": "two or three lines for a WhatsApp status or channel post",
  "hashtags": ["8 to 10 hashtags, without spaces, a mix of fashion, Zimbabwe/Harare and the kind of piece"],
  "image_brief": "ONE sentence describing the SETTING and MOOD for a photograph of someone wearing this piece (place, light, moment). Do not describe the garment.",
  "reel_line": "ONE line a warm voice-over says over a short video of someone wearing it — {$lineMin} to {$line} words — NEVER more, it must be said in time — spoken English, no emoji, no hashtags, no web address. Open with a hook (a question or a call-out like 'Wedding this month?'). Say what it is and the feeling or the moment it is for, and you may say the price exactly as given. For a series, say it is a group buy.",
  "talk_line": "What the shop's AI stylist says LOOKING INTO HER PHONE'S CAMERA after trying it on, like a creator — 10 to {$talk} words — NEVER more, she has under ten seconds — natural spoken English with energy, no emoji, no hashtags. Start by introducing herself as BLESSLUXE's AI stylist (use her name if you were given one). Talk about the PIECE (what it is, how it looks and moves, the moment it is for) and HOW TO GET IT (a series: claim your size; or: on blessluxe dot com). She is an AI: NEVER say or imply she bought it, ordered it, owns it, has worn it before, tested it, or that 'the process was great' — no personal experience, no review, no rating."
}
THE OWNER'S NOTES ON THE BRAND: {$voice}
TXT;
    }

    private static function clean(mixed $text, int $max): string
    {
        $text = trim(strip_tags((string) (is_string($text) ? $text : '')));
        $text = preg_replace('~https?://\S+~', '', $text);                 // a link it wrote anyway
        $text = preg_replace('/(^|\s)#\w+/u', '$1', $text);                // hashtags it put inside the text
        $text = preg_replace("/[ \t]+/", ' ', preg_replace("/\n{3,}/", "\n\n", $text));

        return Str::limit(trim($text), $max, '…');
    }

    private static function hashtags(array $tags): array
    {
        $out = [];
        foreach ($tags as $t) {
            $t = preg_replace('/[^\p{L}\p{N}_]/u', '', (string) $t);
            if ($t !== '' && mb_strlen($t) <= 40) $out['#' . $t] = true;
        }

        return array_slice(array_keys($out), 0, self::MAX_HASHTAGS);
    }
}
