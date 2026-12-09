<?php

namespace Tests\Feature;

use App\Services\AI\AgentContext;
use App\Services\AI\AiConfig;
use App\Services\AI\Colours;
use App\Services\AI\Tools\SearchProductsTool;
use App\Services\AI\Tools\ViewProductTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * LUXE and colours: she is told what colours a piece really comes in (from its variants),
 * whether it comes in the one asked for, and that a piece with none on record has no
 * known colour — she once sent links to a suit "in navy" that isn't navy.
 */
class LuxeColoursTest extends TestCase
{
    use RefreshDatabase;

    private function piece(string $id, string $title, array $variants): void
    {
        DB::table('products')->insert(['id' => $id, 'title' => $title, 'handle' => $id, 'status' => 'published', 'created_at' => now(), 'updated_at' => now()]);
        foreach ($variants as $n => $v) {
            DB::table('product_variants')->insert(['id' => "{$id}_v{$n}", 'product_id' => $id, 'title' => $v, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('variant_prices')->insert(['id' => "{$id}_p{$n}", 'variant_id' => "{$id}_v{$n}", 'currency_code' => 'usd', 'amount' => 6500, 'created_at' => now()]);
        }
    }

    #[Test]
    public function a_piece_says_its_real_colours_and_whether_it_comes_in_the_one_asked_for(): void
    {
        $this->piece('safari-suit', 'Mandarin Collar Safari Suit', ['44 / Khaki', '46 / Khaki', '44 / Black']);
        $this->piece('linen-suit', 'Linen Suit', ['44 / Navy Blue', '46 / Navy Blue']);
        $this->piece('plain-suit', 'Plain Suit', ['44', '46']);

        $r = (new SearchProductsTool())->execute(['query' => 'suit', 'colors' => ['navy'], 'limit' => 12], new AgentContext(sessionId: 't'));
        $by = collect($r['products'] ?? $r['data']['products'])->keyBy('handle');

        $this->assertSame(['Khaki', 'Black'], $by['safari-suit']['colours']);
        $this->assertSame('no', $by['safari-suit']['in_colour_asked']);
        $this->assertSame('yes', $by['linen-suit']['in_colour_asked']);
        // Nothing on record is not a colour: she is told not to name one.
        $this->assertSame([], $by['plain-suit']['colours']);
        $this->assertSame('not on record', $by['plain-suit']['in_colour_asked']);
        $this->assertStringContainsString('Do NOT name', $by['plain-suit']['colour_note']);

        $v = (new ViewProductTool())->execute(['handle' => 'safari-suit'], new AgentContext(sessionId: 't'));
        $this->assertSame(['Khaki', 'Black'], ($v['product'] ?? $v['data']['product'])['colours']);
    }

    #[Test]
    public function she_is_told_never_to_say_let_me_check_and_a_title_is_not_a_name(): void
    {
        $this->assertStringContainsString('there is no "let me check"', AiConfig::LUXE_BASE_PROMPT);
        $this->assertStringContainsString('ONLY what a tool lists', AiConfig::LUXE_BASE_PROMPT);

        $this->assertSame('Venom', Colours::givenName('Cde F Venom Mufambi, Esq'));
        $this->assertSame('Rudo', Colours::givenName('Mrs. Rudo Moyo'));
        $this->assertSame('Tendai', Colours::givenName('Tendai'));
        $this->assertSame('', Colours::givenName('🔥'));
        $this->assertSame(['Navy Blue'], Colours::ofSeries((object) ['colour' => 'Navy Blue', 'colours' => null]));
        $this->assertSame(['Black', 'Cream'], Colours::ofSeries((object) ['colour' => null, 'colours' => [['name' => 'Black', 'cover' => null], ['name' => 'Cream']]]));
    }
}
