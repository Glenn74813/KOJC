<?php

namespace App\Providers;

use App\Services\AuditLogger;
use App\Services\Messaging\LogSmsGateway;
use App\Services\Messaging\SemaphoreSmsGateway;
use App\Services\Messaging\SmsGateway;
use App\Support\Permissions;
use App\Support\SystemSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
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

        RateLimiter::for('public-registration', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('ticket-resend', fn (Request $r) => Limit::perMinute(3)->by($r->ip()));
        RateLimiter::for('device-enroll', fn (Request $r) => Limit::perMinute(10)->by($r->ip()));
        RateLimiter::for('device-api', fn (Request $r) => Limit::perMinute(600)->by($r->header('X-Device-Id') ?: $r->ip()));
    }
}
