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
 *  - A video can ALSO be posted to the shop's YouTube channel (a Short) and Facebook Page (a Reel)
 *    from the library — each by a person's press, who chooses who can see it on YouTube (nothing is
 *    pre-chosen), once per video per platform. Its links then go to LUXE on every channel
 *    (ShopKnowledge::videos), so on the website or Messenger she can point to the video too.
 *  - Videos made in docs/tutorials are recognised by their file name from the catalogue
 *    (resources/tutorials/catalogue.json, written by docs/tutorials/catalogue.py), which fills in
 *    the title, the question it answers and the audience — so many can be added at once.
 */
class TutorialLibrary
{
    public const AUDIENCES = ['customers' => 'Customers', 'affiliates' => 'Affiliates', 'staff' => 'Staff'];
    public const MAX_BYTES = 16 * 1048576;    // WhatsApp's own limit for a video
    public const MAX_PER_REPLY = 2;
    public const MAX_ITEMS = 100;
    public const PLATFORMS = ['youtube' => 'YouTube', 'facebook' => 'Facebook'];
    public const CATALOGUE = 'tutorials/catalogue.json';   // under resources/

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
            'file_name' => $r->file_name ?? null, 'youtube_url' => $r->youtube_url ?? null, 'facebook_url' => $r->facebook_url ?? null,
        ];
    }

    /**
     * The videos made in docs/tutorials, keyed by file name: title, about, audience, seconds.
     * Read from the repository (never from the browser), so it says what each video really is.
     *
     * @return array<string, array{title:string, about:string, audience:string}>
     */
    public static function catalogue(): array
    {
        $path = resource_path(self::CATALOGUE);
        if (! is_file($path)) return [];
        $all = json_decode((string) file_get_contents($path), true);

        return is_array($all['videos'] ?? null) ? $all['videos'] : [];
    }

    /** A link a person pasted (they may have posted it from the app themselves): only that platform's own address. */
    public static function cleanLink(string $platform, ?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') return null;
        $ok = match ($platform) {
            'youtube' => (bool) preg_match('~^https://(www\.|m\.)?(youtube\.com/(shorts/|watch\?v=)|youtu\.be/)[A-Za-z0-9_-]{6,}~', $url),
            'facebook' => (bool) preg_match('~^https://(www\.|m\.|web\.)?(facebook\.com|fb\.watch)/\S+$~', $url),
            default => false,
        };

        return $ok ? \Illuminate\Support\Str::limit($url, $platform === 'youtube' ? 200 : 300, '') : null;
    }

    /**
     * Post one library video to YouTube (a Short when portrait) or Facebook (a Reel when portrait).
     * A person's press; on YouTube they chose who can see it. Once: a video already posted there
     * answers with its link. Returns the shaped row, or a sentence.
     */
    public static function publish(string $id, string $platform, string $privacy = ''): array|string
    {
        if (! isset(self::PLATFORMS[$platform])) return 'Choose YouTube or Facebook.';
        $r = DB::table('tutorial_library')->where('id', $id)->first();
        if (! $r) return 'That video is no longer in the library.';
        $col = $platform . '_url';
        if (! empty($r->$col)) return self::shape($r);
        if ($platform === 'youtube' && ! isset(\App\Services\Agents\YouTube::PRIVACY[$privacy])) return 'Choose who can see it on YouTube.';

        $lock = \Illuminate\Support\Facades\Cache::lock("tutorial-library:{$id}:{$platform}", 150);
        if (! $lock->get()) return 'This video is being posted right now.';
        try {
            $portrait = $r->format !== 'landscape';
            $words = self::caption($r);
            if ($platform === 'youtube') {
                $c = \App\Services\Agents\YouTube::connection();
                if (! $c['connected']) return (string) $c['error'];
                $bytes = Media::get((string) $r->url);
                if (! $bytes) return 'The video file could not be read.';
                [, $link] = \App\Services\Agents\YouTube::upload($bytes, [
                    'title' => (string) $r->title, 'privacy' => $privacy, 'portrait' => $portrait,
                    'description' => $words . ($portrait ? "\n\n#Shorts" : ''),
                    'tags' => ['BLESSLUXE', 'fashion', 'Zimbabwe', 'how to', 'Harare'],
                ]);
            } else {
                if (! \App\Services\Agents\Publisher::configured()) return 'The Facebook Page is not connected on this server.';
                [, $link] = $portrait
                    ? \App\Services\Agents\Publisher::reelToFacebookPage((string) $r->url, $words)
                    : \App\Services\Agents\Publisher::videoToFacebook((string) $r->url, $words);
                $link = $link ?: 'https://www.facebook.com/' . config('services.meta_social.page_id');
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[tutorial library] a post was refused', ['id' => $id, 'platform' => $platform, 'error' => $e->getMessage()]);

            return \Illuminate\Support\Str::limit($e->getMessage(), 300, '…');
        } finally {
            $lock->release();
        }
        DB::table('tutorial_library')->where('id', $id)->update([$col => \Illuminate\Support\Str::limit((string) $link, $platform === 'youtube' ? 200 : 300, ''), 'updated_at' => now()]);

        return self::shape(DB::table('tutorial_library')->where('id', $id)->first());
    }

    /** The words posted with it: what it answers, the address, the shop's WhatsApp, and that the voice is AI. */
    public static function caption(object $r): string
    {
        $wa = ShopInfo::whatsappLink();

        return trim($r->title . "\n\n" . $r->about . ".\n\n" . rtrim((string) config('app.url'), '/')
            . ($wa ? "\nQuestions? WhatsApp us: {$wa}" : '') . "\n\nAn illustration with example pieces and names. Voice made with AI.");
    }

    /**
     * The videos with a public link, for LUXE on every channel: [title, about, link].
     *
     * @return list<array{title:string, about:string, link:string, for:string}>
     */
    public static function links(array $audiences): array
    {
        return DB::table('tutorial_library')->where('active', true)->whereIn('audience', $audiences)
            ->where(fn ($q) => $q->whereNotNull('youtube_url')->orWhereNotNull('facebook_url'))
            ->orderBy('title')->limit(40)->get()
            ->map(fn ($r) => ['title' => $r->title, 'about' => $r->about, 'link' => $r->youtube_url ?: $r->facebook_url, 'for' => $r->audience])->all();
    }

    /** An uploaded MP4. Refused (a sentence) when it isn't one WhatsApp will take. */
    public static function upload(UploadedFile $file, array $data): array|string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if ($mime !== 'video/mp4') return 'WhatsApp only plays an MP4 video. Export it as MP4 (H.264 with AAC sound).';
        $bytes = (int) $file->getSize();
        if ($bytes > self::MAX_BYTES) return 'That video is ' . round($bytes / 1048576, 1) . ' MB — WhatsApp takes at most 16 MB. Make it shorter or smaller.';
        if (self::count() >= self::MAX_ITEMS) return 'The library is full (' . self::MAX_ITEMS . ' videos). Remove one first.';
        $name = Str::limit(basename((string) $file->getClientOriginalName()), 120, '');
        if ($name !== '' && DB::table('tutorial_library')->where('file_name', $name)->exists()) return "{$name} is already in the library.";

        return self::insert($data + ['url' => Media::upload($file, 'tutorials/library'), 'bytes' => $bytes, 'source' => 'upload', 'file_name' => $name ?: null]);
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
        foreach (self::PLATFORMS as $p => $_) {
            if (array_key_exists($p . '_url', $data)) $patch[$p . '_url'] = self::cleanLink($p, $data[$p . '_url']);
        }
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
            ->map(fn ($r) => ['id' => $r->id, 'title' => $r->title, 'about' => $r->about, 'seconds' => (int) $r->seconds, 'for' => $r->audience,
                'link' => $r->youtube_url ?: $r->facebook_url])->all();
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
        $out = ['title' => $r->title, 'link' => $r->youtube_url ?: $r->facebook_url];
        if (in_array($id, $q, true)) return $out;
        if (count($q) >= self::MAX_PER_REPLY) return 'That is enough videos for one reply.';
        self::$queued[$phone] = [...$q, $id];

        return $out;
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
            'file_name' => $data['file_name'] ?? null,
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
