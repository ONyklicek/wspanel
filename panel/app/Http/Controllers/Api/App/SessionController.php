<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Mobile\ManageMobileDevices;
use App\Http\Middleware\AuthenticateDevice;
use App\Models\MobileDevice;
use App\Services\Mobile\P256;
use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use App\Support\Features;
use App\Support\PanelRelease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Mobile API: pairing a phone and what it is paired with (docs/openapi-app.yaml). */
class SessionController
{
    public function __construct(private readonly ServerIdentity $identity, private readonly ManageMobileDevices $devices) {}

    /**
     * POST /pair: a phone that scanned the QR code hands over its keys and
     * proves it holds both. It works only after it is confirmed in the panel.
     */
    public function pair(Request $request): JsonResponse
    {
        if (! RequestSignature::signable($request) || ! $request->isJson()) {
            return AuthenticateDevice::refuse(400, 'unsignable_request', 'The body or the method of this request cannot be signed.');
        }
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
            'name' => ['required', 'string', 'max:100', 'not_regex:/[\p{C}]/u'],
            'platform' => ['required', 'in:ios,android'],
            'model' => ['nullable', 'string', 'max:100', 'not_regex:/[\p{C}]/u'],
            'app_version' => ['nullable', 'string', 'max:40', 'regex:/^[0-9A-Za-z.+() -]+$/'],
            'public_key' => ['required', 'string', 'max:100'],
            'confirm_key' => ['required', 'string', 'max:100', 'different:public_key'],
        ]);
        foreach (['public_key' => ['pair', RequestSignature::SIGNATURE], 'confirm_key' => ['pair-confirm', RequestSignature::CONFIRMATION]] as $field => [$purpose, $header]) {
            // One spelling of a key only: the code compared on both screens is counted from it.
            if (P256::normalize($data[$field]) !== $data[$field] || RequestSignature::nonce($request) === null
                || ! P256::verify(RequestSignature::message($request, $purpose, $this->identity->id(), ''), (string) $request->headers->get($header), $data[$field])) {
                return AuthenticateDevice::refuse(422, 'invalid_key', 'The device did not prove it holds '.$field.'.');
            }
        }
        if (! RequestSignature::fresh($request)) {
            return AuthenticateDevice::refuse(401, 'clock_skew', 'The time of the request is too far from the server\'s.', ['server_time' => now()->getTimestamp()]);
        }
        if (MobileDevice::acrossUsers()->whereIn('public_key', [$data['public_key'], $data['confirm_key']])
            ->orWhereIn('confirm_key', [$data['public_key'], $data['confirm_key']])->exists()) {
            return AuthenticateDevice::refuse(422, 'invalid_key', 'Make new keys for every pairing.');
        }
        $paired = $this->devices->pair($data['code'], $data, $request->ip());
        if ($paired === null) {
            return AuthenticateDevice::refuse(410, 'pairing_expired', 'The QR code was used or has expired: show a new one in the panel.');
        }

        $device = $paired['device'];

        // The keys too: the signed answer says whose phone the panel took.
        return response()->json(['data' => ['device_id' => $device->id, 'status' => 'pending', 'salt' => $paired['salt'],
            'public_key' => $device->public_key, 'confirm_key' => $device->confirm_key,
            'expires_at' => $device->created_at->addMinutes(MobileDevice::PENDING_MINUTES)->toIso8601String()]], 201);
    }

    /** GET /session: whether the phone is confirmed yet; then who it acts as, what it may do and what the server has. */
    public function show(Request $request): JsonResponse
    {
        $device = $this->device($request);
        if ($device->isPending()) {
            return response()->json(['data' => ['status' => 'pending']]);
        }
        $user = $request->user();

        return response()->json(['data' => [
            'status' => 'active',
            'device' => ['id' => $device->id, 'name' => $device->name, 'ability' => $device->ability->value, 'paired_at' => $device->approved_at->toIso8601String()],
            'user' => ['name' => $user->name, 'email' => $user->email, 'role' => $user->isAdmin() ? 'admin' : 'client', 'locale' => $user->locale],
            'server' => ['id' => $this->identity->id(), 'url' => rtrim((string) config('app.url'), '/'), 'version' => PanelRelease::current(),
                'time' => now()->toIso8601String(), 'timezone' => (string) config('app.timezone')],
            'features' => array_keys(array_filter(['clients' => $user->can('clients'), 'games' => Features::games()])),
        ]]);
    }

    /** POST /session/confirmation-check: whether the phone's Face ID key works, before it is needed. */
    public function confirmationCheck(): JsonResponse
    {
        return response()->json(['data' => ['confirmed' => true]]);
    }

    /** DELETE /session: the phone unpairs itself. */
    public function destroy(Request $request): Response
    {
        $this->devices->revoke($this->device($request));

        return response()->noContent();
    }

    private function device(Request $request): MobileDevice
    {
        return $request->attributes->get(AuthenticateDevice::ATTRIBUTE);
    }
}
