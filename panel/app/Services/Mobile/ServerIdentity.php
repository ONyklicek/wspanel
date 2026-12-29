<?php

namespace App\Services\Mobile;

use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;

/**
 * The key this panel is known by to the phones paired with it, whatever
 * address it answers on (the local network, a VPN). Each server of a mirror
 * has its own and keeps it when it takes over (MirrorNodeLocal). Made on first
 * use, kept encrypted; the id is its fingerprint.
 */
class ServerIdentity
{
    public const SETTING = 'mobile.identity';

    /** @var array{private: string, public: string}|null */
    private ?array $key = null;

    public function id(): string
    {
        return substr(hash('sha256', (string) base64_decode($this->publicKey(), true)), 0, 32);
    }

    public function publicKey(): string
    {
        return $this->key()['public'];
    }

    public function sign(string $message): string
    {
        return P256::sign($message, Crypt::decryptString($this->key()['private']));
    }

    /** @return array{private: string, public: string} */
    private function key(): array
    {
        if ($this->key === null) {
            $stored = Setting::get(self::SETTING);
            if (! is_array($stored)) {
                $new = P256::generate();
                // Two first requests at once: whichever key was written is the one.
                Setting::query()->insertOrIgnore(['key' => self::SETTING, 'created_at' => now(), 'updated_at' => now(),
                    'value' => json_encode(['private' => Crypt::encryptString($new['private']), 'public' => $new['public']], JSON_THROW_ON_ERROR)]);
                $stored = Setting::get(self::SETTING);
            }
            $this->key = $stored;
        }

        return $this->key;
    }
}
