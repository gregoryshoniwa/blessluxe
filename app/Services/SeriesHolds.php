<?php

namespace App\Services;

use App\Mail\SeriesReadyMail;
use App\Models\CartLineItem;
use App\Models\PackCampaign;
use App\Models\PackSlot;
use App\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * A series is HELD first and PAID last (the owner's rule, Dec 2026).
 *
 * Before this a buyer paid as they took a size, and the shop only asked the
 * supplier once every size was paid — so when the supplier had sold out, a whole
 * group had to be paid back. Now nobody pays until the run is certain:
 *
 *   collecting  sizes are still open; taking one is a HOLD — a name, a phone and
 *               an email, no money.
 *   checking    every size is held. Staff are rung and ask the supplier whether
 *               the run is still there. Nothing can be paid yet.
 *   paying      staff approved it. Every holder is told, with a link, and has
 *               PAY_HOURS to pay. A size nobody pays for in that time is open
 *               again — and whoever takes it can pay at once.
 *   filled      every size is paid: the run is ordered (PackController::markPaidForOrder).
 *
 * The campaign's `status` stays `open` through the first three — the phase is
 * READ from `approved_at` and the sizes, never stored, so nothing can leave it
 * saying one thing while the sizes say another. "The supplier no longer has it"
 * is the existing cancel: nobody paid, so nobody is owed anything.
 *
 * A hold is the only thing a guest gives us, so the contact details live on the
 * size (`holder_*`) and NEVER leave the server except to staff.
 */
class SeriesHolds
{
    /** How long a holder has to pay once the series is approved. */
    public const PAY_HOURS = 48;

    /** How many runs of one series may be open at once — a stop against a script, far above real demand. */
    public const MAX_OPEN_RUNS = 40;

    /** collecting · checking · paying · filled · closed */
    public static function phase(PackCampaign|\stdClass $campaign, ?int $available = null): string
    {
        if ($campaign->status === 'filled') return 'filled';
        if ($campaign->status !== 'open') return 'closed';
        if ($campaign->approved_at) return 'paying';
        $available ??= DB::table('pack_slots')->where('pack_campaign_id', $campaign->id)->whereNull('deleted_at')->where('status', 'available')->count();

        return $available === 0 ? 'checking' : 'collecting';
    }

    /**
     * Who is holding: an account's own details (never asked for), or what a guest typed.
     *
     * @return array{name: string, phone: string, email: string}|array{error: string}
     */
    public static function contact(Request $request, $customer): array
    {
        $name = trim((string) ($request->input('name') ?: ($customer ? trim($customer->first_name . ' ' . $customer->last_name) : '')));
        $phone = trim((string) ($request->input('phone') ?: ($customer->phone ?? '')));
        $email = strtolower(trim((string) ($customer->email ?? $request->input('email') ?? '')));

        // Signed in: the account's own details are used. The one thing it may still be asked for is a phone
        // it never gave — and that is then kept on the profile, so it is asked once.
        if ($customer && mb_strlen($name) < 2) $name = Str::before($email, '@');
        if (mb_strlen($name) < 2) return ['error' => 'Tell us your name, so we know whose size this is.'];
        if (! WhatsApp::phone($phone)) return ['error' => $customer ? 'Add a phone number we can reach you on when the series is ready to pay for. It is saved to your account, so you are only asked once.' : 'Give a phone number we can reach you on when the series is ready to pay for.'];
        if ($customer && ! WhatsApp::phone((string) $customer->phone)) {
            DB::table('customers')->where('id', $customer->id)->update(['phone' => Str::limit($phone, 40, ''), 'updated_at' => now()]);
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) return ['error' => 'Give an email address — the link to pay is sent there.'];

        return ['name' => Str::limit($name, 120, ''), 'phone' => Str::limit($phone, 40, ''), 'email' => Str::limit($email, 190, '')];
    }

    /**
     * Sizes whose time to pay ran out are open again, and leave whatever bag they
     * were in. Runs as a series is read (no scheduler needed) and hourly for all.
     */
    public static function reap(?string $campaignId = null): int
    {
        $lapsed = DB::table('pack_slots')->where('status', 'reserved')->whereNotNull('reserved_until')->where('reserved_until', '<', now())
            ->when($campaignId, fn ($q) => $q->where('pack_campaign_id', $campaignId))->pluck('id');
        foreach ($lapsed as $id) self::free($id);

        return $lapsed->count();
    }

    /** A held size becomes open: nobody's, in nobody's bag. Never touches a paid one. */
    public static function free(string $slotId): bool
    {
        $freed = DB::table('pack_slots')->where('id', $slotId)->where('status', 'reserved')->update([
            'status' => 'available', 'customer_id' => null, 'holder_token' => null, 'reserved_until' => null,
            'holder_name' => null, 'holder_phone' => null, 'holder_email' => null, 'held_at' => null,
            'pay_token' => null, 'pay_told_at' => null, 'affiliate_code' => null, 'buyer_initials' => null, 'updated_at' => now(),
        ]);
        if ($freed) {
            DB::table('cart_line_items')->where('metadata->pack_slot_id', $slotId)->delete();
            // Not approved yet: the run is no longer complete, so staff are rung again when it is.
            $campaignId = DB::table('pack_slots')->where('id', $slotId)->value('pack_campaign_id');
            DB::table('pack_campaigns')->where('id', $campaignId)->whereNull('approved_at')->update(['ready_at' => null]);
            TelegramPosts::later($campaignId);
        }

        return (bool) $freed;
    }

    /**
     * Take a size. No money, no bag: it is yours until the series is approved,
     * and then for PAY_HOURS.
     *
     * @param  array{0: ?string, 1: string}  $holder  [customer id, this browser's token]
     * @return array{slot: PackSlot, phase: string}|array{error: string, status: int, needs?: string}
     */
    public static function hold(Request $request, PackCampaign $campaign, string $slotId, array $holder, $customer, callable $holds): array
    {
        [$customerId, $token] = $holder;
        if ($campaign->status !== 'open') return ['error' => 'This series is no longer taking sizes.', 'status' => 422];

        // The colour first: it is asked on the size board, before the form that asks who they are.
        $choices = array_column((array) $campaign->colours, 'name');
        if ($choices && ! in_array((string) $request->input('colour', ''), $choices, true)) return ['error' => 'Choose a colour first.', 'status' => 422, 'needs' => 'colour'];

        $contact = self::contact($request, $customer);
        if (isset($contact['error'])) return ['error' => $contact['error'], 'status' => 422, 'needs' => 'contact'];

        $seller = AffiliatePricing::viewing($request);

        $out = DB::transaction(function () use ($request, $campaign, $slotId, $customerId, $token, $contact, $seller, $holds, $choices) {
            $slot = PackSlot::where('id', $slotId)->where('pack_campaign_id', $campaign->id)->lockForUpdate()->first();
            if (! $slot) return ['error' => 'That size is not in this series.', 'status' => 404];
            $mine = $slot->status === 'reserved' && $holds($slot);
            if ($slot->status !== 'available' && ! $mine) return ['error' => 'Sorry — someone else just took that size.', 'status' => 409];

            // A series whose sizes come in any colour: the holder says which, and the size
            // becomes that colour's variant — so the colour is on the order, not in a note.
            $variantId = $slot->variant_id;
            if ($choices) {
                $colour = (string) $request->input('colour', '');
                $productId = ProductVariant::where('id', $slot->variant_id)->value('product_id');
                $variantId = ProductVariant::where('product_id', $productId)->where('title', QuickSeries::variantKey((string) $slot->size_label, $colour))->value('id') ?: $variantId;
            }

            $slot->update([
                'status'         => 'reserved',
                'variant_id'     => $variantId,
                'customer_id'    => $customerId,
                'holder_token'   => $mine ? ($slot->holder_token ?: $token) : $token,
                'holder_name'    => $contact['name'],
                'holder_phone'   => $contact['phone'],
                'holder_email'   => $contact['email'],
                // The two initials the board shows. An account's are read from the account.
                'buyer_initials' => $customerId ? null : \App\Http\Controllers\Api\PackController::initialsOf($contact['name']),
                'held_at'        => $mine ? ($slot->held_at ?: now()) : now(),
                'pay_token'      => $slot->pay_token && $mine ? $slot->pay_token : Str::random(40),
                'affiliate_code' => $mine ? $slot->affiliate_code : $seller?->code,
                // Approved already (someone's time ran out and the size came back): the clock starts now.
                'reserved_until' => $campaign->approved_at ? ($mine && $slot->reserved_until ? $slot->reserved_until : now()->addHours(self::PAY_HOURS)) : null,
            ]);
            // The colour changed on a size already in the bag: the bag line follows.
            DB::table('cart_line_items')->where('metadata->pack_slot_id', $slot->id)->where('variant_id', '!=', $variantId)
                ->update(['variant_id' => $variantId, 'updated_at' => now()]);

            return ['slot' => $slot->fresh()];
        });
        if (isset($out['error'])) return $out;

        if ($request->boolean('whatsapp_updates')) WhatsApp::optIn($contact['phone'], $customerId, $contact['name']);
        // After the answer has gone back: "it's yours" to them, "another size was taken" to the others who asked.
        $slotId = $out['slot']->id;
        defer(function () use ($slotId) {
            try {
                self::tellHeld($slotId);
                self::tellProgress($slotId);
            } catch (\Throwable $e) {
                Log::warning('[series] could not send the WhatsApp news of a hold', ['slot' => $slotId, 'error' => $e->getMessage()]);
            }
        });
        self::ready($campaign);
        TelegramPosts::later($campaign->id);

        return $out + ['phase' => self::phase($campaign->fresh())];
    }

    /**
     * THE NEXT RUN. A series is like a rail in a shop: one piece of each size. When
     * the size someone wants is taken, they are not turned away and staff do not
     * have to list the series again — the same series opens again by itself as
     * "run 2" (same piece, sizes, colours, price), and their size is held THERE.
     * A third person wanting that size lands in run 3, and so on: each asker goes
     * to the EARLIEST run where the size is still open, so runs fill in order and
     * a new one exists only because someone actually asked for it.
     *
     * Every run is an ordinary series: it is confirmed with the supplier, approved
     * and paid for on its own. Browsing shows one card per piece (the listing's
     * own rule), so twenty runs are still one card.
     *
     * @return array{campaign: PackCampaign, slot: PackSlot}|array{error: string, status: int}
     */
    public static function nextRun(PackCampaign $campaign, PackSlot $wanted): array
    {
        if (! in_array($campaign->status, ['open', 'filled'], true)) return ['error' => 'This series is closed.', 'status' => 422];
        $rootId = $campaign->run_of ?: $campaign->id;

        return DB::transaction(function () use ($campaign, $wanted, $rootId) {
            // One at a time per series: two people asking in the same second share ONE new run.
            PackCampaign::where('id', $rootId)->lockForUpdate()->first();

            $runs = PackCampaign::where(fn ($w) => $w->where('id', $rootId)->orWhere('run_of', $rootId))
                ->where('status', 'open')->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->orderBy('run_no')->orderBy('created_at')->get();
            foreach ($runs as $run) {
                $slot = PackSlot::where('pack_campaign_id', $run->id)->where('size_label', $wanted->size_label)->where('status', 'available')->first();
                if ($slot) return ['campaign' => $run, 'slot' => $slot];
            }
            if ($runs->count() >= self::MAX_OPEN_RUNS) return ['error' => 'That size is taken in every run for now. Message us and we will tell you when one opens.', 'status' => 422];

            // Nobody has that size free: open the next run.
            $root = PackCampaign::find($rootId) ?: $campaign;
            $run = $campaign->replicate(['public_code', 'status', 'ready_at', 'approved_at', 'approved_by', 'refunds_started_at', 'expires_at', 'run_of', 'run_no', 'deleted_at']);
            $run->id = 'pcam_' . Str::random(16);
            $run->public_code = \App\Http\Controllers\Api\Admin\AdminPackController::makePublicCode();
            $run->status = 'open';
            $run->run_of = $rootId;
            $run->run_no = 1 + (int) PackCampaign::withTrashed()->where(fn ($w) => $w->where('id', $rootId)->orWhere('run_of', $rootId))->max('run_no');
            // The same time to fill as the first run was given, counted from today.
            $run->expires_at = $root->expires_at && $root->created_at ? now()->addSeconds(max(86400, $root->created_at->diffInSeconds($root->expires_at))) : null;
            $run->save();

            $firstColour = array_column((array) $campaign->colours, 'name')[0] ?? null;
            $made = null;
            foreach (PackSlot::where('pack_campaign_id', $campaign->id)->orderBy('created_at')->orderBy('id')->get() as $s) {
                // A pick-your-colour size sits on the first colour until someone chooses; a taken one was re-pointed.
                $variantId = $s->variant_id;
                if ($firstColour) {
                    $productId = ProductVariant::where('id', $s->variant_id)->value('product_id');
                    $variantId = ProductVariant::where('product_id', $productId)->where('title', QuickSeries::variantKey((string) $s->size_label, $firstColour))->value('id') ?: $variantId;
                }
                $new = PackSlot::create(['id' => 'pslot_' . Str::random(16), 'pack_campaign_id' => $run->id, 'variant_id' => $variantId, 'size_label' => $s->size_label, 'status' => 'available']);
                if ($s->size_label === $wanted->size_label && ! $made) $made = $new;
            }

            return ['campaign' => $run, 'slot' => $made];
        });
    }

    /**
     * THE LINE for each size, across every run of this series. A run has one of each
     * size, so the people who want size L stand in a line: number 1 has it in run 1,
     * number 2 in run 2… For this run's page, per size:
     *   `place`  — where the person who has it HERE stands (those in earlier runs + 1)
     *   `behind` — how many have tapped in after them, in later runs
     *   `total`  — everyone holding or paid for that size, all runs
     *   `next`   — the number someone tapping in now would be
     * Counts only — nobody is named.
     *
     * @return array<string, array{place: int, behind: int, total: int, next: int}>
     */
    public static function line(PackCampaign $campaign): array
    {
        $rootId = $campaign->run_of ?: $campaign->id;
        $runs = PackCampaign::where(fn ($w) => $w->where('id', $rootId)->orWhere('run_of', $rootId))
            ->whereIn('status', ['open', 'filled'])->whereNull('deleted_at')->orderBy('run_no')->orderBy('created_at')->get(['id', 'run_no', 'status', 'expires_at']);
        $slots = DB::table('pack_slots')->whereIn('pack_campaign_id', $runs->pluck('id'))->whereNull('deleted_at')->get(['pack_campaign_id', 'size_label', 'status'])->groupBy('size_label');

        $out = [];
        foreach ($slots as $size => $rows) {
            $by = $rows->keyBy('pack_campaign_id');
            $ahead = 0; $behind = 0; $total = 0; $next = null; $seen = false;
            foreach ($runs as $run) {
                $taken = ($by[$run->id]->status ?? 'available') !== 'available';
                $joinable = $run->status === 'open' && (! $run->expires_at || $run->expires_at->isFuture());
                // The first open run where the size is free is where the next person lands.
                if (! $taken && $joinable && $next === null && isset($by[$run->id])) $next = $total + 1;
                if ($run->id === $campaign->id) { $seen = true; if ($taken) $total++; continue; }
                if ($taken) { $total++; $seen ? $behind++ : $ahead++; }
            }
            $out[(string) $size] = ['place' => $ahead + 1, 'behind' => $behind, 'total' => $total, 'next' => $next ?? $total + 1];
        }

        return $out;
    }

    /** The other runs of this series that are open: their code, number and how full. */
    public static function siblings(PackCampaign $campaign): array
    {
        $rootId = $campaign->run_of ?: $campaign->id;
        $runs = PackCampaign::where(fn ($w) => $w->where('id', $rootId)->orWhere('run_of', $rootId))->where('id', '!=', $campaign->id)
            ->where('status', 'open')->whereNull('deleted_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('run_no')->get(['id', 'public_code', 'run_no']);
        if ($runs->isEmpty()) return [];
        $slots = DB::table('pack_slots')->whereIn('pack_campaign_id', $runs->pluck('id'))->whereNull('deleted_at')->get(['pack_campaign_id', 'status', 'size_label'])->groupBy('pack_campaign_id');

        return $runs->map(fn ($r) => [
            'code' => $r->public_code, 'run_no' => (int) $r->run_no,
            'total' => ($mine = $slots->get($r->id, collect()))->count(), 'taken' => $mine->where('status', '!=', 'available')->count(),
            'open_sizes' => $mine->where('status', 'available')->pluck('size_label')->values()->all(),
        ])->all();
    }

    /** Every size is taken for the first time since it last wasn't: ring staff, once. */
    public static function ready(PackCampaign $campaign): void
    {
        if ($campaign->approved_at || $campaign->status !== 'open') return;
        if (DB::table('pack_slots')->where('pack_campaign_id', $campaign->id)->whereNull('deleted_at')->where('status', 'available')->exists()) return;
        $claimed = DB::table('pack_campaigns')->where('id', $campaign->id)->whereNull('ready_at')->whereNull('approved_at')->update(['ready_at' => now()]);
        if (! $claimed) return;

        try {
            Notifications::forAllAdmins('series_ready', self::title($campaign) . ($campaign->run_no > 1 ? " (run {$campaign->run_no})" : '') . ' — every size is held',
                'Ask the supplier whether the run is still available. Approve it and everyone is asked to pay; if it is gone, cancel it — nobody has paid.',
                '/admin/quick?tab=series&q=' . $campaign->public_code);
        } catch (\Throwable $e) {
            Log::warning('[series] could not ring staff that a series is ready', ['campaign' => $campaign->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Staff confirmed the run with the supplier. Every holder gets PAY_HOURS and is told.
     *
     * @return array{ok: true, told: int}|array{error: string}
     */
    public static function approve(PackCampaign $campaign, ?string $by): array
    {
        if ($campaign->status !== 'open') return ['error' => 'This series is not open.'];
        if ($campaign->approved_at) return ['error' => 'This series is already approved.'];
        $open = DB::table('pack_slots')->where('pack_campaign_id', $campaign->id)->whereNull('deleted_at')->where('status', 'available')->count();
        if ($open > 0) return ['error' => "{$open} size" . ($open === 1 ? ' is' : 's are') . ' still open. A series is approved once every size is held.'];

        $until = now()->addHours(self::PAY_HOURS);
        $claimed = DB::table('pack_campaigns')->where('id', $campaign->id)->where('status', 'open')->whereNull('approved_at')
            ->update(['approved_at' => now(), 'approved_by' => $by, 'updated_at' => now()]);
        if (! $claimed) return ['error' => 'This series is already approved.'];

        // A deadline must not close the series while people are still inside their time to pay.
        if ($campaign->expires_at && $campaign->expires_at->lt($until)) {
            DB::table('pack_campaigns')->where('id', $campaign->id)->update(['expires_at' => $until->copy()->addHours(2)]);
        }
        DB::table('pack_slots')->where('pack_campaign_id', $campaign->id)->where('status', 'reserved')->update(['reserved_until' => $until, 'updated_at' => now()]);

        TelegramPosts::later($campaign->id);

        return ['ok' => true, 'told' => self::tellToPay($campaign->fresh())];
    }

    /** The size board on ONE line (a template's blank can't hold a line break): "44 🟢 open · 46 🟡 held GS · 48 ✅ paid TN". */
    public static function boardLine(PackCampaign $campaign): string
    {
        // Who took a size is two initials, exactly as the series page and the Telegram post show — never a name.
        return \App\Support\Sizes::sort(PackSlot::with('customer:id,first_name,last_name')->where('pack_campaign_id', $campaign->id)->get(), 'size_label')
            ->map(function ($s) {
                $who = $s->status === 'available' ? '' : (string) \App\Http\Controllers\Api\PackController::slotInitials($s);

                return $s->size_label . ' ' . match ($s->status) { 'available' => '🟢 open', 'paid' => '✅ paid', default => '🟡 held' } . ($who !== '' ? ' ' . $who : '');
            })->implode(' · ');
    }

    /** What a card template needs beside its words: the series' photo (a public JPEG) and the end of its button's address. */
    private static function card(PackCampaign $campaign, array $params, ?string $payToken = null): array
    {
        $site = rtrim((string) config('app.url'), '/');

        return ['params' => $params, 'image' => $site . '/api/store/series/' . $campaign->public_code . '/card.jpg',
            'button' => $campaign->public_code . ($payToken ? '?hold=' . $payToken : '')];
    }

    /**
     * "Size 46 is yours — nothing to pay yet", on WhatsApp, to whoever just held it — once per hold
     * (the hold's own pay token is the key, so changing its colour or ticking the box later never repeats
     * it). Only to someone WhatsApp may be used for: `WhatsApp::tell` decides.
     */
    public static function tellHeld(string $slotId): bool
    {
        $slot = PackSlot::where('id', $slotId)->where('status', 'reserved')->first();
        $campaign = $slot ? PackCampaign::with('definition')->find($slot->pack_campaign_id) : null;
        if (! $campaign || $campaign->status !== 'open') return false;
        $title = self::title($campaign);
        $name = WhatsApp::firstName((string) $slot->holder_name);
        $size = (string) $slot->size_label;
        $link = url('/shop/series/' . $campaign->public_code) . '?hold=' . $slot->pay_token;
        // The same news on Telegram, for whoever pressed Start on our bot (free; its own once-only key).
        TelegramTell::tell($slot, $campaign, 'held', $campaign->approved_at
            ? "Size {$size} is yours — and this series is already confirmed. Please pay within " . self::PAY_HOURS . ' hours to keep it.'
            : "Size {$size} is yours. Nothing to pay yet — we'll tell you here when every size is taken and the supplier has confirmed the run.",
            $campaign->approved_at ? 'Pay for my size' : 'See my size', $link, 'held-' . $slot->pay_token);
        // And by email, to everyone who holds a size — it carries their own link, good on any device. Once per hold.
        $email = $slot->holder_email ?: ($slot->customer_id ? DB::table('customers')->where('id', $slot->customer_id)->value('email') : null);
        if ($email && Cache::add('series-held-mail-' . $slot->pay_token, 1, now()->addDays(60))) {
            try {
                Mail::to($email)->send($campaign->approved_at
                    ? new SeriesReadyMail($title, $size, ($slot->reserved_until ?: now()->addHours(self::PAY_HOURS))->copy()->timezone('Africa/Harare')->format('D j M, H:i'), $link, $name)
                    : new SeriesReadyMail($title, $size, '', $link, $name, "Size {$size} in {$title} is yours",
                        "You are holding size {$size}. There is nothing to pay yet — we will tell you when every size is taken and the supplier has confirmed the run. The button below opens your size on any device.", 'See my size'));
            } catch (\Throwable $e) {
                Log::warning('[series] could not email a hold', ['slot' => $slot->id, 'error' => $e->getMessage()]);
            }
        }
        if (! $slot->holder_phone) return false;
        // A size taken in a series that is ALREADY confirmed has its time to pay from this moment: that is the news.
        if ($campaign->approved_at) {
            $deadline = ($slot->reserved_until ?: now()->addHours(self::PAY_HOURS))->copy()->timezone('Africa/Harare')->format('D j M, H:i');

            return WhatsApp::tell($slot->holder_phone, 'series_ready', [$name, $title, $size, $deadline, $link],
                "Hi {$name}, size {$size} in {$title} is yours — and this series is already confirmed with the supplier.\n\nPlease pay by {$deadline} to keep it:\n{$link}",
                'series-held-' . $slot->pay_token, self::card($campaign, [$name, $title, $size, $deadline], $slot->pay_token));
        }

        return WhatsApp::tell($slot->holder_phone, 'series_held', [$name, $title, $size, $link],
            "Hi {$name}, size {$size} in {$title} is yours. Nothing to pay yet — we will message you when every size is taken and the supplier has confirmed the run.\n\nYour size, on any device:\n{$link}",
            'series-held-' . $slot->pay_token, self::card($campaign, [$name, $title, $size, self::boardLine($campaign)], $slot->pay_token));
    }

    /**
     * "Another size was taken — 2 of 4 now", on WhatsApp, to everyone ELSE in the series who asked for
     * WhatsApp news — once per new hold per person (the owner asked for it, 12 Dec 2026, knowing each one
     * outside the 24-hour window is a paid template). Never names who took it. Stops once the series is
     * approved: from there each person hears about their own size.
     */
    public static function tellProgress(string $slotId): int
    {
        $slot = PackSlot::where('id', $slotId)->where('status', 'reserved')->first();
        $campaign = $slot ? PackCampaign::with('definition')->find($slot->pack_campaign_id) : null;
        if (! $campaign || $campaign->status !== 'open' || $campaign->approved_at) return 0;
        $all = PackSlot::where('pack_campaign_id', $campaign->id)->get();
        $taken = $all->where('status', '!=', 'available')->count();
        $total = $all->count();
        $title = self::title($campaign);
        $stands = $taken >= $total
            ? "all {$total} sizes are now taken, and we are confirming the run with the supplier"
            : "{$taken} of {$total} sizes are now taken";
        $link = url('/shop/series/' . $campaign->public_code);
        $by = WhatsApp::phone($slot->holder_phone);

        $board = self::boardLine($campaign);
        $told = 0;
        // Telegram: everyone else in the series who linked a chat — one each, however many sizes they hold.
        $joiner = $slot->customer_id ?: $slot->holder_token;
        foreach ($all->where('status', '!=', 'available')->filter(fn ($s) => ($s->customer_id ?: $s->holder_token) !== $joiner)->unique(fn ($s) => $s->customer_id ?: $s->holder_token) as $other) {
            if (TelegramTell::tell($other, $campaign, 'progress', 'Another size was taken: ' . $stands . '.', 'See the series', $link, 'progress-' . $slot->pay_token)) $told++;
        }
        // By email too (the owner asked, 12 Dec 2026): everyone else holding a size, once per new hold per address.
        $emails = DB::table('customers')->whereIn('id', $all->pluck('customer_id')->filter()->unique()->all())->pluck('email', 'id');
        foreach ($all->where('status', '!=', 'available')->filter(fn ($s) => ($s->customer_id ?: $s->holder_token) !== $joiner) as $other) {
            $to = strtolower((string) ($other->holder_email ?: ($emails[$other->customer_id] ?? '')));
            if ($to === '' || ! Cache::add('series-progress-mail-' . $slot->pay_token . '-' . sha1($to), 1, now()->addDays(60))) continue;
            try {
                Mail::to($to)->send(new SeriesReadyMail($title, (string) $other->size_label, '', $link, WhatsApp::firstName((string) $other->holder_name),
                    "Another size was taken in {$title}", ucfirst($stands) . '. Sizes now: ' . $board . '. There is still nothing to pay — we will tell you when it is time.', 'See the series'));
                $told++;
            } catch (\Throwable $e) {
                Log::warning('[series] could not email progress', ['slot' => $other->id, 'error' => $e->getMessage()]);
            }
        }
        $others = $all->where('status', '!=', 'available')->filter(fn ($s) => $s->holder_phone && WhatsApp::phone($s->holder_phone) && WhatsApp::phone($s->holder_phone) !== $by)
            ->unique(fn ($s) => WhatsApp::phone($s->holder_phone));
        foreach ($others as $other) {
            $name = WhatsApp::firstName((string) $other->holder_name);
            if (WhatsApp::tell($other->holder_phone, 'series_progress', [$name, $title, $stands, $link],
                "Hi {$name}, another size was taken in {$title}: {$stands}.\n\nShare it to fill it faster:\n{$link}",
                'series-progress-' . $slot->pay_token . '-' . WhatsApp::phone($other->holder_phone),
                self::card($campaign, [$name, $title, $stands, $board]))) $told++;
        }

        return $told;
    }

    /** How long before the time to pay runs out a holder is reminded, once. */
    public const REMIND_HOURS = 12;

    /**
     * "Your size is still waiting — pay by …", once per holder, in the last REMIND_HOURS of their time:
     * the bell, an email, WhatsApp where allowed. Hourly (`series:settle`); a size held with less time
     * left than that was told to pay a moment ago and is not told twice.
     */
    public static function remind(): int
    {
        $slots = PackSlot::where('status', 'reserved')->whereNull('pay_reminded_at')->whereNotNull('pay_told_at')->whereNotNull('reserved_until')
            ->where('reserved_until', '>', now()->addMinutes(30))->where('reserved_until', '<=', now()->addHours(self::REMIND_HOURS))
            ->where('pay_told_at', '<', now()->subHours(2))->limit(200)->get();
        $told = 0;
        foreach ($slots->groupBy(fn ($s) => $s->pack_campaign_id . '|' . ($s->customer_id ?: $s->holder_token)) as $mine) {
            $first = $mine->first();
            // Claimed first, so two sweeps never remind twice.
            if (! DB::table('pack_slots')->whereIn('id', $mine->pluck('id'))->whereNull('pay_reminded_at')->update(['pay_reminded_at' => now()])) continue;
            $campaign = PackCampaign::with('definition')->find($first->pack_campaign_id);
            if (! $campaign || $campaign->status !== 'open' || ! $campaign->approved_at) continue;
            $title = self::title($campaign);
            $sizes = $mine->pluck('size_label')->implode(', ');
            $deadline = $first->reserved_until->copy()->timezone('Africa/Harare')->format('D j M, H:i');
            $link = url('/shop/series/' . $campaign->public_code) . '?hold=' . $first->pay_token;
            $name = WhatsApp::firstName((string) $first->holder_name);
            $note = "Your size {$sizes} is still waiting for you. Please pay by {$deadline} (Harare time) to keep it — after that it is offered to someone else.";
            try {
                if ($first->customer_id) Notifications::forCustomer($first->customer_id, 'series_pay', "{$title}: pay for your size by {$deadline}", $note, '/shop/series/' . $campaign->public_code);
                if ($first->holder_email) Mail::to($first->holder_email)->send(new SeriesReadyMail($title, $sizes, $deadline, $link, $name, "Reminder: pay for your size in {$title} by {$deadline}", $note, 'Pay for my size'));
                TelegramTell::tell($first, $campaign, 'reminder', "A reminder: your size {$sizes} is still waiting. Please pay by {$deadline} to keep it — after that it is offered to someone else.", 'Pay for my size', $link, 'remind-' . $campaign->id . '-' . $first->id);
                if ($first->holder_phone) WhatsApp::tell($first->holder_phone, 'series_reminder', [$name, $title, $sizes, $deadline, $link],
                    "Hi {$name}, a reminder: your size {$sizes} in {$title} is still waiting.\n\nPlease pay by {$deadline} to keep it:\n{$link}\n\nAfter that it is offered to someone else.",
                    'series-remind-' . $campaign->id . '-' . $first->id, self::card($campaign, [$name, $title, $sizes, $deadline], $first->pay_token));
            } catch (\Throwable $e) {
                Log::warning('[series] could not remind a holder to pay', ['campaign' => $campaign->id, 'slot' => $first->id, 'error' => $e->getMessage()]);
            }
            $told++;
        }

        return $told;
    }

    /**
     * WhatsApp updates for whoever holds these sizes: on, off, or null when it can't be offered (no
     * WhatsApp on this server, no phone on the hold, or they sent STOP — only they can undo that, by
     * sending START). The number itself never leaves the server.
     *
     * @param iterable<PackSlot|\stdClass> $mine the caller's OWN held or paid sizes
     */
    public static function updates(iterable $mine): ?bool
    {
        if (! WhatsApp::configured()) return null;
        foreach ($mine as $s) {
            if (! ($phone = WhatsApp::phone($s->holder_phone ?? null))) continue;
            $contact = WhatsApp::contact($phone);
            if ($contact?->opted_out_at) return null;

            return (bool) $contact?->opted_in_at;
        }

        return null;
    }

    /** Switch them on or off for the number on the caller's own sizes. Off only stops what we START — a reply to them still goes. */
    public static function setUpdates(iterable $mine, bool $on): ?bool
    {
        if (self::updates($mine) === null) return null;
        foreach ($mine as $s) {
            if (! ($phone = WhatsApp::phone($s->holder_phone ?? null))) continue;
            if ($on) {
                WhatsApp::optIn($phone, $s->customer_id ?: null, $s->holder_name ?: null);
                // Ticked after holding: the "it's yours" they would have had (once — the same key).
                if (($s->status ?? null) === 'reserved' && ! empty($s->id)) self::tellHeld($s->id);
            }
            else DB::table('whatsapp_contacts')->where('phone', $phone)->update(['opted_in_at' => null, 'updated_at' => now()]);
        }

        return self::updates($mine);
    }

    /** "It's confirmed — pay for your size by …", once per holder: the bell, an email, WhatsApp where allowed. */
    public static function tellToPay(PackCampaign $campaign): int
    {
        $title = self::title($campaign);
        $slots = PackSlot::where('pack_campaign_id', $campaign->id)->where('status', 'reserved')->whereNull('pay_told_at')->get();
        $told = 0;

        foreach ($slots->groupBy(fn ($s) => $s->customer_id ?: $s->holder_token) as $mine) {
            $first = $mine->first();
            $sizes = $mine->pluck('size_label')->implode(', ');
            $by = $first->reserved_until ?: now()->addHours(self::PAY_HOURS);
            $deadline = $by->copy()->timezone('Africa/Harare')->format('D j M, H:i');
            $link = url('/shop/series/' . $campaign->public_code) . '?hold=' . $first->pay_token;
            $name = WhatsApp::firstName((string) $first->holder_name);

            try {
                if ($first->customer_id) {
                    Notifications::forCustomer($first->customer_id, 'series_pay', "{$title} is confirmed — pay for your size",
                        "The supplier has confirmed the run. Pay for size {$sizes} by {$deadline} to keep it.", '/shop/series/' . $campaign->public_code);
                }
                if ($first->holder_email) Mail::to($first->holder_email)->send(new SeriesReadyMail($title, $sizes, $deadline, $link, $name));
                TelegramTell::tell($first, $campaign, 'ready', "Good news: every size is taken and the supplier has confirmed the run. Please pay for size {$sizes} by {$deadline} to keep it.", 'Pay for my size', $link, 'ready-' . $campaign->id . '-' . $first->id);
                if ($first->holder_phone) WhatsApp::tell($first->holder_phone, 'series_ready', [$name, $title, $sizes, $deadline, $link],
                    "Hi {$name}, good news: {$title} is complete and the supplier has confirmed it.\n\nPlease pay for size {$sizes} by {$deadline} to keep it:\n{$link}\n\nA size that isn't paid for by then is offered to someone else.",
                    'series-ready-' . $campaign->id . '-' . $first->id, self::card($campaign, [$name, $title, $sizes, $deadline], $first->pay_token));
            } catch (\Throwable $e) {
                Log::warning('[series] approved, but could not tell a holder', ['campaign' => $campaign->id, 'slot' => $first->id, 'error' => $e->getMessage()]);
            }
            DB::table('pack_slots')->whereIn('id', $mine->pluck('id'))->update(['pay_told_at' => now()]);
            $told++;
        }

        return $told;
    }

    /**
     * The held size goes into this browser's bag, to be paid for. Only once the
     * series is approved, and only by whoever holds it.
     *
     * @return array{ok: true}|array{error: string, status: int}
     */
    public static function toBag(Request $request, PackCampaign $campaign, PackSlot $slot): array
    {
        $why = self::whyNotPayable($campaign, $slot);
        if ($why) return ['error' => $why, 'status' => 422];

        DB::transaction(function () use ($request, $campaign, $slot) {
            $cartId = $request->session()->get('cart_id');
            if (! $cartId || ! DB::table('carts')->where('id', $cartId)->exists()) {
                $cartId = 'cart_' . Str::random(20);
                DB::table('carts')->insert(['id' => $cartId, 'created_at' => now(), 'updated_at' => now()]);
                $request->session()->put('cart_id', $cartId);
            }
            $variant = ProductVariant::with(['prices' => fn ($q) => $q->where('currency_code', 'usd')])->find($slot->variant_id);
            $unitPrice = (int) (optional($variant?->prices->first())->amount ?? 0);

            // One bag line per size, in ONE bag: opened on another device, it moves there.
            DB::table('cart_line_items')->where('metadata->pack_slot_id', $slot->id)->delete();
            CartLineItem::create([
                'id' => 'cli_' . Str::random(20), 'cart_id' => $cartId, 'variant_id' => $slot->variant_id, 'quantity' => 1, 'unit_price' => $unitPrice,
                'metadata' => [
                    'pack_slot_id' => $slot->id, 'pack_campaign_id' => $campaign->id, 'pack_public_code' => $campaign->public_code,
                // Taken inside an affiliate's shop: the size is theirs to earn on (a share of its
                // profit, like a single piece). A series has no markup — its price is the group's.
                ] + ($slot->affiliate_code ? ['affiliate_code' => $slot->affiliate_code, 'base_price' => $unitPrice] : []),
            ]);
            self::keepWhilePaying($slot->id);
        });

        return ['ok' => true];
    }

    /** Why this size can't be paid for right now — null when it can. The checkout asks the same question. */
    public static function whyNotPayable(PackCampaign|\stdClass|null $campaign, PackSlot|\stdClass|null $slot): ?string
    {
        if (! $campaign || ! $slot) return 'That size is no longer in a series.';
        if ($campaign->status !== 'open') return 'This series is closed, so there is nothing to pay.';
        if (! $campaign->approved_at) return 'Nothing to pay yet: this series is paid for only once every size is held and we have confirmed it with the supplier. We will tell you the moment it is.';
        if ($slot->status !== 'reserved') return $slot->status === 'paid' ? 'That size is already paid for.' : 'Your time to pay for that size ran out and it is open again. Take it again from the series page if it is still there.';

        return null;
    }

    /** Someone is at the checkout with it: the size can't lapse under them. */
    public static function keepWhilePaying(string $slotId): void
    {
        DB::table('pack_slots')->where('id', $slotId)->where('status', 'reserved')
            ->where(fn ($q) => $q->whereNull('reserved_until')->orWhere('reserved_until', '<', now()->addHour()))
            ->update(['reserved_until' => now()->addHour()]);
    }

    /**
     * The checkout's question, for a whole bag: every series size in it must be
     * payable. Returns the first reason it isn't.
     */
    public static function bagProblem(iterable $lines): ?string
    {
        foreach ($lines as $line) {
            $slotId = ((array) ($line->metadata ?? []))['pack_slot_id'] ?? null;
            if (! $slotId) continue;
            $slot = DB::table('pack_slots')->where('id', $slotId)->whereNull('deleted_at')->first();
            $campaign = $slot ? DB::table('pack_campaigns')->where('id', $slot->pack_campaign_id)->whereNull('deleted_at')->first() : null;
            if ($why = self::whyNotPayable($campaign, $slot)) return $why;
            self::keepWhilePaying($slotId);
        }

        return null;
    }

    /**
     * The series closed before anyone paid (cancelled, or its deadline passed):
     * the people holding sizes hear it, and that nothing was taken from them.
     */
    public static function tellClosed(string $campaignId, string $why): void
    {
        $campaign = PackCampaign::with('definition')->find($campaignId);
        if (! $campaign) return;
        $title = self::title($campaign);
        $what = $why === 'cancelled' ? 'is not going ahead' : "didn't fill in time";
        $body = ($why === 'cancelled' ? 'The supplier can no longer provide this run, so we have closed it.' : 'Not every size was taken before its closing date, so it has closed.')
            . ' You had not paid anything, so there is nothing to return.';
        // WhatsApp gets the fact alone: Meta files a template that invites someone to other pieces as marketing.
        $fact = $body;
        $body .= ' Other series are open now.';

        $slots = PackSlot::where('pack_campaign_id', $campaignId)->where('status', 'reserved')->get();
        foreach ($slots->groupBy(fn ($s) => $s->customer_id ?: $s->holder_token) as $mine) {
            $first = $mine->first();
            try {
                if ($first->customer_id) Notifications::forCustomer($first->customer_id, 'series_closed', "{$title} {$what}", $body, '/shop/series');
                if ($first->holder_email) Mail::to($first->holder_email)->send(new SeriesReadyMail($title, $mine->pluck('size_label')->implode(', '), '', url('/shop/series'), WhatsApp::firstName((string) $first->holder_name), "{$title} {$what}", $body));
                $name = WhatsApp::firstName((string) $first->holder_name);
                TelegramTell::tell($first, $campaign, 'closed', "{$title} {$what}. {$body}", 'See the open series', url('/shop/series'), 'closed-' . $campaignId . '-' . $first->id);
                if ($first->holder_phone) WhatsApp::tell($first->holder_phone, 'series_closed', [$name, $title, $fact],
                    "Hi {$name}, {$title} {$what}. {$body}\n" . url('/shop/series'), 'series-closed-' . $campaignId . '-' . $first->id, self::card($campaign, [$name, $title, $fact]));
            } catch (\Throwable $e) {
                Log::warning('[series] closed, but could not tell a holder', ['campaign' => $campaignId, 'slot' => $first->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /** What staff need to ring round a series: each size, who holds it and how to reach them. Staff only. */
    public static function board(PackCampaign $campaign): array
    {
        return PackSlot::where('pack_campaign_id', $campaign->id)->with('customer:id,first_name,last_name,email,phone')->get()
            ->sortBy(fn ($s) => $s->size_label, SORT_NATURAL)->values()
            ->map(fn (PackSlot $s) => [
                'id'      => $s->id,
                'size'    => $s->size_label,
                'colour'  => $s->status !== 'available' ? (($s->variant?->metadata ?? [])['colour'] ?? null) : null,
                'status'  => $s->status,
                'name'    => $s->holder_name ?: ($s->customer ? trim($s->customer->first_name . ' ' . $s->customer->last_name) : null),
                'phone'   => $s->holder_phone ?: $s->customer?->phone,
                'email'   => $s->holder_email ?: $s->customer?->email,
                'account' => (bool) $s->customer_id,
                'held_at' => $s->held_at?->toIso8601String(),
                'pay_by'  => $s->status === 'reserved' ? $s->reserved_until?->toIso8601String() : null,
                'told'    => (bool) $s->pay_told_at,
            ])->all();
    }

    /**
     * What LUXE may say to someone about THEIR OWN sizes: the series, the size, and
     * where it stands. Keyed on the account, or on a phone number WhatsApp has proven —
     * never on a name. Open series only.
     *
     * @return list<string>
     */
    public static function describeFor(?string $customerId, ?string $phone): array
    {
        if (! $customerId && ! $phone) return [];
        $slots = PackSlot::whereIn('status', ['reserved', 'paid'])
            ->where(fn ($w) => $w->when($customerId, fn ($q) => $q->orWhere('customer_id', $customerId))->when($phone, fn ($q) => $q->orWhereNotNull('holder_phone')))
            ->whereHas('campaign', fn ($c) => $c->where('status', 'open')->whereNull('deleted_at'))
            ->with('campaign.definition')->latest('updated_at')->limit(40)->get()
            ->filter(fn ($s) => ($customerId && $s->customer_id === $customerId) || ($phone && WhatsApp::phone($s->holder_phone) === $phone))->take(6);

        return $slots->map(function (PackSlot $s) {
            $c = $s->campaign;
            $where = "size {$s->size_label} in " . self::title($c) . " (/shop/series/{$c->public_code})";
            if ($s->status === 'paid') return "{$where} — PAID; it is ordered once every size in the series is paid";

            return match (self::phase($c)) {
                'paying'   => "{$where} — HELD and the series is CONFIRMED: they can pay now from the series page" . ($s->reserved_until ? ', by ' . $s->reserved_until->copy()->timezone('Africa/Harare')->format('D j M, H:i') . ' Harare time, or the size is offered to someone else' : ''),
                'checking' => "{$where} — HELD; every size is now taken and the team is confirming the run with the supplier. Nothing to pay yet — they will be written to",
                default    => "{$where} — HELD; the series still has sizes open. Nothing to pay yet",
            };
        })->values()->all();
    }

    public static function title(PackCampaign $campaign): string
    {
        return (string) ($campaign->title ?: $campaign->definition?->title ?: 'Your series');
    }
}
