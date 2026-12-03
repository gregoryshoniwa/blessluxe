<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;
use App\Services\Notifications;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp only (see ToolRegistry::CHANNEL_ONLY): the shopper wants a person,
 * or has a problem LUXE can't settle. Flags the chat in the staff inbox, rings
 * the admin bell once per request, and LUXE steps back until staff hand it back.
 */
class AskForPersonTool extends AiTool
{
    public function definition(): array
    {
        return [
            'name' => 'ask_for_person',
            'description' => 'Hand this WhatsApp chat to a member of the BLESSLUXE team. Use when the shopper asks for a person, is upset, or has a payment, refund or delivery problem you cannot solve with your other tools.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'reason' => ['type' => 'string', 'description' => 'One short line for the team: what the shopper needs.'],
                ],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $phone = $context->extra['whatsapp_phone'] ?? null;
        if (! $phone) return $this->fail('This only works in a WhatsApp chat.');

        $contact = DB::table('whatsapp_contacts')->where('phone', $phone)->first();
        if (! $contact) return $this->fail('Unknown chat.');

        if (! $contact->needs_human_at) {
            DB::table('whatsapp_contacts')->where('phone', $phone)->update(['needs_human_at' => now(), 'updated_at' => now()]);
            $reason = trim((string) ($params['reason'] ?? '')) ?: 'Asked for a person.';
            Notifications::forAllAdmins('whatsapp_human', 'WhatsApp: ' . ($contact->name ?: '+' . $phone) . ' needs a person', mb_substr($reason, 0, 200), '/admin/whatsapp?chat=' . $phone);
        }

        return $this->ok(['handed_over' => true, 'say' => 'Tell them a member of the team has been told and will reply in this chat. Do not promise a time.']);
    }
}
