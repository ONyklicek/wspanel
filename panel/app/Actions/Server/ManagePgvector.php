<?php

namespace App\Actions\Server;

use App\Enums\DatabaseEngine;
use App\Models\AgentTask;
use App\Models\Database;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use Illuminate\Support\Facades\Cache;

/**
 * pgvector: vector search in PostgreSQL (embeddings, similarity search for
 * AI features). The package once on the server (a module); a database gets
 * the extension from the panel, since creating it needs a superuser.
 */
class ManagePgvector
{
    public function __construct(private readonly AgentClient $agent) {}

    /** @return array{installed: bool, postgresql?: bool, databases?: list<string>} */
    public function status(): array
    {
        return Cache::remember('pgvector.status', 30, fn () => rescue(fn () => $this->agent->call('pgvector.status'), ['installed' => false], report: false));
    }

    public function installed(): bool
    {
        return (bool) ($this->status()['installed'] ?? false);
    }

    /** @throws AgentException */
    public function install(): AgentTask
    {
        Cache::forget('pgvector.status');

        return AgentTasks::start($this->agent->call('pgvector.install'), 'pgvector.install', [
            'title' => __('Instalace pgvector'),
            'done' => __('pgvector nainstalován'),
            'body' => __('Databáze PostgreSQL ho zapne v Databáze → pgvector.'),
        ], self::class.'@changed', key: 'pgvector');
    }

    /** @throws AgentException */
    public function uninstall(): AgentTask
    {
        Cache::forget('pgvector.status');

        return AgentTasks::start($this->agent->call('pgvector.uninstall'), 'pgvector.uninstall', [
            'title' => __('Odinstalace pgvector'),
            'done' => __('pgvector odinstalován'),
        ], self::class.'@changed', key: 'pgvector');
    }

    public function changed(AgentTask $task): void
    {
        Cache::forget('pgvector.status');
    }

    public static function applies(Database $database): bool
    {
        return $database->engine === DatabaseEngine::PostgreSql;
    }

    /**
     * The extension in the database on or off (off fails while a table uses it).
     *
     * @throws AgentException
     */
    public function set(Database $database, bool $enabled): void
    {
        if (! self::applies($database)) {
            throw new AgentException('invalid', __('pgvector je jen pro PostgreSQL.'), 'panel');
        }
        $this->agent->call('db.pgvector', ['name' => $database->name, 'enabled' => $enabled]);
        $database->update(['pgvector' => $enabled]);
        Cache::forget('pgvector.status');
    }

    /**
     * The site's PostgreSQL databases marked as the server finds them: a
     * database copied in with its dump (an import) brings the extension along.
     */
    public function syncSite(Site $site): void
    {
        Cache::forget('pgvector.status');
        if (! $this->installed()) {
            return;
        }
        $using = (array) ($this->status()['databases'] ?? []);
        foreach ($site->databases()->where('engine', DatabaseEngine::PostgreSql)->get() as $database) {
            $database->update(['pgvector' => in_array($database->name, $using, true)]);
        }
    }
}
