<?php

namespace Tests\Concerns;

use App\Enums\DeviceAbility;
use App\Models\MobileDevice;
use App\Models\User;
use App\Services\Mobile\P256;
use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Requests of the mobile app, signed as a phone signs them. */
trait SignsAsPhone
{
    /** @var array{private: string, public: string} */
    private array $key;

    /** @var array{private: string, public: string} */
    private array $faceId;

    /**
     * A request as the app makes it. $with changes what is sent after signing.
     *
     * @param  array{device?: string, body?: string, time?: int, nonce?: string, confirm?: bool, purpose?: string, server?: string, with?: array<string, string>}  $o
     */
    private function phone(string $method, string $uri, array $o = []): TestResponse
    {
        $body = $o['body'] ?? '';
        $time = (string) ($o['time'] ?? now()->getTimestamp());
        $nonce = $o['nonce'] ?? Str::random(32);
        $message = fn (string $purpose) => implode("\n", ['wspanel-app-v1', $purpose, $o['server'] ?? app(ServerIdentity::class)->id(), $o['device'] ?? '',
            $method, $uri, $time, $nonce, hash('sha256', $body)]);
        $purpose = $o['purpose'] ?? 'request';
        $headers = [RequestSignature::TIME => $time, RequestSignature::NONCE => $nonce, 'Content-Type' => 'application/json', 'Accept' => 'application/json',
            RequestSignature::SIGNATURE => P256::sign($message($purpose), $this->key['private'])];
        if (isset($o['device'])) {
            $headers[RequestSignature::DEVICE] = $o['device'];
        }
        if ($o['confirm'] ?? false) {
            $headers[RequestSignature::CONFIRMATION] = P256::sign($message($purpose === 'pair' ? 'pair-confirm' : 'confirm'), $this->faceId['private']);
        }
        // Each request stands alone, as in production.
        Auth::forgetGuards();

        return $this->call($method, $o['with']['uri'] ?? $uri, [], [], [], $this->transformHeadersToServerVars(array_diff_key($o['with'] ?? [], ['uri' => 1, 'body' => 1]) + $headers), $o['with']['body'] ?? $body);
    }

    private function device(User $user, DeviceAbility $ability = DeviceAbility::Manage): MobileDevice
    {
        return MobileDevice::acrossUsers()->create(['user_id' => $user->id, 'name' => 'iPhone', 'platform' => 'ios', 'ability' => $ability,
            'public_key' => $this->key['public'], 'confirm_key' => $this->faceId['public'], 'verification_code' => '123456', 'approved_at' => now()]);
    }
}
