<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Decides what is worth posting about today. It is shown the candidates
 * (Brief::candidates) with the reason each might matter, and the reasons staff
 * gave when they turned drafts down — and may only pick from that list. It
 * answers with our short references (p1, s2), never with ids or prices, so
 * there is nothing for it to get wrong that we then repeat in public.
 */
class Director
{
    /**
     * @return array{0: list<array{type: string, id: string, product_id: ?string, title: string, angle: string, why: string}>, 1: float, 2: ?string}
     *         the picks, what the sitting cost, and a note for staff when something is worth saying
     */
    public static function choose(int $count): array
    {
        $candidates = Brief::candidates();
        if (! $candidates) {
            return [[], 0.0, 'Nothing to post about today: every piece in stock with a photo, and every open series, was already posted about this week.'];
        }

        $refs = [];
        $p = $s = 0;
        foreach ($candidates as $c) $refs[$c['type'] === 'series' ? 's' . ++$s : 'p' . ++$p] = $c;
        $count = min($count, count($refs));

        $picks = [];
        $cost = 0.0;
        $note = null;
        try {
            [$answer, $cost] = Agents::ask(self::system(), self::brief($refs, $count), ['temperature' => 0.8]);
            foreach ((array) ($answer['posts'] ?? []) as $post) {
                $ref = Str::lower(trim((string) ($post['ref'] ?? '')));
                if (! isset($refs[$ref]) || isset($picks[$ref])) continue;      // invented or repeated: dropped
                $picks[$ref] = $refs[$ref] + [
                    'angle' => Str::limit(trim((string) ($post['angle'] ?? '')), 400, '…') ?: self::plainAngle($refs[$ref]),
                    'why'   => Str::limit(trim((string) ($post['why'] ?? '')), 300, '…') ?: implode(', ', $refs[$ref]['signals']),
                ];
                if (count($picks) >= $count) break;
            }
        } catch (OutOfBudget $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('[agents] the Director could not be reached', ['error' => $e->getMessage()]);
            $note = 'The Director could not be reached, so today\'s subjects were chosen by the numbers alone.';
        }

        // Short of what was asked for (or no answer at all): fill by the numbers.
        foreach (self::byTheNumbers($refs) as $ref => $c) {
            if (count($picks) >= $count) break;
            if (! isset($picks[$ref])) $picks[$ref] = $c + ['angle' => self::plainAngle($c), 'why' => implode(', ', $c['signals'])];
        }

        return [array_map(fn ($x) => ['type' => $x['type'], 'id' => $x['id'], 'product_id' => $x['product_id'], 'title' => $x['title'], 'angle' => $x['angle'], 'why' => $x['why']], array_values($picks)), $cost, $note];
    }

    private static function system(): string
    {
        return <<<TXT
You are the marketing director of BLESSLUXE, a luxury fashion shop in Zimbabwe that sells online. Each morning you choose what the shop posts about on social media today.

You are given a list of things that can be posted about, each with a short reference (p1, s2…) and the reasons it might be worth it. A "series" is a group buy: each buyer holds one size for free, pays only once every size is taken and the supplier has confirmed the run, and it is then ordered together — a series with one size left, or closing soon, is urgent and real.

Choose well: prefer real urgency (a series about to fill or close), then what shoppers are already reacting to, then what is new. Do not choose two things that are nearly the same. Give each post a different angle — what the post is ABOUT (an occasion, a feeling, a styling idea, a reason to act now), in one or two sentences a copywriter could work from. Never mention a price, a size or a delivery time in the angle; the copywriter is given those separately.

Take the team's past feedback seriously: it is what the owner did not want.

Answer with JSON only: {"posts":[{"ref":"p1","angle":"…","why":"one short sentence for the owner on why this, today"}]}
TXT;
    }

    private static function brief(array $refs, int $count): string
    {
        $lines = [];
        foreach ($refs as $ref => $c) $lines[] = "{$ref} · " . ($c['type'] === 'series' ? 'SERIES' : 'piece') . " · {$c['title']} · " . implode('; ', $c['signals']);

        $feedback = ContentItem::where('status', 'rejected')->whereNotNull('reject_reason')->orderByDesc('reviewed_at')->limit(6)->get(['title', 'reject_reason'])
            ->map(fn ($i) => "- \"{$i->title}\": {$i->reject_reason}")->all();
        $voice = Agents::settings()['voice'];

        return 'Today is ' . now()->format('l j F Y') . ".\n\nChoose {$count} post" . ($count === 1 ? '' : 's') . " from:\n" . implode("\n", $lines)
            . ($feedback ? "\n\nDrafts the owner turned down recently, and why:\n" . implode("\n", $feedback) : '')
            . ($voice !== '' ? "\n\nThe owner's notes on the brand: {$voice}" : '');
    }

    /** Most reasons first; a series one size from shipping before anything. */
    private static function byTheNumbers(array $refs): array
    {
        uasort($refs, fn ($a, $b) => [in_array('ONE size left', $b['signals'], true), count($b['signals'])] <=> [in_array('ONE size left', $a['signals'], true), count($a['signals'])]);

        return $refs;
    }

    private static function plainAngle(array $c): string
    {
        return $c['type'] === 'series'
            ? 'This series is filling — say where it stands and what joining it means.'
            : 'Introduce the piece: who it is for and when she would wear it.';
    }
}
