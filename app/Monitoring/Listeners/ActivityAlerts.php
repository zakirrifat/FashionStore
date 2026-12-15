<?php

namespace App\Monitoring\Listeners;

use App\Models\ContactMessage;
use App\Models\PriceEnquiry;
use App\Models\User;
use App\Monitoring\Alert;
use App\Monitoring\AlertManager;
use App\Monitoring\RequestContext;
use App\Monitoring\Severity;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Customer activity and security alerts, driven by Laravel's own auth and model events,
 * so the shop's controllers did not need to change. Every handler is wrapped: a failure here
 * never reaches the visitor. Passwords, reset tokens and session ids are never read.
 */
class ActivityAlerts
{
    public function __construct(private AlertManager $alerts) {}

    public function register(): void
    {
        Event::listen(Registered::class, fn (Registered $e) => $this->safely(fn () => $this->registered($e)));
        Event::listen(Login::class, fn (Login $e) => $this->safely(fn () => $this->login($e)));
        Event::listen(Failed::class, fn (Failed $e) => $this->safely(fn () => $this->failed($e)));
        Event::listen(PasswordResetLinkSent::class, fn (PasswordResetLinkSent $e) => $this->safely(fn () => $this->resetRequested($e)));
        Event::listen(PasswordReset::class, fn (PasswordReset $e) => $this->safely(fn () => $this->resetCompleted($e)));

        User::updated(fn (User $user) => $this->safely(fn () => $this->profileUpdated($user)));
        ContactMessage::created(fn (ContactMessage $m) => $this->safely(fn () => $this->contactMessage($m)));
        PriceEnquiry::created(fn (PriceEnquiry $e) => $this->safely(fn () => $this->priceEnquiry($e)));
    }

    /* ───────── Customers ───────── */

    private function registered(Registered $event): void
    {
        $user = $event->user;
        if (! $user instanceof User || $user->isStaff()) {
            return;
        }

        $this->alerts->send($this->withRequest(Alert::make('customer.registered', Severity::Info, 'New customer registration', RequestContext::source())
            ->field('Name', $user->name)
            ->field('Email', $this->alerts->email($user->email))
            ->field('Customer ID', '#'.$user->id)
            ->field('Newsletter consent', (bool) $user->marketing_opt_in)));
    }

    private function login(Login $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }
        $ip = (string) RequestContext::ip();

        // A customer account used on the admin sign-in form (Filament signs it out again at once).
        if (RequestContext::isAdminArea() && ! $user->isStaff()) {
            $this->alerts->send($this->withRequest(Alert::make('security.unauthorized', Severity::Warning, 'Customer account tried to sign in to the admin panel', 'admin panel')
                ->field('Account', $user->name.' (#'.$user->id.')')
                ->field('Email', $this->alerts->email($user->email)))
                ->dedupe('admin-login:'.$user->id, 3600));

            return;
        }

        $failures = (int) $this->alerts->cache()->get($this->failKey($ip), 0);
        if ($ip !== '' && $failures >= (int) config('monitoring.security.failed_login_threshold', 5)) {
            $this->alerts->send($this->withRequest(Alert::make('security.login_after_failures', Severity::Warning, 'Successful sign-in after repeated failures from the same IP', RequestContext::source())
                ->field('Account', $user->name.' (#'.$user->id.', '.$user->role.')')
                ->field('Email', $this->alerts->email($user->email))
                ->field('Failed attempts from this IP', $failures))
                ->dedupe($user->id.':'.$ip, 3600));
        }

        if ($user->isStaff()) {
            $this->adminLogin($user, $ip);

            return;
        }

        if ($user->wasRecentlyCreated) {
            return; // the registration alert already covers this sign-in
        }

        $this->alerts->send($this->withRequest(Alert::make('customer.login', Severity::Info, 'Customer signed in', RequestContext::source())
            ->field('Name', $user->name)
            ->field('Email', $this->alerts->email($user->email))
            ->field('Customer ID', '#'.$user->id)
            ->field('Method', $event->remember ? 'remembered device / "keep me signed in"' : 'password'))
            ->dedupe('login:'.$user->id.':'.$ip, 1800));
    }

    private function adminLogin(User $user, string $ip): void
    {
        // Remember the IPs each staff member signs in from; a new one is worth a closer look.
        $key = 'mon:admin-ips:'.$user->id;
        $known = (array) $this->alerts->cache()->get($key, []);
        $isNew = $ip !== '' && $known !== [] && ! in_array($ip, $known, true);
        if ($ip !== '' && ! in_array($ip, $known, true)) {
            $known = array_slice([...$known, $ip], -20);
        }
        $this->alerts->cache()->put($key, $known, now()->addDays(max(1, (int) config('monitoring.security.admin_known_ip_days', 30))));

        $alert = $isNew
            ? Alert::make('security.admin_new_ip', Severity::Warning, 'Admin sign-in from a new IP address', 'admin panel')
            : Alert::make('security.admin_login', Severity::Info, 'Admin sign-in', 'admin panel');

        $this->alerts->send($this->withRequest($alert
            ->field('User', $user->name.' (#'.$user->id.')')
            ->field('Role', ucfirst((string) $user->role))
            ->field('Email', $user->email))
            ->dedupe('admin:'.$user->id.':'.$ip, 1800));
    }

    private function failed(Failed $event): void
    {
        $email = Str::limit(Str::lower(trim((string) ($event->credentials['email'] ?? ''))), 100, '…');
        $user = $event->user instanceof User ? $event->user : rescue(fn () => $email !== '' ? User::where('email', $email)->first() : null, null, false);
        $ip = (string) RequestContext::ip();
        $security = config('monitoring.security');
        $window = max(60, (int) $security['failed_login_window']);
        $cache = $this->alerts->cache();

        // Count failures per IP, and the different accounts tried from it.
        $cache->add($this->failKey($ip), 0, $window);
        $count = (int) $cache->increment($this->failKey($ip));
        $emailsKey = 'mon:fail-emails:'.sha1($ip);
        $emails = array_values(array_unique([...(array) $cache->get($emailsKey, []), sha1($email)]));
        $cache->put($emailsKey, array_slice($emails, -50), $window);

        if ($count >= (int) $security['failed_login_threshold']) {
            $this->alerts->send($this->withRequest(Alert::make('security.failed_login_burst', Severity::Warning, 'Multiple failed sign-in attempts from one IP', RequestContext::source())
                ->field('Failed attempts', $count.' in the last '.intdiv($window, 60).' min')
                ->field('Last account tried', $this->alerts->email($email)))
                ->dedupe('ip:'.$ip, $window));
        }
        if (count($emails) >= (int) $security['stuffing_accounts_threshold']) {
            $this->alerts->send($this->withRequest(Alert::make('security.credential_stuffing', Severity::Warning, 'Suspicious sign-in pattern: many accounts tried from one IP', RequestContext::source())
                ->field('Different accounts tried', count($emails).' in the last '.intdiv($window, 60).' min')
                ->field('Failed attempts', $count))
                ->dedupe('ip:'.$ip, $window));
        }

        if ($user instanceof User && $user->isStaff()) {
            $this->alerts->send($this->withRequest(Alert::make('security.admin_login_failed', Severity::Warning, 'Failed admin sign-in', RequestContext::source())
                ->field('Account', $user->name.' (#'.$user->id.', '.$user->role.')')
                ->field('Failed attempts from this IP', $count))
                ->dedupe($user->id.':'.$ip, 600));

            return;
        }

        $this->alerts->send($this->withRequest(Alert::make('customer.login_failed', Severity::Info, 'Failed customer sign-in', RequestContext::source())
            ->field('Email entered', $this->alerts->email($email))
            ->field('Account', $user instanceof User ? 'exists (#'.$user->id.')' : 'no account with this email')
            ->field('Failed attempts from this IP', $count))
            ->dedupe('fail:'.sha1($email).':'.$ip, 300));
    }

    private function resetRequested(PasswordResetLinkSent $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }
        $staff = $user->isStaff();

        $this->alerts->send($this->withRequest(Alert::make($staff ? 'security.admin_password_reset' : 'customer.password_reset_requested',
            $staff ? Severity::Warning : Severity::Info,
            $staff ? 'Password reset requested for an admin account' : 'Password reset requested', RequestContext::source())
            ->field('Name', $user->name)
            ->field('Email', $this->alerts->email($user->email))
            ->field('Account', '#'.$user->id.' ('.$user->role.')'))
            ->dedupe('reset:'.$user->id, 600));
    }

    private function resetCompleted(PasswordReset $event): void
    {
        $user = $event->user;
        if (! $user instanceof User) {
            return;
        }

        $this->alerts->send($this->withRequest(Alert::make($user->isStaff() ? 'security.admin_password_reset' : 'customer.password_reset_completed',
            $user->isStaff() ? Severity::Warning : Severity::Info, 'Password was reset with an e-mailed link', RequestContext::source())
            ->field('Name', $user->name)
            ->field('Email', $this->alerts->email($user->email))
            ->field('Account', '#'.$user->id.' ('.$user->role.')')));
    }

    private function profileUpdated(User $user): void
    {
        if ($user->role !== 'customer') {
            return;
        }

        $labels = ['name' => 'name', 'email' => 'email', 'phone' => 'phone', 'marketing_opt_in' => 'newsletter consent', 'password' => 'password'];
        $changed = array_values(array_intersect_key($labels, $user->getChanges()));
        if ($changed === []) {
            return;
        }
        // A reset through the e-mailed link has its own alert.
        if ($changed === ['password'] && RequestContext::inRequest() && request()->routeIs('password.update', 'filament.*.password-reset.*')) {
            return;
        }

        $actor = auth()->user();
        $by = match (true) {
            ! RequestContext::inRequest() => 'console',
            ! $actor instanceof User => 'not signed in',
            $actor->is($user) => 'the customer',
            default => 'staff: '.$actor->name.' (#'.$actor->id.')',
        };

        $alert = Alert::make('customer.profile_updated', Severity::Info, 'Customer profile updated', RequestContext::source())
            ->field('Name', $user->name)
            ->field('Customer ID', '#'.$user->id)
            ->field('Changed', implode(', ', $changed))
            ->field('Changed by', $by);
        if ($user->wasChanged('email')) {
            $alert->field('Email', $this->alerts->email((string) $user->getOriginal('email')).' → '.$this->alerts->email($user->email));
        } else {
            $alert->field('Email', $this->alerts->email($user->email));
        }

        // Changing the password also re-saves it to sign out other devices: one alert, not two.
        $this->alerts->send($this->withRequest($alert)->dedupe('profile:'.$user->id.':'.implode(',', $changed), 120));
    }

    private function contactMessage(ContactMessage $message): void
    {
        $this->alerts->send($this->withRequest(Alert::make('customer.contact_message', Severity::Info, 'New contact message', 'website')
            ->field('From', $message->name)
            ->field('Phone', $message->phone)
            ->field('Email', $this->alerts->email($message->email))
            ->field('Subject', $message->subject)
            ->field('Order number', $message->order_number)
            ->field('Message', Str::limit((string) $message->message, 300, '…'))));
    }

    private function priceEnquiry(PriceEnquiry $enquiry): void
    {
        $product = $enquiry->product_name;
        if ($options = rescue(fn () => $enquiry->optionsLabel(), '', false)) {
            $product .= ' ('.$options.')';
        }

        $this->alerts->send($this->withRequest(Alert::make('customer.price_enquiry', Severity::Info, 'New price enquiry', 'website')
            ->field('From', $enquiry->name)
            ->field('Phone', $enquiry->phone)
            ->field('Email', $this->alerts->email($enquiry->email))
            ->field('Product', $product)
            ->field('Message', Str::limit((string) $enquiry->message, 300, '…'))));
    }

    /* ───────── Helpers ───────── */

    private function withRequest(Alert $alert): Alert
    {
        return $alert->field('IP', RequestContext::ip())->field('Device', RequestContext::device());
    }

    private function failKey(string $ip): string
    {
        return 'mon:fail-ip:'.sha1($ip);
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            rescue(fn () => Log::channel('telegram')->warning('alert listener failed: '.get_class($e)), null, false);
        }
    }
}
