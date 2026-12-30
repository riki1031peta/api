<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class RememberLoginTest extends TestCase
{
    use RefreshDatabase;

    private function login(User $user, array $extra = [])
    {
        return $this->withHeader('Referer', 'http://localhost:3000/')
            ->postJson('/api/login', ['email' => $user->email, 'password' => 'password', ...$extra])
            ->assertOk();
    }

    private function rememberCookie(): string
    {
        return Auth::guard('web')->getRecallerName();
    }

    /** セッションが切れた状態にして、残っているクッキーだけで開き直す */
    private function reopenWith(string $value)
    {
        $this->flushSession();
        Auth::forgetGuards();

        return $this->withCredentials()
            ->withCookie($this->rememberCookie(), $value)
            ->withHeader('Referer', 'http://localhost:3000/')
            ->getJson('/api/user');
    }

    public function test_remembered_user_stays_logged_in_after_the_session_expires(): void
    {
        $user = User::factory()->create();
        $cookie = $this->login($user, ['remember' => true])->getCookie($this->rememberCookie());

        $this->assertNotNull($cookie);
        $this->reopenWith($cookie->getValue())->assertOk()->assertJsonPath('id', $user->id);
    }

    public function test_login_is_not_remembered_unless_chosen(): void
    {
        $this->login(User::factory()->create())->assertCookieMissing($this->rememberCookie());
    }

    public function test_logout_forgets_only_the_current_device(): void
    {
        $user = User::factory()->create();
        $cookie = $this->login($user, ['remember' => true])->getCookie($this->rememberCookie());

        $this->withCredentials()
            ->withCookie($this->rememberCookie(), $cookie->getValue())
            ->postJson('/api/logout')->assertOk()->assertCookieExpired($this->rememberCookie());
        $this->reopenWith($cookie->getValue())->assertOk();
    }
}
