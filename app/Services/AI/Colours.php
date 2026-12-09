<?php

namespace App\Services\AI;

use Illuminate\Support\Str;

/**
 * What colours a piece REALLY comes in, for LUXE.
 *
 * She was asked for a suit "in navy blue", said "let me check" and sent links to a piece
 * that isn't navy (the owner's screenshot, Dec 2026) — her tools told her nothing about
 * colour, so she had nothing to check. A colour is only ever on record in one place: the
 * variant ("44 / Black", QuickSeries::variantKey) or the series' own colour(s). A piece
 * with none on record has NO KNOWN COLOUR — she is told so, and must not name one.
 */
class Colours
{
    public const UNKNOWN = 'No colour is on record for this piece. Do NOT name or confirm a colour — say you can\'t confirm it from here and that its photos on the page show it.';

    /** @param iterable<string> $variantTitles */
    public static function fromVariants(iterable $variantTitles): array
    {
        $out = [];
        foreach ($variantTitles as $t) {
            if (! str_contains((string) $t, ' / ')) continue;
            $c = trim(Str::after((string) $t, ' / '));
            if ($c !== '') $out[Str::lower($c)] = $c;
        }

        return array_values($out);
    }

    /** A series: its one colour, the colours buyers pick from, or what its sizes' variants say. */
    public static function ofSeries(object $campaign, iterable $variantTitles = []): array
    {
        if (filled($campaign->colour ?? null)) return [(string) $campaign->colour];
        $picked = array_values(array_filter(array_map(fn ($c) => trim((string) (is_array($c) ? ($c['name'] ?? '') : $c)), (array) ($campaign->colours ?? []))));

        return $picked ?: self::fromVariants($variantTitles);
    }

    /** The two fields every piece LUXE is shown carries. */
    public static function fields(array $colours): array
    {
        return $colours ? ['colours' => $colours] : ['colours' => [], 'colour_note' => self::UNKNOWN];
    }

    /** Does the piece come in the colour asked for? "yes" · "no" · "not on record". "navy" matches "Navy Blue". */
    public static function has(array $colours, array $wanted): string
    {
        if (! $colours) return 'not on record';
        foreach ($wanted as $w) {
            $w = Str::lower(trim((string) $w));
            if ($w === '') continue;
            foreach ($colours as $c) {
                $c = Str::lower($c);
                if (str_contains($c, $w) || str_contains($w, $c) || array_intersect(preg_split('/\s+/', $c), preg_split('/\s+/', $w))) return 'yes';
            }
        }

        return 'no';
    }

    /**
     * The name to greet someone by: not a title and not an initial. "Cde F Venom Mufambi, Esq" was greeted
     * as "Cde" — a title (Comrade), like calling someone "Mr".
     */
    public static function givenName(string $name): string
    {
        $titles = ['cde', 'mr', 'mrs', 'ms', 'miss', 'mx', 'dr', 'prof', 'professor', 'rev', 'reverend', 'pastor', 'bishop', 'apostle', 'prophet', 'sir', 'madam', 'eng', 'engineer', 'hon', 'adv', 'advocate', 'capt', 'col', 'gen', 'sekuru', 'mai', 'baba', 'amai', 'mukoma', 'sisi'];
        foreach (preg_split('/\s+/', trim($name)) as $part) {
            $bare = Str::lower(trim($part, " .,'\""));
            if ($bare === '' || mb_strlen($bare) < 2 || in_array($bare, $titles, true) || ! preg_match('/\p{L}/u', $bare)) continue;

            return trim($part, " .,'\"");
        }

        return '';
    }
}
