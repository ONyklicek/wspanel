<?php

namespace App\Livewire\Sites;

use App\Actions\Server\ManageOffsite;
use App\Actions\Sites\ManageSiteBackups;
use App\Actions\Sites\TestRestores;
use App\Livewire\Concerns\StaysCurrent;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\Lang;
use App\Support\RunningTasks;
use App\Support\ServerTime;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Actions\HeaderAction;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use Livewire\Attributes\On;
use Livewire\Component;
use NyonCode\WireForms\Components\Select;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WireTable\Columns\BadgeColumn;
use NyonCode\WireTable\Columns\TextColumn;
use NyonCode\WireTable\Concerns\WithTable;
use NyonCode\WireTable\Data\CollectionDataSource;
use NyonCode\WireTable\Table;

/** The site's whole backups: list, back up now, restore, schedule. */
class BackupList extends Component
{
    use StaysCurrent;
    use WithTable;

    public int $site;

    public ?string $error = null;

    /** Off-site copies are on (the agent answered the listing). */
    public bool $offsite = false;

    /** Why the off-site copies could not be listed, if they could not. */
    public ?string $offsiteError = null;

    /** There is one to try (not only those made before a restore). */
    public bool $hasBackup = false;

    /** How many storages the copies go to (one or two). */
    public int $storages = 1;

    /** @var array{frequency: string, keep: int, databases: bool} */
    public array $schedule = ['frequency' => 'off', 'keep' => 7, 'databases' => true];

    /** A backup, restore or transfer ended (here or elsewhere): drawn again with the result. */
    #[On('agent-task-finished')]
    public function agentTaskEnded(): void {}

    public function getSite(): Site
    {
        return Site::findOrFail($this->site);
    }

    private function backups(): ManageSiteBackups
    {
        return app(ManageSiteBackups::class);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        try {
            $this->error = null;
            $out = $this->backups()->list($this->getSite());
        } catch (AgentException $e) {
            $this->error = $e->getMessage();

            return [];
        }
        $this->schedule = $out['schedule'];
        $this->hasBackup = collect($out['backups'])->contains('pre_restore', false);
        $copies = $this->copies();

        $rows = array_map(fn (array $b) => [
            'id' => $b['file'],
            'file' => $b['file'],
            'created' => $b['created']->getTimestamp(),
            'created_label' => $b['created']->format('j. n. Y H:i'),
            'kind' => $b['pre_restore'] ? __('Před obnovou') : __('Záloha'),
            'size_label' => Number::fileSize($b['size'], 1),
            'local' => true,
            'offsite_label' => $b['pre_restore'] ? '—' : $this->copyLabel($copies[$b['file']]['stores'] ?? []),
            'copied' => isset($copies[$b['file']]),
        ], $out['backups']);

        // Copies whose local backup is gone (pruned, or a new server).
        $local = array_column($rows, 'file');
        foreach ($copies as $file => $copy) {
            if (in_array($file, $local, true)) {
                continue;
            }
            $created = preg_match('/-(\d{8}T\d{6}Z)\.tar\.gz$/', $file, $m)
                ? Carbon::createFromFormat('Ymd\THis\Z', $m[1], 'UTC')->timezone(ServerTime::zone())
                : $copy['modified'];
            $rows[] = [
                'id' => $file,
                'file' => $file,
                'created' => $created->getTimestamp(),
                'created_label' => $created->format('j. n. Y H:i'),
                'kind' => __('Jen v úložišti'),
                'size_label' => Number::fileSize($copy['size'], 1),
                'local' => false,
                'offsite_label' => $this->copyLabel($copy['stores']),
                'copied' => true,
            ];
        }
        usort($rows, fn ($a, $b) => $b['created'] <=> $a['created']);

        return $rows;
    }

    /** @return array<string, array{size: int, modified: Carbon, stores: list<string>}> */
    private function copies(): array
    {
        $this->offsite = false;
        $this->offsiteError = null;
        try {
            $out = app(ManageOffsite::class)->siteCopies($this->getSite());
            $this->offsite = true;
            $this->offsiteError = $out['error'];
            $this->storages = $out['storages'];

            return $out['copies'];
        } catch (AgentException $e) {
            if ($e->errorCode !== 'conflict') { // conflict = not set up
                $this->offsite = true;
                $this->offsiteError = $e->getMessage();
            }

            return [];
        }
    }

    /**
     * In all the storages, in none, or in which one of the two.
     *
     * @param  list<string>  $stores  types
     */
    private function copyLabel(array $stores): string
    {
        return match (true) {
            $stores === [] => 'ne',
            count($stores) >= $this->storages => 'ano',
            $stores === ['local'] => __('jen místní disk'),
            default => __('jen mimo server'),
        };
    }

    /** @return array{ok: bool, text: string}|null */
    public function restoreTest(): ?array
    {
        return TestRestores::last($this->getSite());
    }

    private function attempt(string $failure, callable $fn): void
    {
        try {
            $fn();
        } catch (AgentException $e) {
            Toast::error($failure, $e->getMessage());
        }
        if (method_exists($this, 'invalidateTable')) {
            $this->invalidateTable();
        }
    }

    public function scheduleLabel(): string
    {
        if ($this->schedule['frequency'] === 'off') {
            return __('Automatické zálohy jsou vypnuté.');
        }

        return sprintf(__('Automaticky %s (kolem 2:30), uchovává se %d posledních%s.'),
            $this->schedule['frequency'] === 'daily' ? __('každý den') : __('každou neděli'),
            $this->schedule['keep'],
            $this->schedule['databases'] ? __(', včetně databází') : __(', bez databází'));
    }

    public function table(Table $table): Table
    {
        $site = $this->getSite();
        $hasDatabases = $site->databases()->exists();

        return $table
            ->stackedOnMobile()
            ->dataSource(new CollectionDataSource($this->rows()))
            ->columns([
                TextColumn::make('created_label')->label(__('Vytvořeno'))->weight('medium')
                    ->description(fn ($record) => $record->file),
                BadgeColumn::make('kind')->label(__('Druh'))->colors([__('Záloha') => 'success', __('Před obnovou') => 'warning', __('Jen v úložišti') => 'info']),
                TextColumn::make('size_label')->label(__('Velikost')),
                BadgeColumn::make('offsite_label')->label(__('V úložišti'))->colors(['ano' => 'success', 'ne' => 'gray', '—' => 'gray', __('jen místní disk') => 'warning', __('jen mimo server') => 'warning'])
                    ->visible($this->offsite),
            ])
            ->actions([
                Action::make('download')->label(__('Stáhnout'))->icon('outline:arrow-down-tray')->color('gray')->hiddenLabel()->tooltip(__('Stáhnout'))
                    ->visible(fn ($record) => (bool) $record->local)
                    ->url(fn ($record) => route('site-backups.download', [$this->site, $record->file]), true),
                Action::make('fetch')->busyWhile(fn () => RunningTasks::has('offsite.fetch', $this->getSite()))->label(__('Stáhnout na server'))->icon('outline:cloud-arrow-down')->color('info')
                    ->visible(fn ($record) => ! $record->local)
                    ->modalHeading(fn ($record) => __('Stáhnout zálohu z ').$record->created_label.' na server?')
                    ->modalDescription(__('Záloha se stáhne z úložiště vedle ostatních záloh webu; pak ji můžete obnovit nebo stáhnout. Přijme se jen kopie s platným podpisem tohoto serveru.'))
                    ->form([
                        Toggle::make('unverified')->label(__('Přijmout i kopii bez platného podpisu'))
                            ->helperText(__('Jen pro zálohy jiného serveru, jehož klíč nemáte. Kopii bez podpisu mohl kdokoli s přístupem k úložišti podvrhnout nebo změnit – obnovte ji, jen když jí věříte.')),
                    ])
                    ->modalSubmitActionLabel(__('Stáhnout'))
                    ->action(fn ($record, array $data) => $this->attempt(__('Stažení na server selhalo'), function () use ($record, $data) {
                        app(ManageOffsite::class)->fetchSiteBackup($this->getSite(), $record->file, (bool) ($data['unverified'] ?? false));
                    })),
                Action::make('upload')->busyWhile(fn () => RunningTasks::has('offsite.upload', $this->getSite()))->label(__('Nahrát do úložiště'))->icon('outline:cloud-arrow-up')->color('gray')->hiddenLabel()->tooltip(__('Nahrát do úložiště'))
                    ->visible(fn ($record) => $this->offsite && $this->offsiteError === null && $record->local && ! in_array($record->offsite_label, ['ano', '—'], true))
                    ->action(fn ($record) => $this->attempt(__('Nahrání do úložiště selhalo'), function () use ($record) {
                        app(ManageOffsite::class)->uploadSiteBackup($this->getSite(), $record->file);
                    })),
                Action::make('restore')->busyWhile(fn () => RunningTasks::has('site.restore', $this->getSite()))->label(__('Obnovit ze zálohy'))->icon('outline:arrow-uturn-left')->color('warning')
                    ->visible(fn ($record) => (bool) $record->local)
                    ->modalHeading(fn ($record) => __('Obnovit zálohu z ').$record->created_label.'?')
                    ->modalDescription(__('Před obnovou se uloží záloha současného stavu. Soubory se obnoví jako nový release (dosavadní zůstane k návratu přes Deploy), současná složka shared se ponechá vedle jako shared.before-restore-…. Databáze se přepíšou obsahem zálohy.'))
                    ->form([
                        Toggle::make('files')->label(__('Obnovit soubory (release a shared)'))->default(true),
                        Toggle::make('databases')->label(__('Obnovit databáze'))->default($hasDatabases),
                        TextInput::make('confirm')->label(__('Pro potvrzení napište doménu webu'))->placeholder($site->domain)->required()
                            ->rules([function (string $attribute, mixed $value, \Closure $fail) use ($site) {
                                if ($value !== $site->domain) {
                                    $fail(__('Napište přesně ').$site->domain.'.');
                                }
                            }]),
                    ])
                    ->modalSubmitActionLabel(__('Obnovit ze zálohy'))
                    ->action(fn ($record, array $data) => $this->attempt(__('Obnova selhala'), function () use ($record, $data) {
                        if (! $data['files'] && ! $data['databases']) {
                            Toast::warning(__('Nic k obnovení'), __('Zvolte soubory, databáze nebo obojí.'));

                            return;
                        }
                        $this->backups()->restore($this->getSite(), $record->file, (bool) $data['files'], (bool) $data['databases']);
                    })),
                Action::make('delete')->label(__('Smazat'))->icon('outline:trash')->color('danger')->hiddenLabel()->tooltip(__('Smazat'))
                    ->visible(fn ($record) => (bool) $record->local)
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => __('Smazat zálohu z ').$record->created_label.'?')
                    ->modalDescription(fn ($record) => $record->copied ? __('Smaže se jen místní záloha; kopie v úložišti zůstane.') : __('Nejde to vrátit.'))
                    ->action(fn ($record) => $this->attempt(__('Smazání selhalo'), function () use ($record) {
                        $this->backups()->delete($this->getSite(), $record->file);
                        Toast::success(__('Záloha smazána'));
                    })),
            ])
            ->headerActions([
                HeaderAction::make('backupNow')->busyWhile(fn () => RunningTasks::has('site.backup', $this->getSite()))->label(__('Zálohovat nyní'))->icon('outline:archive-box-arrow-down')
                    ->modalHeading(__('Zálohovat web'))
                    ->modalDescription(__('Zabalí aktuální release, složku shared a databáze webu. U velkého webu to může chvíli trvat.'))
                    ->form([
                        Toggle::make('databases')->label(__('Včetně databází webu'))->default($hasDatabases)->disabled(! $hasDatabases)
                            ->helperText($hasDatabases ? implode(', ', $site->databases()->orderBy('name')->pluck('name')->all()) : __('Web nemá žádnou databázi.')),
                    ])
                    ->modalSubmitActionLabel(__('Zálohovat'))
                    ->action(fn (array $data) => $this->attempt(__('Záloha selhala'), function () use ($data) {
                        $this->backups()->backupNow($this->getSite(), (bool) ($data['databases'] ?? false));
                    })),
                HeaderAction::make('testRestore')->busyWhile(fn () => RunningTasks::has(TestRestores::OP, $this->getSite()))->label(__('Vyzkoušet obnovu'))->icon('outline:check-badge')->color('gray')
                    ->visible(fn () => $this->hasBackup)
                    ->requiresConfirmation()
                    ->modalHeading(__('Vyzkoušet obnovu z nejnovější zálohy?'))
                    ->modalDescription(__('Záloha se obnoví vedle webu: soubory do dočasné složky, databáze do dočasných databází. Po kontrole se vše smaže. Web běží dál beze změny. Na chvíli to zabere místo jako celý web.'))
                    ->modalSubmitActionLabel(__('Vyzkoušet'))
                    ->action(fn () => $this->attempt(__('Zkoušku obnovy se nepodařilo spustit'), function () {
                        app(TestRestores::class)->start($this->getSite());
                    })),
                HeaderAction::make('schedule')->label(__('Plán záloh'))->icon('outline:clock')->color('gray')
                    ->fillFormUsing(fn () => $this->schedule)
                    ->form([
                        Select::make('frequency')->label(__('Automaticky'))->options(Lang::values(ManageSiteBackups::FREQUENCIES))->required()
                            ->rules(['in:'.implode(',', array_keys(ManageSiteBackups::FREQUENCIES))]),
                        TextInput::make('keep')->label(__('Uchovat posledních'))->numeric()->required()->rules(['integer', 'min:1', 'max:90'])
                            ->helperText(__('Starší zálohy se po každé automatické záloze smažou (zálohy před obnovou se počítají také).')),
                        Toggle::make('databases')->label(__('Včetně databází webu'))->disabled(! $hasDatabases),
                    ])
                    ->modalSubmitActionLabel(__('Uložit'))
                    ->action(fn (array $data) => $this->attempt(__('Plán se nepodařilo uložit'), function () use ($data) {
                        $this->backups()->schedule($this->getSite(), $data['frequency'], (int) $data['keep'], (bool) ($data['databases'] ?? false));
                        Toast::success(__('Plán záloh uložen'));
                    })),
            ])
            ->emptyState(
                $this->error ? __('Zálohy se nepodařilo načíst') : __('Zatím žádná záloha'),
                $this->error ?? __('Vytvořte první zálohu nebo nastavte automatické zálohování.'),
                'outline:archive-box',
            )
            ->paginated(false);
    }

    public function render(): View
    {
        return view('livewire.sites.backup-list');
    }
}
