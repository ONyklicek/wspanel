<?php

namespace App\Actions\Sites;

use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentMessages;
use App\Support\AgentTasks;
use App\Support\CurrentClient;
use Illuminate\Support\Number;
use RuntimeException;

/**
 * The key browser of a site's own Valkey or Redis (Web → Valkey): keys and
 * their values by type, edits, the command line, the slow log, the
 * overview, and the longer work in the background — where the memory goes,
 * changes to every key matching a pattern, export and import.
 *
 * Keys travel as base64 ("id"): a key is any bytes. A value is a string, or
 * ['base64' => …, 'escaped' => …] when it is not text.
 */
class BrowseKeyValue
{
    /** Key types the browser knows: type => label. */
    public const TYPES = [
        'string' => 'String',
        'hash' => 'Hash',
        'list' => 'List',
        'set' => 'Set',
        'zset' => 'Sorted set',
        'stream' => 'Stream',
        'ReJSON-RL' => 'JSON',
    ];

    /** Badge colours of the types. */
    public const TYPE_COLORS = [
        'string' => 'info', 'hash' => 'success', 'list' => 'warning', 'set' => 'violet',
        'zset' => 'pink', 'stream' => 'teal', 'ReJSON-RL' => 'orange',
    ];

    /** The folder in the site's home where exports go and imports are read from. */
    public const EXPORT_DIR = 'valkey-export';

    public function __construct(
        private readonly AgentClient $agent,
        private readonly ManageFiles $files,
    ) {}

    /** The id of a key typed in the panel. */
    public static function id(string $key): string
    {
        return base64_encode($key);
    }

    /** How a value is shown: the text, or its escaped bytes. */
    public static function text(mixed $value): string
    {
        return is_array($value) ? (string) ($value['escaped'] ?? '') : (string) $value;
    }

    /** A value is not text: shown escaped, edited as such only by the console. */
    public static function binary(mixed $value): bool
    {
        return is_array($value);
    }

    /** A time to live in words (ms; -1 none). */
    public static function ttl(int $ms): string
    {
        if ($ms < 0) {
            return __('bez expirace');
        }
        $s = intdiv($ms, 1000);

        return match (true) {
            $s < 60 => $s.' s',
            $s < 3600 => intdiv($s, 60).' min',
            $s < 86400 => intdiv($s, 3600).' h '.intdiv($s % 3600, 60).' min',
            default => intdiv($s, 86400).' d '.intdiv($s % 86400, 3600).' h',
        };
    }

    public static function bytes(?int $n): string
    {
        return $n === null ? '—' : Number::fileSize($n, 1);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function info(Site $site): array
    {
        return $this->agent->call('kv.info', ['domain' => $site->domain]);
    }

    /**
     * A page of keys: ['keys' => [...], 'cursor' => …, 'done' => bool, 'total' => int].
     *
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function scan(Site $site, int $db, string $match, ?string $type, string $cursor = '0', int $count = 200): array
    {
        return $this->agent->call('kv.scan', array_filter([
            'domain' => $site->domain, 'db' => $db, 'match' => $match, 'type' => $type, 'cursor' => $cursor, 'count' => $count,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * One key with a page of its value.
     *
     * @param  array{cursor?: string, offset?: int, count?: int, match?: string, rev?: bool}  $page
     * @return array<string, mixed>
     *
     * @throws AgentException
     */
    public function key(Site $site, int $db, string $id, array $page = []): array
    {
        return $this->agent->call('kv.key', ['domain' => $site->domain, 'db' => $db, 'id' => $id] + array_filter($page, fn ($v) => $v !== null && $v !== ''));
    }

    /**
     * A change of one key (kv.edit: set, hset, lrem, rename, expire, delete…).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws AgentException
     */
    public function edit(Site $site, int $db, string $id, string $action, array $params = []): void
    {
        $this->agent->call('kv.edit', ['domain' => $site->domain, 'db' => $db, 'id' => $id, 'action' => $action] + $params);
    }

    /**
     * One line of the console, as valkey-cli would show its reply.
     *
     * @return array{output: string, error: bool, ms: int}
     *
     * @throws AgentException
     */
    public function exec(Site $site, int $db, string $line): array
    {
        $out = $this->agent->call('kv.exec', ['domain' => $site->domain, 'db' => $db, 'line' => $line]);

        return ['output' => (string) ($out['output'] ?? ''), 'error' => (bool) ($out['error'] ?? false), 'ms' => (int) ($out['ms'] ?? 0)];
    }

    /**
     * @return array{entries: list<array<string, mixed>>, slower_than_us: int}
     *
     * @throws AgentException
     */
    public function slowlog(Site $site, bool $reset = false): array
    {
        $out = $this->agent->call('kv.slowlog', ['domain' => $site->domain, 'reset' => $reset]);

        return ['entries' => $out['entries'] ?? [], 'slower_than_us' => (int) ($out['slower_than_us'] ?? 0)];
    }

    /** @throws AgentException */
    public function analyze(Site $site, int $db = -1): AgentTask
    {
        $job = $this->agent->call('kv.analyze', ['domain' => $site->domain, 'db' => $db]);

        return AgentTasks::start($job, 'kv.analyze', [
            'title' => __('Analýza paměti Valkey webu :domain', ['domain' => $site->domain]),
            'done' => __('Analýza paměti hotová'),
        ], self::class.'@describe', $site, 'kv.analyze:'.$site->id);
    }

    /**
     * Every key matching the pattern: deleted, given a time to live, or kept for ever.
     *
     * @throws AgentException
     */
    public function bulk(Site $site, int $db, string $match, ?string $type, string $action, ?int $ttlMs = null): AgentTask
    {
        $job = $this->agent->call('kv.bulk', array_filter([
            'domain' => $site->domain, 'db' => $db, 'match' => $match, 'type' => $type, 'action' => $action, 'ttl_ms' => $ttlMs,
        ], fn ($v) => $v !== null && $v !== ''));

        return AgentTasks::start($job, 'kv.bulk', [
            'title' => match ($action) {
                'delete' => __('Mazání klíčů :match (db :db)', ['match' => $match, 'db' => $db]),
                'expire' => __('Nastavení expirace klíčů :match (db :db)', ['match' => $match, 'db' => $db]),
                default => __('Zrušení expirace klíčů :match (db :db)', ['match' => $match, 'db' => $db]),
            },
            'done' => __('Hromadná akce hotová'),
        ], self::class.'@describe', $site, 'kv.bulk:'.$site->id);
    }

    /**
     * Into a file in the site's home (/valkey-export/…): JSON Lines of the
     * keys chosen, or the server's own RDB snapshot of everything.
     *
     * @throws AgentException
     */
    public function export(Site $site, int $db, ?string $match, ?string $type, string $format, bool $compress = false): AgentTask
    {
        $job = $this->agent->call('kv.export', array_filter([
            'domain' => $site->domain, 'db' => $db, 'match' => $match, 'type' => $type, 'format' => $format,
            'compress' => $format === 'json' && $compress ? true : null,
        ], fn ($v) => $v !== null && $v !== ''));

        return AgentTasks::start($job, 'kv.export', [
            'title' => __('Export Valkey webu :domain', ['domain' => $site->domain]),
            'done' => __('Export hotový'),
        ], self::class.'@describe', $site, 'kv.export:'.$site->id);
    }

    /**
     * A file the person uploaded: an export (JSON Lines, gzip or not), an RDB
     * snapshot or commands, one per line; the agent tells which by its bytes.
     *
     * @throws AgentException
     * @throws RuntimeException the file could not be handed to the agent
     */
    public function import(Site $site, string $localPath, int $db, string $mode): AgentTask
    {
        $name = $this->files->handOver($localPath);
        try {
            $job = $this->agent->call('kv.import', ['domain' => $site->domain, 'upload' => $name, 'db' => $db, 'mode' => $mode]);
        } catch (AgentException $e) {
            $this->files->takeBack($name);
            throw $e;
        }

        return $this->importTask($site, $job);
    }

    /**
     * A file in the site's folder valkey-export (an export of its own, or one
     * put there over SFTP: larger than an upload may be).
     *
     * @throws AgentException
     */
    public function importFromHome(Site $site, string $name, int $db, string $mode): AgentTask
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name) !== 1) {
            throw new AgentException('invalid_params', __('Neplatný název souboru.'), 'kv.import');
        }
        $job = $this->agent->call('kv.import', ['domain' => $site->domain, 'path' => '/'.self::EXPORT_DIR.'/'.$name, 'db' => $db, 'mode' => $mode]);

        return $this->importTask($site, $job);
    }

    /**
     * Keys from another site of this server, or from another server, key by
     * key (any Valkey or Redis, of any version).
     *
     * @param  array{from?: string, host?: string, port?: int, tls?: bool, insecure?: bool, user?: string, password?: string, allow_local?: bool}  $source
     *
     * @throws AgentException
     */
    public function migrate(Site $site, array $source, int $db, ?string $match, string $mode): AgentTask
    {
        if (isset($source['from'])) {
            // Whatever the form sent: a site this person may open (the client scope), with its own server.
            $from = Site::query()->where('domain', $source['from'])->whereNotNull('valkey')->whereKeyNot($site->getKey())->first();
            if ($from === null) {
                throw new AgentException('not_found', __('Zdrojový web neexistuje nebo nemá Valkey.'), 'kv.migrate');
            }
            $source = ['from' => $from->domain];
        } else {
            // A local or private address (this server's other services, the LAN) only for the administrator.
            $source['allow_local'] = ! CurrentClient::restricted();
        }
        $job = $this->agent->call('kv.migrate', array_filter([
            ...$source, 'domain' => $site->domain, 'db' => $db, 'match' => $match, 'mode' => $mode,
        ], fn ($v) => $v !== null && $v !== '' && $v !== false));

        return AgentTasks::start($job, 'kv.migrate', [
            'title' => __('Migrace dat do webu :domain', ['domain' => $site->domain]),
            'done' => __('Migrace hotová'),
        ], self::class.'@describe', $site, 'kv.migrate:'.$site->id);
    }

    /** @param  array<string, mixed>  $job */
    private function importTask(Site $site, array $job): AgentTask
    {
        return AgentTasks::start($job, 'kv.import', [
            'title' => __('Import do Valkey webu :domain', ['domain' => $site->domain]),
            'done' => __('Import hotový'),
        ], self::class.'@describe', $site, 'kv.import:'.$site->id);
    }

    /**
     * The exports kept in the site's home, newest first.
     *
     * @return list<array{name: string, path: string, size: int, mtime: int}>
     */
    public function exports(Site $site): array
    {
        try {
            $entries = $this->files->list($site, self::EXPORT_DIR);
        } catch (AgentException) {
            return []; // nothing exported yet: no folder
        }

        return collect($entries)
            ->filter(fn (array $e) => ($e['type'] ?? '') === 'file' && ! str_starts_with((string) $e['name'], '.') && ! str_ends_with((string) $e['name'], '.part'))
            ->map(fn (array $e) => ['name' => (string) $e['name'], 'path' => self::EXPORT_DIR.'/'.$e['name'], 'size' => (int) ($e['size'] ?? 0), 'mtime' => (int) ($e['mtime'] ?? 0)])
            ->sortByDesc('mtime')->values()->all();
    }

    /** The task's own words for its toast (a handler of the background tasks above). */
    public function describe(AgentTask $task): void
    {
        if ($task->status !== AgentTask::DONE) {
            return;
        }
        $out = (array) $task->output;
        $body = match ($task->op) {
            'kv.analyze' => __(':keys klíčů, :bytes', ['keys' => Number::format((int) ($out['keys'] ?? 0)), 'bytes' => self::bytes((int) ($out['bytes'] ?? 0))]),
            'kv.bulk' => __('Odpovídalo :m klíčů, změněno :c.', ['m' => Number::format((int) ($out['matched'] ?? 0)), 'c' => Number::format((int) ($out['changed'] ?? 0))]),
            'kv.export' => ($out['format'] ?? '') === 'rdb'
                ? __('Snímek RDB uložen do :path.', ['path' => $out['path'] ?? ''])
                : __(':keys klíčů uloženo do :path.', ['keys' => Number::format((int) ($out['keys'] ?? 0)), 'path' => $out['path'] ?? ''])
                    .((int) ($out['skipped'] ?? 0) > 0 ? ' '.__('Vynecháno :n klíčů typu, který export neumí (:types).', ['n' => $out['skipped'], 'types' => implode(', ', array_keys((array) ($out['skipped_types'] ?? [])))]) : ''),
            'kv.import' => self::imported($out),
            'kv.migrate' => __('Z :source.', ['source' => $out['source'] ?? '']).' '.self::imported($out),
            default => null,
        };
        if ($body !== null) {
            $task->forceFill(['body' => $body])->save();
        }
    }

    /**
     * How an import went, in words: keys or commands written, keys kept,
     * the first errors with their lines.
     *
     * @param  array<string, mixed>  $out
     */
    public static function imported(array $out): string
    {
        $parts = (int) ($out['commands'] ?? 0) > 0
            ? [__('Provedeno :n příkazů', ['n' => Number::format((int) $out['commands'])])]
            : [__('Zapsáno :keys klíčů', ['keys' => Number::format((int) ($out['keys'] ?? 0))])];
        if ((int) ($out['skipped'] ?? 0) > 0) {
            $parts[] = __('ponecháno :n existujících', ['n' => Number::format((int) $out['skipped'])]);
        }
        if ((int) ($out['expired'] ?? 0) > 0) {
            $parts[] = __('vynecháno :n už vypršelých', ['n' => Number::format((int) $out['expired'])]);
        }
        $text = implode(', ', $parts).'.';
        if ((int) ($out['evicted'] ?? 0) > 0) {
            $text .= ' '.__('Pozor: server během zápisu vyhodil :n klíčů, protože narazil na limit paměti :max. Zvyšte limit v nastavení webu (Valkey) a přenos zopakujte.', [
                'n' => Number::format((int) $out['evicted']), 'max' => self::bytes((int) ($out['maxmemory'] ?? 0)),
            ]);
        }
        if ((int) ($out['unreadable'] ?? 0) > 0) {
            $text .= ' '.__('Vynecháno :n klíčů typu, který přenos neumí (:types).', ['n' => $out['unreadable'], 'types' => implode(', ', array_keys((array) ($out['skipped_types'] ?? [])))]);
        }
        if ((int) ($out['errors'] ?? 0) > 0) {
            $samples = array_map(fn (string $s) => match (true) {
                preg_match('/^line (\d+): (.*)$/s', $s, $m) === 1 => __('řádek :n: :error', ['n' => $m[1], 'error' => AgentMessages::cs($m[2])]),
                preg_match('/^key (.*?): (.*)$/s', $s, $m) === 1 => __('klíč :key: :error', ['key' => $m[1], 'error' => AgentMessages::cs($m[2])]),
                default => (string) AgentMessages::cs($s),
            }, array_slice((array) ($out['error_samples'] ?? []), 0, 3));
            $text .= ' '.__('Chyb: :n.', ['n' => $out['errors']]).' '.implode(' ', $samples);
        }

        return $text;
    }

    /**
     * The last finished run of a background task of the site (its output).
     *
     * @return array<string, mixed>|null
     */
    public static function lastResult(Site $site, string $op): ?array
    {
        $task = AgentTask::query()->where('op', $op)->where('subject_type', $site->getMorphClass())->where('subject_id', $site->getKey())
            ->where('status', AgentTask::DONE)->latest('id')->first();

        return $task === null ? null : (array) $task->output + ['finished_at' => $task->finished_at?->toIso8601String()];
    }

    /** A background task of the site is still running. */
    public static function running(Site $site, string $op): bool
    {
        return AgentTask::query()->running()->where('op', $op)->where('subject_type', $site->getMorphClass())->where('subject_id', $site->getKey())->exists();
    }
}
