<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Http;

/**
 * fal.ai — a reseller that runs other companies' video models behind one queue.
 * The reels' extra engines (Seedance, Happy Horse, H3 Max) are reached through it,
 * because ByteDance's own cloud takes no payment from Zimbabwe.
 *
 * A job is queued and answered at once; `status()` is asked until the clip is
 * there. The key travels in the Authorization header, never in an address.
 * fal's credit is PREPAID: when it runs out every call is refused until someone
 * tops up at fal.ai → Billing.
 */
class Fal
{
    private const QUEUE = 'https://queue.fal.run/';

    public static function configured(): bool
    {
        return (string) config('services.fal.key') !== '';
    }

    private static function http(int $timeout = 30)
    {
        return Http::withHeaders(['Authorization' => 'Key ' . config('services.fal.key')])->timeout($timeout)->connectTimeout(8);
    }

    /**
     * Queue a job. @return array{id: string, status_url: string, response_url: string}
     */
    public static function start(string $endpoint, array $body): array
    {
        $res = self::http(40)->post(self::QUEUE . $endpoint, $body);
        if (! $res->successful() || ! $res->json('request_id')) throw new \RuntimeException(self::failure($res->status(), $res->json()));

        return ['id' => (string) $res->json('request_id'), 'status_url' => (string) $res->json('status_url'), 'response_url' => (string) $res->json('response_url')];
    }

    /**
     * How a queued job is doing. @return array{status: 'making'|'ready'|'failed', bytes?: string, error?: string}
     */
    public static function status(array $job): array
    {
        // Only ever ask fal's own queue — the addresses are kept on the draft.
        foreach (['status_url', 'response_url'] as $k) {
            if (! str_starts_with((string) ($job[$k] ?? ''), self::QUEUE)) return ['status' => 'failed', 'error' => 'The video job was lost. Try again.'];
        }
        $s = self::http(8)->get($job['status_url']);
        if (! $s->successful()) return $s->status() >= 500 || $s->status() === 429 ? ['status' => 'making'] : ['status' => 'failed', 'error' => self::failure($s->status(), $s->json())];
        if (in_array($s->json('status'), ['IN_QUEUE', 'IN_PROGRESS'], true)) return ['status' => 'making'];

        $r = self::http(10)->get($job['response_url']);
        // A video model answers `video.url`; a picture model `images[0].url`.
        $url = (string) ($r->json('video.url') ?: $r->json('images.0.url'));
        if (! $r->successful() || ! str_starts_with($url, 'https://')) return ['status' => 'failed', 'error' => self::failure($r->status(), $r->json())];
        // A clip can be 25 MB: a slow or dropped download is not a failed reel — it is asked for again on the next poll.
        try {
            $clip = Http::timeout(30)->connectTimeout(8)->get($url);
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            return ['status' => 'making'];
        }
        if (! $clip->successful() || $clip->body() === '') return ['status' => 'making'];

        return ['status' => 'ready', 'bytes' => $clip->body()];
    }

    /** Why fal said no, in words a person can act on. */
    public const REAL_PERSON = 'This engine does not accept pictures of real people, and it took the presenter\'s picture for one — so it made nothing and nothing was charged. Choose another engine under "Made by" (Google, MiniMax or Happy Horse), or an invented AI stylist.';

    public static function failure(int $status, mixed $json): string
    {
        $detail = is_array($json) ? ($json['detail'] ?? $json['error'] ?? $json['message'] ?? null) : null;
        if (is_array($detail)) $detail = $detail[0]['msg'] ?? json_encode($detail);
        $said = $detail ? ' fal says: ' . \Illuminate\Support\Str::limit((string) $detail, 200) : '';

        return match (true) {
            // Seedance (ByteDance) will not work from a picture it takes for a real person's — said in plain words.
            (bool) preg_match('/likeness|real (people|person)/i', (string) $detail) => self::REAL_PERSON,
            $status === 401 => 'The video service refused its key (FAL_KEY). Make a new one at fal.ai → API Keys.' . $said,
            $status === 402, $status === 403 => 'The video service\'s prepaid credit has run out or the account is locked — top up at fal.ai → Billing.' . $said,
            $status === 422 => 'The video service would not make this clip (it may have declined a picture or the words).' . $said,
            $status === 429 => 'The video service is busy. Try again in a minute.' . $said,
            default => 'The video service could not make the clip.' . $said,
        };
    }
}
