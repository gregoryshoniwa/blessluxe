<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The FAQ answers that described paying for a series size as you take it now
 * say the new rule: hold first, pay once the series is complete and confirmed
 * with the supplier. Only an answer nobody has edited is replaced (it must still
 * be word for word what migration 000860 wrote), and "When do I pay for a series
 * size?" is added to an FAQ page that has the series questions and not that one.
 */
return new class extends Migration
{
    private const CHANGED = [
        'What is a series?' => [
            'A series is a group buy. Each buyer takes one size, and when every size is paid the whole run is ordered from the supplier as one. That is why a size in a series costs less than the same piece bought on its own. Every series page shows how many sizes are taken and when it closes.',
            'A series is a group buy. Each buyer holds one size, which costs nothing. When every size is held we confirm with the supplier that the run is still available, and only then does everyone pay; the whole run is ordered from the supplier as one. That is why a size in a series costs less than the same piece bought on its own. Every series page shows how many sizes are taken and when it closes.',
        ],
        'What happens if a series does not fill?' => [
            'If a series does not fill by its closing date, or is cancelled, what you paid comes back to you as BLESSLUXE credit in your account, or as a voucher code by email if you have no account. You can spend it on anything in the shop. It is not paid back to your card or wallet.',
            'Nothing is lost: you only hold your size at first, and nobody pays until every size is taken and we have confirmed the run with the supplier. A series that does not fill by its closing date, or that the supplier can no longer provide, is closed with nothing paid. If a series that was already confirmed and paid for is ever cancelled, what you paid comes back as BLESSLUXE credit in your account, or as a voucher code by email if you have no account. It is not paid back to your card or wallet.',
        ],
        'Do I need an account?' => [
            'Not for a series: you can take a size with just your name, email and phone number. For other pieces you sign in at checkout. An account also lets you earn Bees, see your orders and start a return yourself.',
            'Not for a series: you can hold a size with just your name, email and phone number, and pay the same way when it is confirmed. For other pieces you sign in at checkout. An account also lets you earn Bees, see your orders and start a return yourself.',
        ],
        'How long will my order take?' => [
            'A piece that is already in Zimbabwe is ready to collect or deliver straight away. An imported piece takes about 7 days. A series size is ordered once the series fills, and takes about 7 days from then. Each piece says which it is on its page.',
            'A piece that is already in Zimbabwe is ready to collect or deliver straight away. An imported piece takes about 7 days. A series size is ordered once every size in the series is paid, and takes about 7 days from then. Each piece says which it is on its page.',
        ],
    ];

    public function up(): void
    {
        foreach (self::CHANGED as $question => [$old, $new]) {
            DB::table('faqs')->where('question', $question)->where('answer', $old)->update(['answer' => $new, 'updated_at' => now()]);
        }

        $about = DB::table('faqs')->where('question', 'What is a series?')->first();
        if ($about && ! DB::table('faqs')->where('question', 'When do I pay for a series size?')->exists()) {
            $hours = \App\Services\SeriesHolds::PAY_HOURS;
            DB::table('faqs')->insert([
                'id' => 'faq_' . Str::lower(Str::random(16)), 'category' => $about->category, 'sort_order' => (int) $about->sort_order, 'is_active' => true,
                'question' => 'When do I pay for a series size?',
                'answer' => "Not when you take it. Holding a size is free. When every size in the series is held, we check with the supplier that the run is still available; then we write to you — by email, and on WhatsApp if you asked — with your link to pay, and you have {$hours} hours. A size that is not paid for in that time is offered to someone else.",
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Words a person may since have edited: nothing to take back.
    }
};
