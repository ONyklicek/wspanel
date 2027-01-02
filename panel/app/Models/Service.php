<?php

namespace App\Models;

use App\Actions\Databases\ManageDatabaseInstances;
use App\Actions\Sites\ManageWorkers;
use App\Enums\ServiceType;
use App\Models\Concerns\FollowsParentOwner;
use App\Services\Agent\SystemInfo;
use App\Wire\Resources\ServiceResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Service extends Model
{
    use FollowsParentOwner;

    protected static string $ownerRelation = 'site';

    protected $fillable = [
        'unit', 'type', 'instance', 'worker', 'site_id',
        'load_state', 'active_state', 'sub_state', 'enabled_state', 'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'type' => ServiceType::class,
            'synced_at' => 'datetime',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** Short names of the site workers (the full ones say the command too). */
    public const WORKER_NAMES = [
        'horizon' => 'Horizon',
        'queue' => 'Fronta',
        'scheduler' => 'Plánovač',
        'messenger' => 'Messenger',
        'reverb' => 'Reverb',
        'pulse' => 'Pulse',
        'pulsework' => 'Pulse ingest',
        'ssr' => 'Inertia SSR',
        'celery' => 'Celery',
        'celerybeat' => 'Celery beat',
    ];

    /** A site's own services beside its workers (wspanel-<site user>-<name>), as people know them. */
    public const SITE_SERVICES = ['valkey' => 'Valkey', 'meilisearch' => 'Meilisearch', 'typesense' => 'Typesense'];

    /** The server's other services, as people know them. */
    public const SYSTEM_LABELS = [
        'panel-scheduler' => 'Plánovač panelu',
        'panel-queue' => 'Úlohy panelu na pozadí',
        'panel-static' => 'Statické soubory webů (nginx)',
        'postfix' => 'Postfix (odesílání a příjem pošty)',
        'postsrsd' => 'PostSRSd (přeposílaná pošta)',
        'opendkim' => 'OpenDKIM (podpis pošty)',
        'mailpit' => 'Mailpit (zachycená pošta)',
        'dovecot' => 'Dovecot (schránky, IMAP/POP3)',
        'rspamd' => 'Rspamd (antispam)',
        'rspamd-valkey' => 'Valkey pro Rspamd',
        'clamav-daemon' => 'ClamAV (antivir)',
        'clamav-freshclam' => 'ClamAV (aktualizace databáze virů)',
        'pdns' => 'PowerDNS (DNS server)',
        'fail2ban' => 'Fail2ban',
    ];

    public static function workerName(string $worker): string
    {
        // A further process of a worker (queue_2), a command of the operator's own (custom_mqtt).
        $base = ManageWorkers::workerOf($worker);
        $name = ManageWorkers::isCustom($base) ? substr($base, strlen(ManageWorkers::CUSTOM)) : __(self::WORKER_NAMES[$base] ?? ucfirst($base));

        return $base === $worker ? $name : $name.' #'.substr($worker, strlen($base) + 1);
    }

    public function label(): string
    {
        return match ($this->type) {
            ServiceType::PhpFpm => "PHP-FPM {$this->instance}",
            ServiceType::Worker => self::workerName((string) $this->worker)." · {$this->instance}",
            ServiceType::App => ($this->site?->runtimeLabel() ?? __('Aplikace'))." · {$this->instance}",
            ServiceType::System => $this->systemLabel(),
            default => $this->type->getLabel(),
        };
    }

    /**
     * Params identifying this service for the agent's service.* operations.
     *
     * @return array<string, string>
     */
    public function agentParams(): array
    {
        return match ($this->type) {
            ServiceType::PhpFpm => ['service' => 'php-fpm', 'version' => (string) $this->instance],
            ServiceType::Worker => ['service' => 'worker', 'domain' => (string) $this->instance, 'worker' => (string) $this->worker],
            ServiceType::App => ['service' => 'app', 'domain' => (string) $this->instance],
            ServiceType::System => match ($kind = $this->siteService()) {
                null => ['service' => 'system', 'unit' => (string) $this->unit],
                'valkey' => ['service' => 'site-valkey', 'domain' => (string) $this->site?->domain],
                default => ['service' => 'site-search', 'domain' => (string) $this->site?->domain, 'worker' => $kind],
            },
            default => ['service' => $this->type->value],
        };
    }

    /** Which of the site's own services this is (SITE_SERVICES), if it is one. */
    public function siteService(): ?string
    {
        $name = preg_replace('/\.service$/', '', (string) $this->unit);

        return preg_match('/^wspanel-web_[a-z0-9_-]+-('.implode('|', array_keys(self::SITE_SERVICES)).')$/', $name, $m) ? $m[1] : null;
    }

    private function systemLabel(): string
    {
        $name = (string) preg_replace('/\.service$/', '', $this->unit);
        if (isset(self::SYSTEM_LABELS[$name])) {
            return __(self::SYSTEM_LABELS[$name]);
        }
        if (($kind = $this->siteService()) !== null) {
            return self::SITE_SERVICES[$kind].($this->site ? " · {$this->site->domain}" : '');
        }
        // A site's dedicated database server.
        $engine = str_starts_with($name, 'postgresql@') ? 'PostgreSQL' : 'MariaDB';
        $id = preg_match('/(\d+)$/', $name, $m) ? (int) $m[1] : 0;
        $site = collect(rescue(fn () => app(ManageDatabaseInstances::class)->list(), [], report: false))->firstWhere('id', $id)['domain'] ?? null;

        return __('Vyhrazená :engine', ['engine' => $engine]).($site ? " · {$site}" : '');
    }

    /** The panel runs on it: it can be restarted, not stopped. */
    public function isPanelUnit(): bool
    {
        return in_array($this->unit, app(SystemInfo::class)->panelUnits(), true);
    }

    public function isRunning(): bool
    {
        return $this->active_state === 'active';
    }

    /**
     * A worker of a site that has no release yet: registered for its
     * placeholder (@initial) and started by the first deploy. Not a fault.
     */
    public function isWaitingForDeploy(): bool
    {
        return ! $this->isRunning() && str_contains($this->unit, '@initial.');
    }

    /** Of a site whose copy waits on a mirror's standby: off on purpose. */
    public function standsBy(): bool
    {
        return $this->active_state === 'inactive' && (bool) $this->site?->standsBy();
    }

    /** State as people read it: running, waiting for the first deploy, stopped, failed… */
    public function stateLabel(): string
    {
        return match (true) {
            $this->isWaitingForDeploy() => __('čeká na deploy'),
            $this->standsBy() => __('v záloze'),
            default => __(ServiceResource::STATES[$this->active_state] ?? $this->active_state),
        };
    }

    public function isFailed(): bool
    {
        return $this->active_state === 'failed';
    }
}
