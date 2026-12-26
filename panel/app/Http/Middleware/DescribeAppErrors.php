<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every refusal of the mobile API names itself in "error" for the app to act
 * on, whoever refused (validation, a missing record, the rate limit).
 */
class DescribeAppErrors
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }
        $data = (array) $response->getData(true);
        if (! is_string($data['error'] ?? null)) {
            $response->setData(['error' => match ($response->getStatusCode()) {
                403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 409 => 'conflict', 422 => 'invalid', 429 => 'too_many_requests',
                default => 'server_error',
            }] + $data);
        }

        return $response;
    }
}
