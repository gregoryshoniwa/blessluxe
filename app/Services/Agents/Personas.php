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
 *  - THE ONE EXCEPTION TO "NOBODY" IS A REAL PERSON WHO SAID YES (Dec 2026: the owner's wife,
 *    who owns the business, as the shop's face). `personas.real` — set only with the tick
 *    that the person has agreed, and who ticked it and when is kept (`consent_by/at`). Their
 *    character sheet is made from THEIR OWN photos (`photos()` then `portrait()`), told to
 *    keep them exactly themselves. Nothing they appear in calls them invented: `line()` says
 *    they appear with their permission and that the picture was made with AI — both halves
 *    are needed (Meta, TikTok and YouTube all require the AI label on a real person shown
 *    doing or saying what they didn't). They still never give a testimonial: an AI picture
 *    of a real person "loving her order" is no truer than an invented one. Retiring them
 *    deletes their photos. Never a customer, a model without a signed yes, or a celebrity.
 *  - NO CHILDREN. A persona is an adult; children's pieces get no persona and
 *    no AI picture at all (Studio).
 */
class Personas
{
    public const MAX = 12;
    /** The model that finds the face in a sheet (measured: Flash-Lite boxes the panel, Flash the face). */
    public const FACE_MODEL = 'gemini-3.5-flash';
    public const FOLDER = 'agents/personas';
    /** A real person's own photos, for their character sheet. */
    public const MIN_PHOTOS = 2;
    public const MAX_PHOTOS = 6;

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
        if ($p->real) return "{$p->name} appears with " . ($p->gender === 'man' ? 'his' : 'her') . ' permission — this was made with AI. The piece itself is real.';

        return "{$p->name} is BLESSLUXE's AI stylist — an AI-made image. The piece itself is real.";
    }

    /**
     * Make a portrait to look at. Paid (one image), budgeted like everything the
     * agents do. It replaces any earlier preview; the approved face is untouched.
     */
    public static function portrait(Persona $p): float
    {
        if ($p->real) return self::sheet($p);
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
     * A real person's own photos, kept as the references their character sheet is made from.
     * Only ever with their say-so — the caller has checked the tick; who confirmed it is kept.
     * Replaces any earlier set.
     *
     * @param  list<\Illuminate\Http\UploadedFile>  $files
     */
    public static function photos(Persona $p, array $files, ?string $by): void
    {
        $files = array_values($files);
        if (count($files) < self::MIN_PHOTOS || count($files) > self::MAX_PHOTOS) throw new \RuntimeException('Add ' . self::MIN_PHOTOS . ' to ' . self::MAX_PHOTOS . ' photos of them.');
        foreach ((array) $p->photos as $old) Media::delete($old);
        $urls = array_map(fn ($f) => Media::upload($f, self::FOLDER . '/' . $p->id . '/source'), $files);
        $p->update(['real' => true, 'photos' => $urls, 'consent_by' => $by, 'consent_at' => now()]);
    }

    /**
     * A character sheet of a real person, from their own photos: the same person from the
     * front, the side and full length, in plain clothes, so every later picture and video
     * starts from one clear reference. Paid (one image). A PREVIEW until approved, like any face.
     */
    private static function sheet(Persona $p): float
    {
        $refs = array_values(array_filter(array_map(fn ($u) => Media::asReference($u), (array) $p->photos)));
        if (count($refs) < self::MIN_PHOTOS) throw new \RuntimeException('Add at least ' . self::MIN_PHOTOS . ' clear photos of them first.');
        Agents::requireBudget(Agents::RESERVE_IMAGE);
        $who = $p->gender === 'man' ? 'man' : 'woman';
        $notes = trim((string) $p->look);
        $prompt = <<<TXT
A character reference sheet of ONE real person: the adult {$who} who appears in every one of the attached photos. It will be the identity reference for fashion pictures and videos of them, made with their permission.

THIS IS THE SAME PERSON, NOT SOMEONE WHO LOOKS LIKE THEM. Study every photo and copy the FACE exactly: the face shape and its fullness, forehead and hairline, eyebrows, the shape and spacing of the eyes, nose, lips, cheeks, chin and jaw, the smile, the skin tone. Someone who knows them must recognise them at once. The face is never changed, restyled or swapped for a similar one.

THEIR AGE IS THE AGE THEY LOOK IN THE PHOTOS — NEVER OLDER. Do not add lines, creases, wrinkles, under-eye bags, sagging, sunken cheeks or grey hair that the photos do not show; the skin is as smooth, even and glowing as it is in the photos. A first try at this aged the person by ten years — that is the mistake to avoid.

Body: their real build and proportions from the photos, standing tall with confident posture, unless the owner's notes below ask for the figure to be styled — then follow the notes for the BODY only. Do not make them lighter or darker. If a detail differs between the photos (hair, glasses, lipstick), follow the owner's notes; with no note, use the hair and glasses of the FIRST photo.

The owner's notes: {$notes}

Anyone else in a photo — and any child — is ignored completely and never drawn.

THE SHEET — one wide image on a plain, even, warm-grey studio background, the same soft studio light throughout, five views of the same person in the same outfit:
 - CENTRE, the largest: an ordinary head-and-shoulders photograph, facing the camera, a relaxed natural smile — the same studio background behind it, never a circle, cut-out, frame or badge.
 - LEFT of centre: full body from head to feet, standing, facing the camera, arms relaxed.
 - FAR LEFT: full body, three-quarter turn.
 - RIGHT of centre: full body in exact side profile.
 - FAR RIGHT: full body from the back.

Clothes: plain and simple so the person is what is seen and other clothes can be fitted later — a plain white fitted t-shirt tucked into plain dark high-waisted fitted trousers, plain low heels. Well-fitting and flattering, never baggy. No bag, no pattern.

IT MUST LOOK LIKE A REAL PHOTOGRAPH OF A REAL PERSON, taken with a camera in a studio — a full-frame camera, an 85mm lens, soft daylight-balanced light. NOT a 3D render, not CGI, not a game character, not a doll, not an illustration, no plastic or waxy airbrushed skin. Real photographic skin: fine pores, the natural slight shine on the forehead, nose and cheeks, tiny natural unevenness of tone — the same living skin the photos show (which is youthful: real texture is not age lines). Real hair with stray strands. Real fabric with natural creases. Realistic hands and feet. The FIRST photo is the main reference for the face; if it is soft or small, draw the same face sharp and clear — do not invent a different one. The face is sharp and detailed in every view. No text, no labels, no lines or borders between the views, no logos, no watermarks.
TXT;
        GeminiService::$usageContext = ['surface' => Agents::SURFACE];
        GeminiService::$lastUsage = null;
        try {
            $out = (new GeminiService())->generateImage($prompt, $refs, '16:9', '2K');
        } finally {
            GeminiService::$usageContext = [];
        }
        if (! $out) throw new \RuntimeException('No sheet came back — try again.');

        if ($p->preview_url) Media::delete($p->preview_url);
        $p->update(['preview_url' => Media::putRender(self::FOLDER . '/' . $p->id, $out)]);

        return (float) (GeminiService::$lastUsage['cost'] ?? 0);
    }

    /** Retired: a real person's own photos are not kept. */
    public static function forget(Persona $p): void
    {
        foreach ((array) $p->photos as $u) Media::delete($u);
        if ($p->photos) $p->update(['photos' => null]);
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
        // The close-up belonged to the old face.
        if ($p->face_url) Media::delete($p->face_url);
        $p->update(['portrait_url' => $p->preview_url, 'preview_url' => null, 'face_url' => null, 'status' => 'active']);
    }

    /**
     * A close-up of her face, to send BESIDE her sheet. A sheet of five views gives a video model a
     * face a few hundred pixels wide, and the first video made from one "didn't look like her" (the
     * owner, Dec 2026). So the largest front-facing face is found once (one small vision call), cut
     * out with room around it, kept as `face_url`, and passed as the LAST reference picture with
     * `faceNote()`. Only for a wide picture (a sheet) — an ordinary portrait is already a face.
     * Null when there is nothing to add; never a reason for a video to fail.
     */
    public static function faceRef(Persona $p): ?array
    {
        if ($p->face_url && ($r = Media::asReference($p->face_url))) return $r;
        $sheet = Media::asReference($p->portrait_url);
        if (! $sheet) return null;
        $bytes = base64_decode($sheet['base64']);
        $d = @getimagesizefromstring($bytes);
        if (! $d || $d[0] < $d[1] * 1.2) return null;
        try {
            GeminiService::$usageContext = ['surface' => Agents::SURFACE];
            $src = @imagecreatefromstring($bytes);
            if (! $src) return null;
            // Asked of FACE_MODEL: the shop's small text model boxes the whole panel, every time.
            // It looks again at what it cut out, up to three times, until the face fills the picture.
            [$x, $y, $side, $found] = [0, 0, 0, false];
            [$W, $H] = [$d[0], $d[1]];
            $look = $sheet;
            for ($pass = 0; $pass < 3; $pass++) {
                $raw = (new GeminiService())->generateText(
                    'You locate a face in a picture of one person (it may be a reference sheet showing them in several views). Answer with JSON only: {"box_2d": [ymin, xmin, ymax, xmax]} — the bounding box, in 0-1000 coordinates of the whole image, of the LARGEST face that looks straight at the camera. The box is TIGHT around the face itself — from the hairline to the bottom of the chin, and from one cheek edge to the other: skin only, NOT the hair around it, NOT the neck or shoulders, and never the whole panel the face is in. {"box_2d": null} if there is none.',
                    'Find the face.',
                    ['images' => [$look], 'json_mode' => true, 'temperature' => 0.0, 'max_output_tokens' => 2000, 'model' => self::FACE_MODEL],
                );
                $a = json_decode((string) $raw, true);
                $b = is_array($a) ? ($a['box_2d'] ?? $a[0]['box_2d'] ?? null) : null;
                if (! is_array($b) || count($b) !== 4) break;
                [$y0, $x0, $y1, $x1] = array_map(fn ($v) => max(0, min(1000, (float) $v)) / 1000, array_values($b));
                $w = ($x1 - $x0) * $W;
                $h = ($y1 - $y0) * $H;
                if ($w < 40 || $h < 40) break;
                // A little room for the hairline, ears and chin — a square 1.45× the face.
                $s2 = (int) min(max($w, $h) * 1.45, $W, $H);
                $nx = (int) max(0, min($W - $s2, ($x0 + $x1) / 2 * $W - $s2 / 2));
                $ny = (int) max(0, min($H - $s2, ($y0 + $y1) / 2 * $H - $s2 / 2));
                [$x, $y, $side, $found] = [$x + $nx, $y + $ny, $s2, true];
                // Already filling it: nothing more to gain.
                if ($s2 >= 0.8 * min($W, $H)) break;
                $cut = imagecreatetruecolor($s2, $s2);
                imagecopy($cut, $src, 0, 0, $x, $y, $s2, $s2);
                ob_start();
                imagejpeg($cut, null, 90);
                $look = ['mime' => 'image/jpeg', 'base64' => base64_encode((string) ob_get_clean())];
                [$W, $H] = [$s2, $s2];
            }
            if (! $found || $side < 80) return null;
            $out = imagecreatetruecolor(1024, 1024);
            imagecopyresampled($out, $src, 0, 0, $x, $y, 1024, 1024, $side, $side);
            ob_start();
            imagejpeg($out, null, 92);
            $jpeg = (string) ob_get_clean();
            $p->update(['face_url' => Media::put(self::FOLDER . '/' . $p->id, 'jpg', $jpeg)]);

            return ['mime' => 'image/jpeg', 'base64' => base64_encode($jpeg)];
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[agents] no face close-up', ['persona' => $p->id, 'error' => $e->getMessage()]);

            return null;
        } finally {
            GeminiService::$usageContext = [];
        }
    }

    /** What a prompt says about the close-up; `$name` is how that engine names the picture. */
    public static function faceNote(string $name): string
    {
        return "\n\nTHE FACE: {$name} is a close-up of the SAME person's face, and it is the authority on what they look like. In every shot the face must match it exactly — the same face shape and fullness, forehead and hairline, eyebrows, eyes, nose, lips, skin tone, and glasses if they wear them — so that people who know this person recognise them at once. Do not make them slimmer, younger, older, lighter or more conventionally pretty, and do not drift to a different face when they turn, smile or speak. Take the BODY and build from the person reference sheet.";
    }
}
