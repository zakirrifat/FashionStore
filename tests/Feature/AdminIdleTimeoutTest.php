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

        Auth::login($this->admin); // as the admin sign-in page does after the password and code
        $this->get('/admin')->assertOk();
    }

    public function test_team_accounts_cannot_skip_the_authenticator_code_through_the_shop_sign_in(): void
    {
        config(['app.admin_require_2fa' => true]);
        $staff = User::factory()->create(['role' => 'staff']);
        foreach ([$this->admin, $staff] as $user) {
            $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

            $this->post('/login', ['email' => $user->email, 'password' => 'password', 'remember' => '1'])
                ->assertRedirect('/admin/login');
            $this->assertGuest();
            $this->get('/admin')->assertRedirect('/admin/login');
        }

        // A wrong password gets the usual message, the same as for a customer.
        $this->post('/login', ['email' => $staff->email, 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $customer = User::factory()->create(['role' => 'customer']);
        $this->flushSession(); // forget the /admin page visited above, so sign-in goes to the account page
        $this->post('/login', ['email' => $customer->email, 'password' => 'password'])->assertRedirect(route('account.overview'));
        $this->assertAuthenticatedAs($customer);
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
