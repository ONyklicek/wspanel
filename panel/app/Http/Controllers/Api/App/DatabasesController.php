<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Databases\ManageDatabases;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\Backup;
use App\Models\Database;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Mobile API: databases and their backups. */
class DatabasesController
{
    use DescribesTasks;

    public function __construct(private readonly ManageDatabases $databases) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Database::query()->with('site')->orderBy('name')->get()->map(fn (Database $d) => [
            'id' => $d->id, 'name' => $d->name, 'engine' => $d->engine->value, 'size' => $d->size,
            'site_id' => $d->site?->id, 'site' => $d->site?->domain,
        ])->all()]);
    }

    public function backups(int $database): JsonResponse
    {
        $d = $this->find($database);

        return response()->json(['data' => ['schedule' => ['frequency' => $d->backup_frequency ?: 'off', 'keep' => $d->backup_keep],
            'backups' => $d->backups()->get()->map(fn (Backup $b) => ['id' => $b->id, 'file' => $b->file, 'size' => $b->size,
                'created_at' => $b->taken_at?->toIso8601String(), 'before_restore' => $b->isPreRestoreSnapshot()])->all()]]);
    }

    public function backup(int $database): JsonResponse
    {
        return $this->started($this->databases->backupNow($this->find($database)));
    }

    public function restore(int $database, int $backup): JsonResponse
    {
        return $this->started($this->databases->restore($this->find($database)->backups()->findOrFail($backup)));
    }

    public function deleteBackup(int $database, int $backup): Response
    {
        $this->databases->deleteBackup($this->find($database)->backups()->findOrFail($backup));

        return response()->noContent();
    }

    private function find(int $id): Database
    {
        return Database::query()->findOrFail($id);
    }
}
