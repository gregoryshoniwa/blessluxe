<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Reads the shop's Google Analytics (GA4 Data API) so the War Room's IT team
 * works from what visitors really did. READ-ONLY, totals only — GA holds no
 * names, and none are asked for.
 *
 * Two ways in, and it says plainly when neither is there:
 *   1. A PERSON SIGNS IN WITH GOOGLE (War Room → Settings → Connect Google Analytics) — the
 *      usual way: Google organisations now forbid service-account keys by default (the owner
 *      hit `iam.managed.disableServiceAccountKeyCreation`). It is the YouTube connection's
 *      own OAuth client with the read-only analytics scope; the refresh token is kept
 *      encrypted in `settings` (`war_room.ga4`) and the property is found from the account
 *      (GA4_PROPERTY_ID, when set, wins).
 *   2. GA4_PROPERTY_ID + GA4_CREDENTIALS (a service account's JSON key, raw or base64, the
 *      account a Viewer on the property) — where keys are allowed.
 * Either way the Google Analytics Data API must be enabled on the Google Cloud project
 * (and the Admin API, for the property to be found by itself).
 *
 * Never a reason for anything to fail: every problem comes back as a sentence.
 * Built from Google's documentation; not verified against a real property yet.
 */
class Ga4
{
    private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    public const KEY = 'war_room.ga4';

    public static function configured(): bool
    {
        return self::property() !== '' && (self::stored() !== null || self::key() !== null);
    }

    private static function property(): string
    {
        return preg_replace('/\D/', '', (string) (config('services.ga4.property') ?: (self::stored()['property'] ?? '')));
    }

    // ─── Signing in with Google ────────────────────────────────────

    public static function canConnect(): bool
    {
        return filled(config('services.youtube.client_id')) && filled(config('services.youtube.client_secret'));
    }

    /** Must be, to the letter, an "Authorised redirect URI" on the OAuth client. */
    public static function redirectUri(): string
    {
        return rtrim((string) config('app.url'), '/') . '/api/admin/war-room/analytics/callback';
    }

    public static function authorizeUrl(string $state): string
    {
        return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => config('services.youtube.client_id'), 'redirect_uri' => self::redirectUri(), 'response_type' => 'code',
            'scope' => self::SCOPE, 'access_type' => 'offline', 'prompt' => 'consent', 'state' => $state,
        ]);
    }

    /** Trade the code for a lasting connection and find the shop's property. */
    public static function connect(string $code, ?string $by = null): array
    {
        $t = self::grant(['code' => $code, 'grant_type' => 'authorization_code', 'redirect_uri' => self::redirectUri()]);
        if (empty($t['refresh_token'])) throw new \RuntimeException('Google did not give a lasting connection. Remove BLESSLUXE under myaccount.google.com → Security → Third-party access, then connect again.');
        if (! str_contains((string) ($t['scope'] ?? ''), 'analytics.readonly')) throw new \RuntimeException('The Google account did not allow reading Analytics. Connect again and tick the box it shows.');

        // Which property? The one named in the environment, else the account's own — "BLESSLUXE" first.
        $property = preg_replace('/\D/', '', (string) config('services.ga4.property'));
        $name = null;
        $found = [];
        try {
            $r = Http::withToken($t['access_token'])->timeout(12)->get('https://analyticsadmin.googleapis.com/v1beta/accountSummaries', ['pageSize' => 200]);
            foreach ((array) $r->json('accountSummaries') as $a) {
                foreach ((array) ($a['propertySummaries'] ?? []) as $p) $found[preg_replace('/\D/', '', (string) ($p['property'] ?? ''))] = (string) ($p['displayName'] ?? '');
            }
            if (! $r->successful()) Log::warning('[ga4] properties could not be listed', ['error' => $r->json('error.message')]);
        } catch (\Throwable $e) {
            Log::warning('[ga4] properties could not be listed', ['error' => $e->getMessage()]);
        }
        unset($found['']);
        if ($property === '' && $found) {
            $ours = array_filter($found, fn ($n) => stripos($n, 'blessluxe') !== false) ?: $found;
            $property = (string) array_key_first($ours);
        }
        if ($property === '') throw new \RuntimeException('Signed in, but no Analytics property could be found for that Google account. Sign in with the account that owns the BLESSLUXE property, and enable the "Google Analytics Admin API" on the Google Cloud project (or set GA4_PROPERTY_ID).');
        $name = $found[$property] ?? null;

        self::save($t + ['property' => $property, 'property_name' => $name, 'connected_at' => now()->toIso8601String(), 'connected_by' => $by]);
        Cache::forget('ga4:summary');

        return self::connection();
    }

    public static function disconnect(): void
    {
        $s = self::stored();
        \Illuminate\Support\Facades\DB::table('settings')->where('key', self::KEY)->delete();
        Cache::forget('ga4:summary');
        if ($s) {
            try { Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/revoke', ['token' => $s['refresh_token']]); } catch (\Throwable) { /* forgetting never waits on Google */ }
        }
    }

    /** For the page. Never a token: what is connected, or how to. */
    public static function connection(): array
    {
        $s = self::stored();

        return [
            'can_connect' => self::canConnect(), 'connected' => self::configured(), 'by_key' => ! $s && self::key() !== null && self::property() !== '',
            'property' => self::property() ?: null, 'property_name' => $s['property_name'] ?? null, 'connected_at' => $s['connected_at'] ?? null,
            'redirect_uri' => self::redirectUri(),
        ];
    }

    private static function stored(): ?array
    {
        try {
            $raw = \Illuminate\Support\Facades\DB::table('settings')->where('key', self::KEY)->value('value');
            if (! $raw) return null;
            $s = json_decode(\Illuminate\Support\Facades\Crypt::decryptString((string) json_decode((string) $raw, true)), true);
        } catch (\Throwable) {
            return null;
        }

        return is_array($s) && ! empty($s['refresh_token']) ? $s : null;
    }

    private static function save(array $s): void
    {
        \Illuminate\Support\Facades\DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(\Illuminate\Support\Facades\Crypt::encryptString(json_encode($s))), 'updated_at' => now()]);
    }

    private static function grant(array $grant): array
    {
        $r = Http::asForm()->acceptJson()->timeout(20)->post('https://oauth2.googleapis.com/token', $grant + [
            'client_id' => config('services.youtube.client_id'), 'client_secret' => config('services.youtube.client_secret'),
        ]);
        $j = (array) $r->json();
        if (! $r->successful() || empty($j['access_token'])) {
            throw new \RuntimeException(($j['error'] ?? '') === 'invalid_grant'
                ? 'Google no longer accepts the connection. Connect Google Analytics again.'
                : 'Google would not connect the account: ' . \Illuminate\Support\Str::limit((string) ($j['error_description'] ?? $j['error'] ?? 'HTTP ' . $r->status()), 160));
        }

        return array_filter(['access_token' => (string) $j['access_token'], 'refresh_token' => $j['refresh_token'] ?? null, 'scope' => (string) ($j['scope'] ?? '')])
            + ['access_expires_at' => now()->addSeconds(max(60, (int) ($j['expires_in'] ?? 3600)))->toIso8601String()];
    }

    /** The service account's key, however it was pasted. */
    private static function key(): ?array
    {
        $raw = trim((string) config('services.ga4.credentials'));
        if ($raw === '') return null;
        $json = json_decode($raw, true) ?: json_decode((string) base64_decode($raw, true), true);

        return is_array($json) && ! empty($json['client_email']) && ! empty($json['private_key']) ? $json : null;
    }

    /** What the last 7 and 28 days looked like, as plain lines. Cached three hours. */
    public static function summary(): string
    {
        if (! self::configured()) {
            return 'Google Analytics is collecting on the site, but its numbers are NOT readable from here yet (the owner connects it under Settings in the War Room: Connect Google Analytics). Visits, traffic sources, devices and page-by-page drop-off are therefore not on record — ask the owner to read them from analytics.google.com, never assume them.';
        }

        return Cache::remember('ga4:summary', now()->addHours(3), function () {
            try {
                return self::read();
            } catch (\Throwable $e) {
                Log::warning('[ga4] could not be read', ['error' => $e->getMessage()]);

                return 'Google Analytics could not be read just now (' . \Illuminate\Support\Str::limit($e->getMessage(), 160) . '). Its numbers are not on record for this answer.';
            }
        });
    }

    private static function read(): string
    {
        $week = ['startDate' => '7daysAgo', 'endDate' => 'yesterday'];
        $month = ['startDate' => '28daysAgo', 'endDate' => 'yesterday'];
        $report = fn (array $dims, array $metrics, array $range, int $limit = 8) => [
            'dateRanges' => [$range],
            'dimensions' => array_map(fn ($d) => ['name' => $d], $dims),
            'metrics' => array_map(fn ($m) => ['name' => $m], $metrics),
            'orderBys' => [['metric' => ['metricName' => $metrics[0]], 'desc' => true]],
            'limit' => $limit,
        ];

        $r = Http::withToken(self::token())->timeout(12)->post(
            'https://analyticsdata.googleapis.com/v1beta/properties/' . self::property() . ':batchRunReports',
            ['requests' => [
                $report([], ['sessions', 'totalUsers', 'newUsers', 'engagementRate', 'averageSessionDuration', 'screenPageViews'], $week, 1),
                $report([], ['sessions', 'totalUsers', 'newUsers', 'engagementRate', 'averageSessionDuration', 'screenPageViews'], $month, 1),
                $report(['sessionDefaultChannelGroup'], ['sessions'], $month),
                $report(['deviceCategory'], ['sessions', 'engagementRate'], $month, 4),
                $report(['pagePath'], ['screenPageViews', 'engagementRate'], $month, 12),
            ]],
        );
        if (! $r->successful()) throw new \RuntimeException((string) ($r->json('error.message') ?: 'HTTP ' . $r->status()));
        $reports = (array) $r->json('reports');

        // The funnel is its own call: a batch takes five reports.
        $f = Http::withToken(self::token())->timeout(12)->post(
            'https://analyticsdata.googleapis.com/v1beta/properties/' . self::property() . ':batchRunReports',
            ['requests' => [
                $report(['eventName'], ['eventCount'], $month, 50) + ['dimensionFilter' => ['filter' => ['fieldName' => 'eventName', 'inListFilter' => ['values' => ['add_to_cart', 'begin_checkout', 'purchase']]]]],
                $report(['country'], ['sessions'], $month, 6),
            ]],
        );
        $more = $f->successful() ? (array) $f->json('reports') : [];

        $rows = fn (?array $rep) => array_map(fn ($row) => array_merge(array_column($row['dimensionValues'] ?? [], 'value'), array_column($row['metricValues'] ?? [], 'value')), (array) ($rep['rows'] ?? []));
        $totals = function (?array $rep, string $label) use ($rows) {
            $t = $rows($rep)[0] ?? null;
            if (! $t) return "{$label}: no visits recorded.";

            return sprintf('%s: %d visits by %d people (%d new), %d page views, %d%% of visits engaged, average visit %ds.', $label, $t[0], $t[1], $t[2], $t[5], round(((float) $t[3]) * 100), round((float) $t[4]));
        };
        $list = fn (?array $rep, callable $line) => implode(' · ', array_map($line, $rows($rep))) ?: 'nothing recorded';

        $events = array_column($rows($more[0] ?? null), 1, 0);

        return implode("\n", [
            'From Google Analytics (read live; yesterday is the last full day).',
            $totals($reports[0] ?? null, 'Last 7 days'),
            $totals($reports[1] ?? null, 'Last 28 days'),
            'Where visits came from (28 days): ' . $list($reports[2] ?? null, fn ($x) => "{$x[0]} {$x[1]}"),
            'Devices (28 days): ' . $list($reports[3] ?? null, fn ($x) => "{$x[0]} {$x[1]} visits, " . round(((float) $x[2]) * 100) . '% engaged'),
            'Most-viewed pages (28 days): ' . $list($reports[4] ?? null, fn ($x) => "{$x[0]} {$x[1]} views"),
            'Funnel events (28 days): added to bag ' . (int) ($events['add_to_cart'] ?? 0) . ', started checkout ' . (int) ($events['begin_checkout'] ?? 0) . ', purchase ' . (int) ($events['purchase'] ?? 0) . '.',
            'Countries (28 days): ' . $list($more[1] ?? null, fn ($x) => "{$x[0]} {$x[1]}"),
            'A shopper who switched analytics off on the privacy page is not counted.',
        ]);
    }

    /** A one-hour access token for the service account (a signed JWT exchanged at Google). */
    private static function token(): string
    {
        // A person signed in: their connection, renewed under a lock (the refresh token itself never changes).
        if ($s = self::stored()) {
            if (! empty($s['access_token']) && now()->addMinutes(5)->lt($s['access_expires_at'])) return $s['access_token'];

            return Cache::lock('ga4.refresh', 30)->block(10, function () {
                $s = self::stored();
                if (! empty($s['access_token']) && now()->addMinutes(5)->lt($s['access_expires_at'])) return $s['access_token'];
                $t = self::grant(['grant_type' => 'refresh_token', 'refresh_token' => $s['refresh_token']]);
                self::save($t + $s);

                return $t['access_token'];
            });
        }

        return Cache::remember('ga4:token', now()->addMinutes(50), function () {
            $k = self::key();
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $now = time();
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
                'iss' => $k['client_email'], 'scope' => self::SCOPE, 'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            if (! openssl_sign($unsigned, $sig, $k['private_key'], OPENSSL_ALGO_SHA256)) throw new \RuntimeException('the service account key could not sign');
            $r = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned . '.' . $b64($sig),
            ]);
            if (! $r->successful() || ! $r->json('access_token')) throw new \RuntimeException('Google refused the service account: ' . ($r->json('error_description') ?: 'HTTP ' . $r->status()));

            return (string) $r->json('access_token');
        });
    }
}
