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
    public function __construct(private readonly ServerIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Features::mobile()) {
            return response()->json(['error' => 'not_found', 'message' => 'Not found.'], 404);
        }
        $response = $next($request);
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
