<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\PackController;
use App\Mail\SeriesFilledMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A size in a series can be held and paid for without an account: the hold
 * belongs to the visitor's session, the board shows the initials of the name
 * they checked out with, and "it's full" reaches them by email.
 */
class GuestSeriesTest extends TestCase
{
    use RefreshDatabase;

    private function series(): void
    {
        DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Silk Gown', 'handle' => 'silk-gown', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'One size', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 9000, 'created_at' => now()]);
        DB::table('pack_definitions')->insert(['id' => 'def_1', 'product_id' => 'prod_1', 'title' => 'Gown run', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_campaigns')->insert(['id' => 'camp_1', 'pack_definition_id' => 'def_1', 'public_code' => 'GOWN1', 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['S', 'M'] as $size) {
            DB::table('pack_slots')->insert(['id' => "slot_$size", 'pack_campaign_id' => 'camp_1', 'variant_id' => 'var_1', 'size_label' => $size, 'status' => 'available', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function guestOrder(string $id, string $name): void
    {
        DB::table('orders')->insert(['id' => $id, 'order_number' => strtoupper($id), 'customer_id' => null, 'email' => "$id@guest.test",
            'payment_status' => 'paid', 'status' => 'completed', 'subtotal' => 9000, 'total' => 9000, 'currency_code' => 'usd',
            'metadata' => json_encode(['contact' => ['name' => $name, 'phone' => '+263770000000']]), 'created_at' => now(), 'updated_at' => now()]);
    }

    #[Test]
    public function a_guest_can_hold_a_size_and_once_approved_it_lands_in_their_bag(): void
    {
        $this->series();

        // Holding asks who they are — it is the only way to tell a guest "pay now".
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/reserve')->assertStatus(422)->assertJson(['needs' => 'contact']);
        $this->takeSize('GOWN1', 'slot_S');

        $slot = DB::table('pack_slots')->where('id', 'slot_S')->first();
        $this->assertSame('reserved', $slot->status);
        $this->assertNull($slot->customer_id);
        $this->assertNotEmpty($slot->holder_token);

        // The same browser sees it as its own; the bag holds it and asks for no address.
        $mine = collect($this->getJson('/api/store/series/GOWN1')->json('slots'))->firstWhere('id', 'slot_S');
        $this->assertTrue($mine['is_mine']);
        $cart = $this->getJson('/api/store/cart')->json('cart');
        $this->assertSame(1, $cart['item_count']);
        $this->assertTrue($cart['series_only']);
    }

    #[Test]
    public function someone_elses_hold_cannot_be_taken_or_released_by_another_visitor(): void
    {
        $this->series();
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/reserve', self::HOLDER)->assertOk();

        // A different browser: no session carried over.
        $this->flushSession();
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/reserve', ['name' => 'Someone Else', 'phone' => '0779999999', 'email' => 'else@test.test'])->assertStatus(409);
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/pay')->assertStatus(403);
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/release')->assertOk();
        $this->assertSame('reserved', DB::table('pack_slots')->where('id', 'slot_S')->value('status'));

        $theirs = collect($this->getJson('/api/store/series/GOWN1')->json('slots'))->firstWhere('id', 'slot_S');
        $this->assertFalse($theirs['is_mine']);
        $this->assertStringNotContainsString(DB::table('pack_slots')->where('id', 'slot_S')->value('holder_token'), $this->getJson('/api/store/series/GOWN1')->getContent());
    }

    #[Test]
    public function a_guest_can_let_their_own_hold_go(): void
    {
        $this->series();
        $this->takeSize('GOWN1', 'slot_S');
        $this->postJson('/api/store/series/GOWN1/slots/slot_S/release')->assertOk();

        $slot = DB::table('pack_slots')->where('id', 'slot_S')->first();
        $this->assertSame(['available', null], [$slot->status, $slot->holder_token]);
        $this->assertSame(0, DB::table('cart_line_items')->count());
    }

    #[Test]
    public function a_paid_guest_shows_as_initials_and_is_emailed_when_it_fills(): void
    {
        Mail::fake();
        $this->series();
        $this->guestOrder('order_a', 'Rudo Moyo');
        $this->guestOrder('order_b', 'Tendai Kaseke');

        PackController::markPaidForOrder('order_a', [['metadata' => ['pack_slot_id' => 'slot_S']]]);
        Mail::assertNothingSent();                                   // one size still open

        $d = $this->getJson('/api/store/series/GOWN1');
        $this->assertSame(['RM'], $d->json('campaign.people'));
        $this->assertStringNotContainsString('Rudo', $d->getContent());
        $this->assertStringNotContainsString('263770000000', $d->getContent());

        PackController::markPaidForOrder('order_b', [['metadata' => ['pack_slot_id' => 'slot_M']]]);

        $this->assertSame('filled', DB::table('pack_campaigns')->where('id', 'camp_1')->value('status'));
        Mail::assertSent(SeriesFilledMail::class, 2);
        Mail::assertSent(SeriesFilledMail::class, fn ($m) => $m->hasTo('order_a@guest.test') && $m->orderNumber === 'ORDER_A');
    }

    #[Test]
    public function initials_come_from_a_name_however_it_was_typed(): void
    {
        $this->assertSame('RM', PackController::initialsOf('  rudo   tatenda moyo '));
        $this->assertSame('R', PackController::initialsOf('Rudo'));
        $this->assertNull(PackController::initialsOf('  '));
    }

    #[Test]
    public function every_series_in_the_listing_says_what_a_size_costs(): void
    {
        $this->series();

        $card = collect($this->getJson('/api/store/series')->assertOk()->json('packs'))->firstWhere('public_code', 'GOWN1');

        // The card showed "4 left" where the price belongs for as long as this was missing.
        $this->assertSame('$90.00', $card['reputation']['price_label']);
        $this->assertSame(9000, $card['reputation']['price']);
    }
}
