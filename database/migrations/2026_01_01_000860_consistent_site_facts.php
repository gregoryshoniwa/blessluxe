<?php

use App\Services\Delivery;
use App\Services\ShopInfo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One pass over what the live site SAYS, so it agrees with what the shop does
 * (Dec 2026, after an outside read of the site):
 *
 *  - the reply-time promise, where it is still the old default;
 *  - a typo on a hero slide, and a button on hero slides that had none (a slide
 *    that leads nowhere is a dead end on the first screen);
 *  - the FAQ page, which was linked from every footer and was EMPTY — filled
 *    only when it has no questions at all, from the rules the code enforces.
 *
 * Everything here stays staff-editable (/admin/content, /admin/faqs). Nothing a
 * person has already rewritten is touched.
 */
return new class extends Migration
{
    private const OLD_RESPONSE = 'We reply within one working day.';

    public function up(): void
    {
        // 1. How fast we answer.
        $raw = json_decode((string) DB::table('settings')->where('key', ShopInfo::KEY)->value('value'), true);
        if (is_array($raw) && trim((string) ($raw['response'] ?? '')) === self::OLD_RESPONSE) {
            $raw['response'] = ShopInfo::FIELDS['response'][1];
            DB::table('settings')->where('key', ShopInfo::KEY)->update(['value' => json_encode($raw), 'updated_at' => now()]);
        }

        // 2. The hero.
        DB::table('announcements')->where('subheading', 'Styles the inspires greatness')->update(['subheading' => 'Styles that inspire greatness', 'updated_at' => now()]);
        DB::table('announcements')->where('position', 'hero')
            ->where(fn ($w) => $w->whereNull('cta_label')->orWhere('cta_label', ''))
            ->where(fn ($w) => $w->whereNull('cta_href')->orWhere('cta_href', ''))
            ->update(['cta_label' => 'See what\'s open', 'cta_href' => '/shop/series', 'updated_at' => now()]);

        // 3. The FAQ page — only when there is nothing on it.
        if (DB::table('faqs')->exists()) return;
        $p = ShopInfo::policy();
        $days = (int) ($p['return_window_days'] ?? 30);
        $fee = '$' . number_format(Delivery::harareFee() / 100, 2);
        $bees = (int) ($p['bees_per_usd'] ?? 100);
        $max = (int) ($p['max_bees_percent'] ?? 50);
        $hours = (int) ($p['series_pay_hours'] ?? 48);
        $faqs = [
            ['Buying', 'What is a series?', 'A series is a group buy. Each buyer holds one size, which costs nothing. When every size is held we confirm with the supplier that the run is still available, and only then does everyone pay; the whole run is ordered from the supplier as one. That is why a size in a series costs less than the same piece bought on its own. Every series page shows how many sizes are taken and when it closes.'],
            ['Buying', 'What happens if a series does not fill?', 'Nothing is lost: you only hold your size at first, and nobody pays until every size is taken and we have confirmed the run with the supplier. A series that does not fill by its closing date, or that the supplier can no longer provide, is closed with nothing paid. If a series that was already confirmed and paid for is ever cancelled, what you paid comes back as BLESSLUXE credit in your account, or as a voucher code by email if you have no account. It is not paid back to your card or wallet.'],
            ['Buying', 'When do I pay for a series size?', "Not when you take it. Holding a size is free. When every size in the series is held, we check with the supplier that the run is still available; then we write to you — by email, and on WhatsApp if you asked — with your link to pay, and you have {$hours} hours. A size that is not paid for in that time is offered to someone else."],
            ['Buying', 'Do I need an account?', 'Not for a series: you can hold a size with just your name, email and phone number, and pay the same way when it is confirmed. For other pieces you sign in at checkout. An account also lets you earn Bees, see your orders and start a return yourself.'],
            ['Buying', 'How do I pay, and is it safe?', 'You pay BLESSLUXE through the payment options shown at checkout — never to a person. You get a receipt by email as soon as the payment goes through, and your order is in your account.'],
            ['Shipping and delivery', 'How long will my order take?', 'A piece that is already in Zimbabwe is ready to collect or deliver straight away. An imported piece takes about 7 days. A series size is ordered once every size in the series is paid, and takes about 7 days from then. Each piece says which it is on its page.'],
            ['Shipping and delivery', 'What does shipping cost?', 'Shipping is the cost of bringing an imported piece into Zimbabwe, and it is not hidden in the price. Each imported piece says one of two things on its page: an amount that is added at checkout, or that shipping will be paid on collection — you pay it when you collect the piece. A piece that is already in Zimbabwe has no shipping to pay.'],
            ['Shipping and delivery', 'How do I get my order?', "You choose at checkout: collect it in Harare at no charge; have it brought to your door in Harare by motorbike for {$fee}; or, for another town, tell us the town and we call you to agree the courier and its cost."],
            ['Shipping and delivery', 'Do you deliver outside Zimbabwe?', 'Not yet — for now we deliver within Zimbabwe only. You can order from anywhere in the world for someone who is here.'],
            ['Shipping and delivery', 'How do I track my order?', 'Use the Track page with the tracking code from your order email, or open the order in your account.'],
            ['Returns', 'Can I return something?', "Yes, within {$days} days of a paid order, unworn and with its tags on. You can start the return yourself from your account, under Returns. An approved return is refunded to the way you paid."],
            ['Bees', 'What are Bees?', "Bees are our loyalty points. Account holders earn them when an order is paid, and a few for rating or reviewing a piece. {$bees} Bees are worth \$1 at checkout, for up to {$max}% of an order. Bees cannot be bought or cashed out."],
            ['Contact', 'How quickly will you reply?', ShopInfo::FIELDS['response'][1]],
        ];
        foreach ($faqs as $i => [$category, $q, $a]) {
            DB::table('faqs')->insert(['id' => 'faq_' . Str::lower(Str::random(16)), 'question' => $q, 'answer' => $a, 'category' => $category, 'sort_order' => $i, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // Words a person may since have edited: nothing to take back.
    }
};
