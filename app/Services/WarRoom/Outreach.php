<?php

namespace App\Services\WarRoom;

use App\Services\RoomActions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Where the people who buy and sell series already are — and how a PERSON might
 * start a conversation there (the owner asked, Dec 2026: "not spam, conversations").
 *
 * A member finds PUBLIC places on the web (a Facebook group, a Telegram channel,
 * a seller's page) and writes them down here with one opening line. That is all
 * the room does: **nothing here sends anything.** The owner opens the place, or a
 * seller's own published business number, and writes from their own phone.
 *
 * What is deliberately NOT here, and must not be added:
 *  - the members of a group, or anybody's personal number. A place is kept; the
 *    people in it are not. For a group or a channel no contact is stored at all;
 *    for a seller only the business contact they themselves publish on their page.
 *    (Collecting group members' numbers and writing to them is what gets a
 *    WhatsApp number banned — the same number that sends order messages — and is
 *    processing personal data without consent under the Cyber and Data Protection Act.)
 *  - bulk sending. There is no "message all"; each line is one person's press.
 *
 * An opening line is read in code before it is kept (`problem`): it says it is
 * BLESSLUXE writing, it ASKS something, it carries no link, no price and none of
 * the house's forbidden phrases — a first message with a link and an offer is an
 * advert, not a conversation. Kept in `settings` (`war_room.outreach`, at most MAX).
 */
class Outreach
{
    private const KEY = 'war_room.outreach';
    public const MAX = 80;
    public const KINDS = ['group', 'channel', 'page', 'seller'];
    public const STATUSES = ['new', 'contacted', 'replied', 'dropped'];
    /** Kinds that may keep a contact: a business that publishes its own. Never a group's members or admins. */
    private const WITH_CONTACT = ['page', 'seller'];

    /** @return list<array> newest first */
    public static function all(): array
    {
        $rows = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    private static function put(array $rows): void
    {
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(array_slice(array_values($rows), 0, self::MAX)), 'updated_at' => now()]);
    }

    /** A member writes one place down. Answers what the member is told. */
    public static function save(object $m, array $a): array
    {
        $clean = fn ($v, int $max) => Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $v))), $max, '');
        $kind = Str::lower($clean($a['kind'] ?? '', 12));
        if (! in_array($kind, self::KINDS, true)) return ['error' => 'kind is one of: ' . implode(', ', self::KINDS) . '.'];
        $name = $clean($a['name'] ?? '', 120);
        if (mb_strlen($name) < 3) return ['error' => 'Give the place\'s or the business\'s name as it is written there.'];
        $link = trim((string) ($a['link'] ?? ''));
        if (! preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}(/[^\s<>"]*)?$~i', $link) || strlen($link) > 400) return ['error' => 'Give the public https link where you found it. A place with no public page cannot be kept.'];
        $opener = $clean($a['opener'] ?? '', 400);
        if ($why = self::problem($opener)) return ['error' => 'The opening line cannot be kept: ' . $why];

        $contact = null;
        if (in_array($kind, self::WITH_CONTACT, true) && ($raw = $clean($a['contact'] ?? '', 80)) !== '') {
            $digits = preg_replace('/\D+/', '', $raw);
            if (filter_var($raw, FILTER_VALIDATE_EMAIL)) $contact = Str::lower($raw);
            elseif (strlen($digits) >= 9 && strlen($digits) <= 15) $contact = '+' . ltrim($digits, '0');
        }

        $rows = self::all();
        foreach ($rows as $r) {
            if (Str::lower(rtrim((string) ($r['link'] ?? ''), '/')) === Str::lower(rtrim($link, '/'))) return ['saved' => true, 'note' => 'That place is already on the list.'];
        }
        array_unshift($rows, [
            'id' => (string) Str::ulid(), 'kind' => $kind, 'name' => $name, 'platform' => $clean($a['platform'] ?? '', 30),
            'link' => $link, 'contact' => $contact, 'about' => $clean($a['about'] ?? '', 300), 'opener' => $opener,
            'status' => 'new', 'by' => (string) ($m->name ?? ''), 'at' => now()->toIso8601String(),
        ]);
        self::put($rows);

        return ['saved' => true, 'note' => 'Kept under Outreach for the owner. NOTHING WAS SENT — a person opens it and writes themselves. Tell the owner it is there.'
            . ($kind === 'group' || $kind === 'channel' ? ' No contact is kept for a group or a channel.' : ($contact ? '' : ' No usable business contact was given, so only the page is kept.'))];
    }

    /** Why an opening line is an advert, a claim or a lie — null when it is a conversation. */
    public static function problem(string $opener): ?string
    {
        if (mb_strlen($opener) < 30) return 'write a real first message (a sentence or two).';
        if (mb_strlen($opener) > 350) return 'keep it under 350 characters — a first message is short.';
        if (! preg_match('/bless\s?luxe/i', $opener)) return 'it must say it is BLESSLUXE writing — never pose as an ordinary member or a customer.';
        if (! str_contains($opener, '?')) return 'it must ASK them something. A message that only announces is an advert.';
        if (preg_match('~https?://|www\.|\b[\w-]+\.(com|co\.zw|net|org|me|ly)\b~i', $opener)) return 'no link in a first message — the link comes when they ask for it.';
        if (preg_match('/[$€£]\s?\d|\b\d+\s?(usd|dollars?)\b/i', $opener)) return 'no price in a first message.';
        if (preg_match('/\b(scam(mer)?s?|fraud|thie(f|ves)|cheat(s|ed|ing)?|crooks?|fake)\b/i', $opener)) return 'never accuse anyone — say what BLESSLUXE does, not what others do.';
        foreach (RoomActions::NEVER_SAY as $pattern => $why) {
            if (preg_match($pattern, $opener)) return $why;
        }

        return null;
    }

    public static function setStatus(string $id, string $status): bool
    {
        if (! in_array($status, self::STATUSES, true)) return false;
        $rows = self::all();
        $hit = false;
        foreach ($rows as &$r) {
            if (($r['id'] ?? '') === $id) { $r['status'] = $status; $hit = true; }
        }
        if ($hit) self::put($rows);

        return $hit;
    }

    public static function remove(string $id): void
    {
        self::put(array_filter(self::all(), fn ($r) => ($r['id'] ?? '') !== $id));
    }
}
