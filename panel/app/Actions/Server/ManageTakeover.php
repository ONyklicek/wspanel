<?php

namespace App\Actions\Server;

use App\Actions\Sites\ManageTls;
use App\Jobs\TakeoverJob;
use App\Models\SiteTransfer;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Server → Přenos webů → Tento server: the panel was installed beside the
 * web server that serves this server's sites (install.sh --takeover). That
 * one keeps ports 80 and 443 while the sites are copied into the panel from
 * this server itself (ManageImport with the source "local") and checked on
 * the edge's own ports. Then the takeover, a step at a time on the queue
 * (TakeoverJob): the old web server stops, every copied site is synced once
 * more (nothing changes it meanwhile), the edge takes 80 and 443 and the
 * sites get their public certificates. A failed sync starts the old web
 * server again; a rollback later does the same, the copies stay.
 */
class ManageTakeover
{
    /** The import's source for this server itself. */
    public const LOCAL = ['host' => 'local', 'port' => 22, 'user' => 'root'];

    private const RUN = 'takeover.run';

    public function __construct(private readonly AgentClient $agent) {}

    /**
     * state: none | pending | switched; http_port, https_port; services
     * (unit, active); panel_tls.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->agent->call('takeover.status');
    }

    public static function isLocal(SiteTransfer $t): bool
    {
        return $t->kind === 'ssh' && ($t->blueprint['ssh']['host'] ?? null) === self::LOCAL['host'];
    }

    /** @return Collection<int, SiteTransfer> the sites copied from this server */
    public function transfers(): Collection
    {
        return SiteTransfer::query()->where('kind', 'ssh')->orderBy('id')->get()->filter(fn (SiteTransfer $t) => self::isLocal($t))->values();
    }

    /**
     * The takeover under way or its outcome: phase (stopping | syncing |
     * switching | done | failed | rolled_back), error, ids.
     *
     * @return array<string, mixed>
     */
    public function run(): array
    {
        return (array) Cache::get(self::RUN, []);
    }

    public function busy(): bool
    {
        return in_array($this->run()['phase'] ?? null, ['stopping', 'syncing', 'switching'], true);
    }

    /** What the probe of this server finds (the sites its web server serves). */
    public function probe(): array
    {
        return app(ManageImport::class)->probe(self::LOCAL['host'], self::LOCAL['port'], self::LOCAL['user']);
    }

    /**
     * The takeover starts: every site copied from here and synced goes over.
     *
     * @throws AgentException
     */
    public function switchOver(): void
    {
        if (($this->status()['state'] ?? 'none') !== 'pending') {
            throw new AgentException('conflict', __('Převzetí provozu nečeká na přepnutí.'), 'panel');
        }
        if ($this->busy()) {
            throw new AgentException('conflict', __('Převzetí už probíhá.'), 'panel');
        }
        $all = $this->transfers();
        if ($all->contains(fn (SiteTransfer $t) => $t->isBusy())) {
            throw new AgentException('conflict', __('Některý web se ještě kopíruje: počkejte, až doběhne.'), 'panel');
        }
        $ready = $all->where('status', 'synced');
        if ($ready->isEmpty()) {
            throw new AgentException('conflict', __('Nejdřív zkopírujte weby tohoto serveru do panelu.'), 'panel');
        }
        Cache::forever(self::RUN, ['phase' => 'stopping', 'ids' => $ready->pluck('id')->all(), 'started_at' => now()->toIso8601String()]);
        TakeoverJob::dispatch();
    }

    /** One step of the takeover (TakeoverJob runs it until it is through). */
    public function advance(): void
    {
        $lock = Cache::lock('takeover:advance', 900);
        if (! $lock->get()) {
            return;
        }
        try {
            $this->step();
        } finally {
            $lock->release();
        }
    }

    private function step(): void
    {
        $run = $this->run();
        $phase = $run['phase'] ?? null;
        $transfers = SiteTransfer::query()->whereIn('id', $run['ids'] ?? [])->get();
        try {
            if ($phase === 'stopping') {
                $this->agent->call('takeover.stop_old');
                foreach ($transfers as $t) {
                    app(ManageTransfer::class)->sync($t);
                }
                $this->save($run, ['phase' => 'syncing']);
                TakeoverJob::dispatch()->delay(now()->addSeconds(3));
            } elseif ($phase === 'syncing') {
                $failed = $transfers->firstWhere('status', 'failed');
                if ($failed !== null) {
                    $this->agent->call('takeover.start_old');
                    $this->save($run, ['phase' => 'failed', 'error' => __('Poslední synchronizace :domain selhala, původní webový server zase běží: :error', ['domain' => $failed->domain, 'error' => $failed->error])]);

                    return;
                }
                if ($transfers->contains(fn (SiteTransfer $t) => $t->status !== 'synced')) {
                    TakeoverJob::dispatch()->delay(now()->addSeconds(3));

                    return;
                }
                $this->save($run, ['phase' => 'switching']);
                TakeoverJob::dispatch();
            } elseif ($phase === 'switching') {
                $this->agent->call('takeover.switch');
                foreach ($transfers as $t) {
                    app(ManageTransfer::class)->finish($t, force: true);
                }
                $this->save($run, ['phase' => 'done', 'switched_at' => now()->toIso8601String()]);
            }
        } catch (Throwable $e) {
            if ($phase !== 'switching') {
                // The old web server serves again (the agent's switch puts it back itself).
                rescue(fn () => $this->agent->call('takeover.start_old'), report: false);
            }
            $this->save($run, ['phase' => 'failed', 'error' => $e->getMessage()]);
            if (! $e instanceof AgentException) {
                report($e);
            }
        }
    }

    /**
     * The old web server serves again, the edge goes aside. The copies stay
     * in the panel (internal certificates again), ready for another switch.
     *
     * @throws AgentException
     */
    public function rollback(): void
    {
        if (($this->status()['state'] ?? 'none') !== 'switched') {
            throw new AgentException('conflict', __('Provoz převzatý není.'), 'panel');
        }
        $this->agent->call('takeover.rollback');
        foreach ($this->transfers()->where('status', 'done') as $t) {
            $site = $t->site;
            if ($site !== null && $site->tls_mode !== 'internal') {
                rescue(fn () => app(ManageTls::class)->set($site, 'internal'), report: false);
            }
            $t->update(['status' => 'synced', 'finished_at' => null]);
        }
        Cache::forever(self::RUN, ['phase' => 'rolled_back', 'at' => now()->toIso8601String()]);
    }

    /** Done: the old web server stays stopped (and installed, for its administrator to remove). */
    public function finish(): void
    {
        $this->agent->call('takeover.finish');
        Cache::forget(self::RUN);
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $with
     */
    private function save(array $run, array $with): void
    {
        Cache::forever(self::RUN, array_merge($run, $with));
    }
}
