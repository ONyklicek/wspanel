<?php

namespace App\Actions\Mobile;

use App\Actions\Clients\Impersonation;
use App\Enums\DeviceAbility;
use App\Models\MobileDevice;
use App\Models\MobilePairing;
use App\Models\User;
use App\Services\Mobile\PanelCertificate;
use App\Services\Mobile\ServerIdentity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Pairing phones and removing them. The panel shows a QR code (start), the
 * phone answers with its keys (pair) and waits; the person compares the code
 * on both screens and confirms it in the panel (approve). A photographed QR
 * code is therefore not enough.
 */
class ManageMobileDevices
{
    public function __construct(private readonly ServerIdentity $identity, private readonly Impersonation $impersonation,
        private readonly PanelCertificate $certificate) {}

    /**
     * A new QR code; the user's earlier unused ones stop working.
     *
     * @return array{pairing: MobilePairing, uri: string}
     *
     * @throws AuthorizationException
     */
    public function start(User $user, DeviceAbility $ability): array
    {
        if ($this->impersonation->active()) {
            throw new AuthorizationException(__('Telefon si musí připojit klient sám, ne správce za něj.'));
        }
        $this->cancel($user);
        $code = self::random();
        $pairing = MobilePairing::create(['user_id' => $user->id, 'code_hash' => hash('sha256', $code), 'ability' => $ability,
            'expires_at' => now()->addMinutes(MobilePairing::MINUTES)]);
        Log::notice('mobile: pairing started', ['user' => $user->email, 'ability' => $ability->value]);

        return ['pairing' => $pairing, 'uri' => $this->uri($code)];
    }

    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Drops the user's unused QR codes, and phones that scanned one and were not confirmed. */
    public function cancel(User $user): void
    {
        MobilePairing::query()->where('user_id', $user->id)->delete();
        MobileDevice::acrossUsers()->where('user_id', $user->id)->whereNull('approved_at')->whereNull('revoked_at')->update(['revoked_at' => now()] + MobileDevice::NO_PUSH);
    }

    /**
     * A phone that scanned the code, with the salt of its verification code
     * (made only now, when the keys are settled). Null when the code is unknown, used or
     * expired; it works once, also for two phones at the same moment.
     *
     * @param  array{name: string, platform: string, model?: ?string, app_version?: ?string, public_key: string, confirm_key: string}  $phone
     * @return array{device: MobileDevice, salt: string}|null
     */
    public function pair(string $code, array $phone, ?string $ip): ?array
    {
        return DB::transaction(function () use ($code, $phone, $ip): ?array {
            $hash = hash('sha256', $code);
            $taken = MobilePairing::query()->where('code_hash', $hash)->whereNull('used_at')->where('expires_at', '>', now())->update(['used_at' => now()]);
            if ($taken !== 1) {
                return null;
            }
            $pairing = MobilePairing::query()->where('code_hash', $hash)->firstOrFail();
            $salt = self::random();
            $device = MobileDevice::acrossUsers()->create([
                'user_id' => $pairing->user_id, 'ability' => $pairing->ability, 'name' => $phone['name'], 'platform' => $phone['platform'],
                'model' => $phone['model'] ?? null, 'app_version' => $phone['app_version'] ?? null,
                'public_key' => $phone['public_key'], 'confirm_key' => $phone['confirm_key'],
                'verification_code' => $this->verificationCode($phone['public_key'], $phone['confirm_key'], $code, $salt), 'last_ip' => $ip,
            ]);
            $pairing->update(['device_id' => $device->id]);
            Log::notice('mobile: phone waits for confirmation', ['device' => $device->id, 'name' => $device->name, 'user_id' => $device->user_id, 'ip' => $ip]);

            return ['device' => $device, 'salt' => $salt];
        });
    }

    /**
     * Six digits both sides count for themselves: the same only when the panel
     * got this phone's keys. With the panel's salt, so that nobody can look for
     * keys that would give another phone's digits: they have one try, blind.
     */
    public function verificationCode(string $publicKey, string $confirmKey, string $code, string $salt): string
    {
        $hash = hash('sha256', implode("\n", ['wspanel-app-v1', 'code', $this->identity->id(), $publicKey, $confirmKey, $code, $salt]), true);

        return str_pad((string) (unpack('N', $hash)[1] % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    public function approve(MobileDevice $device): void
    {
        abort_unless($device->isPending() && ! $this->impersonation->active(), 409);
        $device->update(['approved_at' => now()]);
        Log::notice('mobile: phone paired', ['device' => $device->id, 'name' => $device->name, 'user_id' => $device->user_id, 'ability' => $device->ability->value]);
    }

    /** The phone's next request is refused. */
    public function revoke(MobileDevice $device): void
    {
        if ($device->revoked_at === null) {
            $device->update(['revoked_at' => now()] + MobileDevice::NO_PUSH);
            Log::notice('mobile: phone removed', ['device' => $device->id, 'name' => $device->name, 'user_id' => $device->user_id]);
        }
    }

    /** Every phone of the user, and the QR codes: after a password change. */
    public function revokeAll(User $user): void
    {
        $this->cancel($user);
        // Also for phones this database does not know: paired with the other server of a mirror.
        User::query()->whereKey($user->id)->toBase()->update(['phones_revoked_at' => now()]);
        $n = MobileDevice::acrossUsers()->where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()] + MobileDevice::NO_PUSH);
        if ($n > 0) {
            Log::notice('mobile: all phones removed', ['user' => $user->email, 'count' => $n]);
        }
    }

    /**
     * What the QR code says: where the panel is, the key it proves itself
     * with, and the root of its own certificates for a panel without a
     * public one.
     */
    private function uri(string $code): string
    {
        $url = rtrim((string) config('app.url'), '/');
        $root = $this->certificate->root();

        return 'wspanel://pair?'.http_build_query(array_filter([
            'v' => 1, 'u' => $url, 'n' => Str::limit((string) (parse_url($url, PHP_URL_HOST) ?: config('app.name')), 100, ''),
            'k' => $this->identity->publicKey(), 'c' => $code, 'r' => $root === null ? null : rtrim(strtr(base64_encode($root), '+/', '-_'), '='),
        ]), '', '&', PHP_QUERY_RFC3986);
    }
}
