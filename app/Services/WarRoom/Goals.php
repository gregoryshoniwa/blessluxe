<?php

namespace App\Services\WarRoom;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The owner's strategic goals (the owner asked, 13 Dec 2026: "give the Chief of Staff goals and everyone
 * aligns to them, like a real company").
 *
 * The OWNER sets them — no member writes one. Where a goal has a metric, its progress is COUNTED here
 * from the shop's own tables since the goal's start, never estimated by a model; a goal without one is
 * judged by the owner. Every member is told the goals and where each stands (`forPrompt`), every
 * proposal names the goal it serves, and the Chief of Staff's briefing reports on them.
 */
class Goals
{
    public const MAX_ACTIVE = 8;

    /** key => [what it counts, its unit] — each counted from the goal's start date to now. */
    public const METRICS = [
        'paid_orders'     => ['Paid orders', 'orders'],
        'revenue'         => ['Sales (what customers paid)', 'dollars'],
        'new_accounts'    => ['New customer accounts', 'accounts'],
        'sizes_held'      => ['Series sizes taken', 'sizes'],
        'series_filled'   => ['Series that filled', 'series'],
        'whatsapp_optins' => ['People who said yes to WhatsApp messages', 'people'],
    ];

    public static function value(string $metric, Carbon $since): ?int
    {
        $paid = fn () => DB::table('orders')->where('payment_status', 'paid')->whereNotIn('status', ['refunded', 'cancelled'])->where('created_at', '>=', $since);

        return match ($metric) {
            'paid_orders'     => $paid()->count(),
            'revenue'         => (int) floor(((int) $paid()->sum('total')) / 100),
            'new_accounts'    => DB::table('customers')->where('created_at', '>=', $since)->count(),
            'sizes_held'      => DB::table('pack_slots')->whereIn('status', ['reserved', 'paid'])->where(fn ($q) => $q->where('held_at', '>=', $since)->orWhere(fn ($q) => $q->whereNull('held_at')->where('updated_at', '>=', $since)))->count(),
            'series_filled'   => DB::table('pack_campaigns')->where('status', 'filled')->where('updated_at', '>=', $since)->count(),
            'whatsapp_optins' => DB::table('whatsapp_contacts')->where('opted_in_at', '>=', $since)->count(),
            default           => null,
        };
    }

    /** Every goal, active first, with its progress worked out. */
    public static function all(): array
    {
        $names = DB::table('war_room_staff')->pluck('name', 'id');

        return DB::table('war_room_goals')->orderByRaw("status = 'active' desc")->orderBy('sort')->orderBy('created_at')->get()
            ->values()->map(fn ($g, $i) => self::shape($g, $i, $names))->all();
    }

    private static function shape(object $g, int $i, $names): array
    {
        $start = Carbon::parse($g->starts_on)->startOfDay();
        $due = $g->due_on ? Carbon::parse($g->due_on)->endOfDay() : null;
        $value = $g->metric && isset(self::METRICS[$g->metric]) ? self::value($g->metric, $start) : null;
        $target = $g->target !== null ? (int) $g->target : null;
        $pct = $value !== null && $target ? min(100, (int) round($value * 100 / $target)) : null;
        // On pace = as far along as the share of the time that has gone. Only said when there is a number and a date.
        $pace = null;
        if ($pct !== null && $due && $g->status === 'active') {
            $span = max(1, $start->diffInSeconds($due));
            $gone = min(1, max(0, $start->diffInSeconds(now(), false) / $span));
            $pace = $pct >= 100 ? 'reached' : ($pct >= round($gone * 100) - 5 ? 'on track' : 'behind');
        }

        return [
            'id' => $g->id, 'ref' => 'G' . ($i + 1),
            'title' => $g->title, 'why' => $g->why,
            'metric' => $g->metric, 'metric_name' => $g->metric ? (self::METRICS[$g->metric][0] ?? null) : null, 'unit' => $g->metric ? (self::METRICS[$g->metric][1] ?? null) : null,
            'target' => $target, 'value' => $value, 'pct' => $pct, 'pace' => $pace,
            'starts_on' => $start->toDateString(), 'due_on' => $due?->toDateString(),
            'days_left' => $due && $g->status === 'active' ? max(0, (int) ceil(now()->diffInDays($due, false))) : null,
            'lead_staff_id' => $g->lead_staff_id, 'lead' => $g->lead_staff_id ? ($names[$g->lead_staff_id] ?? null) : null,
            'status' => $g->status,
        ];
    }

    /** One line a member can read, with the figures from the records. */
    public static function line(array $g): string
    {
        $n = fn ($v) => $g['unit'] === 'dollars' ? '$' . number_format($v) : number_format($v) . ' ' . $g['unit'];

        return $g['ref'] . ' — ' . $g['title']
            . ($g['value'] !== null ? '. ' . $g['metric_name'] . ' since ' . Carbon::parse($g['starts_on'])->format('j M') . ': ' . $n($g['value']) . ($g['target'] ? ' of ' . $n($g['target']) . ' (' . $g['pct'] . '%)' : '') : ($g['target'] ? '. Target: ' . number_format($g['target']) : '. Judged by the owner — no number on record'))
            . ($g['due_on'] ? '. Due ' . Carbon::parse($g['due_on'])->format('j M Y') . ($g['days_left'] !== null ? " ({$g['days_left']} days left)" : '') : '')
            . ($g['pace'] ? '. ' . ucfirst($g['pace']) : '')
            . ($g['lead'] ? '. Led by ' . $g['lead'] : '')
            . ($g['why'] ? '. Why: ' . Str::limit($g['why'], 240) : '');
    }

    /** The block every member's instructions carry: the goals, and what they mean for how they work. */
    public static function forPrompt(?string $staffId = null): string
    {
        $active = array_values(array_filter(self::all(), fn ($g) => $g['status'] === 'active'));
        if (! $active) return '';
        $mine = array_values(array_filter($active, fn ($g) => $staffId && $g['lead_staff_id'] === $staffId));

        return "\nTHE COMPANY'S GOALS (set by the owner; progress counted from the shop's records just now)\n"
            . implode("\n", array_map(fn ($g) => '- ' . self::line($g), $active)) . "\n"
            . ($mine ? 'You LEAD ' . implode(', ', array_column($mine, 'ref')) . ": you own getting it there — say what you are doing about it, and what you need from colleagues.\n" : '')
            . "Everything you propose or advise must move one of these goals; name the one (G1, G2…) and how. Work on the goals that are behind first. If something is worth doing but serves none, say so plainly and let the owner decide.\n";
    }

    /** A goal's ref (G2) back to its id, as the members name them. */
    public static function idOf(?string $ref): ?string
    {
        if (! $ref || ! preg_match('/G(\d+)/i', $ref, $mm)) return null;
        $g = self::all()[(int) $mm[1] - 1] ?? null;

        return $g && $g['status'] === 'active' ? $g['id'] : null;
    }

    /** The owner adds or changes a goal. Members never do. */
    public static function save(array $d, ?string $id = null): array
    {
        if (! $id && DB::table('war_room_goals')->where('status', 'active')->count() >= self::MAX_ACTIVE) {
            throw new \InvalidArgumentException('Eight goals at once is the most — finish or drop one first. Fewer goals get more done.');
        }
        $metric = isset(self::METRICS[$d['metric'] ?? '']) ? $d['metric'] : null;
        $row = [
            'title' => Str::limit(trim(strip_tags((string) $d['title'])), 160, ''),
            'why' => ($w = Str::limit(trim(strip_tags((string) ($d['why'] ?? ''))), 1000, '')) !== '' ? $w : null,
            'metric' => $metric,
            'target' => isset($d['target']) && $d['target'] !== '' && $d['target'] !== null ? max(1, (int) $d['target']) : null,
            'starts_on' => Carbon::parse($d['starts_on'] ?? now())->toDateString(),
            'due_on' => ! empty($d['due_on']) ? Carbon::parse($d['due_on'])->toDateString() : null,
            'lead_staff_id' => ! empty($d['lead_staff_id']) && DB::table('war_room_staff')->where('id', $d['lead_staff_id'])->exists() ? $d['lead_staff_id'] : null,
            'updated_at' => now(),
        ];
        if ($row['title'] === '') throw new \InvalidArgumentException('A goal needs a title.');
        if ($row['due_on'] && $row['due_on'] < $row['starts_on']) throw new \InvalidArgumentException('The due date is before the start.');
        if ($metric && ! $row['target']) throw new \InvalidArgumentException('A goal with a number needs a target.');
        if (isset($d['status']) && in_array($d['status'], ['active', 'done', 'dropped'], true)) $row['status'] = $d['status'];

        if ($id) {
            if (! DB::table('war_room_goals')->where('id', $id)->update($row)) throw new \InvalidArgumentException('That goal is no longer there.');
        } else {
            DB::table('war_room_goals')->insert($row + ['id' => $id = (string) Str::ulid(), 'status' => 'active', 'sort' => (int) DB::table('war_room_goals')->max('sort') + 1, 'created_at' => now()]);
        }

        return self::all();
    }

    public static function remove(string $id): array
    {
        DB::table('war_room_goals')->where('id', $id)->delete();

        return self::all();
    }
}
