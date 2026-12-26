<?php

namespace App\Actions\Services;

use App\Models\AgentTask;
use App\Models\Service;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\RunningTasks;
use InvalidArgumentException;

class ControlService
{
    public const ACTIONS = ['start', 'stop', 'restart', 'reload', 'reset'];

    public function __construct(
        private readonly AgentClient $agent,
        private readonly SyncServices $sync,
    ) {}

    /** @return array<string, string> action => its name on a button */
    public static function labels(): array
    {
        return ['start' => __('Spustit'), 'stop' => __('Zastavit'), 'restart' => __('Restartovat'),
            'reload' => __('Načíst konfiguraci'), 'reset' => __('Reset po chybě')];
    }

    /**
     * Whether the service can do that in the state it is in.
     */
    public function allows(Service $service, string $action): bool
    {
        return match ($action) {
            'start' => ! $service->isRunning(),
            'restart' => true,
            'reload' => $service->isRunning() && $service->type->supportsReload(),
            'reset' => $service->isFailed(),
            'stop' => $service->isRunning() && ! $service->isPanelUnit(),
            default => false,
        };
    }

    /**
     * The action as a background task; null when it is done already: the
     * panel's own units are controlled at once, the queue worker would be
     * restarting itself.
     *
     * @throws AgentException
     */
    public function run(Service $service, string $action): ?AgentTask
    {
        if (! $this->allows($service, $action)) {
            throw new AgentException('conflict', __('Ve stavu, ve kterém služba je, to nejde.'), 'panel');
        }
        if ($service->isPanelUnit()) {
            $this->handle($service, $action);

            return null;
        }
        if (RunningTasks::has('service.*', $service)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }
        $title = $service->label().': '.self::labels()[$action];

        // A database or a game may take long to stop: in the background.
        return AgentTasks::queue('service.'.$action, ['title' => $title, 'done' => $title.' – '.__('hotovo')], self::class, 'handle', [$service, $action], $service);
    }

    /** Runs service.<action> through the agent, then refreshes the mirror. */
    public function handle(Service $service, string $action): void
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new InvalidArgumentException("Unknown service action {$action}");
        }

        try {
            $this->agent->call("service.{$action}", $service->agentParams());
        } finally {
            // Refresh even on failure: the unit may have changed state anyway.
            rescue(fn () => $this->sync->handle(), report: false);
        }
    }
}
