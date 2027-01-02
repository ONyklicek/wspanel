<?php

namespace App\Actions\System;

use App\Models\AgentTask;
use App\Models\Setting;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Support\AgentTasks;
use App\Support\Lang;
use Illuminate\Support\Carbon;

/**
 * Packages of the server with known holes (Debian Security Tracker, CISA's
 * catalogue of those used in attacks), checked daily. The panel only tells:
 * installing the update stays in Aktualizace.
 */
class ManageVulnerabilities
{
    public const SETTING = 'vulnerabilities';

    /** An update is out for this long and is not installed: worth a notification (hours). */
    public const PATIENCE = 36;

    /** A report older than this says nothing about the server now (days). */
    private const STALE = 4;

    public function __construct(private readonly AgentClient $agent) {}

    /** @throws AgentException */
    public function check(): AgentTask
    {
        return AgentTasks::start($this->agent->call('sys.vulnerabilities'), 'sys.vulnerabilities', [
            'title' => __('Kontrola zranitelných balíčků'), 'done' => __('Zranitelné balíčky zkontrolovány'),
        ], self::class.'@checked', key: 'vulnerabilities');
    }

    public function checked(AgentTask $task): void
    {
        $out = $task->output;
        if ($task->status !== AgentTask::DONE || ! is_array($out) || ! array_key_exists('supported', $out)) {
            return;
        }
        // Since when each package waits for its update.
        $before = (array) ($this->report()['since'] ?? []);
        $since = [];
        foreach ($out['packages'] ?? [] as $p) {
            if (collect($p['findings'])->contains('fixed', true)) {
                $key = $p['source'].' '.$p['version'];
                $since[$key] = $before[$key] ?? now()->getTimestamp();
            }
        }
        Setting::put(self::SETTING, $out + ['since' => $since]);
    }

    /** @return array<string, mixed>|null the last check; null before the first one */
    public function report(): ?array
    {
        $r = Setting::get(self::SETTING);

        return is_array($r) ? $r : null;
    }

    /**
     * What is worth a notification.
     *
     * @return list<array{key: string, level: string, title: string, detail: string}>
     */
    public function notices(): array
    {
        $r = $this->report();
        if (! ($r['supported'] ?? false) || Carbon::parse((string) ($r['checked'] ?? '2000-01-01'))->lt(now()->subDays(self::STALE))) {
            return [];
        }
        $out = [];
        $packages = collect($r['packages'] ?? []);
        $exploited = $packages->filter(fn (array $p) => collect($p['findings'])->contains('exploited', true));
        if ($exploited->isNotEmpty()) {
            $out[] = ['key' => 'packages_exploited', 'level' => 'danger', 'title' => __('Zranitelnost, kterou útočníci už používají: :packages', ['packages' => $exploited->pluck('source')->unique()->implode(', ')]),
                'detail' => $exploited->map(fn (array $p) => $p['source'].': '.collect($p['findings'])->where('exploited', true)->pluck('id')->take(5)->implode(', ')
                    .(collect($p['findings'])->where('exploited', true)->contains('fixed', true) ? '' : ' ('.__('oprava zatím není').')'))->implode("\n")];
        }
        $waiting = $packages->reject(fn (array $p) => $exploited->contains($p))
            ->filter(fn (array $p) => ($r['since'][$p['source'].' '.$p['version']] ?? PHP_INT_MAX) <= now()->subHours(self::PATIENCE)->getTimestamp());
        if ($waiting->isNotEmpty()) {
            $out[] = ['key' => 'packages_vulnerable', 'level' => 'warning',
                'title' => Lang::count($waiting->count(), ':count zranitelný balíček čeká na aktualizaci', ':count zranitelné balíčky čekají na aktualizaci', ':count zranitelných balíčků čeká na aktualizaci'),
                'detail' => $waiting->pluck('source')->unique()->take(15)->implode(', ')];
        }

        return $out;
    }

    /** Debian's page of a vulnerability. */
    public static function url(string $id): string
    {
        return 'https://security-tracker.debian.org/tracker/'.rawurlencode($id);
    }
}
