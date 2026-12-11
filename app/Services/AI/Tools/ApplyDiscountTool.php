<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;

class ApplyDiscountTool extends AiTool
{
    /**
     * The shop has NO promo codes. This tool once held four made-up ones (WELCOME10,
     * FREESHIP…) and told LUXE a code was "applied" while the checkout took nothing
     * off — a promise the till didn't keep. It stays one of the 12 tools so LUXE has
     * a truthful answer when a shopper asks about a code; if real codes are ever
     * built, they are read from the database here and honoured in payments/initiate.
     */
    public function definition(): array
    {
        return [
            'name' => 'apply_discount',
            'description' => 'Check a promo code a shopper mentions. The shop has no promo codes at the moment — this says so.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'code'   => ['type' => 'string'],
                    'action' => ['type' => 'string', 'enum' => ['apply', 'validate', 'remove']],
                ],
                'required' => ['code'],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $code = strtoupper(trim((string) ($params['code'] ?? '')));

        return $this->fail("BLESSLUXE has no promo codes at the moment" . ($code !== '' ? ", so {$code} can't be used" : '')
            . '. Say so plainly and never promise a discount. What does lower a price: Bees an account holder has earned (spent at checkout), and joining a series, which is priced below a single piece.');
    }
}
