<?php

namespace App\Support;

/**
 * A table row's key made of a name somebody else chose (a file, a DNS record).
 * WireStack writes the key into the row's click handlers between quotes, so a
 * name with anything but plain characters is written in hex. Rows are told
 * apart by it only: what an action works with is the record's name.
 */
class RowKey
{
    public static function of(string $name): string
    {
        // ":" is in no plain name, so a coded key never equals another one's.
        return preg_match('/\A[\p{L}\p{N}_.\-@*| ]+\z/u', $name) === 1 ? $name : ':'.bin2hex($name);
    }
}
