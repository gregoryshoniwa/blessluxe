<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** What someone without an account gives to HOLD a size in a series. */
    protected const HOLDER = ['name' => 'Tendai Ncube', 'phone' => '0771234567', 'email' => 'holder@test.test'];

    /**
     * Hold a size and put it in this browser's bag, in a series already approved —
     * "take it and pay" in one step, for tests about what happens AFTER that.
     * The hold → approval → pay road itself is SeriesHoldFirstTest's.
     */
    protected function takeSize(string $code, string $slotId, array $extra = []): void
    {
        \Illuminate\Support\Facades\DB::table('pack_campaigns')->where('public_code', $code)->whereNull('approved_at')->update(['approved_at' => now()]);
        $this->postJson("/api/store/series/{$code}/slots/{$slotId}/reserve", $extra + self::HOLDER)->assertOk();
        $this->postJson("/api/store/series/{$code}/slots/{$slotId}/pay")->assertOk();
    }
}
