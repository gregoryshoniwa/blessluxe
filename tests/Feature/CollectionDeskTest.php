<?php

namespace Tests\Feature;

use App\Mail\SeriesReadyMail;
use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Services\Collections;
use App\Services\Shipping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every order the buyer collects has a collection code: made when it is paid, sent when staff say it
 * is ready, and compared at the desk — which shows the pieces and their sizes before anything is handed over.
 */
class CollectionDeskTest extends TestCase
{
    use RefreshDatabase;

    private function order(string $n, string $method = 'collect'): Order
    {
        if (! DB::table('products')->where('id', 'prod_1')->exists()) {
            DB::table('products')->insert(['id' => 'prod_1', 'title' => 'Wrap Dress', 'handle' => 'wrap', 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('product_variants')->insert(['id' => 'var_m', 'product_id' => 'prod_1', 'title' => 'M', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('orders')->insert(['id' => "order_$n", 'order_number' => "BL-$n", 'email' => "$n@example.test", 'currency_code' => 'usd', 'total' => 9000, 'subtotal' => 9000,
            'shipping_total' => 0, 'discount_total' => 0, 'tax_total' => 0, 'status' => 'pending', 'payment_status' => 'paid',
            'metadata' => json_encode(['delivery' => ['method' => $method], 'contact' => ['name' => 'Rudo Moyo', 'phone' => '0772000001']]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_line_items')->insert(['id' => "line_$n", 'order_id' => "order_$n", 'variant_id' => 'var_m', 'product_id' => 'prod_1', 'title' => 'Wrap Dress', 'variant_title' => 'M', 'quantity' => 2, 'unit_price' => 4500]);
        $order = Order::find("order_$n");
        Shipping::ensurePackagesForOrder($order->load('lineItems'));

        return $order;
    }

    #[Test]
    public function an_order_to_collect_has_a_code_and_the_desk_shows_its_pieces_before_handing_it_over(): void
    {
        Mail::fake();
        config(['services.whatsapp.token' => 't', 'services.whatsapp.phone_number_id' => '1']);
        $sent = [];
        Http::fake(function ($request) use (&$sent) {
            $sent[] = $request->data();

            return Http::response(['messages' => [['id' => 'wamid.' . count($sent)]], 'data' => []]);
        });
        DB::table('whatsapp_contacts')->insert(['phone' => '263772000001', 'opted_in_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->order('A');
        $this->order('B', 'harare');
        $package = Package::where('order_id', 'order_A')->first();
        $code = $package->collection_code;
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $code);
        $this->assertFalse(ctype_digit($code));
        $this->assertNull(Package::where('order_id', 'order_B')->first()->collection_code, 'an order being delivered has no collection code');
        // The buyer reads it on their own order; the public tracking page and any parcel payload never carry it.
        $this->assertSame($code, Collections::forBuyer('order_A')['code']);
        $this->assertStringNotContainsString($code, $this->getJson('/api/store/track/' . $package->package_code)->getContent());
        $this->assertStringNotContainsString($code, json_encode($package->fresh()));

        // Staff: it is listed to get ready — without its code — and Ready tells the buyer once.
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@test.test', 'password' => bcrypt('secret')]), 'web');
        $desk = $this->getJson('/api/admin/quick/collect')->assertOk();
        $this->assertSame(['BL-A'], array_column($desk->json('to_prepare'), 'order'));
        $this->assertStringNotContainsString($code, $desk->getContent());
        $this->postJson('/api/admin/quick/collect/ready', ['id' => $package->id])->assertOk()->assertJsonPath('desk.waiting_count', 1)->assertJsonCount(0, 'desk.to_prepare');
        $this->postJson('/api/admin/quick/collect/ready', ['id' => $package->id])->assertOk();
        Mail::assertSent(SeriesReadyMail::class, 1);
        Mail::assertSent(SeriesReadyMail::class, fn ($m) => $m->hasTo('A@example.test') && str_contains((string) $m->note, $code));
        $templates = collect($sent)->filter(fn ($b) => ($b['type'] ?? '') === 'template');
        $this->assertCount(1, $templates);
        $this->assertSame(['Rudo', 'BL-A'], array_slice(array_column($templates->first()['template']['components'][0]['parameters'], 'text'), 0, 2));
        $this->assertStringNotContainsString($code, json_encode($templates->first()), 'a template with a code in it is refused by Meta as an authentication message');

        // The desk: the code → the order, its piece and ITS size. Looking hands nothing over.
        $found = $this->postJson('/api/admin/quick/collect/find', ['code' => strtolower($code)])->assertOk();
        $this->assertSame(['order', 'BL-A', 'waiting', 'Wrap Dress', 'M', 2], [$found->json('item.kind'), $found->json('item.order'), $found->json('item.state'), $found->json('item.pieces.0.title'), $found->json('item.pieces.0.size'), $found->json('item.pieces.0.quantity')]);
        $this->assertNull($package->fresh()->collected_at);
        $this->postJson('/api/admin/quick/collect/hand-over', ['kind' => 'order', 'id' => $package->id, 'code' => 'ZZZZZZ'])->assertStatus(422);
        $this->postJson('/api/admin/quick/collect/hand-over', ['kind' => 'order', 'id' => $package->id, 'code' => $code])->assertOk()->assertJsonPath('item.state', 'collected');
        $this->assertSame('delivered', $package->fresh()->status);
        $this->postJson('/api/admin/quick/collect/hand-over', ['kind' => 'order', 'id' => $package->id, 'code' => $code])->assertStatus(422);
        Mail::assertSent(SeriesReadyMail::class, 1);      // collecting in person sends no "delivered" email

        // A refunded order's code opens nothing.
        $this->order('C');
        $c = Package::where('order_id', 'order_C')->first();
        DB::table('orders')->where('id', 'order_C')->update(['status' => 'refunded', 'payment_status' => 'refunded']);
        $this->postJson('/api/admin/quick/collect/hand-over', ['kind' => 'order', 'id' => $c->id, 'code' => $c->collection_code])->assertStatus(422);
        $this->assertNull(Collections::forBuyer('order_C'));
    }
}
