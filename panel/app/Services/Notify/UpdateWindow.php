<?php

namespace App\Services\Notify;

use App\Actions\Server\ManageMirror;
use App\Models\AlertState;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Carbon;

/**
 * An update of the server, its restart and a change of roles in a mirror stop
 * and start its services, and the mirror's other server loses sight of it. What breaks meanwhile and is fine
 * again afterwards is no news; what stays broken is told, only later.
 */
class UpdateWindow
{
    /** A problem that lasts longer is told even in the middle of an update. */
    public const LONGEST = 15;

    /** How long the last answer holds when there is no other (the agent restarts). */
    private const REMEMBERED = 5;

    public const SEEN = 'alerts.updating_seen';

    private ?bool $own = null;

    private ?bool $peer = null;

    public function __construct(private readonly AgentClient $agent, private readonly ManageMirror $mirror) {}

    /** Is this problem kept back for now? */
    public function holds(string $key, ?AlertState $state): bool
    {
        if ($state?->notified_at !== null || $state?->created_at?->lt(now()->subMinutes(self::LONGEST))) {
            return false;
        }

        return $this->covers($key);
    }

    /** Can the problem come from an update, a restart or a switch that goes on now, here or on the other server? */
    public function covers(string $key): bool
    {
        return $this->own() || (str_starts_with($key, 'mirror:') && $this->peer());
    }

    /** This server is being updated, starts or changes its role, or did a few minutes ago. */
    public function own(): bool
    {
        return $this->own ??= $this->ask();
    }

    private function ask(): bool
    {
        try {
            $updating = (bool) ($this->agent->call('sys.updating')['updating'] ?? false);
        } catch (AgentException) {
            return $this->recent(Setting::get(self::SEEN));
        }
        if ($updating) {
            Setting::put(self::SEEN, now()->toIso8601String());
        }

        return $updating;
    }

    /** The other server; while it does not answer, what it said last. */
    private function peer(): bool
    {
        return $this->peer ??= (function (): bool {
            $status = (array) (rescue(fn () => $this->mirror->status(), [], report: false)['status'] ?? []);

            return ($status['peer']['updating'] ?? false) && (($status['peer_up'] ?? false) || $this->recent($status['peer_seen'] ?? null));
        })();
    }

    private function recent(mixed $at): bool
    {
        return is_string($at) && $at !== '' && Carbon::parse($at)->gt(now()->subMinutes(self::REMEMBERED));
    }
}
