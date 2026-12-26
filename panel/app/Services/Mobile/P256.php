<?php

namespace App\Services\Mobile;

/**
 * ECDSA over P-256 with SHA-256, the one curve the Secure Enclave and the
 * Android Keystore both hold keys of. Public keys travel as the bare point
 * (X9.63: 0x04, X, Y; 65 bytes), signatures as DER, both in base64.
 */
final class P256
{
    /** SubjectPublicKeyInfo of an uncompressed P-256 point, up to the point. */
    private const SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** The key in its one accepted spelling; null when it is not a point on the curve. */
    public static function normalize(string $base64): ?string
    {
        $raw = base64_decode($base64, true);
        if ($raw === false || strlen($raw) !== 65 || $raw[0] !== "\x04" || @openssl_pkey_get_public(self::pem($raw)) === false) {
            return null;
        }

        return base64_encode($raw);
    }

    public static function verify(string $message, string $signature, string $publicKey): bool
    {
        $sig = base64_decode($signature, true);
        $raw = base64_decode($publicKey, true);

        return $sig !== false && $sig !== '' && $raw !== false && strlen($raw) === 65
            && @openssl_verify($message, $sig, self::pem($raw), OPENSSL_ALGO_SHA256) === 1;
    }

    /** @param  string  $privateKey  PEM */
    public static function sign(string $message, string $privateKey): string
    {
        if (! openssl_sign($message, $sig, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('signing failed: '.openssl_error_string());
        }

        return base64_encode($sig);
    }

    /** @return array{private: string, public: string} the private key as PEM, the public one as the point */
    public static function generate(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || ! openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('no key: '.openssl_error_string());
        }
        $ec = openssl_pkey_get_details($key)['ec'];

        return ['private' => $pem, 'public' => base64_encode("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT))];
    }

    private static function pem(string $raw): string
    {
        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode(hex2bin(self::SPKI).$raw), 64, "\n").'-----END PUBLIC KEY-----';
    }
}
