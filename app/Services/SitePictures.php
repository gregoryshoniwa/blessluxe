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

    /**
     * Three descriptions staff can pick from, written from what is REALLY in that
     * section of the shop (the pieces filed there, newest first) — and, when asked,
     * from what is in fashion online this month. Words only: nothing is rendered,
     * so this costs a fraction of a cent (plus Google's fee per search).
     *
     * @return array{ideas: string[], cost: float, searched: int, based_on: int}
     */
    public static function ideas(string $shape, ?string $tileKey, bool $trends): array
    {
        [$section, $pieces, $kids] = self::sectionFacts($tileKey);

        $system = "You are the creative director of BLESSLUXE, a luxury African fashion house in Zimbabwe, briefing an AI image model. "
            . "Write exactly THREE different picture descriptions for the section named below. Each is one paragraph of 45-70 words describing ONE photograph: "
            . "who or what is in it, what is worn (cut, colour, fabric — drawn from the shop's own pieces listed, never copied word for word), the place, the light, the mood, and the framing. "
            . "Make the three clearly different from each other in setting and mood. World-class editorial quality: specific and visual, no vague praise, no hype words. "
            . "Rules: every person is a grown woman or man — say \"a woman\" or \"a man\", never the word \"adult\"; describe the composition in plain words without quoting ratios or the word \"banner\"; never name a real person, celebrity, designer or brand; no text or logos in the picture. "
            . ($kids ? "This is a CHILDREN'S section: never describe a child or any person — describe the garments themselves, beautifully styled (flat-lay, on a hanger, on a chair). " : '')
            . self::FRAMING[$shape] . ' '
            . ($trends ? "First search Google for what is current in occasion wear and African fashion for " . now()->format('F Y') . " (colours, cuts, fabrics, styling), and let what you find shape the three — but describe it, don't cite it. " : '')
            . "Answer with the three descriptions only, as lines starting \"1.\", \"2.\" and \"3.\" — no titles, no markdown, no sources, nothing before or after.";

        $user = "Section: {$section}\nMonth: " . now()->format('F Y') . " (summer and the festive season in Zimbabwe when it is November-February)\n\n"
            . ($pieces ? "Pieces in this section right now:\n- " . implode("\n- ", $pieces) : 'There are no pieces in this section yet — write for what the section is for.');

        GeminiService::$usageContext = ['surface' => 'site-pictures'];
        $text = app(GeminiService::class)->generateText($system, $user, ['temperature' => 0.9, 'max_output_tokens' => 1200, 'search' => $trends]);
        $usage = GeminiService::$lastUsage;

        // Take the numbered paragraphs; drop markdown, citation marks like [1], and anything that isn't one.
        $ideas = [];
        foreach (preg_split('/\R+(?=\s*\d[.)])/', trim($text)) as $part) {
            if (! preg_match('/^\s*\d[.)]\s*(.+)$/s', $part, $m)) continue;
            $idea = trim(preg_replace(['/\[[\d,\s]+\]/', '/[*_#`]+/', '/\s+/'], ['', '', ' '], $m[1]));
            if (mb_strlen($idea) >= 40) $ideas[] = mb_substr($idea, 0, 1400);
        }
        if (! $ideas) throw new \RuntimeException('No usable ideas came back. Try again.');

        return ['ideas' => array_slice($ideas, 0, 3), 'cost' => round($usage['cost'] ?? 0, 4), 'searched' => (int) ($usage['searches'] ?? 0), 'based_on' => count($pieces)];
    }

    /**
     * What a section is and what is in it. A department's pieces include those
     * sold only as a series — it is still what the department looks like.
     *
     * @return array{0: string, 1: string[], 2: bool}  name, pieces, is it a children's section
     */
    private static function sectionFacts(?string $tileKey): array
    {
        // `tap`, not `when`: handed a closure as its condition, `when` runs it once to
        // evaluate it and again as the callback — the filter would be applied twice.
        $pieces = fn (?\Closure $scope) => DB::table('products as p')->where('p.status', 'published')
            ->tap(fn ($q) => $scope ? $scope($q) : null)->orderByDesc('p.created_at')->limit(14)->get(['p.title', 'p.description'])
            ->map(fn ($p) => trim($p->title . ($p->description ? ' — ' . Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($p->description))), 110) : '')))
            ->unique()->values()->all();

        if ($tileKey && str_starts_with($tileKey, 'heading:')) {
            $heading = DB::table('headings')->where('id', substr($tileKey, 8))->first(['id', 'name']);
            if ($heading) {
                $in = fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('product_catalogue_map as m')
                    ->join('catalogues as c', 'c.id', '=', 'm.catalogue_id')->whereColumn('m.product_id', 'p.id')->where('c.heading_id', $heading->id));

                return ["the {$heading->name} department tile on the home page", $pieces($in), (bool) preg_match('/child|kid|girl|boy|baby/i', $heading->name)];
            }
        }
        if ($tileKey === 'series') {
            // Through the sizes, as the series listing does — a series' pieces are its slots' products.
            $open = fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('pack_slots as s')
                ->join('product_variants as v', 'v.id', '=', 's.variant_id')->join('pack_campaigns as c', 'c.id', '=', 's.pack_campaign_id')
                ->whereColumn('v.product_id', 'p.id')->where('c.status', 'open')->whereNull('c.deleted_at')->whereNull('s.deleted_at'));

            return ['the Series tile on the home page — group buys, where friends each claim a size of the same piece and it ships when every size is taken', $pieces($open), false];
        }
        if ($tileKey === 'hive') {
            return ["the Hive tile on the home page — the shop's community, where members share how they wear their pieces", $pieces(null), false];
        }

        return ['the hero banner at the top of the home page — the first thing every visitor sees', $pieces(null), false];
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
