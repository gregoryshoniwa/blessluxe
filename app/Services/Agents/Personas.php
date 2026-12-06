<?php

namespace App\Services\Agents;

use App\Models\ContentItem;
use App\Models\Persona;
use App\Services\AI\GeminiService;
use App\Services\Media;
use Illuminate\Support\Str;

/**
 * The shop's AI stylists. A persona is one INVENTED person — a name, a look and
 * a way of writing — whose face appears in the Studio's pictures, so the feed
 * looks like it comes from someone and a shopper recognises her next week.
 *
 * WHAT KEEPS THIS HONEST:
 *
 *  - SHE IS SAID TO BE AI, EVERY TIME. A post with a persona carries
 *    `line()` — "Tari is BLESSLUXE's AI stylist…" — put on by code, never left
 *    to the model, and the platform's own AI label is switched on as well.
 *    Meta and TikTok both require realistic AI people to be labelled; an
 *    unlabelled one risks the account.
 *  - SHE IS NOBODY. The portrait prompt asks for an invented person and the
 *    form says not to describe a real one. Never build a persona from a
 *    customer's, a model's or a celebrity's photo. The owner may UPLOAD a
 *    model made elsewhere (an AI character sheet: several views of one
 *    invented person) — only by ticking that it is AI-made and not a photo of
 *    a real person, and who ticked it is kept (`upload()`).
 *  - SHE NEVER BOUGHT ANYTHING. A persona shows a piece; she does not review
 *    it, rate it or post a try-on. The Writer is told so.
 *  - ONE FACE, APPROVED BY A PERSON. A portrait is a PREVIEW until the owner
 *    approves it; only the approved one (`portrait_url`) is ever used, and it
 *    is the reference every later picture starts from — that is what keeps her
 *    the same woman.
 *  - NO CHILDREN. A persona is an adult; children's pieces get no persona and
 *    no AI picture at all (Studio).
 */
class Personas
{
    public const MAX = 4;
    public const FOLDER = 'agents/personas';

    /** @return \Illuminate\Support\Collection<int, Persona> */
    public static function active()
    {
        return Persona::where('status', 'active')->whereNotNull('portrait_url')->get();
    }

    /**
     * Who models a piece from this department: the active persona of the right
     * gender who was used longest ago, so they take turns. Null when there is
     * none (or it is a children's piece) — the Studio then invents a model.
     */
    public static function pickFor(?string $department): ?Persona
    {
        $d = Str::lower((string) $department);
        if (Str::contains($d, ['child', 'kid', 'girl', 'boy', 'baby'])) return null;
        $gender = Str::contains($d, 'men') && ! Str::contains($d, 'women') ? 'man' : 'woman';

        $p = self::active()->where('gender', $gender)->sortBy(fn ($x) => $x->last_used_at?->timestamp ?? 0)->first();
        $p?->update(['last_used_at' => now()]);

        return $p;
    }

    public static function of(ContentItem $item): ?Persona
    {
        return $item->persona_id ? Persona::find($item->persona_id) : null;
    }

    /** What is said under every post she is in. */
    public static function line(Persona $p): string
    {
        return "{$p->name} is BLESSLUXE's AI stylist — an AI-made image. The piece itself is real.";
    }

    /**
     * Make a portrait to look at. Paid (one image), budgeted like everything the
     * agents do. It replaces any earlier preview; the approved face is untouched.
     */
    public static function portrait(Persona $p): float
    {
        Agents::requireBudget(Agents::RESERVE_IMAGE);
        $who = $p->gender === 'man' ? 'man' : 'woman';
        $prompt = <<<TXT
A portrait photograph of an INVENTED {$who} for a fashion brand's social media — a person who does not exist and does not resemble any real person or celebrity.

Who: {$p->look}

An adult, clearly over 25. Three-quarter length, standing, facing the camera with a relaxed, confident expression, in plain simple clothes (a white t-shirt and well-cut trousers) so the face, hair, skin tone and build are easy to see. A 100% photorealistic studio portrait, as if shot on a Phase One IQ4 with an 80mm lens at f/4: soft key light through a large octabox, a gentle fill, a plain warm-grey seamless background. Real skin texture and pores, natural hair, realistic hands — no airbrushing, no doll-like features.

No text, no logos, no watermarks, no jewellery that draws the eye.
TXT;
        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        GeminiService::$lastUsage = null;
        try {
            $out = (new GeminiService())->generateImage($prompt, [], Studio::SHAPE);
        } finally {
            GeminiService::$usageContext = [];
        }
        if (! $out) throw new \RuntimeException('No portrait came back — try again.');

        if ($p->preview_url) Media::delete($p->preview_url);
        $p->update(['preview_url' => Media::putRender(self::FOLDER . '/' . $p->id, $out)]);

        return (float) (GeminiService::$lastUsage['cost'] ?? 0);
    }

    /**
     * The owner's own model: a picture, or a character sheet with several views,
     * made elsewhere. Free — nothing is generated. It arrives as a PREVIEW like
     * any other portrait, so the same "yes, that is her" stands between it and
     * a post. The Studio is told a reference may be a sheet (see Studio::prompt).
     */
    public static function upload(Persona $p, \Illuminate\Http\UploadedFile $file): void
    {
        if ($p->preview_url) Media::delete($p->preview_url);
        $p->update(['preview_url' => Media::upload($file, self::FOLDER . '/' . $p->id)]);
    }

    /** "Yes, that is her": the preview becomes the face. The face she had, if any, is thrown away. */
    public static function approve(Persona $p): void
    {
        if (! $p->preview_url) throw new \RuntimeException('Make a portrait first.');
        if ($p->portrait_url) Media::delete($p->portrait_url);
        $p->update(['portrait_url' => $p->preview_url, 'preview_url' => null, 'status' => 'active']);
    }
}
