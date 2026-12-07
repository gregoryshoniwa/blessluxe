<?php

namespace Tests\Feature;

use App\Services\AI\GeminiService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A refusal from Google is told in words a person can act on, with Google's own reason. */
class GeminiFailureTest extends TestCase
{
    #[Test]
    public function a_billing_refusal_says_what_to_do_and_keeps_googles_reason(): void
    {
        config(['services.google_ai.key' => 'k']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        Http::fake(fn () => Http::response(['error' => ['code' => 402, 'message' => 'Your prepayment credits are depleted.']], 402));

        try {
            (new GeminiService())->generateText('You answer briefly.', 'Say ok');
            $this->fail('A 402 should throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('billing (402)', $e->getMessage());
            $this->assertStringContainsString('aistudio.google.com', $e->getMessage());
            $this->assertStringContainsString('Google says: Your prepayment credits are depleted.', $e->getMessage());
            $this->assertStringNotContainsString('test-key', $e->getMessage());
        }
    }
}
