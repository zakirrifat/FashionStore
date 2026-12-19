<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminIdleTimeout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminIdleTimeoutTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.admin_idle_timeout' => 30]);
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    public function test_admin_stays_signed_in_while_active(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk();

        $this->travel(29)->minutes();
        $this->get('/admin')->assertOk();

        // The clock restarted at the last request, so 58 minutes after sign-in is still fine.
        $this->travel(29)->minutes();
        $this->get('/admin')->assertOk();
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_admin_is_signed_out_after_thirty_idle_minutes(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk();

        $this->travel(31)->minutes();
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest();

        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_timeout_can_be_turned_off(): void
    {
        config(['app.admin_idle_timeout' => 0]);
        $this->actingAs($this->admin)->get('/admin')->assertOk();

        $this->travel(5)->hours();
        $this->get('/admin')->assertOk();
    }

    public function test_keep_me_signed_in_cookie_does_not_skip_the_timeout(): void
    {
        $this->admin->forceFill(['remember_token' => $token = Str::random(60)])->save();
        $cookie = Auth::guard()->getRecallerName();
        $value = $this->admin->id.'|'.$token.'|'.$this->admin->getAuthPassword();

        // A new browser session restored from the remember cookie must sign in with the password.
        $this->withCookie($cookie, $value)->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_remembered_session_on_the_shop_still_needs_a_password_for_admin(): void
    {
        $this->admin->forceFill(['remember_token' => $token = Str::random(60)])->save();
        $cookie = Auth::guard()->getRecallerName();
        $value = $this->admin->id.'|'.$token.'|'.$this->admin->getAuthPassword();

        $this->withCookie($cookie, $value)->get('/')->assertOk();
        $this->assertAuthenticatedAs($this->admin);

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    public function test_password_sign_in_starts_a_fresh_clock(): void
    {
        $this->withSession([AdminIdleTimeout::LAST_ACTIVE => now()->subHours(3)->timestamp]);

        $this->post('/login', ['email' => $this->admin->email, 'password' => 'password'])->assertRedirect();
        $this->get('/admin')->assertOk();
    }

    public function test_background_polling_does_not_count_as_activity(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk();
        $started = session(AdminIdleTimeout::LAST_ACTIVE);
        $this->travel(10)->minutes();

        $poll = ['components' => [
            ['snapshot' => '{}', 'updates' => [], 'calls' => []],
            ['snapshot' => '{}', 'updates' => [], 'calls' => [['method' => 'updateChartData', 'params' => []]]],
        ]];
        $this->runMiddleware($poll);
        $this->assertSame($started, session(AdminIdleTimeout::LAST_ACTIVE));

        $click = ['components' => [['snapshot' => '{}', 'updates' => [], 'calls' => [['method' => 'markAllAsRead', 'params' => []]]]]];
        $this->runMiddleware($click);
        $this->assertSame(now()->timestamp, session(AdminIdleTimeout::LAST_ACTIVE));

        $typing = ['components' => [['snapshot' => '{}', 'updates' => ['data.name' => 'Linen shirt'], 'calls' => []]]];
        $this->travel(1)->minutes();
        $this->runMiddleware($typing);
        $this->assertSame(now()->timestamp, session(AdminIdleTimeout::LAST_ACTIVE));
    }

    public function test_a_poll_after_the_timeout_sends_the_tab_to_sign_in(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk();
        $this->travel(31)->minutes();

        $response = $this->runMiddleware(['components' => [['snapshot' => '{}', 'updates' => [], 'calls' => []]]]);

        $this->assertTrue($response->isRedirect(route('filament.admin.auth.login')));
        $this->assertGuest();
    }

    private function runMiddleware(array $payload): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/livewire/update', 'POST', server: [
            'HTTP_X_LIVEWIRE' => '1',
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode($payload));
        $request->setLaravelSession(app('session.store'));

        return (new AdminIdleTimeout)->handle($request, fn () => response('ok'));
    }
}
