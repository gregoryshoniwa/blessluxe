<?php

namespace App\Services\AI\Tools;

use App\Services\AI\AgentContext;
use App\Services\TutorialLibrary;

/**
 * WhatsApp only (ToolRegistry::CHANNEL_ONLY): send a short how-to video from the tutorial
 * library. With no id it lists what this person may be sent; with an id it is queued and goes
 * out right after her reply. Who may get which video is TutorialLibrary's decision, not hers.
 */
class SendTutorialTool extends AiTool
{
    public function definition(): array
    {
        return [
            'name' => 'send_tutorial',
            'description' => 'Send a short how-to video on WhatsApp when someone asks how something works (holding a size in a series, paying, collecting, listing as an affiliate…). Call with no id first to see the videos you may send and what each answers; then call with the id of the ONE that fits. It is sent right after your reply — say a short video is coming.',
            'parameters' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'string', 'description' => 'The video to send, from the list this tool gives when called with no id.'],
                ],
            ],
        ];
    }

    public function execute(array $params, AgentContext $context): array
    {
        $phone = $context->extra['whatsapp_phone'] ?? null;
        if (! $phone) return $this->fail('Videos can only be sent in a WhatsApp chat.');

        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            $offer = TutorialLibrary::offerFor($phone);
            return $offer
                ? $this->ok(['videos' => $offer, 'note' => 'Pick the one that answers what they asked, and call send_tutorial again with its id.'])
                : $this->ok(['videos' => [], 'note' => 'There is no video for this yet — explain it in words, step by step.']);
        }
        $r = TutorialLibrary::queue($phone, $id);
        if (is_string($r)) return $this->fail($r);

        return $this->ok(['queued' => true, 'title' => $r['title'], 'link' => $r['link'],
            'note' => 'The video itself goes out right after your reply — tell them a short video is coming.' . ($r['link'] ? ' You may also give the link, for watching again or sharing with someone.' : ' Do not invent a link to it.')]);
    }
}
