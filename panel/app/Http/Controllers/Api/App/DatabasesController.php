<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Databases\ManageDatabases;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\Backup;
use App\Models\Client;
use App\Models\Database;
use App\Models\Site;
use App\Services\Agent\SystemInfo;
use App\Support\CurrentClient;
use App\Wire\Resources\DatabaseResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    /** The password is in this answer only, and only without a site (a site gets it into its .env). */
    public function store(Request $request, SystemInfo $system): JsonResponse
    {
        $data = $request->validate([
            'engine' => ['required', 'string', Rule::in(array_map(fn ($e) => $e->value, $system->dbEngines()))],
            'name' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,47}$/D', Rule::notIn(DatabaseResource::RESERVED)],
            'site_id' => ['nullable', 'integer'],
            'dedicated' => ['nullable', 'boolean'],
        ]);
        $site = isset($data['site_id']) ? Site::query()->findOrFail($data['site_id']) : null;
        $instance = null;
        if ($data['dedicated'] ?? false) {
            $instance = DatabaseResource::siteInstance($site?->id, $data['engine'])['id'] ?? null;
            if ($instance === null) {
                throw ValidationException::withMessages(['dedicated' => __('Web nemá vlastní databázový server tohoto druhu.')]);
            }
        }
        // create() would take over the record of one that is there.
        $name = ManageDatabases::nameFor($site !== null ? $site->client : Client::find(CurrentClient::id()), $data['name']);
        if (Database::acrossClients()->where('engine', $data['engine'])->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => __('Databáze s tímto názvem už existuje.')]);
        }
        $out = $this->databases->create($data['engine'], $data['name'], $site, $instance);

        return response()->json(['data' => ['id' => $out['database']->id, 'name' => $out['database']->name, 'password' => $out['password']]], 201);
    }

    /** A new password: into the site's .env, or in this answer only. */
    public function resetPassword(int $database): JsonResponse
    {
        return response()->json(['data' => ['password' => $this->databases->resetPassword($this->find($database))]]);
    }

    public function schedule(Request $request, int $database): JsonResponse
    {
        $data = $request->validate(['frequency' => ['required', 'in:off,daily,weekly'], 'keep' => ['required', 'integer', 'between:1,90']]);
        $this->databases->schedule($this->find($database), $data['frequency'], (int) $data['keep']);

        return response()->json(['data' => ['frequency' => $data['frequency'], 'keep' => (int) $data['keep']]]);
    }

    /** The database with all its data. */
    public function destroy(int $database): Response
    {
        $this->databases->drop($this->find($database));

        return response()->noContent();
    }

    private function find(int $id): Database
    {
        return Database::query()->findOrFail($id);
    }
}
