<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An address has to be deliverable.
 *
 * Name and phone used to be nullable, so it was possible to save an address a
 * courier could do nothing with: no one to ask for, and no number to call — which
 * is how deliveries are actually coordinated locally.
 */
class CustomerAddressTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): Customer
    {
        return Customer::create([
            'id' => 'cust_a1', 'email' => 'buyer@example.test',
            'first_name' => 'Rumbi', 'last_name' => 'Moyo',
            'password' => bcrypt('secret'),
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'first_name' => 'Rumbi', 'last_name' => 'Moyo', 'phone' => '+263771234567',
            'line1' => '12 Fife Avenue', 'city' => 'Harare', 'country' => 'ZW',
        ], $override);
    }

    #[Test]
    public function a_deliverable_address_is_accepted(): void
    {
        $this->actingAs($this->customer(), 'customer')
            ->postJson('/api/account/addresses', $this->payload())
            ->assertOk();

        $this->assertDatabaseHas('customer_addresses', ['line1' => '12 Fife Avenue', 'country' => 'ZW']);
    }

    #[Test]
    public function a_recipient_name_is_required(): void
    {
        // Without it there is nobody for the courier to ask for.
        $this->actingAs($this->customer(), 'customer')
            ->postJson('/api/account/addresses', $this->payload(['first_name' => '']))
            ->assertStatus(422);
    }

    #[Test]
    public function a_phone_number_is_required(): void
    {
        // Drivers phone ahead rather than hunting for a street number.
        $this->actingAs($this->customer(), 'customer')
            ->postJson('/api/account/addresses', $this->payload(['phone' => '']))
            ->assertStatus(422);
    }

    #[Test]
    public function a_country_name_is_normalised_not_truncated(): void
    {
        // The old rule was size:2 plus a substr elsewhere, which turned
        // "Zimbabwe" into "ZI" — not a country.
        $this->actingAs($this->customer(), 'customer')
            ->postJson('/api/account/addresses', $this->payload(['country' => 'Zimbabwe']))
            ->assertOk();

        $this->assertSame('ZW', CustomerAddress::first()->country);
    }

    #[Test]
    public function an_unrecognised_country_is_refused(): void
    {
        // Better to reject than to store a confident guess.
        $this->actingAs($this->customer(), 'customer')
            ->postJson('/api/account/addresses', $this->payload(['country' => 'Atlantis']))
            ->assertStatus(422);

        $this->assertSame(0, CustomerAddress::count());
    }

    #[Test]
    public function an_address_saved_this_way_satisfies_the_affiliate_payout_check(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->postJson('/api/account/addresses', $this->payload())
            ->assertOk();

        // The two rules must agree, or a customer can save an address and still be
        // told they have none.
        $this->actingAs($customer, 'customer')
            ->getJson('/api/store/affiliate/eligibility')
            ->assertOk()
            ->assertJson(['has_address' => true, 'eligible' => true]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function delivery_is_within_zimbabwe_only_until_the_shop_opens_another_country(): void
    {
        $customer = $this->customer();
        \Illuminate\Support\Facades\DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Dress', 'handle' => 'dress', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('product_variants')->insert(['id' => 'var_1', 'product_id' => 'prod_1', 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('variant_prices')->insert(['id' => 'vp_1', 'variant_id' => 'var_1', 'currency_code' => 'usd', 'amount' => 4500, 'created_at' => now()]);
        config(['services.paynow' => [], 'services.velocityafrica' => [], 'services.blessedpay' => []]);     // no gateway: a good address gets as far as "no way to pay"
        $this->actingAs($customer, 'customer')->postJson('/api/store/cart/line-items', ['variant_id' => 'var_1', 'quantity' => 1])->assertSuccessful();

        // The shop says where it delivers, and the checkout and address book offer only that.
        $this->assertSame([['code' => 'ZW', 'name' => 'Zimbabwe']], $this->getJson('/api/store/shop-info')->json('policy.deliver_to'));

        // The address book: a real country we don't deliver to is refused, in words.
        $this->postJson('/api/account/addresses', $this->payload(['country' => 'ZA']))->assertStatus(422);
        $this->postJson('/api/account/addresses', $this->payload(['country' => 'South Africa']))->assertStatus(422);
        $this->assertSame(0, CustomerAddress::count());

        // The checkout: refused BEFORE payment is ever reached — by code, by name, or a country we can't read.
        $pay = fn (?array $address) => $this->postJson('/api/store/payments/initiate', ['email' => 'buyer@example.test'] + ($address === null ? [] : ['shipping_address' => $address]));
        $harare = ['address1' => '12 Fife Avenue', 'city' => 'Harare'];
        foreach (['ZA', 'South Africa', 'United Kingdom', 'Atlantis'] as $elsewhere) {
            $r = $pay($harare + ['country' => $elsewhere])->assertStatus(422);
            $this->assertStringContainsString('We deliver within Zimbabwe only', $r->json('error'));
        }
        // Zimbabwe however it is written, no country at all, and no address (a bag of series sizes) all go on to payment.
        foreach ([$harare + ['country' => 'Zimbabwe'], $harare + ['country' => 'zw'], $harare, null] as $fine) {
            $pay($fine)->assertStatus(503);
        }

        // Opening a country is one setting; everything follows it.
        config(['shipping.deliver_to' => ['ZW', 'ZA']]);
        $this->assertSame(['Zimbabwe', 'South Africa'], array_column($this->getJson('/api/store/shop-info')->json('policy.deliver_to'), 'name'));
        $this->postJson('/api/account/addresses', $this->payload(['country' => 'ZA']))->assertSuccessful();
        $pay($harare + ['country' => 'South Africa'])->assertStatus(503);
        $pay($harare + ['country' => 'United Kingdom'])->assertStatus(422);
    }
}
