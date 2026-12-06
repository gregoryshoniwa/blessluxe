<?php

namespace App\Services\Agents;

/**
 * How long words take to SAY, so a line always finishes inside its clip.
 *
 * A video is paid for by the second and Google cuts speech off when the clip ends:
 * an influencer line of 18–24 words given 8 seconds was cut mid-sentence (Dec 2026).
 * Every spoken line — a reel's voice-over, what she says to camera, a tutorial's
 * narration — is measured here BEFORE anything is paid for, and the prompt tells the
 * model when to start and by when to finish.
 *
 * The pace is a calm advert read (~130 words a minute), with time to breathe in
 * before the first word and a beat of silence after the last.
 */
final class Speech
{
    public const WORDS_PER_SECOND = 2.2;
    public const LEAD = 0.5;   // seconds before the first word
    public const TAIL = 1.0;   // seconds of quiet after the last

    /** Words as they are SAID: "$94.50" is four, "blessluxe.com/track" is five, BLESSLUXE ("Blessluxure") is two. */
    public static function words(string $text): int
    {
        $t = ' ' . $text . ' ';
        $t = preg_replace_callback('/\$\s?(\d[\d,]*)(?:\.(\d{1,2}))?/', fn ($m) => (isset($m[2]) && (int) $m[2] > 0) ? ' w w w w ' : ' w w ', $t);
        $t = preg_replace_callback('/\b[\w-]+(?:\.[a-z]{2,})+(?:\/[\w\/-]*)?/i', fn ($m) => ' ' . str_repeat('w ', substr_count($m[0], '.') * 2 + substr_count(rtrim($m[0], '/'), '/') * 2 + 1), $t);
        $t = preg_replace('/\bblessluxe\b/i', 'w w', $t);
        $t = preg_replace('/[^\p{L}\p{N}\'’\s-]+/u', ' ', $t);

        return count(preg_split('/\s+/', trim($t), -1, PREG_SPLIT_NO_EMPTY));
    }

    /** About how many seconds it takes to say. */
    public static function seconds(string $text): float
    {
        return round(self::words($text) / self::WORDS_PER_SECOND, 1);
    }

    /** The most words that fit in a clip of this length (with a breath before and quiet after). */
    public static function room(float $seconds, float $lead = self::LEAD, float $tail = self::TAIL): int
    {
        return max(0, (int) floor(($seconds - $lead - $tail) * self::WORDS_PER_SECOND));
    }

    /** The clip length a line needs, between $min and $max seconds. */
    public static function needs(string $text, int $min, int $max): int
    {
        return max($min, min($max, (int) ceil(self::words($text) / self::WORDS_PER_SECOND + self::LEAD + self::TAIL)));
    }

    /** The words the model is told about timing. */
    public static function pacing(string $text, float $seconds, float $lead = self::LEAD): string
    {
        $end = rtrim(rtrim(number_format($seconds - self::TAIL, 1), '0'), '.');

        return "TIMING: the words take about " . self::seconds($text) . " seconds at a natural, lively pace. Start speaking at about {$lead} seconds and finish the LAST word by {$end} seconds — the whole line must be said before the clip ends; never cut off mid-sentence, never trail into the end.";
    }

    /**
     * Shorten a line that is too long by dropping whole sentences from the end,
     * keeping at least one. A line still too long is returned as it is (and refused
     * when a reel is started, with the reason).
     */
    public static function fit(string $text, int $maxWords): string
    {
        $text = trim($text);
        while (self::words($text) > $maxWords) {
            $parts = preg_split('/(?<=[.!?])\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
            if (count($parts) < 2) break;
            array_pop($parts);
            $text = implode(' ', $parts);
        }

        return $text;
    }

    /** The sentence a person reads when a line will not fit. */
    public static function tooLong(string $what, string $text, int $room, string $where): string
    {
        return "{$what} is " . self::words($text) . ' words — about ' . self::seconds($text) . " seconds to say — but {$where} has room for {$room}. Shorten it so it isn't cut off (nothing has been paid for).";
    }
}
