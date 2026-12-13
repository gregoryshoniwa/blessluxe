<?php

namespace App\Services;

use App\Models\Affiliate;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A supplier's post FORWARDED to the shop's WhatsApp number becomes a DRAFT series — the Telegram
 * bot's trick, on WhatsApp (the owner asked, Dec 2026). Same reader, same draft, same place to
 * check it: `TelegramDrafts::fromPhotos` → Quick → Series → Drafts to approve. Never published from here.
 *
 * Only a LINKED staff number drafts. WhatsApp proves the number; what proves it is STAFF is a
 * one-time code made on the admin page (Quick → Series → Link my WhatsApp) and sent from that
 * phone — never anything the chat merely says. Anyone else's photos are what they always were:
 * a customer's, for the inbox.
 *
 * How it differs from Telegram:
 *  - It must be ANOTHER number than the shop's own. The shop's number is also in the WhatsApp
 *    Business app on the owner's phone (coexistence), and nobody can message themselves there.
 *  - A WhatsApp forward says nothing of where it came from — no channel name, no link — so the
 *    supplier is whatever the reader finds in the photos and words, and "already a draft" cannot
 *    be noticed.
 *  - A linked number still talks to LUXE: words are only gathered while photos are waiting
 *    (so: photos first, then the price and sizes). DRAFT reads what is there, CANCEL clears it,
 *    UNLINK ends it.
 *
 * A post comes in pieces (each photo its own message, the caption on one of them or after), so it
 * is gathered in `whatsapp_staff_numbers.batch` and the message still last after `$quiet` seconds
 * decides — exactly as TelegramDrafts does. Replies are plain text, free: the person just wrote.
 */
class WhatsAppDrafts
{
    public const MAX_PHOTOS = 6;
    /** Seconds waited after a message for the rest of its post (tests set 0). */
    public static int $quiet = 6;
    public const GIVE_UP = 3;
    public const PER_HOUR = 20;

    /** The one-time words that link THIS staff member's WhatsApp, and a wa.me address that types them. */
    public static function linkFor(int $userId): array
    {
        $code = 'DRAFT-' . Str::upper(Str::random(8));
        Cache::put('whatsapp.staff:' . $code, $userId, now()->addMinutes(30));
        $words = "Link my WhatsApp to BLESSLUXE drafts: {$code}";

        return ['code' => $code, 'words' => $words, 'url' => ShopInfo::whatsappLink($words)];
    }

    /** The same, for an AFFILIATE: their forwards become drafts of their own pieces, in My pieces → Drafts. */
    public static function linkForAffiliate(string $affiliateId): array
    {
        $code = 'DRAFT-' . Str::upper(Str::random(8));
        Cache::put('whatsapp.staff:' . $code, ['affiliate' => $affiliateId], now()->addMinutes(30));
        $words = "Link my WhatsApp to my BLESSLUXE shop: {$code}";

        return ['code' => $code, 'words' => $words, 'url' => ShopInfo::whatsappLink($words)];
    }

    /** Is this affiliate allowed to draft right now? Null = yes, else why not. */
    private static function affiliateProblem(?Affiliate $a): ?string
    {
        if (! $a || $a->status !== 'active') return 'Your affiliate account is not active, so photos sent here no longer make drafts.';
        if (! AffiliateOwn::settings()['enabled']) return 'Adding your own pieces isn\'t open at the moment.';

        return null;
    }

    public static function staff(string $phone): ?object
    {
        return DB::table('whatsapp_staff_numbers')->where('phone', $phone)->first();
    }

    /**
     * Is this message ours? True when it was a linking code, a command, or part of a post being
     * gathered — then nothing else (LUXE, the supplier desk) answers it.
     *
     * @param array{id: string, phone: string, text: string, media_id?: string} $m
     */
    public static function take(array $m): bool
    {
        $phone = (string) $m['phone'];
        $text = trim((string) ($m['text'] ?? ''));

        if (preg_match('/\bDRAFT-([A-Z0-9]{8})\b/', $text, $mm)) return self::link($phone, 'DRAFT-' . $mm[1]);

        $staff = self::staff($phone);
        if (! $staff) return false;
        if ($staff->affiliate_id) {
            // An affiliate who is no longer active, or while own pieces are switched off: their photos are a customer's again.
            if (self::affiliateProblem(Affiliate::find($staff->affiliate_id))) return false;
        } else {
            // Someone who has left the team no longer drafts.
            $user = User::find($staff->user_id);
            if (! $user || ! ($user->is_active ?? true)) {
                DB::table('whatsapp_staff_numbers')->where('id', $staff->id)->delete();

                return false;
            }
        }

        $word = Str::lower(trim($text, " \t\n\r./!"));
        $waiting = (bool) $staff->batch;
        if ($word === 'unlink') {
            DB::table('whatsapp_staff_numbers')->where('id', $staff->id)->delete();
            WhatsApp::text($phone, 'Unlinked. Photos sent from this number no longer make drafts.');

            return true;
        }
        if ($waiting && $word === 'cancel') {
            DB::table('whatsapp_staff_numbers')->where('id', $staff->id)->update(['batch' => null, 'batch_at' => null, 'updated_at' => now()]);
            WhatsApp::text($phone, 'Cleared. Forward the next post when you are ready.');

            return true;
        }
        if ($waiting && $word === 'draft') { self::flush($phone, true); return true; }

        $photo = (string) ($m['media_id'] ?? '');
        // Words on their own are a chat with LUXE — unless photos are already waiting for them.
        if ($photo === '' && ($text === '' || ! $waiting)) return false;

        $part = array_filter(['photo' => $photo ?: null, 'text' => $text !== '' ? Str::limit($text, 2000, '') : null]);
        $mine = Cache::lock('whatsapp.batch:' . $phone, 10)->block(5, function () use ($phone, $part) {
            $row = self::staff($phone);
            $batch = $row?->batch ? (json_decode($row->batch, true) ?: []) : [];
            $batch['parts'][] = $part;
            $seq = (int) ($row->batch_seq ?? 0) + 1;
            DB::table('whatsapp_staff_numbers')->where('phone', $phone)->update(['batch' => json_encode($batch), 'batch_seq' => $seq, 'batch_at' => now(), 'updated_at' => now()]);

            return $seq;
        });
        if (self::$quiet > 0) sleep(self::$quiet);
        if ((int) DB::table('whatsapp_staff_numbers')->where('phone', $phone)->value('batch_seq') !== $mine) return true;   // a later message decides
        self::flush($phone, false);

        return true;
    }

    /** The code they sent is the proof. Always answered, so a mistyped or old code isn't left to LUXE. */
    private static function link(string $phone, string $code): bool
    {
        $who = Cache::pull('whatsapp.staff:' . $code);
        if (is_array($who) && isset($who['affiliate'])) {
            $a = Affiliate::find($who['affiliate']);
            if ($why = self::affiliateProblem($a)) { WhatsApp::text($phone, $why); return true; }
            DB::table('whatsapp_staff_numbers')->updateOrInsert(['phone' => $phone], [
                'user_id' => null, 'affiliate_id' => $a->id, 'name' => WhatsApp::contact($phone)?->name, 'batch' => null, 'batch_at' => null, 'updated_at' => now(), 'created_at' => now(),
            ]);
            WhatsApp::text($phone, 'Linked to your BLESSLUXE shop *' . ($a->name ?: $a->code) . "* ✅\n\nForward me a supplier's post — the photos first, then the caption with the price and sizes if it came separately (or just type them, e.g. Seri \$53, 44-50) — and I'll save it as a *draft* of your own piece, in My pieces → Drafts. Nothing goes on sale until you publish it.\n\nEach post read costs " . AffiliateOwn::money(AffiliateOwn::settings()['ai_cents']) . ' from your AI credit, like the form\'s AI helpers. Send CANCEL to drop photos that are waiting, UNLINK to stop.');

            return true;
        }
        $userId = $who;
        $user = $userId ? User::find($userId) : null;
        if (! $user || ! ($user->is_active ?? true)) {
            WhatsApp::text($phone, 'That code has expired. Make a new one on the admin page: Quick process → Series → Link my WhatsApp.');

            return true;
        }
        DB::table('whatsapp_staff_numbers')->updateOrInsert(['phone' => $phone], [
            'user_id' => $user->id, 'affiliate_id' => null, 'name' => WhatsApp::contact($phone)?->name, 'batch' => null, 'batch_at' => null, 'updated_at' => now(), 'created_at' => now(),
        ]);
        WhatsApp::text($phone, 'Linked to ' . ($user->name ?: $user->email) . " ✅\n\nForward me a supplier's post — the photos first, then the caption with the price and sizes if it came separately (or just type them, e.g. Seri \$53, 44-50) — and I'll save it as a *draft series* for you to check and publish. Nothing goes on sale from here.\n\nSend UNLINK to stop.");

        return true;
    }

    /** Draft the batch when it is a whole post (or `$now`); otherwise ask, once, for the words. */
    public static function flush(string $phone, bool $now): void
    {
        $take = Cache::lock('whatsapp.batch:' . $phone, 10)->block(5, function () use ($phone, $now) {
            $row = self::staff($phone);
            $batch = $row?->batch ? (json_decode($row->batch, true) ?: []) : [];
            $parts = $batch['parts'] ?? [];
            $photos = array_values(array_unique(array_filter(array_column($parts, 'photo'))));
            $texts = array_values(array_unique(array_filter(array_column($parts, 'text'))));
            if (! $photos) return null;
            if ($texts || $now) {
                DB::table('whatsapp_staff_numbers')->where('phone', $phone)->update(['batch' => null, 'batch_at' => null, 'updated_at' => now()]);

                return ['draft' => [$photos, implode("\n", $texts)]];
            }
            if (! empty($batch['asked'])) return null;
            $batch['asked'] = true;
            DB::table('whatsapp_staff_numbers')->where('phone', $phone)->update(['batch' => json_encode($batch), 'updated_at' => now()]);

            return ['say' => 'Got ' . count($photos) . ' photo' . (count($photos) === 1 ? '' : 's') . ". Now forward the caption with the price and sizes — or just type them, e.g. Seri \$53, 44-50.\n\nSend DRAFT to read the photos alone, CANCEL to start again."];
        });
        if (! $take) return;
        if (isset($take['say'])) { WhatsApp::text($phone, $take['say']); return; }
        if ($staff = self::staff($phone)) self::draft($staff, ...$take['draft']);
    }

    /** Photos nobody sent words for are drafted from the photos alone after `GIVE_UP` minutes. */
    public static function sweep(): int
    {
        $n = 0;
        foreach (DB::table('whatsapp_staff_numbers')->whereNotNull('batch')->where('batch_at', '<', now()->subMinutes(self::GIVE_UP))->get() as $row) {
            // An affiliate PAYS for each read, and their number is also their own chat with the shop: a photo
            // nobody followed with words is never drafted by itself — it is dropped after an hour.
            if ($row->affiliate_id) {
                if (\Illuminate\Support\Carbon::parse($row->batch_at)->lt(now()->subHour())) DB::table('whatsapp_staff_numbers')->where('id', $row->id)->update(['batch' => null, 'batch_at' => null]);
                continue;
            }
            self::flush((string) $row->phone, true);
            $n++;
        }

        return $n;
    }

    /** Fetch the photos from Meta, read them, save the draft, and answer in the chat. */
    private static function draft(object $staff, array $mediaIds, string $text): void
    {
        $phone = (string) $staff->phone;
        $k = 'whatsapp.draft-n:' . $phone . ':' . now()->format('YmdH');
        Cache::add($k, 0, now()->addHour());
        if ((int) Cache::increment($k) > self::PER_HOUR) {
            WhatsApp::text($phone, 'That is ' . self::PER_HOUR . ' drafts this hour — wait a little and forward it again.');

            return;
        }

        $affiliate = $staff->affiliate_id ? Affiliate::find($staff->affiliate_id) : null;
        if ($staff->affiliate_id && ($why = self::affiliateProblem($affiliate))) { WhatsApp::text($phone, $why); return; }
        $open = fn (string $id) => $affiliate ? WhatsApp::link("/affiliate/{$affiliate->code}/dashboard?tab=own&drafts=1") : WhatsApp::link('/admin/quick?edit=' . $id);

        $images = [];
        foreach (array_slice($mediaIds, 0, self::MAX_PHOTOS) as $id) {
            if (($bytes = WhatsApp::mediaBytes((string) $id)) !== null) $images[] = $bytes;
        }
        if (! $images) {
            WhatsApp::text($phone, 'I could not fetch those photos from WhatsApp. Forward the post again, or screenshot it into Quick process → Series.');

            return;
        }

        // An affiliate pays for the read as for any AI helper; given back below if nothing comes of it.
        $charge = null;
        if ($affiliate) {
            try {
                $charge = AffiliateOwn::chargeAi($affiliate, 'whatsapp');
            } catch (NotEnoughCredit $e) {
                WhatsApp::text($phone, $e->getMessage() . "\n" . WhatsApp::link("/affiliate/{$affiliate->code}/dashboard?tab=own"));

                return;
            }
            QuickSeries::$seller = ['affiliate_id' => $affiliate->id, 'courier_id' => null];
        }
        try {
            $r = TelegramDrafts::fromPhotos($images, $text, ['name' => 'WhatsApp supplier', 'phone' => TelegramDrafts::phoneIn($text)], [
                'whatsapp_forward' => array_filter(['by' => $staff->user_id ? (int) $staff->user_id : null, 'affiliate' => $affiliate?->id, 'at' => now()->toIso8601String()]),
            ], $affiliate ? TelegramDrafts::AFFILIATE_SUMS : null);
        } catch (\Throwable $e) {
            report($e);
            $r = ['ok' => false, 'error' => 'That could not be drafted just now. Try again in a minute.'];
        } finally {
            QuickSeries::$seller = null;
        }
        DB::table('whatsapp_staff_numbers')->where('id', $staff->id)->update(['last_draft_at' => now(), 'updated_at' => now()]);
        if (! $r['ok']) {
            if ($charge) AffiliateOwn::refundAi($affiliate, $charge);
            WhatsApp::text($phone, $r['error'] . ($charge ? "\n\nNothing was charged for it." : ''));

            return;
        }

        WhatsApp::text($phone,
            "📝 *Draft saved — not on sale*\n\n*{$r['title']}*\nCost $" . number_format($r['cost'], 2) . ' → price $' . number_format($r['price'] / 100, 2)
            . "\nSizes " . implode(' · ', array_map(fn ($run) => $run[0] . '–' . end($run), $r['runs']))
            . ($r['supplier'] ? "\nSupplier {$r['supplier']}" . ($r['phone'] ? " · {$r['phone']}" : ' · no number found — add it in the draft') : '')
            . ($r['note'] ? "\n\nThe reader was unsure: {$r['note']}" : '')
            . ($affiliate ? "\nYour markup " . TelegramDrafts::AFFILIATE_SUMS['margin'] . '% — change it in the draft.' : '')
            . "\n\nCheck it, then publish:\n" . $open($r['product_id']));
    }
}
