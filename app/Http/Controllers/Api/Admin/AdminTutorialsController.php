<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Agents\Agents;
use App\Services\Agents\OutOfBudget;
use App\Services\Agents\TutorialVideos;
use App\Services\Agents\Tutorials;
use App\Services\Media;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Tutorial adverts: the scripts, and the videos made from them. */
class AdminTutorialsController extends Controller
{
    /** GET /api/admin/tutorials */
    public function index()
    {
        return ['tutorials' => array_map(fn ($t) => self::shape($t), Tutorials::all()), 'enabled' => Agents::settings()['enabled'], 'left' => round(Agents::left(), 2),
            'channels' => \App\Services\Agents\TutorialPosts::channels(), 'presenters' => TutorialVideos::presenters()];
    }

    /** PUT /api/admin/tutorials/{id} — staff edit a script. */
    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'title'           => ['sometimes', 'string', 'min:3', 'max:160'],
            'hook'            => ['sometimes', 'string', 'min:3', 'max:300'],
            'cta'             => ['sometimes', 'string', 'min:3', 'max:300'],
            'caption'         => ['sometimes', 'nullable', 'string', 'max:2200'],
            'scenes'          => ['sometimes', 'array', 'min:1', 'max:8'],
            'scenes.*.from'   => ['required_with:scenes', 'integer', 'min:0', 'max:' . TutorialVideos::MAX_SECONDS],
            'scenes.*.to'     => ['required_with:scenes', 'integer', 'min:1', 'max:' . TutorialVideos::MAX_SECONDS],
            'scenes.*.voice'  => ['nullable', 'string', 'max:400'],
            'scenes.*.visual' => ['required_with:scenes', 'string', 'max:600'],
        ]);
        $t = Tutorials::update($id, $data);
        if (! $t) abort(404);

        return ['tutorial' => self::shape($t)];
    }

    /** POST /api/admin/tutorials/{id}/reset — back to the built-in script. */
    public function reset(string $id)
    {
        $t = Tutorials::reset($id);
        if (! $t) abort(404);

        return ['tutorial' => self::shape($t)];
    }

    /** POST /api/admin/tutorials/{id}/videos { formats[], style, screenshots[] (files) } */
    public function create(Request $request, string $id)
    {
        $t = Tutorials::find($id);
        if (! $t) abort(404);
        $data = $request->validate([
            'formats'       => ['required', 'array', 'min:1', 'max:2'],
            'formats.*'     => [Rule::in(array_keys(TutorialVideos::FORMATS))],
            'style'         => ['required', Rule::in(TutorialVideos::STYLES)],
            'engine'        => ['nullable', Rule::in(array_keys(\App\Services\Agents\Video::ENGINES))],
            'presenter'     => ['nullable', 'string', 'max:40'],        // a stylist's id, 'none', or nothing (they take turns)
            'screenshots'   => ['nullable', 'array', 'max:4'],
            'screenshots.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
        ]);
        if (! Agents::settings()['enabled']) return response()->json(['error' => 'Switch the marketing agents on first — tutorials are paid from their budget.'], 422);
        $shots = [];
        foreach ((array) $request->file('screenshots', []) as $f) $shots[] = Media::upload($f, 'agents/tutorials/screens');

        $made = [];
        try {
            foreach (array_unique($data['formats']) as $format) $made[] = TutorialVideos::start($t, $format, $data['style'], $shots, $data['engine'] ?? 'google', $data['presenter'] ?? null);
        } catch (OutOfBudget $e) {
            if (! $made) foreach ($shots as $s) Media::delete($s);
            return response()->json(['error' => $e->getMessage() . ' Raise the cap on the Marketing agents page.'] + ['tutorial' => self::shape(Tutorials::find($id))], 422);
        } catch (\Throwable $e) {
            if (! $made) foreach ($shots as $s) Media::delete($s);
            return response()->json(['error' => $e->getMessage(), 'tutorial' => self::shape(Tutorials::find($id))], 422);
        }

        return ['tutorial' => self::shape(Tutorials::find($id))];
    }

    /** GET /api/admin/tutorials/videos/{videoId} — how a video being made is getting on. */
    public function video(string $videoId)
    {
        $v = TutorialVideos::collect($videoId);
        if (! $v) abort(404);

        return ['video' => self::videoShape($v)];
    }

    // ─── Posting a finished video ───────────────────────────────────────

    /** GET /api/admin/tutorials/channels — what each channel is connected to, asked afresh. */
    public function channels()
    {
        return ['channels' => \App\Services\Agents\TutorialPosts::channels(true)];
    }

    /** POST /api/admin/tutorials/videos/{videoId}/post { platform: facebook|instagram|youtube, caption, title?, privacy? } */
    public function post(Request $request, string $videoId)
    {
        $data = $request->validate([
            'platform' => ['required', Rule::in(['facebook', 'instagram', 'youtube'])],
            'caption'  => ['required', 'string', 'max:2200'],
            'title'    => ['nullable', 'string', 'max:100'],
            'privacy'  => ['required_if:platform,youtube', 'nullable', Rule::in(array_keys(\App\Services\Agents\YouTube::PRIVACY))],
        ], ['privacy.required_if' => 'Choose who can see the video on YouTube.']);
        $r = \App\Services\Agents\TutorialPosts::post($videoId, $data['platform'], $data, (string) Auth::guard('web')->id());

        return response()->json(['result' => $r, 'posts' => \App\Services\Agents\TutorialPosts::posts($videoId)], $r['status'] === 'failed' ? 422 : 200);
    }

    /** POST /api/admin/tutorials/videos/{videoId}/tiktok — with every choice TikTok requires a person to make, from its own posting screen. */
    public function tiktok(Request $request, string $videoId)
    {
        $data = $request->validate([
            'caption'    => ['required', 'string', 'max:2200'],
            'privacy'    => ['required', Rule::in(array_keys(\App\Services\Agents\TikTok::PRIVACY))],
            'comment'    => ['boolean'], 'duet' => ['boolean'], 'stitch' => ['boolean'],
            'commercial' => ['boolean'], 'your_brand' => ['boolean'], 'branded' => ['boolean'],
            'consent'    => ['accepted'],
        ], ['privacy.required' => 'Choose who can see the post.', 'consent.accepted' => 'Agree to TikTok\'s terms under the caption before posting.']);
        if (! empty($data['commercial']) && empty($data['your_brand']) && empty($data['branded'])) {
            return response()->json(['error' => 'You need to indicate if your content promotes yourself, a third party, or both.'], 422);
        }
        if (empty($data['commercial'])) $data['your_brand'] = $data['branded'] = false;
        $r = \App\Services\Agents\TutorialPosts::post($videoId, 'tiktok', $data, (string) Auth::guard('web')->id());
        $posts = \App\Services\Agents\TutorialPosts::posts($videoId);

        return response()->json(['result' => $r, 'post' => $posts['tiktok'] ?? null, 'posts' => $posts], $r['status'] === 'failed' ? 422 : 200);
    }

    /** GET /api/admin/tutorials/videos/{videoId}/posts — asks after anything a platform is still processing. */
    public function posts(string $videoId)
    {
        foreach (\App\Services\Agents\TutorialPosts::posts($videoId) as $platform => $p) {
            if ($p['status'] === 'posting') \App\Services\Agents\TutorialPosts::check($videoId, $platform);
        }

        return ['posts' => \App\Services\Agents\TutorialPosts::posts($videoId)];
    }

    /** DELETE /api/admin/tutorials/videos/{videoId} */
    public function destroy(string $videoId)
    {
        TutorialVideos::delete($videoId);
        DB::table('tutorial_posts')->where('tutorial_video_id', $videoId)->delete();
        \App\Services\TutorialLibrary::forgetTutorialVideo($videoId);

        return ['ok' => true];
    }

    private static function shape(array $t): array
    {
        $wa = \App\Services\ShopInfo::whatsappLink();
        if ($wa && ! str_contains((string) $t['caption'], 'wa.me/')) {
            // The caption to copy ends with the WhatsApp link, before the hashtags.
            $c = (string) $t['caption'];
            $at = preg_match('/\n\n(#\S+(?:\s+#\S+)*)\s*$/u', $c, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($c);
            $t['caption'] = rtrim(substr($c, 0, $at)) . "\n\n💬 Questions? WhatsApp us: " . preg_replace('~^https://~', '', $wa) . substr($c, $at);
        }
        $tg = \App\Services\ShopInfo::telegramLine(true);
        if ($tg !== '' && ! str_contains((string) $t['caption'], 't.me/')) {
            $c = (string) $t['caption'];
            $at = preg_match('/\n\n(#\S+(?:\s+#\S+)*)\s*$/u', $c, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : strlen($c);
            $t['caption'] = rtrim(substr($c, 0, $at)) . $tg . substr($c, $at);
        }

        return $t + [
            'seconds'  => TutorialVideos::seconds($t),
            // Whether every line will be said in time; the page shows it and won't start a video that would be cut off.
            'timing_problem' => TutorialVideos::timingProblem($t),
            'scene_rooms' => array_map(fn ($s) => [\App\Services\Agents\Speech::words((string) ($s['voice'] ?? '')), (int) floor(((int) $s['to'] - (int) $s['from']) * \App\Services\Agents\Speech::WORDS_PER_SECOND) + 1], array_values((array) $t['scenes'])),
            'estimate' => TutorialVideos::estimate($t),
            // Who can make it, what each would cost, and why one can't (too long for it, no key, a line that won't fit).
            'engines'  => TutorialVideos::engines($t),
            'videos'   => DB::table('tutorial_videos')->where('tutorial_id', $t['id'])->orderByDesc('created_at')->get()->map(fn ($v) => self::videoShape($v))->all(),
        ];
    }

    private static function videoShape(object $v): array
    {
        return ['id' => $v->id, 'format' => $v->format, 'style' => $v->style, 'status' => $v->status, 'engine' => \App\Services\Agents\Video::ENGINES[$v->engine ?? 'google']['name'] ?? 'Google Omni', 'stage' => (int) $v->stage, 'seconds' => (int) $v->seconds, 'presenter' => $v->presenter ?? null,
            'url' => $v->url, 'error' => $v->error, 'cost' => round((float) $v->cost, 3), 'posts' => (object) \App\Services\Agents\TutorialPosts::posts((string) $v->id), 'made_at' => \Illuminate\Support\Carbon::parse($v->created_at)->toIso8601String()];
    }
}
