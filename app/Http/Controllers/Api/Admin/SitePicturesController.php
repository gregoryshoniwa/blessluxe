<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\HomeTiles;
use App\Services\SitePictures;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** AI pictures for the home page: the library, making one, putting one on a tile, deleting one. */
class SitePicturesController extends Controller
{
    /** GET /api/admin/site-pictures?shape=3:4&before=ID */
    public function index(Request $request)
    {
        return SitePictures::library($request->query('shape'), $request->query('before'));
    }

    /** POST /api/admin/site-pictures  { prompt, shape } — one paid render, kept in the library. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'prompt' => ['required', 'string', 'min:10', 'max:1500'],
            'shape'  => ['required', Rule::in(SitePictures::SHAPES)],
        ]);
        if (! app(\App\Services\AI\GeminiService::class)->isConfigured()) {
            return response()->json(['error' => 'AI pictures need the Google AI key, which is not set here.'], 503);
        }

        try {
            return ['picture' => SitePictures::make($data['prompt'], $data['shape'], $request->user()?->email)];
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => 'The picture could not be made: ' . $e->getMessage()], 502);
        }
    }

    /**
     * POST /api/admin/site-pictures/{id}/tile  { key } — show a library picture on a tile.
     * The browser names the picture by id; the address comes from our own row.
     */
    public function useOnTile(Request $request, string $id)
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:80']]);
        $picture = SitePictures::find($id);
        if (! $picture) return response()->json(['error' => 'That picture is no longer in the library.'], 404);
        if (! HomeTiles::validKey($data['key'])) return response()->json(['error' => 'No such tile.'], 422);

        $on = HomeTiles::all()[$data['key']] ?? [];
        if (in_array($picture->url, $on, true)) return response()->json(['error' => 'That picture is already on this tile.'], 422);
        if (count($on) >= HomeTiles::MAX) return response()->json(['error' => 'A tile holds ' . HomeTiles::MAX . ' pictures — remove one first.'], 422);

        HomeTiles::add($data['key'], $picture->url);

        return ['tiles' => HomeTiles::forAdmin(), 'max' => HomeTiles::MAX];
    }

    /** DELETE /api/admin/site-pictures/{id} */
    public function destroy(string $id)
    {
        if (! SitePictures::delete($id)) {
            return response()->json(['error' => 'That picture is showing on the home page. Take it off there first.'], 422);
        }

        return ['ok' => true];
    }
}
