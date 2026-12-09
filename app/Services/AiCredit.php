<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Free AI credit — a small allowance the shop gives each account to try the paid AI with.
 *
 * WHAT IT IS, AND MUST STAY:
 *   · GIVEN, never bought — there is no way to pay money into it;
 *   · spendable ONLY on the paid AI: a fitting, a fitting video, an affiliate's AI helpers.
 *     It can not pay for an order, a voucher or anything at checkout;
 *   · it can not be sent to anyone, withdrawn, or turned into store credit or Bees.
 * That is what keeps it a promotion and not stored value. Its balance and ledger are its own
 * (`customers.ai_credit`, `ai_credit_ledger`) — never mixed into store credit, which is money
 * a customer paid in.
 *
 * The welcome amount is given ONCE per account (ledger key `welcome:{id}`), the first time the
 * account opens something it can be spent on, and only to an account whose email is verified —
 * otherwise a script making accounts could spend our AI budget a dollar at a time.
 *
 * `pay()` is the one way the paid AI is paid for: the free credit first, store credit for the
 * rest. `giveBack()` returns each part the way it came.
 */
class AiCredit
{
    public const KEY = 'ai_credit';
    public const DEFAULTS = ['enabled' => true, 'welcome_cents' => 100];
    /** What staff may type: a typo can't give every account $100. */
    public const LIMITS = ['welcome_cents' => [10, 500]];

    public static function settings(): array
    {
        $saved = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($saved)) {
            $saved = self::DEFAULTS;
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($saved), 'updated_at' => now()]);
        }
        [$lo, $hi] = self::LIMITS['welcome_cents'];

        return ['enabled' => (bool) ($saved['enabled'] ?? true), 'welcome_cents' => max($lo, min($hi, (int) ($saved['welcome_cents'] ?? self::DEFAULTS['welcome_cents'])))];
    }

    public static function setConfig(array $patch): array
    {
        $next = array_merge(self::settings(), array_intersect_key($patch, self::DEFAULTS));
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($next), 'updated_at' => now()]);

        return self::settings();
    }

    public static function money(int $cents): string
    {
        return '$' . number_format($cents / 100, 2);
    }

    /** What a visitor may be told is waiting for a new account: null when nothing is given. */
    public static function welcomeLabel(): ?string
    {
        $s = self::settings();

        return $s['enabled'] ? self::money($s['welcome_cents']) : null;
    }

    /** Give the welcome amount if this account is due it. Once, ever. */
    public static function welcome(string $customerId): void
    {
        $s = self::settings();
        if (! $s['enabled']) return;
        $key = 'welcome:' . $customerId;
        if (DB::table('ai_credit_ledger')->where('idem_key', $key)->exists()) return;
        if (! DB::table('customers')->where('id', $customerId)->whereNotNull('email_verified_at')->exists()) return;
        self::move($customerId, $s['welcome_cents'], 'welcome', $key, null);
    }

    /** The free balance (the welcome amount is given here, the first time). */
    public static function balance(string $customerId): int
    {
        self::welcome($customerId);

        return (int) DB::table('customers')->where('id', $customerId)->value('ai_credit');
    }

    /** Everything a page shows about what this account can pay for AI with. */
    public static function wallet(Customer $c): array
    {
        $free = self::balance($c->id);
        $store = StoreCredit::settings()['enabled'];
        $paid = $store ? StoreCredit::balance($c->id) : 0;
        $s = self::settings();

        return [
            'free' => $free, 'free_label' => self::money($free),
            'store_on' => $store, 'paid' => $paid, 'paid_label' => self::money($paid),
            'total' => $free + $paid, 'total_label' => self::money($free + $paid),
            // The welcome amount is waiting for the email to be confirmed.
            'verify_for' => $s['enabled'] && ! $c->email_verified_at && ! DB::table('ai_credit_ledger')->where('idem_key', 'welcome:' . $c->id)->exists() ? self::money($s['welcome_cents']) : null,
        ];
    }

    /** What this account could pay for AI right now: free credit, plus store credit while that is on. */
    public static function available(string $customerId): int
    {
        return self::balance($customerId) + (StoreCredit::settings()['enabled'] ? StoreCredit::balance($customerId) : 0);
    }

    /** Why a price can't be met, in words for the person. */
    public static function shortWords(string $customerId, int $cents, string $what): string
    {
        $have = self::available($customerId);
        $head = ucfirst($what) . ' costs ' . self::money($cents) . ' and you have ' . self::money($have) . '.';

        return StoreCredit::settings()['enabled'] ? $head . ' Top up your store credit to carry on.' : $head . ' Your free AI credit is used up, and topping up is not open yet.';
    }

    /**
     * Pay for one AI use: free credit first, store credit for the rest. All or nothing, and once
     * per `$key` (a repeat answers with what was taken the first time).
     *
     * @return array{free: int, paid: int}
     */
    public static function pay(string $customerId, int $cents, string $reason, string $key, ?string $reference = null): array
    {
        if ($cents <= 0) return ['free' => 0, 'paid' => 0];
        self::welcome($customerId);

        return DB::transaction(function () use ($customerId, $cents, $reason, $key, $reference) {
            $c = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first(['id', 'ai_credit', 'store_credit']);
            if (! $c) throw new NotEnoughCredit('Account not found.');
            $took = self::taken($key);
            if ($took['free'] || $took['paid']) return $took;

            $free = min((int) $c->ai_credit, $cents);
            $rest = $cents - $free;
            if ($rest > 0 && (! StoreCredit::settings()['enabled'] || (int) $c->store_credit < $rest)) throw new NotEnoughCredit('Not enough credit.');
            if ($free > 0) self::move($customerId, -$free, $reason, $key, $reference);
            if ($rest > 0) StoreCredit::debit($customerId, $rest, $reason, $key, $reference);

            return ['free' => $free, 'paid' => $rest];
        });
    }

    /** What a payment took, by its key. */
    public static function taken(string $key): array
    {
        return [
            'free' => abs((int) DB::table('ai_credit_ledger')->where('idem_key', $key)->value('delta')),
            'paid' => abs((int) DB::table('store_credit_ledger')->where('idem_key', $key)->value('delta')),
        ];
    }

    /** The AI didn't deliver: each part goes back where it came from, once per `$refundKey`. */
    public static function giveBack(string $customerId, string $key, string $refundKey, string $reason): void
    {
        $took = self::taken($key);
        if ($took['free'] > 0) self::move($customerId, $took['free'], $reason, $refundKey, $key);
        if ($took['paid'] > 0) StoreCredit::credit($customerId, $took['paid'], $reason, $refundKey, $key);
    }

    private static function move(string $customerId, int $delta, string $reason, string $idemKey, ?string $reference): void
    {
        if ($delta === 0) return;
        DB::transaction(function () use ($customerId, $delta, $reason, $idemKey, $reference) {
            $c = DB::table('customers')->where('id', $customerId)->lockForUpdate()->first(['id', 'ai_credit']);
            if (! $c || DB::table('ai_credit_ledger')->where('idem_key', $idemKey)->exists()) return;
            $next = (int) $c->ai_credit + $delta;
            if ($next < 0) throw new NotEnoughCredit('Not enough free AI credit.');
            DB::table('customers')->where('id', $customerId)->update(['ai_credit' => $next]);
            DB::table('ai_credit_ledger')->insert(['id' => (string) Str::ulid(), 'customer_id' => $customerId, 'delta' => $delta, 'balance_after' => $next,
                'reason' => $reason, 'reference' => $reference, 'idem_key' => $idemKey, 'created_at' => now()]);
        });
    }

    /** For the admin: what has been given, what was spent, what is still out there. */
    public static function totals(): array
    {
        $given = (int) DB::table('ai_credit_ledger')->where('reason', 'welcome')->sum('delta');

        return ['accounts' => (int) DB::table('ai_credit_ledger')->where('reason', 'welcome')->count(), 'given' => self::money($given),
            'unspent' => self::money($left = (int) DB::table('customers')->sum('ai_credit')), 'spent' => self::money(max(0, $given - $left))];
    }
}
