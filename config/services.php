<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // OAuth (Socialite) — Google sign-in for storefront customers.
    // The callback follows APP_URL unless GOOGLE_REDIRECT_URI overrides it, so
    // each environment gets the right host (and https behind Cloudflare).
    // fal.ai runs the reels' extra video engines (prepaid credit; fal.ai → Billing).
    'fal' => ['key' => env('FAL_KEY')],

    'google' => [
        'client_id'     => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('GOOGLE_REDIRECT_URI')
            ?: rtrim((string) env('APP_URL'), '/') . '/api/account/oauth/google/callback',
    ],

    // Facebook Login for storefront customers (Socialite). Its own Meta app with the
    // "Authenticate and request data from users with Facebook Login" use case —
    // email + public_profile need no App Review. No keys = no Facebook button.
    'facebook' => [
        'client_id'     => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect'      => env('FACEBOOK_REDIRECT_URI')
            ?: rtrim((string) env('APP_URL'), '/') . '/api/account/oauth/facebook/callback',
    ],

    /*
    | Payment gateways. Credentials live HERE (env), never in the database —
    | which gateway is switched on, and which method routes where, is set by
    | staff at /admin/payments and stored in `settings`. See App\Services\Payments.
    */
    'paynow' => [
        'id'                  => env('PAYNOW_INTEGRATION_ID'),
        'key'                 => env('PAYNOW_INTEGRATION_KEY'),
        'result_url'          => env('PAYNOW_RESULT_URL'),
        'return_url'          => env('PAYNOW_RETURN_URL'),
        'auth_email_override' => env('PAYNOW_AUTH_EMAIL_OVERRIDE'),
    ],
    'velocityafrica' => [
        'api_key'          => env('VELOCITY_API_KEY'),
        'base_url'         => env('VELOCITY_BASE_URL', 'https://api.velocityafrica.net'),
        // The wallet that RECEIVES the money (creditPhone / creditAccount on every transaction).
        'merchant_phone'   => env('VELOCITY_MERCHANT_PHONE'),
        'merchant_account' => env('VELOCITY_MERCHANT_ACCOUNT'),
        'region'           => env('VELOCITY_REGION', 'ZW'),
        // Every charge is one sales-order line with this item code. If Velocity
        // insists the code exists in its inventory, create it there once.
        // What Velocity adds to the payer's bill (live: 2.5%). Their own `tax`
        // field returned 0.00, so nothing is added for tax until told otherwise.
        'charge_percent'     => (float) env('VELOCITY_CHARGE_PERCENT', 2.5),
        'charge_tax_percent' => (float) env('VELOCITY_CHARGE_TAX_PERCENT', 0),
        'item_code'        => env('VELOCITY_ITEM_CODE', 'BLESSLUXE-ORDER'),
    ],
    // BlessedPay (pay.blessluxe.com): our own payments app, in front of the bank.
    // The key and the signing secret both come from the company's page in its console.
    'blessedpay' => [
        'base_url'       => env('BLESSEDPAY_BASE_URL', 'https://pay.blessluxe.com'),
        'api_key'        => env('BLESSEDPAY_API_KEY'),          // sk_live_… (sk_test_… uses a pretend bank)
        'signing_secret' => env('BLESSEDPAY_SIGNING_SECRET'),   // checks that a callback really came from BlessedPay
        'timeout'        => (int) env('BLESSEDPAY_TIMEOUT', 20),
    ],

    /*
    | Posting to the shop's Facebook Page and Instagram (App\Services\Agents\Publisher).
    | The token is a Meta system user's, with the Page assigned and the posting
    | permissions; it may be the same one WhatsApp uses if that one was given them,
    | which is why it falls back to WHATSAPP_TOKEN. The Instagram account is found
    | from the Page.
    */
    'youtube' => [
        // The shop's YouTube channel (YouTube Data API v3). The OAuth client may be the same Google Cloud
        // project's that signs customers in: the API must be enabled on it and this redirect registered.
        'client_id'     => env('YOUTUBE_CLIENT_ID') ?: env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('YOUTUBE_CLIENT_SECRET') ?: env('GOOGLE_CLIENT_SECRET'),
        'redirect'      => env('YOUTUBE_REDIRECT_URI'),     // default: APP_URL/api/admin/agents/youtube/callback
    ],

    'tiktok' => [
        // The shop's own app at developers.tiktok.com (Login Kit + Content Posting API). A sandbox's
        // key and secret work the same way; the redirect must be registered there to the letter.
        'client_key'    => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect'      => env('TIKTOK_REDIRECT_URI'),      // default: APP_URL/api/admin/agents/tiktok/callback
    ],

    'meta_social' => [
        'token'         => env('META_SOCIAL_TOKEN') ?: env('WHATSAPP_TOKEN'),   // an empty line in .env still falls back
        'page_id'       => env('FACEBOOK_PAGE_ID'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v25.0'),
    ],

    /*
    | WhatsApp Business Platform (Meta's Cloud API). See App\Services\WhatsApp.
    | All four come from the Meta developer app: the token (a system user's
    | permanent one in production), the phone number ID and the app secret
    | (App settings → Basic — it signs every webhook). The verify token is any
    | long random string of OURS, typed once into Meta's webhook form.
    */
    // Google Analytics on the storefront (never the admin), loaded only after the visitor agrees. Empty = none.
    'google_tag' => ['id' => env('GOOGLE_TAG_ID')],

    // Reading Google Analytics back (the War Room's IT desk). The property's NUMBER and a service account key.
    'ga4' => ['property' => env('GA4_PROPERTY_ID'), 'credentials' => env('GA4_CREDENTIALS')],

    'messenger' => [
        // LUXE on the Page's Messenger. The Page and token are meta_social's; the app is WhatsApp's unless said otherwise.
        'app_secret'   => env('MESSENGER_APP_SECRET') ?: env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('MESSENGER_VERIFY_TOKEN') ?: env('WHATSAPP_VERIFY_TOKEN'),
        'luxe'         => (bool) env('MESSENGER_LUXE', true),
    ],

    // The shop's Telegram channel (App\Services\TelegramPosts): a bot from @BotFather, an admin of the channel,
    // posts each open series and edits the post as sizes are taken. No token = nothing happens.
    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'channel'   => env('TELEGRAM_CHANNEL'),            // @name, or its t.me link
        'posts'     => (bool) env('TELEGRAM_POSTS', true),
        // A department's own channel, when it has one; otherwise its series go to the main channel.
        'channels'  => ['women' => env('TELEGRAM_CHANNEL_WOMEN'), 'men' => env('TELEGRAM_CHANNEL_MEN'), 'kids' => env('TELEGRAM_CHANNEL_KIDS')],
    ],

    'whatsapp' => [
        'token'           => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'account_id'      => env('WHATSAPP_BUSINESS_ACCOUNT_ID'),
        'app_secret'      => env('WHATSAPP_APP_SECRET'),
        'verify_token'    => env('WHATSAPP_VERIFY_TOKEN'),
        'graph_version'   => env('WHATSAPP_GRAPH_VERSION', 'v25.0'),
        // The Meta catalogue (Commerce Manager → Settings → Catalogue ID) fed by /feeds/meta-catalog.xml.
        // Set, LUXE's pieces go out as product cards; empty, as links.
        'catalog_id'      => env('WHATSAPP_CATALOG_ID'),
        // LUXE answers people who message the number. Off = messages are only logged.
        'luxe'            => (bool) env('WHATSAPP_LUXE', true),
        // Approved template names (WhatsApp Manager → Message templates) and their language.
        'template_lang'   => env('WHATSAPP_TEMPLATE_LANG', 'en'),
        'templates'       => [
            'order_paid'    => env('WHATSAPP_TEMPLATE_ORDER_PAID', 'order_confirmed'),
            'series_filled' => env('WHATSAPP_TEMPLATE_SERIES_FILLED', 'series_filled'),
            // {{1}} first name · {{2}} order number · {{3}} the place ("…ready for pickup at {{3}}") — NO code in it: Meta would file it as Authentication
            'order_ready'   => env('WHATSAPP_TEMPLATE_ORDER_READY', 'order_pickup'),   // `order_ready` was rejected at Meta (12 Dec 2026)
            // {{1}} first name · {{2}} series · {{3}} size(s) · {{4}} pay by · {{5}} link
            'series_ready'  => env('WHATSAPP_TEMPLATE_SERIES_READY', 'series_ready'),
            // {{1}} first name · {{2}} series · {{3}} size(s) · {{4}} pay by · {{5}} link
            'series_reminder' => env('WHATSAPP_TEMPLATE_SERIES_REMINDER', 'series_reminder'),
            // {{1}} first name · {{2}} series · {{3}} size(s) · {{4}} link
            'series_held'   => env('WHATSAPP_TEMPLATE_SERIES_HELD', 'series_held'),
            // {{1}} first name · {{2}} series · {{3}} where it stands ("2 of 4 sizes are now taken") · {{4}} link
            'series_progress' => env('WHATSAPP_TEMPLATE_SERIES_PROGRESS', 'series_progress'),
            // {{1}} first name · {{2}} series · {{3}} what happened
            'series_closed' => env('WHATSAPP_TEMPLATE_SERIES_CLOSED', 'series_closed'),
            // LUXE's alerts (new arrivals, back in stock, price drops, reminders) outside the 24-hour window.
            // One blank — {{1}} is the whole message. Empty = no approved template yet, so alerts go by email only.
            'alert'         => env('WHATSAPP_TEMPLATE_ALERT'),
        ],
    ],
];
