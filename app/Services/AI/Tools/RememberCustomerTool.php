<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WhatsApp only (see ToolRegistry::CHANNEL_ONLY): keep what a person told LUXE
 * about themselves against their phone number, so the next chat from that
 * number knows their name, their sizes and what they were looking for.
 *
 * A contact is a phone number, not a customer — most have no account, so the
 * account-side memory (ai_customer_memories) has nowhere to hang this. Notes
 * are short, capped, and never hold payment details or anything sensitive: the
 * tool refuses the obvious ones, and the prompt tells her not to send them.
 */
class RememberCustomerTool extends AiTool
{
    public const MAX_NOTES = 20;

    public function definition(): array
    {
        return [
            'name' => 'remember_customer',
            'description' => 'CALL THIS whenever the person tells you something about themselves — it is the only way anything is remembered. Keeps it for future chats: their name, sizes, colours or styles they like, what they are shopping for, their budget. Never payment details, passwords, ID numbers or health information.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'name' => ['type' => 'string', 'description' => 'Their name, if they just told you it.'],
                    'note' => ['type' => 'string', 'description' => 'One short fact in plain words, e.g. "wears size 44 in suits" or "shopping for a wedding in March".'],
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

        $patch = [];
        $name = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) ($params['name'] ?? '')))), 80, '');
        if ($name !== '' && preg_match('/\p{L}/u', $name)) $patch['name'] = $name;

        $note = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) ($params['note'] ?? '')))), 200, '…');
        if ($note !== '') {
            // A card number, a PIN or a password is never a preference.
            if (preg_match('/\b(?:\d[ -]?){12,19}\b|\b(?:pin|password|passcode|cvv|card number)\b/i', $note)) return $this->fail('That looks like payment or security information — never store it. Tell them not to send such details in chat.');
            $notes = array_values(array_filter((array) json_decode((string) ($contact->notes ?? ''), true), 'is_string'));
            if (! in_array(Str::lower($note), array_map([Str::class, 'lower'], $notes), true)) $notes[] = $note;
            $patch['notes'] = json_encode(array_slice($notes, -self::MAX_NOTES));      // the newest are kept
        }
        if (! $patch) return $this->fail('Nothing to remember: pass a name or a note.');

        DB::table('whatsapp_contacts')->where('phone', $phone)->update($patch + ['updated_at' => now()]);

        return $this->ok(['remembered' => true]);
    }
}
