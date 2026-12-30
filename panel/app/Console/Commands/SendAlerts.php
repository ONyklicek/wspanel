<?php

namespace App\Console\Commands;

use App\Actions\Server\ManageMirror;
use App\Models\AlertState;
use App\Models\Deployment;
use App\Models\NotificationLog;
use App\Models\Setting;
use App\Services\Notify\Alerts;
use App\Services\Notify\Notifier;
use App\Services\Notify\Restarts;
use App\Services\Notify\UpdateWindow;
use App\Support\BackupFailures;
use App\Support\CurrentClient;
use App\Support\Lang;
use App\Support\PanelRelease;
use App\Support\RuntimeLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Announces changes, never states: a problem once it has been seen twice in
 * a row (a single failed check is not worth a message), its resolution, and
 * deploys that finished since the last run.
 */
#[Signature('panel:alerts')]
#[Description('Send notifications about new and resolved problems and finished deploys')]
class SendAlerts extends Command
{
    /** Consecutive checks a problem must be there before it is announced. */
    public const CONFIRMATIONS = 2;

    /**
     * Backups run within an hour of each other and a storage that is away
     * fails them all: they are announced together, once no other has come
     * for BACKUPS_QUIET minutes, at the latest BACKUPS_WAIT after the first.
     */
    public const BACKUPS_QUIET = 10;

    public const BACKUPS_WAIT = 60;

    /** The promotion told last; this node's own, kept at the next one. */
    public const TAKEOVER = 'alerts.takeover';

    /** How many are named in one message. */
    private const BACKUPS_NAMED = 15;

    public function handle(Alerts $alerts, Notifier $notifier, UpdateWindow $update, Restarts $restarts): int
    {
        $current = collect($alerts->current())->keyBy('key');
        $restarts->announce($notifier);
        $this->takeover($notifier);

        foreach (AlertState::query()->get() as $state) {
            if (! $current->has($state->key)) {
                // Without the agent most of them cannot be checked: not seen is not solved.
                // And an update may hide a problem for a moment only.
                if ($current->has('agent') || ($state->notified_at !== null && $update->covers($state->key))) {
                    continue;
                }
                if (str_starts_with($state->key, Alerts::BACKUP)) {
                    $this->backupGone($state);

                    continue;
                }
                if (str_starts_with($state->key, Alerts::GAME_DOWN) && $state->notified_at !== null) {
                    // It runs again and that is said below: that it had crashed is no news.
                    $crash = $current->get(Alerts::GAME_CRASH.Str::after($state->key, Alerts::GAME_DOWN));
                    if ($crash !== null) {
                        AlertState::query()->updateOrCreate(['key' => $crash['key']], ['client_id' => $crash['client_id'], 'level' => $crash['level'],
                            'title' => $crash['title'], 'detail' => $crash['detail'], 'seen' => self::CONFIRMATIONS, 'notified_at' => now()]);
                    }
                }
                // A crash the server came back from is told once; a day without another is not a resolution.
                if ($state->notified_at !== null && ! str_starts_with($state->key, Alerts::GAME_CRASH)) {
                    $notifier->broadcast('resolved', $state->client_id, __('Vyřešeno: ').$state->title, why: 'gone');
                } elseif ($state->notified_at === null && $state->seen >= self::CONFIRMATIONS) {
                    NotificationLog::note(['status' => 'dropped', 'event' => 'problems', 'why' => 'updating', 'client_id' => $state->client_id, 'title' => $state->title, 'body' => (string) $state->detail]);
                }
                $state->delete();
            }
        }
        foreach ($current as $key => $a) {
            $state = AlertState::query()->firstOrNew(['key' => $key]);
            $state->fill(['client_id' => $a['client_id'], 'level' => $a['level'], 'title' => $a['title'], 'detail' => $a['detail']]);
            $state->seen = $state->exists ? $state->seen + 1 : 1;
            if ($state->notified_at === null && $state->seen >= self::CONFIRMATIONS && ! str_starts_with($key, Alerts::BACKUP) && ! $update->holds($key, $state)) {
                $notifier->broadcast('problems', $a['client_id'], ($a['level'] === 'danger' ? __('Problém: ') : __('Upozornění: ')).$a['title'], $a['detail'], why: 'confirmed');
                $state->notified_at = now();
            }
            $state->save();
        }
        $this->backups($notifier);
        // The outside monitoring trusts the states only while they are fresh.
        Setting::put('alerts.checked_at', now()->toIso8601String());

        $this->deploys($notifier);
        if (! $update->own()) { // most likely to that very version
            $this->release($notifier);
        }
        $this->runtimes($notifier);
        NotificationLog::prune();

        return self::SUCCESS;
    }

    /**
     * A failure no longer reported: solved only by a backup made since (kept
     * with seen = 0 until it is announced). Otherwise it is just forgotten:
     * the record is a week old, the server was restarted, the site deleted.
     */
    private function backupGone(AlertState $state): void
    {
        if ($state->seen === 0) {
            return;
        }
        $last = CurrentClient::unrestricted(fn () => BackupFailures::latest())[Str::after($state->key, Alerts::BACKUP.(str_starts_with($state->key, Alerts::BACKUP.'copy:') ? 'copy:' : 'failed:'))] ?? null;
        if ($state->notified_at !== null && $last !== null && $last['ok'] && $last['at'] >= $state->created_at->getTimestamp()) {
            $state->forceFill(['seen' => 0])->save();
        } else {
            $state->delete();
        }
    }

    /** Backups that failed and those that succeeded again, each in one message. */
    private function backups(Notifier $notifier): void
    {
        $states = AlertState::query()->where('key', 'like', Alerts::BACKUP.'%')->orderBy('id')->get();
        $failed = $states->filter(fn (AlertState $s) => $s->notified_at === null && $s->seen >= self::CONFIRMATIONS);
        if ($this->settled($failed, 'created_at')) {
            $this->announceBackups($notifier, 'problems', __('Upozornění: '), $failed, fn (int $n) => Lang::count($n, ':count záloha selhala', ':count zálohy selhaly', ':count záloh selhalo'));
            $failed->each(fn (AlertState $s) => $s->forceFill(['notified_at' => now()])->save());
        }
        $solved = $states->filter(fn (AlertState $s) => $s->seen === 0);
        if ($this->settled($solved, 'updated_at')) {
            $this->announceBackups($notifier, 'resolved', __('Vyřešeno: '), $solved, fn (int $n) => Lang::count($n, ':count záloha se zase povedla', ':count zálohy se zase povedly', ':count záloh se zase povedlo'));
            $solved->each(fn (AlertState $s) => $s->delete());
        }
    }

    /** @param  Collection<int, AlertState>  $states */
    private function settled(Collection $states, string $since): bool
    {
        return $states->isNotEmpty() && ($states->max($since)->lte(now()->subMinutes(self::BACKUPS_QUIET)) || $states->min($since)->lte(now()->subMinutes(self::BACKUPS_WAIT)));
    }

    /**
     * The administrators hear of all with the reasons, each client of its own
     * without them (they may name the storage or a path on the server).
     *
     * @param  Collection<int, AlertState>  $states
     * @param  callable(int): string  $count
     */
    private function announceBackups(Notifier $notifier, string $event, string $prefix, Collection $states, callable $count): void
    {
        $why = $event === 'problems' ? 'backup_failed' : 'backup_ok';
        $tell = function (Collection $states, ?int $client) use ($notifier, $event, $prefix, $count, $why): void {
            $reason = fn (AlertState $s) => $client === null && $event === 'problems' ? (string) $s->detail : '';
            if ($states->count() === 1) {
                $notifier->broadcast($event, $client, $prefix.$states->first()->title, $reason($states->first()), admins: $client === null, why: $why);

                return;
            }
            $lines = $states->take(self::BACKUPS_NAMED)->map(fn (AlertState $s) => $s->title.($reason($s) !== '' ? ': '.Str::limit($reason($s), 150) : ''));
            if ($states->count() > self::BACKUPS_NAMED) {
                $lines->push(__('a další: :count', ['count' => $states->count() - self::BACKUPS_NAMED]));
            }
            $notifier->broadcast($event, $client, $prefix.$count($states->count()), $lines->join("\n"), admins: $client === null, why: $why);
        };
        $tell($states, null);
        $states->whereNotNull('client_id')->groupBy('client_id')->each(fn (Collection $own, int $client) => $tell($own, $client));
    }

    /**
     * Runtime versions near or past their end of life, and a newer PHP:
     * announced to the administrators once each (a state of months is not a
     * problem to repeat; the overview keeps showing it).
     */
    private function runtimes(Notifier $notifier): void
    {
        $notices = collect(RuntimeLifecycle::notices())->keyBy('key');
        $announced = (array) Setting::get('alerts.runtimes_announced', []);
        foreach ($notices as $key => $n) {
            if (! in_array($key, $announced, true)) {
                $notifier->broadcast('problems', null, ($n['level'] === 'info' ? '' : __('Upozornění: ')).$n['title'], $n['detail'], why: 'runtime');
            }
        }
        // Only what is still true: a version back near its date after a
        // reinstall is news again.
        Setting::put('alerts.runtimes_announced', $notices->keys()->values()->all());
    }

    /**
     * The mirror's service moved here: one message from the server that has it
     * now, in place of what each of them would say about the other.
     */
    private function takeover(Notifier $notifier): void
    {
        $st = rescue(fn () => app(ManageMirror::class)->status(), [], report: false);
        $at = (string) ($st['promoted_at'] ?? '');
        if (($st['role'] ?? '') !== 'primary' || ! filled($st['took_over'] ?? null) || Setting::get(self::TAKEOVER) === $at) {
            return;
        }
        Setting::put(self::TAKEOVER, $at);
        if (Carbon::parse($at)->lt(now()->subHour())) {
            return; // long known
        }
        $names = ['name' => (string) ($st['name'] ?? ''), 'peer' => (string) ($st['peer']['name'] ?? '')];
        if (in_array($st['took_over'], ['outage', 'restart'], true)) {
            $return = ($st['return']['due'] ?? false) && blank($st['return']['blocked'] ?? null);
            $notifier->broadcast('problems', null, __('Provoz převzal server :name', $names),
                ($st['took_over'] === 'restart' ? __('Server :peer se restartuje nebo vypnul, weby teď běží na :name.', $names) : __('Server :peer přestal odpovídat, weby teď běží na :name.', $names)).($return ? ' '.__('Až bude :peer zase v pořádku, provoz se na něj sám vrátí.', $names) : ''), why: 'takeover');
        } elseif (($st['home'] ?? '') !== '' && $st['home'] === ($st['node_id'] ?? null)) {
            $notifier->broadcast('resolved', null, __('Provoz je zpět na hlavním serveru :name', $names), why: 'takeover');
        } else {
            $notifier->broadcast('problems', null, __('Provoz přepnut na server :name', $names), __('Plánované přepnutí ze serveru :peer.', $names), why: 'takeover');
        }
    }

    /** A newer WSPanel, announced to the administrators once per version. */
    private function release(Notifier $notifier): void
    {
        $release = PanelRelease::available();
        if ($release === null || Setting::get('alerts.release_announced') === $release['version']) {
            return;
        }
        $notifier->broadcast('problems', null, __('Nová verze WSPanel :version', ['version' => $release['version']]),
            __("Tento server má :current. Co je nového: :url\nAktualizace na serveru: :command", ['current' => PanelRelease::current(), 'url' => $release['url'], 'command' => PanelRelease::upgradeCommand()]), why: 'release');
        Setting::put('alerts.release_announced', $release['version']);
    }

    private function deploys(Notifier $notifier): void
    {
        $since = Setting::get('alerts.deploys_since');
        $finished = CurrentClient::unrestricted(fn () => Deployment::query()->with('site')->whereIn('status', ['success', 'failed', 'rolled_back'])
            ->whereNotNull('finished_at')->when($since, fn ($q) => $q->where('finished_at', '>', $since))->orderBy('finished_at')->get());
        if ($since !== null) {
            foreach ($finished as $d) {
                $site = $d->site;
                $ok = $d->status === 'success';
                $notifier->broadcast('deploys', $site?->client_id, ($ok ? __('Nasazeno: ') : __('Deploy selhal: ')).($site?->domain ?? '?'),
                    trim(($d->ref ? $d->ref.' ' : '').($d->commit ? substr($d->commit, 0, 8) : '').($ok ? '' : "\n".$d->statusLabel().($d->error ? ': '.$d->error : ''))), why: 'deploy');
            }
        }
        Setting::put('alerts.deploys_since', ($finished->last()?->finished_at ?? now())->toIso8601String());
    }
}
