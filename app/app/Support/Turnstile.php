<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudflare Turnstile ("are you human") check for the public forms. Off when no keys are set (development,
 * tests, an on-site server without internet). Each token is single-use and checked with Cloudflare's siteverify.
 * If Cloudflare cannot be reached the check fails, so bots cannot slip through an outage.
 */
final class Turnstile
{
    public const FIELD = 'turnstile';

    /** The "I'm not a robot" tick box shown with the check: people must tick it themselves (Turnstile often passes silently). */
    public const TICK = 'human';

    private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    public static function enabled(): bool
    {
        return filled(config('services.turnstile.site_key')) && filled(config('services.turnstile.secret_key'));
    }

    /** The public site key for the page, or null when the check is off. */
    public static function siteKey(): ?string
    {
        return self::enabled() ? (string) config('services.turnstile.site_key') : null;
    }

    /** Validation rules for the token field; empty when the check is off. */
    public static function rules(): array
    {
        if (! self::enabled()) {
            return [];
        }

        return [
            self::TICK => ['accepted'],
            self::FIELD => ['required', 'string', 'max:2048', function (string $attr, mixed $token, Closure $fail) {
                if (! self::verify((string) $token)) {
                    $fail('We could not confirm you are human. Please complete the check again.');
                }
            }],
        ];
    }

    public static function messages(): array
    {
        return [
            self::FIELD.'.required' => 'Please complete the "Verify you are human" check.',
            self::TICK.'.accepted' => 'Tick "I\'m not a robot" to continue.',
        ];
    }

    public static function verify(string $token): bool
    {
        try {
            $r = Http::asForm()->timeout(5)->post(self::VERIFY_URL, [
                'secret' => config('services.turnstile.secret_key'),
                'response' => $token,
            ]);
            if ($r->successful() && $r->json('success') === true) {
                return true;
            }
            Log::info('Turnstile check failed', ['errors' => $r->json('error-codes')]);
        } catch (\Throwable $e) {
            Log::warning('Turnstile siteverify unreachable: '.$e->getMessage());
        }

        return false;
    }
}
