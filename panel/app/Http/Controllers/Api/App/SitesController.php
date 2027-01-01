<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Monitoring\SiteErrors;
use App\Actions\Sites\ControlSite;
use App\Actions\Sites\ManageDeploys;
use App\Actions\Sites\ManageSiteBackups;
use App\Actions\Sites\OperateSite;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\Deployment;
use App\Models\Service;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Support\AgentMessages;
use App\Support\ConsoleText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Mobile API: sites, their deploys, logs, errors and backups. The owner scope
 * decides which sites exist for the phone's user; another client's is a 404.
 */
class SitesController
{
    use DescribesTasks;

    public function __construct(private readonly OperateSite $operate, private readonly ManageDeploys $deploys, private readonly ManageSiteBackups $backups) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => Site::query()->orderBy('domain')->get()->map(fn (Site $s) => $this->site($s))->all()]);
    }

    public function show(int $site, ControlSite $control): JsonResponse
    {
        $s = $this->find($site);
        $last = Deployment::query()->where('site_id', $s->id)->latest('started_at')->first();

        return response()->json(['data' => $this->site($s) + [
            'aliases' => array_values($s->edge_settings['aliases'] ?? []),
            'problem' => $s->last_error ?: ($s->health_ok === false ? $s->health_error : null),
            'health_checked_at' => $s->health_checked_at?->toIso8601String(),
            'databases' => $s->databases()->orderBy('name')->get()->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'engine' => $d->engine->value])->all(),
            'services' => $s->services()->orderBy('unit')->get()->map(fn (Service $x) => ['label' => $x->label(), 'state' => $x->active_state, 'state_label' => $x->stateLabel()])->all(),
            'log_sources' => collect($control->logSources($s))->map(fn (string $label, string $id) => ['id' => $id, 'label' => $label])->values()->all(),
            'open_errors' => $s->errorsElsewhere() ? 0 : SiteErrorIssue::query()->where('site_id', $s->id)->where('status', 'open')->count(),
            'errors_elsewhere' => $s->errorsElsewhere(),
            'last_deploy' => $last === null ? null : ['release' => $last->release, 'status' => $last->status, 'version' => $last->versionLabel(), 'started_at' => $last->started_at?->toIso8601String()],
        ]]);
    }

    public function restart(Request $request, int $site): JsonResponse
    {
        $data = $request->validate(['workers' => ['nullable', 'boolean']]);

        return $this->started($this->operate->restart($this->find($site), (bool) ($data['workers'] ?? true)));
    }

    public function enable(int $site): JsonResponse
    {
        return $this->started($this->operate->enable($this->find($site)));
    }

    public function disable(int $site): JsonResponse
    {
        return $this->started($this->operate->disable($this->find($site)));
    }

    /** The end of one of the site's logs. */
    public function logs(Request $request, int $site, ControlSite $control): JsonResponse
    {
        $s = $this->find($site);
        $data = $request->validate(['source' => ['required', 'string', 'in:'.implode(',', array_keys($control->logSources($s)))], 'lines' => ['nullable', 'integer', 'min:1', 'max:1000']]);
        $out = $control->logs($s, $data['source'], lines: (int) ($data['lines'] ?? 200));

        return response()->json(['data' => ['text' => ($out['missing'] ?? false) ? '' : ConsoleText::tidy((string) ($out['text'] ?? ''))]]);
    }

    /** The newest 100 application errors in a state (open unless said). */
    public function errors(Request $request, int $site): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', 'in:open,resolved,ignored']]);

        $s = $this->find($site);
        if ($s->errorsElsewhere()) {
            return response()->json(['data' => []]); // kept by the server the site runs on
        }

        return response()->json(['data' => SiteErrorIssue::query()->where('site_id', $s->id)->where('status', $data['status'] ?? 'open')
            ->latest('last_seen')->limit(100)->get()->map(fn (SiteErrorIssue $i) => $this->issue($i))->all()]);
    }

    public function updateError(Request $request, int $site, int $issue, SiteErrors $errors): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:open,resolved,ignored']]);
        $record = SiteErrorIssue::query()->where('site_id', $this->find($site)->id)->findOrFail($issue);
        $errors->setStatus($record, $data['status']);

        return response()->json(['data' => $this->issue($record)]);
    }

    /** Deploys, newest first, and the releases a rollback can go to. */
    public function deploys(int $site): JsonResponse
    {
        $out = $this->deploys->history($this->find($site));
        $current = (string) ($out['current'] ?? '');

        return response()->json(['data' => [
            'configured' => ($out['config']['repo'] ?? '') !== '', 'branch' => ($out['config']['branch'] ?? '') ?: null,
            'running' => (bool) ($out['running'] ?? false), 'current' => $current ?: null,
            'rollback_to' => array_values(array_reverse(array_filter($out['releases'] ?? [], fn (string $r) => $r !== $current))),
            'deploys' => array_map(fn (array $d) => ['release' => $d['id'], 'status' => $d['status'], 'ref' => ($d['ref'] ?? '') ?: null, 'commit' => ($d['commit'] ?? '') ?: null,
                'started_at' => $d['started'] ?? null, 'finished_at' => $d['finished'] ?? null, 'error' => AgentMessages::cs($d['error'] ?? null)], array_values($out['deploys'])),
        ]]);
    }

    public function deploy(Request $request, int $site): JsonResponse
    {
        $data = $request->validate(['ref' => OperateSite::REF_RULES]);

        return response()->json(['data' => ['release' => $this->operate->deploy($this->find($site), $data['ref'] ?? null)]], 202);
    }

    /** What the deploy wrote since the offset; ask again with the one returned while it runs. */
    public function deployLog(Request $request, int $site, string $release): JsonResponse
    {
        $data = $request->validate(['offset' => ['nullable', 'integer', 'min:0']]);
        $out = $this->deploys->log($this->find($site), $release, (int) ($data['offset'] ?? 0));

        [$text, $offset] = ConsoleText::plainPart((string) $out['content'], (int) $out['offset'], $out['status'] === 'running');

        return response()->json(['data' => ['text' => $text, 'offset' => $offset, 'status' => $out['status']]]);
    }

    public function rollback(Request $request, int $site): JsonResponse
    {
        $data = $request->validate(['release' => ['required', 'string', 'max:64']]);

        return $this->started($this->operate->rollback($this->find($site), $data['release']));
    }

    public function backups(int $site): JsonResponse
    {
        $out = $this->backups->list($this->find($site));

        return response()->json(['data' => ['schedule' => $out['schedule'], 'backups' => array_map(fn (array $b) => [
            'file' => $b['file'], 'size' => $b['size'], 'created_at' => $b['created']->toIso8601String(), 'before_restore' => $b['pre_restore'],
        ], $out['backups'])]]);
    }

    public function backup(Request $request, int $site): JsonResponse
    {
        $data = $request->validate(['databases' => ['nullable', 'boolean']]);

        return $this->started($this->backups->backupNow($this->find($site), (bool) ($data['databases'] ?? true)));
    }

    /** What to restore is said each time: nothing is overwritten by default. */
    public function restoreBackup(Request $request, int $site, string $file): JsonResponse
    {
        $data = $request->validate(['files' => ['required', 'boolean'], 'databases' => ['required', 'boolean']]);

        return $this->started($this->backups->restore($this->find($site), $file, (bool) $data['files'], (bool) $data['databases']));
    }

    public function deleteBackup(int $site, string $file): Response
    {
        $this->backups->delete($this->find($site), $file);

        return response()->noContent();
    }

    private function find(int $id): Site
    {
        return Site::query()->findOrFail($id);
    }

    /** Every open error resolved, those the phone has not listed too. */
    public function resolveErrors(int $site, SiteErrors $errors): JsonResponse
    {
        return response()->json(['data' => ['changed' => $errors->resolveAll($this->find($site))]]);
    }

    /** The listed errors (ids), or all of them; never all by leaving something out. */
    public function deleteErrors(Request $request, int $site, SiteErrors $errors): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required_without:all', 'prohibits:all,ignored', 'string', 'regex:/^\d{1,18}(,\d{1,18}){0,99}$/D'],
            'all' => ['required_without:ids', 'in:1'],
            'ignored' => ['nullable', 'boolean'],
        ]);
        $s = $this->find($site);
        $changed = isset($data['ids'])
            ? $errors->delete($s, array_map(intval(...), explode(',', $data['ids'])))
            : $errors->deleteAll($s, (bool) ($data['ignored'] ?? false));

        return response()->json(['data' => ['changed' => $changed]]);
    }

    /** @return array<string, mixed> */
    private function site(Site $s): array
    {
        return ['id' => $s->id, 'domain' => $s->domain, 'url' => $s->url(), 'runtime' => $s->runtimeLabel(), 'framework' => $s->framework->value,
            'enabled' => (bool) $s->enabled, 'operational' => $s->isOperational(),
            'state' => $s->stateLabel(), 'level' => $s->stateColor()];
    }

    /** @return array<string, mixed> */
    private function issue(SiteErrorIssue $i): array
    {
        return ['id' => $i->id, 'status' => $i->status, 'level' => $i->level, 'type' => $i->type, 'message' => $i->message, 'location' => $i->location,
            'trace' => $i->trace ?? [], 'count' => $i->count, 'first_seen' => $i->first_seen?->toIso8601String(), 'last_seen' => $i->last_seen?->toIso8601String(),
            'first_release' => $i->first_release, 'last_release' => $i->last_release];
    }
}
