<?php

namespace App\Http\Middleware;

use App\Models\DeviceCredential;
use App\Services\Devices\RequestSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates scanner/kiosk API calls: bearer device credential + (when the
 * device registered a public key) a fresh ECDSA request signature.
 */
class AuthenticateDevice
{
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        $bearer = (string) $request->bearerToken();
        $secret = str_contains($bearer, '.') ? substr($bearer, strpos($bearer, '.') + 1) : $bearer;
        $credential = $secret === '' ? null
            : DeviceCredential::with('device.currentAssignment')->where('token_hash', hash('sha256', $secret))->first();

        if (! $credential || $credential->revoked_at !== null) {
            return $this->deny('CREDENTIAL_INVALID', 'Device credential is invalid or revoked. Re-enroll this device.', 401);
        }
        // An expired key is still checked below (signature included): with "Renew key" pressed for this phone it may
        // ask for a new key, nothing else. The phone keeps its data and waits instead of being wiped.
        $expired = $credential->expires_at->isPast();
        $device = $credential->device;
        if ($device->status !== 'active') {
            return $this->deny('DEVICE_'.strtoupper($device->status), "This device is {$device->status}.", 403);
        }
        if ($scope && ! in_array($scope, $credential->scopes ?? [], true)) {
            return $this->deny('SCOPE_DENIED', 'This device is not allowed to do that.', 403);
        }

        // Every device has a signing key (required at enrollment); one without (enrolled by an old app) re-enrolls.
        if (! $device->public_key) {
            return $this->deny('CREDENTIAL_INVALID', 'This device has no signing key. Re-enroll this device.', 401);
        }
        $ts = (string) $request->header('X-Device-Timestamp');
        $sig = (string) $request->header('X-Device-Signature');
        $skew = config('ems.devices.signature_skew_seconds') * 1000;
        if (! ctype_digit($ts) || abs((int) $ts - (int) floor(microtime(true) * 1000)) > $skew) {
            return $this->deny('SIGNATURE_STALE', 'Device clock is off or request is stale. Check the phone date/time.', 401);
        }
        $body = in_array($request->method(), ['GET', 'HEAD'], true) ? '' : $request->getContent();
        $data = RequestSignature::canonical($request->method(), $request->getRequestUri(), $ts, $body);
        if (! RequestSignature::verify($device->public_key, $data, $sig)) {
            return $this->deny('SIGNATURE_INVALID', 'Request signature is invalid.', 401);
        }

        if ($expired) {
            $renewing = $request->isMethod('POST') && str_ends_with($request->path(), 'credential/rotate')
                && $device->renewal_allowed_until?->isFuture();
            if (! $renewing) {
                return $this->deny('CREDENTIAL_EXPIRED', "This phone's key has expired. An administrator can press Renew expired key on it (Configuration → Devices); the phone then continues by itself.", 401);
            }
        }

        $now = now();
        if ($credential->last_used_at === null && $credential->rotated_from_id) {
            // First use of a rotated credential: the phone has it, so the one it replaced can go.
            DeviceCredential::whereKey($credential->rotated_from_id)->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'revoke_reason' => 'rotated']);
            // the phone has its new key: a pending "Rotate key" is done and a renewal window closes
            if ($device->renewal_allowed_until !== null || $device->rotation_requested_at !== null) {
                $device->forceFill(['renewal_allowed_until' => null, 'rotation_requested_at' => null])->saveQuietly();
            }
        }
        if (! $credential->last_used_at || $credential->last_used_at->diffInSeconds($now) > 30) {
            $credential->forceFill(['last_used_at' => $now])->saveQuietly();
        }
        $device->forceFill(['last_seen_at' => $now])->saveQuietly();

        $request->attributes->set('device', $device);
        $request->attributes->set('device_credential', $credential);

        return $next($request);
    }

    private function deny(string $code, string $message, int $status): Response
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
