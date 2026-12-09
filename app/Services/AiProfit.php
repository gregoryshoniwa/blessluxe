<?php

namespace App\Services;

use App\Services\Agents\Video;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the PAID AI features made: what customers and affiliates paid (from store credit — the part
 * the free AI credit covered is not income)
 * against what the AI cost us, for a period. Read from the rows themselves — a fitting or
 * video that failed was refunded and has price 0, so it is never counted as income, while
 * anything the AI was paid for (a photo check, a render nobody kept) is always a cost.
 *
 * It is the margin on the AI alone: the payment charge on a store-credit top-up is not in it,
 * and neither is the AI the shop uses for itself (LUXE, the marketing agents, staff's quick form).
 */
class AiProfit
{
    public const PERIODS = ['month' => 'This month', 'last' => 'Last month', 'all' => 'Since the start'];
    public const AFFILIATE_SURFACE = 'affiliate_ai';

    /** @return array{0: ?Carbon, 1: ?Carbon} */
    private static function range(string $period): array
    {
        return match ($period) {
            'last' => [now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()],
            'all' => [null, null],
            default => [now()->startOfMonth(), null],
        };
    }

    public static function report(string $period = 'month'): array
    {
        if (! isset(self::PERIODS[$period])) $period = 'month';
        [$from, $to] = self::range($period);
        $in = fn ($q, string $col = 'created_at') => $q->when($from, fn ($w) => $w->where($col, '>=', $from))->when($to, fn ($w) => $w->where($col, '<', $to));
        $cost = fn (string $surface, ?array $kinds = null, ?\Closure $more = null) => (float) $in(DB::table('ai_usage_logs')->where('surface', $surface))
            ->when($kinds, fn ($q) => $q->whereIn('kind', $kinds))->when($more, $more)->sum('cost');

        $rows = [];
        // Pictures: the fittings themselves, and the photo checks we pay for and don't charge.
        $fits = $in(DB::table('fittings')->where('status', 'ready'));
        $rows[] = self::row('Fittings (pictures)', (clone $fits)->count(), (int) (clone $fits)->sum(DB::raw('price_cents - free_cents')), $cost(FittingRoom::SURFACE, ['image', 'text']), 'includes the photo checks, which customers are not charged for');

        // Videos, by the engine the customer chose.
        $falModels = array_filter(array_column(Video::ENGINES, 'endpoint'));
        foreach (Video::ENGINES as $id => $e) {
            $clips = $in(DB::table('fitting_videos')->where('status', 'ready')->where('engine', $id));
            $n = (clone $clips)->count();
            $spent = isset($e['endpoint'])
                ? $cost(FittingRoom::SURFACE, ['video'], fn ($q) => $q->where('model', $e['endpoint']))
                : $cost(FittingRoom::SURFACE, ['video'], fn ($q) => $q->where(fn ($w) => $w->whereNull('model')->orWhereNotIn('model', $falModels)));
            if ($n || $spent > 0) $rows[] = self::row('Videos · ' . $e['name'], $n, (int) (clone $clips)->sum(DB::raw('price_cents - free_cents')), $spent);
        }

        // Affiliates' AI helpers: what they paid less what was given back.
        $led = $in(DB::table('store_credit_ledger')->whereIn('reason', ['affiliate_ai', 'affiliate_ai_refund']));
        // A use paid wholly from the free allowance has no store-credit row: count those from its own ledger.
        $freeLed = $in(DB::table('ai_credit_ledger')->whereIn('reason', ['affiliate_ai', 'affiliate_ai_refund']));
        $uses = (clone $led)->where('reason', 'affiliate_ai')->count() - (clone $led)->where('reason', 'affiliate_ai_refund')->count()
            + (clone $freeLed)->where('reason', 'affiliate_ai')->count() - (clone $freeLed)->where('reason', 'affiliate_ai_refund')->count();
        $paid = -1 * (int) (clone $led)->sum('delta');
        $aiCost = $cost(self::AFFILIATE_SURFACE);
        if ($uses || $paid || $aiCost > 0) $rows[] = self::row('Affiliates\' AI helpers', max(0, $uses), max(0, $paid), $aiCost);

        $income = array_sum(array_column($rows, 'income_cents'));
        $spent = array_sum(array_column($rows, 'cost_raw'));

        return [
            'period' => $period, 'periods' => self::PERIODS,
            'rows' => array_map(fn ($r) => array_diff_key($r, ['cost_raw' => 1]), $rows),
            'total' => array_diff_key(self::row('Total', array_sum(array_column($rows, 'count')), $income, $spent), ['cost_raw' => 1]),
            'by_month' => self::months(),
            // The free allowance: what it paid for is NOT in "paid" above, while the AI it bought is in the cost.
            'free' => AiCredit::totals() + ['used' => self::usd(-1 * (int) $in(DB::table('ai_credit_ledger')->where('reason', '!=', 'welcome'))->sum('delta') / 100)],
        ];
    }

    private static function row(string $name, int $count, int $incomeCents, float $cost, ?string $note = null): array
    {
        $profit = $incomeCents / 100 - $cost;

        return ['name' => $name, 'count' => $count, 'income_cents' => $incomeCents, 'income' => self::usd($incomeCents / 100), 'cost' => self::usd($cost), 'cost_raw' => $cost,
            'profit' => self::usd($profit), 'profit_value' => round($profit, 2), 'margin' => $incomeCents > 0 ? (int) round($profit / ($incomeCents / 100) * 100) : null, 'note' => $note];
    }

    /** The last six months, total only — to see whether it is growing. */
    private static function months(): array
    {
        $out = [];
        for ($i = 5; $i >= 0; $i--) {
            $from = now()->startOfMonth()->subMonthsNoOverflow($i);
            $to = $from->copy()->addMonthNoOverflow();
            $between = fn ($q) => $q->where('created_at', '>=', $from)->where('created_at', '<', $to);
            $income = (int) $between(DB::table('fittings')->where('status', 'ready'))->sum(DB::raw('price_cents - free_cents'))
                + (int) $between(DB::table('fitting_videos')->where('status', 'ready'))->sum(DB::raw('price_cents - free_cents'))
                + max(0, -1 * (int) $between(DB::table('store_credit_ledger')->whereIn('reason', ['affiliate_ai', 'affiliate_ai_refund']))->sum('delta'));
            $cost = (float) $between(DB::table('ai_usage_logs')->whereIn('surface', [FittingRoom::SURFACE, self::AFFILIATE_SURFACE]))->sum('cost');
            $out[] = ['month' => $from->format('M Y'), 'income' => round($income / 100, 2), 'cost' => round($cost, 2), 'profit' => round($income / 100 - $cost, 2)];
        }

        return $out;
    }

    private static function usd(float $v): string
    {
        return ($v < 0 ? '-' : '') . '$' . number_format(abs($v), 2);
    }
}
