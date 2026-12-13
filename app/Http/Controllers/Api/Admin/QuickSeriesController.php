<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Services\AI\GeminiService;
use App\Services\QuickSeries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/** Admin → Quick process → Series: a supplier's post to a live series in one form. */
class QuickSeriesController extends Controller
{
    /** GET /api/admin/quick/telegram — is the channel connected, how many series are up, what went wrong last. */
    public function telegram()
    {
        return \App\Services\TelegramPosts::status(true);
    }

    /** GET /api/admin/quick/drafts — draft series waiting to be checked and published. */
    public function drafts(\Illuminate\Http\Request $request)
    {
        return \App\Services\QuickDrafts::list(max(1, (int) $request->query('page', 1)), min(100, max(5, (int) $request->query('per', 25))));
    }

    /** POST /api/admin/quick/drafts/{id}/publish — opens its series, as the form's Publish would. */
    public function publishDraft(\Illuminate\Http\Request $request, string $id)
    {
        $p = \App\Services\QuickDrafts::find($id);
        if (! $p) return response()->json(['error' => 'That draft is no longer waiting — it may have been published or deleted already.'], 404);
        $days = $request->has('open_days') ? max(0, min(90, (int) $request->input('open_days'))) : null;
        try {
            $r = \App\Services\QuickDrafts::publish($p, $days);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return $r + ['links' => array_map(fn ($c) => url('/shop/series/' . $c), $r['codes'])];
    }

    /** DELETE /api/admin/quick/drafts/{id} */
    public function deleteDraft(string $id)
    {
        $p = \App\Services\QuickDrafts::find($id);
        if (! $p) return response()->json(['error' => 'That draft is no longer waiting.'], 404);
        \App\Services\QuickDrafts::delete($p);

        return ['ok' => true];
    }

    /** GET /api/admin/quick/telegram/drafts — whose Telegram may forward supplier posts to the bot to draft a series. */
    public function telegramDrafts()
    {
        $chats = \Illuminate\Support\Facades\DB::table('telegram_staff_chats as t')->leftJoin('users as u', 'u.id', '=', 't.user_id')->whereNull('t.affiliate_id')
            ->orderByDesc('t.created_at')->get(['t.id', 't.first_name', 't.created_at', 't.last_draft_at', 'u.name', 'u.email']);

        return [
            'bot' => \App\Services\TelegramTell::bot(),
            'linked' => $chats->map(fn ($c) => ['id' => $c->id, 'telegram_name' => $c->first_name, 'staff' => $c->name ?: $c->email,
                'linked_at' => \Illuminate\Support\Carbon::parse($c->created_at)->toIso8601String(),
                'last_draft_at' => $c->last_draft_at ? \Illuminate\Support\Carbon::parse($c->last_draft_at)->toIso8601String() : null])->values(),
        ];
    }

    /** POST /api/admin/quick/telegram/drafts/link — a one-time link that ties the signed-in staff member's Telegram to the bot. */
    public function telegramDraftsLink(\Illuminate\Http\Request $request)
    {
        $url = \App\Services\TelegramDrafts::linkFor((int) $request->user()->id);
        if (! $url) return response()->json(['error' => 'The bot is not set up here (TELEGRAM_BOT_TOKEN), or Telegram could not be asked its name.'], 422);

        return ['url' => $url];
    }

    /** DELETE /api/admin/quick/telegram/drafts/{id} */
    public function telegramDraftsUnlink(int $id)
    {
        \Illuminate\Support\Facades\DB::table('telegram_staff_chats')->where('id', $id)->whereNull('affiliate_id')->delete();

        return $this->telegramDrafts();
    }

    /** GET /api/admin/quick/whatsapp/drafts — the staff numbers that may forward supplier posts to the shop's WhatsApp. */
    public function whatsappDrafts()
    {
        $rows = \Illuminate\Support\Facades\DB::table('whatsapp_staff_numbers as w')->leftJoin('users as u', 'u.id', '=', 'w.user_id')->whereNull('w.affiliate_id')
            ->orderByDesc('w.created_at')->get(['w.id', 'w.phone', 'w.name', 'w.last_draft_at', 'u.name as staff_name', 'u.email']);

        return [
            'configured' => \App\Services\WhatsApp::configured(),
            'linked' => $rows->map(fn ($c) => ['id' => $c->id, 'phone' => '+' . $c->phone, 'whatsapp_name' => $c->name, 'staff' => $c->staff_name ?: $c->email,
                'last_draft_at' => $c->last_draft_at ? \Illuminate\Support\Carbon::parse($c->last_draft_at)->toIso8601String() : null])->values(),
        ];
    }

    /** POST /api/admin/quick/whatsapp/drafts/link — one-time words to send FROM the staff member's own WhatsApp; sending them is the proof. */
    public function whatsappDraftsLink(\Illuminate\Http\Request $request)
    {
        if (! \App\Services\WhatsApp::configured()) return response()->json(['error' => 'WhatsApp is not set up on this server.'], 422);

        return \App\Services\WhatsAppDrafts::linkFor((int) $request->user()->id);
    }

    /** DELETE /api/admin/quick/whatsapp/drafts/{id} */
    public function whatsappDraftsUnlink(int $id)
    {
        \Illuminate\Support\Facades\DB::table('whatsapp_staff_numbers')->where('id', $id)->whereNull('affiliate_id')->delete();

        return $this->whatsappDrafts();
    }

    /** POST /api/admin/quick/series/{id}/telegram — post this one series now, or take its post down and put it up again. */
    public function telegramPost(string $id)
    {
        $r = \App\Services\TelegramPosts::repost($id);
        if (! $r['ok']) return response()->json(['error' => $r['error']], 422);

        return $r + ['status' => \App\Services\TelegramPosts::status()];
    }

    /**
     * GET /api/admin/quick/series/{id}/whatsapp — the Telegram post's own words, in WhatsApp's marks, to paste
     * into the WhatsApp Channel or a Status by hand (neither can be posted to by any API). Ends with the link,
     * since a pasted post has no button.
     */
    public function whatsappPost(string $id)
    {
        $c = \App\Models\PackCampaign::find($id);
        $card = $c ? \App\Services\TelegramPosts::forWhatsApp($c) : null;
        if (! $card) return response()->json(['error' => 'This series has no photo or price to post yet.'], 422);

        return ['text' => $card['text'] . "\n\n👉 " . $card['button'] . ': ' . $card['url'], 'photo' => $card['photo'], 'photo_file' => "/api/admin/quick/series/{$id}/whatsapp.jpg", 'open' => $card['open']];
    }

    /** GET …/whatsapp.jpg — its photo as a JPEG file to save (the bucket is another origin, and WhatsApp shows no WebP). */
    public function whatsappPhoto(string $id)
    {
        $c = \App\Models\PackCampaign::find($id);
        $bytes = $c ? \App\Services\TelegramPosts::photoJpeg($c) : null;
        if (! $bytes) abort(404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Content-Disposition' => 'attachment; filename="blessluxe-' . strtolower($c->public_code) . '.jpg"', 'Cache-Control' => 'private, no-store']);
    }

    /** PUT /api/admin/quick/telegram — how fast new series go up: how many at a time, and how many minutes apart. */
    public function telegramPace(Request $request)
    {
        $l = \App\Services\TelegramPosts::LIMITS;
        $data = $request->validate([
            'per_run' => "required|integer|min:{$l['per_run'][0]}|max:{$l['per_run'][1]}",
            'every_minutes' => "required|integer|min:{$l['every_minutes'][0]}|max:{$l['every_minutes'][1]}",
        ]);
        \App\Services\TelegramPosts::setConfig($data);

        return \App\Services\TelegramPosts::status(true);
    }

    /** POST /api/admin/quick/telegram/sync — the sweep, on a press: a few new posts, and every changed one edited. */
    public function telegramSync()
    {
        $r = \App\Services\TelegramPosts::sweep(true);
        \Illuminate\Support\Facades\Cache::forget('telegram:check');

        return $r + ['status' => \App\Services\TelegramPosts::status(true)];
    }

    /** GET /api/admin/quick/series/options */
    public function options()
    {
        return [
            'catalogues' => QuickSeries::catalogues(),
            'headings'   => \Illuminate\Support\Facades\DB::table('headings')->where('is_sale', false)->orderBy('rank')->get(['id', 'name']),
            'suppliers'  => Supplier::whereNull('affiliate_id')->orderBy('name')->get(['id', 'name', 'phone', 'link', 'country']),
            'origins'    => collect(QuickSeries::ORIGINS)->map(fn ($label, $code) => ['code' => $code, 'label' => $label])->values(),
            'open_days'  => QuickSeries::OPEN_DAYS,
            'defaults'   => QuickSeries::settings(),
            'reader'     => (new GeminiService())->isConfigured(),
            // The biggest clip this server will really accept, so the form can say so
            // before a long upload instead of after it.
            'video_max_bytes' => self::videoCeiling(),
        ];
    }

    /** The product video's own cap (100 MB, AdminProductController::setVideo) or PHP's upload limit if that is lower. */
    private static function videoCeiling(): int
    {
        $bytes = function (string $v): int {
            $n = (float) $v;
            return (int) match (strtolower(substr(trim($v), -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
        };
        $limits = array_filter([$bytes((string) ini_get('upload_max_filesize')), (int) ($bytes((string) ini_get('post_max_size')) * 0.9)]);

        return (int) min(100 * 1048576, ...($limits ?: [100 * 1048576]));
    }

    /**
     * GET /api/admin/quick/series?q=&status=&page= — the table: newest first,
     * one row per series with what staff check at a glance.
     */
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $status = $request->query('status');
        [$heading, $origin, $per] = self::filters($request);

        $rows = \Illuminate\Support\Facades\DB::table('pack_campaigns as c')
            ->join('pack_definitions as d', 'd.id', '=', 'c.pack_definition_id')
            ->leftJoin('products as p', 'p.id', '=', 'd.product_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->whereNull('c.deleted_at')
            ->when(in_array($status, ['open', 'filled', 'closed', 'cancelled'], true), fn ($w) => $w->where('c.status', $status))
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('c.title', 'like', "%{$q}%")->orWhere('c.public_code', 'like', "%{$q}%")->orWhere('s.name', 'like', "%{$q}%")))
            ->when($heading, fn ($w) => self::inHeading($w, 'p.id', $heading))
            ->when($origin, fn ($w) => $w->where('p.origin_country', $origin))
            ->orderByDesc('c.created_at')->orderByDesc('c.id')
            ->select('c.id', 'c.public_code', 'c.title', 'c.status', 'c.expires_at', 'c.created_at', 'c.ready_at', 'c.approved_at', 'c.run_no', 'p.id as product_id', 'p.thumbnail', 'p.origin_country', 's.name as supplier')
            ->selectSub(fn ($x) => $x->from('pack_slots')->whereColumn('pack_campaign_id', 'c.id')->whereNull('deleted_at')->selectRaw('count(*)'), 'slots')
            ->selectSub(fn ($x) => $x->from('pack_slots')->whereColumn('pack_campaign_id', 'c.id')->whereNull('deleted_at')->where('status', 'paid')->selectRaw('count(*)'), 'paid')
            ->selectSub(fn ($x) => $x->from('pack_slots')->whereColumn('pack_campaign_id', 'c.id')->whereNull('deleted_at')->where('status', 'reserved')->selectRaw('count(*)'), 'held')
            ->selectSub(fn ($x) => $x->from('pack_slots as ps')->join('product_variants as v', 'v.id', '=', 'ps.variant_id')->whereColumn('ps.pack_campaign_id', 'c.id')->selectRaw('min(v.cost_price)'), 'cost')
            ->selectSub(fn ($x) => $x->from('pack_slots as ps')->join('variant_prices as vp', 'vp.variant_id', '=', 'ps.variant_id')->whereColumn('ps.pack_campaign_id', 'c.id')->where('vp.currency_code', 'usd')->selectRaw('min(vp.amount)'), 'price')
            ->selectSub(fn ($x) => $x->from('telegram_posts')->whereColumn('pack_campaign_id', 'c.id')->select('state')->limit(1), 'telegram')
            ->paginate($per);

        return [
            'rows' => collect($rows->items())->map(fn ($r) => [
                'id'        => $r->id,
                'code'      => $r->public_code,
                'title'     => $r->title,
                'status'    => $r->status,
                'thumbnail' => $r->thumbnail,
                'product_id' => $r->product_id,
                'supplier'  => $r->supplier,
                'origin'    => $r->origin_country,
                'slots'     => (int) $r->slots,
                'paid'      => (int) $r->paid,
                'held'      => (int) $r->held,
                // 2, 3, …: a run the series opened by itself because someone wanted a size that was taken.
                'run_no'    => (int) $r->run_no,
                // Its post on the Telegram channel: posted · closed · gone (deleted there) · failed · null (not up yet).
                'telegram'  => $r->telegram,
                // collecting · checking (every size held: ask the supplier, then approve) · paying · filled · closed
                'phase'     => \App\Services\SeriesHolds::phase($r, (int) $r->slots - (int) $r->paid - (int) $r->held),
                'approved_at' => $r->approved_at ? \Illuminate\Support\Carbon::parse($r->approved_at)->toIso8601String() : null,
                'cost'      => $r->cost !== null ? (int) $r->cost : null,
                'price'     => $r->price !== null ? (int) $r->price : null,
                'expires_at' => $r->expires_at ? \Illuminate\Support\Carbon::parse($r->expires_at)->toIso8601String() : null,
                'created_at' => \Illuminate\Support\Carbon::parse($r->created_at)->toIso8601String(),
                'link'      => url("/shop/series/{$r->public_code}"),
            ]),
            'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total(), 'per' => $per,
            'from' => $rows->firstItem(), 'to' => $rows->lastItem(),
        ];
    }

    /** The filters both tables share: department, ships-from, rows per page. */
    public static function filters(Request $request): array
    {
        $per = (int) $request->query('per', 10);

        return [
            $request->query('heading') ?: null,
            array_key_exists((string) $request->query('origin'), QuickSeries::ORIGINS) ? $request->query('origin') : null,
            in_array($per, [10, 25, 50, 100], true) ? $per : 10,
        ];
    }

    /** "Women" = filed in any catalogue under the Women heading. */
    public static function inHeading($query, string $productColumn, string $heading)
    {
        return $query->whereExists(fn ($x) => $x->from('product_catalogue_map as m')->join('catalogues as cat', 'cat.id', '=', 'm.catalogue_id')
            ->whereColumn('m.product_id', $productColumn)->where('cat.heading_id', $heading));
    }

    /**
     * POST /api/admin/quick/catalogues  { heading_id, name }
     *
     * A new sub-category under a department — "Men › Tracksuits" — made from
     * the form, so filing a series never means leaving it. The address is
     * worked out here. Asking for one that already exists hands that one back
     * rather than making a second "Shoes" under Men.
     */
    public function addCatalogue(Request $request)
    {
        $d = $request->validate([
            'heading_id' => ['required', 'string', Rule::exists('headings', 'id')->where(fn ($q) => $q->where('is_sale', false))],
            'name'       => ['required', 'string', 'min:2', 'max:60'],
        ]);
        $name = trim(preg_replace('/\s+/', ' ', $d['name']));
        $heading = \Illuminate\Support\Facades\DB::table('headings')->where('id', $d['heading_id'])->first(['id', 'name', 'handle']);

        $existing = \App\Models\Catalogue::where('heading_id', $heading->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if (! $existing) {
            // "shoes" under Men and under Women can't share an address.
            $base = \Illuminate\Support\Str::slug($name) ?: 'category';
            $handle = $base;
            if (\App\Models\Catalogue::where('handle', $handle)->exists()) $handle = \Illuminate\Support\Str::slug($heading->name) . '-' . $base;
            for ($i = 2; \App\Models\Catalogue::where('handle', $handle)->exists(); $i++) $handle = \Illuminate\Support\Str::slug($heading->name) . "-{$base}-{$i}";

            $existing = \App\Models\Catalogue::create([
                'id'         => 'cat_' . \Illuminate\Support\Str::random(12),
                'heading_id' => $heading->id,
                'name'       => $name,
                'handle'     => $handle,
                'rank'       => (int) \App\Models\Catalogue::where('heading_id', $heading->id)->max('rank') + 1,
                'is_active'  => true,
            ]);
        }

        return [
            'catalogue'  => ['id' => $existing->id, 'label' => "{$heading->name} › {$existing->name}"],
            'catalogues' => QuickSeries::catalogues(),
        ];
    }

    /** POST /api/admin/quick/series/colours { photos[] } — names the colour each product photo shows; saves nothing. */
    public function colours(Request $request)
    {
        $request->validate([
            'photos'   => ['required', 'array', 'min:1', 'max:10'],
            'photos.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);
        if (! (new GeminiService())->isConfigured()) return response()->json(['error' => 'The AI reader isn\'t set up on this server.'], 422);
        $images = array_map(fn ($f) => ['base64' => base64_encode(file_get_contents($f->getRealPath())), 'mime' => $f->getMimeType() ?: 'image/jpeg'], $request->file('photos'));

        try {
            return QuickSeries::colours($images);
        } catch (\Throwable $e) {
            Log::warning('[quick series colours] ' . $e->getMessage());

            return response()->json(['error' => 'The colours couldn\'t be read just now — type them in, or try again.'], 422);
        }
    }

    /**
     * POST /api/admin/quick/series/weight { title, description?, photo? } — a rough packed weight for one piece.
     * An estimate to check, not a measurement; saves nothing.
     */
    public function weight(Request $request)
    {
        $data = $request->validate([
            'title'       => ['required', 'string', 'min:3', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'photo'       => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);
        if (! (new GeminiService())->isConfigured()) return response()->json(['error' => 'The AI reader isn\'t set up on this server.'], 422);
        $photo = $request->file('photo');
        GeminiService::$usageContext = ['surface' => QuickSeries::surface()];

        try {
            return QuickSeries::estimateWeight($data['title'], $data['description'] ?? null,
                $photo ? ['base64' => base64_encode(file_get_contents($photo->getRealPath())), 'mime' => $photo->getMimeType() ?: 'image/jpeg'] : null);
        } catch (\Throwable $e) {
            Log::warning('[quick series weight] ' . $e->getMessage());

            return response()->json(['error' => 'The weight couldn\'t be estimated just now — type it in, or ask the supplier.'], 422);
        }
    }

    /** POST /api/admin/quick/series/read  { shots[] } — fills the form; saves nothing. */
    public function read(Request $request)
    {
        $request->validate([
            'shots'   => ['required', 'array', 'min:1', 'max:4'],
            'shots.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);
        if (! (new GeminiService())->isConfigured()) {
            return response()->json(['error' => 'The AI reader needs GOOGLE_AI_API_KEY — fill the form by hand for now.'], 422);
        }

        $images = array_map(fn ($f) => ['base64' => base64_encode(file_get_contents($f->getRealPath())), 'mime' => $f->getMimeType()], $request->file('shots'));
        try {
            return ['draft' => QuickSeries::read($images)];
        } catch (\Throwable $e) {
            Log::warning('[quick series read] ' . $e->getMessage());

            return response()->json(['error' => 'Couldn\'t read that one — try a clearer screenshot that shows the caption, or fill it in by hand.'], 422);
        }
    }

    /** POST /api/admin/quick/series  (multipart: fields + images[]) */
    public function store(Request $request)
    {
        // Nested fields arrive as JSON in a multipart form.
        foreach (['size_runs', 'supplier', 'catalogue_ids', 'colours', 'photo_order'] as $k) {
            if (is_string($request->input($k))) $request->merge([$k => json_decode($request->input($k), true)]);
        }
        $publish = $request->boolean('publish');

        $d = $request->validate([
            'title'          => ['required', 'string', 'max:120'],
            'description'    => ['nullable', 'string', 'max:3000'],
            'cost'           => ['required', 'numeric', 'min:0.5', 'max:10000'],
            'margin'         => ['required', 'integer', 'min:0', 'max:500'],
            'weight'         => ['nullable', 'numeric', 'min:0', 'max:50'],       // kg, one piece — its share of the run's transport
            'ship_rate'      => ['nullable', 'numeric', 'min:0', 'max:500'],      // dollars a kilo, clearance included
            'fixed'          => ['nullable', 'numeric', 'min:0', 'max:10000'],   // dollars added per piece
            'single_price'   => ['nullable', 'numeric', 'min:0', 'max:10000'],
            // Also sell it one at a time, at their single price plus its own markup.
            'single_too'     => ['nullable', 'boolean'],
            'single_margin'  => ['nullable', 'integer', 'min:0', 'max:500'],
            'single_fixed'   => ['nullable', 'numeric', 'min:0', 'max:10000'],
            // Colours: each its own series (a run is one colour) or the buyer's choice (any colour in a run).
            'colours'         => ['nullable', 'array', 'max:12'],
            'colours.*.name'  => ['required', 'string', 'max:30'],
            'colours.*.photo' => ['nullable', 'integer', 'min:0', 'max:9'],
            'colour_mode'     => ['nullable', Rule::in(['series', 'pick'])],
            'reference'      => ['nullable', 'string', 'max:60'],
            'ai_cost'        => ['nullable', 'numeric', 'min:0', 'max:5'],
            'supplier'       => ['nullable', 'array'],
            'supplier.id'    => ['nullable', 'string', 'exists:suppliers,id'],
            'supplier.name'  => ['nullable', 'string', 'max:120'],
            'supplier.phone' => ['nullable', 'string', 'max:40'],
            'supplier.link'  => ['nullable', 'string', 'max:300'],
            'origin'         => ['nullable', Rule::in(array_keys(QuickSeries::ORIGINS))],
            'size_runs'      => ['required', 'array', 'min:1', 'max:6'],
            'size_runs.*'    => ['array', 'min:2', 'max:20'],
            'size_runs.*.*'  => ['string', 'max:20'],
            'catalogue_ids'  => ['nullable', 'array'],
            'catalogue_ids.*' => ['string', 'exists:catalogues,id'],
            'open_days'      => ['nullable', 'integer', 'min:0', 'max:90'],
            // A duplicate brings its pictures as addresses to copy (photo_order), so an upload isn't required then.
            'photo_order'    => ['nullable', 'array', 'max:10'],
            'images'         => [$publish && ! collect($request->input('photo_order'))->contains(fn ($e) => ! empty($e['url'])) ? 'required' : 'nullable', 'array', 'max:10'],
            'images.*'       => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:20480'],
        ], [
            'images.required' => 'Add at least one photo — a series without a picture won\'t sell.',
            'size_runs.*.min' => 'Each size run needs at least two sizes.',
        ]);
        $d['publish'] = $publish;
        if (! empty($d['single_too']) && (float) ($d['single_price'] ?? 0) <= 0) {
            return response()->json(['errors' => ['single_price' => ['Enter the supplier\'s single-piece price to sell it singly as well.']]], 422);
        }

        try {
            $r = QuickSeries::create($d, $request->file('images') ?? []);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return $r + ['links' => array_map(fn ($c) => url("/shop/series/{$c}"), $r['codes'])];
    }
}
