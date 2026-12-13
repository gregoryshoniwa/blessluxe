<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * After a deploy, a tab still open on the old build asks for page files that are gone.
 * They must be a real 404 — not the shop's HTML page with a 200, which the browser
 * refuses as a script and the reload-to-recover in stale-build.js can't tell apart.
 */
class StaleBuildTest extends TestCase
{
    #[Test]
    public function a_build_file_that_is_gone_is_a_404_not_the_shop_page(): void
    {
        $this->get('/build/assets/Home-gone1234.js')->assertNotFound();
        $this->get('/builder-tips')->assertOk(); // only the build folder is left out
    }
}
