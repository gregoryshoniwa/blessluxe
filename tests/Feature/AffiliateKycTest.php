<?php

namespace Tests\Feature;

use App\Models\Affiliate;
use App\Models\Customer;
use App\Models\User;
use App\Services\AffiliateKyc;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Affiliate KYC: payout details, a contact address and an ID copy — encrypted at rest,
 * the ID copy opened only by staff, and a change to verified details checked again.
 */
class AffiliateKycTest extends TestCase
{
    use RefreshDatabase;

    private const DETAILS = [
        'method'  => 'ecocash',
        'payout'  => ['number' => '0771 234 567', 'account_name' => 'Jane Moyo'],
        'address' => ['line1' => '12 Samora Machel Ave', 'suburb' => 'Avondale', 'city' => 'Harare', 'phone' => '0712345678'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null]);
        foreach (['cust_jane' => 'Jane', 'cust_tom' => 'Tom'] as $id => $name) {
            DB::table('customers')->insert(['id' => $id, 'email' => "$id@test.test", 'password' => bcrypt('x'), 'first_name' => $name, 'last_name' => 'Moyo', 'loyalty_points' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        Affiliate::create(['id' => 'aff_1', 'code' => 'JANE10', 'email' => 'cust_jane@test.test', 'first_name' => 'Jane', 'commission_rate' => 20, 'status' => 'active', 'customer_id' => 'cust_jane']);
        Affiliate::create(['id' => 'aff_2', 'code' => 'TOM20', 'email' => 'cust_tom@test.test', 'first_name' => 'Tom', 'commission_rate' => 20, 'status' => 'active', 'customer_id' => 'cust_tom']);
    }

    private function as(string $id): static { Auth::forgetGuards(); return $this->actingAs(Customer::find($id), 'customer'); }
    private function staff(): static
    {
        Auth::forgetGuards();
        $u = User::firstOrCreate(['email' => 'staff@test.test'], ['name' => 'Staff', 'password' => bcrypt('x'), 'role' => 'admin', 'is_active' => true]);

        return $this->actingAs($u, 'web');
    }

    /** A real (tiny) PNG, so the type is read from its bytes. */
    private function png(string $name = 'id.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    }

    private function sendEverything(): string
    {
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', self::DETAILS)->assertOk();
        $r = $this->as('cust_jane')->post('/api/account/affiliate/kyc/documents', ['file' => $this->png(), 'label' => 'Front'], ['Accept' => 'application/json'])->assertOk();

        return $r->json('kyc.documents.0.id');
    }

    #[Test]
    public function details_and_an_id_copy_are_submitted_and_staff_are_told_once(): void
    {
        $this->staff();   // so there is an admin to tell
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', self::DETAILS)
            ->assertOk()->assertJsonPath('kyc.status', 'none')->assertJsonPath('kyc.payout.number', '263771234567');
        $this->assertSame(0, DB::table('notifications')->where('kind', 'affiliate_kyc')->count());

        $this->sendEverything();
        $this->as('cust_jane')->getJson('/api/account/affiliate/kyc')
            ->assertJsonPath('kyc.status', 'submitted')->assertJsonPath('kyc.missing', [])->assertJsonPath('kyc.documents.0.name', 'Front');
        $this->assertSame(1, DB::table('notifications')->where('kind', 'affiliate_kyc')->where('recipient_type', 'admin')->count());

        // Saving the same thing again is not a new submission.
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', self::DETAILS)->assertOk();
        $this->assertSame(1, DB::table('notifications')->where('kind', 'affiliate_kyc')->where('recipient_type', 'admin')->count());
    }

    #[Test]
    public function nothing_readable_is_stored_and_the_copy_never_has_a_link(): void
    {
        $doc = $this->sendEverything();

        $row = DB::table('affiliate_kyc')->where('affiliate_id', 'aff_1')->first();
        foreach (['payout', 'address', 'documents'] as $col) {
            $this->assertStringNotContainsString('263771234567', $row->$col);
            $this->assertStringNotContainsString('Samora', $row->$col);
            $this->assertStringNotContainsString('affiliates/kyc', $row->$col);
        }

        // What sits in the (public) bucket is ciphertext, not a picture.
        $files = Storage::disk('public')->allFiles('affiliates/kyc/aff_1');
        $this->assertCount(1, $files);
        $this->assertStringNotContainsString('PNG', Storage::disk('public')->get($files[0]));

        // The owner is told it was received — never where it is.
        $own = $this->as('cust_jane')->getJson('/api/account/affiliate/kyc')->json('kyc');
        $this->assertStringNotContainsString('affiliates/kyc', json_encode($own));
        $this->assertArrayNotHasKey('url', $own['documents'][0]);
        $this->assertArrayNotHasKey('reviewed_by', $own);

        // Staff open it through their own route, and get the picture back.
        $res = $this->staff()->get("/api/admin/affiliates/aff_1/kyc/documents/$doc")->assertOk();
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $this->assertStringStartsWith("\x89PNG", $res->getContent());
    }

    #[Test]
    public function only_staff_open_a_copy_and_only_through_its_own_affiliate(): void
    {
        $doc = $this->sendEverything();

        Auth::forgetGuards();
        $this->getJson("/api/admin/affiliates/aff_1/kyc/documents/$doc")->assertStatus(401);
        // A customer session is not a staff session.
        $this->as('cust_jane')->getJson("/api/admin/affiliates/aff_1/kyc/documents/$doc")->assertStatus(401);
        // Another affiliate's page does not open it, and another affiliate cannot remove it.
        $this->staff()->getJson("/api/admin/affiliates/aff_2/kyc/documents/$doc")->assertStatus(404);
        $this->as('cust_tom')->deleteJson("/api/account/affiliate/kyc/documents/$doc")->assertStatus(404);
        $this->as('cust_tom')->getJson('/api/account/affiliate/kyc')->assertJsonPath('kyc.status', 'none')->assertJsonPath('kyc.payout', null);
    }

    #[Test]
    public function a_file_is_judged_by_its_bytes_and_bad_details_are_refused(): void
    {
        $fake = UploadedFile::fake()->createWithContent('id.png', '<?php echo 1;');
        $this->as('cust_jane')->post('/api/account/affiliate/kyc/documents', ['file' => $fake], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame([], Storage::disk('public')->allFiles('affiliates/kyc'));

        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', ['method' => 'ecocash', 'payout' => ['number' => '12345', 'account_name' => ''], 'address' => []])
            ->assertStatus(422)->assertJsonValidationErrors(['number', 'account_name', 'line1', 'city']);
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', ['method' => 'bank', 'payout' => ['bank_name' => 'CBZ', 'account_name' => 'Jane Moyo', 'account_number' => '12'], 'address' => self::DETAILS['address']])
            ->assertStatus(422)->assertJsonValidationErrors(['account_number']);
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', ['method' => 'bank', 'payout' => ['bank_name' => 'CBZ', 'account_name' => 'Jane Moyo', 'account_number' => '0123 4567 8901'], 'address' => self::DETAILS['address']])
            ->assertOk()->assertJsonPath('kyc.payout.account_number', '012345678901');

        // No more than the limit.
        foreach (range(1, AffiliateKyc::MAX_DOCS) as $i) {
            $this->as('cust_jane')->post('/api/account/affiliate/kyc/documents', ['file' => $this->png()], ['Accept' => 'application/json'])->assertOk();
        }
        $this->as('cust_jane')->post('/api/account/affiliate/kyc/documents', ['file' => $this->png()], ['Accept' => 'application/json'])->assertStatus(422);
    }

    #[Test]
    public function staff_verify_or_reject_and_a_change_to_verified_details_is_checked_again(): void
    {
        // Nothing complete → nothing to verify.
        $this->staff()->putJson('/api/admin/affiliates/aff_1/kyc', ['status' => 'verified'])->assertStatus(422);

        $doc = $this->sendEverything();
        $this->staff()->getJson('/api/admin/affiliates/aff_1')
            ->assertJsonPath('kyc.status', 'submitted')->assertJsonPath('kyc.payout.account_name', 'Jane Moyo')->assertJsonPath('kyc.address.city', 'Harare');
        $this->staff()->getJson('/api/admin/affiliates')->assertJsonFragment(['code' => 'JANE10', 'kyc_status' => 'submitted']);

        // A rejection needs a reason, and the affiliate reads it.
        $this->staff()->putJson('/api/admin/affiliates/aff_1/kyc', ['status' => 'rejected'])->assertStatus(422);
        $this->staff()->putJson('/api/admin/affiliates/aff_1/kyc', ['status' => 'rejected', 'note' => 'The photo is too blurred.'])->assertOk();
        $this->as('cust_jane')->getJson('/api/account/affiliate/kyc')->assertJsonPath('kyc.status', 'rejected')->assertJsonPath('kyc.review_note', 'The photo is too blurred.');
        $this->assertSame(1, DB::table('notifications')->where('kind', 'affiliate_kyc')->where('recipient_type', 'customer')->count());

        // A new copy sends it back to be checked.
        $this->as('cust_jane')->deleteJson("/api/account/affiliate/kyc/documents/$doc")->assertOk()->assertJsonPath('kyc.status', 'none');
        $this->assertSame([], Storage::disk('public')->allFiles('affiliates/kyc/aff_1'));
        $this->as('cust_jane')->post('/api/account/affiliate/kyc/documents', ['file' => $this->png()], ['Accept' => 'application/json'])->assertJsonPath('kyc.status', 'submitted');

        $this->staff()->putJson('/api/admin/affiliates/aff_1/kyc', ['status' => 'verified'])->assertOk()->assertJsonPath('kyc.reviewed_by', 'staff@test.test');
        // Pressing Save with nothing changed stays verified…
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', self::DETAILS)->assertJsonPath('kyc.status', 'verified');
        // …a different number does not, and staff hear about it.
        $before = DB::table('notifications')->where('kind', 'affiliate_kyc')->where('recipient_type', 'admin')->count();
        $changed = self::DETAILS; $changed['payout']['number'] = '0782223333';
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', $changed)->assertJsonPath('kyc.status', 'submitted');
        $this->assertSame($before + 1, DB::table('notifications')->where('kind', 'affiliate_kyc')->where('recipient_type', 'admin')->count());
        $this->assertSame(1, DB::table('notifications')->where('kind', 'affiliate_kyc')->where('recipient_type', 'admin')->where('title', 'like', '%changed their verified%')->count());
    }

    #[Test]
    public function no_payout_is_recorded_until_the_affiliate_is_verified(): void
    {
        Affiliate::where('id', 'aff_1')->update(['total_earnings' => 5000]);
        $pay = fn () => $this->staff()->postJson('/api/admin/affiliates/aff_1/payouts', ['amount' => 2000, 'method' => 'ecocash']);

        // Nothing sent, sent but unchecked, rejected: all refused, and nothing moves.
        $pay()->assertStatus(422);
        $this->sendEverything();
        $pay()->assertStatus(422);
        $this->staff()->putJson('/api/admin/affiliates/aff_1/kyc', ['status' => 'rejected', 'note' => 'Blurred photo.'])->assertOk();
        $pay()->assertStatus(422);
        $this->assertSame(0, (int) Affiliate::find('aff_1')->paid_out);
        $this->assertSame(0, DB::table('affiliate_payouts')->count());

        $this->staff()->putJson('/api/admin/affiliates/aff_1/kyc', ['status' => 'verified'])->assertOk();
        $pay()->assertOk();
        $this->assertSame(2000, (int) Affiliate::find('aff_1')->paid_out);

        // Changing where the money goes stops payouts again until it is checked.
        $changed = self::DETAILS; $changed['payout']['number'] = '0782223333';
        $this->as('cust_jane')->putJson('/api/account/affiliate/kyc', $changed)->assertOk();
        $pay()->assertStatus(422);
    }

    #[Test]
    public function removing_the_affiliate_removes_their_files_and_details(): void
    {
        $this->sendEverything();
        $this->staff()->deleteJson('/api/admin/affiliates/aff_1')->assertOk();
        $this->assertSame(0, DB::table('affiliate_kyc')->count());
        $this->assertSame([], Storage::disk('public')->allFiles('affiliates/kyc'));
    }
}
