<?php

namespace App\Support;

use App\Models\AgentTask;
use App\Models\Database;
use App\Models\GameServer;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What was not backed up: the last attempt of each site, database, game
 * server and of the server itself, when it failed. Two sources: the timers,
 * which run without the panel (the agent knows how they ended), and the
 * backups the panel started (AgentTask, kept for a week). The newer of them
 * decides, so a failure stays until a backup succeeds.
 */
final class BackupFailures
{
    private const TASKS = ['site.backup', 'db.backup', 'game.backup', 'server.backup'];

    /**
     * The person's own (the client scopes apply), the server's only for an administrator.
     *
     * @return array<string, array{kind: 'site'|'database'|'game'|'server'|'restore', subject: ?Model, copy: bool, error: string, at: Carbon}> copy: the backup is there, only its copy in the storage is not
     */
    public static function current(): array
    {
        return array_map(fn (array $a) => ['at' => Carbon::createFromTimestamp($a['at'], ServerTime::zone())] + $a,
            array_filter(self::latest(), fn (array $a) => ! $a['ok']));
    }

    /**
     * What a failure is called, as a sentence.
     *
     * @param  array{kind: string, subject: ?Model, copy: bool}  $failure
     */
    public static function title(array $failure): string
    {
        $s = $failure['subject'];
        if ($failure['kind'] === 'restore') {
            return __('Zkouška obnovy webu :name selhala', ['name' => $s->domain]);
        }
        $what = match ($failure['kind']) {
            'site' => __('webu :name', ['name' => $s->domain]),
            'database' => __('databáze :name', ['name' => $s->name]),
            'game' => __('herního serveru :name', ['name' => $s->name]),
            default => __('serveru'),
        };

        return $failure['copy'] ? __('Kopie zálohy :what do úložiště selhala', ['what' => $what]) : __('Záloha :what selhala', ['what' => $what]);
    }

    /**
     * The last attempt of each, the good ones too ('at' in unix seconds).
     *
     * @return array<string, array{kind: string, subject: ?Model, at: int, ok: bool, copy: bool, error: string}> keyed kind:id
     */
    public static function latest(): array
    {
        $last = [];
        $attempt = function (string $kind, ?Model $subject, int $at, bool $ok, bool $copy, string $error) use (&$last): void {
            $key = $kind.':'.$subject?->getKey();
            if ($at >= ($last[$key]['at'] ?? 0)) {
                $last[$key] = compact('kind', 'subject', 'at', 'ok', 'copy', 'error');
            }
        };

        $runs = self::scheduled();
        $sites = Site::query()->whereIn('domain', array_filter(array_column($runs, 'domain')))->get()->keyBy('domain');
        $databases = Database::query()->whereIn('name', array_filter(array_column($runs, 'name')))->get()->keyBy(fn (Database $d) => $d->engine->value.'/'.$d->name);
        foreach ($runs as $r) {
            $subject = isset($r['domain']) ? $sites->get($r['domain']) : $databases->get(($r['engine'] ?? '').'/'.($r['name'] ?? ''));
            if ($subject !== null) {
                $attempt($subject instanceof Site ? 'site' : 'database', $subject, (int) $r['at'], (bool) $r['ok'], (bool) ($r['made'] ?? false), (string) AgentMessages::cs($r['error'] ?? ''));
            }
        }

        // A backup that could not be put back is as bad as none.
        foreach (Site::query()->whereNotNull('restore_test')->get() as $site) {
            $t = $site->restore_test;
            $attempt('restore', $site, (int) $t['at'], (bool) $t['ok'], false, (string) $t['error']);
        }

        $tasks = AgentTask::query()->whereIn('op', self::TASKS)->whereIn('status', [AgentTask::DONE, AgentTask::FAILED])
            ->whereNotNull('finished_at')->orderBy('finished_at')->orderBy('id')->get();
        $ids = fn (string $op): array => $tasks->where('op', $op)->pluck('subject_id')->unique()->all();
        $subjects = [
            'site.backup' => Site::query()->findMany($ids('site.backup'))->keyBy('id'),
            'db.backup' => Database::query()->findMany($ids('db.backup'))->keyBy('id'),
            'game.backup' => Features::games() ? GameServer::query()->findMany($ids('game.backup'))->keyBy('id') : collect(),
        ];
        foreach ($tasks as $t) {
            $subject = $t->op === 'server.backup' ? null : $subjects[$t->op]->get($t->subject_id);
            if ($subject === null && ($t->op !== 'server.backup' || CurrentClient::restricted())) {
                continue; // deleted, or somebody else's
            }
            $out = (array) $t->output;
            if ($out['lost'] ?? false) {
                continue; // the agent restarted meanwhile: how it ended is not known
            }
            [$error, $copy] = $t->status === AgentTask::FAILED ? [(string) $t->error, false] : self::partly($out);
            $attempt(['site.backup' => 'site', 'db.backup' => 'database', 'game.backup' => 'game', 'server.backup' => 'server'][$t->op],
                $subject, $t->finished_at->getTimestamp(), $t->status === AgentTask::DONE && $error === '', $copy, $error);
        }

        return $last;
    }

    /**
     * A backup that ended well may still lack something: its copy in the
     * storage, or (the server's) the mail of a domain.
     *
     * @param  array<string, mixed>  $out
     * @return array{0: string, 1: bool} the error ('' = none), and whether only a copy is missing
     */
    private static function partly(array $out): array
    {
        $mail = collect((array) ($out['mail'] ?? []));
        $failed = $mail->first(fn ($m) => ! empty($m['error']));
        if ($failed !== null) {
            return [$failed['domain'].': '.AgentMessages::cs((string) $failed['error']), false];
        }
        $error = (string) (($out['offsite_error'] ?? '') ?: ($mail->first(fn ($m) => ! empty($m['offsite_error']))['offsite_error'] ?? ''));

        return [(string) AgentMessages::cs($error), $error !== ''];
    }

    /** @return list<array<string, mixed>> how the timers' backups ended, as the agent sees it */
    private static function scheduled(): array
    {
        return LastKnown::of('backups.runs', fn () => array_values((array) (app(AgentClient::class)->call('backup.runs')['runs'] ?? [])));
    }
}
