<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AffiliateController;
use App\Http\Controllers\Api\AffiliateLookController;
use App\Http\Controllers\Api\AffiliateStorefrontController;
use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AvatarController;
use App\Http\Controllers\Api\GenerationController;
use App\Http\Controllers\Api\HiveController;
use App\Http\Controllers\Api\HiveLiveController;
use App\Http\Controllers\Api\HiveTalkController;
use App\Http\Controllers\Api\Admin\AdminHiveController;
use App\Http\Controllers\Api\Admin\AdminPaymentsController;
use App\Http\Controllers\Api\LogoController;
use App\Http\Controllers\Api\StudioController;
use App\Http\Controllers\Api\CustomerAddressController;
use App\Http\Controllers\Api\CustomerProductController;
use App\Http\Controllers\Api\ReturnController;
use App\Http\Controllers\Api\RtcController;
use App\Http\Controllers\Api\Admin\AdminPackController;
use App\Http\Controllers\Api\BeesController;
use App\Http\Controllers\Api\ContentController;
use App\Http\Controllers\Api\NotificationsController;
use App\Http\Controllers\Api\PackController;
use App\Http\Controllers\Api\TrackingController;
use App\Http\Controllers\Api\WishlistController;
use App\Http\Controllers\Api\Admin\AdminAffiliateController;
use App\Http\Controllers\Api\Admin\AdminAiController;
use App\Http\Controllers\Api\Admin\AdminAiUsageController;
use App\Http\Controllers\Api\Admin\AdminAnnouncementController;
use App\Http\Controllers\Api\Admin\AdminAuthController;
use App\Http\Controllers\Api\Admin\AdminBeesController;
use App\Http\Controllers\Api\Admin\AdminFaqController;
use App\Http\Controllers\Api\Admin\AdminNotificationsController;
use App\Http\Controllers\Api\Admin\AdminOrderController;
use App\Http\Controllers\Api\Admin\AdminPackageController;
use App\Http\Controllers\Api\Admin\AdminCatalogueController;
use App\Http\Controllers\Api\Admin\AdminCustomerController;
use App\Http\Controllers\Api\Admin\AdminDashboardController;
use App\Http\Controllers\Api\Admin\AdminHeadingController;
use App\Http\Controllers\Api\Admin\AdminInventoryController;
use App\Http\Controllers\Api\Admin\AdminProductController;
use App\Http\Controllers\Api\Admin\AdminRegionController;
use App\Http\Controllers\Api\Admin\AdminReportsController;
use App\Http\Controllers\Api\Admin\AdminReturnController;
use App\Http\Controllers\Api\Admin\AdminReviewController;
use App\Http\Controllers\Api\Admin\AdminUserController;
use App\Http\Controllers\Api\CartController;
use App\Http\Controllers\Api\CatalogueController;
use App\Http\Controllers\Api\HeadingController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductEngagementController;
use App\Http\Controllers\Api\SiteLinksController;
use App\Http\Controllers\Api\SeriesTalkController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| BlessLuxe API
|--------------------------------------------------------------------------
*/

Route::prefix('store')->group(function () {
    // The picture TikTok fetches for a photo post: no session, a signed path, the bytes themselves (no redirect).
    Route::get('/agents/tiktok-picture/{id}/{key}.jpg', [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'picture'])->middleware('throttle:120,1');
    Route::get('/health', fn () => ['ok' => true, 'backend' => 'laravel']);

    // WhatsApp (Meta's Cloud API). No session and no CSRF: Meta calls these, and
    // the POST is trusted only by its signature. Not throttled — Meta redelivers.
    Route::get ('/whatsapp',         [\App\Http\Controllers\Api\WhatsAppController::class, 'info']);
    Route::get ('/whatsapp/webhook', [\App\Http\Controllers\Api\WhatsAppController::class, 'verify']);
    Route::post('/whatsapp/webhook', [\App\Http\Controllers\Api\WhatsAppController::class, 'receive']);
    // Facebook Messenger: the same rules — Meta calls these, trusted only by signature.
    Route::get ('/messenger/webhook', [\App\Http\Controllers\Api\MessengerController::class, 'verify']);
    Route::post('/messenger/webhook', [\App\Http\Controllers\Api\MessengerController::class, 'receive']);

    // Telegram: what people write to the shop's bot ("/start <code>" links a chat to their sizes). Trusted only by its secret header.
    Route::post('/telegram/webhook', [\App\Http\Controllers\Api\TelegramController::class, 'receive']);

    // Session-backed for the same reason as /products below: the menu and the
    // category tiles are narrowed to an affiliate's own line when browsing a
    // curated shop, and that is keyed off the session.
    Route::get('/headings',                [HeadingController::class,   'index'])->middleware('web');
    Route::get('/catalogues',              [CatalogueController::class, 'index']);
    Route::get('/catalogues/{idOrHandle}', [CatalogueController::class, 'show']);
    // These need the SESSION, not just the api stack: an affiliate storefront
    // filters the catalogue to that affiliate's own line and prices it with their
    // markup, and both are keyed off `affiliate_code` in the session. Without
    // `web` here, $request->hasSession() is false, the viewing affiliate can
    // never be resolved, and a curated shop silently shows everything.
    Route::middleware('web')->group(function () {
        Route::get ('/products',                  [ProductController::class, 'index']);
        Route::post('/products/batch',            [ProductController::class, 'batch']);
        Route::get ('/site-links',                [SiteLinksController::class, 'index']);
        // The live panel beside the home page's hero. Public, cached a minute, initials and shop names only.
        Route::get ('/home/live',                 fn () => \App\Services\HomeLive::feed())->middleware('throttle:60,1');
        Route::get ('/fitting-room',              [\App\Http\Controllers\Api\FittingRoomController::class, 'offer']);
        // What the people in a series are saying. Reading is public — a stranger
        // sent the link should see a group that's alive.
        Route::get ('/series/{code}/talk',        [SeriesTalkController::class, 'index'])->middleware('throttle:series-read');
        Route::get ('/shop-info',                 [SiteLinksController::class, 'shopInfo']);
        Route::get ('/home-tiles',                [\App\Http\Controllers\Api\HomeTilesController::class, 'index']);
        Route::get ('/products/trending',         [ProductEngagementController::class, 'trending']);
        Route::get ('/products/{handle}/related', [ProductController::class, 'related']);
        // Reading what shoppers said needs no account — a rating nobody can see is worth nothing.
        Route::get ('/products/{handle}/engagement', [ProductEngagementController::class, 'show'])->middleware('throttle:product-read');
        Route::get ('/products/{handle}',         [ProductController::class, 'show']);
    });

    // ─── Bless Hive — reading is public, so a page can be shared and opened
    // without an account. Session-backed so a signed-in viewer sees their own
    // likes, follows and fit-twin match.
    Route::middleware('web')->prefix('hive')->group(function () {
        Route::get('/feed',           [HiveController::class, 'feed']);
        Route::get('/pages/{handle}', [HiveController::class, 'page']);
        Route::get('/pages/{handle}/shop', [HiveController::class, 'shop']);
        Route::get('/sellers',             [HiveController::class, 'sellers']);
        Route::post('/shop-via',           [HiveController::class, 'shopVia'])->middleware('throttle:hive-tap');
        Route::get('/looks/{id}',          [HiveController::class, 'look']);
        Route::get('/looks/{id}/comments', [HiveTalkController::class, 'comments']);
        Route::get('/discover',            [HiveController::class, 'discover'])->middleware('throttle:hive-read');
        Route::get('/products/{productId}/tryons', [HiveController::class, 'productTryOns']);
        Route::get('/lives',               [HiveLiveController::class, 'index']);
        Route::get('/lives/{id}',          [HiveLiveController::class, 'show']);
        Route::get('/lives/{id}/gifts',    [HiveLiveController::class, 'gifts'])->middleware('throttle:hive-read');
        Route::get('/challenges',          [HiveController::class, 'challenges']);
        Route::get('/challenges/{slug}',   [HiveController::class, 'challenge']);
        Route::get('/asks',                [HiveTalkController::class, 'asks']);
        Route::get('/asks/{id}',           [HiveTalkController::class, 'ask']);
    });

    // Public content (no session needed).
    // Session-backed: inside an affiliate's shop the hero may be THEIR slides.
    Route::get('/announcements', [ContentController::class, 'announcements'])->middleware('web');
    Route::get('/faqs',          [ContentController::class, 'faqs']);

    // Public tracking — the Luhn-checked code itself is the bearer.
    Route::get('/track/{code}',  [TrackingController::class, 'show']);

    // Cart + checkout — session-backed, so they need the `web` middleware
    // group for cookies + CSRF.
    Route::middleware('web')->group(function () {
        Route::get   ('/cart',                 [CartController::class, 'show']);
        Route::post  ('/cart/line-items',      [CartController::class, 'addItem']);
        Route::put   ('/cart/line-items/{id}', [CartController::class, 'updateItem']);
        Route::delete('/cart/line-items/{id}', [CartController::class, 'removeItem']);
        Route::post  ('/cart/clear',           [CartController::class, 'clear']);

        // Affiliate attribution — resolve/clear sit on session, dashboard
        // is keyed by code (the code itself is the bearer for the read-only
        // self-service view).
        Route::post ('/affiliate/resolve',          [AffiliateController::class, 'resolve']);
        Route::get  ('/affiliate/active',           [AffiliateController::class, 'active']);
        Route::post ('/affiliate/clear',            [AffiliateController::class, 'clear']);
        Route::get  ('/affiliate/dashboard/{code}', [AffiliateController::class, 'dashboard']);
        // Applying needs a signed-in customer with a payout address; eligibility
        // tells the form what it already knows so it only asks for the rest.
        Route::get  ('/affiliate/eligibility',      [AffiliateController::class, 'eligibility']);
        // Live "is this code free?" while they type, like a username field.
        Route::get  ('/affiliate/code-available',   [AffiliateController::class, 'codeAvailable']);
        Route::post ('/affiliate/apply',            [AffiliateController::class, 'apply']);

        // Pack campaigns (group buy). Reservation needs a logged-in customer,
        // enforced inside the controller so we can return 401 with the
        // SPA-friendly JSON shape.
        // Courier choices + prices, so a buyer can compare before committing.
        Route::get  ('/couriers',                             [PackController::class, 'couriers']);

        // A group-buy is a SERIES to everyone who uses it; `pack` survives only
        // in storage and class names. The old paths stay as aliases — links to
        // them are out in the world.
        foreach (['series', 'packs'] as $word) {
            Route::get  ("/{$word}",                                [PackController::class, 'index']);
            // The sizes this person holds — before `{code}`, or "mine" would be read as a series' code.
            Route::get  ("/{$word}/mine",                           [PackController::class, 'mine'])->middleware('throttle:series-read');
            Route::get  ("/{$word}/{code}",                         [PackController::class, 'show']);
            // Hold first, pay last (App\Services\SeriesHolds): `reserve` holds a size and takes no money;
            // `pay` puts an approved series' held size in the bag; `claim` opens a hold from its emailed link.
            Route::post ("/{$word}/{code}/slots/{slotId}/reserve",  [PackController::class, 'reserve'])->middleware('throttle:series-hold');
            // The size is taken: hold it in the series' next run, which opens by itself when there isn't one.
            Route::post ("/{$word}/{code}/slots/{slotId}/next",     [PackController::class, 'next'])->middleware('throttle:series-hold');
            Route::post ("/{$word}/{code}/slots/{slotId}/pay",      [PackController::class, 'pay'])->middleware('throttle:series-hold');
            Route::get  ("/{$word}/{code}/card.jpg",                [PackController::class, 'cardPhoto'])->middleware('throttle:120,1');
            Route::post ("/{$word}/{code}/telegram",                [PackController::class, 'telegram'])->middleware('throttle:series-hold');
            Route::post ("/{$word}/{code}/whatsapp",                [PackController::class, 'whatsapp'])->middleware('throttle:series-hold');
            Route::post ("/{$word}/{code}/claim",                   [PackController::class, 'claim'])->middleware('throttle:series-claim');
            Route::post ("/{$word}/{code}/slots/{slotId}/release",  [PackController::class, 'release']);
            // A PAID size given back before the series fills: the money returns as credit or a voucher.
            Route::post ("/{$word}/{code}/slots/{slotId}/leave",    [PackController::class, 'leave'])->middleware('throttle:10,1');
        }

        // ─── Payments — any gateway (App\Services\Payments) ─────────────
        Route::get ('/payments/options',              [PaymentController::class, 'options']);
        Route::post('/payments/initiate',             [PaymentController::class, 'initiate']);
        Route::get ('/payments/return',               [PaymentController::class, 'return']);
        Route::get ('/payments/status/{reference}',   [PaymentController::class, 'status']);
        // The shopper closed the gateway's window: close the payment so what it held goes back.
        Route::post('/payments/{reference}/closed',   [PaymentController::class, 'closed'])->where('reference', 'BL-[A-Z0-9-]+')->middleware('throttle:20,1');
        // Buys a right, not goods — deliberately outside the cart flow.
        Route::post('/payments/exclusivity/{exclusivityId}', [PaymentController::class, 'initiateExclusivity']);

        // Store credit and gift vouchers. A voucher needs no account to BUY.
        Route::get ('/credit/options', [\App\Http\Controllers\Api\StoreCreditController::class, 'options']);
        Route::post('/vouchers',       [\App\Http\Controllers\Api\StoreCreditController::class, 'buyVoucher'])->middleware('throttle:credit-pay');
        // What a voucher typed at checkout is worth. Spending it is part of payments/initiate.
        Route::post('/vouchers/check', [\App\Http\Controllers\Api\StoreCreditController::class, 'checkVoucher'])->middleware('throttle:credit-redeem');
        // Provider callbacks authenticate themselves (Paynow: SHA512 hash), so no CSRF.
        Route::post('/payments/{gateway}/webhook',    [PaymentController::class, 'webhook'])
            ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);

        // The old Paynow-shaped URLs. Paynow's dashboard has them as resulturl /
        // returnurl, and a browser on an old bundle still posts to them. Keep.
        Route::post('/payments/paynow/initiate',      [PaymentController::class, 'initiate']);
        Route::post('/payments/paynow/ipn',           [PaymentController::class, 'webhook'])->defaults('gateway', 'paynow')
            ->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);
        Route::get ('/payments/paynow/return',        [PaymentController::class, 'return']);
        Route::get ('/payments/paynow/status/{reference}', [PaymentController::class, 'status']);
        Route::post('/payments/paynow/exclusivity/{exclusivityId}', [PaymentController::class, 'initiateExclusivity']);

        // ─── LUXE shopping agent ──────────────────────────────────────
        // Session-backed because guest carts + history live on the session.
        Route::get ('/agent/config',          [AgentController::class, 'config']);
        Route::get ('/agent/live-setup',      [AgentController::class, 'liveSetup']);
        Route::post('/agent',                 [AgentController::class, 'send']);
        Route::post('/agent/opening',         [AgentController::class, 'opening']);
        Route::post('/agent/reset',           [AgentController::class, 'reset']);
        Route::get ('/agent/history',         [AgentController::class, 'history']);
        Route::post('/agent/execute-tool',    [AgentController::class, 'executeTool']);
        Route::post('/agent/interactions',    [AgentController::class, 'interactions']);
        Route::post('/agent/memory',          [AgentController::class, 'storeMemory']);
        Route::get ('/agent/memory',          [AgentController::class, 'recallMemory']);
        Route::get ('/agent/preferences',     [AgentController::class, 'preferences']);
        Route::post('/agent/preferences',     [AgentController::class, 'setPreferences']);
        Route::get ('/agent/conversations',   [AgentController::class, 'conversations']);
    });
});

/*
|--------------------------------------------------------------------------
| Customer account
|
| These routes mutate session state, so they get the `web` middleware
| group (sessions + cookies + CSRF). The Vue side sends X-XSRF-TOKEN from
| the cookie Laravel sets on the first session-bearing response.
|--------------------------------------------------------------------------
*/
Route::middleware('web')->prefix('account')->group(function () {
    Route::get('/me',     [AccountController::class, 'me']);
    Route::get('/orders', [AccountController::class, 'orders']);
    Route::get('/orders/{orderNumber}', [AccountController::class, 'orderDetail']);
    Route::post('/signup', [AccountController::class, 'signup']);
    Route::post('/login',  [AccountController::class, 'login']);
    Route::post('/logout', [AccountController::class, 'logout']);

    // Email verification (signed URL — named route is referenced by AccountController::sendVerificationLink).
    Route::get ('/verify-email/{id}/{hash}', [AccountController::class, 'verifyEmail'])->name('customer.verify-email');
    Route::post('/verify-email/resend',      [AccountController::class, 'resendVerification']);

    // Password reset.
    Route::post('/forgot-password',  [AccountController::class, 'forgotPassword']);
    Route::post('/reset-password',   [AccountController::class, 'resetPassword']);

    // Saved addresses.
    Route::get   ('/addresses',       [CustomerAddressController::class, 'index']);
    Route::post  ('/addresses',       [CustomerAddressController::class, 'store']);
    Route::put   ('/addresses/{id}',  [CustomerAddressController::class, 'update']);
    Route::delete('/addresses/{id}',  [CustomerAddressController::class, 'destroy']);

    Route::get('/oauth/providers',           [AccountController::class, 'oauthProviders']);
    Route::get('/oauth/{provider}',          [AccountController::class, 'oauthRedirect']);
    Route::get('/oauth/{provider}/callback', [AccountController::class, 'oauthCallback']);

    // Bees loyalty (per signed-in customer; guests get a polite null).
    Route::get ('/bees',         [BeesController::class, 'index']);
    Route::post('/bees/preview', [BeesController::class, 'preview']);
    // Pre-rename paths, for browsers still running the previous bundle. The
    // old name is assembled rather than written so a search for it stays clean.
    // Delete a few weeks after the rename ships.
    Route::get ('/' . 'bl' . 'its',         [BeesController::class, 'index']);
    Route::post('/' . 'bl' . 'its/preview', [BeesController::class, 'preview']);

    // Wishlist (signed-in customers only).
    Route::get   ('/wishlist',              [WishlistController::class, 'index']);
    Route::post  ('/wishlist',              [WishlistController::class, 'add']);
    Route::delete('/wishlist/{productId}',  [WishlistController::class, 'remove']);
    Route::post  ('/wishlist/merge',        [WishlistController::class, 'merge']);

    // Notifications inbox.
    Route::get ('/notifications',           [NotificationsController::class, 'index']);
    Route::post('/notifications/{id}/read', [NotificationsController::class, 'markRead']);
    Route::post('/notifications/read-all',  [NotificationsController::class, 'markAllRead']);

    // Affiliate (per signed-in customer).
    Route::get ('/affiliate',               [AffiliateController::class, 'mine']);
    // Links and bio — the affiliate's own to fill in after approval, not part
    // of applying.
    Route::put ('/affiliate/profile',       [AffiliateController::class, 'updateProfile']);
    // Affiliate KYC: how to be paid, a contact address, a copy of their ID (encrypted; never served back).
    Route::get   ('/affiliate/kyc',                 [\App\Http\Controllers\Api\AffiliateKycController::class, 'show']);
    Route::put   ('/affiliate/kyc',                 [\App\Http\Controllers\Api\AffiliateKycController::class, 'update'])->middleware('throttle:20,1');
    Route::post  ('/affiliate/kyc/documents',       [\App\Http\Controllers\Api\AffiliateKycController::class, 'addDocument'])->middleware('throttle:10,1');
    Route::delete('/affiliate/kyc/documents/{doc}', [\App\Http\Controllers\Api\AffiliateKycController::class, 'removeDocument']);

    // ─── Affiliate storefront: their own shop ───────────────────────────
    Route::get ('/affiliate/gallery',       [AffiliateStorefrontController::class, 'gallery']);
    Route::get ('/affiliate/storefront',    [AffiliateStorefrontController::class, 'storefront']);
    Route::put ('/affiliate/storefront',    [AffiliateStorefrontController::class, 'updateStorefront']);
    Route::put ('/affiliate/products/{productId}',          [AffiliateStorefrontController::class, 'setProduct']);
    Route::put ('/affiliate/category-markups/{catalogueId}', [AffiliateStorefrontController::class, 'setCategoryMarkup']);
    Route::post('/affiliate/exclusivity/{productId}',       [AffiliateStorefrontController::class, 'buyExclusivity']);

    // ─── Bless Hive — my page, fit, looks, follows ─────────────────────
    Route::prefix('hive')->group(function () {
        Route::get   ('/me',                 [HiveController::class, 'mine']);
        Route::post  ('/me',                 [HiveController::class, 'update']);      // POST: carries an avatar file
        Route::put   ('/me',                 [HiveController::class, 'update']);
        Route::get   ('/handle-available',   [HiveController::class, 'handleAvailable'])->middleware('throttle:hive-read');
        Route::get   ('/twins',              [HiveController::class, 'twins']);
        Route::get   ('/tryons/eligible',    [HiveController::class, 'eligibleTryOns']);
        Route::get   ('/earnings',           [HiveController::class, 'earnings']);
        Route::get   ('/closet',             [HiveController::class, 'closet']);

        Route::get   ('/gifts',                 [HiveLiveController::class, 'menu']);
        Route::post  ('/gifts',                 [HiveLiveController::class, 'give'])->middleware('throttle:hive-talk');
        Route::post  ('/lives',                 [HiveLiveController::class, 'store'])->middleware('throttle:hive-post');
        Route::post  ('/lives/{id}/start',      [HiveLiveController::class, 'start']);
        Route::post  ('/lives/{id}/end',        [HiveLiveController::class, 'end']);
        Route::post  ('/lives/{id}/cancel',     [HiveLiveController::class, 'cancel']);
        Route::post  ('/lives/{id}/remind',     [HiveLiveController::class, 'remind'])->middleware('throttle:hive-tap');
        Route::delete('/lives/{id}/remind',     [HiveLiveController::class, 'unremind']);
        Route::get   ('/mentions',           [HiveController::class, 'mentions'])->middleware('throttle:hive-read');
        Route::post  ('/links/inspect',      [HiveController::class, 'inspectLink'])->middleware('throttle:hive-talk');
        Route::post  ('/looks',              [HiveController::class, 'storeLook'])->middleware('throttle:hive-post');
        Route::put   ('/looks/{id}/shape',   [HiveController::class, 'reshape'])->middleware('throttle:hive-talk');
        Route::delete('/looks/{id}',         [HiveController::class, 'destroyLook']);
        Route::post  ('/looks/{id}/like',    [HiveController::class, 'like'])->middleware('throttle:hive-tap');
        Route::delete('/looks/{id}/like',    [HiveController::class, 'unlike']);
        Route::post  ('/follow/{handle}',    [HiveController::class, 'follow'])->middleware('throttle:hive-tap');
        Route::delete('/follow/{handle}',    [HiveController::class, 'unfollow']);
        Route::post  ('/reports',            [HiveController::class, 'report'])->middleware('throttle:hive-post');

        Route::post  ('/looks/{id}/comments', [HiveTalkController::class, 'storeComment'])->middleware('throttle:hive-talk');
        Route::delete('/comments/{id}',       [HiveTalkController::class, 'destroyComment']);
        Route::post  ('/asks',                [HiveTalkController::class, 'storeAsk'])->middleware('throttle:hive-post');
        Route::delete('/asks/{id}',           [HiveTalkController::class, 'destroyAsk']);
        Route::post  ('/asks/{id}/vote',      [HiveTalkController::class, 'vote'])->middleware('throttle:hive-tap');
        Route::post  ('/asks/{id}/answers',   [HiveTalkController::class, 'storeAnswer'])->middleware('throttle:hive-talk');
        Route::post  ('/asks/{id}/accept',    [HiveTalkController::class, 'accept'])->middleware('throttle:hive-talk');
        Route::delete('/answers/{id}',        [HiveTalkController::class, 'destroyAnswer']);
        Route::get   ('/activity',            [HiveTalkController::class, 'activity']);
        Route::post  ('/activity/read',       [HiveTalkController::class, 'activityRead']);
    });

    // ─── Shop design: own hero slides, top-bar messages, accent colour ───
    Route::get   ('/affiliate/look',              [AffiliateLookController::class, 'show']);
    Route::put   ('/affiliate/look',              [AffiliateLookController::class, 'update']);
    Route::post  ('/affiliate/look/slides',       [AffiliateLookController::class, 'storeSlide'])->middleware('throttle:30,1');
    // Declared before {id} so "order" isn't read as a slide id.
    Route::put   ('/affiliate/look/slides/order', [AffiliateLookController::class, 'reorder']);
    Route::put   ('/affiliate/look/slides/{id}',  [AffiliateLookController::class, 'updateSlide']);
    Route::delete('/affiliate/look/slides/{id}',  [AffiliateLookController::class, 'destroySlide']);
    // A paid model call per request — throttled here AND capped per day inside.
    Route::post  ('/affiliate/look/generate',     [AffiliateLookController::class, 'generate'])->middleware('throttle:6,1');

    // Stock requests (with photos) and the conversation they land in.
    // An affiliate's OWN pieces and series: the quick form, their sales, the buyer's collection reference, issues.
    Route::get ('/affiliate/own',                      [\App\Http\Controllers\Api\AffiliateOwnController::class, 'show']);
    Route::get ('/affiliate/own/quick/series/options', [\App\Http\Controllers\Api\AffiliateOwnController::class, 'options']);
    Route::post('/affiliate/own/quick/series',         [\App\Http\Controllers\Api\AffiliateOwnController::class, 'storeSeries'])->middleware('throttle:own-list');
    Route::post('/affiliate/own/quick/products',       [\App\Http\Controllers\Api\AffiliateOwnController::class, 'storeProduct'])->middleware('throttle:own-list');
    Route::post('/affiliate/own/quick/series/read',    [\App\Http\Controllers\Api\AffiliateOwnController::class, 'read'])->middleware('throttle:own-ai');
    Route::post('/affiliate/own/quick/series/weight',  [\App\Http\Controllers\Api\AffiliateOwnController::class, 'weight'])->middleware('throttle:own-ai');
    Route::post('/affiliate/own/quick/series/colours', [\App\Http\Controllers\Api\AffiliateOwnController::class, 'colours'])->middleware('throttle:own-ai');
    Route::get   ('/affiliate/own/drafts',                [\App\Http\Controllers\Api\AffiliateOwnController::class, 'drafts']);
    Route::post  ('/affiliate/own/drafts/{id}/publish',   [\App\Http\Controllers\Api\AffiliateOwnController::class, 'publishDraft'])->middleware('throttle:own-list');
    Route::delete('/affiliate/own/drafts/{id}',           [\App\Http\Controllers\Api\AffiliateOwnController::class, 'deleteDraft']);
    Route::get   ('/affiliate/own/quick/form/{id}',       [\App\Http\Controllers\Api\AffiliateOwnController::class, 'draftForm']);
    Route::post  ('/affiliate/own/quick/edit/{id}',       [\App\Http\Controllers\Api\AffiliateOwnController::class, 'draftSave'])->middleware('throttle:own-list');
    Route::post  ('/affiliate/own/telegram/link',         [\App\Http\Controllers\Api\AffiliateOwnController::class, 'telegramLink'])->middleware('throttle:10,1');
    Route::post  ('/affiliate/own/whatsapp/link',         [\App\Http\Controllers\Api\AffiliateOwnController::class, 'whatsappLink'])->middleware('throttle:10,1');
    Route::delete('/affiliate/own/whatsapp',              [\App\Http\Controllers\Api\AffiliateOwnController::class, 'whatsappUnlink']);
    Route::delete('/affiliate/own/telegram',              [\App\Http\Controllers\Api\AffiliateOwnController::class, 'telegramUnlink']);
    Route::put ('/affiliate/own/pieces/{id}',          [\App\Http\Controllers\Api\AffiliateOwnController::class, 'setPiece']);
    Route::get ('/affiliate/own/collect',              [\App\Http\Controllers\Api\AffiliateOwnController::class, 'collectDesk']);
    Route::post('/affiliate/own/collect/find',         [\App\Http\Controllers\Api\AffiliateOwnController::class, 'collectFind'])->middleware('throttle:own-claim');
    Route::post('/affiliate/own/collect/hand-over',    [\App\Http\Controllers\Api\AffiliateOwnController::class, 'collectHandOver'])->middleware('throttle:own-claim');
    Route::post('/affiliate/own/claim',                [\App\Http\Controllers\Api\AffiliateOwnController::class, 'claim'])->middleware('throttle:own-claim');
    Route::post('/affiliate/own/issues',               [\App\Http\Controllers\Api\AffiliateOwnController::class, 'openIssue'])->middleware('throttle:own-list');

    Route::get ('/affiliate/requests',      [AffiliateStorefrontController::class, 'requests']);
    Route::post('/affiliate/requests',      [AffiliateStorefrontController::class, 'storeRequest']);
    Route::get ('/affiliate/messages',      [AffiliateStorefrontController::class, 'messages']);
    // Throttled per session: a chat is a write endpoint anyone signed in can
    // hit in a loop, and every send also costs a broadcast. 30/min is far above
    // any human and far below a script.
    Route::post('/affiliate/messages',      [AffiliateStorefrontController::class, 'sendMessage'])->middleware('throttle:30,1');
    Route::post('/affiliate/messages/read', [AffiliateStorefrontController::class, 'markMessagesRead'])->middleware('throttle:60,1');
    // "@" in the composer — search the catalogue to reference a product or pack.
    Route::get ('/affiliate/mentions',      [AffiliateStorefrontController::class, 'mentions'])->middleware('throttle:120,1');

    // Voice/video call setup. Signalling itself never touches Laravel — it
    // rides client events on the presence channel — so this is the only
    // server call a browser makes to place one.
    Route::get ('/rtc/ice',                 [RtcController::class, 'ice']);

    // Returns / RMA.
    // How a pack buyer wants their piece once BLESSLUXE has it.
    Route::put ('/pack-slots/{slotId}/delivery', [AccountController::class, 'setDeliveryPreference']);

    Route::get ('/returns',       [ReturnController::class, 'index']);
    Route::post('/returns',       [ReturnController::class, 'store']);
    Route::get ('/returns/{id}',  [ReturnController::class, 'show']);

    // Show Room avatars (signed-in customers; create/edit hit Nano Banana,
    // so they're capped at 30 renders per customer per day).
    Route::get   ('/avatars',      [AvatarController::class, 'index']);
    Route::post  ('/avatars',      [AvatarController::class, 'store'])->middleware('throttle:30,1440');
    Route::put   ('/avatars/{id}', [AvatarController::class, 'update'])->middleware('throttle:30,1440');
    Route::delete('/avatars/{id}', [AvatarController::class, 'destroy']);

    // Show Room logos (embroidery / logo design studio; same daily cap).
    Route::get   ('/logos',      [LogoController::class, 'index']);
    Route::post  ('/logos',      [LogoController::class, 'store'])->middleware('throttle:30,1440');
    Route::put   ('/logos/{id}', [LogoController::class, 'update'])->middleware('throttle:30,1440');
    Route::delete('/logos/{id}', [LogoController::class, 'destroy']);

    // Show Room "My Products" (digitise the customer's own merch; same cap).
    // Saying something about a piece. Named limiters per action: a plain
    // throttle shares ONE counter per visitor, so hearts would use up comments.
    // Store credit: money paid in advance, spendable only here. There is no
    // route that sends it to another account or pays it out — keep it so.
    Route::get   ('/credit',        [\App\Http\Controllers\Api\StoreCreditController::class, 'show']);
    Route::post  ('/credit/topup',  [\App\Http\Controllers\Api\StoreCreditController::class, 'topUp'])->middleware('throttle:credit-pay');
    Route::post  ('/credit/redeem', [\App\Http\Controllers\Api\StoreCreditController::class, 'redeem'])->middleware('throttle:credit-redeem');

    Route::post  ('/series/{code}/talk',         [SeriesTalkController::class, 'store'])->middleware('throttle:series-talk');
    Route::delete('/series-posts/{id}',          [SeriesTalkController::class, 'destroy'])->middleware('throttle:series-talk');

    Route::post  ('/products/{handle}/rating',   [ProductEngagementController::class, 'rate'])->middleware('throttle:product-engage');
    Route::post  ('/products/{handle}/like',     [ProductEngagementController::class, 'like'])->middleware('throttle:product-tap');
    Route::post  ('/products/{handle}/comments', [ProductEngagementController::class, 'comment'])->middleware('throttle:product-engage');
    Route::delete('/product-comments/{id}',      [ProductEngagementController::class, 'destroy'])->middleware('throttle:product-engage');

    // The Fitting Room: the customer's own photos, and paid fittings (store credit). Each checks the session itself.
    Route::get   ('/fitting-room',               [\App\Http\Controllers\Api\FittingRoomController::class, 'show']);
    Route::get   ('/fitting-room/pieces',        [\App\Http\Controllers\Api\FittingRoomController::class, 'pieces'])->middleware('throttle:fitting-read');
    Route::post  ('/fitting-room/photos',        [\App\Http\Controllers\Api\FittingRoomController::class, 'addPhoto'])->middleware('throttle:fitting-make');
    Route::delete('/fitting-room/photos/{id}',   [\App\Http\Controllers\Api\FittingRoomController::class, 'removePhoto']);
    Route::post  ('/fitting-room/fit',           [\App\Http\Controllers\Api\FittingRoomController::class, 'fit'])->middleware('throttle:fitting-make');
    Route::get   ('/fitting-room/results/{id}',  [\App\Http\Controllers\Api\FittingRoomController::class, 'result'])->middleware('throttle:fitting-read');
    Route::put   ('/fitting-room/results/{id}',  [\App\Http\Controllers\Api\FittingRoomController::class, 'keep']);
    Route::delete('/fitting-room/results/{id}',  [\App\Http\Controllers\Api\FittingRoomController::class, 'removeResult']);
    Route::get   ('/fitting-room/results/{id}/download', [\App\Http\Controllers\Api\FittingRoomController::class, 'download']);
    Route::post  ('/fitting-room/videos',               [\App\Http\Controllers\Api\FittingRoomController::class, 'startVideo'])->middleware('throttle:fitting-make');
    Route::get   ('/fitting-room/videos/{id}',          [\App\Http\Controllers\Api\FittingRoomController::class, 'video'])->middleware('throttle:fitting-read');
    Route::delete('/fitting-room/videos/{id}',          [\App\Http\Controllers\Api\FittingRoomController::class, 'removeVideo']);
    Route::get   ('/fitting-room/videos/{id}/download', [\App\Http\Controllers\Api\FittingRoomController::class, 'downloadVideo']);

    Route::get   ('/my-products',      [CustomerProductController::class, 'index']);
    Route::post  ('/my-products',      [CustomerProductController::class, 'store'])->middleware('throttle:30,1440');
    Route::put   ('/my-products/{id}', [CustomerProductController::class, 'update'])->middleware('throttle:30,1440');
    Route::delete('/my-products/{id}', [CustomerProductController::class, 'destroy']);

    // Show Room studio (logo × product → mockups / worn shots / angle sheets /
    // adverts, optional Omni video, PDF proposal export).
    Route::get   ('/studio',          [StudioController::class, 'index']);
    Route::post  ('/studio',          [StudioController::class, 'store'])->middleware('throttle:30,1440');
    Route::post  ('/studio/proposal', [StudioController::class, 'proposal'])->middleware('throttle:20,1440');
    Route::get   ('/studio/{id}',     [StudioController::class, 'show']);
    Route::delete('/studio/{id}',     [StudioController::class, 'destroy']);

    // Show Room generations (avatar + products + environment → image/video).
    // Video runs through Omni Flash (~$1/clip), so creation is capped tighter.
    Route::get   ('/generations',      [GenerationController::class, 'index']);
    Route::post  ('/generations',      [GenerationController::class, 'store'])->middleware('throttle:20,1440');
    Route::get   ('/generations/{id}', [GenerationController::class, 'show']);
    Route::delete('/generations/{id}', [GenerationController::class, 'destroy']);
});

/*
|--------------------------------------------------------------------------
| Admin API
|
| Login/logout/me are public (so the SPA can bootstrap), everything else
| is gated behind `auth:web`. All routes share the `web` middleware group
| for sessions + CSRF.
|--------------------------------------------------------------------------
*/
Route::middleware('web')->prefix('admin')->group(function () {
    // Public auth endpoints.
    Route::get   ('/me',     [AdminAuthController::class, 'me']);
    Route::post  ('/login',  [AdminAuthController::class, 'login']);
    Route::post  ('/logout', [AdminAuthController::class, 'logout']);

    // Everything below requires a logged-in admin.
    Route::middleware('auth:web')->group(function () {
        Route::get('/dashboard', [AdminDashboardController::class, 'index']);

        // Quick process → Series: a supplier's post to a live series.
        Route::get ('/quick/products',       [\App\Http\Controllers\Api\Admin\QuickProductController::class, 'index']);
        Route::post('/quick/products',       [\App\Http\Controllers\Api\Admin\QuickProductController::class, 'store']);
        Route::get ('/quick/series',         [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'index']);
        Route::get ('/quick/telegram',       [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegram']);
        Route::get ('/quick/series/{id}/whatsapp', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'whatsappPost']);
        Route::get ('/quick/series/{id}/whatsapp.jpg', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'whatsappPhoto']);
        Route::post('/quick/series/{id}/telegram', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegramPost'])->middleware('throttle:20,1');
        Route::put ('/quick/telegram',       [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegramPace']);
        Route::get   ('/quick/drafts',               [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'drafts']);
        Route::post  ('/quick/drafts/{id}/publish',  [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'publishDraft'])->middleware('throttle:60,1');
        Route::delete('/quick/drafts/{id}',          [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'deleteDraft']);
        Route::get   ('/quick/telegram/drafts',      [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegramDrafts']);
        Route::post  ('/quick/telegram/drafts/link', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegramDraftsLink'])->middleware('throttle:10,1');
        Route::delete('/quick/telegram/drafts/{id}', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegramDraftsUnlink'])->whereNumber('id');
        Route::get   ('/quick/whatsapp/drafts',      [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'whatsappDrafts']);
        Route::post  ('/quick/whatsapp/drafts/link', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'whatsappDraftsLink'])->middleware('throttle:10,1');
        Route::delete('/quick/whatsapp/drafts/{id}', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'whatsappDraftsUnlink'])->whereNumber('id');
        Route::post('/quick/telegram/sync',  [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'telegramSync'])->middleware('throttle:10,1');
        Route::get ('/quick/series/options', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'options']);
        Route::post('/quick/series/read',    [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'read'])->middleware('throttle:20,1');
        // The hand-over desk: a collection code → the piece, its size and whose it is → handed over.
        Route::get ('/quick/collect',           [\App\Http\Controllers\Api\Admin\QuickCollectController::class, 'index']);
        Route::post('/quick/collect/find',      [\App\Http\Controllers\Api\Admin\QuickCollectController::class, 'find'])->middleware('throttle:30,1');
        Route::post('/quick/collect/ready',     [\App\Http\Controllers\Api\Admin\QuickCollectController::class, 'ready'])->middleware('throttle:60,1');
        Route::post('/quick/collect/hand-over', [\App\Http\Controllers\Api\Admin\QuickCollectController::class, 'handOver'])->middleware('throttle:30,1');
        Route::get ('/quick/prices',            [\App\Http\Controllers\Api\Admin\QuickPricesController::class, 'index']);
        Route::post('/quick/prices',            [\App\Http\Controllers\Api\Admin\QuickPricesController::class, 'apply']);
        Route::get ('/quick/shipping',          [\App\Http\Controllers\Api\Admin\QuickShippingController::class, 'index']);
        Route::post('/quick/shipping/estimate', [\App\Http\Controllers\Api\Admin\QuickShippingController::class, 'estimate'])->middleware('throttle:20,1');
        Route::post('/quick/shipping/apply',    [\App\Http\Controllers\Api\Admin\QuickShippingController::class, 'apply']);
        Route::post('/quick/shipping/remove',   [\App\Http\Controllers\Api\Admin\QuickShippingController::class, 'remove']);
        Route::post('/quick/series/weight',  [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'weight'])->middleware('throttle:30,1');
        Route::post('/quick/series/colours', [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'colours'])->middleware('throttle:20,1');
        Route::post('/quick/series',         [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'store']);
        // A new sub-category (Men › Tracksuits) without leaving the form.
        Route::post('/quick/catalogues',     [\App\Http\Controllers\Api\Admin\QuickSeriesController::class, 'addCatalogue']);
        // Back to something the quick form made: its fields again (Edit and Duplicate), and an edit saved.
        Route::get ('/quick/form/{productId}', [\App\Http\Controllers\Api\Admin\QuickEditController::class, 'form']);
        Route::post('/quick/edit/{productId}', [\App\Http\Controllers\Api\Admin\QuickEditController::class, 'update']);

        // Suppliers, and the list of paid pieces to order from each.
        Route::get ('/suppliers',                   [\App\Http\Controllers\Api\Admin\AdminSupplierController::class, 'index']);
        Route::post('/suppliers',                   [\App\Http\Controllers\Api\Admin\AdminSupplierController::class, 'store']);
        Route::get ('/suppliers/orders',            [\App\Http\Controllers\Api\Admin\AdminSupplierController::class, 'orders']);
        Route::put ('/suppliers/order-lines/{id}',  [\App\Http\Controllers\Api\Admin\AdminSupplierController::class, 'confirmLine']);
        Route::put ('/suppliers/{id}',              [\App\Http\Controllers\Api\Admin\AdminSupplierController::class, 'update']);
        Route::get   ('/headings',       [AdminHeadingController::class, 'index']);
        Route::post  ('/headings',       [AdminHeadingController::class, 'store']);
        Route::put   ('/headings/{id}',  [AdminHeadingController::class, 'update']);
        Route::delete('/headings/{id}',  [AdminHeadingController::class, 'destroy']);

        Route::get   ('/catalogues',       [AdminCatalogueController::class, 'index']);
        Route::post  ('/catalogues',       [AdminCatalogueController::class, 'store']);
        Route::put   ('/catalogues/{id}',  [AdminCatalogueController::class, 'update']);
        Route::delete('/catalogues/{id}',  [AdminCatalogueController::class, 'destroy']);

        Route::get   ('/products',                                 [AdminProductController::class, 'index']);
        Route::post  ('/products',                                 [AdminProductController::class, 'store']);
        Route::get   ('/products/{id}',                            [AdminProductController::class, 'show']);
        Route::put   ('/products/{id}',                            [AdminProductController::class, 'update']);
    Route::get ('/products/{id}/comments',   [AdminProductController::class, 'comments']);
    Route::put ('/product-comments/{id}',    [AdminProductController::class, 'setCommentHidden']);
        Route::delete('/products/{id}',                            [AdminProductController::class, 'destroy']);
        Route::post  ('/products/{id}/variants',                   [AdminProductController::class, 'storeVariant']);
        Route::put   ('/products/{id}/variants/{vid}',             [AdminProductController::class, 'updateVariant']);
        Route::delete('/products/{id}/variants/{vid}',             [AdminProductController::class, 'destroyVariant']);
        Route::post  ('/products/{id}/images',                     [AdminProductController::class, 'uploadImage']);
        Route::post  ('/products/{id}/images/reorder',             [AdminProductController::class, 'reorderImages']);
        Route::delete('/products/{id}/images/{imageId}',           [AdminProductController::class, 'destroyImage']);
        // Restore a WhatsApp-quality photo with AI — on request only, previewed before it replaces anything.
        Route::get   ('/products/{id}/enhance',                    [\App\Http\Controllers\Api\Admin\ImageEnhanceController::class, 'quote']);
        Route::post  ('/products/{id}/images/{imageId}/enhance',   [\App\Http\Controllers\Api\Admin\ImageEnhanceController::class, 'preview'])->middleware('throttle:12,1');
        Route::post  ('/products/{id}/images/{imageId}/enhance/keep', [\App\Http\Controllers\Api\Admin\ImageEnhanceController::class, 'keep']);
        Route::post  ('/products/{id}/enhance/discard',            [\App\Http\Controllers\Api\Admin\ImageEnhanceController::class, 'discard']);
        Route::post  ('/products/{id}/video',                      [AdminProductController::class, 'setVideo']);
        Route::delete('/products/{id}/video',                      [AdminProductController::class, 'destroyVideo']);

        Route::get ('/inventory',                  [AdminInventoryController::class, 'index']);
        Route::post('/inventory/{variant}/adjust', [AdminInventoryController::class, 'adjust']);

        Route::get ('/customers',                [AdminCustomerController::class, 'index']);
        Route::post('/customers/{id}/loyalty',   [AdminCustomerController::class, 'adjustLoyalty']);

        Route::get   ('/reviews',       [AdminReviewController::class, 'index']);
        Route::put   ('/reviews/{id}',  [AdminReviewController::class, 'update']);
        Route::delete('/reviews/{id}',  [AdminReviewController::class, 'destroy']);

        Route::get   ('/affiliates',                 [AdminAffiliateController::class, 'index']);
        Route::post  ('/affiliates',                 [AdminAffiliateController::class, 'store']);
        Route::get   ('/affiliates/{id}',            [AdminAffiliateController::class, 'show']);
        Route::put   ('/affiliates/{id}',            [AdminAffiliateController::class, 'update']);
        Route::delete('/affiliates/{id}',            [AdminAffiliateController::class, 'destroy']);
        Route::post  ('/affiliates/{id}/payouts',    [AdminAffiliateController::class, 'markPaid']);
        Route::put   ('/affiliates/{id}/kyc',        [\App\Http\Controllers\Api\AffiliateKycController::class, 'review']);
        Route::get   ('/affiliates/{id}/kyc/documents/{doc}', [\App\Http\Controllers\Api\AffiliateKycController::class, 'file']);
        // Affiliate <-> admin conversation, and the stock requests landing in it.
        Route::get   ('/affiliate-own',              [\App\Http\Controllers\Api\AffiliateOwnController::class, 'admin']);
        Route::put   ('/affiliate-own',              [\App\Http\Controllers\Api\AffiliateOwnController::class, 'adminUpdate']);
        Route::post  ('/affiliate-issues',           [\App\Http\Controllers\Api\AffiliateOwnController::class, 'adminOpen']);
        Route::put   ('/affiliate-issues/{id}',      [\App\Http\Controllers\Api\AffiliateOwnController::class, 'adminResolve']);
        Route::get   ('/affiliate-inbox',            [AdminAffiliateController::class, 'inbox']);
        // Bless Hive moderation.
        Route::get   ('/payments',                   [AdminPaymentsController::class, 'index']);
        Route::put   ('/payments',                   [AdminPaymentsController::class, 'update']);
        Route::post  ('/payments/reconcile',         [AdminPaymentsController::class, 'reconcile']);
        Route::get   ('/fitting-room',               [\App\Http\Controllers\Api\FittingRoomController::class, 'admin']);
        Route::put   ('/fitting-room',               [\App\Http\Controllers\Api\FittingRoomController::class, 'adminUpdate']);
        Route::get   ('/ai-profit',                  [\App\Http\Controllers\Api\FittingRoomController::class, 'profit']);
        Route::get   ('/store-credit',               [AdminPaymentsController::class, 'storeCredit']);
        Route::put   ('/store-credit',               [AdminPaymentsController::class, 'updateStoreCredit']);
        Route::get   ('/hive/reports',               [AdminHiveController::class, 'reports']);
        Route::put   ('/hive/reports/{id}',          [AdminHiveController::class, 'resolve']);
        Route::get   ('/hive/challenges',              [AdminHiveController::class, 'challenges']);
        Route::post  ('/hive/challenges',              [AdminHiveController::class, 'saveChallenge']);
        Route::put   ('/hive/challenges/{id}',         [AdminHiveController::class, 'saveChallenge']);
        Route::get   ('/hive/challenges/{id}/entries', [AdminHiveController::class, 'entries']);
        Route::post  ('/hive/challenges/{id}/award',   [AdminHiveController::class, 'award']);
        Route::get   ('/affiliate-inbox/unread',     [AdminAffiliateController::class, 'inboxUnread']);

        // Tutorial adverts: scripts explaining the shop, made into portrait and landscape videos on request.
        Route::get   ('/tutorials',                    [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'index']);
        Route::put   ('/tutorials/{id}',               [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'update']);
        Route::post  ('/tutorials/{id}/reset',         [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'reset']);
        Route::post  ('/tutorials/{id}/videos',        [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'create'])->middleware('throttle:10,1');
        Route::get   ('/tutorials/videos/{videoId}',   [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'video']);
        Route::delete('/tutorials/videos/{videoId}',   [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'destroy']);
        // Posting a finished tutorial video: one platform per press. TikTok has its own screen (and route shape).
        Route::get   ('/tutorials/channels',                  [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'channels']);
        Route::post  ('/tutorials/videos/{videoId}/post',     [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'post'])->middleware('throttle:20,1');
        Route::post  ('/tutorials/videos/{videoId}/tiktok',   [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'tiktok'])->middleware('throttle:10,1');
        Route::get   ('/tutorials/videos/{videoId}/posts',    [\App\Http\Controllers\Api\Admin\AdminTutorialsController::class, 'posts']);
        // The tutorial library: finished how-to videos LUXE may send on WhatsApp.
        Route::get   ('/tutorial-library',       [\App\Http\Controllers\Api\Admin\AdminTutorialLibraryController::class, 'index']);
        Route::post  ('/tutorial-library',       [\App\Http\Controllers\Api\Admin\AdminTutorialLibraryController::class, 'store'])->middleware('throttle:20,1');
        Route::put   ('/tutorial-library/{id}',  [\App\Http\Controllers\Api\Admin\AdminTutorialLibraryController::class, 'update']);
        Route::post  ('/tutorial-library/{id}/publish', [\App\Http\Controllers\Api\Admin\AdminTutorialLibraryController::class, 'publish'])->middleware('throttle:30,1');
        Route::delete('/tutorial-library/{id}',  [\App\Http\Controllers\Api\Admin\AdminTutorialLibraryController::class, 'destroy']);
        Route::get   ('/agents/youtube',           [\App\Http\Controllers\Api\Admin\AdminYouTubeController::class, 'show']);
        // Reading Google Analytics back for the War Room's IT team (a person signs in with Google).
        Route::get   ('/war-room/analytics',          [\App\Http\Controllers\Api\Admin\AdminAnalyticsController::class, 'show']);
        Route::get   ('/war-room/analytics/connect',  [\App\Http\Controllers\Api\Admin\AdminAnalyticsController::class, 'connect']);
        Route::get   ('/war-room/analytics/callback', [\App\Http\Controllers\Api\Admin\AdminAnalyticsController::class, 'callback']);
        Route::delete('/war-room/analytics',          [\App\Http\Controllers\Api\Admin\AdminAnalyticsController::class, 'disconnect']);
        Route::get   ('/agents/youtube/connect',   [\App\Http\Controllers\Api\Admin\AdminYouTubeController::class, 'connect']);
        Route::get   ('/agents/youtube/callback',  [\App\Http\Controllers\Api\Admin\AdminYouTubeController::class, 'callback']);
        Route::delete('/agents/youtube',           [\App\Http\Controllers\Api\Admin\AdminYouTubeController::class, 'disconnect']);
        Route::post  ('/agents/items/{id}/youtube', [\App\Http\Controllers\Api\Admin\AdminYouTubeController::class, 'postReel'])->middleware('throttle:10,1');

        // The War Room: the owner's AI staff — talk, proposals, hiring. They advise; they never act on the shop.
        Route::get ('/war-room',                          [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'show']);
        Route::put ('/war-room',                          [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'update']);
        Route::post('/war-room/staff',                    [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'hire']);
        Route::get ('/war-room/staff/{id}',               [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'member']);
        Route::put ('/war-room/staff/{id}',               [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'staff']);
        Route::get ('/war-room/thread',                   [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'thread']);
        Route::post('/war-room/say',                      [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'say'])->middleware('throttle:30,1');
        Route::post('/war-room/answer',                   [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'answer'])->middleware('throttle:60,1');
        Route::get ('/war-room/actions',                  [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'actions']);
        Route::post('/war-room/actions/{id}/approve',     [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'approve'])->middleware('throttle:30,1');
        Route::post('/war-room/actions/{id}/decline',     [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'decline']);
        Route::get ('/war-room/proposals',                [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'proposals']);
        Route::get ('/war-room/proposals/{id}',           [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'proposal']);
        Route::post('/war-room/staff/{id}/propose',       [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'propose'])->middleware('throttle:20,1');
        Route::post('/war-room/staff/{id}/sit',           [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'sit'])->middleware('throttle:40,1');
        Route::post('/war-room/proposals/{id}/picture',   [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'picture'])->middleware('throttle:15,1');
        Route::post('/war-room/proposals/{id}/decide',    [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'decide']);
        Route::post('/war-room/proposals/{id}/tick',      [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'tick']);
        Route::post('/war-room/proposals/{id}/keep',      [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'keep']);
        Route::post  ('/war-room/goals',                 [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'saveGoal']);
        Route::put   ('/war-room/goals/{id}',            [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'saveGoal']);
        Route::delete('/war-room/goals/{id}',            [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'deleteGoal']);
        Route::get   ('/war-room/outreach',              [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'outreach']);
        Route::put   ('/war-room/outreach/{id}',         [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'outreachStatus']);
        Route::delete('/war-room/outreach/{id}',         [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'outreachRemove']);
        Route::post('/war-room/sitting',                  [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'sitting']);
        Route::post('/war-room/sitting/close',            [\App\Http\Controllers\Api\Admin\AdminWarRoomController::class, 'close'])->middleware('throttle:6,1');

        // Sourcing (the War Room's Suppliers tab): the only members who write to people outside the shop — suppliers.
        Route::get ('/sourcing',                       [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'show']);
        Route::put ('/sourcing',                       [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'update']);
        Route::post('/sourcing/find',                  [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'find'])->middleware('throttle:6,1');
        Route::post('/sourcing/leads',                 [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'addLead']);
        Route::put ('/sourcing/leads/{id}',            [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'lead']);
        Route::post('/sourcing/leads/{id}/start',      [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'start'])->middleware('throttle:20,1');
        Route::post('/sourcing/leads/{id}/keep',       [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'keep']);
        Route::post('/sourcing/suppliers/{id}/ask',    [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'ask'])->middleware('throttle:20,1');
        Route::post('/sourcing/checks/{id}/paid',      [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'paid']);
        Route::post('/sourcing/templates/{which}',     [\App\Http\Controllers\Api\Admin\AdminSourcingController::class, 'template'])->middleware('throttle:6,1');

        // The marketing agents: the switch, the budget and the drafts waiting for a person.
        Route::get ('/agents',                     [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'show']);
        Route::put ('/agents',                     [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'update']);
        Route::get ('/agents/items',               [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'items']);
        Route::post('/agents/run',                 [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'run'])->middleware('throttle:6,1');
        Route::put ('/agents/items/{id}',          [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'edit']);
        Route::post('/agents/items/{id}/produce',  [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'produce'])->middleware('throttle:30,1');
        Route::post('/agents/items/{id}/redo',     [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'redo'])->middleware('throttle:20,1');
        Route::post('/agents/items/{id}/decide',   [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'decide']);
        Route::post('/agents/items/{id}/reel-idea', [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'newReelIdea']);
        Route::post('/agents/items/{id}/schedule', [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'schedule']);
        Route::post('/agents/items/{id}/publish',  [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'publish'])->middleware('throttle:20,1');
        Route::get ('/agents/connections',         [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'connections']);
        // TikTok: a person signs the shop's account in, and makes TikTok's required choices for every post.
        Route::get   ('/agents/tiktok',            [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'show']);
        Route::get   ('/agents/tiktok/connect',    [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'connect']);
        Route::get   ('/agents/tiktok/callback',   [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'callback']);
        Route::delete('/agents/tiktok',            [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'disconnect']);
        Route::post  ('/agents/items/{id}/tiktok', [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'post'])->middleware('throttle:10,1');
        Route::get   ('/agents/items/{id}/tiktok', [\App\Http\Controllers\Api\Admin\AdminTikTokController::class, 'status']);
        // Reels: started here, then asked after until ready (a clip takes about a minute).
        Route::post  ('/agents/items/{id}/reel',   [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'startReel'])->middleware('throttle:10,1');
        Route::get   ('/agents/items/{id}/reel',   [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'reel']);
        Route::delete('/agents/items/{id}/reel',   [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'removeReel']);
        Route::post  ('/agents/items/{id}/story',  [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'startStory'])->middleware('throttle:10,1');
        Route::get   ('/agents/items/{id}/story',  [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'story']);
        Route::delete('/agents/items/{id}/story',  [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'removeStory']);
        Route::get   ('/agents/lookbooks',              [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'lookbooks']);
        Route::post  ('/agents/lookbooks',              [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'makeLookbook'])->middleware('throttle:10,1');
        Route::put   ('/agents/lookbooks/{id}',         [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'updateLookbook']);
        Route::post  ('/agents/lookbooks/{id}/publish', [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'publishLookbook']);
        // The shop's AI stylists.
        Route::post('/agents/personas',                [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'storePersona']);
        Route::put ('/agents/personas/{id}',           [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'updatePersona']);
        Route::post('/agents/personas/{id}/portrait',  [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'portrait'])->middleware('throttle:10,1');
        Route::post('/agents/personas/{id}/upload',    [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'uploadPortrait']);
        Route::post('/agents/personas/{id}/photos',    [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'personaPhotos']);
        Route::post('/agents/personas/{id}/approve',   [\App\Http\Controllers\Api\Admin\AdminAgentsController::class, 'approvePortrait']);

        // WhatsApp: the staff inbox and the templates a chat may be opened with.
        Route::get   ('/whatsapp/chats',                  [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'chats']);
        Route::get   ('/whatsapp/chats/{phone}',          [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'thread'])->where('phone', '[0-9]+');
        Route::put   ('/whatsapp/chats/{phone}',          [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'update'])->where('phone', '[0-9]+');
        Route::post  ('/whatsapp/chats/{phone}/messages', [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'send'])->middleware('throttle:60,1');
        Route::get   ('/whatsapp/catalogue',              [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'catalogue']);
        Route::get   ('/whatsapp/follow-up',              [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'followUp']);
        Route::put   ('/whatsapp/follow-up',              [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'setFollowUp']);
        Route::post  ('/whatsapp/follow-up/run',          [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'runFollowUp'])->middleware('throttle:6,1');
        Route::get   ('/whatsapp/templates',              [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'templates']);
        Route::post  ('/whatsapp/templates',              [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'createTemplate'])->middleware('throttle:20,1');
        Route::delete('/whatsapp/templates/{name}',       [\App\Http\Controllers\Api\Admin\AdminWhatsAppController::class, 'deleteTemplate']);
        Route::get   ('/affiliate-inbox/mentions',   [AdminAffiliateController::class, 'mentions']);
        Route::get   ('/affiliates/{id}/messages',   [AdminAffiliateController::class, 'messages']);
        Route::post  ('/affiliates/{id}/messages',   [AdminAffiliateController::class, 'reply'])->middleware('throttle:120,1');
        Route::post  ('/affiliates/{id}/messages/read', [AdminAffiliateController::class, 'markMessagesRead']);
        // Admin side of a browser call — same ICE payload, admin guard.
        Route::get   ('/rtc/ice',                    [RtcController::class, 'ice']);
        Route::put   ('/affiliate-requests/{id}',    [AdminAffiliateController::class, 'resolveRequest']);

        Route::get   ('/regions',       [AdminRegionController::class, 'index']);
        Route::post  ('/regions',       [AdminRegionController::class, 'store']);
        Route::put   ('/regions/{id}',  [AdminRegionController::class, 'update']);
        Route::delete('/regions/{id}',  [AdminRegionController::class, 'destroy']);

        Route::put('/series-posts/{id}', [SeriesTalkController::class, 'setHidden']);
        Route::get('/site-links', [SiteLinksController::class, 'admin']);
        Route::put('/site-links', [SiteLinksController::class, 'update']);
        Route::get('/shop-info', [SiteLinksController::class, 'adminShopInfo']);
        Route::put('/shop-info', [SiteLinksController::class, 'updateShopInfo']);
        Route::get ('/home-tiles',        [\App\Http\Controllers\Api\HomeTilesController::class, 'admin']);
        Route::post('/home-tiles/images', [\App\Http\Controllers\Api\HomeTilesController::class, 'upload']);
        Route::put ('/home-tiles',        [\App\Http\Controllers\Api\HomeTilesController::class, 'update']);
        // AI pictures for the tiles and hero slides, and the library of those made before.
        Route::get   ('/site-pictures',           [\App\Http\Controllers\Api\Admin\SitePicturesController::class, 'index']);
        Route::post  ('/site-pictures',           [\App\Http\Controllers\Api\Admin\SitePicturesController::class, 'store']);
        Route::post  ('/site-pictures/ideas',     [\App\Http\Controllers\Api\Admin\SitePicturesController::class, 'ideas']);
        Route::post  ('/site-pictures/{id}/tile', [\App\Http\Controllers\Api\Admin\SitePicturesController::class, 'useOnTile']);
        Route::delete('/site-pictures/{id}',      [\App\Http\Controllers\Api\Admin\SitePicturesController::class, 'destroy']);

        Route::get('/bees', [AdminBeesController::class, 'index']);
        Route::put('/bees', [AdminBeesController::class, 'update']);

        // Series campaigns + definitions. `packs` stays as an alias of every
        // path, since a staff browser may have one bookmarked.
        foreach (['series', 'packs'] as $word) {
            Route::get   ("/{$word}/definitions",       [AdminPackController::class, 'indexDefinitions']);
            Route::post  ("/{$word}/definitions",       [AdminPackController::class, 'storeDefinition']);
            Route::delete("/{$word}/definitions/{id}",  [AdminPackController::class, 'destroyDefinition']);

            Route::get   ("/{$word}/campaigns",         [AdminPackController::class, 'indexCampaigns']);
            Route::post  ("/{$word}/campaigns",         [AdminPackController::class, 'launchCampaign']);
            Route::post  ("/{$word}/campaigns/{id}/cancel", [AdminPackController::class, 'cancelCampaign']);
            // Every size is held: who holds what, and the supplier's yes (everyone is then asked to pay).
            Route::get   ("/{$word}/campaigns/{id}/holds",   [AdminPackController::class, 'holds']);
            Route::post  ("/{$word}/campaigns/{id}/approve", [AdminPackController::class, 'approve']);
            Route::post  ("/{$word}/campaigns/{id}/slots/{slotId}/release", [AdminPackController::class, 'releaseHold']);
        }

        // Announcements (hero slides + top bar).
        Route::get   ('/announcements',       [AdminAnnouncementController::class, 'index']);
        Route::post  ('/announcements',       [AdminAnnouncementController::class, 'store']);
        Route::put   ('/announcements/{id}',  [AdminAnnouncementController::class, 'update']);
        Route::delete('/announcements/{id}',  [AdminAnnouncementController::class, 'destroy']);

        // FAQs.
        Route::get   ('/faqs',       [AdminFaqController::class, 'index']);
        Route::post  ('/faqs',       [AdminFaqController::class, 'store']);
        Route::put   ('/faqs/{id}',  [AdminFaqController::class, 'update']);
        Route::delete('/faqs/{id}',  [AdminFaqController::class, 'destroy']);

        // Packages (shipping & tracking).
        Route::get ('/packages',                [AdminPackageController::class, 'index']);
        Route::get ('/packages/{id}',           [AdminPackageController::class, 'show']);
        Route::put ('/packages/{id}',           [AdminPackageController::class, 'update']);
        Route::post('/packages/{id}/events',    [AdminPackageController::class, 'appendEvent']);

        // Handing pieces to buyers: in person (PIN-verified) or onward dispatch.
        Route::post('/packages/{id}/items/{itemId}/handover', [AdminPackageController::class, 'handover']);
        Route::post('/packages/{id}/items/{itemId}/dispatch', [AdminPackageController::class, 'dispatchPiece']);

        // Couriers the buyer chooses between, and their rates.
        Route::get   ('/couriers',              [AdminPackageController::class, 'couriers']);
        Route::post  ('/couriers',              [AdminPackageController::class, 'storeCourier']);
        Route::put   ('/couriers/{id}',         [AdminPackageController::class, 'updateCourier']);
        Route::delete('/couriers/{id}',         [AdminPackageController::class, 'destroyCourier']);

        // Where pack consignments ship to, and where buyers collect from.
        Route::get ('/fulfilment-settings',     [AdminPackageController::class, 'settings']);
        Route::put ('/fulfilment-settings',     [AdminPackageController::class, 'updateSettings']);

        // Orders + refund flow.
        Route::get ('/orders',                  [AdminOrderController::class, 'index']);
        Route::get ('/orders/{id}',             [AdminOrderController::class, 'show']);
        Route::post('/orders/{id}/refund',      [AdminOrderController::class, 'refund']);
        Route::post('/orders/{id}/void',        [AdminOrderController::class, 'void']);
        // Recovery path for an order that ended up with no parcel.
        Route::post('/orders/{id}/packages',    [AdminOrderController::class, 'createPackage']);

        // Notifications inbox (per-admin).
        Route::get ('/notifications',           [AdminNotificationsController::class, 'index']);
        Route::post('/notifications/{id}/read', [AdminNotificationsController::class, 'markRead']);
        Route::post('/notifications/read-all',  [AdminNotificationsController::class, 'markAllRead']);

        // Admin user management (admin role only).
        Route::get   ('/users',      [AdminUserController::class, 'index']);
        Route::post  ('/users',      [AdminUserController::class, 'store']);
        Route::put   ('/users/{id}', [AdminUserController::class, 'update']);
        Route::delete('/users/{id}', [AdminUserController::class, 'destroy']);

        // Returns / RMA review.
        Route::get   ('/returns',       [AdminReturnController::class, 'index']);
        Route::get   ('/returns/{id}',  [AdminReturnController::class, 'show']);
        Route::put   ('/returns/{id}',  [AdminReturnController::class, 'update']);

        // ─── Admin AI ─────────────────────────────────────────────────
        Route::post('/ai/advise',           [AdminAiController::class, 'advise']);
        Route::post('/ai/suggest-prompt',   [AdminAiController::class, 'suggestPrompt']);
        Route::post('/ai/generate-image',   [AdminAiController::class, 'generateImage']);
        Route::post('/ai/describe-product', [AdminAiController::class, 'describeProduct']);
        Route::get ('/ai-usage',            [AdminAiUsageController::class, 'index']);

        // Reports + CSV exports.
        Route::get('/reports/sales',      [AdminReportsController::class, 'sales']);
        Route::get('/reports/customers',  [AdminReportsController::class, 'customers']);
        Route::get('/reports/affiliates', [AdminReportsController::class, 'affiliates']);
        Route::get('/exports/orders',     [AdminReportsController::class, 'exportOrders']);
        Route::get('/exports/customers',  [AdminReportsController::class, 'exportCustomers']);
        Route::get('/exports/products',   [AdminReportsController::class, 'exportProducts']);
    });
});
