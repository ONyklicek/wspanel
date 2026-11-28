<?php

namespace App\Livewire\Sites;

use App\Actions\Sites\BrowseKeyValue;
use App\Actions\Sites\ManageFiles;
use App\Livewire\Sites\Concerns\IsSiteTab;
use App\Models\AgentTask;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\KeyValueCommands;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Resources\SiteResource;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Url;
use NyonCode\WireCore\Infolists\Infolist;
use NyonCode\WireForms\Components\FileUpload;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\Textarea;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Resources\Pages\ViewPage;
use RuntimeException;

/**
 * The site's own Valkey or Redis, inside (a tab of the site): its keys, an
 * overview of the server live, where the memory goes, the slow log, a
 * command line, and export and import. Every call goes through the agent,
 * to this site's server only.
 */
class SiteKeyValue extends ViewPage
{
    use IsSiteTab;

    protected static ?string $resource = SiteResource::class;

    public const TABS = ['keys', 'overview', 'analysis', 'slowlog', 'console', 'data'];

    #[Url(except: 'keys')]
    public string $tab = 'keys';

    #[Url(except: 0)]
    public int $db = 0;

    /** The console's command line. */
    public string $line = '';

    /** @var list<array{db: int, line: string, output: string, error: bool, ms: int}> what the console ran, newest last */
    public array $history = [];

    /** @var list<array{t: int, ops: int, mem: int, hit: float|null}> the overview's samples, a minute or so */
    public array $samples = [];

    public function mount(mixed $record = null): void
    {
        parent::mount($record);
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'keys';
        }
        $this->db = max(0, min(15, $this->db));
    }

    protected function tabLabel(): string
    {
        return $this->serverLabel();
    }

    public function site(): Site
    {
        /** @var Site */
        return $this->nativeRecord();
    }

    private function browse(): BrowseKeyValue
    {
        return app(BrowseKeyValue::class);
    }

    public function enabled(): bool
    {
        return $this->site()->valkey !== null;
    }

    public function serverLabel(): string
    {
        return self::keyValueLabel($this->site());
    }

    public function show(string $tab): void
    {
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    public function useDb(int|string $db): void
    {
        $this->db = max(0, min(15, (int) $db));
    }

    // --- overview ---

    /**
     * The server's INFO, or the error why there is none.
     *
     * @return array<string, mixed>
     */
    public function info(): array
    {
        if (! $this->enabled()) {
            return [];
        }
        try {
            return $this->browse()->info($this->site());
        } catch (AgentException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /** One sample for the live graphs (the overview polls it). */
    public function sample(): void
    {
        $info = $this->info();
        if (isset($info['error']) || $info === []) {
            return;
        }
        $stats = $info['info']['stats'] ?? [];
        $hits = (int) ($stats['keyspace_hits'] ?? 0);
        $misses = (int) ($stats['keyspace_misses'] ?? 0);
        $this->samples[] = [
            't' => time(),
            'ops' => (int) ($stats['instantaneous_ops_per_sec'] ?? 0),
            'mem' => (int) ($info['info']['memory']['used_memory'] ?? 0),
            'hit' => $hits + $misses > 0 ? round($hits * 100 / ($hits + $misses), 1) : null,
        ];
        $this->samples = array_slice($this->samples, -60);
    }

    /**
     * An SVG polyline through the samples of one series (0..100 high).
     *
     * @return array{points: string, max: int|float}
     */
    public function sparkline(string $series): array
    {
        $values = array_map(fn ($s) => (float) ($s[$series] ?? 0), $this->samples);
        if (count($values) < 2) {
            return ['points' => '', 'max' => $values[0] ?? 0];
        }
        $max = max(max($values), 1);
        $step = 300 / (count($values) - 1);
        $points = [];
        foreach ($values as $i => $v) {
            $points[] = round($i * $step, 1).','.round(60 - $v / $max * 56, 1);
        }

        return ['points' => implode(' ', $points), 'max' => $max];
    }

    // --- analysis ---

    public function analyze(): void
    {
        try {
            $this->browse()->analyze($this->site());
        } catch (AgentException $e) {
            Toast::error(__('Analýzu se nepodařilo spustit'), $e->getMessage());
        }
    }

    /** @return array<string, mixed>|null */
    public function analysis(): ?array
    {
        return BrowseKeyValue::lastResult($this->site(), 'kv.analyze');
    }

    public function analyzing(): bool
    {
        return BrowseKeyValue::running($this->site(), 'kv.analyze');
    }

    /** Opens a key from the analysis in the browser. */
    public function openKey(int $db, string $id): void
    {
        $this->redirect(SiteResource::url('valkey', $this->site(), parameters: ['db' => $db, 'key' => $id]), navigate: true);
    }

    /** Lists a namespace from the analysis in the browser. */
    public function openPrefix(string $prefix): void
    {
        $this->redirect(SiteResource::url('valkey', $this->site(), parameters: ['db' => $this->db, 'q' => $prefix]), navigate: true);
    }

    protected function agentTaskFinished(AgentTask $task): void
    {
        if (in_array($task->op, ['kv.bulk', 'kv.import'], true)) {
            $this->dispatch('kv-changed')->to(KeyBrowser::class);
        }
    }

    // --- slow log ---

    /** @return array{entries: list<array<string, mixed>>, slower_than_us: int, error?: string} */
    public function slowlog(): array
    {
        try {
            return $this->browse()->slowlog($this->site());
        } catch (AgentException $e) {
            return ['entries' => [], 'slower_than_us' => 0, 'error' => $e->getMessage()];
        }
    }

    public function resetSlowlog(): void
    {
        try {
            $this->browse()->slowlog($this->site(), reset: true);
            Toast::success(__('Pomalý log vyprázdněn'));
        } catch (AgentException $e) {
            Toast::error(__('Pomalý log se nepodařilo vyprázdnit'), $e->getMessage());
        }
    }

    // --- console ---

    public function run(): void
    {
        $this->validate(['line' => ['required', 'string', 'max:65536']], [], ['line' => __('příkaz')]);
        $line = trim($this->line);
        if (in_array(strtolower($line), ['clear', 'cls'], true)) {
            [$this->history, $this->line] = [[], ''];

            return;
        }
        try {
            $out = $this->browse()->exec($this->site(), $this->db, $line);
        } catch (AgentException $e) {
            $out = ['output' => '(error) '.$e->getMessage(), 'error' => true, 'ms' => 0];
        }
        // What the page carries is bounded: a long reply is cut in the transcript (export or GETRANGE give all of it).
        $output = mb_strlen($out['output']) > 65536 ? mb_substr($out['output'], 0, 65536)."\n… ".__('(zkráceno)') : $out['output'];
        $this->history[] = ['db' => $this->db, 'line' => $line, 'output' => $output, 'error' => $out['error'], 'ms' => $out['ms']];
        $this->history = array_slice($this->history, -50);
        $this->line = '';
        $this->dispatch('kv-console-ran', lines: array_column($this->history, 'line'));
    }

    public function clearConsole(): void
    {
        $this->history = [];
    }

    // --- export, import, bulk, a new key ---

    /** @return list<array{name: string, path: string, size: int, mtime: int}> */
    public function exports(): array
    {
        return $this->browse()->exports($this->site());
    }

    /** @return array<string, string> the files of valkey-export, for the import */
    public function exportOptions(): array
    {
        return collect($this->exports())->mapWithKeys(fn (array $f) => [$f['name'] => $f['name'].' ('.BrowseKeyValue::bytes($f['size']).')'])->all();
    }

    /** @return array<string, string> the other sites with their own Valkey or Redis */
    public function siteOptions(): array
    {
        return Site::query()->whereNotNull('valkey')->whereKeyNot($this->site()->getKey())->orderBy('domain')->pluck('domain', 'domain')->all();
    }

    public function deleteExport(string $name): void
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name)) {
            return;
        }
        try {
            app(ManageFiles::class)->delete($this->site(), 'valkey-export/'.$name);
            Toast::success(__('Export smazán'));
        } catch (AgentException $e) {
            Toast::error(__('Export se nepodařilo smazat'), $e->getMessage());
        }
    }

    /** @return array<int|string, string> */
    private static function dbOptions(bool $all): array
    {
        $out = $all ? ['-1' => __('všechny databáze')] : [];
        foreach (range(0, 15) as $i) {
            $out[(string) $i] = 'db '.$i;
        }

        return $out;
    }

    protected function headerActions(): array
    {
        if (! $this->enabled()) {
            return [];
        }
        $types = BrowseKeyValue::TYPES;
        if (($this->site()->valkey['server'] ?? 'valkey') !== 'redis') {
            unset($types['ReJSON-RL']); // Redis 8's JSON module only
        }

        return [
            Action::make('kvNewKey')->label(__('Nový klíč'))->icon('outline:plus')
                ->modalHeading(fn () => __('Nový klíč v db :db', ['db' => $this->db]))
                ->form([
                    TextInput::make('name')->label(__('Název'))->required()->maxLength(65536)->placeholder('app:settings'),
                    Select::make('type')->label(__('Typ'))->options($types)->default('string')->required()->live(),
                    TextInput::make('field')->label(__('Pole'))->visibleWhen('type', 'hash')->requiredIf('type', 'hash'),
                    TextInput::make('score')->label(__('Skóre'))->default('0')->numeric()->visibleWhen('type', 'zset')->requiredIf('type', 'zset'),
                    Textarea::make('value')->label(fn ($get) => match ($get('type')) {
                        'stream' => __('Pole záznamu (pole=hodnota, jedno na řádek)'),
                        'set', 'zset' => __('Prvek'),
                        'ReJSON-RL' => __('Dokument JSON'),
                        default => __('Hodnota'),
                    })->rows(6)->required(fn ($get) => $get('type') === 'stream'),
                    TextInput::make('ttl')->label(__('Vyprší za (sekund)'))->numeric()->minValue(1)->helperText(__('Prázdné: nevyprší.')),
                ])
                ->modalSubmitActionLabel(__('Vytvořit'))
                ->action(function (array $data) {
                    $id = BrowseKeyValue::id((string) $data['name']);
                    $params = ['type' => $data['type'], 'value' => (string) ($data['value'] ?? ''), 'field' => (string) ($data['field'] ?? ''),
                        'score' => (string) ($data['score'] ?? '0'), 'ttl_ms' => ((int) ($data['ttl'] ?? 0)) * 1000];
                    if ($data['type'] === 'stream') {
                        $params['fields'] = collect(preg_split('/\R/', (string) $data['value']))->map(fn ($l) => explode('=', $l, 2))
                            ->filter(fn ($p) => trim($p[0]) !== '')->map(fn ($p) => ['field' => trim($p[0]), 'value' => $p[1] ?? ''])->values()->all();
                    }
                    try {
                        $this->browse()->edit($this->site(), $this->db, $id, 'create', $params);
                    } catch (AgentException $e) {
                        Toast::error(__('Klíč se nepodařilo vytvořit'), $e->getMessage());

                        return;
                    }
                    Toast::success(__('Klíč vytvořen'));
                    $this->tab = 'keys';
                    $this->dispatch('kv-changed', id: $id)->to(KeyBrowser::class);
                }),
            Action::make('kvBulk')->label(__('Hromadná akce'))->icon('outline:queue-list')->color('gray')
                ->modalDescription(__('Projde všechny klíče odpovídající vzoru (SCAN, server tím nezablokuje) na pozadí.'))
                ->form([
                    Select::make('db')->label(__('Databáze'))->options(self::dbOptions(false))->default((string) $this->db)->required(),
                    TextInput::make('match')->label(__('Vzor'))->required()->maxLength(1024)->placeholder('cache:*')->helperText(__('* pro všechny klíče.')),
                    Select::make('type')->label(__('Jen typ'))->options($types)->placeholder(__('všechny typy')),
                    Radio::make('action')->label(__('Akce'))->options([
                        'delete' => __('Smazat'), 'expire' => __('Nastavit expiraci'), 'persist' => __('Zrušit expiraci'),
                    ])->default('delete')->required()->live(),
                    TextInput::make('ttl')->label(__('Vyprší za (sekund)'))->numeric()->minValue(1)->visibleWhen('action', 'expire')->requiredIf('action', 'expire'),
                    Toggle::make('confirm')->label(__('Rozumím, že změna se týká všech odpovídajících klíčů a nejde vrátit'))->rules(['accepted']),
                ])
                ->modalSubmitActionLabel(__('Spustit'))
                ->action(function (array $data) {
                    try {
                        $this->browse()->bulk($this->site(), (int) $data['db'], (string) $data['match'], ($data['type'] ?? '') ?: null, (string) $data['action'],
                            $data['action'] === 'expire' ? ((int) $data['ttl']) * 1000 : null);
                    } catch (AgentException $e) {
                        Toast::error(__('Hromadnou akci se nepodařilo spustit'), $e->getMessage());
                    }
                }),
            Action::make('kvExport')->label(__('Export'))->icon('outline:arrow-down-tray')->color('gray')
                ->modalDescription(__('Uloží se do složky valkey-export v domově webu; stáhnete ho v záložce Export a import nebo přes SFTP.'))
                ->form([
                    Radio::make('format')->label(__('Formát'))->options([
                        'json' => __('JSON Lines: pro migraci, načte se do Valkey i Redisu jakékoli verze'),
                        'rdb' => __('Snímek RDB: celý server přesně, jako záloha'),
                    ])->default('json')->required()->live(),
                    Select::make('db')->label(__('Databáze'))->options(self::dbOptions(true))->default('-1')->visibleWhen('format', 'json'),
                    TextInput::make('match')->label(__('Vzor'))->default('*')->maxLength(1024)->visibleWhen('format', 'json'),
                    Select::make('type')->label(__('Jen typ'))->options($types)->placeholder(__('všechny typy'))->visibleWhen('format', 'json'),
                    Toggle::make('compress')->label(__('Komprimovat (gzip)'))->default(true)->visibleWhen('format', 'json')
                        ->helperText(__('Soubor bývá desetkrát menší; import ho pozná sám.')),
                ])
                ->modalSubmitActionLabel(__('Exportovat'))
                ->action(function (array $data) {
                    try {
                        $this->browse()->export($this->site(), (int) ($data['db'] ?? -1), ($data['match'] ?? '') ?: null, ($data['type'] ?? '') ?: null, (string) $data['format'], (bool) ($data['compress'] ?? false));
                    } catch (AgentException $e) {
                        Toast::error(__('Export se nepodařilo spustit'), $e->getMessage());
                    }
                }),
            Action::make('kvImport')->label(__('Import'))->icon('outline:arrow-up-tray')->color('gray')
                ->modalDescription(__('Export z panelu (.jsonl, .jsonl.gz), snímek RDB (dump.rdb z jiného serveru, Valkey i Redis) nebo soubor příkazů, jeden na řádek. Druh souboru se pozná sám; příkazy správy serveru se přeskočí.'))
                ->form([
                    Radio::make('source')->label(__('Soubor'))->options([
                        'upload' => __('Nahrát (do 512 MB)'),
                        'home' => __('Ze složky valkey-export webu (větší soubory nahrajte přes SFTP)'),
                    ])->default('upload')->required()->live(),
                    Select::make('db')->label(__('Do databáze'))->options(self::dbOptions(true))->default('-1')
                        ->helperText(__('Všechny databáze: každý klíč jde do té, ze které pochází; soubor příkazů začíná v db 0 (SELECT v něm platí).')),
                    Radio::make('mode')->label(__('Existující klíče'))->options(['replace' => __('Přepsat'), 'skip' => __('Ponechat (klíč ze souboru se přeskočí)')])->default('replace')->required(),
                    Select::make('path')->label(__('Soubor ve složce valkey-export'))->options(fn () => $this->exportOptions())
                        ->visibleWhen('source', 'home')->requiredIf('source', 'home'),
                    FileUpload::make('file')->label(__('Soubor'))->maxSize(524288)->visibleWhen('source', 'upload')->requiredIf('source', 'upload')
                        ->storeFileUsing(function ($file, $get) {
                            try {
                                $this->browse()->import($this->site(), $file->getRealPath(), (int) $get('db'), (string) $get('mode'));
                            } catch (AgentException|RuntimeException $e) {
                                Toast::error(__('Import se nepodařilo spustit'), $e->getMessage());
                            }

                            return (string) $file->getClientOriginalName();
                        }),
                ])
                ->modalSubmitActionLabel(__('Importovat'))
                ->action(function (array $data) {
                    if (($data['source'] ?? 'upload') !== 'home') {
                        return; // the upload started it
                    }
                    try {
                        $this->browse()->importFromHome($this->site(), (string) $data['path'], (int) $data['db'], (string) $data['mode']);
                    } catch (AgentException $e) {
                        Toast::error(__('Import se nepodařilo spustit'), $e->getMessage());
                    }
                }),
            Action::make('kvMigrate')->label(__('Migrace'))->icon('outline:arrows-right-left')->color('gray')
                ->modalDescription(__('Přenese klíče z jiného webu tohoto serveru nebo z jiného serveru (starý hosting, spravovaný Redis) klíč po klíči, s typy a expiracemi; mezi Valkey a Redisem jakékoli verze. Zdroj se jen čte.'))
                ->form([
                    Radio::make('source')->label(__('Odkud'))->options([
                        'site' => __('Jiný web na tomto serveru'),
                        'server' => __('Jiný server'),
                    ])->default('server')->required()->live(),
                    Select::make('from')->label(__('Web'))->options(fn () => $this->siteOptions())
                        ->visibleWhen('source', 'site')->requiredIf('source', 'site'),
                    TextInput::make('host')->label(__('Adresa serveru'))->placeholder('redis.stary-hosting.cz')->maxLength(253)
                        ->visibleWhen('source', 'server')->requiredIf('source', 'server'),
                    TextInput::make('port')->label(__('Port'))->numeric()->minValue(1)->maxValue(65535)->default(6379)->visibleWhen('source', 'server'),
                    TextInput::make('user')->label(__('Uživatel (ACL)'))->maxLength(128)->placeholder(__('výchozí'))->visibleWhen('source', 'server'),
                    TextInput::make('password')->label(__('Heslo'))->password()->revealable()->maxLength(512)->visibleWhen('source', 'server'),
                    Toggle::make('tls')->label(__('Šifrované spojení (TLS)'))->visibleWhen('source', 'server')->live(),
                    Toggle::make('insecure')->label(__('Neověřovat certifikát (vlastní podpis)'))->visibleWhen('tls', true),
                    Select::make('db')->label(__('Databáze'))->options(self::dbOptions(true))->default('-1')
                        ->helperText(__('Klíče jdou do databáze se stejným číslem.')),
                    TextInput::make('match')->label(__('Vzor'))->default('*')->maxLength(1024),
                    Radio::make('mode')->label(__('Existující klíče'))->options(['replace' => __('Přepsat'), 'skip' => __('Ponechat')])->default('replace')->required(),
                ])
                ->modalSubmitActionLabel(__('Spustit migraci'))
                ->action(function (array $data) {
                    $source = ($data['source'] ?? '') === 'site'
                        ? ['from' => (string) $data['from']]
                        : ['host' => trim((string) $data['host']), 'port' => (int) ($data['port'] ?: 6379), 'user' => (string) ($data['user'] ?? ''),
                            'password' => (string) ($data['password'] ?? ''), 'tls' => (bool) ($data['tls'] ?? false), 'insecure' => (bool) ($data['insecure'] ?? false)];
                    try {
                        $this->browse()->migrate($this->site(), $source, (int) $data['db'], ($data['match'] ?? '') ?: null, (string) $data['mode']);
                    } catch (AgentException $e) {
                        Toast::error(__('Migraci se nepodařilo spustit'), $e->getMessage());
                    }
                }),
        ];
    }

    /** @return array<string, string> hints of the console: command => arguments */
    public function hints(): array
    {
        return KeyValueCommands::HINTS;
    }

    public function infolist(): Infolist
    {
        return Infolist::make()->schema([]);
    }

    public function render(): View
    {
        return view('livewire.sites.key-value', [
            'title' => $this->getTitle(),
            'breadcrumbs' => $this->breadcrumbs(),
            'headerActions' => $this->renderedHeaderActions(),
            'subNavigation' => $this->subNavigation($this->nativeRecord()),
            'site' => $this->site(),
        ]);
    }
}
