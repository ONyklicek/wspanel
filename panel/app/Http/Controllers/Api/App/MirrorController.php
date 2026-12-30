<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Server\ManageMirror;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Http\Controllers\Api\App\Concerns\RunsOnce;
use App\Services\Agent\AgentException;
use App\Support\AgentMessages;
use App\Support\AgentTasks;
use App\Support\ReadsMirror;
use App\Support\RunningTasks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Mobile API: this server in a mirror and changing which one serves (every
 * route has can:admin). Pairing and the settings stay in the panel.
 */
class MirrorController
{
    use DescribesTasks;
    use ReadsMirror;
    use RunsOnce;

    private const ACTIONS = ['sync', 'switchover', 'promote', 'rejoin', 'unfence'];

    private const COLORS = ['success' => 'ok', 'info' => 'running', 'danger' => 'failed', 'gray' => 'unknown'];

    /** @var array<string, mixed> */
    private array $state = [];

    public function __construct(private readonly ManageMirror $mirror) {}

    /** GET /server/mirror: who is who, how fresh the copy is and what can be done now. */
    public function show(): JsonResponse
    {
        $this->state = $this->mirror->status();
        $rt = $this->runtime();
        $summary = $this->mirror->summary();
        $paired = $this->paired() && in_array($this->role(), ['primary', 'standby'], true);
        $home = $this->homeServer();

        return response()->json(['data' => [
            'role' => $summary['role'], 'node_id' => $summary['node_id'], 'name' => $summary['name'], 'version' => $this->state['version'] ?? null,
            'since' => self::time($this->state['since'] ?? null),
            'fenced' => $this->role() === 'fenced' ? $this->fencedReason() : null,
            // It comes back by itself: nothing to press.
            'rejoining' => $this->role() === 'fenced' && (($this->state['rejoin'] ?? false) || $this->rejoinsAsHome()),
            'peer' => $summary['peer'] === null ? null : $summary['peer'] + [
                'role' => ($rt['peer']['role'] ?? '') ?: null, 'version' => ($rt['peer']['version'] ?? '') ?: null,
                'seen_at' => self::time($rt['peer_seen'] ?? null), 'error' => ($rt['peer_error'] ?? '') === '' ? null : AgentMessages::cs($rt['peer_error']),
            ],
            'sync' => $paired ? $this->copyState() : null,
            'layers' => array_map(fn (array $l) => ['key' => $l['key'], 'title' => $l['label'], 'ok' => $l['ok'], 'detail' => $l['detail'] ?: null,
                'error' => $l['error'] === '' ? null : AgentMessages::cs($l['error']), 'lag_seconds' => $l['lag'], 'at' => self::time($l['at'])], $this->layers()),
            'switch' => $paired ? ['ready' => $this->switchReady(), 'waits_for' => $this->switchWaitsFor()] : null,
            'overrides' => $this->role() === 'standby' ? $this->overrides() : [],
            'main_server' => $home === null ? null : ['node_id' => $this->state['home'], 'name' => $home['name'], 'note' => $home['note'] ?: null],
            'auto_failover' => (bool) ($this->state['auto_failover'] ?? false), 'failover_after' => $this->state['failover_after'] ?? null,
            'floating_ip' => empty($this->state['vip']['address']) ? null : ['address' => $this->state['vip']['address'], 'held' => (bool) ($this->state['vip']['held'] ?? false)],
            'running' => RunningTasks::has('mirror') || ($rt['action'] ?? '') !== '',
            'actions' => array_values(array_filter(self::ACTIONS, $this->allows(...))),
            'events' => array_map(fn (array $e) => ['at' => self::time($e['at'] ?? null), 'level' => $e['level'] ?? 'info', 'message' => AgentMessages::cs((string) ($e['message'] ?? ''))], $this->events()),
        ]]);
    }

    /** POST /server/mirror/sync: the copy is brought up to date now. */
    public function sync(): Response
    {
        $this->require('sync');
        $this->mirror->syncNow();

        return response()->noContent();
    }

    /** POST /server/mirror/switchover: the standby takes over, nothing is lost. */
    public function switchover(): JsonResponse
    {
        $this->require('switchover');

        return $this->started($this->mirror->switchover());
    }

    /**
     * POST /server/mirror/promote: this standby takes over, planned or after
     * an outage. node_id is the server the phone's user was looking at.
     */
    public function promote(Request $request): JsonResponse
    {
        $data = $request->validate(['node_id' => ['required', 'string', 'max:64'], 'allow_version_mismatch' => ['sometimes', 'boolean'],
            'allow_unseeded' => ['sometimes', 'boolean'], 'allow_primary_up' => ['sometimes', 'boolean']]);
        $this->require('promote');
        if ($data['node_id'] !== ($this->state['node_id'] ?? null)) {
            throw ValidationException::withMessages(['node_id' => __('Tohle není ID tohoto serveru.')]);
        }
        $missing = array_values(array_filter($this->overrides(), fn (array $o) => ! ($data[$o['key']] ?? false)));
        if ($missing !== []) {
            throw ValidationException::withMessages(collect($missing)->mapWithKeys(fn (array $o) => [$o['key'] => $o['detail']])->all());
        }

        return $this->started($this->mirror->promote($data['node_id'], (bool) ($data['allow_version_mismatch'] ?? false),
            (bool) ($data['allow_unseeded'] ?? false), (bool) ($data['allow_primary_up'] ?? false)));
    }

    /** POST /server/mirror/rejoin: a fenced server becomes the other one's standby. */
    public function rejoin(): JsonResponse
    {
        $this->require('rejoin');

        return $this->started(AgentTasks::queue('mirror', ['title' => __('Připojení zpět jako zrcadlo'), 'done' => __('Server je teď zrcadlo')], ManageMirror::class, 'rejoin', key: 'mirror'));
    }

    /** POST /server/mirror/unfence: a fenced server serves again; the agent refuses it while the other one is the primary. */
    public function unfence(): Response
    {
        $this->require('unfence');
        $this->mirror->unfence();

        return response()->noContent();
    }

    /** @throws AgentException when the server cannot do it now, or changes its role already */
    private function require(string $action): void
    {
        $this->idle('mirror');
        $this->state = $this->mirror->status();
        if (! $this->allows($action)) {
            throw new AgentException('conflict', trim(__('Teď to na tomto serveru nejde.').' '.implode(' ', $this->switchWaitsFor())), 'panel');
        }
    }

    /** @return array{state: string, title: string, note: string} */
    private function copyState(): array
    {
        $s = $this->syncSummary();

        return ['state' => self::COLORS[$s['color']] ?? 'unknown', 'title' => $s['label'], 'note' => $s['note']];
    }

    private static function time(mixed $at): ?string
    {
        // The agent's empty time is the year 1.
        return is_string($at) && $at !== '' && ! str_starts_with($at, '0001') ? $at : null;
    }
}
