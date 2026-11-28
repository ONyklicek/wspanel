<?php

namespace App\Actions\Databases;

use App\Enums\DatabaseEngine;
use App\Models\Backup;
use App\Models\Database;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Support\CurrentClient;
use Illuminate\Support\Carbon;

/**
 * Mirrors the databases that really exist (with sizes) and their backups.
 * Databases created outside the panel show up unlinked; dropped ones disappear
 * (not those of the other server's sites left out of the mirror).
 */
class SyncDatabases
{
    public function __construct(
        private readonly AgentClient $agent,
        private readonly SystemInfo $system,
    ) {}

    public function handle(): int
    {
        return CurrentClient::unrestricted(function () {
            $count = 0;
            foreach ($this->system->dbEngines() as $engine) {
                $seen = [];
                foreach ($this->agent->call('db.list', ['engine' => $engine->value]) as $db) {
                    $record = Database::updateOrCreate(
                        ['engine' => $engine->value, 'name' => $db['name']],
                        ['size' => $db['size'], 'instance' => $db['instance'] ?? null, 'synced_at' => now()],
                    );
                    $seen[] = $record->id;
                    $this->syncBackups($record);
                    $count++;
                }
                // Databases of the other server's sites left out of the
                // mirror are not here (they stay with their site).
                $elsewhere = Site::acrossClients()->whereNotNull('mirror_node')->get()->filter(fn (Site $s) => $s->runsElsewhere())->modelKeys();
                Database::query()->where('engine', $engine->value)->whereNotIn('id', $seen)
                    ->where(fn ($q) => $q->whereNull('site_id')->orWhereNotIn('site_id', $elsewhere))->delete();
            }

            return $count;
        });
    }

    public function syncBackups(Database $database): void
    {
        CurrentClient::unrestricted(function () use ($database) {
            try {
                $out = $this->agent->call('db.backups', $database->agentParams());
            } catch (AgentException) {
                return;
            }
            $keep = [];
            foreach ($out['backups'] as $b) {
                $keep[] = Backup::updateOrCreate(
                    ['database_id' => $database->id, 'file' => $b['file']],
                    ['size' => $b['size'], 'taken_at' => Carbon::parse($b['created'])],
                )->id;
            }
            $database->backups()->whereNotIn('id', $keep)->delete();
            $schedule = $out['schedule'] ?? ['frequency' => 'off'];
            $database->update([
                'backup_frequency' => $schedule['frequency'],
                // A database just adopted from the server has no value loaded
                // (the column's default lives in the database): 7 like it.
                'backup_keep' => $schedule['keep'] ?? $database->backup_keep ?? 7,
            ]);
        });
    }

    /** @return list<DatabaseEngine> */
    public static function engines(): array
    {
        return app(SystemInfo::class)->dbEngines();
    }
}
