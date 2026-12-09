<?php

namespace Tests\Feature;

use App\Models\Persona;
use App\Services\Agents\Personas;
use App\Services\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** A stylist's sheet gets a face close-up, sent beside it so a video keeps her face. */
class PersonaFaceTest extends TestCase
{
    use RefreshDatabase;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config(['media.disk' => null, 'services.google_ai.key' => 'k']);
        putenv('GOOGLE_AI_API_KEY=test-key');
        $_ENV['GOOGLE_AI_API_KEY'] = $_SERVER['GOOGLE_AI_API_KEY'] = 'test-key';
        Http::fake(function () {
            $this->calls++;

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => '[{"box_2d": [200, 400, 600, 600]}]']]]]], 'usageMetadata' => ['promptTokenCount' => 300, 'candidatesTokenCount' => 20]]);
        });
    }

    private function persona(int $w, int $h): Persona
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($im);

        return Persona::create(['name' => 'Tari', 'gender' => 'woman', 'look' => '', 'status' => 'active', 'portrait_url' => Media::put('agents/personas/x', 'jpg', (string) ob_get_clean())]);
    }

    #[Test]
    public function a_sheet_gets_a_square_close_up_once_and_a_new_face_throws_it_away(): void
    {
        $p = $this->persona(1600, 900);

        $r = Personas::faceRef($p);
        $this->assertNotNull($r);
        $d = getimagesizefromstring(base64_decode($r['base64']));
        $this->assertSame([1024, 1024], [$d[0], $d[1]]);
        $kept = $p->fresh()->face_url;
        $this->assertTrue(Media::exists($kept));

        // Kept: the next video doesn't ask again.
        $before = $this->calls;
        $this->assertNotNull(Personas::faceRef($p->fresh()));
        $this->assertSame($before, $this->calls);

        // A new approved face: the old close-up goes with the old face.
        $p = $p->fresh();
        $p->update(['preview_url' => Media::put('agents/personas/x', 'jpg', 'new')]);
        Personas::approve($p);
        $this->assertNull($p->fresh()->face_url);
        $this->assertFalse(Media::exists($kept));
    }

    #[Test]
    public function an_ordinary_portrait_is_already_a_face_and_no_answer_is_never_a_failure(): void
    {
        $this->assertNull(Personas::faceRef($this->persona(900, 1200)));
        $this->assertSame(0, $this->calls);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(fn () => Http::response(['error' => ['message' => 'no']], 500));
        $this->assertNull(Personas::faceRef($this->persona(1600, 900)));
    }
}
