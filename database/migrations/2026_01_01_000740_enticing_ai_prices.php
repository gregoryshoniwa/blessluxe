<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner found the first AI prices too dear (Dec 2026): a fitting 50c → 25c, videos
 * $1.00 · $1.20 · $2.00 · $3.50 → $0.60 · $0.70 · $1.20 · $2.50, an affiliate's AI use 10c → 5c.
 * Only a price still at its OLD default is moved — one staff already changed is theirs.
 */
return new class extends Migration
{
    public function up(): void
    {
        $change = function (string $key, \Closure $fn) {
            $raw = json_decode((string) DB::table('settings')->where('key', $key)->value('value'), true);
            if (! is_array($raw)) return;
            DB::table('settings')->where('key', $key)->update(['value' => json_encode($fn($raw)), 'updated_at' => now()]);
        };
        $change('fitting_room', function (array $s) {
            if ((int) ($s['price_cents'] ?? 50) === 50) $s['price_cents'] = 25;
            foreach (['google' => [100, 60], 'h3' => [120, 70], 'horse' => [200, 120], 'seedance' => [350, 250]] as $engine => [$old, $new]) {
                if ((int) ($s['video_prices'][$engine] ?? $old) === $old) $s['video_prices'][$engine] = $new;
            }

            return $s;
        });
        $change('affiliate_own', function (array $s) {
            if ((int) ($s['ai_cents'] ?? 10) === 10) $s['ai_cents'] = 5;

            return $s;
        });
    }

    public function down(): void
    {
    }
};
