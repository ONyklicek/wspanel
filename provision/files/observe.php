<?php

/**
 * WSPanel: observes this site's requests for the panel, loaded only by the
 * pools of sites that switched it on (auto_prepend_file). Two parts, each on
 * when the pool sets its variables:
 *
 * - Continuous profiling (WSP_PROFILE_*): Excimer notes the call stack every
 *   few ms of a request; the stacks go, collapsed, into the site's spool.
 * - Tracing (WSP_TRACE_*): the opentelemetry extension's function hooks time
 *   the SQL queries, HTTP calls, Redis commands and views of a share of the
 *   requests (and of every slow one), into the site's trace spool. Queries go
 *   as they are written; the agent takes their values out before keeping them.
 *
 * Never breaks a request: any failure skips the observation.
 */
(static function (): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $started = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? '');
    $uri = substr((string) strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'), 0, 300);
    $append = static function (string $spool, array $record): void {
        clearstatcache(true, $spool);
        if (@filesize($spool) > 64 << 20) {
            return; // the agent is behind: drop rather than fill the disk
        }
        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line !== false) {
            @file_put_contents($spool, $line."\n", FILE_APPEND | LOCK_EX);
        }
    };

    // ------------------------------------------------------------ profiling
    $spool = getenv('WSP_PROFILE_SPOOL');
    $period = (int) getenv('WSP_PROFILE_PERIOD');
    if (is_string($spool) && $spool !== '' && $period > 0 && class_exists(\ExcimerProfiler::class, false)) {
        try {
            $profiler = new \ExcimerProfiler();
            $profiler->setPeriod($period / 1000);
            $profiler->setEventType(EXCIMER_REAL);
            $profiler->setMaxDepth(100);
            $profiler->start();
            register_shutdown_function(static function () use ($profiler, $spool, $append, $started, $method, $uri): void {
                try {
                    $profiler->stop();
                    $collapsed = $profiler->getLog()->formatCollapsed();
                    if ($collapsed !== '') {
                        $append($spool, ['t' => time(), 'm' => $method, 'u' => $uri, 'd' => (int) round((microtime(true) - $started) * 1000), 's' => $collapsed]);
                    }
                } catch (\Throwable) {
                }
            });
        } catch (\Throwable) {
        }
    }

    // -------------------------------------------------------------- tracing
    $traceSpool = getenv('WSP_TRACE_SPOOL');
    $ratio = (int) getenv('WSP_TRACE_RATIO');
    $slow = (int) getenv('WSP_TRACE_SLOW');
    if (! is_string($traceSpool) || $traceSpool === '' || ! function_exists('OpenTelemetry\Instrumentation\hook')) {
        return;
    }
    $spans = [];
    $open = [];
    $max = 1000;
    $begin = static function (string $type, string $label) use (&$open): void {
        $open[] = [$type, $label, microtime(true)];
    };
    $end = static function () use (&$open, &$spans, $max, $started): void {
        $s = array_pop($open);
        if ($s !== null && count($spans) < $max) {
            $now = microtime(true);
            $spans[] = [$s[0], substr($s[1], 0, 1000), (int) round(($s[2] - $started) * 1000), (int) round(($now - $s[2]) * 1000 * 10) / 10];
        }
    };
    $hook = 'OpenTelemetry\Instrumentation\hook';
    try {
        // SQL
        $hook('PDO', 'query', static fn ($pdo, array $p) => $begin('sql', (string) ($p[0] ?? '')), static fn () => $end());
        $hook('PDO', 'exec', static fn ($pdo, array $p) => $begin('sql', (string) ($p[0] ?? '')), static fn () => $end());
        $hook('PDOStatement', 'execute', static fn ($st) => $begin('sql', (string) ($st->queryString ?? '')), static fn () => $end());
        $hook('mysqli', 'query', static fn ($db, array $p) => $begin('sql', (string) ($p[0] ?? '')), static fn () => $end());
        $hook(null, 'mysqli_query', static fn ($o, array $p) => $begin('sql', (string) ($p[1] ?? '')), static fn () => $end());
        $hook(null, 'pg_query', static fn ($o, array $p) => $begin('sql', (string) (count($p) > 1 ? $p[1] : ($p[0] ?? ''))), static fn () => $end());
        // HTTP (Guzzle and Laravel's Http use curl)
        $hook(null, 'curl_exec', static function ($o, array $p) use ($begin): void {
            $url = is_object($p[0] ?? null) || is_resource($p[0] ?? null) ? (string) @curl_getinfo($p[0], CURLINFO_EFFECTIVE_URL) : '';
            $u = parse_url($url) ?: [];
            $begin('http', ($u['scheme'] ?? 'http').'://'.($u['host'] ?? '?').(isset($u['port']) ? ':'.$u['port'] : '').($u['path'] ?? '/'));
        }, static fn () => $end());
        // Redis (phpredis and Predis)
        foreach (['get', 'set', 'setex', 'setnx', 'del', 'unlink', 'mget', 'mset', 'exists', 'expire', 'incr', 'incrby', 'decr', 'hget', 'hset', 'hgetall', 'hmget', 'hmset', 'hdel',
            'lpush', 'rpush', 'lpop', 'rpop', 'blpop', 'brpop', 'zadd', 'zrange', 'zrangebyscore', 'zrem', 'sadd', 'smembers', 'eval', 'evalsha', 'pipeline', 'multi', 'exec'] as $cmd) {
            $hook('Redis', $cmd, static fn () => $begin('cache', strtoupper($cmd)), static fn () => $end());
        }
        $hook('Predis\Client', 'executeCommand', static fn ($c, array $p) => $begin('cache', is_object($p[0] ?? null) && method_exists($p[0], 'getId') ? (string) $p[0]->getId() : 'redis'), static fn () => $end());
        // Views
        $hook('Illuminate\View\View', 'render', static fn ($v) => $begin('view', method_exists($v, 'name') ? (string) $v->name() : 'view'), static fn () => $end());
        $hook('Twig\Environment', 'render', static fn ($t, array $p) => $begin('view', is_string($p[0] ?? null) ? $p[0] : 'twig'), static fn () => $end());
    } catch (\Throwable) {
        return;
    }
    register_shutdown_function(static function () use (&$spans, $traceSpool, $append, $started, $method, $uri, $ratio, $slow): void {
        try {
            $ms = (int) round((microtime(true) - $started) * 1000);
            if (! (($slow > 0 && $ms >= $slow) || ($ratio > 0 && random_int(1, 100) <= $ratio))) {
                return;
            }
            $append($traceSpool, ['t' => time(), 'm' => $method, 'u' => $uri, 'd' => $ms, 'c' => (int) http_response_code(),
                'mem' => memory_get_peak_usage(true), 'sp' => $spans]);
        } catch (\Throwable) {
        }
    });
})();
