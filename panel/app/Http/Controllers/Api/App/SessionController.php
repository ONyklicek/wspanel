<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Mobile\ManageMobileDevices;
use App\Actions\Server\ManageMirror;
use App\Http\Middleware\AuthenticateDevice;
use App\Jobs\SendPush;
use App\Models\MobileDevice;
use App\Models\NotificationChannel;
use App\Models\NotificationLog;
use App\Services\Mobile\P256;
use App\Services\Mobile\PushRelay;
use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use App\Support\Features;
use App\Support\PanelRelease;
use App\Support\ServerTime;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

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
                'time' => now()->toIso8601String(), 'timezone' => ServerTime::zone(),
                // The servers behind the panel are the administrator's business.
                'mirror' => $user->can('admin') ? app(ManageMirror::class)->summary() : null],
            'push' => $this->pushState($device),
            'features' => array_keys(array_filter(['clients' => $user->can('clients'), 'games' => Features::games(), 'attention_targets' => true, 'error_cleanup' => true,
                'mirror' => $user->can('admin'), 'storage' => $user->can('admin'), 'ssh_sessions' => $user->can('admin')])),
        ]]);
    }

    /** POST /session/confirmation-check: whether the phone's Face ID key works, before it is needed. */
    public function confirmationCheck(): JsonResponse
    {
        return response()->json(['data' => ['confirmed' => true]]);
    }

    /**
     * PUT /session/push: the phone registered with the relay and hands over
     * what the panel needs to notify it, and about what.
     */
    public function push(Request $request): JsonResponse
    {
        $data = $request->validate([
            'relay' => ['required', 'string', 'max:255'],
            'registration' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/D'],
            'send_key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{32,128}$/D'],
            'secret' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) {
                $key = is_string($value) ? base64_decode($value, true) : false;
                if ($key === false || strlen($key) !== 32 || base64_encode($key) !== $value) {
                    $fail('The secret must be 32 bytes in base64.');
                }
            }],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'distinct', 'in:'.implode(',', array_keys(NotificationChannel::eventsFor($request->user())))],
        ]);
        // Only the relay the administrator chose: a phone cannot point the panel elsewhere.
        if (PushRelay::url() === null || rtrim($data['relay'], '/') !== PushRelay::url()) {
            return AuthenticateDevice::refuse(409, 'push_unavailable', 'The panel does not use this relay.');
        }
        $device = $this->device($request);
        $device->update(['push_relay' => PushRelay::url(), 'push_id' => $data['registration'], 'push_key' => $data['send_key'],
            'push_secret' => $data['secret'], 'push_events' => array_values($data['events']), 'push_error' => null]);

        return response()->json(['data' => $this->pushState($device)]);
    }

    /** DELETE /session/push: no more notifications to this phone. */
    public function pushOff(Request $request): Response
    {
        $this->device($request)->update(MobileDevice::NO_PUSH + ['push_error' => null]);

        return response()->noContent();
    }

    /** POST /session/push/test: one notification to this phone. */
    public function pushTest(Request $request): JsonResponse
    {
        $device = $this->device($request);
        if (! $device->hasPush()) {
            return AuthenticateDevice::refuse(409, 'push_unavailable', 'The phone is not registered for notifications.');
        }
        $text = ['event' => 'test', 'title' => __('Zkušební notifikace'), 'body' => __('Notifikace z panelu fungují.')];
        SendPush::dispatch($device->id, ['id' => (string) Str::uuid(), 'at' => now()->toIso8601String()] + $text,
            NotificationLog::note($text + ['why' => 'test', 'status' => 'waiting', 'user_id' => $device->user_id, 'channel' => 'push', 'channel_name' => (string) $device->name]));

        return response()->json(['data' => ['queued' => true]], 202);
    }

    /** @return array<string, mixed> relay null = the panel sends no notifications */
    private function pushState(MobileDevice $device): array
    {
        return ['relay' => PushRelay::url(), 'registered' => $device->hasPush(), 'registration' => $device->hasPush() ? $device->push_id : null,
            'events' => $device->hasPush() ? $device->push_events : [], 'available_events' => array_keys(NotificationChannel::eventsFor($device->user)),
            'last_sent_at' => $device->push_sent_at?->toIso8601String(), 'error' => $device->push_error];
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
