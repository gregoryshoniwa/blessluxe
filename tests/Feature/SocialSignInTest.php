<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AccountController;
use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialUser;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * "Continue with Google / Facebook" on Sign in, Create account and the affiliate
 * application: one tap signs in or opens an account and lands back where they were.
 */
class SocialSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.google'   => ['client_id' => 'g', 'client_secret' => 'gs', 'redirect' => 'https://x.test/api/account/oauth/google/callback'],
            'services.facebook' => ['client_id' => 'f', 'client_secret' => 'fs', 'redirect' => 'https://x.test/api/account/oauth/facebook/callback'],
        ]);
    }

    private function fakeUser(?string $email, string $id = 'fb_123', string $name = 'Rudo Moyo'): void
    {
        $user = (new SocialUser)->map(['id' => $id, 'name' => $name, 'email' => $email, 'avatar' => 'https://x.test/a.jpg']);
        $driver = Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $driver->shouldReceive('user')->andReturn($user);
        Socialite::shouldReceive('driver')->with('facebook')->andReturn($driver);
    }

    #[Test]
    public function only_providers_with_keys_are_offered(): void
    {
        $this->getJson('/api/account/oauth/providers')->assertExactJson(['google' => true, 'facebook' => true]);

        config(['services.facebook.client_id' => null]);
        $this->getJson('/api/account/oauth/providers')->assertExactJson(['google' => true, 'facebook' => false]);
        $this->get('/api/account/oauth/facebook')->assertNotFound();
        $this->get('/api/account/oauth/twitter')->assertNotFound();
    }

    #[Test]
    public function facebook_opens_an_account_and_lands_back_on_the_affiliate_page(): void
    {
        $this->get('/api/account/oauth/facebook?next=/affiliate/apply')->assertRedirect();
        $this->fakeUser('rudo@example.test');

        $this->get('/api/account/oauth/facebook/callback?code=abc&state=s')->assertRedirect('/affiliate/apply');

        $c = Customer::where('email', 'rudo@example.test')->first();
        $this->assertSame(['facebook', 'fb_123', 'Rudo'], [$c->oauth_provider, $c->oauth_subject, $c->first_name]);
        $this->assertNotNull($c->email_verified_at);
        $this->assertSame($c->id, Auth::guard('customer')->id());
    }

    #[Test]
    public function an_existing_account_with_that_email_is_signed_in_not_duplicated(): void
    {
        Customer::create(['id' => 'cust_old', 'email' => 'rudo@example.test', 'first_name' => 'Rudo', 'password' => bcrypt('x')]);
        $this->fakeUser('Rudo@Example.test');

        $this->get('/api/account/oauth/facebook/callback?code=abc')->assertRedirect('/account');

        $this->assertSame(1, Customer::count());
        $this->assertSame('cust_old', Auth::guard('customer')->id());
    }

    #[Test]
    public function no_email_or_a_cancel_says_so_in_plain_words_and_keeps_where_they_were_going(): void
    {
        $this->withSession(['oauth.next' => '/affiliate/apply']);
        $this->fakeUser(null);
        $res = $this->get('/api/account/oauth/facebook/callback?code=abc');
        $this->assertStringContainsString('next=%2Faffiliate%2Fapply', $res->headers->get('Location'));
        $this->assertStringContainsString("didn%27t+share+an+email", $res->headers->get('Location'));
        $this->assertSame(0, Customer::count());

        $res = $this->get('/api/account/oauth/facebook/callback?error=access_denied');
        $this->assertStringContainsString('cancelled', urldecode($res->headers->get('Location')));
        $this->assertGuest('customer');
    }

    #[Test]
    public function next_is_only_ever_a_path_on_this_site(): void
    {
        foreach (['https://evil.test', '//evil.test', '/\\evil.test', 'evil.test', '', null, ['x']] as $bad) {
            $this->assertSame('/account', AccountController::safeNext($bad));
        }
        $this->assertSame('/affiliate/apply', AccountController::safeNext('/affiliate/apply'));
        $this->assertSame('/shop/series/ABC?x=1', AccountController::safeNext('/shop/series/ABC?x=1'));
    }
}
