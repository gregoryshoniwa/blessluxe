<?php

namespace App\Services;

use App\Http\Controllers\Api\Admin\AdminPackController;
use App\Models\PackCampaign;
use App\Models\PackDefinition;
use App\Models\PackSlot;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;
use App\Models\Supplier;
use App\Models\VariantPrice;
use App\Services\AI\GeminiService;
use App\Support\Sizes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A supplier's post (Telegram / WhatsApp) → a live series, in one form.
 *
 * What a post means, in the trade's own words: "Seri 60$" is the price PER
 * PIECE when you take the whole size run (one of each size) — that is what we
 * pay, so it is the cost. "One piece 85$" is their single-piece price; we keep
 * it for reference only. Sizes like "38-40-42-44 AND 44-46-48-50" are two runs,
 * and each run becomes its own series. Series are imports: no stock is kept.
 */
class QuickSeries
{
    public const KEY = 'quick.series';
    public const ORIGINS = ['TR' => 'Turkey', 'CN' => 'China', 'AE' => 'Dubai (UAE)', 'ZA' => 'South Africa', 'OT' => 'Somewhere else'];
    public const OPEN_DAYS = [7, 14, 21, 30];

    /** Shared by every member of staff: the margin last used is the next default. */
    public static function settings(): array
    {
        $raw = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);

        return ['margin' => (int) ($raw['margin'] ?? 40), 'fixed' => (float) ($raw['fixed'] ?? 0), 'open_days' => (int) ($raw['open_days'] ?? 14),
            // What the shop's transporter charges to bring a kilo in, clearance included (US$15 from Turkey, Dec 2026).
            'ship_rate' => (float) ($raw['ship_rate'] ?? self::SHIP_RATE)];
    }

    /**
     * Set while an AFFILIATE is using the quick form for their own stock (`['affiliate_id' =>, 'courier_id' =>]`):
     * the piece is created theirs, its supplier is kept apart from the shop's, and the shop's own form defaults
     * are left alone. Null for staff.
     */
    public static ?array $seller = null;

    /** Where an AI call from the form is booked: staff's own use, or an affiliate's paid one (AiProfit reads it). */
    public static function surface(): string
    {
        return self::$seller ? AiProfit::AFFILIATE_SURFACE : 'quick_series';
    }

    private static function remember(int $margin, float $fixed, ?int $days, ?float $shipRate = null): void
    {
        if (self::$seller) return;
        $days ??= self::settings()['open_days'];        // a product save mustn't reset the series deadline
        $shipRate ??= self::settings()['ship_rate'];    // …nor the transport rate, when this save didn't say one
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode(['margin' => $margin, 'fixed' => $fixed, 'open_days' => $days, 'ship_rate' => $shipRate]), 'updated_at' => now()]);
    }

    public const SHIP_RATE = 15.0;

    /**
     * What it costs to bring ONE piece in: its weight × the transporter's rate per
     * kilo, in cents. Zero when no weight was given (older pieces, local stock).
     *
     * IT IS NOT IN THE PRICE. The price a shopper sees is the piece's own (what we
     * pay the supplier plus our markup); its shipping is ADDED AT CHECKOUT as its
     * own line, paid up front with the order — the owner's decision (Dec 2026), so
     * the low price brings people to the checkout. In a series it is each buyer's
     * SHARE of the run's transport: the run travels as one consignment billed by
     * weight, so four 1.5 kg suits at $15 a kilo cost $90 to bring in — $22.50
     * added at checkout for each size. No profit is made on it. A piece with no
     * weight has nothing added, and says shipping is paid on collection.
     * Kept in `metadata.quick.shipping`; read back with shippingShare().
     */
    public static function shippingCents(array $d): int
    {
        $weight = (float) ($d['weight'] ?? 0);
        $rate = isset($d['ship_rate']) && $d['ship_rate'] !== '' && $d['ship_rate'] !== null ? (float) $d['ship_rate'] : self::settings()['ship_rate'];

        return $weight > 0 && $rate > 0 ? (int) round($weight * $rate * 100) : 0;
    }

    /** The transport part of what was typed into the form, kept with the rest so Edit shows it again. */
    public static function shippingMeta(array $d): array
    {
        $cents = self::shippingCents($d);

        return $cents ? ['weight' => (float) $d['weight'], 'ship_rate' => round($cents / 100 / (float) $d['weight'], 2), 'shipping' => $cents] : [];
    }

    /** A piece's shipping, in cents, ADDED AT CHECKOUT — null when it has none (then it is paid on collection). */
    public static function shippingShare(?Product $product): ?int
    {
        $cents = (int) (($product?->metadata ?? [])['quick']['shipping'] ?? 0);

        return $cents > 0 ? $cents : null;
    }

    /**
     * A rough packed weight for ONE piece, from its name and description (and a
     * photo when there is one). An ESTIMATE staff can change — the supplier's own
     * figure always wins. Saves nothing; a fraction of a cent.
     *
     * @return array{weight: float, why: string, ai_cost: float}
     */
    public static function estimateWeight(string $title, ?string $description, ?array $image = null): array
    {
        $system = 'You estimate the PACKED SHIPPING WEIGHT of one garment for an importer who pays freight per kilogram. '
            . 'Answer for ONE piece (one complete set if it is sold as a set), folded in a thin plastic bag, with no hanger and no box. '
            . 'Typical figures: men\'s two-piece suit 1.1–1.4 kg; three-piece suit 1.4–1.8 kg; safari suit 0.9–1.2 kg; heavy or lined coat 1.5–2.5 kg; blazer 0.6–0.9 kg; trousers 0.4–0.6 kg; shirt or blouse 0.2–0.3 kg; '
            . 'light summer dress 0.3–0.5 kg; lined or occasion maxi dress 0.6–1.0 kg; dress with a full tulle or layered skirt 0.9–1.5 kg; women\'s two-piece set (blazer + trousers, top + skirt) 0.7–1.1 kg; three-piece set 0.9–1.3 kg; kaftan set 0.4–0.7 kg; children\'s outfit 0.2–0.5 kg. '
            . 'Heavier fabrics (wool, tweed, jacquard, lined satin, beading, sequins) sit at the top of a range; chiffon, linen and unlined cotton at the bottom. '
            . 'Answer with JSON only: {"weight_kg": number with two decimals, "why": one short sentence naming the garment type and fabric you assumed}.';
        $raw = (new GeminiService())->generateText($system, "Piece: {$title}\n" . ($description ? "Description: {$description}\n" : '') . 'Estimate now.', array_filter([
            'json_mode' => true, 'temperature' => 0.1, 'max_output_tokens' => 200, 'images' => $image ? [$image] : null,
        ]));
        $a = json_decode(preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($raw)), true) ?: [];
        $kg = (float) ($a['weight_kg'] ?? 0);
        if ($kg <= 0 || $kg > 20) throw new \RuntimeException('No sensible weight came back. Type it in, or ask the supplier.');

        return ['weight' => round($kg, 2), 'why' => Str::limit(trim((string) ($a['why'] ?? '')), 200, '…'), 'ai_cost' => round((float) (GeminiService::$lastUsage['cost'] ?? 0), 5)];
    }

    /** Catalogues as "Men › Suits", for the form and for the reader to choose from. */
    public static function catalogues(): array
    {
        return DB::table('catalogues as c')->join('headings as h', 'h.id', '=', 'c.heading_id')
            ->where('h.is_sale', false)->orderBy('h.rank')->orderBy('c.rank')
            ->get(['c.id', 'c.name', 'h.name as heading'])
            ->map(fn ($c) => ['id' => $c->id, 'label' => "{$c->heading} › {$c->name}"])->all();
    }

    /**
     * Read one or more screenshots of a post and fill the form. Never saves
     * anything — staff check every field, then press Publish.
     *
     * @param  array<int, array{base64: string, mime: string}>  $images
     */
    public static function read(array $images): array
    {
        $cats = self::catalogues();
        $catList = implode("\n", array_map(fn ($c) => "{$c['id']} = {$c['label']}", $cats));
        $suppliers = Supplier::orderByDesc('updated_at')->limit(50)->pluck('name')->implode(', ');

        $system = <<<TXT
You read wholesale clothing posts that suppliers share in Telegram channels and WhatsApp groups, and turn them into a product listing for BLESSLUXE, a fashion shop in Zimbabwe.

How to read a post:
- "Seri", "Seri fiyatı", "série", "series price" = the price PER PIECE when buying the whole size run. That is the COST. If there is only one price, that is the cost.
- "One piece", "tek", "pièce", "single" = their price for a single piece. Report it separately; it is NOT the cost.
- Sizes: list every size the post offers. "46 48 50 52 54 56 & 58 60" is ONE run of eight sizes. "38-40-42-44 AND 44-46-48-50" is TWO runs (two separate lists). Babywear like "0-3/3-6/6-9 Ay/Month" is one run: ["0-3M","3-6M","6-9M"]. Letters stay letters: S, M, L, XL.
- The supplier is the channel/group sender's name shown on the post (e.g. "Mario casas mens wear"), or the brand printed on the picture (e.g. "Mini Cayzen"). Their phone number if one is visible, in international form.
- Origin: Turkish words (Ay, Bebeğim, fiyatı), a +90 number or Turkish brands → TR. Chinese text or +86 → CN. Otherwise null.
- Write the title and description in English for shoppers. Title: short and specific, no supplier name, no codes, no prices, no emoji (e.g. "Three-Piece Check Suit"). Description: 2–3 warm sentences on what it is, the fabric and the feel, then a line listing what's included if it is a set. Never mention prices, the supplier or wholesale.
- Model/article numbers printed on the picture (e.g. 2095) go in "reference".
- Pick the single best catalogue id from the list for where this belongs (men's suits → a Men catalogue; babywear → Children). null if none fits.
- Currency: the currency of the prices ("USD" for $).
- "weight_kg": your ESTIMATE of what ONE piece (one whole set, if it is a set) weighs packed for air freight, folded in a thin bag with no hanger — e.g. a three-piece suit about 1.5, a two-piece suit 1.2, a lined occasion dress 0.8, a light dress 0.4, a blazer-and-trousers set 0.9, babywear 0.3. Use a weight the post states if it states one.
Suppliers we already use (reuse the exact spelling if it is one of them): {$suppliers}

Catalogues:
{$catList}

Reply with JSON only:
{"title": string, "description": string, "cost": number|null, "single_price": number|null, "currency": string|null, "supplier_name": string|null, "supplier_phone": string|null, "origin": "TR"|"CN"|"AE"|"ZA"|null, "size_runs": [[string]], "catalogue_id": string|null, "reference": string|null, "colours": [string], "weight_kg": number|null, "confidence_note": string|null}
"confidence_note" says, in one short sentence, anything you were unsure of (null if nothing).
TXT;

        GeminiService::$usageContext = ['surface' => self::surface()];
        $spent = 0.0;                      // a retried read costs twice — both are counted
        $ask = function () use ($system, $images, &$spent) {
            GeminiService::$lastUsage = null;
            try {
                return (new GeminiService())->generateText($system, 'Read this post.', ['images' => $images, 'json_mode' => true, 'temperature' => 0.2]);
            } finally {
                $spent += GeminiService::$lastUsage['cost'] ?? 0;
            }
        };
        try {
            $raw = $ask();
        } catch (\RuntimeException $e) {
            // Google's "busy" answers (429/5xx) usually clear in a moment — one retry.
            if (! preg_match('~error: (429|5\d\d)~', $e->getMessage())) throw $e;
            sleep(2);
            $raw = $ask();
        }
        $d = json_decode(preg_replace('~^```(?:json)?|```$~m', '', trim($raw)), true);
        if (! is_array($d)) throw new \RuntimeException('The reader could not make sense of that picture.');

        $validCat = collect($cats)->pluck('id')->contains($d['catalogue_id'] ?? null);
        $origin = strtoupper((string) ($d['origin'] ?? ''));
        $supplier = ! empty($d['supplier_name']) ? Supplier::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($d['supplier_name']))])->first() : null;

        return [
            'title'          => Str::limit(trim((string) ($d['title'] ?? '')), 120, ''),
            'description'    => trim((string) ($d['description'] ?? '')),
            'cost'           => is_numeric($d['cost'] ?? null) ? round((float) $d['cost'], 2) : null,
            'single_price'   => is_numeric($d['single_price'] ?? null) ? round((float) $d['single_price'], 2) : null,
            'currency'       => strtoupper((string) ($d['currency'] ?? 'USD')) ?: 'USD',
            'supplier'       => $supplier
                ? ['id' => $supplier->id, 'name' => $supplier->name, 'phone' => $supplier->phone, 'link' => $supplier->link]
                : ['id' => null, 'name' => trim((string) ($d['supplier_name'] ?? '')), 'phone' => trim((string) ($d['supplier_phone'] ?? '')), 'link' => ''],
            'origin'         => array_key_exists($origin, self::ORIGINS) ? $origin : ($supplier->country ?? null),
            // A one-size run is kept here so staff SEE it and add the rest; publishing needs two.
            'size_runs'      => self::cleanRuns($d['size_runs'] ?? [], 1),
            'catalogue_ids'  => $validCat ? [$d['catalogue_id']] : [],
            'reference'      => trim((string) ($d['reference'] ?? '')) ?: null,
            'colours'        => array_values(array_filter(array_map('strval', (array) ($d['colours'] ?? [])))),
            // A rough packed weight for one piece — staff check it; the supplier's figure always wins.
            'weight'         => is_numeric($d['weight_kg'] ?? null) && (float) $d['weight_kg'] > 0 && (float) $d['weight_kg'] <= 20 ? round((float) $d['weight_kg'], 2) : null,
            'note'           => trim((string) ($d['confidence_note'] ?? '')) ?: null,
            'ai_cost'        => round($spent, 5),           // USD, from Google's own token counts
        ];
    }

    /** How a size and a colour are written as ONE variant: "44 / Black". Size first, so it still sorts by size. */
    public static function variantKey(string $size, ?string $colour): string
    {
        return $colour ? "{$size} / {$colour}" : $size;
    }

    /**
     * Colours as staff (or the reader) gave them: distinct names, each with the
     * photo that shows it, if one does. A single colour is not a choice, so one
     * name alone still counts — the series is then named for it.
     *
     * @return list<array{name: string, photo: ?int}>
     */
    public static function cleanColours(mixed $colours): array
    {
        $out = [];
        foreach (is_array($colours) ? $colours : [] as $c) {
            $name = is_array($c) ? ($c['name'] ?? '') : $c;
            // No "/" in a name: it is the separator inside a variant's title.
            $name = Str::limit(trim(preg_replace('~\s+~', ' ', str_replace(['/', '\\'], ' ', (string) $name))), 30, '');
            if ($name === '' || isset($out[mb_strtolower($name)])) continue;
            $photo = is_array($c) && is_numeric($c['photo'] ?? null) ? (int) $c['photo'] : null;
            $out[mb_strtolower($name)] = ['name' => Str::title($name), 'photo' => $photo];
        }

        return array_slice(array_values($out), 0, 12);
    }

    /**
     * Look at the product photos and say which colour of the piece each one
     * shows. Saves nothing — it fills the form's colours for staff to check.
     *
     * @param  array<int, array{base64: string, mime: string}>  $images  the photos, in the form's order
     * @return array{colours: list<array{name: string, photo: int}>, ai_cost: float}
     */
    public static function colours(array $images): array
    {
        $system = <<<TXT
You are shown the product photos of ONE clothing item that a shop is about to list. The photos are numbered from 0 in the order given. Some show the same garment in different colours; some may be detail shots, size charts or collages.

For each photo that clearly shows the garment in ONE colourway, name that colour the way a shop would on a colour button: one or two plain English words ("Black", "Navy", "Beige", "Burgundy", "Light Blue"). If a garment has a constant part (for example a denim top on every version) and a part that changes, name the part that CHANGES. Use the same name for photos showing the same colour. Leave out photos that show several colours at once, close-ups where the colour is unclear, and size charts.

Reply with JSON only: {"colours":[{"photo": 0, "name": "Black"}]}
TXT;
        GeminiService::$usageContext = ['surface' => self::surface()];
        GeminiService::$lastUsage = null;
        try {
            $raw = (new GeminiService())->generateText($system, 'Name the colour in each photo.', ['images' => $images, 'json_mode' => true, 'temperature' => 0.1]);
        } finally {
            GeminiService::$usageContext = [];
        }
        $d = json_decode(preg_replace('~^```(?:json)?|```$~m', '', trim($raw)), true);

        // The first photo showing a colour is that colour's picture.
        $seen = [];
        foreach ((array) ($d['colours'] ?? []) as $c) {
            $i = is_numeric($c['photo'] ?? null) ? (int) $c['photo'] : -1;
            $clean = self::cleanColours([['name' => $c['name'] ?? '', 'photo' => $i]]);
            if ($i < 0 || $i >= count($images) || ! $clean || isset($seen[$clean[0]['name']])) continue;
            $seen[$clean[0]['name']] = $clean[0];
        }

        return ['colours' => array_values($seen), 'ai_cost' => round((float) (GeminiService::$lastUsage['cost'] ?? 0), 5)];
    }

    /** Runs of distinct, trimmed sizes in size order; empties and one-size "runs" dropped. */
    public static function cleanRuns(array $runs, int $min = 2): array
    {
        $out = [];
        foreach ($runs as $run) {
            if (! is_array($run)) continue;
            $sizes = array_values(array_unique(array_filter(array_map(fn ($s) => Str::limit(trim((string) $s), 20, ''), $run), 'strlen')));
            $sizes = Sizes::sort(collect($sizes)->map(fn ($s) => ['title' => $s]))->pluck('title')->all();
            if (count($sizes) >= $min) $out[] = $sizes;
        }

        return $out;
    }

    /**
     * Selling price: cost + the percentage + a fixed amount per piece, to the
     * cent ($90 + 5% = $94.50). Either part may be 0 — "just add $15" is margin 0, fixed 15.
     */
    public static function priceCents(float $cost, int $margin, float $fixed = 0): int
    {
        // Worked in whole cents first: 90 × 1.10 in floating point is 99.00000000000001,
        // which a plain ceil() turned into $100.
        return (int) round($cost * (100 + $margin) + $fixed * 100);   // = (cost × (1 + margin%) + fixed) × 100, to the nearest cent
    }

    /**
     * Save it: supplier, product (import, no stock), one variant per size, the
     * photos, the series definition and — when publishing — one open series
     * per size run. Returns the series codes.
     *
     * @param  UploadedFile[]  $files
     */
    public static function create(array $d, array $files): array
    {
        $runs = self::cleanRuns($d['size_runs']);
        if (! $runs) throw new \InvalidArgumentException('Add at least two sizes.');
        $publish = (bool) $d['publish'];
        $sizes = array_values(array_unique(array_merge(...$runs)));
        // Colours, when the piece comes in more than one. `series`: a run is ONE colour, so
        // each colour is its own series. `pick`: a run is any colour, the buyer chooses.
        $colours = self::cleanColours($d['colours'] ?? []);
        // Buyers choosing within ONE series is the default (the owner's preference); a
        // series per colour is only for a supplier who insists a whole run is one colour.
        $pick = $colours && ($d['colour_mode'] ?? 'pick') !== 'series';
        $d['_colours'] = array_column($colours, 'name');

        // The supplier also sells it one at a time: the same piece goes on sale singly,
        // at THEIR single price plus our markup, for the shopper who won't wait for a series.
        $singleToo = ! empty($d['single_too']) && (float) ($d['single_price'] ?? 0) > 0;
        $copies = [];

        try {
            return self::withPhotos($files, $d['photo_order'] ?? null, function (array $urls) use ($d, $runs, $publish, $sizes, $singleToo, &$copies, $colours, $pick) {
            [$product, $variants, $price] = self::makeProduct($d, $urls, $sizes, $publish, 'import', []);

            $single = $singleToo ? self::makeTwin($product, $d, $urls, $sizes, $publish, $copies) : null;

            $def = PackDefinition::create([
                'id'          => $defId = 'pdef_' . Str::random(16),
                'product_id'  => $product->id,
                'pack_kind'   => 'single',
                'title'       => $d['title'],
                'handle'      => Str::slug($d['title']) . '-' . substr($defId, -6),
                'description' => $d['description'] ?? null,
                'status'      => $publish ? 'published' : 'draft',
                'sourcing'    => 'import',
            ]);

            $codes = [];
            if ($publish) {
                $days = (int) ($d['open_days'] ?? 0);
                $cover = fn (?array $c) => $c && $c['photo'] !== null ? ($urls[$c['photo']] ?? null) : null;
                // One series per run — and, when a run is one colour, per colour too.
                $each = $colours && ! $pick ? $colours : [null];
                foreach ($each as $colour) {
                    foreach ($runs as $run) {
                        $code = AdminPackController::makePublicCode();
                        $camp = PackCampaign::create([
                            'id'                 => 'pcam_' . Str::random(16),
                            'pack_definition_id' => $def->id,
                            'host_kind'          => 'admin',
                            'owner_affiliate_id' => self::$seller['affiliate_id'] ?? null,
                            'public_code'        => $code,
                            'status'             => 'open',
                            'title'              => $d['title'] . ($colour ? " · {$colour['name']}" : '') . (count($runs) > 1 ? " · sizes {$run[0]}–" . end($run) : ''),
                            'expires_at'         => $days > 0 ? now()->addDays($days) : null,
                            'colour'             => $colour['name'] ?? null,
                            'cover_url'          => $cover($colour),
                            'colours'            => $pick ? array_map(fn ($c) => ['name' => $c['name'], 'cover' => $cover($c)], $colours) : null,
                        ]);
                        // A size nobody has taken yet has no colour in a pick-your-colour series;
                        // it sits on the first until a buyer chooses (PackController::reserve).
                        $held = $colour['name'] ?? ($pick ? $colours[0]['name'] : null);
                        foreach ($run as $size) {
                            PackSlot::create([
                                'id' => 'pslot_' . Str::random(16), 'pack_campaign_id' => $camp->id,
                                'variant_id' => $variants[self::variantKey($size, $held)], 'size_label' => $size, 'status' => 'available',
                            ]);
                        }
                        $codes[] = $code;
                    }
                }
            }

            // A draft keeps its runs, so it opens with them when it is published (QuickDrafts).
            if (! $publish) $product->update(['metadata' => array_replace_recursive((array) $product->metadata, ['quick' => ['runs' => $runs]])]);

            self::remember((int) $d['margin'], (float) ($d['fixed'] ?? 0), isset($d['open_days']) ? (int) $d['open_days'] : null, self::shippingCents($d) ? (float) $d['ship_rate'] : null);

            return ['product_id' => $product->id, 'handle' => $product->handle, 'definition_id' => $def->id, 'codes' => $codes, 'price' => $price, 'single' => $single];
            });
        } catch (\Throwable $e) {
            foreach ($copies as $u) Media::delete($u);
            throw $e;
        }
    }

    /**
     * The single-sale twin of a series piece: the same piece as an ordinary
     * import product at the supplier's single price plus its own markup.
     *
     * @param  array<int,string>  $copies  filled with the photo copies made, so a failed save can remove them
     */
    public static function makeTwin(Product $product, array $d, array $urls, array $sizes, bool $publish, array &$copies): array
    {
        // Its own copies of the photos: each product owns its files, so deleting
        // a picture from one can never blank the other.
        $mine = [];
        foreach ($urls as $u) {
            $bytes = Media::get($u);
            if ($bytes) $mine[] = $copies[] = Media::put('products', pathinfo((string) parse_url($u, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg', $bytes);
        }
        [$one, , $onePrice] = self::makeProduct([
            'kind' => 'product', 'cost' => (float) $d['single_price'], 'single_price' => null, 'ai_cost' => null,
            'margin' => (int) ($d['single_margin'] ?? $d['margin']), 'fixed' => (float) ($d['single_fixed'] ?? $d['fixed'] ?? 0),
        ] + $d, $mine, $sizes, $publish, 'import', []);
        // Each knows the other, so the series page can offer "buy one now"
        // and the product page "or join the series and pay less".
        $one->update(['metadata' => ($one->metadata ?? []) + ['series_product_id' => $product->id, 'supplier_series_price' => (float) $d['cost']]]);
        $product->update(['metadata' => ($product->fresh()->metadata ?? []) + ['single_product_id' => $one->id]]);

        return ['product_id' => $one->id, 'handle' => $one->handle, 'price' => $onePrice, 'link' => url("/shop/{$one->handle}")];
    }

    /**
     * The other way to buy a piece, for whichever page is asking: a series piece's
     * single-sale twin, or a single piece's open series. Null when there isn't one
     * a shopper could actually buy right now.
     *
     * @return ?array{kind: string, path: string, price_label: string, price: int}
     */
    public static function otherWay(Product $product): ?array
    {
        $meta = $product->metadata ?? [];
        if (! empty($meta['single_product_id'])) {
            $one = Product::query()->soldSingly()->where('status', 'published')->with(['variants.prices' => fn ($q) => $q->where('currency_code', 'usd')])->find($meta['single_product_id']);
            $price = $one?->variants->map(fn ($v) => optional($v->prices->first())->amount)->filter()->min();

            return $price ? ['kind' => 'single', 'path' => '/shop/' . $one->handle, 'price' => (int) $price, 'price_label' => '$' . number_format($price / 100, 2)] : null;
        }
        if (! empty($meta['series_product_id'])) {
            // The series nearest to shipping, so the offer is the one most worth joining.
            $c = DB::table('pack_campaigns as c')->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')
                ->where('d.product_id', $meta['series_product_id'])->where('c.status', 'open')->whereNull('c.deleted_at')
                ->where(fn ($q) => $q->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))
                ->orderByDesc(DB::raw("(select count(*) from pack_slots s where s.pack_campaign_id = c.id and s.status = 'paid' and s.deleted_at is null)"))
                ->orderByDesc('c.created_at')->first(['c.id', 'c.public_code']);
            if (! $c) return null;
            $price = DB::table('pack_slots as s')->join('variant_prices as vp', fn ($j) => $j->on('vp.variant_id', '=', 's.variant_id')->where('vp.currency_code', 'usd'))
                ->where('s.pack_campaign_id', $c->id)->whereNull('s.deleted_at')->min('vp.amount');
            $open = DB::table('pack_campaigns as c')->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')
                ->where('d.product_id', $meta['series_product_id'])->where('c.status', 'open')->whereNull('c.deleted_at')
                ->where(fn ($q) => $q->whereNull('c.expires_at')->orWhere('c.expires_at', '>', now()))->count();

            return $price ? ['kind' => 'series', 'path' => $open > 1 ? '/shop/series?q=' . rawurlencode((string) $product->title) : '/shop/series/' . $c->public_code,
                'price' => (int) $price, 'price_label' => '$' . number_format($price / 100, 2)] : null;
        }

        return null;
    }

    /**
     * A single product sold piece by piece: one variant per size. Local stock
     * keeps a count per size; an import is bought to order and keeps none.
     *
     * @param  array<string,int>  $stock  size => quantity (local only)
     * @param  UploadedFile[]     $files
     */
    public static function createProduct(array $d, array $files): array
    {
        $sizes = self::cleanRuns([$d['sizes'] ?? []], 1)[0] ?? [];
        if (! $sizes) $sizes = ['One Size'];
        $publish = (bool) $d['publish'];
        $sourcing = ($d['sourcing'] ?? 'local') === 'import' ? 'import' : 'local';

        return self::withPhotos($files, $d['photo_order'] ?? null, function (array $urls) use ($d, $sizes, $publish, $sourcing) {
            [$product, , $price] = self::makeProduct($d, $urls, $sizes, $publish, $sourcing, (array) ($d['stock'] ?? []));
            self::remember((int) $d['margin'], (float) ($d['fixed'] ?? 0), null, self::shippingCents($d) ? (float) $d['ship_rate'] : null);

            return ['product_id' => $product->id, 'handle' => $product->handle, 'price' => $price, 'link' => url("/shop/{$product->handle}")];
        });
    }

    /**
     * Photos are stored first (files can't join a transaction) and removed again
     * if the save fails. `$order` is the form's own order when it mixes new
     * uploads with pictures COPIED from another piece (a duplicate): each entry
     * is ['file' => n] or ['url' => …]. A copied picture must be one of our own
     * product photos — never an address a browser made up.
     */
    private static function withPhotos(array $files, ?array $order, \Closure $save): array
    {
        $urls = [];
        foreach ($order ?? array_map(fn ($n) => ['file' => $n], array_keys($files)) as $entry) {
            if (isset($entry['file']) && ($files[(int) $entry['file']] ?? null) instanceof UploadedFile) {
                $urls[] = Media::upload($files[(int) $entry['file']], 'products');
            } elseif (! empty($entry['url']) && ProductImage::where('url', $entry['url'])->exists() && ($bytes = Media::get($entry['url']))) {
                $urls[] = Media::put('products', pathinfo((string) parse_url($entry['url'], PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg', $bytes);
            }
        }
        try {
            return DB::transaction(fn () => $save($urls));
        } catch (\Throwable $e) {
            foreach ($urls as $u) Media::delete($u);
            throw $e;
        }
    }

    /** @return array{0: Product, 1: array<string,string>, 2: int} the product, size => variant id, price in cents */
    public static function makeProduct(array $d, array $urls, array $sizes, bool $publish, string $sourcing, array $stock): array
    {
        // The piece's own price. Its shipping is kept apart (metadata.quick) and added at checkout.
        $price = self::priceCents((float) $d['cost'], (int) $d['margin'], (float) ($d['fixed'] ?? 0));
        $cost = (int) round((float) $d['cost'] * 100);
        $supplier = self::supplier($d);
        $id = 'prod_' . Str::random(16);
        $handle = Str::slug($d['title']) ?: 'piece';
        if (Product::withoutGlobalScopes()->where('handle', $handle)->exists()) $handle .= '-' . strtolower(Str::random(5));

        $product = Product::create([
            'id'             => $id,
            'title'          => $d['title'],
            'handle'         => $handle,
            'description'    => $d['description'] ?? null,
            'thumbnail'      => $urls[0] ?? null,
            'status'         => $publish ? 'published' : 'draft',
            'sourcing'       => $sourcing,
            'supplier_id'    => $supplier?->id,
            'owner_affiliate_id' => self::$seller['affiliate_id'] ?? null,
            'default_courier_id' => self::$seller['courier_id'] ?? null,
            'origin_country' => $d['origin'] ?? null,
            'metadata'       => array_filter([
                'created_by'            => 'quick_' . ($d['kind'] ?? 'series'),
                'supplier_reference'    => $d['reference'] ?? null,
                'supplier_single_price' => isset($d['single_price']) && $d['single_price'] !== '' ? (float) $d['single_price'] : null,
                // What was typed into the form, so "Edit" and "Duplicate" can show it again exactly.
                'quick'                 => ['margin' => (int) $d['margin'], 'fixed' => (float) ($d['fixed'] ?? 0), 'colour_mode' => $d['colour_mode'] ?? null] + self::shippingMeta($d),
                'ai_cost'               => isset($d['ai_cost']) && (float) $d['ai_cost'] > 0 ? round((float) $d['ai_cost'], 5) : null,
            ], fn ($v) => $v !== null),
        ]);
        if (! empty($d['catalogue_ids'])) $product->catalogues()->sync($d['catalogue_ids']);

        foreach ($urls as $i => $url) {
            ProductImage::create(['id' => 'img_' . Str::random(16), 'product_id' => $id, 'url' => $url, 'rank' => $i + 1]);
        }

        // One variant per size — or per size AND colour, titled "44 / Black". The colour
        // being IN the variant is what puts it on the order line, the receipt and the
        // supplier's list with nothing else needing to know colours exist.
        $variants = [];
        foreach (Sizes::sort(collect($sizes)->map(fn ($s) => ['title' => $s]))->pluck('title') as $size) {
            foreach (($d['_colours'] ?? []) ?: [null] as $colour) {
                $title = self::variantKey($size, $colour);
                $local = $sourcing === 'local';
                $v = ProductVariant::create([
                    'id'                 => 'var_' . Str::random(16),
                    'product_id'         => $id,
                    'title'              => $title,
                    'sku'                => $handle . '-' . (Str::slug($title) ?: Str::random(4)),
                    'manage_inventory'   => $local,           // a shelf count for stock here; imports are bought to order
                    'inventory_quantity' => $local ? max(0, (int) ($stock[$size] ?? 0)) : 0,
                    'cost_price'         => $cost,
                    'metadata'           => $colour ? ['size' => $size, 'colour' => $colour] : null,
                ]);
                VariantPrice::create(['id' => 'vpr_' . Str::random(12), 'variant_id' => $v->id, 'currency_code' => 'usd', 'amount' => $price]);
                $variants[$title] = $v->id;
            }
        }

        return [$product, $variants, $price];
    }

    /** An existing supplier by id, or found by name, or a new one — with any new contact details kept. */
    public static function supplier(array $d): ?Supplier
    {
        $s = $d['supplier'] ?? [];
        $name = trim((string) ($s['name'] ?? ''));
        // An affiliate's suppliers and the shop's are separate lists: neither can pick up the other's by id or name.
        $mine = fn () => Supplier::query()->when(self::$seller, fn ($q) => $q->where('affiliate_id', self::$seller['affiliate_id']), fn ($q) => $q->whereNull('affiliate_id'));
        $found = ! empty($s['id']) ? $mine()->where('id', $s['id'])->first() : null;
        $found ??= $name !== '' ? $mine()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first() : null;
        if (! $found && $name === '') return null;

        $fields = array_filter([
            'name'    => $name ?: null,
            'phone'   => trim((string) ($s['phone'] ?? '')) ?: null,
            'link'    => trim((string) ($s['link'] ?? '')) ?: null,
            'country' => $d['origin'] ?? null,
        ]);
        if ($found) { $found->update($fields); return $found; }

        return Supplier::create(['id' => 'sup_' . Str::random(16), 'affiliate_id' => self::$seller['affiliate_id'] ?? null] + $fields);
    }
}
