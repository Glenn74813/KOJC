<?php

namespace App\Providers;

use App\Listeners\RecordSignInActivity;
use App\Services\AuditLogger;
use App\Services\Messaging\LogSmsGateway;
use App\Services\Messaging\SemaphoreSmsGateway;
use App\Services\Messaging\SmsGateway;
use App\Support\Permissions;
use App\Support\PhoneNumber;
use App\Support\SystemSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AuditLogger::class);
        $this->app->bind(SmsGateway::class, function () {
            return match (config('services.sms.driver')) {
                'semaphore' => new SemaphoreSmsGateway(
                    (string) config('services.semaphore.key'),
                    (string) config('services.semaphore.sender_name'),
                ),
                default => new LogSmsGateway,
            };
        });
    }

    public function boot(): void
    {
        Event::subscribe(RecordSignInActivity::class); // login trail (audit log, auth.*)
        // Standard sync columns: origin, row_version, synced_at, timestamps.
        Blueprint::macro('syncable', function () {
            /** @var Blueprint $this */
            $this->string('origin', 60);
            $this->unsignedInteger('row_version')->default(1);
            $this->timestamp('synced_at')->nullable();
            $this->timestamps();
            $this->index('updated_at');
        });

        if ($proxies = config('ems.trusted_proxies')) {
            TrustProxies::at($proxies);
        }

        // A second copy of the app on the same files (demo / recording) can ignore the Vite dev server.
        if (config('ems.ignore_vite_hot')) {
            Vite::useHotFile(storage_path('framework/no-vite-hot'));
        }

        // Configuration -> System settings override config values at runtime.
        SystemSettings::apply();

        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        Gate::before(fn ($user) => $user->hasRole(Permissions::SUPER_ADMIN) ? true : null);
        Gate::define('viewPulse', fn ($user) => $user->hasRole(Permissions::SUPER_ADMIN));

        // Public pages: generous per IP (shared mobile networks / Wi-Fi), strict per mobile number or contact.
        RateLimiter::for('public-registration', fn (Request $r) => array_filter([
            Limit::perMinute(config('ems.limits.registration_per_ip'))->by('reg-ip:'.$r->ip()),
            // These run before validation: a list or object where text belongs is simply not a phone number.
            ($phone = is_string($r->input('leader.phone')) ? PhoneNumber::normalize($r->input('leader.phone')) : null)
                ? Limit::perMinute(config('ems.limits.registration_per_phone'))->by('reg-phone:'.hash('sha256', $phone)) : null,
        ]));
        RateLimiter::for('ticket-resend', fn (Request $r) => array_filter([
            Limit::perMinute(config('ems.limits.resend_per_ip'))->by('resend-ip:'.$r->ip()),
            ($contact = is_string($r->input('contact')) ? strtolower(trim($r->input('contact'))) : '')
                ? Limit::perMinute(config('ems.limits.resend_per_contact'))->by('resend-contact:'.hash('sha256', $contact)) : null,
        ]));
        RateLimiter::for('device-enroll', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        // Per device credential (the bearer token, hashed), not a header the client chooses; plus a per-IP backstop so
        // sending made-up tokens does not escape the limit.
        RateLimiter::for('device-api', fn (Request $r) => array_filter([
            $r->bearerToken() ? Limit::perMinute(config('ems.limits.device_api_per_key'))->by('dev-key:'.hash('sha256', $r->bearerToken())) : null,
            Limit::perMinute(config('ems.limits.device_api_per_ip'))->by('dev-ip:'.$r->ip()),
        ]));
    }
}
