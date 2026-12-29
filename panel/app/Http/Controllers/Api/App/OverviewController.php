<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Monitoring\ServerMetrics;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\Attention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

/** Mobile API: the server at a glance and what runs in the background. */
class OverviewController
{
    use DescribesTasks;

    public function __construct(private readonly ServerMetrics $metrics) {}

    /** GET /overview: what needs attention, the sites, running tasks; the server's load for an administrator. */
    public function show(Request $request): JsonResponse
    {
        $sites = Site::query()->get();

        return response()->json(['data' => [
            'attention' => array_map(fn (array $i) => Arr::only($i, ['level', 'key', 'title', 'detail', 'target']), Attention::items()),
            'server' => Gate::allows('admin') ? $this->server() : null,
            'sites' => ['total' => $sites->count(), 'off' => $sites->where('enabled', false)->count(),
                'failing' => $sites->filter(fn (Site $s) => $s->stateColor() === 'danger')->count()],
            'tasks' => AgentTask::query()->visibleTo($request->user())->running()->latest('id')->get()->map(fn (AgentTask $t) => $this->task($t))->all(),
        ]]);
    }

    /** GET /metrics?range=1h|24h|7d|30d: averages for charts (administrators). */
    public function metrics(Request $request): JsonResponse
    {
        abort_unless(Gate::allows('admin'), 403);
        $data = $request->validate(['range' => ['nullable', 'in:'.implode(',', array_keys(ServerMetrics::RANGES))]]);
        $columns = ['cpu', 'load1', 'mem_used', 'mem_total', 'net_rx', 'net_tx', 'io_read', 'io_write', 'disk_percent'];
        $points = $this->metrics->series($data['range'] ?? '24h', $columns);

        return response()->json(['data' => $points->map(fn (object $p) => ['t' => (int) $p->t]
            + collect($columns)->mapWithKeys(fn (string $c) => [$c => $p->{$c} === null ? null : round((float) $p->{$c}, 2)])->all())->all()]);
    }

    /** GET /tasks: the newest 50 of the user's background tasks (an administrator's: everybody's). */
    public function tasks(Request $request): JsonResponse
    {
        return response()->json(['data' => AgentTask::query()->visibleTo($request->user())->latest('id')->limit(50)->get()->map(fn (AgentTask $t) => $this->task($t))->all()]);
    }

    /** GET /tasks/{id}: how it goes now. */
    public function showTask(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->task(AgentTasks::settle(AgentTask::query()->visibleTo($request->user())->findOrFail($id)))]);
    }

    /** @return array<string, mixed>|null null while the agent does not answer (attention says so) */
    private function server(): ?array
    {
        try {
            $m = $this->metrics->now();
        } catch (AgentException) {
            return null;
        }

        return [
            'cpu_percent' => (float) ($m['cpu']['percent'] ?? 0), 'cpus' => (int) ($m['cpus'] ?? 0), 'load' => array_map(floatval(...), $m['load'] ?? []),
            'memory' => ['used' => (int) ($m['memory']['used'] ?? 0), 'total' => (int) ($m['memory']['total'] ?? 0)],
            'filesystems' => array_map(fn (array $f) => ['mount' => $f['mount'], 'used' => (int) $f['used'], 'total' => (int) $f['total']], array_values($m['filesystems'] ?? [])),
            'uptime_seconds' => isset($m['uptime_seconds']) ? (int) $m['uptime_seconds'] : null,
        ];
    }
}
