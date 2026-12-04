<?php

namespace App\Services;

use App\Services\AI\GeminiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * AI-made pictures for the home page — the department tiles and the hero
 * slides — and the library of every one made so far.
 *
 * A render costs money, so three things hold:
 *   - it is only ever made on a press, with the price said first;
 *   - it is KEPT, whether or not it is used, so it can be reused on another
 *     tile or slide without paying again;
 *   - using one never copies or moves it, and taking it off a tile never
 *     deletes it (HomeTilesController only deletes its own uploads). A picture
 *     leaves the library only when staff delete it there, and not while a
 *     tile or a slide is still showing it.
 */
class SitePictures
{
    public const DIR = 'ai/site';
    /** The two shapes the home page uses: a department tile and a hero slide. */
    public const SHAPES = ['3:4', '16:9'];
    public const PER_PAGE = 12;

    /**
     * Added to every request, whatever staff typed. The last line is the shop's
     * standing rule: we don't generate pictures of children — a children's tile
     * shows the clothes.
     */
    private const HOUSE = "Photorealistic luxury fashion editorial photograph for BLESSLUXE, an African fashion house. "
        . "Natural skin texture, real fabric, soft warm light; a cream, gold and blush palette unless told otherwise. "
        . "No text, lettering, logos, watermarks, borders or collage — one single photograph. "
        . "Any person shown is an adult. Never show a child or a minor: if the subject is children's clothing, show the garments on their own, beautifully styled.";

    private const FRAMING = [
        '3:4'  => 'Portrait 3:4. Keep faces and the main subject in the top two-thirds — a title sits across the bottom.',
        '16:9' => 'Wide 16:9 banner. Keep the subject to one side with calm, uncluttered space beside it for a headline.',
    ];

    /** What staff are told a render will cost before they press the button. */
    public static function estimate(): float
    {
        // What the last few really cost, once there are some: the first real one
        // came to $0.098, well above the flat per-image figure used elsewhere.
        $recent = DB::table('site_pictures')->orderByDesc('id')->limit(10)->pluck('cost')->filter(fn ($c) => $c > 0);

        return round($recent->count() ? (float) $recent->avg() : 0.10, 2);
    }

    /** @return array{pictures: array, has_more: bool, estimate: float, spent: float, ready: bool} */
    public static function library(?string $shape = null, ?string $before = null): array
    {
        $rows = DB::table('site_pictures')
            ->when(in_array($shape, self::SHAPES, true), fn ($q) => $q->where('shape', $shape))
            ->when($before, fn ($q) => $q->where('id', '<', $before))
            ->orderByDesc('id')->limit(self::PER_PAGE + 1)->get();
        $used = self::inUse();

        return [
            'pictures' => $rows->take(self::PER_PAGE)->map(fn ($r) => self::shape($r, $used))->values()->all(),
            'has_more' => $rows->count() > self::PER_PAGE,
            'estimate' => self::estimate(),
            'spent'    => round((float) DB::table('site_pictures')->sum('cost'), 2),
            'ready'    => app(GeminiService::class)->isConfigured(),
        ];
    }

    /** Make one. Throws when the model refuses or returns nothing — nothing is saved then. */
    public static function make(string $prompt, string $shape, ?string $by = null): array
    {
        GeminiService::$usageContext = ['surface' => 'site-pictures'];
        $result = app(GeminiService::class)->generateImage(self::HOUSE . "\n" . self::FRAMING[$shape] . "\n\nThe picture: " . trim($prompt), [], $shape);
        if (! $result) throw new \RuntimeException('The model returned no picture. Try wording it differently.');

        $id = (string) Str::ulid();
        DB::table('site_pictures')->insert([
            'id' => $id, 'url' => Media::putRender(self::DIR, $result), 'shape' => $shape, 'prompt' => trim($prompt),
            'cost' => round(GeminiService::$lastUsage['cost'] ?? self::estimate(), 5), 'made_by' => $by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return self::shape(DB::table('site_pictures')->where('id', $id)->first(), self::inUse());
    }

    public static function find(string $id): ?object
    {
        return DB::table('site_pictures')->where('id', $id)->first();
    }

    /** Is this address one of the library's pictures? Such a file outlives the tile it is on. */
    public static function owns(?string $url): bool
    {
        return Media::isUnder($url, self::DIR);
    }

    /** False while a tile or a slide still shows it — the home page must never lose a picture this way. */
    public static function delete(string $id): bool
    {
        $row = self::find($id);
        if (! $row) return true;
        if (isset(self::inUse()[$row->url])) return false;

        DB::table('site_pictures')->where('id', $id)->delete();
        Media::delete($row->url);

        return true;
    }

    /** @return array<string, string> url => where it is showing */
    private static function inUse(): array
    {
        $used = [];
        foreach (HomeTiles::forAdmin() as $tile) {
            foreach ($tile['images'] as $url) $used[$url] ??= $tile['label'] . ' tile';
        }
        foreach (DB::table('announcements')->whereNotNull('media_url')->pluck('media_url') as $url) $used[$url] ??= 'a hero slide';

        return $used;
    }

    private static function shape(object $r, array $used): array
    {
        return [
            'id' => $r->id, 'url' => $r->url, 'shape' => $r->shape, 'prompt' => $r->prompt,
            'cost' => (float) $r->cost,
            'made_at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
            // "the Series tile", "a hero slide" — the first place found; it may be on more.
            'used_on' => $used[$r->url] ?? null,
        ];
    }
}
