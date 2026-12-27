<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\ManageCronJobs;
use App\Actions\Sites\ControlSite;
use App\Actions\Sites\ManageEnvironment;
use App\Actions\Sites\ManageFiles;
use App\Actions\Sites\ManageWorkers;
use App\Actions\Sites\SiteTasks;
use App\Actions\SyncCertificatesAndTasks;
use App\Enums\Framework;
use App\Enums\SiteMode;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Http\Controllers\Api\App\Concerns\FindsSites;
use App\Http\Middleware\SignAppResponse;
use App\Models\CronJob;
use App\Models\Service;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Support\AgentTasks;
use App\Support\CronDescription;
use App\Wire\Sites\SiteActions;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/** Mobile API: what is inside a site: files, environment, processes, workers and scheduled jobs. */
class SiteContentController
{
    use DescribesTasks;
    use FindsSites;

    /** One file up or down: the whole body is signed, so it is held in memory. */
    public const MAX_FILE = SignAppResponse::MAX_BODY;

    private const COMMAND = ['required', 'string', 'max:1000', 'regex:/^[A-Za-z0-9:_.\/=@,+\- ]+$/D'];

    private const SCHEDULE = ['required', 'string', 'max:100', 'regex:/^\s*\S+(\s+\S+){4}\s*$/D'];

    public function __construct(private readonly ManageFiles $files, private readonly ManageEnvironment $env) {}

    public function files(Request $request, int $site): JsonResponse
    {
        $data = $request->validate(['path' => ['nullable', 'string', 'max:4096', self::pathRule()]]);

        return response()->json(['data' => array_map(fn (array $e) => ['name' => $e['name'], 'type' => $e['type'], 'size' => (int) $e['size'],
            'modified' => (int) $e['mtime'], 'mode' => $e['mode'], 'target' => $e['target'] ?? null], $this->files->list($this->operational($site), ($data['path'] ?? '') ?: '.'))]);
    }

    /** The file as it is, not JSON. */
    public function readFile(Request $request, int $site): Response
    {
        $s = $this->operational($site);
        $data = $request->validate(['path' => ['required', 'string', 'max:4096', self::pathRule()]]);
        // Asked first: a large file would be copied for nothing.
        $entry = collect($this->files->list($s, dirname($data['path'])))->firstWhere('name', basename($data['path']));
        if ($entry === null || $entry['type'] === 'dir') {
            throw new AgentException('not_found', __('Soubor tu není.'), 'panel');
        }
        $large = fn () => new AgentException('invalid_params', __('Soubor je na přenos do telefonu příliš velký (nejvýš 16 MB), použijte SFTP.'), 'panel');
        if ((int) $entry['size'] > self::MAX_FILE) {
            throw $large();
        }
        $local = $this->local(fn () => $this->files->download($s, $data['path']));
        try {
            clearstatcache(true, $local);
            if ((int) @filesize($local) > self::MAX_FILE) { // a link leads elsewhere
                throw $large();
            }
            $content = @file_get_contents($local);
        } finally {
            @unlink($local);
        }
        if ($content === false) {
            throw new AgentException('internal', __('Soubor se nepodařilo přečíst.'), 'panel');
        }

        return response($content, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff']);
    }

    /**
     * The body is the new content. With if_modified (a text being edited) it
     * is saved only over the version that was read; without it the file must
     * not exist, unless replace says so.
     */
    public function writeFile(Request $request, int $site): Response
    {
        $s = $this->operational($site);
        $data = validator($request->query(), ['path' => ['required', 'string', 'max:4096', self::pathRule()], 'replace' => ['nullable', 'in:0,1'], 'if_modified' => ['nullable', 'integer', 'min:1']])->validate();
        $content = $request->getContent();
        if (strlen($content) > self::MAX_FILE) {
            throw new AgentException('invalid_params', __('Soubor je na nahrání z telefonu příliš velký (nejvýš 16 MB), použijte SFTP.'), 'panel');
        }
        if (isset($data['if_modified'])) {
            if (! mb_check_encoding($content, 'UTF-8')) {
                throw ValidationException::withMessages(['if_modified' => __('Měnit jde jen text v UTF-8.')]);
            }
            $this->files->write($s, $data['path'], $content, (int) $data['if_modified']);

            return response()->noContent();
        }
        $temp = $this->local(fn () => tempnam(sys_get_temp_dir(), 'app-up-') ?: throw new RuntimeException(__('Soubor se nepodařilo uložit.')));
        try {
            if (file_put_contents($temp, $content) !== strlen($content)) {
                throw new AgentException('internal', __('Soubor se nepodařilo uložit.'), 'panel');
            }
            $this->local(function () use ($s, $temp, $data) {
                $this->files->upload($s, $temp, $data['path'], ($data['replace'] ?? '0') === '1');

                return '';
            });
        } finally {
            @unlink($temp);
        }

        return response()->noContent();
    }

    public function fileAction(Request $request, int $site): JsonResponse
    {
        $s = $this->operational($site);
        $path = ['string', 'max:4096', self::pathRule()];
        $data = $request->validate([
            'action' => ['required', 'in:mkdir,rename,delete,chmod,extract,compress'],
            'path' => ['required_unless:action,compress', 'prohibited_if:action,compress', ...$path],
            'to' => ['required_if:action,rename,extract,compress', ...$path],
            'mode' => ['required_if:action,chmod', 'string', 'regex:/^[0-7]{3}$/D'],
            'paths' => ['required_if:action,compress', 'array', 'max:200'], 'paths.*' => $path,
        ]);
        // The site's own root is not something to delete or move.
        if (in_array($data['action'], ['delete', 'rename'], true) && trim($data['path'], './') === '') {
            throw ValidationException::withMessages(['path' => __('Kořenovou složku webu takhle měnit nejde.')]);
        }
        $count = match ($data['action']) {
            'mkdir' => $this->files->mkdir($s, $data['path']),
            'rename' => $this->files->rename($s, $data['path'], $data['to']),
            'delete' => $this->files->delete($s, $data['path']),
            'chmod' => $this->files->chmod($s, $data['path'], $data['mode']),
            'extract' => $this->files->extract($s, $data['path'], $data['to']),
            default => $this->files->compress($s, array_values($data['paths']), $data['to']),
        };

        return response()->json(['data' => ['count' => $count]]);
    }

    /** Secrets by name only: their values never leave the server. */
    public function environment(int $site): JsonResponse
    {
        $out = $this->env->list($this->operational($site));

        return response()->json(['data' => ['variables' => (object) $out['vars'], 'secrets' => (object) $out['secrets'], 'managed' => array_values($out['managed'])]]);
    }

    public function setEnvironment(Request $request, int $site): Response
    {
        $s = $this->operational($site);
        $data = $request->validate(['key' => ['required', 'string', 'regex:'.ManageEnvironment::KEY_RULE.'D'], 'secret' => ['required', 'boolean']]);
        // As sent: the framework trims values and turns an empty one into null.
        $value = ((array) json_decode($request->getContent(), true))['value'] ?? null;
        validator(['value' => $value], ['value' => [$data['secret'] ? 'required' : 'present', 'string', 'max:8192', 'not_regex:/[\r\n\x00]/']])->validate();
        $this->notManaged($s, $data['key']);
        $data['secret'] ? $this->env->setSecret($s, $data['key'], $value) : $this->env->setVariable($s, $data['key'], $value);

        return response()->noContent();
    }

    public function removeEnvironment(int $site, string $key): Response
    {
        $s = $this->operational($site);
        $this->notManaged($s, $key);
        $this->env->remove($s, $key);

        return response()->noContent();
    }

    public function processes(int $site, ControlSite $control, SystemInfo $system): JsonResponse
    {
        $s = $this->operational($site);

        return response()->json(['data' => [
            'processes' => array_map(fn (array $p) => ['kind' => $p['kind'], 'name' => (string) $p['name'], 'unit' => $p['unit'],
                'label' => match ($p['kind']) {
                    'app' => $s->runtimeLabel(), 'task' => __('Úloha #').$p['name'], 'valkey' => 'Valkey / Redis', default => Service::workerName((string) $p['name'])
                },
                'state' => $p['active'] ?? null, 'sub_state' => $p['sub'] ?? null, 'restarts' => (int) ($p['restarts'] ?? 0)], array_values($control->processes($s))),
            'available_workers' => $s->mode === SiteMode::Node ? [] : collect(SiteActions::workerOptions($s->framework->value))->map(fn (string $l, string $id) => ['id' => $id, 'label' => $l])->values()->all(),
        ]]);
    }

    /** POST /sites/{site}/processes/{start|restart|reset|stop} */
    public function controlProcess(Request $request, int $site, string $action): JsonResponse
    {
        $s = $this->operational($site, 'site.'.$action);
        $data = $request->validate(['kind' => ['required', 'in:app,worker,task,valkey'], 'name' => ['nullable', 'required_if:kind,worker,task', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/D']]);
        $title = trim($data['kind'].' '.($data['name'] ?? '')).': '.$action;

        return $this->started(AgentTasks::queue('site.'.$action, ['title' => $s->domain.' – '.$title, 'done' => $s->domain.' – '.$title.' – '.__('hotovo')],
            ControlSite::class, 'control', [$s, $data['kind'], (string) ($data['name'] ?? ''), $action], $s));
    }

    public function addWorker(Request $request, int $site): JsonResponse
    {
        $s = $this->operational($site, 'worker.create');
        $data = $request->validate([
            'worker' => ['required', 'string', Rule::in($s->mode === SiteMode::Node ? [] : array_keys(SiteActions::workerOptions($s->framework->value)))],
            'app' => ['nullable', 'string', 'max:120', 'regex:/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*){0,5}(:[A-Za-z_][A-Za-z0-9_]*)?$/D'],
        ]);
        if (in_array($data['worker'], ManageWorkers::CELERY, true) && $s->framework !== Framework::Django && blank($data['app'] ?? null)) {
            throw ValidationException::withMessages(['app' => __('Zadejte prosím aplikaci Celery.')]);
        }
        $title = __('Přidání workeru :worker', ['worker' => $data['worker']]);

        return $this->started(AgentTasks::queue('worker.create', ['title' => $title, 'done' => $title.' – '.__('hotovo')], SiteTasks::class, 'addWorker', [$s, $data['worker'], $data['app'] ?? null], $s));
    }

    public function removeWorker(int $site, string $worker, ManageWorkers $workers): Response
    {
        $workers->delete($this->operational($site), $worker);

        return response()->noContent();
    }

    public function cron(SyncCertificatesAndTasks $sync, int $site): JsonResponse
    {
        $s = $this->find($site);
        rescue(fn () => $sync->tasks($s), report: false); // the last run and the next one; the stored ones when the agent is silent

        return response()->json(['data' => ['kinds' => self::cronKinds($s), 'jobs' => CronJob::query()->where('site_id', $s->id)->orderBy('id')->get()->map(fn (CronJob $j) => [
            'id' => $j->id, 'kind' => $j->kind, 'command' => implode(' ', $j->args), 'command_line' => $j->commandLine(), 'schedule' => $j->schedule,
            'schedule_label' => CronDescription::cs($j->schedule), 'last_run' => $j->last_run, 'last_result' => $j->last_result, 'next_run' => $j->next_run,
        ])->all()]]);
    }

    public function addCron(Request $request, int $site, ManageCronJobs $cron): Response
    {
        $s = $this->operational($site);
        $cron->create($s, $request->validate(['kind' => ['required', 'string', Rule::in(self::cronKinds($s))], 'command' => self::COMMAND, 'schedule' => self::SCHEDULE]));

        return response()->noContent();
    }

    public function updateCron(Request $request, int $site, int $job, ManageCronJobs $cron): Response
    {
        $s = $this->operational($site);
        $record = CronJob::query()->where('site_id', $s->id)->findOrFail($job);
        $cron->update($record, $request->validate(['kind' => ['required', 'string', Rule::in(self::cronKinds($s))], 'command' => self::COMMAND, 'schedule' => self::SCHEDULE]));

        return response()->noContent();
    }

    public function removeCron(int $site, int $job, ManageCronJobs $cron): Response
    {
        $cron->delete(CronJob::query()->where('site_id', $this->operational($site)->id)->findOrFail($job));

        return response()->noContent();
    }

    /** @return list<string> what a scheduled job of the site can run (as CronJobResource offers) */
    private static function cronKinds(Site $site): array
    {
        return match (true) {
            $site->mode === SiteMode::Node => [],
            $site->framework === Framework::Laravel => ['artisan', 'php'],
            $site->framework === Framework::Symfony => ['console', 'php'],
            $site->framework === Framework::Django => ['manage', 'python'],
            $site->mode === SiteMode::Python => ['python'],
            default => ['php'],
        };
    }

    /** What the panel writes itself (the database, Valkey, mail) is changed where it is set. */
    private function notManaged(Site $site, string $key): void
    {
        if (in_array($key, $this->env->list($site)['managed'], true)) {
            throw new AgentException('conflict', __('Tuto proměnnou spravuje panel (databáze, Valkey, pošta, workery).'), 'panel');
        }
    }

    /**
     * A step on the panel's own disk: its failure is the server's, said as such.
     *
     * @param  Closure(): string  $step
     */
    private function local(Closure $step): string
    {
        try {
            return $step();
        } catch (AgentException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new AgentException('internal', $e->getMessage(), 'panel');
        }
    }

    /** Within the site's home (the agent holds it there as well). */
    private static function pathRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value) || Str::startsWith($value, '/') || Str::contains($value, ["\0", '\\']) || in_array('..', explode('/', $value), true)) {
                $fail(__('Cesta musí být uvnitř webu, bez .. a bez lomítka na začátku.'));
            }
        };
    }
}
