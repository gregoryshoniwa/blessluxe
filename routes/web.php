<?php

use App\Http\Controllers\SeoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sitemap — dynamic XML over published products / headings / catalogues.
|--------------------------------------------------------------------------
*/
Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('sitemap');

// The shop's catalogue as Meta reads it (Commerce Manager fetches this on a schedule) — see App\Services\MetaCatalog.
Route::get('/feeds/meta-catalog.xml', fn () => response(\App\Services\MetaCatalog::xml(), 200, [
    'Content-Type' => 'application/xml; charset=UTF-8', 'Cache-Control' => 'public, max-age=600',
]))->name('feeds.meta');

/*
|--------------------------------------------------------------------------
| Admin shell — every /admin/* path renders the admin Blade, which mounts
| the admin Vue SPA. Vue Router resolves the actual page (dashboard,
| products, customers, etc.) client-side.
|--------------------------------------------------------------------------
*/
Route::get('/admin/{any?}', fn () => view('admin'))
    ->where('any', '.*')
    ->name('admin');

/*
|--------------------------------------------------------------------------
| Storefront — catch-all for everything else (cart, shop, product detail,
| account, checkout, etc.). The controller pre-fills meta tags so OG/
| Twitter crawlers see product titles, descriptions, images, and
| JSON-LD without running JS. The SPA still does the page itself.
|
| The negative lookahead keeps /admin, /api and the media folders (/storage,
| /ai/, /uploads/) from leaking in here — a missing image should 404, not
| render the SPA (which makes broken images look like "successful" HTML).
|--------------------------------------------------------------------------
*/
/*
|--------------------------------------------------------------------------
| Media saved before files moved to object storage. Reached only when the
| web server found no real file at that path — see MediaController.
|--------------------------------------------------------------------------
*/
Route::get('/{root}/{path}', [\App\Http\Controllers\MediaController::class, 'legacy'])
    ->where(['root' => 'storage|ai|uploads', 'path' => '.*'])
    ->name('media.legacy');

Route::get('/{any?}', [SeoController::class, 'spa'])
    ->where('any', '^(?!admin|api|build/|storage|ai/|uploads/|feeds/|sitemap\.xml).*$')
    ->name('store');
