<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Quick → Series → Drafts: one place to look over draft series and publish or delete them. */
class QuickDraftsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['filesystems.default' => 'local']);
        DB::table('headings')->insert(['id' => 'head_m', 'name' => 'Men', 'handle' => 'men', 'rank' => 2, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('catalogues')->insert(['id' => 'cat_suits', 'heading_id' => 'head_m', 'name' => 'Suits', 'handle' => 'suits', 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs(User::factory()->create(), 'web');
    }

    private function draft(array $over = []): string
    {
        return $this->post('/api/admin/quick/series', array_merge([
            'title' => 'Three-Piece Check Suit', 'cost' => '60', 'margin' => '40', 'origin' => 'TR', 'open_days' => '14', 'publish' => '0',
            'supplier' => json_encode(['name' => 'Mario Casas']),
            'size_runs' => json_encode([['46', '48', '50'], ['50', '52', '54']]), 'catalogue_ids' => json_encode(['cat_suits']),
            'images' => [UploadedFile::fake()->image('a.jpg', 600, 800), UploadedFile::fake()->image('b.jpg', 600, 800)],
        ], $over), ['Accept' => 'application/json'])->assertOk()->json('product_id');
    }

    #[Test]
    public function a_draft_is_listed_with_what_it_needs_and_publishes_with_its_own_size_runs(): void
    {
        $id = $this->draft();
        $list = $this->getJson('/api/admin/quick/drafts')->assertOk();
        $this->assertSame(1, $list->json('total'));
        $d = $list->json('drafts.0');
        $this->assertSame([$id, 6000, 8400, 'Mario Casas'], [$d['id'], $d['cost'], $d['price'], $d['supplier']]);
        $this->assertSame([['46', '48', '50'], ['50', '52', '54']], $d['runs']);       // the two runs it was saved with, not one merged run
        $this->assertSame([], $d['missing']);
        $this->assertCount(2, $d['photos']);
        $this->assertSame(0, DB::table('pack_campaigns')->count());

        $r = $this->postJson("/api/admin/quick/drafts/{$id}/publish")->assertOk()->json();
        $this->assertCount(2, $r['codes']);
        $this->assertSame('published', DB::table('products')->where('id', $id)->value('status'));
        $this->assertSame(['open', 'open'], DB::table('pack_campaigns')->pluck('status')->all());
        $this->assertSame(6, DB::table('pack_slots')->count());
        $this->assertNotNull(DB::table('pack_campaigns')->value('expires_at'));
        // It has left the list, and can't be published twice.
        $this->assertSame(0, $this->getJson('/api/admin/quick/drafts')->json('total'));
        $this->postJson("/api/admin/quick/drafts/{$id}/publish")->assertStatus(404);
    }

    #[Test]
    public function a_draft_with_a_wrong_size_run_is_fixed_and_published_from_the_edit_form(): void
    {
        $id = $this->draft(['size_runs' => json_encode([['46', '48']])]);      // the reader missed two sizes
        $this->assertSame('draft', $this->getJson("/api/admin/quick/form/{$id}")->json('form.status'));

        $f = $this->getJson("/api/admin/quick/form/{$id}")->json('form');
        $this->post("/api/admin/quick/edit/{$id}", [
            'title' => $f['title'], 'cost' => '60', 'margin' => '40', 'origin' => 'TR', 'supplier' => json_encode($f['supplier']), 'catalogue_ids' => json_encode($f['catalogue_ids']),
            'photo_order' => json_encode(array_map(fn ($u) => ['url' => $u], $f['photos'])),
            'size_runs' => json_encode([['44', '46', '48', '50']]), 'publish' => '1', 'open_days' => '7',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('published', true);

        $this->assertSame(['44', '46', '48', '50'], DB::table('pack_slots')->orderBy('size_label')->pluck('size_label')->all());
        $this->assertSame(4, DB::table('product_variants')->where('product_id', $id)->count());
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, strtotime(DB::table('pack_campaigns')->value('expires_at')), 5);
    }

    #[Test]
    public function deleting_a_draft_takes_its_photos_and_never_touches_what_is_on_sale(): void
    {
        $id = $this->draft();
        $photos = DB::table('product_images')->where('product_id', $id)->pluck('url')->all();
        foreach ($photos as $u) $this->assertTrue(\App\Services\Media::exists($u));
        $live = $this->draft(['publish' => '1', 'title' => 'Live Suit']);

        $this->deleteJson("/api/admin/quick/drafts/{$live}")->assertStatus(404);           // on sale: not a draft
        $this->deleteJson("/api/admin/quick/drafts/{$id}")->assertOk();
        $this->assertNull(DB::table('products')->where('id', $id)->first());
        foreach ($photos as $u) $this->assertFalse(\App\Services\Media::exists($u));
        $this->assertNotNull(DB::table('products')->where('id', $live)->first());
    }
}
