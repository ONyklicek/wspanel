<?php

namespace App\Http\Middleware;

use App\Services\Mobile\RequestSignature;
use App\Services\Mobile\ServerIdentity;
use App\Support\Features;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mobile API exists only while the module is on, and every answer of it
 * (errors too) is signed by the panel for the very request: the phone knows
 * which server it talked to, whatever the address leads to.
 */
class SignAppResponse
{
    /** The largest body: one file up (PUT /sites/{site}/files/content). */
    public const MAX_BODY = 16 * 1024 * 1024;

    public function __construct(private readonly ServerIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Features::mobile()) {
            return response()->json(['error' => 'not_found', 'message' => 'Not found.'], 404);
        }
        // Said before the body is read: checking the signature holds it whole in memory.
        $response = (int) $request->headers->get('Content-Length') > self::MAX_BODY
            ? response()->json(['error' => 'too_large', 'message' => 'The body is larger than 16 MB.'], 413)
            : $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        $body = $response->getContent();
        $nonce = RequestSignature::nonce($request);
        if ($body !== false && $nonce !== null) {
            $response->headers->set(RequestSignature::SIGNATURE,
                $this->identity->sign(RequestSignature::response($this->identity->id(), $nonce, $response->getStatusCode(), $body)));
        }

        return $response;
    }
}
