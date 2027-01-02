<?php

namespace App\Models;

use App\Actions\Server\ManageMirror;
use App\Enums\Framework;
use App\Enums\SiteMode;
use App\Enums\SiteStatus;
use App\Enums\SshAccess;
use App\Models\Concerns\OwnedByClient;
use App\Support\AgentMessages;
use App\Support\CurrentClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Site extends Model
{
    use OwnedByClient;

    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class);
    }

    public function webhookDeliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class)->latest('id');
    }

    public function githubConnection(): BelongsTo
    {
        return $this->belongsTo(GithubConnection::class)->withoutGlobalScope('owner');
    }

    public function databases(): HasMany
    {
        return $this->hasMany(Database::class);
    }

    protected $fillable = [
        'domain', 'mode', 'framework', 'php_version', 'node_version', 'python_version', 'python_app', 'port', 'ssh_access', 'ssh_keys', 'ssh_password', 'mail_mode', 'tls_mode',
        'system_user', 'home', 'doc_root', 'status', 'enabled', 'last_error',
        'health_ok', 'health_status', 'health_error', 'health_checked_at',
        'webhook_id', 'webhook_secret', 'webhook_enabled', 'webhook_via_site', 'deploy_trigger', 'deploy_requested_at', 'deploy_requested_ref', 'deploy_polled_ref', 'deploy_polled_at', 'deploy_poll_error', 'php_settings', 'edge_settings', 'ci_id', 'ci_token_hash', 'valkey', 'web_rules', 'xhprof', 'xdebug_until', 'rollback_on_regression', 'profile_period', 'trace_ratio', 'trace_slow', 'php_extensions', 'php_isolated', 'fpm_children', 'restore_test', 'public_address', 'rabbitmq', 'printers', 'meilisearch_mb', 'typesense_mb', 'opensearch', 'staging_of', 'mirror_node',
        'github_connection_id', 'github_repo', 'github_hook_id', 'github_key_id', 'github_environment', 'github_linked_at', 'env_secrets',
    ];

    protected $hidden = ['webhook_secret', 'ci_token_hash'];

    /**
     * Whether a host name is already served by some site of any client: as
     * its domain, an alias or a redirected host.
     */
    public static function hostTaken(string $host, ?int $exceptSiteId = null): bool
    {
        $host = strtolower($host);
        // The panel's host name: browsers send the panel's cookies (the admin's
        // session) to every port of it, so no client may serve a site there.
        // Only an administrator's own site may share it, with the panel on its own port.
        $panelHost = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        if ((str_starts_with($host, 'wspanel-') && str_ends_with($host, '.internal'))
            || (strcasecmp($host, $panelHost) === 0 && ((int) config('panel.port', 443) === 443 || CurrentClient::restricted()))) {
            return true;
        }

        // webmail.<domain>, autoconfig./autodiscover.<domain> of a mail domain.
        if (MailDomain::acrossClients()->get()->contains(fn (MailDomain $d) => in_array($host, $d->serviceHosts(), true))) {
            return true;
        }

        return self::acrossClients()->when($exceptSiteId, fn ($q) => $q->whereKeyNot($exceptSiteId))->get(['id', 'domain', 'edge_settings'])
            ->contains(fn (Site $s) => $s->domain === $host
                || in_array($host, $s->edge_settings['aliases'] ?? [], true)
                || in_array($host, $s->edge_settings['redirect_hosts'] ?? [], true));
    }

    /** Extra host names of the site (aliases and redirected hosts). */
    public function extraHostCount(): int
    {
        return count($this->edge_settings['aliases'] ?? []) + count($this->edge_settings['redirect_hosts'] ?? []);
    }

    /** The agent's English text, shown in Czech (stored as it came). */
    protected function lastError(): Attribute
    {
        return Attribute::get(fn (?string $value) => AgentMessages::cs($value));
    }

    /** The agent's English text, shown in Czech (stored as it came). */
    protected function healthError(): Attribute
    {
        return Attribute::get(fn (?string $value) => AgentMessages::cs($value));
    }

    protected function casts(): array
    {
        return [
            'mode' => SiteMode::class,
            'framework' => Framework::class,
            'status' => SiteStatus::class,
            'ssh_access' => SshAccess::class,
            'port' => 'integer',
            'enabled' => 'boolean',
            'ssh_password' => 'boolean',
            'env_secrets' => 'array',
            'health_ok' => 'boolean',
            'health_status' => 'integer',
            'health_checked_at' => 'datetime',
            'webhook_secret' => 'encrypted',
            'webhook_enabled' => 'boolean',
            'webhook_via_site' => 'boolean',
            'deploy_requested_at' => 'datetime',
            'deploy_polled_at' => 'datetime',
            'github_linked_at' => 'datetime',
            'php_settings' => 'array',
            'edge_settings' => 'array',
            'valkey' => 'array',
            'xhprof' => 'array',
            'xdebug_until' => 'datetime',
            'rollback_on_regression' => 'boolean',
            'profile_period' => 'integer',
            'trace_ratio' => 'integer',
            'trace_slow' => 'integer',
            'php_extensions' => 'array',
            'php_isolated' => 'boolean',
            'fpm_children' => 'integer',
            'rabbitmq' => 'boolean',
            'printers' => 'array',
            'restore_test' => 'array',
            'public_address' => 'array',
            'meilisearch_mb' => 'integer',
            'typesense_mb' => 'integer',
            'opensearch' => 'boolean',
        ];
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /**
     * Public URL of the site. The port follows the panel's own URL, so links
     * also work in the dev container (published on :8443).
     */
    public function url(string $path = '/'): string
    {
        $port = self::publicHttpsPort();

        return 'https://'.$this->domain.($port !== 443 ? ":{$port}" : '').$path;
    }

    /** The HTTPS port browsers reach the sites on (the panel's, as published). */
    public static function publicHttpsPort(): int
    {
        return (int) (config('panel.sites_https_port') ?: (parse_url((string) config('app.url'), PHP_URL_PORT) ?: 443));
    }

    /**
     * Left out of the mirror and belonging to the other node: it runs only
     * there, so on this one it is a record (and a parked state) only.
     */
    public function runsElsewhere(): bool
    {
        return $this->mirror_node !== null && $this->mirror_node !== app(ManageMirror::class)->nodeId();
    }

    /** A copy on a node that does not serve: off on purpose, ready for a takeover. */
    public function standsBy(): bool
    {
        return $this->mirror_node === null && app(ManageMirror::class)->standsBy();
    }

    /**
     * Its application errors are the other node's: collected and resolved
     * there. What this node's database has of them is old (from when it
     * served) and is replaced at a takeover.
     */
    public function errorsElsewhere(): bool
    {
        return $this->standsBy() || $this->runsElsewhere();
    }

    /** Left out of the mirror (on whichever node). */
    public function leftOutOfMirror(): bool
    {
        return $this->mirror_node !== null;
    }

    /**
     * The sites this node runs: all but those of the other node left out of
     * the mirror. A standby runs only its own left out of it.
     *
     * @param  Builder<Site>  $query
     */
    public function scopeServedHere(Builder $query): void
    {
        $mirror = app(ManageMirror::class);
        $node = $mirror->nodeId();
        if ($mirror->standsBy()) {
            $query->whereNotNull('mirror_node')->where('mirror_node', $node);

            return;
        }
        $query->where(fn (Builder $q) => $node === null ? $q->whereNull('mirror_node') : $q->whereNull('mirror_node')->orWhere('mirror_node', $node));
    }

    /** Operator-facing state: switched off beats everything else. */
    public function stateLabel(): string
    {
        return match (true) {
            $this->runsElsewhere() => __('Na druhém serveru'),
            $this->status !== SiteStatus::Active => $this->status->getLabel(),
            ! $this->enabled => __('Vypnutý'),
            $this->standsBy() => __('Záložní kopie'),
            $this->health_checked_at !== null && ! $this->health_ok => __('Neodpovídá'),
            default => __('Běží'),
        };
    }

    /** Badge colour per state label. */
    public const STATE_COLORS = ['Na druhém serveru' => 'warning', 'Záložní kopie' => 'info', 'Běží' => 'success', 'Vypnutý' => 'gray', 'Zakládá se' => 'warning', 'Neodpovídá' => 'danger', 'Chyba' => 'danger'];

    public function stateColor(): string
    {
        return self::stateColors()[$this->stateLabel()] ?? 'danger';
    }

    /** @return array<string, string> state label (translated) => colour */
    public static function stateColors(): array
    {
        return array_combine(array_map(fn ($k) => __($k), array_keys(self::STATE_COLORS)), self::STATE_COLORS);
    }

    /** Active, and run by this node (not the other node's, left out of the mirror). */
    public function isOperational(): bool
    {
        return $this->status === SiteStatus::Active && ! $this->runsElsewhere();
    }

    /** SFTP/SSH login of the site user on this server. */
    public function sshTarget(): string
    {
        return $this->system_user.'@'.(config('panel.ssh_host') ?: request()->getHost());
    }

    /** Human label of what runs the site, e.g. "PHP 8.3", "PHP 8.5 · FrankenPHP", "Node 22", "Python 3.13". */
    public function runtimeLabel(): string
    {
        return match ($this->mode) {
            SiteMode::Classic => "PHP {$this->php_version}",
            SiteMode::Worker => "PHP {$this->php_version} · FrankenPHP",
            SiteMode::Node => "Node {$this->node_version}",
            SiteMode::Python => "Python {$this->python_version}",
        };
    }

    /**
     * Fills runtime fields from an agent site.* response.
     *
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    public static function attributesFromAgent(array $out): array
    {
        return [
            'mode' => $out['mode'],
            'framework' => $out['framework'],
            'php_version' => ($out['php_version'] ?? '') ?: null,
            'node_version' => $out['node_version'] ?? null,
            'python_version' => $out['python_version'] ?? null,
            'python_app' => ($out['python_app'] ?? '') ?: null,
            'port' => $out['port'] ?? null,
            'system_user' => $out['system_user'] ?? null,
            'home' => $out['home'] ?? null,
            'doc_root' => $out['doc_root'] ?? null,
        ];
    }
}
