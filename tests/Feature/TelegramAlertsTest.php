<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\User;
use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\AlertSpool;
use App\Monitoring\Server\HealthMonitor;
use App\Monitoring\Server\ServerProbe;
use App\Monitoring\Severity;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Telegram alerts: what is sent, what never is, and that failures never reach the visitor. */
class TelegramAlertsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** How the fake Telegram API behaves: ok, down (502) or throw (network error). */
    private string $telegram = 'ok';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutDefer();

        $this->dir = storage_path('framework/testing/monitoring-'.uniqid());
        config([
            'monitoring.enabled' => true,
            'monitoring.telegram.bot_token' => '123456:SECRET-TOKEN',
            'monitoring.telegram.chat_id' => '-100123',
            'monitoring.telegram.attempts' => 2,
            'monitoring.cache_store' => 'array',
            'monitoring.spool_path' => $this->dir.'/spool',
            'monitoring.server.state_path' => $this->dir.'/state.json',
            'monitoring.disabled' => [],
        ]);
        Http::fake(function ($request) {
            return match ($this->telegram) {
                'down' => Http::response(['ok' => false, 'description' => 'Bad Gateway'], 502),
                'throw' => throw new \RuntimeException('cURL error 28 for '.$request->url()),
                default => Http::response(['ok' => true, 'result' => []]),
            };
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return list<string> texts delivered to Telegram */
    private function sent(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_contains($pair[0]->url(), '/sendMessage') && $pair[1]?->successful())
            ->map(fn ($pair) => $pair[0]['text'])
            ->values()->all();
    }

    private function customer(array $attrs = []): User
    {
        return User::create($attrs + ['name' => 'Rahim Uddin', 'email' => 'rahim@example.com', 'password' => 'secret-pass-123', 'role' => 'customer', 'marketing_opt_in' => false]);
    }

    public function test_registration_sends_one_info_alert_without_the_password(): void
    {
        $this->post('/register', [
            'name' => 'Karim <b>Bold</b>', 'email' => 'karim@example.com',
            'password' => 'TopSecret12345', 'password_confirmation' => 'TopSecret12345', 'terms' => '1',
        ])->assertRedirect();

        $sent = $this->sent();
        $this->assertCount(1, $sent, 'registration, not also a login alert');
        $this->assertStringContainsString('New customer registration', $sent[0]);
        $this->assertStringContainsString('karim@example.com', $sent[0]);
        $this->assertStringContainsString('Karim &lt;b&gt;Bold&lt;/b&gt;', $sent[0], 'customer input is escaped');
        $this->assertStringContainsString('Asia/Dhaka', $sent[0]);
        $this->assertStringNotContainsString('TopSecret12345', $sent[0]);
    }

    public function test_login_success_and_failure_alerts(): void
    {
        $this->customer();

        $this->post('/login', ['email' => 'rahim@example.com', 'password' => 'wrong-password-1']);
        $this->post('/login', ['email' => 'rahim@example.com', 'password' => 'secret-pass-123'])->assertRedirect();

        $sent = implode("\n---\n", $this->sent());
        $this->assertStringContainsString('Failed customer sign-in', $sent);
        $this->assertStringContainsString('Customer signed in', $sent);
        $this->assertStringNotContainsString('wrong-password-1', $sent);
        $this->assertStringNotContainsString('secret-pass-123', $sent);
        $this->assertStringNotContainsString(session()->getId(), $sent);
    }

    public function test_repeated_failures_from_one_ip_raise_a_single_security_warning(): void
    {
        config(['monitoring.security.failed_login_threshold' => 3]);

        foreach (range(1, 5) as $i) {
            $this->post('/login', ['email' => 'nobody'.$i.'@example.com', 'password' => 'x']);
        }

        $texts = $this->sent();
        $this->assertCount(1, array_filter($texts, fn ($t) => str_contains($t, 'Multiple failed sign-in attempts')));
        $this->assertCount(1, array_filter($texts, fn ($t) => str_contains($t, 'many accounts tried from one IP')));
    }

    public function test_admin_login_is_reported_as_security_activity(): void
    {
        $admin = User::create(['name' => 'Boss', 'email' => 'boss@example.com', 'password' => 'secret-pass-123', 'role' => 'admin']);

        event(new Login('web', $admin, false));

        $this->assertStringContainsString('Admin sign-in', $this->sent()[0]);
    }

    public function test_profile_update_lists_changed_fields(): void
    {
        $user = $this->customer();

        $this->actingAs($user)->put('/account/details', ['name' => 'Rahim U', 'email' => 'rahim@example.com', 'phone' => '+8801711111111']);

        $text = $this->sent()[0];
        $this->assertStringContainsString('Customer profile updated', $text);
        $this->assertStringContainsString('name, phone', $text);
        $this->assertStringContainsString('the customer', $text);
    }

    public function test_password_change_sends_one_alert_not_two(): void
    {
        $user = $this->customer();

        $this->actingAs($user)->put('/account/password', [
            'current_password' => 'secret-pass-123', 'password' => 'NewSecret12345', 'password_confirmation' => 'NewSecret12345',
        ]);

        $texts = array_filter($this->sent(), fn ($t) => str_contains($t, 'Customer profile updated'));
        $this->assertCount(1, $texts);
        $this->assertStringNotContainsString('NewSecret12345', implode('', $texts));
    }

    public function test_contact_message_alert(): void
    {
        ContactMessage::create(['name' => 'Ayesha', 'phone' => '+8801700000000', 'subject' => 'Other', 'message' => 'Do you ship to Dhaka?']);

        $this->assertStringContainsString('New contact message', $this->sent()[0]);
        $this->assertStringContainsString('Do you ship to Dhaka?', $this->sent()[0]);
    }

    public function test_disabled_alert_types_are_not_sent(): void
    {
        config(['monitoring.disabled' => ['customer.*']]);

        ContactMessage::create(['name' => 'Ayesha', 'phone' => '+8801700000000', 'subject' => 'Other', 'message' => 'Hello there!!']);

        $this->assertSame([], $this->sent());
    }

    public function test_duplicates_are_held_back_and_counted(): void
    {
        $alerts = app(AlertManager::class);
        $make = fn () => Alert::make('server.test', Severity::Warning, 'Same thing')->dedupe('k', 60);

        $alerts->send($make());
        $alerts->send($make());
        $alerts->send($make());

        $this->assertCount(1, $this->sent());
    }

    public function test_telegram_outage_never_breaks_login_and_the_alert_is_spooled(): void
    {
        $this->telegram = 'down';
        $this->customer();

        $this->post('/login', ['email' => 'rahim@example.com', 'password' => 'secret-pass-123'])
            ->assertRedirect(route('account.overview'));
        $this->assertAuthenticated();
        $this->assertSame(1, app(AlertSpool::class)->count());

        // Telegram is back: the monitor service delivers it, marked as delayed.
        $this->telegram = 'ok';
        $this->assertSame(1, app(AlertManager::class)->flushSpool());
        $this->assertSame(0, app(AlertSpool::class)->count());
        $this->assertStringContainsString('Delayed', $this->sent()[0]);
    }

    public function test_the_bot_token_never_reaches_logs_or_spool(): void
    {
        $this->telegram = 'throw';

        app(AlertManager::class)->deliver(Alert::make('server.test', Severity::Info, 'token check'));

        $this->assertSame(1, app(AlertSpool::class)->count());
        $spool = collect(File::glob($this->dir.'/spool/*.json'))->map(fn ($f) => File::get($f))->implode('');
        $log = collect(File::glob(storage_path('logs/telegram*.log')))->map(fn ($f) => File::get($f))->implode('');
        $this->assertStringNotContainsString('SECRET-TOKEN', $spool.$log);
    }

    public function test_server_error_alert_has_endpoint_and_class_but_no_exception_message(): void
    {
        Route::get('/boom/{token}', fn () => throw new \RuntimeException('password=hunter2 for rahim@example.com'));

        $this->get('/boom/abc123')->assertStatus(500);

        $text = implode('', $this->sent());
        $this->assertStringContainsString('HTTP 500 server error', $text);
        $this->assertStringContainsString('GET /boom/{token}', $text);
        $this->assertStringContainsString('RuntimeException', $text);
        $this->assertStringNotContainsString('hunter2', $text);
        $this->assertStringNotContainsString('abc123', $text);
        $this->assertStringNotContainsString('server error without exception', $text, 'one alert per error');
    }

    public function test_database_connection_errors_are_critical(): void
    {
        Route::get('/db-down', fn () => throw new \PDOException('SQLSTATE[HY000] [2002] Connection refused'));

        $this->get('/db-down')->assertStatus(500);

        $this->assertStringContainsString('CRITICAL</b> · Database connection failure', implode('', $this->sent()));
    }

    public function test_customer_account_in_the_admin_panel_is_an_unauthorized_attempt(): void
    {
        $this->actingAs($this->customer())->get('/admin')->assertForbidden();

        $this->assertStringContainsString('Access to the admin panel refused', implode('', $this->sent()));
    }

    /* ───── Server monitor ───── */

    private function monitor(array $readings): HealthMonitor
    {
        $probe = $this->createMock(ServerProbe::class);
        $probe->method('cpuTimes')->willReturn(['busy' => 0, 'total' => 100]);
        $probe->method('cpuPercent')->willReturn($readings['cpu'] ?? 10.0);
        $probe->method('memory')->willReturn(['percent' => $readings['ram'] ?? 40.0, 'used_mb' => 1600, 'total_mb' => 4000, 'swap_percent' => null]);
        $probe->method('disk')->willReturn(['percent' => 30.0, 'used_gb' => 10.0, 'total_gb' => 40.0]);
        $probe->method('load')->willReturn([1 => 0.2, 5 => 0.2, 15 => 0.2, 'cores' => 1]);
        $probe->method('uptimeSeconds')->willReturn(10000.0);
        $probe->method('network')->willReturn(true);
        $probe->method('website')->willReturn(['up' => $readings['website'] ?? true, 'status' => 200, 'ms' => 100, 'error' => 'HTTP 502']);
        $probe->method('database')->willReturn(['up' => $readings['database'] ?? true, 'ms' => 1, 'error' => 'PDOException']);
        $probe->method('queueBacklog')->willReturn(null);

        return new HealthMonitor($probe, app(AlertManager::class), app(AlertSpool::class));
    }

    private function quietServerConfig(array $confirm): void
    {
        config([
            'monitoring.server.ssl_hosts' => [],
            'monitoring.server.website_urls' => ['https://shop.test/'],
            'monitoring.server.daily_summary_hour' => '',
            'monitoring.server.confirm' => $confirm,
        ]);
    }

    public function test_cpu_alert_needs_consecutive_readings_then_recovers(): void
    {
        $this->quietServerConfig(['cpu' => 3]);

        $this->monitor(['cpu' => 95.0])->run();
        $this->monitor(['cpu' => 95.0])->run();
        $this->assertSame([], $this->sent(), 'two readings are not enough');

        $this->monitor(['cpu' => 95.0])->run();
        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('CRITICAL</b> · High CPU usage', $this->sent()[0]);

        $this->monitor(['cpu' => 95.0])->run();
        $this->assertCount(1, $this->sent(), 'no repeat while it stays critical');

        foreach (range(1, 3) as $i) {
            $this->monitor(['cpu' => 20.0])->run();
        }
        $this->assertCount(2, $this->sent());
        $this->assertStringContainsString('RESOLVED</b> · CPU usage back to normal', $this->sent()[1]);
    }

    public function test_website_and_database_down_detection_and_recovery(): void
    {
        $this->quietServerConfig(['website' => 1, 'database' => 1]);

        $this->monitor(['website' => false, 'database' => false])->run();

        $text = implode("\n", $this->sent());
        $this->assertStringContainsString('Website DOWN', $text);
        $this->assertStringContainsString('Database connection failure', $text);

        $this->monitor([])->run();
        $this->assertCount(4, $this->sent(), 'two problems, two recoveries');
    }

    public function test_ram_simulation_through_the_command(): void
    {
        config(['monitoring.server.ssl_hosts' => [], 'monitoring.server.website_urls' => []]);

        $this->artisan('monitor:run', ['--simulate' => 'ram=93,database=up,network=up'])->assertSuccessful();
        $this->assertStringContainsString('[SIMULATION] High RAM usage', implode('', $this->sent()));

        $this->artisan('monitor:run', ['--simulate' => 'ram=40,database=up,network=up'])->assertSuccessful();
        $this->assertStringContainsString('RAM usage back to normal', implode('', $this->sent()));
    }
}
