<?php

namespace App\Services\Mobile;

use App\Models\MobileDevice;
use App\Models\Setting;
use App\Services\Notify\MonitoringExport;
use App\Support\PanelRelease;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Notifications to phones go through a relay of whoever publishes the app:
 * only the publisher may talk to Apple. The panel sends it a content sealed
 * with the phone's key, so neither the relay nor Apple can read it.
 *
 * The address is the administrator's choice and has no default: HTTPS only,
 * no redirects, and a phone's key never goes to another address than the one
 * the phone registered with.
 */
class PushRelay
{
    public const PATH = '/api/push/v1/messages';

    /** APNs takes 4 KB in all; this leaves room for the relay's own part. */
    public const MAX_SEALED = 3000;

    public static function url(): ?string
    {
        $url = Setting::get('mobile.push_relay');

        return is_string($url) ? MonitoringExport::address($url) : null;
    }

    /** Null switches notifications off. Phones registered elsewhere register anew when the app is opened. */
    public static function configure(?string $url): void
    {
        $url = $url === null ? null : MonitoringExport::address($url);
        if ($url === self::url()) {
            return;
        }
        Setting::put('mobile.push_relay', $url);
        MobileDevice::acrossUsers()->whereNotNull('push_id')->update(MobileDevice::NO_PUSH + ['push_error' => null]);
    }

    /**
     * AES-256-GCM: nonce, ciphertext and tag in base64 (CryptoKit's
     * SealedBox.combined), bound to the pairing it is for.
     *
     * @param  array{id: string, event: string, title: string, body: string, at: string}  $message
     */
    public static function seal(MobileDevice $device, array $message): string
    {
        $key = base64_decode((string) $device->push_secret, true);
        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('The phone has no valid key for notifications.');
        }
        // Characters differ in bytes: shorter until it fits.
        $limit = 500;
        do {
            $plain = json_encode(['v' => 1, 'title' => mb_substr($message['title'], 0, 150), 'body' => mb_substr($message['body'], 0, $limit)] + $message,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $limit = intdiv($limit * 3, 4);
        } while (strlen($plain) > self::MAX_SEALED / 4 * 3 - 28 && $limit > 0); // base64, nonce and tag
        $nonce = random_bytes(12);
        $sealed = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, "wspanel-push-v1\n".$device->id);
        if ($sealed === false) {
            throw new RuntimeException('The notification could not be encrypted.');
        }

        return base64_encode($nonce.$sealed.$tag);
    }

    /** @param  array{id: string, event: string, title: string, body: string, at: string}  $message */
    public function send(MobileDevice $device, array $message): Response
    {
        return Http::withToken((string) $device->push_key)->acceptJson()->withUserAgent('WSPanel/'.PanelRelease::current())
            ->connectTimeout(5)->timeout(15)->withoutRedirecting()
            ->post($device->push_relay.self::PATH, ['registration' => $device->push_id, 'id' => $message['id'],
                'urgent' => $message['event'] === 'problems', 'sealed' => self::seal($device, $message)]);
    }
}
