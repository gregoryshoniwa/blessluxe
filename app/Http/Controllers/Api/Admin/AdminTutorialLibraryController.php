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
        return ['items' => TutorialLibrary::all(), 'audiences' => TutorialLibrary::AUDIENCES, 'max_bytes' => TutorialLibrary::MAX_BYTES,
            'whatsapp' => \App\Services\WhatsApp::configured()];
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
        ]);
        $r = TutorialLibrary::update($id, $data);
        if (! $r) abort(404);

        return ['item' => $r];
    }

    /** DELETE /api/admin/tutorial-library/{id} */
    public function destroy(string $id)
    {
        TutorialLibrary::remove($id);

        return ['ok' => true];
    }
}
