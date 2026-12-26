<?php

namespace App\Http\Middleware;

use App\Models\MobileDevice;
use App\Services\Mobile\P256;
use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A dangerous action: the same request has to be signed with the phone's
 * second key too, which it uses only after Face ID (or a fingerprint). It
 * covers the action, its parameters, the time and the nonce, so a
 * confirmation is good for this one request. Runs after AuthenticateDevice.
 */
class ConfirmedOnDevice
{
    public function __construct(private readonly ServerIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $device = $request->attributes->get(AuthenticateDevice::ATTRIBUTE);
        if (! $device instanceof MobileDevice) {
            return AuthenticateDevice::refuse(401, 'unauthenticated', 'Unknown device or a wrong signature.');
        }
        $confirmation = (string) $request->headers->get(RequestSignature::CONFIRMATION);
        if ($confirmation === '') {
            return AuthenticateDevice::refuse(428, 'confirmation_required', 'Confirm this action on the device.');
        }
        if (! P256::verify(RequestSignature::message($request, 'confirm', $this->identity->id(), $device->id), $confirmation, $device->confirm_key)) {
            return AuthenticateDevice::refuse(403, 'confirmation_invalid', 'The confirmation does not belong to this request.');
        }

        return $next($request);
    }
}
