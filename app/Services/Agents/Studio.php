<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Services\AI\GeminiService;
use App\Services\Media;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Makes the picture: someone wearing the piece, in the setting the Writer
 * asked for, starting from the product's own photograph.
 *
 * THE GARMENT MUST STAY THE GARMENT. A picture that shows a dress we can't
 * deliver is a refund, so the prompt forbids redesigning it and the Guard then
 * compares the result with the product photo. Three cases get the shop's own
 * photograph instead of an AI picture: pictures switched off, a piece with no
 * photo to start from, and anything in a children's department — we don't
 * generate pictures of children.
 */
class Studio
{
    public const FOLDER = 'agents/content';

    /** 4:5 — the tallest picture Instagram's feed takes, so nothing is padded or cut when it's posted. */
    public const SHAPE = '4:5';

    /** Sets the item's picture. Returns what it cost (0 when the shop's own photo is used). */
    public static function picture(ContentItem $item): float
    {
        $photo = $item->facts['photo'] ?? null;
        $item->source_image_url = $photo;
        $item->image_url = $photo;
        $item->image_ai = false;

        $department = Str::lower((string) ($item->facts['department'] ?? ''));
        $forChildren = Str::contains($department, ['child', 'kid', 'girl', 'boy', 'baby']);
        if (! Agents::settings()['pictures'] || ! $photo || $forChildren) return 0.0;

        $ref = Media::asReference($photo);
        if (! $ref) return 0.0;
        // One of the shop's stylists, when there is one for this department: her approved
        // portrait is a second reference, which is what keeps her the same woman every time.
        $persona = Personas::of($item);
        $face = $persona ? Media::asReference($persona->portrait_url) : null;
        $man = Str::contains($department, 'men') && ! Str::contains($department, 'women');

        Agents::requireBudget(Agents::RESERVE_IMAGE);
        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        GeminiService::$lastUsage = null;
        try {
            $out = (new GeminiService())->generateImage(self::prompt($item, $man, (bool) $face), $face ? [$ref, $face] : [$ref], self::SHAPE);
        } catch (\Throwable $e) {
            // The post still has a picture — the shop's own. A failed render is not a failed post.
            Log::warning('[agents] the Studio could not render', ['item' => $item->id, 'error' => $e->getMessage()]);
            return (float) (GeminiService::$lastUsage['cost'] ?? 0);
        } finally {
            GeminiService::$usageContext = [];
        }
        $cost = (float) (GeminiService::$lastUsage['cost'] ?? 0);
        if (! $out) return $cost;

        $item->image_url = Media::putRender(self::FOLDER, $out);
        $item->image_ai = true;

        return $cost;
    }

    /** Throw away an AI picture that is being replaced or whose draft was turned down. Never the shop's own photo. */
    public static function discard(ContentItem $item): void
    {
        if ($item->image_ai && Media::isUnder($item->image_url, self::FOLDER)) Media::delete($item->image_url);
    }

    private static function prompt(ContentItem $item, bool $man, bool $withFace = false): string
    {
        $who = $withFace
            // Her reference may be one portrait or a character SHEET (several views, close-ups, labels, a
            // swatch strip) the owner uploaded: it says who she is and nothing else about the picture.
            ? 'The person shown in the SECOND reference — the same face, hair, skin tone and build, recognisably the same person. (That reference may be a single portrait or a character sheet with several views and labels of ONE person: use it ONLY to know who the person is. Do not copy its layout, panels, text, background, pose or anything they wear in it.) That person, dressed ONLY in the garment described next, with whatever plain, modest pieces are needed to complete the outfit,'
            : ($man ? 'a Zimbabwean man in his late twenties or thirties' : 'a Zimbabwean woman in her late twenties or thirties');
        $scene = $item->image_brief ?: 'A calm, elegant setting in soft natural light.';

        return <<<TXT
Create one editorial fashion photograph for a luxury boutique's social media.

{$who} is wearing the EXACT garment shown in the FIRST reference photo. This is a real product that customers will order, so it must be reproduced faithfully: the same cut and length, the same colour, the same fabric and pattern, every button, seam, pocket, collar, sleeve and trim. Do not redesign it, restyle it, recolour it, shorten it, lengthen it or add anything to it. If the reference shows a set (for example a top and trousers), show the whole set.

Setting and mood: {$scene}

Full-length or three-quarter framing so the whole garment is visible. Natural pose, natural skin, natural light. Photographic realism, as if shot on a 50mm lens.

No text, no captions, no logos, no watermarks, no price tags, no borders anywhere in the image.
TXT;
    }
}
