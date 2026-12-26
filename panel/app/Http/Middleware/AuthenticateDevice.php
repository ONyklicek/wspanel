<?php

namespace App\Http\Middleware;

use App\Models\MobileDevice;
use App\Services\Mobile\P256;
use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use App\Support\Actor;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request of a paired phone: signed by its key for this server, fresh, and
 * not seen before. It then runs as the phone's user, so every owner scope
 * and gate applies. With the "pending" parameter a phone still waiting to be
 * confirmed in the panel gets through (it asks whether it was).
 */
class AuthenticateDevice
{
    /** The device of the request, for the controllers (request attribute). */
    public const ATTRIBUTE = 'mobile_device';

    public function __construct(private readonly ServerIdentity $identity) {}

    public function handle(Request $request, Closure $next, string $pending = ''): Response
    {
        $id = (string) $request->headers->get(RequestSignature::DEVICE);
        $nonce = RequestSignature::nonce($request);
        if (! RequestSignature::signable($request)) {
            return self::refuse(400, 'unsignable_request', 'The body or the method of this request cannot be signed.');
        }
        $device = Str::isUuid($id) ? MobileDevice::acrossUsers()->with('user.client')->find($id) : null;
        // An unknown phone and a wrong signature answer alike.
        if ($device === null || $nonce === null || ! P256::verify(RequestSignature::message($request, 'request', $this->identity->id(), $device->id),
            (string) $request->headers->get(RequestSignature::SIGNATURE), $device->public_key)) {
            return self::refuse(401, 'unauthenticated', 'Unknown device or a wrong signature.');
        }
        if (! RequestSignature::fresh($request)) {
            return self::refuse(401, 'clock_skew', 'The time of the request is too far from the server\'s.', ['server_time' => now()->getTimestamp()]);
        }
        if (! RequestSignature::consume($device->id, $nonce)) {
            return self::refuse(409, 'replayed', 'This request was already received.');
        }
        if ($device->isRevoked()) {
            return self::refuse(401, 'device_revoked', 'This device was removed in the panel.');
        }
        $user = $device->user;
        if (! $user->isAdmin() && ($user->client === null || $user->client->isSuspended())) {
            return self::refuse(403, 'account_suspended', 'The account is suspended.');
        }
        if ($device->isPending() && $pending === '') {
            return self::refuse(403, 'device_pending', 'Confirm this device in the panel first.');
        }
        if (! $device->isPending() && $user->two_factor_confirmed_at === null && EnsureTwoFactor::requiredFor($user)) {
            return self::refuse(403, 'two_factor_required', 'The administrator requires two-factor sign-in: set it up in the panel.');
        }

        auth()->setUser($user);
        $request->attributes->set(self::ATTRIBUTE, $device);
        Actor::via('app: '.$device->name.' ['.substr($device->id, 0, 8).']');
        if ($user->locale !== null && isset(SetLocale::LOCALES[$user->locale])) {
            app()->setLocale($user->locale);
        }
        if ($device->last_used_at === null || $device->last_used_at->lt(now()->subMinute()) || $device->last_ip !== $request->ip()) {
            $device->forceFill(['last_used_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }

    /** @param  array<string, mixed>  $extra */
    public static function refuse(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message] + $extra, $status);
    }
}
