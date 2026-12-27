<?php

namespace App\Http\Controllers\Api\App;

use App\Actions\Clients\ManageClients;
use App\Actions\Databases\ManageDatabaseServers;
use App\Actions\Dns\ManageSiteDns;
use App\Actions\Mail\ManageMailHosting;
use App\Actions\Server\ManageKeyValue;
use App\Actions\Sites\ChangeRuntime;
use App\Actions\Sites\CreateSite;
use App\Actions\Sites\DeleteSite;
use App\Actions\Sites\ManageDeploys;
use App\Actions\Sites\ManageEdge;
use App\Actions\Sites\ManageSiteBackups;
use App\Actions\Sites\ManageSsh;
use App\Actions\Sites\ManageTls;
use App\Actions\Sites\ManageValkey;
use App\Actions\Sites\SetUpNewSite;
use App\Actions\Sites\SiteTasks;
use App\Enums\Framework;
use App\Enums\SiteMode;
use App\Enums\SshAccess;
use App\Http\Controllers\Api\App\Concerns\DescribesTasks;
use App\Http\Controllers\Api\App\Concerns\FindsSites;
use App\Models\Client;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Services\Agent\SystemInfo;
use App\Support\AgentTasks;
use App\Support\Domains;
use App\Support\RunningTasks;
use App\Support\SiteChoices;
use App\Wire\Sites\SiteActions;
use App\Wire\Sites\SiteFields;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Mobile API: new sites, and what a site runs on and how it is reached. */
class SiteSettingsController
{
    use DescribesTasks;
    use FindsSites;

    private const PATH = 'regex:~^/[A-Za-z0-9._\-/]{0,200}$~D';

    /** What a new site can be made of on this server. */
    public function options(SiteChoices $choices, SystemInfo $system, ManageKeyValue $keyValue): JsonResponse
    {
        return response()->json(['data' => [
            'modes' => array_map(fn (SiteMode $m) => ['id' => $m->value, 'label' => $m->getLabel(), 'versions' => $choices->versions($m),
                'frameworks' => collect(Framework::optionsForMode($m->value))->map(fn (string $label, string $id) => ['id' => $id, 'label' => $label,
                    'workers' => $m->isApp() ? [] : self::labelled(SiteActions::workerOptions($id)), 'key_value_uses' => self::labelled(ManageValkey::usesFor($id))])->values()->all(),
            ], $choices->modes()),
            'database_engines' => array_map(fn ($e) => ['id' => $e->value, 'label' => $e->getLabel()], $system->dbEngines()),
            'key_value_servers' => array_keys($keyValue->available()),
            'dns' => ['local' => Gate::allows('admin') && ManageSiteDns::localAvailable()],
            'mail' => (bool) rescue(fn () => app(ManageMailHosting::class)->installed(), false, report: false),
        ]]);
    }

    /** POST /sites: stored at once, set up in the background (the panel's own steps). */
    public function store(Request $request, SiteChoices $choices, CreateSite $create, SystemInfo $system): JsonResponse
    {
        $request->merge(['domain' => Domains::normalize(self::text($request->input('domain')))]);
        $framework = self::text($request->input('framework'));
        $data = $request->validate($choices->rules($request->input('mode')) + [
            'domain' => ['required', 'string', 'max:253', self::domainRule()],
            'tls' => ['nullable', 'in:auto,internal'],
            'client_id' => ['nullable', 'integer', Rule::in(Gate::allows('clients') ? Client::query()->pluck('id')->all() : [])],
            'workers' => ['nullable', 'array', function (string $a, mixed $v, Closure $fail) {
                if (in_array('horizon', (array) $v, true) && in_array('queue', (array) $v, true)) {
                    $fail(__('Horizon fronty zpracovává sám: vyberte buď Horizon, nebo frontu.'));
                }
            }],
            'workers.*' => ['string', Rule::in(array_keys(SiteActions::workerOptions($framework)))],
            'database' => ['nullable', 'array:engine,name'],
            'database.engine' => ['required_with:database', 'string', Rule::in(array_map(fn ($e) => $e->value, $system->dbEngines()))],
            'database.name' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{0,31}$/D'],
            'key_value' => ['nullable', 'array:server,memory_mb,use'],
            'key_value.server' => ['nullable', 'in:valkey,redis'],
            'key_value.memory_mb' => ['nullable', 'integer', 'between:8,65536'],
            'key_value.use' => ['nullable', 'array'],
            'key_value.use.*' => ['string', Rule::in(array_keys(ManageValkey::usesFor($framework)))],
            'dns' => ['nullable', Rule::in(['none', 'zone', 'cloudflare', ...(Gate::allows('admin') ? ['local'] : [])])],
            'dns_zone' => ['nullable', 'string', 'max:253', self::domainRule()],
            'cloudflare_token' => ['nullable', 'required_if:dns,cloudflare', 'string', 'max:255'],
            'mail' => ['nullable', 'boolean'],
        ]);
        if (Site::hostTaken($data['domain'])) {
            throw ValidationException::withMessages(['domain' => __('Web s touto doménou už existuje.')]);
        }
        if (($data['dns'] ?? 'none') === 'zone' && ManageSiteDns::zoneFor($data['domain']) === null) {
            throw ValidationException::withMessages(['dns' => __('Doménu žádná zóna v panelu nepokrývá.')]);
        }
        $form = SiteChoices::runtime($data) + [
            'domain' => $data['domain'], 'client_id' => $data['client_id'] ?? null, 'workers' => $data['workers'] ?? [],
            'dns' => $data['dns'] ?? 'none', 'dns_zone' => Domains::normalize($data['dns_zone'] ?? ''), 'cloudflare_token' => $data['cloudflare_token'] ?? null, 'mail' => (bool) ($data['mail'] ?? false),
            'db_create' => isset($data['database']), 'db_engine' => $data['database']['engine'] ?? null, 'db_name' => $data['database']['name'] ?? null,
            'kv_create' => isset($data['key_value']), 'kv_server' => $data['key_value']['server'] ?? null, 'kv_memory' => $data['key_value']['memory_mb'] ?? null, 'kv_use' => $data['key_value']['use'] ?? [],
        ] + (isset($data['tls']) ? ['tls' => $data['tls']] : []);
        $site = $create->register($form);
        $task = AgentTasks::queue('site.create', [
            'title' => __('Zakládání webu :domain', ['domain' => $site->domain]),
            'done' => __('Web :domain založen', ['domain' => $site->domain]),
        ], SetUpNewSite::class, 'run', [$site, SiteFields::chosenWorkers($form), SetUpNewSite::queueable($form)], $site, 'site-create:'.$site->id);

        return response()->json(['data' => ['id' => $site->id, 'task' => $this->task($task)]], 202);
    }

    /** Files go to the server's trash, databases stay; as in the panel. */
    public function destroy(int $site): JsonResponse
    {
        $s = $this->find($site);
        if (RunningTasks::has('site-delete:'.$s->id) || RunningTasks::has('site-create:'.$s->id)) {
            throw new AgentException('conflict', __('Tahle operace už běží.'), 'panel');
        }

        return $this->started(AgentTasks::queue('site.delete', [
            'title' => __('Mazání webu :domain', ['domain' => $s->domain]),
            'done' => __('Web :domain smazán', ['domain' => $s->domain]),
        ], DeleteSite::class, 'handle', [$s], key: 'site-delete:'.$s->id));
    }

    /** Everything the settings screen shows; no secret is in it. */
    public function show(int $site): JsonResponse
    {
        $s = $this->find($site);
        $edge = ManageEdge::formData($s);

        return response()->json(['data' => [
            'mode' => $s->mode->value, 'framework' => $s->framework->value,
            'version' => match ($s->mode) {
                SiteMode::Classic => $s->php_version, SiteMode::Node => $s->node_version, SiteMode::Python => $s->python_version, SiteMode::Worker => null
            },
            'python_app' => $s->python_app, 'client_id' => $s->client_id,
            'tls' => $s->tls_mode ?? 'auto',
            'ssh' => ['access' => $s->ssh_access->value, 'keys' => ManageSsh::parseKeys((string) $s->ssh_keys), 'password' => (bool) $s->ssh_password,
                'user' => $s->system_user, 'port' => (int) config('panel.ssh_port', 22)],
            'edge' => ['allow_ips' => array_values($s->edge_settings['allow_ips'] ?? [])] + collect($edge)->except(['compression', 'precompress'])->all(),
            'php' => (object) ($s->php_settings ?? []),
        ]]);
    }

    public function version(Request $request, int $site, SiteChoices $choices, ChangeRuntime $runtime): JsonResponse
    {
        $s = $this->operational($site, 'site.set_version');
        $data = $request->validate(['version' => ['required', 'string', Rule::in($choices->versions($s->mode))]]);

        return $this->started($runtime->queueSetVersion($s, $data['version']));
    }

    public function mode(Request $request, int $site, SiteChoices $choices, ChangeRuntime $runtime): JsonResponse
    {
        $s = $this->operational($site, 'site.switch_mode');
        $data = $request->validate($choices->rules($request->input('mode')));
        if ($data['mode'] === $s->mode->value) {
            throw new AgentException('conflict', __('V tomto režimu web už běží.'), 'panel');
        }

        return $this->started($runtime->queueSwitchMode($s, SiteChoices::runtime($data)));
    }

    public function tls(Request $request, int $site): JsonResponse
    {
        $s = $this->operational($site, 'site.tls');
        $data = $request->validate([
            'mode' => ['required', Rule::in(array_keys(ManageTls::MODES))],
            'certificate' => ['nullable', 'required_if:mode,custom', 'string', 'max:65536'],
            'key' => ['nullable', 'required_if:mode,custom', 'string', 'max:16384'],
        ]);
        $title = __('HTTPS :domain', ['domain' => $s->domain]);

        return $this->background($s, 'site.tls', $title, 'tls', [$s, $data['mode'], $data['certificate'] ?? null, $data['key'] ?? null]);
    }

    /** A generated password is in this answer only; the panel does not keep it. */
    public function ssh(Request $request, int $site, ManageSsh $ssh): JsonResponse
    {
        $s = $this->operational($site);
        $data = $request->validate([
            'access' => ['required', Rule::enum(SshAccess::class)],
            'keys' => ['present', 'array', 'max:100'],
            'keys.*' => ['string', 'max:8192', 'regex:/^[a-z0-9@.-]+ [^\r\n\x00]+$/D'],
            'password_mode' => ['nullable', Rule::in(ManageSsh::PASSWORD_MODES)],
            'password' => ['nullable', 'required_if:password_mode,set', 'string', 'min:12', 'max:128', 'regex:/^[\x20-\x39\x3b-\x7e]+$/D'],
        ]);
        $mode = $data['password_mode'] ?? 'keep';
        $password = in_array($mode, ['generate', 'set'], true) || ($mode === 'keep' && $s->ssh_password);
        if ($data['access'] !== SshAccess::Off->value && $data['keys'] === [] && ! $password) {
            throw ValidationException::withMessages(['keys' => __('Zadejte veřejný klíč, nebo nastavte heslo.')]);
        }
        $generated = $ssh->handle($s, $data['access'], implode("\n", $data['keys']), $mode, $data['password'] ?? null);

        return response()->json(['data' => ['access' => $s->ssh_access->value, 'login' => $s->sshTarget(), 'port' => (int) config('panel.ssh_port', 22), 'password' => $generated]]);
    }

    /** Domains, redirects, protection and headers: what is not sent stays as it is. */
    public function edge(Request $request, int $site, ManageEdge $edge): JsonResponse
    {
        $s = $this->operational($site);
        foreach (['aliases', 'redirect_hosts'] as $field) {
            if (is_array($request->input($field))) {
                $request->merge([$field => array_map(fn ($d) => Domains::normalize(self::text($d)), $request->input($field))]);
            }
        }
        $data = $request->validate([
            'aliases' => ['sometimes', 'array', 'max:200'], 'aliases.*' => ['string', self::domainRule()],
            'redirect_hosts' => ['sometimes', 'array', 'max:200'], 'redirect_hosts.*' => ['string', self::domainRule()],
            'redirects' => ['sometimes', 'array', 'max:200'],
            'redirects.*.from' => ['required', 'string', 'regex:~^/[A-Za-z0-9._\~!$&\'()+,;=:@%/-]{0,200}(/\*)?$~D'],
            'redirects.*.to' => ['required', 'string', 'regex:~^(/[^\s"{}\\\\]{0,300}|https://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[^\s"{}\\\\]{0,300})?)$~D'],
            'redirects.*.code' => ['required', 'integer', 'in:301,302,307,308'],
            'auth_mode' => ['sometimes', 'in:off,site,path'],
            'auth_path' => ['nullable', 'required_if:auth_mode,path', 'string', self::PATH],
            'auth_user' => ['nullable', 'required_if:auth_mode,site,path', 'string', 'regex:/^[A-Za-z0-9._-]{1,32}$/D'],
            'auth_password' => ['nullable', 'string', 'min:8', 'max:128'],
            'allow_ips' => ['sometimes', 'array', 'max:200'],
            'allow_ips.*' => ['string', function (string $a, mixed $v, Closure $fail) {
                if (! ManageDatabaseServers::validAddress((string) $v)) {
                    $fail(__(':ip není IP adresa ani síť.', ['ip' => (string) $v]));
                }
            }],
            'allow_path' => ['nullable', 'string', self::PATH],
            'hsts' => ['sometimes', 'boolean'], 'security_headers' => ['sometimes', 'boolean'],
            'headers' => ['sometimes', 'array', 'max:50'],
            'headers.*.name' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{1,64}$/D'],
            'headers.*.value' => ['required', 'string', 'regex:/^[ !#-\[\]-z|~]{1,500}$/D'],
        ]);
        if (in_array($data['auth_mode'] ?? 'off', ['site', 'path'], true) && blank($data['auth_password'] ?? null) && blank($s->edge_settings['auth_user'] ?? null)) {
            throw ValidationException::withMessages(['auth_password' => __('Zadejte prosím heslo.')]);
        }
        $edge->set($s, $data + ManageEdge::formData($s));

        return $this->show($s->id);
    }

    /** php.ini values: the whole set, an absent one goes back to the default. */
    public function php(Request $request, int $site): JsonResponse
    {
        $s = $this->operational($site, 'site.php');
        if ($s->mode->isApp()) {
            throw new AgentException('conflict', __('Tento web neběží na PHP.'), 'panel');
        }
        // The names have dots, which validation would read as nesting.
        $sent = (array) $request->validate(['settings' => ['present', 'array']])['settings'];
        $size = ['string', 'regex:/^(-1|[0-9]{1,6}[KMGkmg]?)$/D'];
        $onOff = ['in:on,off'];
        $rules = ['memory_limit' => $size, 'upload_max_filesize' => $size, 'post_max_size' => $size,
            'max_execution_time' => ['integer', 'between:0,3600'], 'max_input_time' => ['integer', 'between:-1,3600'], 'max_input_vars' => ['integer', 'between:100,100000'],
            'session.gc_maxlifetime' => ['integer', 'between:60,2592000'], 'date.timezone' => ['timezone'],
            'display_errors' => $onOff, 'error_reporting' => ['in:production,all,errors'], 'allow_url_fopen' => $onOff, 'short_open_tag' => $onOff]
            + ($s->mode === SiteMode::Worker ? ['worker_threads' => ['integer', 'between:1,64'], 'max_requests' => ['integer', 'between:0,100000']] : []);
        $unknown = array_diff(array_keys($sent), array_keys($rules));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['settings' => __('Neznámé nastavení: :list', ['list' => implode(', ', $unknown)])]);
        }
        $flat = fn (array $a) => collect($a)->mapWithKeys(fn ($v, $k) => [str_replace('.', '__', $k) => $v])->all();
        validator($flat($sent), $flat(array_map(fn (array $r) => ['nullable', ...$r], $rules)))->validate();

        return $this->background($s, 'site.php', __('PHP nastavení :domain', ['domain' => $s->domain]), 'phpSettings', [$s, $sent]);
    }

    public function backupSchedule(Request $request, int $site, ManageSiteBackups $backups): JsonResponse
    {
        $data = $request->validate(['frequency' => ['required', Rule::in(array_keys(ManageSiteBackups::FREQUENCIES))],
            'keep' => ['required', 'integer', 'between:1,90'], 'databases' => ['required', 'boolean']]);
        $backups->schedule($this->operational($site), $data['frequency'], (int) $data['keep'], (bool) $data['databases']);

        return response()->json(['data' => ['frequency' => $data['frequency'], 'keep' => (int) $data['keep'], 'databases' => (bool) $data['databases']]]);
    }

    public function deploySettings(int $site, ManageDeploys $deploys): JsonResponse
    {
        $s = $this->find($site);

        return response()->json(['data' => self::deployConfig($s, $deploys->history($s)['config'] ?? [])]);
    }

    public function updateDeploySettings(Request $request, int $site, ManageDeploys $deploys): JsonResponse
    {
        $s = $this->operational($site);
        $data = $request->validate([
            'repo' => ['nullable', 'string', 'max:500', 'regex:~^(https://[A-Za-z0-9.-]+(:\d{1,5})?/[A-Za-z0-9._\~/-]+|git@[A-Za-z0-9.-]+:[A-Za-z0-9._\~/-]+|ssh://git@[A-Za-z0-9.-]+(:\d{1,5})?/[A-Za-z0-9._\~/-]+)$~D'],
            'branch' => ['sometimes', 'required', 'string', 'regex:~^[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$~D'],
            'keep' => ['sometimes', 'integer', 'between:2,10'],
            'commands' => ['sometimes', 'array', 'max:50'], 'commands.*' => ['string', 'max:500', 'not_regex:/[\r\n\x00]/'],
        ] + array_fill_keys(['migrate', 'assets', 'maintenance', 'auto_rollback', 'env_from_deploy', 'extensions_auto', 'no_package_cache', 'app_version', 'rollback_on_regression'], ['sometimes', 'boolean']));
        $config = $data + self::deployConfig($s, $deploys->history($s)['config'] ?? []);
        $deploys->configure($s, $config);
        $s->update(['rollback_on_regression' => (bool) $config['rollback_on_regression']]);

        return $this->deploySettings($s->id, $deploys);
    }

    /** The public half of the site's deploy key (made when it has none), for the repository. */
    public function deployKey(int $site, ManageDeploys $deploys): JsonResponse
    {
        return response()->json(['data' => ['public_key' => $deploys->publicKey($this->operational($site))]]);
    }

    /** What the site needs in DNS, and what is there. */
    public function dns(int $site, ManageSiteDns $dns): JsonResponse
    {
        $out = $dns->status($this->find($site));

        return response()->json(['data' => ['zone_id' => $out['zone']?->id, 'domain' => $out['domain'], 'error' => $out['error'] ?? null,
            'records' => array_map(fn (array $r) => ['name' => $r['name'], 'type' => $r['type'], 'ttl' => $r['ttl'], 'values' => $r['records'], 'note' => $r['note'],
                'in_zone' => $r['in_zone'], 'public' => $r['public']], $out['records'])]]);
    }

    /** Adds what the panel's zone lacks; what is there is never changed. */
    public function fillDns(int $site): JsonResponse
    {
        $s = $this->operational($site, 'dns.fill');
        if (ManageSiteDns::zoneFor($s->domain) === null) {
            throw new AgentException('conflict', __('Doménu žádná zóna v panelu nepokrývá.'), 'panel');
        }

        return $this->started(AgentTasks::queue('dns.fill', ['title' => __('Doplnění DNS :domain', ['domain' => $s->domain]), 'done' => __('DNS doplněno')],
            ManageSiteDns::class, 'fillQueued', [$s], $s));
    }

    /** Its files, databases, zones and mail go with it: in the background. */
    public function assign(Request $request, int $site): JsonResponse
    {
        $s = $this->operational($site, 'site.assign');
        $data = $request->validate(['client_id' => ['present', 'nullable', 'integer']]);
        $client = $data['client_id'] === null ? null : Client::query()->findOrFail($data['client_id']);

        return $this->started(AgentTasks::queue('site.assign', [
            'title' => __('Přesun webu :domain', ['domain' => $s->domain]),
            'done' => __('Vlastník webu :domain změněn', ['domain' => $s->domain]),
            'body' => $client ? __('Web teď patří klientovi :name.', ['name' => $client->name]) : __('Web teď patří správci.'),
        ], ManageClients::class, 'assignSite', [$s, $client], $s));
    }

    /** @param  array<string, mixed>  $c */
    private static function deployConfig(Site $site, array $c): array
    {
        return ['repo' => (string) ($c['repo'] ?? ''), 'branch' => ($c['branch'] ?? '') ?: 'main', 'migrate' => (bool) ($c['migrate'] ?? true), 'assets' => (bool) ($c['assets'] ?? true),
            'maintenance' => (bool) ($c['maintenance'] ?? false), 'auto_rollback' => (bool) ($c['auto_rollback'] ?? true), 'keep' => (int) ($c['keep'] ?? 5),
            'commands' => array_values($c['commands'] ?? []), 'env_from_deploy' => (bool) ($c['env_from_deploy'] ?? false), 'extensions_auto' => ! ($c['manual_extensions'] ?? false),
            'no_package_cache' => (bool) ($c['no_package_cache'] ?? false), 'app_version' => (bool) ($c['app_version'] ?? false), 'rollback_on_regression' => (bool) $site->rollback_on_regression];
    }

    /** @param  list<mixed>  $arguments */
    private function background(Site $site, string $op, string $title, string $method, array $arguments): JsonResponse
    {
        return $this->started(AgentTasks::queue($op, ['title' => $title, 'done' => $title.' – '.__('hotovo')], SiteTasks::class, $method, $arguments, $site));
    }

    /**
     * @param  array<string, string>  $options
     * @return list<array{id: string, label: string}>
     */
    private static function labelled(array $options): array
    {
        return collect($options)->map(fn (string $label, string $id) => ['id' => $id, 'label' => $label])->values()->all();
    }

    private static function domainRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (! is_string($value) || ! Domains::isValid($value)) {
                $fail(__('Neplatná doména.'));
            }
        };
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
