<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\TutorialLibrary;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The tutorial library on /admin/tutorials: the videos LUXE may send on WhatsApp. */
class AdminTutorialLibraryController extends Controller
{
    /** GET /api/admin/tutorial-library */
    public function index()
    {
        $yt = \App\Services\Agents\YouTube::connection();

        return ['items' => TutorialLibrary::all(), 'audiences' => TutorialLibrary::AUDIENCES, 'max_bytes' => TutorialLibrary::MAX_BYTES,
            'whatsapp' => \App\Services\WhatsApp::configured(), 'catalogue' => TutorialLibrary::catalogue(),
            'youtube' => ['connected' => $yt['connected'], 'name' => $yt['name'], 'error' => $yt['error'], 'privacy' => \App\Services\Agents\YouTube::PRIVACY],
            'facebook' => ['connected' => \App\Services\Agents\Publisher::configured()]];
    }

    /** POST /api/admin/tutorial-library — an MP4 (file) or a finished AI tutorial (tutorial_video_id). */
    public function store(Request $request)
    {
        $data = $request->validate([
            'title'             => ['required', 'string', 'min:3', 'max:120'],
            'about'             => ['required', 'string', 'min:10', 'max:300'],
            'audience'          => ['required', Rule::in(array_keys(TutorialLibrary::AUDIENCES))],
            'format'            => ['nullable', Rule::in(['portrait', 'landscape'])],
            'seconds'           => ['nullable', 'integer', 'min:0', 'max:3600'],
            'file'              => ['required_without:tutorial_video_id', 'file', 'max:' . (TutorialLibrary::MAX_BYTES / 1024)],
            'tutorial_video_id' => ['required_without:file', 'string', 'max:40'],
        ]);
        $fields = array_intersect_key($data, array_flip(['title', 'about', 'audience', 'format', 'seconds']));
        $r = $request->hasFile('file')
            ? TutorialLibrary::upload($request->file('file'), $fields)
            : TutorialLibrary::fromTutorialVideo($data['tutorial_video_id'], $fields);
        if (is_string($r)) return response()->json(['error' => $r], 422);

        return ['item' => $r];
    }

    /** PUT /api/admin/tutorial-library/{id} */
    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'title'    => ['sometimes', 'string', 'min:3', 'max:120'],
            'about'    => ['sometimes', 'string', 'min:10', 'max:300'],
            'audience' => ['sometimes', Rule::in(array_keys(TutorialLibrary::AUDIENCES))],
            'active'   => ['sometimes', 'boolean'],
            'youtube_url'  => ['sometimes', 'nullable', 'string', 'max:200'],
            'facebook_url' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);
        foreach (['youtube', 'facebook'] as $p) {
            if (filled($data[$p . '_url'] ?? null) && ! TutorialLibrary::cleanLink($p, $data[$p . '_url'])) {
                return response()->json(['error' => 'That is not a ' . TutorialLibrary::PLATFORMS[$p] . ' video link.'], 422);
            }
        }
        $r = TutorialLibrary::update($id, $data);
        if (! $r) abort(404);

        return ['item' => $r];
    }

    /** POST /api/admin/tutorial-library/{id}/publish — {platform: youtube|facebook, privacy (YouTube: chosen by the person)} */
    public function publish(Request $request, string $id)
    {
        $data = $request->validate([
            'platform' => ['required', Rule::in(array_keys(TutorialLibrary::PLATFORMS))],
            'privacy'  => ['nullable', 'string', 'max:20'],
        ]);
        $r = TutorialLibrary::publish($id, $data['platform'], (string) ($data['privacy'] ?? ''));
        if (is_string($r)) return response()->json(['error' => $r], 422);

        return ['item' => $r];
    }

    /** DELETE /api/admin/tutorial-library/{id} */
    public function destroy(string $id)
    {
        TutorialLibrary::remove($id);

        return ['ok' => true];
    }
}
