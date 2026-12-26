<?php

namespace App\Services\Mobile;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * What a phone signs and the panel checks (docs/openapi-app.yaml,
 * docs-site/developers/mobile-api.md): everything that decides what the
 * request does, on which server, when, and once only.
 */
final class RequestSignature
{
    public const DEVICE = 'X-WSPanel-Device';

    public const TIME = 'X-WSPanel-Time';

    public const NONCE = 'X-WSPanel-Nonce';

    public const SIGNATURE = 'X-WSPanel-Signature';

    /** The same request signed with the key behind Face ID. */
    public const CONFIRMATION = 'X-WSPanel-Confirmation';

    /** Seconds the phone's clock may be off by. */
    public const WINDOW = 120;

    public static function nonce(Request $request): ?string
    {
        $nonce = (string) $request->headers->get(self::NONCE);

        return preg_match('/^[A-Za-z0-9_-]{22,64}$/', $nonce) === 1 ? $nonce : null;
    }

    /** Whether the request can be signed as a whole: its body as sent, its method as it is run. */
    public static function signable(Request $request): bool
    {
        // PHP keeps no raw multipart body, and Laravel lets a header or a field change the method.
        return ! str_starts_with(strtolower((string) $request->headers->get('Content-Type')), 'multipart/')
            && $request->getMethod() === $request->getRealMethod();
    }

    public static function fresh(Request $request): bool
    {
        $time = (string) $request->headers->get(self::TIME);

        return preg_match('/^\d{10}$/', $time) === 1 && abs(now()->getTimestamp() - (int) $time) <= self::WINDOW;
    }

    /** @param  string  $purpose  request | confirm | pair | pair-confirm */
    public static function message(Request $request, string $purpose, string $serverId, string $deviceId): string
    {
        return implode("\n", ['wspanel-app-v1', $purpose, $serverId, $deviceId, $request->getRealMethod(), $request->getRequestUri(),
            (string) $request->headers->get(self::TIME), (string) $request->headers->get(self::NONCE), hash('sha256', $request->getContent())]);
    }

    public static function response(string $serverId, string $nonce, int $status, string $body): string
    {
        return implode("\n", ['wspanel-app-v1', 'response', $serverId, $nonce, (string) $status, hash('sha256', $body)]);
    }

    /**
     * Uses the nonce up: false when the phone has used it before. Only after
     * the signature is checked, so nobody else can use up a phone's nonces.
     */
    public static function consume(string $deviceId, string $nonce): bool
    {
        return Cache::add('mobile-nonce:'.hash('sha256', $deviceId.'|'.$nonce), 1, 2 * self::WINDOW + 60);
    }
}
