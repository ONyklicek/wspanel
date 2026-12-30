<?php

namespace App\Support;

use App\Actions\System\ManageSystem;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Times as people read them: in the server's time zone. The panel itself
 * counts and stores in UTC (app.timezone), so nothing is shown without this.
 */
class ServerTime
{
    public static function zone(): string
    {
        return app(ManageSystem::class)->timezone();
    }

    /** @param  DateTimeInterface|string|int  $time  a string without an offset and a timestamp are in UTC */
    public static function at(DateTimeInterface|string|int $time): Carbon
    {
        return (is_int($time) ? Carbon::createFromTimestamp($time) : Carbon::parse($time))->setTimezone(self::zone());
    }
}
