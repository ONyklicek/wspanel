<?php

namespace App\Actions\Monitoring;

use App\Enums\SiteStatus;
use App\Models\Site;
use App\Models\SiteErrorHour;
use App\Models\SiteErrorIssue;
use App\Services\Agent\AgentClient;
use App\Services\Agent\AgentException;
use App\Services\Notify\Notifier;
use App\Support\CurrentClient;
use App\Support\ServerTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Application errors of the sites (the agent reads their logs): issues added
 * up across runs, a resolved issue that happens again reopened, and a new or
 * returning one announced.
 */
class SiteErrors
{
    /** Days the hourly counts and untouched issues are kept. */
    public const KEEP_DAYS = 30;

    /** Days without an occurrence after which an open issue counts as resolved. */
    public const QUIET_DAYS = 14;

    /** At most this many issues of one site are announced per run (a flood is one message). */
    public const ANNOUNCE_PER_RUN = 3;

    public function __construct(private readonly AgentClient $agent, private readonly Notifier $notifier) {}

    /**
     * What a person decided about an issue: open, resolved (told again when it returns) or ignored.
     *
     * @throws AgentException
     */
    public function setStatus(SiteErrorIssue $issue, string $status): void
    {
        abort_unless(in_array($status, ['open', 'resolved', 'ignored'], true), 422);
        $this->assertKeptHere($issue->site);
        $issue->update(['status' => $status, 'resolved_at' => $status === 'resolved' ? now() : null]);
    }

    /**
     * @return int how many open issues were resolved
     *
     * @throws AgentException
     */
    public function resolveAll(Site $site): int
    {
        $this->assertKeptHere($site);

        return SiteErrorIssue::query()->where('site_id', $site->id)->where('status', 'open')->update(['status' => 'resolved', 'resolved_at' => now()]);
    }

    /**
     * The issues' content goes; one that happens again is announced as new.
     *
     * @param  list<int>  $ids  issues of the site
     *
     * @throws AgentException
     */
    public function delete(Site $site, array $ids): int
    {
        $this->assertKeptHere($site);

        return $this->clear(SiteErrorIssue::query()->where('site_id', $site->id)->whereIn('id', $ids));
    }

    /**
     * All of the site's issues and its chart. The ignored ones only when
     * asked for: deleted, they would be announced again.
     *
     * @throws AgentException
     */
    public function deleteAll(Site $site, bool $ignored): int
    {
        $this->assertKeptHere($site);

        return DB::transaction(function () use ($site, $ignored) {
            SiteErrorHour::query()->where('site_id', $site->id)->delete();

            return $this->clear(SiteErrorIssue::query()->where('site_id', $site->id)->when(! $ignored, fn (Builder $q) => $q->where('status', '!=', 'ignored')));
        });
    }

    /** @param  Builder<SiteErrorIssue>  $issues */
    private function clear(Builder $issues): int
    {
        return $issues->update(['status' => SiteErrorIssue::DELETED, 'resolved_at' => null, 'message' => '', 'trace' => '[]', 'count' => 0, 'monitored_count' => 0]);
    }

    /** @throws AgentException */
    private function assertKeptHere(Site $site): void
    {
        if ($site->errorsElsewhere()) {
            throw new AgentException('conflict', __('Chyby tohoto webu se spravují na serveru, na kterém web běží.'), 'panel');
        }
    }

    public function collectAll(): int
    {
        $n = 0;
        foreach (CurrentClient::unrestricted(fn () => Site::acrossClients()->where('status', SiteStatus::Active)->servedHere()->get()) as $site) {
            try {
                $this->collect($site);
                $n++;
            } catch (AgentException) {
                // next run
            }
        }
        CurrentClient::unrestricted(function () {
            SiteErrorHour::query()->where('hour', '<', now()->subDays(self::KEEP_DAYS))->delete();
            SiteErrorIssue::query()->withoutGlobalScope('kept')->whereIn('status', ['resolved', 'ignored', SiteErrorIssue::DELETED])->where('last_seen', '<', now()->subDays(self::KEEP_DAYS))->delete();
            // Quiet for long: most likely fixed. updated_at: one reopened by hand stays open as long again.
            $quiet = now()->subDays(self::QUIET_DAYS);
            SiteErrorIssue::query()->where('status', 'open')->where('last_seen', '<', $quiet)->where('updated_at', '<', $quiet)
                ->update(['status' => 'resolved', 'resolved_at' => now()]);
        });

        return $n;
    }

    /**
     * @return list<SiteErrorIssue> issues that are new or came back
     *
     * @throws AgentException
     */
    public function collect(Site $site): array
    {
        $news = [];
        for ($round = 0; $round < 5; $round++) {
            $out = $this->agent->call('site.errors', ['domain' => $site->domain]);
            foreach ($out['issues'] ?? [] as $i) {
                if (($issue = $this->add($site, $i)) !== null) {
                    $news[$issue->id] = $issue;
                }
            }
            if (! ($out['more'] ?? false)) {
                break;
            }
        }
        $this->announce($site, array_values($news));

        return array_values($news);
    }

    /**
     * @param  array<string, mixed>  $i
     * @return SiteErrorIssue|null the issue when it is new or came back
     */
    private function add(Site $site, array $i): ?SiteErrorIssue
    {
        return DB::transaction(function () use ($site, $i) {
            $issue = SiteErrorIssue::query()->withoutGlobalScope('kept')->firstOrNew(['site_id' => $site->id, 'fingerprint' => (string) $i['fingerprint']]);
            $first = Carbon::createFromTimestampUTC((int) $i['first']);
            $last = Carbon::createFromTimestampUTC((int) $i['last']);
            $deleted = $issue->status === SiteErrorIssue::DELETED;
            $returned = $issue->status === 'resolved' && $this->happenedAfter($issue, $last, (string) $i['source']);
            $news = ! $issue->exists || $deleted || $returned;
            if (! $issue->exists) {
                $issue->fill(['first_seen' => $first, 'first_release' => $i['release'] ?? null, 'count' => 0, 'status' => 'open']);
            } elseif ($deleted) {
                $issue->fill(['first_seen' => $first, 'status' => 'open']); // first_release stays: not this deploy's
                $issue->wasRecentlyCreated = true; // announced as a new one
            } elseif ($returned) {
                $issue->fill(['status' => 'open', 'resolved_at' => null]); // back again: a regression
            }
            if ($issue->last_seen === null || $last->greaterThanOrEqualTo($issue->last_seen)) {
                $issue->fill(['level' => $i['level'], 'type' => Str::limit((string) $i['type'], 250, ''), 'message' => Str::limit((string) $i['message'], 2000),
                    'location' => Str::limit((string) $i['location'], 990, ''), 'source' => $i['source'], 'trace' => array_slice($i['trace'] ?? [], 0, 40),
                    'last_seen' => $last, 'last_release' => $i['release'] ?? $issue->last_release]);
            }
            $issue->count += (int) $i['count'];
            $issue->save();
            foreach ($i['hours'] ?? [] as $hour => $count) {
                $row = SiteErrorHour::query()->firstOrNew(['site_id' => $site->id, 'hour' => Carbon::createFromTimestampUTC((int) $hour)]);
                $field = $i['level'] === 'warning' ? 'warnings' : 'errors';
                $row->{$field} = (int) $row->{$field} + (int) $count;
                $row->save();
            }

            return $news && $issue->status !== 'ignored' ? $issue : null;
        });
    }

    /**
     * Whether a resolved issue is back: an occurrence not known when it was
     * resolved. An old one read again (a log copied to another server) is not.
     * PHP's log says its time zone, so there the time of resolving decides
     * too; Laravel's and Symfony's may not, and are compared only with their own.
     */
    private function happenedAfter(SiteErrorIssue $issue, Carbon $last, string $source): bool
    {
        return $last->greaterThan($issue->last_seen)
            && ($source !== 'php' || $issue->resolved_at === null || $last->greaterThan($issue->resolved_at));
    }

    /** @param  list<SiteErrorIssue>  $issues */
    private function announce(Site $site, array $issues): void
    {
        $errors = array_values(array_filter($issues, fn (SiteErrorIssue $i) => $i->level === 'error'));
        if ($errors === []) {
            return;
        }
        $lines = array_map(fn (SiteErrorIssue $i) => ($i->wasRecentlyCreated ? __('Nová chyba') : __('Chyba se vrátila')).': '.$i->type.': '.Str::limit($i->message, 160)
            .($i->location !== '' ? "\n  ".$i->location : ''), array_slice($errors, 0, self::ANNOUNCE_PER_RUN));
        $more = count($errors) - self::ANNOUNCE_PER_RUN;
        $this->notifier->broadcast('problems', $site->client_id, __('Chyby aplikace na :domain', ['domain' => $site->domain]),
            implode("\n", $lines).($more > 0 ? "\n".__('a :n dalších', ['n' => $more]) : ''), why: 'app_error');
    }

    /**
     * Errors per hour over the last $hours (the tab's chart).
     *
     * @return array<string, array{errors: int, warnings: int}>
     */
    public function series(Site $site, int $hours): array
    {
        $since = now()->subHours($hours)->startOfHour();
        $byDay = $hours > 72;
        $fmt = $byDay ? 'j. n.' : 'j. n. H:00';
        $series = [];
        for ($t = ServerTime::at($since); $t <= now(); $byDay ? $t->addDay() : $t->addHour()) {
            $series[$t->format($fmt)] = ['errors' => 0, 'warnings' => 0];
        }
        foreach (SiteErrorHour::query()->where('site_id', $site->id)->where('hour', '>=', $since)->get() as $r) {
            $label = $r->hour->copy()->setTimezone(ServerTime::zone())->format($fmt);
            $series[$label] ??= ['errors' => 0, 'warnings' => 0];
            $series[$label]['errors'] += $r->errors;
            $series[$label]['warnings'] += $r->warnings;
        }

        return $series;
    }
}
