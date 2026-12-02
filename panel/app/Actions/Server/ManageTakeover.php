<?php

namespace App\Actions\Server;

use App\Actions\Sites\ManageTls;
use App\Jobs\TakeoverJob;
use App\Models\Setting;
use App\Models\SiteTransfer;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Server → Přenos webů → Tento server: the panel was installed beside the
 * web server that serves this server's sites (install.sh --takeover). That
 * one keeps ports 80 and 443 while the sites are copied into the panel from
 * this server itself (ManageImport with the source "local") and checked on
 * the edge's own ports. Then the takeover, a step at a time on the queue
 * (TakeoverJob), built so that the sites are down for as short a time as
 * possible and only once everything that can be checked beforehand was:
 *
 *  1. presync   — every copied site is synced while the old server still
 *                 serves (the last sync then copies only what changed since);
 *  2. checking  — each site is asked through the old server and through the
 *                 panel and the answers compared: a copy that answers worse
 *                 stops the takeover here, nothing having stopped yet;
 *  3. stopping  — the old web server stops (the sites are down from here),
 *                 the last sync starts;
 *  4. syncing   — it runs, within SYNC_LIMIT, or the old server starts again;
 *  5. switching — the edge takes 80 and 443 (the agent puts the old server
 *                 back when it cannot), the sites get public certificates;
 *  6. verifying — each site is asked again on 443; what fails is reported
 *                 (Vrátit zpět is a click away), not undone by itself.
 *
 * The run's state is kept in the database (it must survive a cache clear
 * while the old server is stopped). A step that dies with its worker is
 * caught by TakeoverJob::failed() (recover()); one that hangs shows as an
 * alert (Alerts::takeover()).
 */
class ManageTakeover
{
    /** The import's source for this server itself. */
    public const LOCAL = ['host' => 'local', 'port' => 22, 'user' => 'root'];

    /** The phases, in order, with what the page says of each. */
    public const PHASES = [
        'presync' => 'Synchronizace webů (původní server běží)',
        'checking' => 'Kontrola shody webů',
        'stopping' => 'Zastavení původního serveru',
        'syncing' => 'Poslední synchronizace',
        'switching' => 'Převzetí portů 80 a 443',
        'verifying' => 'Ověření webů',
    ];

    /** How long the sync while the sites still run may take (seconds). */
    public const PRESYNC_LIMIT = 4 * 3600;

    /** How long the last sync may keep the sites down (seconds). */
    public const SYNC_LIMIT = 1800;

    /** A run whose step has not moved for this long is stuck (seconds). */
    public const STUCK_AFTER = 900;

    /** How many times the sites are asked after the switch (5 s apart). */
    private const VERIFY_TRIES = 3;

    private const RUN = 'takeover.run';

    private const CHECK = 'takeover.check';

    private const LOCK = 'takeover:advance';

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
     * The takeover under way or its outcome: phase (one of PHASES, done,
     * failed, rolled_back), error, warnings, ids, started_at, stopped_at,
     * switched_at, beat (the last step).
     *
     * @return array<string, mixed>
     */
    public function run(): array
    {
        return (array) Setting::get(self::RUN, []);
    }

    public function busy(): bool
    {
        return array_key_exists($this->run()['phase'] ?? '', self::PHASES);
    }

    /** The run has not moved for STUCK_AFTER: its worker died or hangs. */
    public function stuck(): bool
    {
        $beat = $this->run()['beat'] ?? null;

        return $this->busy() && $beat !== null && Carbon::parse($beat)->diffInSeconds(now()) > self::STUCK_AFTER;
    }

    /** How long the sites were down during the switch (seconds), once it is through. */
    public function downtime(): ?int
    {
        $run = $this->run();
        if (empty($run['stopped_at']) || empty($run['switched_at'])) {
            return null;
        }

        return (int) Carbon::parse($run['stopped_at'])->diffInSeconds(Carbon::parse($run['switched_at']));
    }

    /** What the probe of this server finds (the sites its web server serves). */
    public function probe(): array
    {
        return app(ManageImport::class)->probe(self::LOCAL['host'], self::LOCAL['port'], self::LOCAL['user']);
    }

    /**
     * The last check of the copied sites: at, port, sites (domain, ok,
     * problem, panel {status, ms, error, location}, old {…}).
     *
     * @return array<string, mixed>
     */
    public function lastCheck(): array
    {
        return (array) Setting::get(self::CHECK, []);
    }

    /**
     * Asks every copied site through the panel (and, before the switch,
     * through the old server, to compare) and keeps the answer.
     *
     * @return array<string, mixed> as lastCheck()
     *
     * @throws AgentException
     */
    public function check(?Collection $transfers = null): array
    {
        $domains = ($transfers ?? $this->transfers()->whereIn('status', ['synced', 'done']))
            ->filter(fn (SiteTransfer $t) => $t->site !== null)->map(fn (SiteTransfer $t) => $t->site->domain)->values()->all();
        if ($domains === []) {
            throw new AgentException('conflict', __('Nejdřív zkopírujte weby tohoto serveru do panelu.'), 'panel');
        }
        $out = $this->agent->call('takeover.check', ['domains' => $domains]);
        $check = ['at' => now()->toIso8601String(), 'port' => $out['port'] ?? null, 'state' => $out['state'] ?? null, 'sites' => $out['sites'] ?? []];
        Setting::put(self::CHECK, $check);

        return $check;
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
        $ready = $all->where('status', 'synced')->filter(fn (SiteTransfer $t) => $t->site !== null);
        if ($ready->isEmpty()) {
            throw new AgentException('conflict', __('Nejdřív zkopírujte weby tohoto serveru do panelu.'), 'panel');
        }
        foreach ($ready as $t) {
            app(ManageTransfer::class)->sync($t);
        }
        $now = now()->toIso8601String();
        $this->save(['phase' => 'presync', 'ids' => $ready->pluck('id')->all(), 'started_at' => $now, 'phase_at' => $now, 'beat' => $now, 'warnings' => []]);
        TakeoverJob::dispatch()->delay(now()->addSeconds(3));
    }

    /** One step of the takeover (TakeoverJob runs it until it is through). */
    public function advance(): void
    {
        $lock = Cache::lock(self::LOCK, 900);
        if (! $lock->get()) {
            // Another step holds it and goes on itself.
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
        if (! array_key_exists((string) $phase, self::PHASES)) {
            return;
        }
        $transfers = SiteTransfer::query()->whereIn('id', $run['ids'] ?? [])->get();
        try {
            match ($phase) {
                'presync' => $this->waitForSync($run, $transfers, 'checking', self::PRESYNC_LIMIT, stopped: false),
                'checking' => $this->compare($run, $transfers),
                'stopping' => $this->stopOld($run, $transfers),
                'syncing' => $this->waitForSync($run, $transfers, 'switching', self::SYNC_LIMIT, stopped: true),
                'switching' => $this->switch($run, $transfers),
                'verifying' => $this->verify($run, $transfers),
            };
        } catch (Throwable $e) {
            $this->fail($run, $e->getMessage());
            if (! $e instanceof AgentException) {
                report($e);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  Collection<int, SiteTransfer>  $transfers
     */
    private function waitForSync(array $run, Collection $transfers, string $next, int $limit, bool $stopped): void
    {
        $failed = $transfers->firstWhere('status', 'failed');
        if ($failed !== null) {
            $this->fail($run, $stopped
                ? __('Poslední synchronizace :domain selhala: :error', ['domain' => $failed->domain, 'error' => $failed->error])
                : __('Synchronizace :domain selhala (weby dál obsluhuje původní server): :error', ['domain' => $failed->domain, 'error' => $failed->error]));

            return;
        }
        if ($transfers->contains(fn (SiteTransfer $t) => $t->status !== 'synced')) {
            if (Carbon::parse($run['phase_at'] ?? $run['started_at'])->diffInSeconds(now()) > $limit) {
                $this->fail($run, __('Synchronizace nedoběhla do :minutes min.', ['minutes' => intdiv($limit, 60)]));

                return;
            }
            $this->save($run, []);
            TakeoverJob::dispatch()->delay(now()->addSeconds(3));

            return;
        }
        $this->enter($run, $next);
        TakeoverJob::dispatch();
    }

    /**
     * Each site through the old server and through the panel: a copy that
     * answers worse than its original stops the takeover before the sites go down.
     *
     * @param  array<string, mixed>  $run
     * @param  Collection<int, SiteTransfer>  $transfers
     */
    private function compare(array $run, Collection $transfers): void
    {
        $check = $this->check($transfers);
        $bad = collect($check['sites'])->reject(fn ($s) => (bool) ($s['ok'] ?? false));
        if ($bad->isNotEmpty()) {
            $this->fail($run, __('Kopie neodpovídá jako původní web (weby dál obsluhuje původní server): :list', [
                'list' => $bad->map(fn ($s) => $s['domain'].' – '.self::problem($s))->join('; '),
            ]));

            return;
        }
        $this->enter($run, 'stopping');
        TakeoverJob::dispatch();
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  Collection<int, SiteTransfer>  $transfers
     */
    private function stopOld(array $run, Collection $transfers): void
    {
        $this->agent->call('takeover.stop_old');
        $run['stopped_at'] = now()->toIso8601String();
        foreach ($transfers as $t) {
            app(ManageTransfer::class)->sync($t);
        }
        $this->enter($run, 'syncing');
        TakeoverJob::dispatch()->delay(now()->addSeconds(3));
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  Collection<int, SiteTransfer>  $transfers
     */
    private function switch(array $run, Collection $transfers): void
    {
        $out = $this->agent->call('takeover.switch');
        $run['switched_at'] = now()->toIso8601String();
        $warnings = array_values(array_map('strval', (array) ($out['warnings'] ?? [])));
        foreach ($transfers as $t) {
            // The switch stands: a site whose certificate cannot be set yet is said, not undone.
            try {
                app(ManageTransfer::class)->finish($t, force: true);
            } catch (Throwable $e) {
                $warnings[] = $t->domain.': '.$e->getMessage();
            }
        }
        $run['warnings'] = $warnings;
        $run['verify_tries'] = 0;
        $this->enter($run, 'verifying');
        TakeoverJob::dispatch()->delay(now()->addSeconds(5));
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  Collection<int, SiteTransfer>  $transfers
     */
    private function verify(array $run, Collection $transfers): void
    {
        $run['verify_tries'] = (int) ($run['verify_tries'] ?? 0) + 1;
        try {
            $bad = collect($this->check($transfers)['sites'])->reject(fn ($s) => (bool) ($s['ok'] ?? false));
            $problem = $bad->map(fn ($s) => $s['domain'].' – '.self::problem($s))->values()->all();
        } catch (AgentException $e) {
            $problem = [$e->getMessage()];
        }
        if ($problem !== [] && $run['verify_tries'] < self::VERIFY_TRIES) {
            $this->save($run, []);
            TakeoverJob::dispatch()->delay(now()->addSeconds(5));

            return;
        }
        $run['warnings'] = [...($run['warnings'] ?? []), ...array_map(fn ($p) => __('Po převzetí neodpovídá: :site', ['site' => $p]), $problem)];
        $this->enter($run, 'done');
    }

    /**
     * A step died with its worker (TakeoverJob::failed): whatever stopped
     * the sites is undone, as a failed step would have done.
     */
    public function recover(Throwable $e): void
    {
        Cache::lock(self::LOCK)->forceRelease();
        $run = $this->run();
        if (! $this->busy()) {
            return;
        }
        if (in_array($run['phase'], ['switching', 'verifying'], true)) {
            // The agent's switch is all or nothing: ask it which it was.
            $state = rescue(fn () => $this->status()['state'] ?? null, null, report: false);
            if ($state === 'switched') {
                $run['switched_at'] ??= now()->toIso8601String();
                $run['warnings'] = [...($run['warnings'] ?? []), __('Převzetí doběhlo, ale jeho poslední krok se přerušil (:error): zkontrolujte weby.', ['error' => $e->getMessage()])];
                $this->enter($run, 'done');

                return;
            }
        }
        $this->fail($run, __('Krok převzetí se přerušil: :error', ['error' => $e->getMessage()]));
    }

    /**
     * The run stops: if the old server was stopped for it, it starts again.
     *
     * @param  array<string, mixed>  $run
     */
    private function fail(array $run, string $error): void
    {
        // A switch that failed in the agent was undone there (all or nothing);
        // one that never reached it (the agent out of reach) left the old server stopped.
        $phase = $run['phase'] ?? null;
        $stopped = in_array($phase, ['stopping', 'syncing'], true)
            || ($phase === 'switching' && rescue(fn () => $this->status()['state'] ?? null, null, report: false) !== 'switched');
        if ($stopped) {
            try {
                $this->agent->call('takeover.start_old');
                $error .= ' '.__('Původní webový server zase běží.');
            } catch (Throwable $e) {
                $error .= ' '.__('Původní webový server se nepodařilo spustit: :error', ['error' => $e->getMessage()]);
            }
        }
        $this->save($run, ['phase' => 'failed', 'failed_in' => $run['phase'] ?? null, 'error' => $error]);
    }

    /**
     * The old web server serves again, the edge goes aside. The copies stay
     * in the panel (internal certificates again), ready for another switch.
     *
     * @throws AgentException
     */
    public function rollback(): void
    {
        if ($this->busy()) {
            throw new AgentException('conflict', __('Převzetí ještě probíhá.'), 'panel');
        }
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
        $this->save(['phase' => 'rolled_back', 'at' => now()->toIso8601String()]);
    }

    /**
     * Done: the old web server stays stopped (and installed, for its administrator to remove).
     *
     * @throws AgentException
     */
    public function finish(): void
    {
        if ($this->busy()) {
            throw new AgentException('conflict', __('Převzetí ještě probíhá.'), 'panel');
        }
        $this->agent->call('takeover.finish');
        Setting::query()->whereIn('key', [self::RUN, self::CHECK])->delete();
    }

    /**
     * What is wrong with one site of a check, in words.
     *
     * @param  array<string, mixed>  $site
     */
    public static function problem(array $site): string
    {
        $panel = $site['panel'] ?? [];
        $old = $site['old'] ?? [];
        if (empty($panel['status'])) {
            return __('panel neodpovídá (:error)', ['error' => $panel['error'] ?? '?']);
        }
        if ($panel['status'] >= 500) {
            return __('panel vrací HTTP :status', ['status' => $panel['status']]);
        }
        if (! empty($old['status'])) {
            return __('původní server vrací HTTP :old, panel HTTP :new', ['old' => $old['status'], 'new' => $panel['status']]);
        }

        return (string) ($site['problem'] ?? '');
    }

    /** @param array<string, mixed> $run */
    private function enter(array $run, string $phase): void
    {
        $this->save($run, ['phase' => $phase, 'phase_at' => now()->toIso8601String()]);
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $with
     */
    private function save(array $run, array $with = []): void
    {
        Setting::put(self::RUN, array_merge($run, $with, ['beat' => now()->toIso8601String()]));
    }
}
