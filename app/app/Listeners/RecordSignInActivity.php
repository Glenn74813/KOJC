<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Events\Dispatcher;

/**
 * Login trail: every sign-in, failed sign-in, lockout, sign-out and password reset goes into the audit log
 * (actions auth.*), with the IP address and a short browser/device description.
 * A failed sign-in with an email that belongs to no account stores that email masked: people sometimes type their
 * password into the email field, and the log must never keep it.
 */
class RecordSignInActivity
{
    public function __construct(private AuditLogger $audit) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'login',
            Failed::class => 'failed',
            Lockout::class => 'lockout',
            Logout::class => 'logout',
            PasswordReset::class => 'passwordReset',
        ];
    }

    public function login(Login $e): void
    {
        $this->record('auth.login', $e->user instanceof User ? $e->user : null, ['remember_me' => $e->remember]);
    }

    public function failed(Failed $e): void
    {
        $email = is_string($e->credentials['email'] ?? null) ? $e->credentials['email'] : '';
        // Login only looks up active accounts, so a disabled account arrives here without a user: look it up.
        $user = $e->user instanceof User ? $e->user : ($email !== '' ? User::where('email', $email)->first() : null);
        $this->record('auth.login_failed', $user, $user
            ? ['reason' => $user->status !== 'active' ? 'account disabled' : 'wrong password']
            : ['reason' => 'unknown account', 'account' => self::mask($email)]);
    }

    public function lockout(Lockout $e): void
    {
        $email = is_string($e->request->input('email')) ? $e->request->input('email') : '';
        $user = $email !== '' ? User::where('email', $email)->first() : null;
        $this->record('auth.lockout', $user, ['reason' => 'too many failed sign-ins', 'account' => $user ? null : self::mask($email)]);
    }

    public function logout(Logout $e): void
    {
        if ($e->user instanceof User) {
            // signed out by the system (e.g. the account was disabled) rather than by the person
            $reason = request()->attributes->get('signout_reason');
            $this->record('auth.logout', $e->user, $reason ? ['reason' => "signed out by the system: {$reason}"] : []);
        }
    }

    public function passwordReset(PasswordReset $e): void
    {
        $this->record('auth.password_reset', $e->user instanceof User ? $e->user : null);
    }

    private function record(string $action, ?User $user, array $details = []): void
    {
        $request = request();
        $this->audit->log($action, $user, [], array_filter([
            ...$details,
            'ip_address' => $request->ip(),
            'browser' => self::browser((string) $request->userAgent()),
        ], fn ($v) => $v !== null && $v !== ''), userId: $user?->getKey());
    }

    /** "ju***@ex***.com": enough to recognise a typo, useless if a password was typed there. */
    public static function mask(string $email): string
    {
        $email = trim($email);
        if ($email === '') {
            return '(empty)';
        }
        if (! str_contains($email, '@')) {
            return mb_substr($email, 0, 1).'*** (not an email address)';
        }
        [$name, $domain] = explode('@', $email, 2);
        $dot = strrpos($domain, '.');
        $host = $dot === false ? $domain : substr($domain, 0, $dot);

        return mb_substr($name, 0, 2).'***@'.mb_substr($host, 0, 2).'***'.($dot === false ? '' : substr($domain, $dot));
    }

    /** "Chrome on Windows", "Safari on iPhone"… */
    public static function browser(string $ua): string
    {
        if ($ua === '') {
            return 'unknown';
        }
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'other browser',
        };
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'unknown system',
        };

        return "{$browser} on {$os}";
    }
}
