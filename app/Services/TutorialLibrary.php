<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The tutorial library: finished how-to videos LUXE sends on WhatsApp when someone asks how
 * something works ("how do I hold a size?", "how do I list from WhatsApp?").
 *
 * Rules:
 *  - Only a video a person put in the library and left switched on is ever sent.
 *  - WHO may get it is decided here, not by the model: customers' videos go to anyone; affiliates'
 *    only while the affiliate programme is shown in the menu; staff guides only to a number linked
 *    as STAFF (WhatsAppDrafts) — they show the admin and are not for strangers.
 *  - It is a REPLY — sent right after her text, inside the 24-hour window, so it is a free service
 *    message. Never sent first, never as a template, never in bulk.
 *  - WhatsApp takes an MP4 (H.264 + AAC) of at most 16 MB, fetched by Meta from a public https
 *    address — the bucket in production; it can never work from a laptop.
 *  - The same video goes to the same person at most once a day (the idem key), and at most
 *    MAX_PER_REPLY in one answer.
 */
class TutorialLibrary
{
    public const AUDIENCES = ['customers' => 'Customers', 'affiliates' => 'Affiliates', 'staff' => 'Staff'];
    public const MAX_BYTES = 16 * 1048576;    // WhatsApp's own limit for a video
    public const MAX_PER_REPLY = 2;
    public const MAX_ITEMS = 60;

    /** What LUXE asked to send during this reply, sent after her text (WhatsApp::handle). */
    private static array $queued = [];

    public static function all(): array
    {
        return DB::table('tutorial_library')->orderByDesc('active')->orderBy('audience')->orderBy('title')->get()
            ->map(fn ($r) => self::shape($r))->all();
    }

    public static function shape(object $r): array
    {
        return [
            'id' => $r->id, 'title' => $r->title, 'about' => $r->about, 'audience' => $r->audience, 'url' => $r->url,
            'format' => $r->format, 'seconds' => (int) $r->seconds, 'bytes' => (int) $r->bytes, 'source' => $r->source,
            'active' => (bool) $r->active, 'sent' => (int) $r->sent,
        ];
    }

    /** An uploaded MP4. Refused (a sentence) when it isn't one WhatsApp will take. */
    public static function upload(UploadedFile $file, array $data): array|string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if ($mime !== 'video/mp4') return 'WhatsApp only plays an MP4 video. Export it as MP4 (H.264 with AAC sound).';
        $bytes = (int) $file->getSize();
        if ($bytes > self::MAX_BYTES) return 'That video is ' . round($bytes / 1048576, 1) . ' MB — WhatsApp takes at most 16 MB. Make it shorter or smaller.';
        if (self::count() >= self::MAX_ITEMS) return 'The library is full (' . self::MAX_ITEMS . ' videos). Remove one first.';

        return self::insert($data + ['url' => Media::upload($file, 'tutorials/library'), 'bytes' => $bytes, 'source' => 'upload']);
    }

    /** A finished AI tutorial from /admin/tutorials. The file stays theirs; it is not copied. */
    public static function fromTutorialVideo(string $videoId, array $data): array|string
    {
        $v = DB::table('tutorial_videos')->where('id', $videoId)->where('status', 'ready')->whereNotNull('url')->first();
        if (! $v) return 'That video is not finished.';
        if (DB::table('tutorial_library')->where('source', 'tutorial_video:' . $v->id)->exists()) return 'That video is already in the library.';
        if (self::count() >= self::MAX_ITEMS) return 'The library is full (' . self::MAX_ITEMS . ' videos). Remove one first.';
        $bytes = self::sizeOf((string) $v->url);
        if ($bytes > self::MAX_BYTES) return 'That video is ' . round($bytes / 1048576, 1) . ' MB — WhatsApp takes at most 16 MB.';

        return self::insert($data + ['url' => $v->url, 'bytes' => $bytes, 'source' => 'tutorial_video:' . $v->id,
            'format' => $v->format === 'landscape' ? 'landscape' : 'portrait', 'seconds' => (int) $v->seconds]);
    }

    public static function update(string $id, array $data): ?array
    {
        $patch = array_intersect_key($data, array_flip(['title', 'about', 'audience', 'active']));
        if ($patch) DB::table('tutorial_library')->where('id', $id)->update($patch + ['updated_at' => now()]);
        $r = DB::table('tutorial_library')->where('id', $id)->first();

        return $r ? self::shape($r) : null;
    }

    /** Out of the library. An uploaded file is deleted with it; an AI tutorial's file is left to its page. */
    public static function remove(string $id): void
    {
        $r = DB::table('tutorial_library')->where('id', $id)->first();
        if (! $r) return;
        DB::table('tutorial_library')->where('id', $id)->delete();
        if ($r->source === 'upload') Media::delete($r->url);
    }

    /** A tutorial video was deleted on its page: it can't stay in the library pointing at nothing. */
    public static function forgetTutorialVideo(string $videoId): void
    {
        DB::table('tutorial_library')->where('source', 'tutorial_video:' . $videoId)->delete();
    }

    // ─── What LUXE may send, and sending it ─────────────────────────────────

    /** The audiences this number may be sent. */
    public static function audiencesFor(?string $phone): array
    {
        $a = ['customers'];
        if (SiteLinks::shows('affiliate')) $a[] = 'affiliates';
        $staff = $phone ? WhatsAppDrafts::staff($phone) : null;
        if ($staff && ! empty($staff->user_id)) $a[] = 'staff';
        if ($staff && ! empty($staff->affiliate_id) && ! in_array('affiliates', $a, true)) $a[] = 'affiliates';

        return $a;
    }

    /** @return list<array{id:string,title:string,about:string,seconds:int,for:string}> */
    public static function offerFor(?string $phone): array
    {
        return DB::table('tutorial_library')->where('active', true)->whereIn('audience', self::audiencesFor($phone))
            ->orderBy('title')->limit(30)->get()
            ->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'about' => $r->about, 'seconds' => (int) $r->seconds, 'for' => $r->audience])->all();
    }

    /** One line for LUXE's WhatsApp note, only when there is something she may send. */
    public static function noteFor(string $phone): string
    {
        $offer = self::offerFor($phone);
        if (! $offer) return '';
        $titles = implode('; ', array_map(fn ($o) => $o['title'], array_slice($offer, 0, 12)));

        return "- You can send a short how-to VIDEO with send_tutorial when someone asks how something works or seems unsure how to do it — it often helps more than a long message. Videos you have: {$titles}. Call send_tutorial with no id to see what each one answers, then with the id of the one that fits. Say in your reply that a short video is coming. Never more than one or two, and never one they did not ask about.\n";
    }

    /** LUXE asked for one: checked here, sent after her text. Returns a sentence when it can't be. */
    public static function queue(string $phone, string $id): array|string
    {
        $r = DB::table('tutorial_library')->where('id', $id)->where('active', true)->first();
        if (! $r || ! in_array($r->audience, self::audiencesFor($phone), true)) return 'There is no such video for this person. Call send_tutorial with no id to see what you may send.';
        $q = self::$queued[$phone] ?? [];
        if (in_array($id, $q, true)) return ['title' => $r->title];
        if (count($q) >= self::MAX_PER_REPLY) return 'That is enough videos for one reply.';
        self::$queued[$phone] = [...$q, $id];

        return ['title' => $r->title];
    }

    /** After her text: the queued videos, in order. Returns how many went. */
    public static function sendQueued(string $phone): int
    {
        $ids = self::$queued[$phone] ?? [];
        unset(self::$queued[$phone]);
        $sent = 0;
        foreach ($ids as $id) {
            $r = DB::table('tutorial_library')->where('id', $id)->where('active', true)->first();
            if (! $r) continue;
            if (WhatsApp::video($phone, (string) $r->url, (string) $r->title, 'tutorial:' . $phone . ':' . $r->id . ':' . now()->format('Ymd'))) {
                DB::table('tutorial_library')->where('id', $id)->increment('sent');
                $sent++;
            }
        }

        return $sent;
    }

    /** Forget anything queued (her answer failed — nothing should follow it). */
    public static function clear(string $phone): void
    {
        unset(self::$queued[$phone]);
    }

    private static function insert(array $data): array
    {
        $row = [
            'id' => (string) Str::ulid(),
            'title' => Str::limit(trim((string) $data['title']), 120, ''),
            'about' => Str::limit(trim((string) $data['about']), 300, ''),
            'audience' => isset(self::AUDIENCES[$data['audience'] ?? '']) ? $data['audience'] : 'customers',
            'url' => $data['url'], 'bytes' => (int) ($data['bytes'] ?? 0), 'source' => $data['source'],
            'format' => ($data['format'] ?? 'portrait') === 'landscape' ? 'landscape' : 'portrait',
            'seconds' => max(0, min(3600, (int) ($data['seconds'] ?? 0))),
            'active' => true, 'sent' => 0, 'created_at' => now(), 'updated_at' => now(),
        ];
        DB::table('tutorial_library')->insert($row);

        return self::shape((object) $row);
    }

    private static function count(): int
    {
        return DB::table('tutorial_library')->count();
    }

    /** How big a file at an address is (a HEAD request); 0 when it can't be told. */
    private static function sizeOf(string $url): int
    {
        if (! str_starts_with($url, 'http')) {
            $key = Media::key($url);
            try { return $key ? (int) Media::disk()->size($key) : 0; } catch (\Throwable) { return 0; }
        }
        try {
            return (int) Http::timeout(10)->head($url)->header('Content-Length');
        } catch (\Throwable) {
            return 0;
        }
    }
}
