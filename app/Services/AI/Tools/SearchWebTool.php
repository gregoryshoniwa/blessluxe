<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;
use App\Services\AI\GeminiService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * WhatsApp and Messenger only (see ToolRegistry::CHANNEL_ONLY): LUXE looks
 * something up with Google Search — what to wear to an occasion, how to care
 * for a fabric, what a dress code means.
 *
 * It is for the WORLD, never for the shop: a question about BLESSLUXE's own
 * prices, stock, rules or contact details is refused here, because the only
 * true answer to those is in the shop's records. What comes back is told to
 * the shopper as something found online, not as the shop's word. Each search
 * is a paid call (logged under surface `luxe_search`), so a chat gets
 * PER_DAY of them. Not on the website widget: a search takes 10–20 seconds
 * and a web request there has no room for it.
 */
class SearchWebTool extends AiTool
{
    public const PER_DAY = 6;

    /** Words that mean the question is about us — answered from the shop's records, never the web. */
    private const OURS = '/\bbless\s?lux\w*|\b(your|you guys\'?|the shop\'?s?)\s+(price|prices|stock|delivery|shipping|refund|return|policy|number|address|owner)/i';

    public function definition(): array
    {
        return [
            'name' => 'search_web',
            'description' => 'Look something up on the web with Google Search, for GENERAL fashion and style knowledge the shopper asked about: what to wear to an occasion or in a season, a dress code, colours that go together, how to wash or care for a fabric, what a style or fabric is, sizing conventions. NEVER for anything about BLESSLUXE itself (prices, stock, delivery, rules, contact details — use your other tools and HOW BLESSLUXE WORKS), never to look up a person, and not for subjects outside clothes and shopping. Tell the shopper the answer is what you found online.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'What to search for, as a short plain question.'],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $query = Str::limit(trim(preg_replace('/\s+/u', ' ', (string) ($params['query'] ?? ''))), 200, '');
        if (mb_strlen($query) < 4) return $this->fail('Say what to search for.');
        if (preg_match(self::OURS, $query)) {
            return $this->fail('That is about BLESSLUXE itself — answer it from HOW BLESSLUXE WORKS and your shop tools, never from the web. If it is not there, say you don\'t know and offer a person.');
        }

        $who = (string) ($context->extra['whatsapp_phone'] ?? $context->extra['messenger_psid'] ?? $context->sessionId);
        $key = 'luxe-search:' . sha1($who);
        if (RateLimiter::tooManyAttempts($key, self::PER_DAY)) {
            return $this->fail('No more web searches for this chat today. Answer from what you know for certain, and say plainly what you are not sure of.');
        }
        RateLimiter::hit($key, 86400);

        $before = GeminiService::$usageContext;
        GeminiService::$usageContext = ['surface' => 'luxe_search'];
        try {
            $found = trim(app(GeminiService::class)->generateText(
                'You look things up for a fashion shop\'s assistant in Zimbabwe. Search Google and report what you FOUND in under 120 words: plain facts and practical advice about clothes, style, fabric care or dress codes. Say when sources disagree. No prices, no shop or brand recommendations, no links, nothing about any named private person. If the question is not about clothing, style or shopping, answer only: OFF TOPIC.',
                $query,
                ['search' => true, 'temperature' => 0.3, 'max_output_tokens' => 600],
            ));
        } catch (\Throwable $e) {
            Log::warning('[luxe] web search failed', ['error' => Str::limit($e->getMessage(), 200)]);

            return $this->fail('The search did not work just now. Say you could not look it up, and answer only what you know for certain.');
        } finally {
            GeminiService::$usageContext = $before;
        }

        if ($found === '' || stripos($found, 'OFF TOPIC') !== false) {
            return $this->fail('Nothing useful was found, or it is outside clothes and style. Say so kindly and offer what you can help with.');
        }

        return $this->ok([
            'found_online' => Str::limit($found, 1200, '…'),
            'say' => 'Share this briefly in your own words as something you found online ("from what I can find online…"), not as BLESSLUXE\'s word. Do not add a price, a stock claim or a link from it. Then, if it fits, point to a piece or series of ours with your shop tools.',
        ]);
    }
}
