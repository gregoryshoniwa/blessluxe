<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Product;
use App\Services\AI\GeminiService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The Fitting Room: a customer uploads a photo of themselves, picks up to three
 * pieces from the shop (single pieces or series pieces), and the image model puts
 * the pieces on them.
 *
 * EVERY FITTING IS PAID FOR, from the customer's store credit, before the model
 * is asked — a render costs us about 8–10 cents whether or not it is liked. The
 * price is staff's (`fitting_room.price_cents`, 25 cents to begin with — the owner wanted it enticing, not dear). A fitting
 * that fails gives the money back, once. "Try again" is a new fitting and is
 * charged again; the page says so on the button.
 *
 * The rules that are not negotiable:
 *   - A photo must show ONE ADULT. It is looked at once when it is uploaded (one
 *     small vision call, ours to pay) and refused otherwise — we never make
 *     pictures of children, and children's pieces can't be fitted.
 *   - The uploader ticks "this is me and I am 18 or over" for every photo.
 *   - Photos and results belong to that customer alone: every read and write is
 *     keyed on their id. The files' addresses are long random names.
 *   - The photo goes to Google to make the picture — the privacy page says so.
 */
class FittingRoom
{
    public const KEY = 'fitting_room';
    public const SURFACE = 'fitting_room';
    public const DEFAULTS = ['enabled' => true, 'price_cents' => 25, 'videos' => true, 'video_prices' => ['google' => 60, 'h3' => 70, 'horse' => 120, 'seedance' => 250]];
    public const LIMITS = ['price_cents' => [10, 1000], 'video_price' => [40, 2000]];

    /**
     * How the picture is staged — the customer's choice, all at the one price. `mine` keeps their
     * photograph exactly; the others keep the PERSON exactly and change only where they stand.
     */
    public const LOOKS = [
        'mine'    => ['name' => 'My photo', 'scene' => null],
        'studio'  => ['name' => 'Studio', 'scene' => 'a photographer\'s studio: a plain warm-cream backdrop, soft even light from the front and one side, a faint shadow on the floor behind them'],
        'street'  => ['name' => 'City street', 'scene' => 'a clean, quiet city pavement in soft afternoon daylight, buildings softly out of focus behind them, nobody else in the picture'],
        'evening' => ['name' => 'Evening', 'scene' => 'an elegant interior in the evening — warm lamp light, a softly blurred room behind them, nobody else in the picture'],
    ];

    /**
     * A short VIDEO made from a fitting: the same person in the same outfit, moving. Made by the engine
     * the customer chooses — Google's, or one of three through fal.ai (the reels' engines, `Video::ENGINES`)
     * — each at its own price, because each costs us differently (seconds × the engine's rate; Google ≈ 7
     * cents a second). The default prices are kept low on purpose (about 40% over cost); staff set them at /admin/payments.
     * A clip takes a minute or two, so it is started, paid for, and collected when the page asks.
     */
    /**
     * Who can make the PICTURE (the customer chooses; one price whichever it is). Google's Nano
     * Banana answers inside the request. Seedream 4.5 runs through fal.ai's queue: the owner
     * compared the two on the same photos (Dec 2026) and found it kept a face and a figure
     * closest — it is also the slower one (up to a minute), so the request waits a while and
     * the page then asks until it is there. `rate` is fal's price per picture that day.
     */
    public const PICTURE_ENGINES = [
        'google' => ['name' => 'Google'],
        'seedream' => ['name' => 'Seedream 4.5', 'endpoint' => 'fal-ai/bytedance/seedream/v4.5/edit', 'rate' => 0.04],
    ];
    public const PICTURE_WAIT = 26;          // seconds one request waits for a queued picture
    /** Tests set this to 0 so they don't sit through the wait. */
    public static ?float $pictureWait = null;
    public const PICTURE_GIVE_UP = 6;        // minutes before a queued picture is given up on and refunded

    public const VIDEO_SECONDS = 5;
    public const GOOGLE_RATE = 0.07;
    public const MOVES = [
        'turn' => ['name' => 'A slow turn', 'do' => 'They turn slowly on the spot — a quarter turn one way, then back to face the camera — so the outfit is seen from the side and the front. The fabric moves naturally with them.'],
        'walk' => ['name' => 'A few steps', 'do' => 'They take three or four relaxed steps towards the camera, as on a runway, then stop and stand, one hand lightly adjusting the outfit.'],
        'pose' => ['name' => 'Poses', 'do' => 'They shift between two or three natural poses — weight onto one hip, a hand to the waist, a small smile — as in a photo shoot. The fabric settles after each movement.'],
    ];

    public const MAX_PHOTOS = 12;
    public const MAX_PIECES = 3;
    public const KEEP_UNSAVED_DAYS = 14;     // a result nobody saved is cleared after this
    public const REASON = 'fitting_room';

    public static function settings(): array
    {
        $raw = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($raw)) {
            $raw = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($raw), 'updated_at' => now()]);
        }
        [$min, $max] = self::LIMITS['price_cents'];

        [$vmin, $vmax] = self::LIMITS['video_price'];
        $prices = [];
        foreach (self::DEFAULTS['video_prices'] as $engine => $cents) $prices[$engine] = max($vmin, min($vmax, (int) ($raw['video_prices'][$engine] ?? $cents)));

        return ['enabled' => (bool) ($raw['enabled'] ?? true), 'price_cents' => max($min, min($max, (int) ($raw['price_cents'] ?? self::DEFAULTS['price_cents']))),
            'videos' => (bool) ($raw['videos'] ?? true), 'video_prices' => $prices];
    }

    public static function setConfig(array $patch): array
    {
        $s = self::settings();
        if (array_key_exists('enabled', $patch)) $s['enabled'] = (bool) $patch['enabled'];
        if (array_key_exists('price_cents', $patch)) $s['price_cents'] = max(self::LIMITS['price_cents'][0], min(self::LIMITS['price_cents'][1], (int) $patch['price_cents']));
        if (array_key_exists('videos', $patch)) $s['videos'] = (bool) $patch['videos'];
        foreach ((array) ($patch['video_prices'] ?? []) as $engine => $cents) {
            if (isset($s['video_prices'][$engine])) $s['video_prices'][$engine] = max(self::LIMITS['video_price'][0], min(self::LIMITS['video_price'][1], (int) $cents));
        }
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($s), 'updated_at' => now()]);

        return $s;
    }

    /** The video engines as the page offers them: its price, what it costs us, and whether this server can use it. */
    public static function videoEngines(): array
    {
        $s = self::settings();

        return collect(\App\Services\Agents\Video::ENGINES)->map(fn ($e, $id) => [
            'id' => $id, 'name' => $e['name'], 'price_cents' => $s['video_prices'][$id], 'price_label' => self::money($s['video_prices'][$id]),
            'cost' => round(self::VIDEO_SECONDS * (float) ($e['rate'] ?? self::GOOGLE_RATE), 2),
            'ready' => $id === 'google' ? (new GeminiService())->isConfigured() : \App\Services\AI\Fal::configured(),
        ])->values()->all();
    }

    public static function money(int $cents): string
    {
        return '$' . number_format($cents / 100, 2);
    }

    /** What anyone may know: is it open, and what one fitting costs. */
    public static function offer(): array
    {
        $s = self::settings();

        return ['enabled' => $s['enabled'], 'price_cents' => $s['price_cents'], 'price_label' => self::money($s['price_cents']), 'max_pieces' => self::MAX_PIECES, 'max_photos' => self::MAX_PHOTOS,
            'ai_ready' => (new GeminiService())->isConfigured(),
            // What a new account is given to try it with (null when nothing is).
            'free_welcome' => AiCredit::welcomeLabel(),
            'looks' => collect(self::LOOKS)->map(fn ($l, $id) => ['id' => $id, 'name' => $l['name']])->values()->all(),
            'picture_engines' => self::pictureEngines(),
            'videos' => ['enabled' => $s['videos'], 'seconds' => self::VIDEO_SECONDS,
                'moves' => collect(self::MOVES)->map(fn ($m, $id) => ['id' => $id, 'name' => $m['name']])->values()->all(),
                // What we pay is staff's business, not the customer's.
                'engines' => array_map(fn ($e) => array_diff_key($e, ['cost' => 1]), array_values(array_filter(self::videoEngines(), fn ($e) => $e['ready'])))]];
    }

    /** The picture engines this server can use, as the page offers them. */
    public static function pictureEngines(): array
    {
        return collect(self::PICTURE_ENGINES)->filter(fn ($e, $id) => $id === 'google' ? (new GeminiService())->isConfigured() : \App\Services\AI\Fal::configured())
            ->map(fn ($e, $id) => ['id' => $id, 'name' => $e['name']])->values()->all();
    }

    /** Everything the page shows a signed-in customer. */
    public static function state(Customer $c): array
    {
        self::sweep($c->id);
        $w = AiCredit::wallet($c);

        return self::offer() + [
            // `enabled` = can be topped up (store credit is on); `balance` = everything that can pay for a fitting.
            'credit' => ['enabled' => $w['store_on'], 'balance' => $w['total'], 'balance_label' => $w['total_label'],
                'free' => $w['free'], 'free_label' => $w['free_label'], 'paid_label' => $w['paid_label'], 'verify_for' => $w['verify_for']],
            'photos' => DB::table('fitting_photos')->where('customer_id', $c->id)->orderByDesc('id')->get(['id', 'url'])->all(),
            'results' => DB::table('fittings')->where('customer_id', $c->id)->where('status', 'ready')->orderByDesc('id')->limit(60)->get()
                ->map(fn ($f) => self::shape($f))->all(),
            // A picture still being made (a queued engine): the page carries on asking after it.
            'pending' => DB::table('fittings')->where('customer_id', $c->id)->where('status', 'making')->whereNotNull('fal_job')->orderByDesc('id')->limit(3)->pluck('id')->all(),
            'clips' => DB::table('fitting_videos')->where('customer_id', $c->id)->whereIn('status', ['making', 'ready'])->orderByDesc('id')->limit(40)->get()
                ->map(fn ($v) => self::clipShape($v))->all(),
        ];
    }

    public static function shape(object $f): array
    {
        return ['id' => $f->id, 'photo_id' => $f->photo_id, 'url' => $f->result_url, 'saved' => (bool) $f->saved, 'look' => $f->look ?: 'mine',
            'status' => $f->status, 'engine' => $f->engine ?: 'google', 'pieces' => json_decode((string) $f->pieces, true) ?: [],
            'price_label' => self::money((int) $f->price_cents), 'created_at' => \Illuminate\Support\Carbon::parse($f->created_at)->toIso8601String()];
    }

    /** Results nobody saved are cleared after a while (there is no scheduler to do it, so the page does). */
    private static function sweep(string $customerId): void
    {
        $old = DB::table('fittings')->where('customer_id', $customerId)->where('saved', false)->where('created_at', '<', now()->subDays(self::KEEP_UNSAVED_DAYS))->limit(20)->get(['id', 'result_url']);
        foreach ($old as $f) {
            Media::delete($f->result_url);
            DB::table('fittings')->where('id', $f->id)->delete();
        }
    }

    // ─── Photos ─────────────────────────────────────────────────────────

    /**
     * Keep a photo of the customer. It is looked at once: it must show one adult, clearly.
     * @return array{id: string, url: string}
     */
    public static function addPhoto(Customer $c, UploadedFile $file): array
    {
        if (DB::table('fitting_photos')->where('customer_id', $c->id)->count() >= self::MAX_PHOTOS) {
            throw new \RuntimeException('You have ' . self::MAX_PHOTOS . ' photos already — remove one to add another.');
        }
        $url = Media::upload($file, 'fitting/' . $c->id . '/photos');
        $ref = Media::asReference($url);
        if (! $ref) {
            Media::delete($url);
            throw new \RuntimeException('That file is not a photo we can use. Try a JPG or PNG.');
        }
        try {
            $why = self::whyNot($ref);
        } catch (\Throwable $e) {
            Media::delete($url);
            Log::warning('[fitting room] could not check a photo', ['error' => $e->getMessage()]);
            throw new \RuntimeException('We could not check that photo just now. Please try again in a minute.');
        }
        if ($why !== null) {
            Media::delete($url);
            throw new \RuntimeException($why);
        }
        $id = (string) Str::ulid();
        DB::table('fitting_photos')->insert(['id' => $id, 'customer_id' => $c->id, 'url' => $url, 'confirmed_at' => now(), 'created_at' => now()]);

        return ['id' => $id, 'url' => $url];
    }

    /** Why this photo can't be used, in words for the customer — or null when it can. One small vision call. */
    private static function whyNot(array $image): ?string
    {
        GeminiService::$usageContext = ['surface' => self::SURFACE];
        try {
            $raw = (new GeminiService())->generateText(
                'You check photos for a clothing shop\'s virtual fitting room. Answer with JSON only: {"people": <how many people are clearly the subject>, "adult": <true only if the person is clearly an adult, false if they could be under 18>, "visible": <true if the person can be seen from at least the hips up, facing roughly towards the camera, wearing clothes>, "real": <true if it is a photograph of a real scene, not a drawing or a screenshot of text>}',
                'Check this photo.',
                ['images' => [$image], 'json_mode' => true, 'temperature' => 0.0, 'max_output_tokens' => 120],
            );
        } finally {
            GeminiService::$usageContext = [];
        }
        $a = json_decode((string) $raw, true);
        if (! is_array($a)) throw new \RuntimeException('no answer');

        return match (true) {
            (int) ($a['people'] ?? 0) < 1 => 'We could not see a person in that photo. Use a clear photo of yourself.',
            (int) ($a['people'] ?? 0) > 1 => 'Use a photo with only you in it.',
            ! ($a['adult'] ?? false) => 'The Fitting Room is for adults only, so we can\'t use that photo.',
            ! ($a['visible'] ?? false) => 'Use a photo that shows you from at least the hips up, facing the camera.',
            default => null,
        };
    }

    public static function removePhoto(Customer $c, string $id): void
    {
        $p = DB::table('fitting_photos')->where('id', $id)->where('customer_id', $c->id)->first();
        if (! $p) return;
        Media::delete($p->url);
        DB::table('fitting_photos')->where('id', $id)->delete();
    }

    // ─── Pieces ─────────────────────────────────────────────────────────

    /** Children's departments: never fitted, never offered here. */
    private static function adultsOnly($query)
    {
        return $query->whereDoesntHave('catalogues.heading', fn ($h) => $h->where(function ($w) {
            foreach (['child', 'kid', 'girl', 'boy', 'baby'] as $word) $w->orWhere('name', 'like', "%{$word}%");
        }));
    }

    /** What can be tried on: published pieces with a photo — sold singly or as a series. */
    public static function pieces(?string $q, int $page = 1): array
    {
        $p = self::adultsOnly(Product::query()->where('status', 'published')->whereNotNull('thumbnail')->where('thumbnail', '!=', ''))
            ->when($q !== null && trim($q) !== '', fn ($w) => $w->where('title', 'like', '%' . trim($q) . '%'))
            ->orderByDesc('created_at')
            ->paginate(24, ['id', 'title', 'handle', 'thumbnail', 'metadata'], 'page', max(1, $page));

        return ['pieces' => collect($p->items())->map(fn (Product $x) => self::pieceShape($x))->all(), 'page' => $p->currentPage(), 'last_page' => $p->lastPage()];
    }

    private static function pieceShape(Product $p): array
    {
        return ['id' => $p->id, 'title' => $p->title, 'handle' => $p->handle, 'thumbnail' => $p->thumbnail, 'series' => $p->isSeriesOnly()];
    }

    // ─── Fitting ────────────────────────────────────────────────────────

    /**
     * Put the pieces on the photo. Paid first, from store credit; given back if no picture comes.
     * @param  list<string>  $productIds
     */
    public static function fit(Customer $c, string $photoId, array $productIds, string $look = 'mine', string $engine = 'google'): array
    {
        if (! isset(self::LOOKS[$look])) $look = 'mine';
        if (! in_array($engine, array_column(self::pictureEngines(), 'id'), true)) $engine = 'google';
        $s = self::settings();
        if (! $s['enabled']) throw new \RuntimeException('The Fitting Room is closed for now.');

        $photo = DB::table('fitting_photos')->where('id', $photoId)->where('customer_id', $c->id)->first();
        if (! $photo) throw new \RuntimeException('Choose one of your photos first.');
        $productIds = array_values(array_unique(array_slice($productIds, 0, self::MAX_PIECES)));
        $products = self::adultsOnly(Product::query()->where('status', 'published')->whereIn('id', $productIds))->get()->sortBy(fn ($p) => array_search($p->id, $productIds))->values();
        if ($products->isEmpty()) throw new \RuntimeException('Choose at least one piece to try on.');

        $person = Media::asReference($photo->url);
        if (! $person) throw new \RuntimeException('That photo can no longer be opened. Upload it again.');
        $garments = [];
        foreach ($products as $p) {
            if ($g = Media::asReference($p->thumbnail)) $garments[] = [$p, $g];
        }
        if (! $garments) throw new \RuntimeException('Those pieces have no photo to fit from.');

        if (AiCredit::available($c->id) < $s['price_cents']) throw new NotEnoughCredit(AiCredit::shortWords($c->id, $s['price_cents'], 'a fitting'));

        $id = (string) Str::ulid();
        $pieces = array_map(fn ($pg) => self::pieceShape($pg[0]), $garments);
        DB::table('fittings')->insert(['id' => $id, 'customer_id' => $c->id, 'photo_id' => $photo->id, 'pieces' => json_encode($pieces), 'look' => $look, 'engine' => $engine, 'status' => 'making', 'price_cents' => $s['price_cents'], 'created_at' => now(), 'updated_at' => now()]);
        try {
            // Free AI credit first, store credit for the rest.
            $took = AiCredit::pay($c->id, $s['price_cents'], self::REASON, 'fit:' . $id, $id);
            DB::table('fittings')->where('id', $id)->update(['free_cents' => $took['free']]);
        } catch (\Throwable $e) {
            DB::table('fittings')->where('id', $id)->delete();
            throw new NotEnoughCredit(AiCredit::shortWords($c->id, $s['price_cents'], 'a fitting'));
        }

        if ($engine !== 'google') {
            // Queued: started now, waited on for a while here, and asked after by the page if it takes longer.
            try {
                $job = \App\Services\AI\Fal::start(self::PICTURE_ENGINES[$engine]['endpoint'], [
                    'prompt' => self::editPrompt($garments, $look),
                    'image_urls' => array_map(fn ($r) => "data:{$r['mime']};base64,{$r['base64']}", array_merge([$person], array_column($garments, 1))),
                    'image_size' => self::sizeLike($person), 'num_images' => 1,
                ]);
            } catch (\Throwable $e) {
                self::failFit($c->id, $id, $e->getMessage());
                throw new \RuntimeException('The picture could not be made this time, so nothing was charged. Try again, or choose the other engine.');
            }
            DB::table('fittings')->where('id', $id)->update(['fal_job' => json_encode($job), 'updated_at' => now()]);
            $wait = self::$pictureWait ?? self::PICTURE_WAIT;
            $until = microtime(true) + $wait;
            do {
                if ($wait > 0) usleep(2_500_000);
                $f = self::checkFit($c, $id);
            } while ($f && $f['status'] === 'making' && microtime(true) < $until);
            if (! $f || $f['status'] === 'failed') throw new \RuntimeException('The picture could not be made this time, so nothing was charged. Try again, or choose the other engine.');

            return $f;
        }

        GeminiService::$usageContext = ['surface' => self::SURFACE, 'customer_id' => $c->id];
        try {
            $render = (new GeminiService())->generateImage(self::prompt($garments, $look), array_merge([$person], array_column($garments, 1)));
            if (! $render || empty($render['base64'])) throw new \RuntimeException('no picture');
            $url = Media::putRender('fitting/' . $c->id . '/results', $render);
        } catch (\Throwable $e) {
            // No picture: the money goes back, once.
            AiCredit::giveBack($c->id, 'fit:' . $id, 'fit-refund:' . $id, self::REASON . '_refund');
            DB::table('fittings')->where('id', $id)->update(['status' => 'failed', 'price_cents' => 0, 'free_cents' => 0, 'error' => Str::limit($e->getMessage(), 280), 'updated_at' => now()]);
            Log::warning('[fitting room] a fitting failed', ['fitting' => $id, 'error' => $e->getMessage()]);
            throw new \RuntimeException('The picture could not be made this time, so nothing was charged. Try again, or try a different photo.');
        } finally {
            GeminiService::$usageContext = [];
        }
        DB::table('fittings')->where('id', $id)->update(['status' => 'ready', 'result_url' => $url, 'updated_at' => now()]);

        return self::shape(DB::table('fittings')->where('id', $id)->first());
    }

    /** No picture: the money goes back, once, and the fitting is marked failed. */
    private static function failFit(string $customerId, string $id, string $why): void
    {
        AiCredit::giveBack($customerId, 'fit:' . $id, 'fit-refund:' . $id, self::REASON . '_refund');
        DB::table('fittings')->where('id', $id)->update(['status' => 'failed', 'price_cents' => 0, 'free_cents' => 0, 'fal_job' => null, 'error' => Str::limit($why, 280), 'updated_at' => now()]);
        Log::warning('[fitting room] a fitting failed', ['fitting' => $id, 'error' => $why]);
    }

    /**
     * Ask after a queued picture: there (kept, and what it cost us logged — once, behind a lock),
     * not yet, or failed / too long (refunded). Null when it isn't this customer's.
     */
    public static function checkFit(Customer $c, string $id): ?array
    {
        $f = DB::table('fittings')->where('id', $id)->where('customer_id', $c->id)->first();
        if (! $f) return null;
        if ($f->status !== 'making' || ! $f->fal_job) return self::shape($f);
        $lock = \Illuminate\Support\Facades\Cache::lock('fitting-picture-' . $id, 60);
        if (! $lock->get()) return self::shape($f);
        try {
            $f = DB::table('fittings')->where('id', $id)->first();
            if ($f->status !== 'making' || ! $f->fal_job) return self::shape($f);
            $r = \App\Services\AI\Fal::status((array) json_decode((string) $f->fal_job, true));
            if ($r['status'] === 'ready') {
                $ext = (new \finfo(FILEINFO_MIME_TYPE))->buffer($r['bytes']) === 'image/png' ? 'png' : 'jpg';
                $url = Media::put('fitting/' . $c->id . '/results', $ext, $r['bytes']);
                $cfg = self::PICTURE_ENGINES[$f->engine] ?? [];
                \App\Models\AiUsageLog::create(['surface' => self::SURFACE, 'kind' => 'image', 'model' => $cfg['endpoint'] ?? 'fal', 'units' => 1, 'cost' => (float) ($cfg['rate'] ?? 0), 'customer_id' => $c->id]);
                DB::table('fittings')->where('id', $id)->update(['status' => 'ready', 'result_url' => $url, 'fal_job' => null, 'updated_at' => now()]);
            } elseif ($r['status'] === 'failed') {
                self::failFit($c->id, $id, (string) ($r['error'] ?? 'The picture could not be made.'));
            } elseif (\Illuminate\Support\Carbon::parse($f->created_at)->lt(now()->subMinutes(self::PICTURE_GIVE_UP))) {
                self::failFit($c->id, $id, 'It took too long and was given up on.');
            }

            return self::shape(DB::table('fittings')->where('id', $id)->first());
        } finally {
            $lock->release();
        }
    }

    /**
     * The same fitting, worded for the queued engine. Found by trying it for real (Dec 2026): given the
     * long prompt it put the PRODUCT's model in the picture — her face, jewellery and pose — and dropped
     * the customer's glasses; a short "edit Figure 1, change only the clothes" kept the person. It calls
     * its inputs "Figure 1, 2…".
     *
     * @param list<array{0: Product, 1: array}> $garments
     */
    public static function editPrompt(array $garments, string $look = 'mine'): string
    {
        $n = count($garments);
        $names = implode(' and ', array_map(fn ($g, $i) => $g[0]->title . ' (Figure ' . ($i + 2) . ')', $garments, array_keys($garments)));
        $refs = $n === 1 ? 'Figure 2 is' : 'Figures 2 to ' . ($n + 1) . ' are';
        $scene = self::LOOKS[$look]['scene'] ?? null;
        $rest = $scene
            ? 'The person stays exactly the same person: the same face, glasses if they wear them, hair, skin tone and body shape and size — not slimmed, not retouched, not a lookalike. Only the setting changes: ' . $scene
            : 'Everything else in Figure 1 stays exactly the same: the same person, face, glasses if they wear them, hair, skin, body shape and size, pose, hands, shoes, background and framing.';

        return "Edit Figure 1: change ONLY the clothes of the person in Figure 1 so they are wearing {$names}" . ($n > 1 ? ', together as one outfit' : '') . ". {$rest} {$refs} only a reference for the clothing — copy the garment faithfully (colour, print, cut, length, details) and nothing else: never its model, her face, make-up, hair, jewellery, pose, bag or room. If a reference is a collage of several views, they are the same one garment. The result is ONE photograph, photorealistic, with no collage, no logo and no writing. The person stays fully and decently clothed.";
    }

    /** The picture comes back in the photo's own shape (the engine otherwise makes a square). */
    private static function sizeLike(array $photo): array|string
    {
        $d = @getimagesizefromstring((string) base64_decode($photo['base64'] ?? ''));
        if (! $d || $d[0] < 1 || $d[1] < 1) return 'auto_2K';
        $ratio = max(0.4, min(2.5, $d[0] / $d[1]));
        // About 4 megapixels, each side a multiple of 16.
        $h = sqrt(4_000_000 / $ratio);
        $w = $h * $ratio;

        return ['width' => (int) (round($w / 16) * 16), 'height' => (int) (round($h / 16) * 16)];
    }

    /** @param list<array{0: Product, 1: array}> $garments */
    public static function prompt(array $garments, string $look = 'mine'): string
    {
        $scene = self::LOOKS[$look]['scene'] ?? null;
        $keep = $scene
            ? "KEEP EXACTLY AS IN IMAGE 1: the person — face, expression, hair, skin tone, body shape and size. It must be recognisably the same person, not a lookalike. Do not slim, reshape, retouch or beautify them. Their pose may relax into a natural standing pose, shown full length.\n\nTHE SETTING CHANGES: place them in {$scene}. Light them to match it."
            : 'KEEP EXACTLY AS IN IMAGE 1: the person — face, expression, hair, skin tone, body shape and size, pose, hands — and the whole background, framing and lighting. It must still be recognisably the same photograph of the same person. Do not slim, reshape, retouch or beautify them.';
        $list = '';
        foreach ($garments as $i => [$p]) $list .= "\n- Image " . ($i + 2) . ': ' . $p->title . ($p->description ? ' — ' . Str::limit(trim(strip_tags((string) $p->description)), 160, '…') : '');
        $n = count($garments);
        $them = $n === 1 ? 'the garment in image 2' : 'the garments in images 2 to ' . ($n + 1) . ', worn together as one outfit';

        return <<<TXT
A virtual fitting. Image 1 is a customer's own photograph. Edit it so the SAME person is wearing {$them}.

THE GARMENTS (each image shows a piece from our shop, possibly on a model — take ONLY the garment from it, never the model, the background or any writing):{$list}

{$keep}

CHANGE THE CLOTHES: replace what they are wearing with the shop's garment, reproduced faithfully — the same colour, fabric, pattern, cut, length, sleeves, neckline, buttons and trim as in its picture — fitted naturally to this person's body and pose, with realistic drape, folds and shadows. Clothing the new garment does not cover (shoes, for example) stays as it was. The result must be fully clothed and modest.

Photorealistic, the same quality and resolution feel as the original photo. No text, labels, logos, watermarks or borders anywhere in the picture.
TXT;
    }

    public static function keep(Customer $c, string $id, bool $saved): ?array
    {
        DB::table('fittings')->where('id', $id)->where('customer_id', $c->id)->update(['saved' => $saved, 'updated_at' => now()]);
        $f = DB::table('fittings')->where('id', $id)->where('customer_id', $c->id)->first();

        return $f ? self::shape($f) : null;
    }

    public static function removeResult(Customer $c, string $id): void
    {
        $f = DB::table('fittings')->where('id', $id)->where('customer_id', $c->id)->first();
        if (! $f) return;
        Media::delete($f->result_url);
        DB::table('fittings')->where('id', $id)->delete();
    }

    // ─── Videos ─────────────────────────────────────────────────────────

    public static function clipShape(object $v): array
    {
        return ['id' => $v->id, 'fitting_id' => $v->fitting_id, 'status' => $v->status, 'url' => $v->url, 'engine' => \App\Services\Agents\Video::ENGINES[$v->engine]['name'] ?? $v->engine,
            'move' => self::MOVES[$v->move]['name'] ?? $v->move, 'seconds' => (int) $v->seconds, 'price_label' => self::money((int) $v->price_cents),
            'created_at' => \Illuminate\Support\Carbon::parse($v->created_at)->toIso8601String()];
    }

    public static function videoPrompt(string $move, string $ref = 'the picture'): string
    {
        $do = self::MOVES[$move]['do'];
        $s = self::VIDEO_SECONDS;

        return "Bring {$ref} to life as a {$s}-second video. It is a photograph of one adult wearing an outfit; the video OPENS on exactly this picture.\n\n"
            . "THE SAME PERSON AND THE SAME OUTFIT THROUGHOUT: the exact same face, hair, skin tone, body shape and size — not a lookalike — and the exact same clothes, in colour, pattern, cut and length. Nothing about them or what they wear changes. The place and the light stay as they are in the picture.\n\n"
            . "WHAT HAPPENS: {$do}\n\n"
            . "Natural, unhurried, realistic movement; hands and feet correct. The camera is steady, with at most a very slow push in. Photorealistic. One person only — nobody else enters. "
            . "Nobody speaks; no voice-over and no music — only the quiet sound of the place. No text, captions, logos or watermarks anywhere.";
    }

    /** Start a video of a fitting. Paid first, from store credit; given back if no clip comes. */
    public static function startVideo(Customer $c, string $fittingId, string $engine, string $move): array
    {
        $s = self::settings();
        if (! $s['enabled'] || ! $s['videos']) throw new \RuntimeException('Videos are not open at the moment.');
        $cfg = \App\Services\Agents\Video::ENGINES[$engine] ?? null;
        $offer = collect(self::videoEngines())->firstWhere('id', $engine);
        if (! $cfg || ! $offer || ! $offer['ready'] || ! isset(self::MOVES[$move])) throw new \RuntimeException('Choose how it should move and which engine makes it.');
        $fit = DB::table('fittings')->where('id', $fittingId)->where('customer_id', $c->id)->where('status', 'ready')->first();
        $image = $fit ? Media::asReference($fit->result_url) : null;
        if (! $image) throw new \RuntimeException('Choose one of your fittings to make a video of.');
        if (DB::table('fitting_videos')->where('customer_id', $c->id)->where('status', 'making')->count() >= 2) throw new \RuntimeException('Two of your videos are still being made. Wait for one to finish.');

        $price = (int) $offer['price_cents'];
        if (AiCredit::available($c->id) < $price) throw new NotEnoughCredit(AiCredit::shortWords($c->id, $price, 'this video'));
        $id = (string) Str::ulid();
        DB::table('fitting_videos')->insert(['id' => $id, 'customer_id' => $c->id, 'fitting_id' => $fit->id, 'engine' => $engine, 'move' => $move, 'seconds' => self::VIDEO_SECONDS,
            'status' => 'making', 'price_cents' => $price, 'created_at' => now(), 'updated_at' => now()]);
        try {
            $took = AiCredit::pay($c->id, $price, self::REASON . '_video', 'fitvid:' . $id, $id);
            DB::table('fitting_videos')->where('id', $id)->update(['free_cents' => $took['free']]);
        } catch (\Throwable) {
            DB::table('fitting_videos')->where('id', $id)->delete();
            throw new NotEnoughCredit(AiCredit::shortWords($c->id, $price, 'this video'));
        }

        try {
            if ($engine === 'google') {
                $job = ['google' => (new GeminiService())->startVideo([$image], self::videoPrompt($move), self::VIDEO_SECONDS)];
            } else {
                $job = ['fal' => \App\Services\AI\Fal::start($cfg['endpoint'], [
                    'prompt' => self::videoPrompt($move, sprintf($cfg['ref'], 1)),
                    $cfg['images'] => ["data:{$image['mime']};base64,{$image['base64']}"],
                    'resolution' => $cfg['resolution'], 'aspect_ratio' => '9:16',
                    'duration' => $cfg['duration'] === 'string' ? (string) self::VIDEO_SECONDS : self::VIDEO_SECONDS,
                ])];
            }
        } catch (\Throwable $e) {
            self::failVideo($id, $e->getMessage());
            throw new \RuntimeException('The video could not be started, so nothing was charged. Try again, or try another engine.');
        }
        DB::table('fitting_videos')->where('id', $id)->update(['job' => json_encode($job), 'updated_at' => now()]);

        return self::clipShape(DB::table('fitting_videos')->where('id', $id)->first());
    }

    /** No clip: the row says why and the money goes back, once. */
    private static function failVideo(string $id, string $why): void
    {
        $v = DB::table('fitting_videos')->where('id', $id)->first();
        if (! $v || $v->status !== 'making') return;
        DB::table('fitting_videos')->where('id', $id)->update(['status' => 'failed', 'job' => null, 'price_cents' => 0, 'free_cents' => 0, 'error' => Str::limit($why, 280), 'updated_at' => now()]);
        AiCredit::giveBack($v->customer_id, 'fitvid:' . $id, 'fitvid-refund:' . $id, self::REASON . '_refund');
        Log::warning('[fitting room] a video failed', ['video' => $id, 'error' => $why]);
    }

    /** Ask after a clip that is being made, and collect it when it is there. The page calls this every few seconds. */
    public static function checkVideo(Customer $c, string $id): ?array
    {
        $v = DB::table('fitting_videos')->where('id', $id)->where('customer_id', $c->id)->first();
        if (! $v) return null;
        if ($v->status !== 'making') return self::clipShape($v);

        // Two polls must never collect (and store) the same clip twice.
        $lock = \Illuminate\Support\Facades\Cache::lock('fitvid:' . $id, 150);
        if (! $lock->get()) return self::clipShape($v);
        try {
            $job = json_decode((string) $v->job, true) ?: [];
            GeminiService::$usageContext = ['surface' => self::SURFACE, 'customer_id' => $c->id];
            $r = isset($job['google']) ? (new GeminiService())->videoStatus((string) $job['google'])
                : (isset($job['fal']) ? \App\Services\AI\Fal::status((array) $job['fal']) : ['status' => 'failed', 'error' => 'It was never started.']);
            if ($r['status'] === 'ready' && ! empty($r['bytes'])) {
                $url = Media::put('fitting/' . $c->id . '/videos', 'mp4', $r['bytes']);
                if (isset($job['fal'])) {
                    $cfg = \App\Services\Agents\Video::ENGINES[$v->engine] ?? [];
                    \App\Models\AiUsageLog::create(['surface' => self::SURFACE, 'kind' => 'video', 'model' => $cfg['endpoint'] ?? 'fal', 'units' => (int) $v->seconds, 'cost' => round($v->seconds * (float) ($cfg['rate'] ?? 0), 4), 'customer_id' => $c->id]);
                }
                DB::table('fitting_videos')->where('id', $id)->update(['status' => 'ready', 'url' => $url, 'job' => null, 'updated_at' => now()]);
            } elseif ($r['status'] === 'failed') {
                self::failVideo($id, (string) ($r['error'] ?? 'The video could not be made.'));
            } elseif (\Illuminate\Support\Carbon::parse($v->created_at)->lt(now()->subMinutes(15))) {
                self::failVideo($id, 'It took too long and was given up on.');
            }
        } catch (\Throwable $e) {
            Log::warning('[fitting room] could not ask after a video', ['video' => $id, 'error' => $e->getMessage()]);
        } finally {
            GeminiService::$usageContext = [];
            $lock->release();
        }

        return self::clipShape(DB::table('fitting_videos')->where('id', $id)->first());
    }

    public static function removeVideo(Customer $c, string $id): void
    {
        $v = DB::table('fitting_videos')->where('id', $id)->where('customer_id', $c->id)->where('status', '!=', 'making')->first();
        if (! $v) return;
        Media::delete($v->url);
        DB::table('fitting_videos')->where('id', $id)->delete();
    }

    /** For the admin page: how many were made and what they brought in. */
    public static function totals(): array
    {
        $month = DB::table('fittings')->where('status', 'ready')->where('created_at', '>=', now()->startOfMonth());

        $clips = DB::table('fitting_videos')->where('status', 'ready')->where('created_at', '>=', now()->startOfMonth());

        return ['made_this_month' => (clone $month)->count(), 'videos_this_month' => (clone $clips)->count(),
            'taken_this_month' => self::money((int) (clone $month)->sum(DB::raw('price_cents - free_cents')) + (int) (clone $clips)->sum(DB::raw('price_cents - free_cents'))),
            'cost_this_month' => '$' . number_format((float) DB::table('ai_usage_logs')->where('surface', self::SURFACE)->where('created_at', '>=', now()->startOfMonth())->sum('cost'), 2)];
    }
}
