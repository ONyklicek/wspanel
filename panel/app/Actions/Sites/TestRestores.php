<?php

namespace App\Actions\Sites;

use App\Actions\Server\ManageMirror;
use App\Models\AgentTask;
use App\Models\Setting;
use App\Models\Site;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\CurrentClient;
use App\Support\Lang;
use App\Support\ServerTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * Whether a site could be restored: its newest backup is put back beside it
 * (the agent unpacks the files, fills temporary databases and removes it all)
 * once a month, or when asked. How it ended is kept with the site.
 */
class TestRestores
{
    public const OP = 'site.restore_test';

    /** Once a month on its own: on unless switched off. */
    public const SETTING = 'restore_tests';

    public const EVERY_DAYS = 30;

    public function __construct(private readonly AgentClient $agent) {}

    public static function monthly(): bool
    {
        return (bool) Setting::get(self::SETTING, true);
    }

    /** @throws AgentException */
    public function start(Site $site): AgentTask
    {
        $job = $this->agent->call(self::OP, ['domain' => $site->domain, 'databases' => app(ManageSiteBackups::class)->databases($site)]);

        return AgentTasks::start($job, self::OP, [
            'title' => __('Zkouška obnovy webu :domain', ['domain' => $site->domain]),
            'done' => __('Zálohu webu :domain jde obnovit', ['domain' => $site->domain]),
        ], self::class.'@ended', $site);
    }

    public function ended(AgentTask $task): void
    {
        $site = $task->subject;
        $out = (array) $task->output;
        if (! $site instanceof Site || ($out['lost'] ?? false)) {
            return; // deleted meanwhile, or the agent restarted: not known, tried again
        }
        $ok = $task->status === AgentTask::DONE;
        $site->forceFill(['restore_test' => [
            'at' => now()->getTimestamp(),
            'ok' => $ok,
            'error' => $ok ? '' : (string) $task->error,
            'backup' => (string) ($out['backup'] ?? ''),
            'created' => (string) ($out['created'] ?? ''),
            'files' => (int) ($out['files'] ?? 0),
            'size' => (int) ($out['size'] ?? 0),
            'databases' => array_values((array) ($out['databases'] ?? [])),
            'skipped' => array_values((array) ($out['skipped_databases'] ?? [])),
        ]])->save();
        if ($ok) {
            $task->update(['body' => self::found($site->restore_test)]);
        }
    }

    /**
     * What was put back, as a sentence.
     *
     * @param  array<string, mixed>  $test
     */
    public static function found(array $test): string
    {
        $parts = [Lang::count($test['files'], ':count soubor', ':count soubory', ':count souborů').' ('.Number::fileSize($test['size'], 1).')'];
        foreach ($test['databases'] as $d) {
            $parts[] = __('databáze :name', ['name' => $d['name']]).' ('.Lang::count((int) $d['tables'], ':count tabulka', ':count tabulky', ':count tabulek').')';
        }
        if ($test['skipped'] !== []) {
            $parts[] = __('vynecháno, web tu tuto databázi už nemá: :list', ['list' => implode(', ', $test['skipped'])]);
        }

        return implode(', ', $parts);
    }

    /**
     * The next site whose month is up (one at a time, the longest untested
     * first; the scheduler asks through the night). Sites without a backup
     * are passed over.
     */
    public function next(): ?AgentTask
    {
        if (! self::monthly() || app(ManageMirror::class)->activePanelUrl() !== null
            || AgentTask::query()->where('op', self::OP)->where('status', AgentTask::RUNNING)->exists()) {
            return null;
        }
        $sites = CurrentClient::unrestricted(fn () => Site::query()->where('status', 'active')->get())
            ->reject(fn (Site $s) => $s->runsElsewhere() || ($s->restore_test['at'] ?? 0) > now()->subDays(self::EVERY_DAYS)->getTimestamp())
            ->sortBy(fn (Site $s) => $s->restore_test['at'] ?? 0);
        foreach ($sites as $site) {
            $backups = app(ManageSiteBackups::class)->list($site)['backups'];
            if (collect($backups)->contains('pre_restore', false)) {
                return $this->start($site);
            }
        }

        return null;
    }

    /** @return array{ok: bool, text: string}|null the last test, for the page */
    public static function last(Site $site, bool $why = true): ?array
    {
        $t = $site->restore_test;
        if ($t === null) {
            return null;
        }
        $at = Carbon::createFromTimestamp($t['at'], ServerTime::zone())->format('j. n. Y H:i');

        return ['ok' => $t['ok'], 'text' => $t['ok']
            ? __('Obnova vyzkoušena :at: :what.', ['at' => $at, 'what' => self::found($t)])
            : __('Zkouška obnovy :at selhala.', ['at' => $at]).($why ? ' '.$t['error'] : '')];
    }
}
