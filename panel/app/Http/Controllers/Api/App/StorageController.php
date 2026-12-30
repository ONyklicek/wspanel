<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Server\ManageStorage;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Http\Controllers\Api\App\Concerns\RunsOnce;
use App\Services\Agent\AgentException;
use App\Support\BackgroundJobs;
use App\Support\ReadsStorage;
use App\Support\RunningTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Mobile API: the server's disks, what is kept on them and moving it (every route has can:admin). */
class StorageController
{
    use DescribesTasks;
    use ReadsStorage;
    use RunsOnce;

    private const JOBS = ['storage-move', 'storage-prepare', 'storage-attach', 'storage-grow'];

    private const MOUNT = ['required', 'string', 'max:64', 'regex:/^(\/[A-Za-z0-9_][A-Za-z0-9._-]*)+$/D'];

    /** @var array<string, mixed> */
    private array $status = [];

    public function __construct(private readonly ManageStorage $storage) {}

    /** GET /server/storage */
    public function show(): JsonResponse
    {
        $this->status = $this->storage->status();
        $disk = fn (array $d) => ['name' => $d['name'], 'size' => (int) $d['size'], 'model' => ($d['model'] ?? '') ?: null, 'serial' => ($d['serial'] ?? '') ?: null, 'bus' => ($d['bus'] ?? '') ?: null];

        return response()->json(['data' => [
            'disks' => array_map(fn (array $d) => ['mount' => $d['mount'], 'type' => $d['type'], 'total' => (int) $d['total'], 'free' => (int) $d['free'],
                'usable' => (bool) ($d['usable'] ?? false), 'why' => $this->whyNot($d), 'spinning' => (bool) ($d['spinning'] ?? false), 'forecast' => $this->forecast($d),
                'grow' => ($d['grow'] ?? null) === null ? null : ['possible' => ManageStorage::growth($d) !== null, 'by' => (int) $d['grow']['by'],
                    'partial' => $d['grow']['kind'] === 'lvm', 'detail' => $this->growthText($d)]], $this->status['disks']),
            'places' => array_map(fn (array $p) => ['kind' => $p['kind'], 'title' => $this->kindLabel($p['kind']), 'folder' => $p['folder'], 'disk' => $p['disk'],
                'size' => (int) ($p['size'] ?? 0), 'size_complete' => (bool) ($p['counted'] ?? true), 'moved' => (bool) ($p['moved'] ?? false), 'connected' => (bool) ($p['connected'] ?? true),
                'outage' => ($p['service'] ?? false) ? $this->outage($p['kind']) : null,
                'targets' => collect(ManageStorage::targets($this->status, $p['kind']))->map(fn (string $title, string $to) => ['disk' => $to, 'title' => $title])->values()->all()], $this->status['places']),
            'others' => array_map(fn (array $o) => ['kind' => $o['kind'], 'title' => $this->kindLabel($o['kind']), 'disk' => $o['disk']], $this->status['others']),
            'blank' => array_map($disk, $this->status['blank']),
            'found' => array_map(fn (array $d) => $disk($d) + ['type' => ($d['type'] ?? '') ?: null, 'label' => ($d['label'] ?? '') ?: null, 'uuid' => ($d['uuid'] ?? '') ?: null,
                'attachable' => ($d['why'] ?? '') === '', 'detail' => $this->foundText($d)], $this->status['found']),
            'free_mount' => ManageStorage::freeMount($this->status),
            'advice' => array_map(fn (array $a) => ['level' => $a['level'], 'title' => $this->adviceTitle($a), 'detail' => $this->adviceText($a), 'mount' => $a['mount'],
                'action' => match (true) {
                    $a['grow'] !== null => ['do' => 'grow', 'mount' => $a['mount']],
                    $a['kind'] !== null => ['do' => 'move', 'kind' => $a['kind'], 'disk' => $a['to']],
                    $a['blank'] !== null => ['do' => 'prepare', 'name' => $a['blank']],
                    default => null,
                }], $this->advice()),
            'running' => array_values(array_map(fn (string $job) => substr($job, 8), array_filter(self::JOBS, fn (string $job) => RunningTasks::has($job)))),
        ]]);
    }

    /** POST /server/storage/rescan: a disk made larger in the hypervisor is seen without a restart. */
    public function rescan(): JsonResponse
    {
        return response()->json(['data' => ['grown' => $this->storage->rescan()]]);
    }

    public function move(Request $request): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'string', 'max:40'], 'disk' => ['required', 'string', 'max:255']]);
        $this->load('storage-move');
        if (! array_key_exists($data['disk'], ManageStorage::targets($this->status, $data['kind']))) {
            throw ValidationException::withMessages(['disk' => __('Na tento disk to přesunout nejde.')]);
        }
        $what = ['what' => $this->kindLabel($data['kind'])];

        return $this->start('storage-move', $this->storage->move($data['kind'], $data['disk']), __('Přesun na jiný disk: :what', $what), __('Přesunuto na jiný disk: :what', $what));
    }

    /** by (bytes) counts only where a part can be taken: in a volume group. */
    public function grow(Request $request): JsonResponse
    {
        $data = $request->validate(['mount' => ['required', 'string', 'max:255'], 'by' => ['nullable', 'integer', 'min:'.(1 << 30)]]);
        $this->load('storage-grow');
        $disk = $this->growable()->get($data['mount']) ?? throw ValidationException::withMessages(['mount' => __('Tento disk zvětšit nejde.')]);
        $by = $disk['grow']['kind'] === 'lvm' && isset($data['by']) ? (int) $data['by'] : null;
        $what = ['disk' => $disk['mount']];

        return $this->start('storage-grow', $this->storage->grow($disk, $by), __('Zvětšení disku :disk', $what), __('Disk :disk je větší', $what));
    }

    /** Mounts a disk with data as it is. */
    public function attach(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:64'], 'uuid' => ['required', 'string', 'max:64'], 'mount' => self::MOUNT]);
        $this->load('storage-attach');
        $disk = $this->attachable()->get($data['name']);
        if ($disk === null || ($disk['uuid'] ?? '') !== $data['uuid']) {
            throw self::changed();
        }
        $what = ['disk' => '/dev/'.$data['name'], 'mount' => $data['mount']];

        return $this->start('storage-attach', $this->storage->attach($disk, $data['mount']), __('Připojení disku :disk', $what), __('Disk :disk je připojený ve složce :mount', $what));
    }

    /**
     * Formats an empty disk. Its size and serial number are those the phone
     * showed: the name alone may be another disk's after a restart.
     */
    public function prepare(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:64'], 'size' => ['required', 'integer'], 'serial' => ['present', 'nullable', 'string', 'max:255'],
            'mount' => self::MOUNT, 'old_data' => ['sometimes', 'boolean'], 'confirm' => ['required', 'same:name']]);
        $this->load('storage-prepare');
        $disk = collect($this->status['blank'])->firstWhere('name', $data['name']);
        if ($disk === null || (int) $disk['size'] !== (int) $data['size'] || ($disk['serial'] ?? '') !== (string) $data['serial']) {
            throw self::changed();
        }
        $what = ['disk' => '/dev/'.$data['name'], 'mount' => $data['mount']];

        return $this->start('storage-prepare', $this->storage->prepare($disk, $data['mount'], (bool) ($data['old_data'] ?? false)), __('Příprava disku :disk', $what), __('Disk :disk je připravený ve složce :mount', $what));
    }

    /** The disks as they are now: what is asked for is checked against them, not against what the phone last saw. */
    private function load(string $job): void
    {
        $this->idle($job);
        $this->status = $this->storage->status();
    }

    /** @param  array<string, mixed>  $job */
    private function start(string $key, array $job, string $title, string $done): JsonResponse
    {
        return $this->started(BackgroundJobs::start($key, $job, ['title' => $title, 'done' => $done], str_replace('-', '.', $key)));
    }

    private static function changed(): AgentException
    {
        return new AgentException('conflict', __('Disky se mezitím změnily. Načtěte je znovu.'), 'panel');
    }
}
