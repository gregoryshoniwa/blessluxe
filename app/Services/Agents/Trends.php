<?php

namespace App\Services\Agents;

use App\Services\AI\GeminiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * What is trending in Zimbabwe right now — in fashion, on TikTok and Instagram,
 * and in the season (weddings, graduations, church, the festive season…) — so a
 * reel is made the way people there are posting this week, not the way an
 * advert would be.
 *
 * ONE Google search a day at most (the text model with Search grounding, about
 * 2 cents), budgeted like everything the agents do, and kept in `settings` for
 * the day. A failed search keeps yesterday's notes; none at all just means the
 * reel plan is written without them.
 *
 * The notes are IDEAS for a video, never facts about a piece: they shape the
 * setting, the moves, the energy and the music style — never a claim, a price,
 * a real person's name or a copyrighted song.
 */
class Trends
{
    public const KEY = 'agents.trends';

    /** @return array{date: ?string, notes: list<string>, cost: float} */
    public static function cached(): array
    {
        $t = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);

        return ['date' => $t['date'] ?? null, 'notes' => array_values(array_filter((array) ($t['notes'] ?? []), 'is_string')), 'cost' => (float) ($t['cost'] ?? 0)];
    }

    /** Today's notes, searched for at most once a Harare day. @return list<string> */
    public static function today(): array
    {
        $cached = self::cached();
        $today = now(Agents::TIMEZONE)->toDateString();
        if ($cached['date'] === $today || ! Agents::settings()['reel_trends']) return $cached['notes'];

        try {
            Agents::requireBudget(0.05);
            GeminiService::$usageContext = ['surface' => Agents::SURFACE];
            GeminiService::$lastUsage = null;
            $month = now(Agents::TIMEZONE)->format('F Y');
            $text = (new GeminiService())->generateText(
                'You are a social media trend researcher for a fashion boutique in Harare, Zimbabwe. Search the web first, then answer.',
                "What is trending RIGHT NOW ({$month}) for short fashion videos aimed at Zimbabweans: popular TikTok and Instagram Reel formats and transitions, dance or walk styles, music GENRES (no song titles or artist names), occasions and seasons people are dressing for, places and settings in Harare and Bulawayo that look good on camera, and fashion and colour trends. Give 6 to 8 short, concrete ideas a video director could use, one per line, each starting with \"- \". No names of real people, no song titles, no brands.",
                ['search' => true, 'temperature' => 0.6, 'max_output_tokens' => 700],
            );
            $cost = (float) (GeminiService::$lastUsage['cost'] ?? 0);
        } catch (\Throwable $e) {
            Log::info('[agents] no trends today', ['why' => $e->getMessage()]);

            return $cached['notes'];
        } finally {
            GeminiService::$usageContext = [];
        }

        $notes = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim(preg_replace(['/^[-*•\d.)\s]+/u', '/\[[\d,\s]+\]/', '/[*_#`]+/'], '', $line));
            if (mb_strlen($line) >= 15) $notes[] = Str::limit($line, 220, '…');
        }
        $notes = array_slice($notes, 0, 8) ?: $cached['notes'];
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(['date' => $today, 'notes' => $notes, 'cost' => round($cost, 4)]), 'updated_at' => now()]);

        return $notes;
    }
}
