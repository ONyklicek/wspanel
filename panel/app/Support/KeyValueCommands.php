<?php

namespace App\Support;

/**
 * What the Valkey console suggests as you type: the commonest commands and
 * their arguments (valkey-cli's own hints, abridged). Commands the console
 * refuses (CONFIG SET, MONITOR, blocking pops…) are left out.
 */
final class KeyValueCommands
{
    public const HINTS = [
        // keys
        'DEL' => 'key [key ...]', 'UNLINK' => 'key [key ...]', 'EXISTS' => 'key [key ...]', 'TYPE' => 'key',
        'EXPIRE' => 'key seconds [NX|XX|GT|LT]', 'PEXPIRE' => 'key milliseconds', 'EXPIREAT' => 'key unix-time-seconds', 'PERSIST' => 'key',
        'TTL' => 'key', 'PTTL' => 'key', 'RENAME' => 'key newkey', 'RENAMENX' => 'key newkey', 'COPY' => 'source destination [DB db] [REPLACE]',
        'SCAN' => 'cursor [MATCH pattern] [COUNT count] [TYPE type]', 'KEYS' => 'pattern  (blokuje server, raději SCAN)', 'RANDOMKEY' => '',
        'DBSIZE' => '', 'TOUCH' => 'key [key ...]', 'OBJECT' => 'ENCODING|FREQ|IDLETIME|REFCOUNT key', 'MEMORY' => 'USAGE key [SAMPLES count] | STATS | DOCTOR',
        'DUMP' => 'key', 'FLUSHDB' => '[ASYNC|SYNC]', 'FLUSHALL' => '[ASYNC|SYNC]',
        // strings
        'GET' => 'key', 'SET' => 'key value [NX|XX] [GET] [EX seconds|PX milliseconds|KEEPTTL]', 'SETNX' => 'key value', 'SETEX' => 'key seconds value',
        'GETDEL' => 'key', 'GETEX' => 'key [EX seconds|PX milliseconds|PERSIST]', 'GETRANGE' => 'key start end', 'SETRANGE' => 'key offset value',
        'MGET' => 'key [key ...]', 'MSET' => 'key value [key value ...]', 'APPEND' => 'key value', 'STRLEN' => 'key',
        'INCR' => 'key', 'INCRBY' => 'key increment', 'INCRBYFLOAT' => 'key increment', 'DECR' => 'key', 'DECRBY' => 'key decrement',
        // hashes
        'HGET' => 'key field', 'HSET' => 'key field value [field value ...]', 'HSETNX' => 'key field value', 'HMGET' => 'key field [field ...]',
        'HGETALL' => 'key', 'HDEL' => 'key field [field ...]', 'HEXISTS' => 'key field', 'HLEN' => 'key', 'HKEYS' => 'key', 'HVALS' => 'key',
        'HINCRBY' => 'key field increment', 'HSCAN' => 'key cursor [MATCH pattern] [COUNT count]', 'HEXPIRE' => 'key seconds FIELDS numfields field [field ...]',
        // lists
        'LPUSH' => 'key element [element ...]', 'RPUSH' => 'key element [element ...]', 'LPOP' => 'key [count]', 'RPOP' => 'key [count]',
        'LRANGE' => 'key start stop', 'LLEN' => 'key', 'LINDEX' => 'key index', 'LSET' => 'key index element', 'LREM' => 'key count element',
        'LTRIM' => 'key start stop', 'LMOVE' => 'source destination LEFT|RIGHT LEFT|RIGHT', 'LPOS' => 'key element [RANK rank] [COUNT num]',
        // sets
        'SADD' => 'key member [member ...]', 'SREM' => 'key member [member ...]', 'SMEMBERS' => 'key', 'SISMEMBER' => 'key member', 'SCARD' => 'key',
        'SPOP' => 'key [count]', 'SRANDMEMBER' => 'key [count]', 'SINTER' => 'key [key ...]', 'SUNION' => 'key [key ...]', 'SDIFF' => 'key [key ...]',
        'SSCAN' => 'key cursor [MATCH pattern] [COUNT count]',
        // sorted sets
        'ZADD' => 'key [NX|XX] [GT|LT] [CH] [INCR] score member [score member ...]', 'ZREM' => 'key member [member ...]', 'ZSCORE' => 'key member',
        'ZRANGE' => 'key start stop [BYSCORE|BYLEX] [REV] [LIMIT offset count] [WITHSCORES]', 'ZRANK' => 'key member', 'ZREVRANK' => 'key member',
        'ZCARD' => 'key', 'ZCOUNT' => 'key min max', 'ZINCRBY' => 'key increment member', 'ZPOPMIN' => 'key [count]', 'ZPOPMAX' => 'key [count]',
        'ZREMRANGEBYSCORE' => 'key min max', 'ZSCAN' => 'key cursor [MATCH pattern] [COUNT count]',
        // streams
        'XADD' => 'key [MAXLEN [~] threshold] *|id field value [field value ...]', 'XRANGE' => 'key start end [COUNT count]',
        'XREVRANGE' => 'key end start [COUNT count]', 'XLEN' => 'key', 'XDEL' => 'key id [id ...]', 'XTRIM' => 'key MAXLEN|MINID [~] threshold',
        'XREAD' => '[COUNT count] STREAMS key [key ...] id [id ...]', 'XINFO' => 'STREAM|GROUPS|CONSUMERS key [group]',
        'XGROUP' => 'CREATE|DESTROY|SETID|DELCONSUMER key group [id|$] [MKSTREAM]', 'XPENDING' => 'key group [start end count [consumer]]',
        'XACK' => 'key group id [id ...]', 'XCLAIM' => 'key group consumer min-idle-time id [id ...]', 'XAUTOCLAIM' => 'key group consumer min-idle-time start [COUNT count]',
        // other types
        'PFADD' => 'key element [element ...]', 'PFCOUNT' => 'key [key ...]', 'GEOADD' => 'key longitude latitude member', 'GEOSEARCH' => 'key FROMMEMBER member|FROMLONLAT lon lat BYRADIUS radius m|km',
        'SETBIT' => 'key offset 0|1', 'GETBIT' => 'key offset', 'BITCOUNT' => 'key [start end]',
        // scripts, pub/sub
        'EVAL' => 'script numkeys [key ...] [arg ...]', 'EVALSHA' => 'sha1 numkeys [key ...] [arg ...]', 'SCRIPT' => 'LOAD script | EXISTS sha1 | FLUSH',
        'FCALL' => 'function numkeys [key ...] [arg ...]', 'FUNCTION' => 'LIST | LOAD [REPLACE] code | DELETE name', 'PUBLISH' => 'channel message',
        'PUBSUB' => 'CHANNELS [pattern] | NUMSUB [channel ...]',
        // server
        'INFO' => '[section]', 'PING' => '[message]', 'TIME' => '', 'LASTSAVE' => '', 'BGSAVE' => '', 'CONFIG' => 'GET parameter',
        'CLIENT' => 'LIST | INFO | ID | GETNAME', 'SLOWLOG' => 'GET [count] | LEN | RESET', 'LATENCY' => 'LATEST | DOCTOR | HISTORY event',
        'COMMAND' => 'DOCS command | INFO command | COUNT', 'ACL' => 'WHOAMI | CAT',
        // Redis 8 modules
        'JSON.GET' => 'key [path ...]', 'JSON.SET' => 'key path value [NX|XX]', 'JSON.DEL' => 'key [path]', 'TS.ADD' => 'key timestamp value',
        'TS.RANGE' => 'key from to [COUNT count]', 'BF.ADD' => 'key item', 'BF.EXISTS' => 'key item', 'FT.SEARCH' => 'index query [LIMIT offset num]',
    ];
}
