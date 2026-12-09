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
            // A sheet of several views shows a small face: a close-up cut from it goes last, and is the authority on the face.
            $closeUp = $face ? Personas::faceRef($persona) : null;
            $out = (new GeminiService())->generateImage(self::prompt($item, $man, (bool) $face) . ($closeUp ? Personas::faceNote('The last reference image') : ''), array_values(array_filter([$ref, $face, $closeUp])), self::SHAPE);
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

    /**
     * The shot list a picture is chosen from, so the feed doesn't look like one photograph
     * posted ten times. Each is a real editorial set-up: framing, camera, lens and light.
     */
    private const SHOTS = [
        'Full-length editorial portrait, the person standing in a relaxed contrapposto, the whole garment visible from neckline to hem. Shot on a Phase One IQ4 150MP medium-format camera with an 80mm f/2.8 lens at f/4, ISO 100, 1/250s. Soft directional window light from camera left at about 5200K, a large white bounce card filling the shadows on the right, a gentle rim light separating the figure from the background.',
        'Three-quarter-length fashion portrait from slightly below eye level, the person mid-step so the fabric moves naturally. Shot on a Hasselblad X2D 100C with an XCD 90mm f/2.5 lens at f/3.2, ISO 64. Golden-hour sunlight from behind at about 3800K as a warm rim, a silver reflector lifting the face and the front of the garment.',
        'Full-length campaign photograph, the person turned three-quarters to camera with one hand relaxed at the side, so the cut and the side seam read clearly. Shot on a Canon EOS R5 with an RF 85mm f/1.2L at f/2.8, ISO 100. Overcast open shade — soft, even, flattering light with no harsh shadows, true-to-life colour.',
        'Editorial full-length photograph with the person seated on the edge of a simple chair, then the garment draping naturally over the knees, front fully visible. Shot on a Sony A1 with an FE 50mm f/1.2 GM at f/2.8, ISO 100. Studio key light through a large octabox high and to the left, a soft fill, a subtle hair light, a plain seamless background in warm stone.',
    ];

    private static function prompt(ContentItem $item, bool $man, bool $withFace = false): string
    {
        $who = $withFace
            // Her reference may be one portrait or a character SHEET (several views, close-ups, labels, a
            // swatch strip) the owner uploaded: it says who she is and nothing else about the picture.
            ? 'The person shown in the SECOND reference — the same face, hair, skin tone and build, recognisably the same person. (That reference may be a single portrait or a character sheet with several views and labels of ONE person: use it ONLY to know who the person is. Do not copy its layout, panels, text, background, pose or anything they wear in it.) That person, dressed ONLY in the garment described next, with whatever plain, modest pieces are needed to complete the outfit,'
            : ($man ? 'A Zimbabwean man in his late twenties or thirties, with natural features and a confident, warm presence,' : 'A Zimbabwean woman in her late twenties or thirties, with natural features and a confident, warm presence,');
        $scene = $item->image_brief ?: 'A calm, elegant, uncluttered setting in soft natural light.';
        // A different set-up each time, fixed per draft so a "New picture" of the same draft varies.
        $shot = self::SHOTS[hexdec(substr(md5((string) $item->id . (string) $item->updated_at), 0, 6)) % count(self::SHOTS)];

        return <<<TXT
A world-class, 100% photorealistic luxury fashion editorial photograph for a high-end boutique's social media — indistinguishable from a real photograph taken by a top fashion photographer for a magazine campaign.

THE PERSON: {$who} wearing the EXACT garment shown in the FIRST reference photo.

THE GARMENT IS A REAL PRODUCT CUSTOMERS WILL ORDER, so reproduce it faithfully and make it the hero of the picture: the same cut, silhouette and length; the same colour, fabric, weave, sheen and print, at the same scale; every button, seam, pocket, lapel, collar, cuff, pleat, embellishment and trim. Do not redesign, restyle, recolour, shorten, lengthen, simplify or add anything to it. If the reference shows a set (for example a jacket, waistcoat and trousers, or a top and skirt), show the whole set. The fabric must look like real cloth: natural drape, believable folds and creases where the body moves, visible texture.

THE SETTING: {$scene}

THE PHOTOGRAPH: {$shot} Sharp focus on the garment and the eyes, with a natural, gentle background blur. Composition with the person filling about two-thirds of the frame height and room above the head; the whole garment in frame. Colour grading natural and refined, true-to-life skin tones and fabric colour, rich but not oversaturated, clean highlights and deep, detailed shadows.

REALISM: real human skin with natural texture and pores, natural hair, realistic hands with five fingers, natural proportions and posture, believable light falloff and reflections, correct shadows on the ground. No plastic or airbrushed skin, no doll-like faces, no extra or missing limbs, no warped fabric, no AI artefacts.

The person is an adult. No text, captions, logos, watermarks, price tags, borders, frames or collage — one single photograph.
TXT;
    }
}
