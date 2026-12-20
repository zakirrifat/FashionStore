<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\User;
use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Team accounts are locked after 5 wrong passwords / authenticator codes, until an admin unlocks them. */
class AdminLockoutTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['app.admin_lockout_attempts' => 5, 'app.admin_lockout_decay_hours' => 24]);
        $this->admin = User::factory()->create(['role' => 'admin', 'email' => 'boss@example.com', 'password' => 'right-password']);
    }

    private function signIn(string $password, string $email = 'boss@example.com'): Testable
    {
        return Livewire::test(Login::class)
            ->fillForm(['email' => $email, 'password' => $password])
            ->call('authenticate');
    }

    private function wrongPasswords(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->signIn('wrong-password')->assertHasFormErrors(['email']);
        }
        $this->travel(2)->minutes(); // past Filament's 5-per-minute sign-in limit
    }

    private function withAuthenticator(User $user): User
    {
        $user->saveAppAuthenticationSecret(self::SECRET);
        $user->saveAppAuthenticationRecoveryCodes([Hash::make('recovery-one'), Hash::make('recovery-two')]);

        return $user;
    }

    private function wrongCode(): string
    {
        $code = (new Google2FA)->getCurrentOtp(self::SECRET);

        return strtr($code, '0123456789', '5678901234');
    }

    /* ───── Wrong passwords ───── */

    public function test_five_wrong_admin_passwords_lock_the_account(): void
    {
        $this->wrongPasswords(4);
        $this->assertFalse($this->admin->fresh()->isLocked());
        $this->assertSame(4, $this->admin->fresh()->failed_login_attempts);

        $this->wrongPasswords(1);
        $admin = $this->admin->fresh();
        $this->assertTrue($admin->isLocked());
        $this->assertSame('password', $admin->locked_reason);

        // The right password no longer gets in, and says why.
        $this->signIn('right-password')->assertHasErrors(['data.email']);
        $this->assertGuest();
        $this->assertSame(5, $this->admin->fresh()->failed_login_attempts);
        $this->assertDatabaseHas('activity_log', ['event' => 'admin.locked', 'subject_id' => $this->admin->id]);
    }

    public function test_locking_rotates_the_remember_token_and_alerts_other_admins(): void
    {
        $this->admin->forceFill(['remember_token' => 'old-token'])->save();
        $other = User::factory()->create(['role' => 'admin']);
        $staff = User::factory()->create(['role' => 'staff']);

        $this->wrongPasswords(5);

        $this->assertNotSame('old-token', $this->admin->fresh()->remember_token);
        $this->assertSame(1, $other->notifications()->where('data->admin_key', 'locked:'.$this->admin->id)->count());
        $this->assertSame(0, $staff->notifications()->count());
        $this->assertSame(0, $this->admin->notifications()->count());
    }

    public function test_a_wrong_password_on_a_locked_account_shows_the_normal_error(): void
    {
        $this->admin->forceFill(['locked_at' => now(), 'failed_login_attempts' => 5])->save();

        $this->signIn('wrong-password')
            ->assertHasFormErrors(['email' => __('filament-panels::auth/pages/login.messages.failed')]);
        $this->assertSame(5, $this->admin->fresh()->failed_login_attempts);
    }

    public function test_customers_are_never_locked(): void
    {
        $customer = User::factory()->create(['role' => 'customer', 'email' => 'shopper@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->signIn('wrong-password', 'shopper@example.com');
        }

        $this->assertFalse($customer->fresh()->isLocked());
        $this->assertSame(0, $customer->fresh()->failed_login_attempts);
    }

    public function test_old_failures_stop_counting_after_the_decay_window(): void
    {
        $this->wrongPasswords(4);
        $this->travel(25)->hours();
        $this->wrongPasswords(1);

        $admin = $this->admin->fresh();
        $this->assertFalse($admin->isLocked());
        $this->assertSame(1, $admin->failed_login_attempts);
    }

    public function test_successful_admin_sign_in_clears_the_counter(): void
    {
        $this->wrongPasswords(3);

        $this->signIn('right-password')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->admin);

        $admin = $this->admin->fresh();
        $this->assertSame(0, $admin->failed_login_attempts);
        $this->assertNull($admin->last_failed_login_at);
    }

    /* ───── Wrong authenticator codes ───── */

    public function test_five_wrong_codes_after_a_correct_password_lock_the_account(): void
    {
        $this->withAuthenticator($this->admin);

        $page = $this->signIn('right-password')->assertSet('userUndertakingMultiFactorAuthentication', fn ($v) => filled($v));

        for ($i = 0; $i < 4; $i++) {
            $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate')
                ->assertHasErrors(['data.multiFactor.app.code']);
        }
        $this->assertSame(4, $this->admin->fresh()->failed_login_attempts);

        $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->assertHasErrors(['data.email']);

        $admin = $this->admin->fresh();
        $this->assertTrue($admin->isLocked());
        $this->assertSame('2fa', $admin->locked_reason);
        $this->assertGuest();
    }

    public function test_a_wrong_code_says_how_many_attempts_are_left(): void
    {
        $this->withAuthenticator($this->admin);
        $this->wrongPasswords(2);

        $page = $this->signIn('right-password');
        $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate')
            ->assertHasErrors(['data.multiFactor.app.code'])
            ->assertSee('2 attempts left before this account is locked.');

        $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate')
            ->assertSee('1 attempt left before this account is locked.');
    }

    public function test_a_wrong_code_sends_a_telegram_alert(): void
    {
        $this->withAuthenticator($this->admin);
        $alerts = $this->spy(AlertManager::class);

        $this->signIn('right-password')
            ->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate');

        $alerts->shouldHaveReceived('send')->withArgs(fn (Alert $alert) => $alert->type === 'security.admin_2fa_failed'
            && $alert->fields['Failed attempts'] === '1 (locks at 5)'
            && str_contains($alert->fields['Account'], '#'.$this->admin->id))->once();
    }

    public function test_the_password_form_mentions_the_limit_for_everyone(): void
    {
        Livewire::test(Login::class)->assertSee('Team accounts are locked after 5 failed sign-in attempts.');

        // A wrong password never reveals a count, for team or unknown emails alike.
        $this->signIn('wrong-password')->assertDontSee('attempts left')->assertDontSee('attempt left');
        $this->signIn('wrong-password', 'nobody@example.com')->assertDontSee('attempts left');
    }

    public function test_wrong_recovery_codes_count_too(): void
    {
        $this->withAuthenticator($this->admin);
        $page = $this->signIn('right-password');

        $page->set('data.multiFactor.app.useRecoveryCode', true)
            ->set('data.multiFactor.app.recoveryCode', 'not-a-recovery-code')
            ->call('authenticate');

        $this->assertSame(1, $this->admin->fresh()->failed_login_attempts);
    }

    public function test_an_empty_code_is_not_counted(): void
    {
        $this->withAuthenticator($this->admin);
        $this->signIn('right-password')->call('authenticate')->assertHasErrors(['data.multiFactor.app.code']);

        $this->assertSame(0, $this->admin->fresh()->failed_login_attempts);
    }

    public function test_wrong_passwords_and_wrong_codes_add_up(): void
    {
        $this->withAuthenticator($this->admin);
        $this->wrongPasswords(3);

        $page = $this->signIn('right-password');
        $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate');
        $this->assertFalse($this->admin->fresh()->isLocked());
        $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate');

        $this->assertTrue($this->admin->fresh()->isLocked());
    }

    public function test_a_correct_code_cannot_finish_signing_in_once_the_account_is_locked(): void
    {
        $this->withAuthenticator($this->admin);
        $page = $this->signIn('right-password');

        // Locked (e.g. by someone else's guesses) while this person was on the code step.
        $this->admin->forceFill(['locked_at' => now()])->save();

        $page->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp(self::SECRET))->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', null)
            ->assertHasErrors(['data.email']);
        $this->assertGuest();
    }

    public function test_correct_code_signs_in_and_clears_failures(): void
    {
        $this->withAuthenticator($this->admin);
        $this->wrongPasswords(2);

        $page = $this->signIn('right-password');
        $page->set('data.multiFactor.app.code', $this->wrongCode())->call('authenticate');
        $page->set('data.multiFactor.app.code', (new Google2FA)->getCurrentOtp(self::SECRET))->call('authenticate')
            ->assertHasNoErrors();

        $this->assertAuthenticatedAs($this->admin);
        $this->assertSame(0, $this->admin->fresh()->failed_login_attempts);
    }

    /* ───── Shop sign-in page ───── */

    public function test_wrong_staff_passwords_on_the_shop_login_count(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'boss@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        }

        $this->assertTrue($this->admin->fresh()->isLocked());
    }

    public function test_a_locked_account_is_not_sent_on_from_the_shop_login(): void
    {
        $this->admin->forceFill(['locked_at' => now(), 'failed_login_attempts' => 5])->save();

        $this->from('/login')->post('/login', ['email' => 'boss@example.com', 'password' => 'right-password'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => 'The email or password is incorrect.']);

        $this->assertGuest();
        $this->assertTrue($this->admin->fresh()->isLocked());
    }

    public function test_correct_shop_password_does_not_clear_failures(): void
    {
        $this->post('/login', ['email' => 'boss@example.com', 'password' => 'wrong']);
        $this->post('/login', ['email' => 'boss@example.com', 'password' => 'right-password'])
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertSame(1, $this->admin->fresh()->failed_login_attempts);
    }

    /* ───── Existing sessions ───── */

    public function test_a_locked_admin_is_signed_out_on_the_next_request(): void
    {
        $this->actingAs($this->admin)->get('/admin')->assertOk();

        $this->admin->forceFill(['locked_at' => now()])->save();

        $this->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest();
    }

    /* ───── Unlocking ───── */

    public function test_another_admin_can_unlock_and_the_user_can_sign_in_again(): void
    {
        $this->wrongPasswords(5);
        $locked = $this->admin->fresh();
        $other = User::factory()->create(['role' => 'admin']);

        $this->actingAs($other);
        Livewire::test(ListUsers::class)
            ->assertTableActionVisible('unlock', $locked)
            ->callTableAction('unlock', $locked);

        $this->assertFalse($locked->fresh()->isLocked());
        $this->assertSame(0, $locked->fresh()->failed_login_attempts);
        $this->assertDatabaseHas('activity_log', ['event' => 'admin.unlocked', 'subject_id' => $locked->id, 'causer_id' => $other->id]);
        $this->assertSame(0, $other->unreadNotifications()->where('data->admin_key', 'locked:'.$locked->id)->count());

        auth()->logout();
        $this->signIn('right-password')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($locked);
    }

    public function test_unlock_is_hidden_for_active_accounts_and_for_yourself(): void
    {
        $active = User::factory()->create(['role' => 'staff']);

        $this->actingAs($this->admin);
        Livewire::test(ListUsers::class)->assertTableActionHidden('unlock', $active);
    }

    public function test_staff_cannot_open_the_users_screen_to_unlock(): void
    {
        $staff = User::factory()->create(['role' => 'staff']);

        $this->actingAs($staff)->get('/admin/users')->assertForbidden();
    }

    public function test_artisan_command_unlocks_accounts(): void
    {
        $this->admin->forceFill(['locked_at' => now(), 'failed_login_attempts' => 5, 'locked_reason' => 'password'])->save();
        $staff = User::factory()->create(['role' => 'staff']);
        $staff->forceFill(['locked_at' => now(), 'failed_login_attempts' => 5])->save();

        $this->assertSame(0, Artisan::call('admin:unlock', ['email' => 'BOSS@example.com']));
        $this->assertFalse($this->admin->fresh()->isLocked());
        $this->assertTrue($staff->fresh()->isLocked());

        Artisan::call('admin:unlock', ['--all' => true]);
        $this->assertFalse($staff->fresh()->isLocked());
        $this->assertDatabaseHas('activity_log', ['event' => 'admin.unlocked', 'subject_id' => $staff->id]);
    }

    public function test_clearing_the_columns_in_the_database_allows_sign_in(): void
    {
        $this->wrongPasswords(5);

        DB::table('users')->where('email', 'boss@example.com')->update([
            'failed_login_attempts' => 0, 'locked_at' => null, 'locked_reason' => null, 'remember_token' => null,
        ]);

        $this->signIn('right-password')->assertHasNoFormErrors();
        $this->assertAuthenticatedAs($this->admin);
    }

    public function test_lock_columns_cannot_be_mass_assigned(): void
    {
        $this->admin->update(['locked_at' => now(), 'failed_login_attempts' => 9, 'locked_reason' => 'x']);

        $this->assertFalse($this->admin->fresh()->isLocked());
        $this->assertSame(0, $this->admin->fresh()->failed_login_attempts);
    }
}
