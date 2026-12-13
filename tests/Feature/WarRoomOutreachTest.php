<?php

namespace Tests\Feature;

use App\Services\AI\ShopKnowledge;
use App\Services\WarRoom\Outreach;
use App\Services\WarRoom\Tools;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Outreach: the room keeps PUBLIC places and businesses with a first line for a
 * person to send — never the people in a group, never an advert, and it sends nothing.
 */
class WarRoomOutreachTest extends TestCase
{
    use RefreshDatabase;

    private const LINE = 'Hello, this is BLESSLUXE in Harare. I saw you bring in suits from Istanbul as series — how do your buyers usually reserve a size?';

    private function lead(array $over = []): array
    {
        return $over + ['kind' => 'seller', 'name' => 'Harare Suits Direct', 'platform' => 'Facebook', 'link' => 'https://facebook.com/hararesuits',
            'about' => 'Sells men\'s suits in series from Turkey.', 'opener' => self::LINE, 'contact' => '0771 234 567'];
    }

    #[Test]
    public function a_place_is_kept_with_a_line_that_is_a_conversation_not_an_advert(): void
    {
        $m = (object) ['id' => 's1', 'name' => 'Tari'];

        $this->assertTrue(Outreach::save($m, $this->lead())['saved']);
        $row = Outreach::all()[0];
        $this->assertSame('+771234567', $row['contact']);
        $this->assertSame('new', $row['status']);
        // The same page twice is one line.
        Outreach::save($m, $this->lead(['name' => 'Again']));
        $this->assertCount(1, Outreach::all());

        // A group or a channel keeps NO contact — whoever's number it was.
        Outreach::save($m, $this->lead(['kind' => 'group', 'link' => 'https://facebook.com/groups/zimseries', 'contact' => '+263772000111']));
        $this->assertNull(Outreach::all()[0]['contact']);

        foreach ([
            'no question'   => 'Hello, this is BLESSLUXE in Harare. We sell suits in series and you should join us today.',
            'a link'        => 'Hello from BLESSLUXE — have you seen blessluxe.com/shop/series? What do you think?',
            'a price'       => 'Hello from BLESSLUXE. Our suits are $93 in a series — would your buyers like that?',
            'not saying who' => 'Hi, I am a buyer in your group. How do people reserve a size here, is it safe?',
            'an accusation' => 'Hello from BLESSLUXE. Tired of scammers in groups? Would you like a safer way?',
            'pressure'      => 'Hello from BLESSLUXE. Hurry, our series is nearly full — do you want a size?',
        ] as $what => $bad) {
            $this->assertNotNull(Outreach::problem($bad), $what);
            $this->assertArrayHasKey('error', Outreach::save($m, $this->lead(['link' => 'https://facebook.com/x' . md5($what), 'opener' => $bad])), $what);
        }
        $this->assertNull(Outreach::problem(self::LINE));
        // No public page, no line on the list.
        $this->assertArrayHasKey('error', Outreach::save($m, $this->lead(['link' => 'chat.whatsapp.com/abc'])));
    }

    #[Test]
    public function nothing_in_it_can_send_and_the_comparison_names_no_rival(): void
    {
        $code = file_get_contents(app_path('Services/WarRoom/Outreach.php'));
        $this->assertDoesNotMatchRegularExpression('/WhatsApp::|Messenger::|Mail::|Http::|TelegramTell::/', $code);

        // The three tools exist, two of them only read and one only writes the list.
        $this->assertSame('read', Tools::TOOLS['find_communities']['kind']);
        $this->assertSame('read', Tools::TOOLS['our_case']['kind']);
        $this->assertSame('note', Tools::TOOLS['save_outreach_lead']['kind']);
        $this->assertStringContainsString('never', Tools::TOOLS['find_communities']['description']);

        $case = ShopKnowledge::versusGroupChats();
        $this->assertStringContainsString('nobody pays to join', $case);
        $this->assertStringContainsString('Never name another business', $case);
    }

    #[Test]
    public function the_owner_reads_marks_and_removes_a_line(): void
    {
        $admin = \App\Models\User::factory()->create(['role' => 'admin', 'is_active' => true]);
        Outreach::save((object) ['id' => 's1', 'name' => 'Tari'], $this->lead());
        $id = Outreach::all()[0]['id'];

        $this->getJson('/api/admin/war-room/outreach')->assertUnauthorized();
        $this->actingAs($admin)->getJson('/api/admin/war-room/outreach')->assertOk()->assertJsonPath('leads.0.name', 'Harare Suits Direct');
        $this->actingAs($admin)->putJson("/api/admin/war-room/outreach/{$id}", ['status' => 'contacted'])->assertOk()->assertJsonPath('leads.0.status', 'contacted');
        $this->actingAs($admin)->putJson("/api/admin/war-room/outreach/{$id}", ['status' => 'sold'])->assertOk()->assertJsonPath('leads.0.status', 'contacted');
        $this->actingAs($admin)->deleteJson("/api/admin/war-room/outreach/{$id}")->assertOk()->assertJsonCount(0, 'leads');
    }
}
