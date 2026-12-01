<?php
// Managed by WSPanel: OPcache of this PHP version, for the panel's
// Diagnostics. Run only by the agent through the idle pool (root-only
// socket, as nobody); it reports numbers, never file names.
header('Content-Type: application/json');
if (!function_exists('opcache_get_status')) {
    echo json_encode(['enabled' => false]);
    return;
}
$s = opcache_get_status(false);
$c = opcache_get_configuration();
if ($s === false) {
    echo json_encode(['enabled' => false]);
    return;
}
$m = $s['memory_usage'] ?? [];
$st = $s['opcache_statistics'] ?? [];
$i = $s['interned_strings_usage'] ?? [];
echo json_encode([
    'enabled' => (bool) ($s['opcache_enabled'] ?? false),
    'memory_used' => (int) ($m['used_memory'] ?? 0),
    'memory_free' => (int) ($m['free_memory'] ?? 0),
    'memory_wasted' => (int) ($m['wasted_memory'] ?? 0),
    'strings_used' => (int) ($i['used_memory'] ?? 0),
    'strings_size' => (int) ($i['buffer_size'] ?? 0),
    'scripts' => (int) ($st['num_cached_scripts'] ?? 0),
    'max_scripts' => (int) ($c['directives']['opcache.max_accelerated_files'] ?? 0),
    'hits' => (int) ($st['hits'] ?? 0),
    'misses' => (int) ($st['misses'] ?? 0),
    'hit_rate' => round((float) ($st['opcache_hit_rate'] ?? 0), 2),
    'oom_restarts' => (int) ($st['oom_restarts'] ?? 0),
    'hash_restarts' => (int) ($st['hash_restarts'] ?? 0),
    'manual_restarts' => (int) ($st['manual_restarts'] ?? 0),
    'start_time' => (int) ($st['start_time'] ?? 0),
    'jit' => (bool) ($s['jit']['on'] ?? false),
]);
