<?php

namespace App\Services\AI;

use App\Mail\AgentDigestMail;
use App\Models\Customer;
use App\Models\PackCampaign;
use App\Models\Product;
use App\Services\WhatsApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * "Tell me when…" — kept, and actually told.
 *
 * LUXE used to write alerts into tables nothing read: she said "I'll let you
 * know when it's back" and nobody ever did. Now a promise is a row in
 * `luxe_alerts`, and `luxe:alerts` (hourly) keeps it:
 *
 *   new_arrival    something new in a department / catalogue / the whole shop —
 *                  single pieces AND newly opened series. Stays on; each run
 *                  tells only what appeared since the last time it told.
 *   back_in_stock  one piece can be bought again. Told once, then off.
 *   price_drop     one piece costs less than when they asked (or reached their
 *                  figure). Told once, then off.
 *   reminder       a note to themselves at a time they chose. Told once.
 *
 * WHO CAN BE TOLD, HONESTLY: an account is told by EMAIL. WhatsApp is only
 * possible inside Meta's 24-hour window (free text) or, outside it, with an
 * APPROVED template and the person's opt-in — `whatsappReady()` says whether
 * the shop has one (`WHATSAPP_TEMPLATE_ALERT`). LUXE is told which is true
 * (ShopKnowledge) so she never promises a WhatsApp alert the shop can't send;
 * a WhatsApp number with no account can only subscribe when it can.
 */
class Alerts
{
    public const KINDS = ['new_arrival', 'back_in_stock', 'price_drop', 'reminder'];
    public const MAX_PER_PERSON = 20;

    /** Is there an approved template to reach someone outside the 24-hour window? */
    public static function whatsappReady(): bool
    {
        return WhatsApp::configured() && filled(config('services.whatsapp.templates.alert'));
    }

    /**
     * Save a promise. Returns ['ok' => bool, 'say' => what LUXE should tell them].
     * One row per person per kind per target — asking twice changes nothing.
     */
    public static function subscribe(?string $customerId, ?string $phone, string $kind, array $p): array
    {
        if (! in_array($kind, self::KINDS, true)) return ['ok' => false, 'say' => 'I can alert you about new arrivals, a piece coming back in stock, a price drop, or remind you of something at a time you choose.'];
        if (! $customerId && ! $phone) return ['ok' => false, 'say' => 'Alerts are sent by email, so they need a free BLESSLUXE account.'];
        if (! $customerId && ! self::whatsappReady()) return ['ok' => false, 'say' => 'Alerts are sent by email to an account for now — WhatsApp alerts are not switched on yet. They can create a free account on the site and ask again there.'];
        $who = fn ($q) => $customerId ? $q->where('customer_id', $customerId) : $q->where('phone', $phone)->whereNull('customer_id');
        if ($who(DB::table('luxe_alerts')->where('active', true))->count() >= self::MAX_PER_PERSON) return ['ok' => false, 'say' => 'They already have the most alerts one person can keep. Ask which to drop.'];

        $row = ['customer_id' => $customerId, 'phone' => $customerId ? null : $phone, 'kind' => $kind, 'active' => true, 'updated_at' => now()];
        $match = ['kind' => $kind];

        if ($kind === 'reminder') {
            $message = trim((string) ($p['message'] ?? ''));
            try { $due = Carbon::parse((string) ($p['scheduled_for'] ?? '')); } catch (\Throwable) { $due = null; }
            if ($message === '' || ! $due || $due->isPast()) return ['ok' => false, 'say' => 'A reminder needs what to say and a time in the future.'];
            DB::table('luxe_alerts')->insert($row + ['id' => (string) Str::ulid(), 'message' => Str::limit($message, 480, '…'), 'due_at' => $due, 'created_at' => now()]);

            return ['ok' => true, 'say' => 'Saved: they will be reminded on ' . $due->timezone('Africa/Harare')->format('D j M, H:i') . ' (Harare time).'];
        }

        if ($kind === 'new_arrival') {
            $handle = Str::lower(trim((string) ($p['category'] ?? '')));
            $known = $handle === '' || $handle === 'all' ? null : (DB::table('headings')->where('handle', $handle)->value('name') ?? DB::table('catalogues')->where('handle', $handle)->value('name'));
            if ($handle !== '' && $handle !== 'all' && ! $known) return ['ok' => false, 'say' => "There is no department or category called \"{$handle}\". Use a handle such as women, men, children, or a category the search returned."];
            $match += ['target_type' => $known ? 'category' : 'all', 'target_id' => $known ? $handle : null];
            $label = $known ?: 'the whole shop';
        } else {
            $product = Product::query()->where('id', (string) ($p['product_id'] ?? ''))->orWhere('handle', (string) ($p['product_id'] ?? '-'))->first();
            if (! $product) return ['ok' => false, 'say' => 'That alert needs a specific piece — look it up first and pass its id.'];
            $price = self::priceOf($product);
            if ($kind === 'back_in_stock' && self::inStock($product)) return ['ok' => false, 'say' => "{$product->title} can be bought right now — no need to wait."];
            if ($kind === 'price_drop') $row['baseline'] = json_encode(array_filter(['price' => $price, 'target' => isset($p['target_price']) ? (int) round(((float) $p['target_price']) * 100) : null]));
            $match += ['target_type' => 'product', 'target_id' => $product->id];
            $label = $product->title;
        }

        $existing = $who(DB::table('luxe_alerts')->where($match))->first();
        $existing
            ? DB::table('luxe_alerts')->where('id', $existing->id)->update($row)
            : DB::table('luxe_alerts')->insert($row + $match + ['id' => (string) Str::ulid(), 'last_sent_at' => now(), 'created_at' => now()]);

        $how = $customerId ? 'by email' . (self::whatsappReady() ? ' (and on WhatsApp if they opted in)' : '') : 'here on WhatsApp';
        $what = ['new_arrival' => "when something new arrives in {$label}", 'back_in_stock' => "when {$label} can be bought again", 'price_drop' => "when the price of {$label} drops"][$kind];

        return ['ok' => true, 'say' => "Saved: they will be told {$how} {$what}. It is checked every hour."];
    }

    /** Stop every alert of one kind (or all of them) for a person. Returns how many were stopped. */
    public static function stop(?string $customerId, ?string $phone, ?string $kind = null): int
    {
        if (! $customerId && ! $phone) return 0;

        return DB::table('luxe_alerts')->where('active', true)
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId), fn ($q) => $q->where('phone', $phone)->whereNull('customer_id'))
            ->when($kind, fn ($q) => $q->where('kind', $kind))->update(['active' => false, 'updated_at' => now()]);
    }

    /** For LUXE's context: what this person is already waiting to hear about, in words. */
    public static function describe(?string $customerId, ?string $phone): array
    {
        if (! $customerId && ! $phone) return [];

        return DB::table('luxe_alerts')->where('active', true)
            ->when($customerId, fn ($q) => $q->where('customer_id', $customerId), fn ($q) => $q->where('phone', $phone)->whereNull('customer_id'))
            ->orderByDesc('id')->limit(8)->get()->map(function ($a) {
                $title = $a->target_type === 'product' ? (Product::where('id', $a->target_id)->value('title') ?: 'a piece') : ($a->target_id ?: 'the whole shop');

                return match ($a->kind) {
                    'reminder'      => 'reminder on ' . Carbon::parse($a->due_at)->timezone('Africa/Harare')->format('j M H:i') . ": {$a->message}",
                    'new_arrival'   => "new arrivals in {$title}",
                    'back_in_stock' => "{$title} back in stock",
                    default         => "price drop on {$title}",
                };
            })->all();
    }

    // ─── Keeping the promises ──────────────────────────────────────

    /** Check every live alert once. Safe to run as often as you like. @return array{checked: int, sent: int} */
    public static function run(): array
    {
        $checked = $sent = 0;
        foreach (DB::table('luxe_alerts')->where('active', true)->orderBy('id')->cursor() as $a) {
            $checked++;
            try {
                if (self::check($a)) $sent++;
            } catch (\Throwable $e) {
                Log::warning('[luxe alerts] one alert could not be checked', ['alert' => $a->id, 'error' => $e->getMessage()]);
            }
        }

        return ['checked' => $checked, 'sent' => $sent];
    }

    private static function check(object $a): bool
    {
        $done = fn (bool $keepOn = false) => DB::table('luxe_alerts')->where('id', $a->id)->update(['active' => $keepOn, 'last_sent_at' => now(), 'sent_count' => $a->sent_count + 1, 'updated_at' => now()]);

        if ($a->kind === 'reminder') {
            if (! $a->due_at || now()->lt($a->due_at)) return false;
            $done();                                             // claimed first: a failed send is not sent twice an hour for ever
            self::tell($a, 'A reminder from LUXE', (string) $a->message, []);

            return true;
        }

        if ($a->kind === 'new_arrival') {
            $since = Carbon::parse($a->last_sent_at ?: $a->created_at);
            $items = self::newSince($since, $a->target_type === 'category' ? (string) $a->target_id : null);
            if (! $items) return false;
            $done(keepOn: true);
            $where = $a->target_type === 'category' ? (DB::table('headings')->where('handle', $a->target_id)->value('name') ?? DB::table('catalogues')->where('handle', $a->target_id)->value('name') ?? 'the shop') : 'the shop';
            self::tell($a, 'New at BLESSLUXE' . ($where !== 'the shop' ? " · {$where}" : ''), 'You asked to hear when something new arrived in ' . $where . '. ' . (count($items) === 1 ? 'Here it is:' : 'Here is what is new:'), $items);

            return true;
        }

        $product = Product::find($a->target_id);
        if (! $product || $product->status !== 'published') return false;
        $item = [['title' => $product->title, 'handle' => $product->handle, 'thumbnail' => $product->thumbnail, 'price_label' => self::label(self::priceOf($product))]];

        if ($a->kind === 'back_in_stock') {
            if (! self::inStock($product)) return false;
            $done();
            self::tell($a, "{$product->title} is back", "Good news — {$product->title} can be bought again.", $item);

            return true;
        }

        // price_drop
        $base = json_decode((string) $a->baseline, true) ?: [];
        $now = self::priceOf($product);
        $was = (int) ($base['price'] ?? 0);
        if (! $now || ! $was || $now >= $was || (! empty($base['target']) && $now > (int) $base['target'])) return false;
        $done();
        self::tell($a, "{$product->title} is now " . self::label($now), "The price of {$product->title} has dropped from " . self::label($was) . ' to ' . self::label($now) . '.', $item);

        return true;
    }

    /**
     * What appeared since a moment: pieces sold singly, and series that opened.
     * `handle` (when given) is a department or a catalogue.
     */
    private static function newSince(Carbon $since, ?string $handle): array
    {
        $in = fn ($q) => $handle === null ? $q : $q->whereHas('catalogues', fn ($c) => $c->where('handle', $handle)->orWhereHas('heading', fn ($h) => $h->where('handle', $handle)));
        $out = [];
        foreach ($in(Product::query()->soldSingly()->where('status', 'published')->where('created_at', '>', $since))->with(['variants.prices' => fn ($p) => $p->where('currency_code', 'usd')])->orderByDesc('created_at')->limit(6)->get() as $p) {
            $out[] = ['title' => $p->title, 'handle' => $p->handle, 'thumbnail' => $p->thumbnail, 'price_label' => self::label(self::priceOf($p))];
        }

        $series = PackCampaign::query()->where('status', 'open')->whereNull('deleted_at')->whereNull('owner_affiliate_id')->where('created_at', '>', $since)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($handle !== null, fn ($q) => $q->whereHas('slots.variant.product', $in))
            ->with(['definition:id,title', 'slots.variant.product:id,thumbnail', 'slots.variant.prices' => fn ($p) => $p->where('currency_code', 'usd')])->orderByDesc('id')->limit(40)->get();
        $seen = [];
        foreach ($series as $c) {
            $key = $c->pack_definition_id . '|' . $c->colour;                // one per piece, as the listing shows them
            if (isset($seen[$key]) || count($out) >= 8) continue;
            $seen[$key] = true;
            $price = $c->slots->map(fn ($s) => optional($s->variant?->prices->first())->amount)->filter()->min();
            // The email's link is /shop/{handle}: "series/CODE" lands on the series' own page.
            $out[] = ['title' => ($c->title ?? $c->definition?->title) . ' (series)', 'handle' => 'series/' . $c->public_code, 'thumbnail' => $c->cover_url ?: $c->slots->first()?->variant?->product?->thumbnail, 'price_label' => self::label($price ? (int) $price : null)];
        }

        return $out;
    }

    /** Reach the person every way the shop honestly can. An unsent message is logged, never retried into spam. */
    private static function tell(object $a, string $subject, string $body, array $items): void
    {
        $customer = $a->customer_id ? Customer::find($a->customer_id) : null;
        if ($customer?->email) {
            try {
                Mail::to($customer->email)->send(new AgentDigestMail(customer: $customer, subjectLine: $subject, bodyText: $body, products: $items));
            } catch (\Throwable $e) {
                Log::warning('[luxe alerts] email not sent', ['alert' => $a->id, 'error' => $e->getMessage()]);
            }
        }

        $phone = $a->phone ?: WhatsApp::phone($customer?->phone);
        if (! $phone || ! WhatsApp::configured()) return;
        $contact = WhatsApp::contact($phone);
        // Free text inside the 24-hour window; outside it only with the approved template (tell() also needs their opt-in).
        if (! WhatsApp::windowOpen($contact) && ! self::whatsappReady()) return;
        $lines = array_map(fn ($i) => '• ' . $i['title'] . (! empty($i['price_label']) ? ' — ' . $i['price_label'] : '') . "\n" . WhatsApp::link('/shop/' . $i['handle']), array_slice($items, 0, 4));
        $plain = trim($body . ($lines ? "\n\n" . implode("\n", $lines) : ''));
        // The template has ONE blank: the whole message on one line.
        WhatsApp::tell($phone, 'alert', [Str::limit(trim($body . ' ' . implode(' · ', array_map(fn ($i) => $i['title'] . ' ' . WhatsApp::link('/shop/' . $i['handle']), array_slice($items, 0, 2)))), 480, '…')], $plain, 'luxe-alert-' . $a->id . '-' . ($a->sent_count + 1));
    }

    private static function priceOf(Product $p): ?int
    {
        $price = DB::table('variant_prices as vp')->join('product_variants as v', 'v.id', '=', 'vp.variant_id')->where('v.product_id', $p->id)->where('vp.currency_code', 'usd')->min('vp.amount');

        return $price !== null ? (int) $price : null;
    }

    private static function inStock(Product $p): bool
    {
        return $p->status === 'published' && DB::table('product_variants')->where('product_id', $p->id)->where(fn ($q) => $q->where('manage_inventory', false)->orWhere('inventory_quantity', '>', 0))->exists();
    }

    private static function label(?int $cents): ?string
    {
        return $cents ? '$' . number_format($cents / 100, 2) : null;
    }
}
