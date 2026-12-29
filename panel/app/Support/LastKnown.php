<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What the agent said, asked again after a while; while it does not answer,
 * what it said last. Silence is not "nothing wrong any more": a problem would
 * look solved.
 */
final class LastKnown
{
    /** Less than a minute, so two checks in a row (panel:alerts) never see one answer twice. */
    private const FRESH = 45;

    /**
     * @template T of array
     *
     * @param  callable(): T  $ask
     * @return T|array{}
     */
    public static function of(string $key, callable $ask): array
    {
        return Cache::remember($key, self::FRESH, function () use ($key, $ask): array {
            try {
                $answer = $ask();
            } catch (Throwable) {
                return Cache::get($key.'.last', []);
            }
            Cache::forever($key.'.last', $answer);

            return $answer;
        });
    }
}
