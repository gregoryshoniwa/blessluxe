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
 * It needs two things in the environment, and says plainly when they are missing:
 *   GA4_PROPERTY_ID   the property's NUMBER (Admin → Property details), not the G-… tag id
 *   GA4_CREDENTIALS   a Google service account's JSON key (raw or base64) — the Analytics
 *                     Data API enabled on its project, and its e-mail added to the property
 *                     as a Viewer.
 *
 * Never a reason for anything to fail: every problem comes back as a sentence.
 * Built from Google's documentation; not verified against a real property yet.
 */
class Ga4
{
    private const SCOPE = 'https://www.googleapis.com/auth/analytics.readonly';

    public static function configured(): bool
    {
        return self::property() !== '' && self::key() !== null;
    }

    private static function property(): string
    {
        return preg_replace('/\D/', '', (string) config('services.ga4.property'));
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
            return 'Google Analytics is collecting on the site, but its numbers are NOT readable from here yet (the owner has to connect it: GA4_PROPERTY_ID and GA4_CREDENTIALS). Visits, traffic sources, devices and page-by-page drop-off are therefore not on record — ask the owner to read them from analytics.google.com, never assume them.';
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
