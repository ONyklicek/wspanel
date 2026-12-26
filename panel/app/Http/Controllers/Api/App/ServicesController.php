<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Services\ControlService;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Models\Service;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Mobile API: the server's services, for administrators as in the panel. */
class ServicesController
{
    use DescribesTasks;

    public function __construct(private readonly ControlService $control) {}

    public function index(): JsonResponse
    {
        abort_unless(Gate::allows('admin'), 403);

        return response()->json(['data' => Service::query()->with('site')->orderBy('type')->orderBy('unit')->get()->map(fn (Service $s) => [
            'id' => $s->id, 'label' => $s->label(), 'unit' => $s->unit, 'type' => $s->type->value, 'site_id' => $s->site_id,
            'state' => $s->active_state, 'state_label' => $s->stateLabel(), 'panel' => $s->isPanelUnit(),
            'actions' => array_values(array_filter(ControlService::ACTIONS, fn (string $a) => $this->control->allows($s, $a))),
            'checked_at' => $s->synced_at?->toIso8601String(),
        ])->all()]);
    }

    /** POST /services/{id}/{start|reload|reset|restart|stop} (the route sets which, and what each needs). */
    public function control(int $service, string $action): JsonResponse
    {
        abort_unless(Gate::allows('admin'), 403);

        return $this->started($this->control->run(Service::query()->findOrFail($service), $action));
    }
}
