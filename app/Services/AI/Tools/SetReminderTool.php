<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;
use App\Services\AI\Alerts;

/**
 * "Tell me when…" — a promise the shop keeps (App\Services\AI\Alerts, run hourly
 * by `luxe:alerts`). Only the kinds that are really delivered are offered: this
 * tool once took eight kinds and wrote them where nothing ever read them.
 */
class SetReminderTool extends AiTool
{
    public function definition(): array
    {
        return [
            'name' => 'set_reminder',
            'description' => 'Set an alert the shop will really send: new arrivals in a department/category or the whole shop (new single pieces AND new series), a piece back in stock, a price drop on a piece, or a reminder at a time they choose. Or stop their alerts. Sent by email to an account (and on WhatsApp where the shop can). Only say it is set when this returns success.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'type'          => ['type' => 'string', 'enum' => ['new_arrival', 'back_in_stock', 'price_drop', 'reminder', 'stop']],
                    'product_id'    => ['type' => 'string', 'description' => 'For back_in_stock / price_drop: the piece\'s id or handle, from a search or view.'],
                    'category'      => ['type' => 'string', 'description' => 'For new_arrival: a department or category handle (women, men, children, suits, dresses…), or "all" for the whole shop.'],
                    'target_price'  => ['type' => 'number', 'description' => 'For price_drop: tell them only at or below this price in dollars (optional).'],
                    'message'       => ['type' => 'string', 'description' => 'For reminder: what to remind them of.'],
                    'scheduled_for' => ['type' => 'string', 'description' => 'For reminder: ISO 8601 date and time, in the future.'],
                    'stop_kind'     => ['type' => 'string', 'enum' => ['new_arrival', 'back_in_stock', 'price_drop', 'reminder'], 'description' => 'For stop: which kind to stop; leave out to stop them all.'],
                ],
                'required' => ['type'],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $customerId = $context->customer?->id;
        $phone = $customerId ? null : ($context->extra['whatsapp_phone'] ?? null);
        $type = (string) ($params['type'] ?? '');

        if ($type === 'stop') {
            if (! $customerId && ! $phone) return $this->fail('There are no alerts to stop: nobody is signed in.');

            return $this->ok(['stopped' => Alerts::stop($customerId, $phone, $params['stop_kind'] ?? null)]);
        }
        if (! $customerId && ! $phone) return $this->fail('Alerts are sent by email, so they need a free account: /account/signup. Offer it once; if they would rather not, tell them they can ask you again any time.');

        $r = Alerts::subscribe($customerId, $phone, $type, $params);

        return $r['ok'] ? $this->ok(['set' => true, 'say' => $r['say']]) : $this->fail($r['say']);
    }
}
