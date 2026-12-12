<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The details a shopper needs to reach us, and the facts the policy pages
 * quote. Staff edit them at /admin/content; nothing is invented in a template.
 *
 * A channel that hasn't been filled in simply isn't offered — a Contact page
 * listing a phone number nobody answers is worse than one that doesn't.
 */
class ShopInfo
{
    public const KEY = 'shop.info';

    /** field => [label, default, hint for staff] */
    public const FIELDS = [
        'email'        => ['Email',            '', 'Checked every day'],
        'whatsapp'     => ['WhatsApp',         '', 'In international form, e.g. +263771234567'],
        'phone'        => ['Phone',            '', 'Shown as a tel: link'],
        'address'      => ['Address',          '', 'Where orders are collected from'],
        'hours'        => ['Opening hours',    '', 'e.g. Mon–Fri 9am–5pm, Sat 9am–1pm'],
        'response'     => ['Response time',    'LUXE, our assistant, answers on WhatsApp straight away, at any hour. A person from the team replies within the hour, 8am to 8pm every day.', 'Set expectations, then keep to them'],
        // Where the brand lives off the site. Shown in the footer and on Contact.
        'instagram'    => ['Instagram',        'https://www.instagram.com/bless_luxe/', 'Full link to the profile'],
        'facebook'     => ['Facebook',         'https://www.facebook.com/profile.php?id=61594056316362', 'Full link to the page'],
        'tiktok'       => ['TikTok',           'https://www.tiktok.com/@blessluxeconnect', 'Full link to the profile'],
        'youtube'      => ['YouTube',          'https://www.youtube.com/@Bless-LuxeConnect', 'Full link to the channel'],
        // The shop's Telegram channel (each series is a post there). Every advert and post ends with it.
        'telegram'     => ['Telegram channel', 'https://t.me/blessluxe_series', 'Full link to the channel — goes on every post and advert'],
        'company_name' => ['Registered name',  'BLESSLUXE', 'The name on the terms'],
        'registration' => ['Company number',   '', 'If registered'],
    ];

    /** @return array<string,string> */
    public static function all(): array
    {
        $raw = json_decode((string) DB::table('settings')->where('key', self::KEY)->value('value'), true);
        if (! is_array($raw)) {
            $raw = array_map(fn ($f) => $f[1], self::FIELDS);
            DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($raw), 'updated_at' => now()]);
        }

        $out = [];
        foreach (self::FIELDS as $key => $f) $out[$key] = trim((string) ($raw[$key] ?? $f[1]));

        return $out;
    }

    /** The channel's link (https://t.me/name) as staff set it — null when blank or not a Telegram address. */
    public static function telegramLink(): ?string
    {
        $link = self::all()['telegram'];

        return preg_match('~^https://(t\.me|telegram\.me)/[A-Za-z0-9_+/-]{3,80}$~i', $link) ? $link : null;
    }

    /**
     * The line every post and advert carries so people can join the channel — '' when there is none.
     * `$short`: for captions that cannot link (Instagram, TikTok), the address to read and type.
     */
    public static function telegramLine(bool $short = false, string $lead = "\n\n"): string
    {
        $link = self::telegramLink();
        if (! $link) return '';

        return $lead . '📣 Every new series, and the sizes still open — join our Telegram channel: ' . ($short ? preg_replace('~^https://~', '', $link) : $link);
    }

    /**
     * A wa.me link to the shop's WhatsApp, from the number staff set at /admin/content —
     * null when there is none (a link to nowhere is worse than no link). $text pre-fills
     * the shopper's first message.
     */
    public static function whatsappLink(?string $text = null): ?string
    {
        $digits = preg_replace('/\D+/', '', self::all()['whatsapp']);
        if (strlen($digits) < 8) return null;

        return 'https://wa.me/' . $digits . ($text ? '?text=' . rawurlencode($text) : '');
    }

    /** Everything staff can edit, with its label and hint. */
    public static function forAdmin(): array
    {
        $values = self::all();
        $out = [];
        foreach (self::FIELDS as $key => [$label, $default, $hint]) {
            $out[] = ['key' => $key, 'label' => $label, 'hint' => $hint, 'value' => $values[$key]];
        }

        return $out;
    }

    /** @param array<string,string> $patch */
    public const SOCIALS = ['instagram', 'facebook', 'tiktok', 'youtube', 'telegram'];

    public static function setConfig(array $patch): array
    {
        $next = self::all();
        foreach ($patch as $key => $value) {
            if (! array_key_exists($key, self::FIELDS)) continue;
            $value = trim((string) $value);
            // A social link is either a real https address or nothing — never text that ends up in an href.
            if (in_array($key, self::SOCIALS, true) && $value !== '' && ! preg_match('~^https://[a-z0-9.-]+\.[a-z]{2,}(/.*)?$~i', $value)) continue;
            $next[$key] = $value;
        }
        DB::table('settings')->updateOrInsert(['key' => self::KEY], ['value' => json_encode($next), 'updated_at' => now()]);

        return self::all();
    }

    /** The facts the policy pages quote, so a page never states a rule the code doesn't keep. */
    public static function policy(): array
    {
        return [
            'series_pay_hours'   => SeriesHolds::PAY_HOURS,   // how long a holder has to pay once a series is approved
            'return_window_days' => 30,                       // ReturnController::WINDOW_DAYS
            'local_eta'          => Couriers::PROMISE[Couriers::LOCAL]['eta'],
            'import_eta'         => Couriers::PROMISE[Couriers::IMPORT]['eta'],
            'bees_per_usd'       => Bees::settings()['per_usd'],
            'max_bees_percent'   => Bees::settings()['max_discount_percent'],
            // Where an order may be delivered — the checkout and the address book offer only these.
            'deliver_to'         => \App\Support\Address::deliveryCountries(),
            // How an order reaches its buyer: collect, a motorbike in Harare, or another town by arrangement.
            'delivery_options'   => Delivery::options(),
        ];
    }
}
