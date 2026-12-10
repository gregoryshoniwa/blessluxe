<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Checks a draft before a person sees it, and says what it found in plain
 * words. Two kinds of check:
 *
 *  - `rules()` — arithmetic and word lists, free, run again after every edit:
 *    any price in the text is the live price, nothing is promised that the shop
 *    doesn't offer, the subject can still be bought.
 *  - `check()` — the rules plus one model call: is anything claimed that the
 *    facts don't support, and (for an AI picture) is the garment in it still
 *    the garment in the product photo.
 *
 * A finding never deletes a draft. It flags it; the person decides.
 */
class Guard
{
    /** Things a caption must not promise. The shop offers none of them as a standing rule. */
    private const PROMISES = [
        'free delivery' => 'free delivery', 'free shipping' => 'free shipping', 'cash on delivery' => 'cash on delivery',
        '% off' => 'a discount', 'percent off' => 'a discount', 'discount' => 'a discount', 'on sale' => 'a sale', 'half price' => 'a discount',
        'guarantee' => 'a guarantee', 'money back' => 'a money-back promise', 'last chance' => 'a last chance', 'selling fast' => 'that it is selling fast',
        'limited stock' => 'limited stock', 'only a few left' => 'how many are left',
    ];

    /** The full check. Writes `issues` onto the item and returns what the model call cost. */
    public static function check(ContentItem $item): float
    {
        Writer::assemble($item);
        $issues = self::rules($item);
        $cost = 0.0;

        try {
            $images = [];
            if ($item->image_ai) {
                $ref = Media::asReference($item->source_image_url);
                $made = Media::asReference($item->image_url);
                if ($ref && $made) $images = [$ref, $made];
                else $issues[] = 'The AI picture could not be compared with the product photo — look at the two side by side before approving.';
            }
            [$a, $cost] = Agents::ask(self::system((bool) $images),
                "THE FACTS:\n" . json_encode(collect($item->facts)->except(['photo', 'price_cents', 'shipping_cents', 'link'])->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                . "\n\nTHE POST:\n" . $item->caption . "\n\n" . implode("\n\n", array_values((array) $item->variants)),
                ['temperature' => 0.1, 'images' => $images]);

            foreach (array_slice((array) ($a['unsupported'] ?? []), 0, 4) as $claim) {
                if (is_string($claim) && trim($claim) !== '') $issues[] = 'Says something the shop\'s records don\'t: ' . Str::limit(trim($claim), 200, '…');
            }
            if ($images && ($a['same_garment'] ?? null) === false) {
                $issues[] = 'The AI picture changed the piece: ' . (Str::limit(trim((string) ($a['differences'] ?? '')), 240, '…') ?: 'it does not match the product photo.');
            }
        } catch (OutOfBudget $e) {
            $issues[] = 'This month\'s spending cap was reached before the draft could be fully checked — read it carefully.';
        } catch (\Throwable $e) {
            Log::warning('[agents] the Guard\'s review failed', ['item' => $item->id, 'error' => $e->getMessage()]);
            $issues[] = 'The automatic review could not be completed — read it carefully' . ($item->image_ai ? ' and compare the picture with the product photo.' : '.');
        }

        $item->issues = array_values(array_unique($issues));

        return $cost;
    }

    /** The free checks. Safe to run on every save. */
    /**
     * Words that have an AI person vouch from experience — buying, owning, wearing, recommending.
     * Anything an AI face SAYS on camera goes through this (influencer reels, talking tutorials).
     */
    public static function testimonial(string $said): bool
    {
        return (bool) preg_match('/\b(i|we)\s+(just\s+)?(bought|ordered|purchased|got mine|received mine|have been wearing|wore|tested|tried it last|love mine)\b|\bmy (order|purchase|delivery)\b|\bthe (whole )?process was\b|\b(i|i\'d|i would) (highly )?recommend\b/i', $said);
    }

    public static function rules(ContentItem $item): array
    {
        $issues = [];
        // The reel's spoken line too: a wrong price said out loud is as wrong as one written down.
        $text = $item->caption . "\n" . implode("\n", array_map('strval', array_values((array) $item->variants))) . "\n" . (string) $item->reel_script . "\n" . (string) $item->reel_talk;
        $lower = Str::lower($text);

        // The live record, not the snapshot the Writer saw: prices and stock move.
        $live = Brief::facts($item->subject_type, $item->subject_id);
        if (! $live) {
            $issues[] = $item->subject_type === 'series' ? 'This series is no longer open.' : 'This piece is no longer on sale or is out of stock.';
        } else {
            $price = (int) $live['price_cents'];
            // Besides the price, a post may rightly name the piece's own shipping (added at checkout),
            // the price with that shipping, and the Harare delivery fee — all read live, none typed by the model.
            $shipping = (int) ($live['shipping_cents'] ?? 0);
            $allowed = array_filter([$price, $shipping ?: null, $shipping ? $price + $shipping : null, \App\Services\Delivery::harareFee() ?: null]);
            preg_match_all('/\$\s?(\d[\d,]*(?:\.\d{1,2})?)/', $text, $m);
            foreach (array_unique($m[1]) as $shown) {
                $cents = (int) round(((float) str_replace(',', '', $shown)) * 100);
                if (! in_array($cents, $allowed, true)) $issues[] = "Says \${$shown}, but the price is \$" . number_format($price / 100, 2) . '.';
            }
        }

        // Said WHERE: the page shows one version at a time, and a flag about words that aren't on screen reads as a mistake.
        $promised = [];
        foreach (self::parts($item) as $where => $part) {
            $part = Str::lower($part);
            foreach (self::PROMISES as $phrase => $what) {
                if (! str_contains($part, $phrase)) continue;
                // A series that doesn't fill DOES give the money back — as credit or a voucher. Saying so is the rule, not a promise.
                if ($phrase === 'money back' && $item->subject_type === 'series' && self::moneyBackAsCredit($part)) continue;
                $promised[$what][$where] = true;
            }
        }
        foreach ($promised as $what => $places) {
            $in = implode(', ', array_keys($places));
            $issues[] = $what === 'a money-back promise' && $item->subject_type === 'series'
                ? "Says \"money back\" ({$in}). A series that doesn't fill comes back as BLESSLUXE credit or a voucher — say that, in the same sentence."
                : "Promises {$what}, which the shop doesn't offer as a rule. Remove it unless it is true for this post. (Found in: {$in}.)";
        }

        if (preg_match('/\bbli[tz]{1,2}s?\b/i', $text)) $issues[] = 'Uses the old name for the loyalty points. They are called Bees.';
        if (count((array) $item->hashtags) > 30) $issues[] = 'More than 30 hashtags — Instagram refuses that.';
        foreach (['facebook', 'whatsapp'] as $where) {
            if (isset($item->variants[$where]) && $item->link && ! str_contains((string) $item->variants[$where], (string) $item->link)) $issues[] = "The {$where} version has lost its link.";
        }
        if (! $item->image_url) $issues[] = 'There is no picture for this post.';
        // An AI person never gives a testimonial: no claim of buying, owning, wearing or reviewing it.
        if (self::testimonial((string) $item->reel_talk)) {
            $issues[] = 'The influencer line sounds like a personal testimonial (buying, owning, wearing or recommending it). The stylist is AI — she can present the piece, not vouch for it from experience.';
        }

        return $issues;
    }

    /** Every text a draft carries, by the name the page gives it. */
    private static function parts(ContentItem $item): array
    {
        $parts = ['the main caption' => (string) $item->caption];
        foreach ((array) $item->variants as $platform => $text) if (is_string($text)) $parts['the ' . Str::headline((string) $platform) . ' text'] = (string) $text;
        $parts["the reel's voice-over"] = (string) $item->reel_script;
        $parts['the influencer line'] = (string) $item->reel_talk;

        return array_filter($parts, fn ($t) => trim($t) !== '');
    }

    /** Is every "money back" in a sentence that also says credit or a voucher? */
    private static function moneyBackAsCredit(string $lower): bool
    {
        foreach (preg_split('/(?<=[.!?\n])\s*/', $lower) ?: [] as $sentence) {
            if (str_contains($sentence, 'money back') && ! preg_match('/\b(credit|voucher)\b/', $sentence)) return false;
        }

        return true;
    }

    private static function system(bool $withPictures): string
    {
        $picture = $withPictures ? <<<TXT

You are also given two pictures. The FIRST is the shop's real product photo. The SECOND is an AI-made picture of someone wearing it. Customers will order from the second picture, so decide whether the garment in it is the SAME garment: same type of garment, same colour, same pattern, same length, same sleeves, neckline and visible details. Ignore the person, the pose, the background and the lighting. Small differences from pose or light are fine; a different colour, pattern, length, neckline, sleeve or added/missing detail is not.
TXT : '';
        $shape = $withPictures ? '{"unsupported":["…"],"same_garment":true,"differences":"what differs, in one sentence, or empty"}' : '{"unsupported":["…"]}';

        return <<<TXT
You check a shop's social media post before it is published. You are strict and literal.

List every statement in THE POST about the product, its price, its sizes, its delivery or its availability that THE FACTS do not support — for example a fabric that is not mentioned, a delivery time more precise than the one given, a discount, or a claim about how many are left. Quote the statement briefly. Mood, styling ideas and occasions are opinions, not statements — do not list those. If everything is supported, return an empty list.{$picture}

Answer with JSON only: {$shape}
TXT;
    }
}
