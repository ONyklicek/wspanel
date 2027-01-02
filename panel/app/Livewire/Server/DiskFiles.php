<?php

namespace App\Livewire\Server;

use App\Actions\Server\ManageDiskFiles;
use App\Actions\Sites\ManageFiles;
use App\Services\Agent\AgentException;
use App\Support\Lang;
use App\Support\RowKey;
use App\Support\RunningTasks;
use App\Support\ServerTime;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Actions\HeaderAction;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use NyonCode\WireForms\Components\FileUpload;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WireTable\Columns\TextColumn;
use NyonCode\WireTable\Concerns\WithTable;
use NyonCode\WireTable\Data\CollectionDataSource;
use NyonCode\WireTable\Table;

/** What is on a data disk of the server, folder by folder. */
class DiskFiles extends Component
{
    use WithTable;

    /** Where the disk is mounted; the agent takes only its data disks. */
    #[Locked]
    public string $disk;

    /** Folder shown, relative to the disk ("." = the disk). */
    #[Url(as: 'dir')]
    public string $path = '.';

    public bool $writable = false;

    public ?string $error = null;

    /** @var array<string, string> folder => its size, once asked for */
    public array $sizes = [];

    /** @var list<string> problems of the files in the current upload */
    public array $uploadErrors = [];

    public function boot(): void
    {
        Gate::authorize('admin');
    }

    /** Something was deleted in the background. */
    #[On('agent-task-finished')]
    public function agentTaskEnded(): void {}

    private function files(): ManageDiskFiles
    {
        return app(ManageDiskFiles::class);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        try {
            $this->error = null;
            $out = $this->files()->list($this->disk, $this->path);
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
            $this->writable = false;

            return [];
        }
        $this->writable = $out['writable'];

        return array_map(fn (array $e) => $e + [
            'id' => RowKey::of($e['name']),
            'locked' => in_array($e['name'], $out['locked'], true),
            'note' => match (true) {
                in_array($e['name'], $out['locked'], true) => __('Data WSPanelu nebo jiný disk'),
                isset($out['sites'][$e['name']]) => __('Připojeno k webu :domain', ['domain' => $out['sites'][$e['name']]]),
                $e['type'] === 'link' => '→ '.($e['target'] ?? ''),
                default => null,
            },
            'size_label' => $e['type'] === 'dir' ? ($this->sizes[$this->full($e['name'])] ?? '—') : Number::fileSize((int) $e['size'], 1),
            'mtime_label' => $e['mtime'] ? Carbon::createFromTimestamp($e['mtime'])->timezone(ServerTime::zone())->format('j. n. Y H:i') : '',
        ], $out['entries']);
    }

    /** @return list<array{name: string, path: string}> */
    public function breadcrumbs(): array
    {
        $crumbs = [['name' => $this->disk, 'path' => '.']];
        $acc = '';
        foreach (array_filter(explode('/', $this->path), fn (string $p) => $p !== '' && $p !== '.') as $part) {
            $acc = ManageFiles::join($acc, $part);
            $crumbs[] = ['name' => $part, 'path' => $acc];
        }

        return $crumbs;
    }

    public function go(string $path): void
    {
        $this->path = trim($path, '/') === '' ? '.' : trim($path, '/');
        $this->setPage(1);
        $this->invalidateTable();
    }

    public function up(): void
    {
        $this->go(dirname($this->path));
    }

    private function full(string $name): string
    {
        return ManageFiles::join($this->path, $name);
    }

    private function attempt(string $failure, callable $fn): void
    {
        try {
            $fn();
        } catch (AgentException|\RuntimeException $e) {
            Toast::error($failure, $e->getMessage());
        }
        $this->invalidateTable();
    }

    public function table(Table $table): Table
    {
        $nameRule = function (string $attribute, mixed $value, \Closure $fail) {
            if (! ManageFiles::validName((string) $value)) {
                $fail(__('Jen název, bez lomítek.'));
            }
        };
        $rows = $this->rows(); // says whether the disk may be written to

        return $table
            ->stackedOnMobile()
            ->dataSource(new CollectionDataSource($rows))
            ->columns([
                TextColumn::make('name')->label(__('Název'))->searchable()->weight('medium')
                    ->icon(fn ($record) => match (true) {
                        $record->locked => 'outline:lock-closed', $record->type === 'dir' => 'outline:folder', $record->type === 'link' => 'outline:link', default => 'outline:document'
                    })
                    ->iconColor(fn ($record) => $record->type === 'dir' && ! $record->locked ? 'warning' : 'gray')
                    ->description(fn ($record) => $record->note),
                TextColumn::make('size_label')->label(__('Velikost')),
                TextColumn::make('mtime_label')->label(__('Změněno')),
            ])
            ->recordAction('open')
            ->actions([
                Action::make('open')->label(__('Otevřít'))->icon('outline:folder-open')->color('gray')->hiddenLabel()->tooltip(__('Otevřít'))
                    ->visible(fn ($record) => $record->type === 'dir' && ! $record->locked)
                    ->action(fn ($record) => $this->go($this->full($record->name))),
                Action::make('size')->label(__('Spočítat velikost'))->icon('outline:calculator')->color('gray')->hiddenLabel()->tooltip(__('Spočítat velikost'))
                    ->visible(fn ($record) => $record->type === 'dir' && ! $record->locked)
                    ->action(fn ($record) => $this->attempt(__('Velikost se nepodařilo spočítat'), function () use ($record) {
                        $s = $this->files()->size($this->disk, $this->full($record->name));
                        $this->sizes[$this->full($record->name)] = ($s['partial'] ? __('víc než').' ' : '').Number::fileSize($s['size'], 1);
                    })),
                Action::make('download')->label(__('Stáhnout'))->icon('outline:arrow-down-tray')->color('gray')->hiddenLabel()->tooltip(__('Stáhnout'))
                    ->visible(fn ($record) => $record->type === 'file')
                    ->url(fn ($record) => route('disk-files.download', ['disk' => $this->disk, 'path' => $this->full($record->name)]), true),
                Action::make('move')->label(__('Přejmenovat / přesunout'))->icon('outline:pencil')->color('gray')->hiddenLabel()->tooltip(__('Přejmenovat / přesunout'))
                    ->visible(fn ($record) => $this->writable && ! $record->locked)
                    ->fillFormUsing(fn ($record) => ['to' => $this->full($record->name)])
                    ->form([TextInput::make('to')->label(__('Nová cesta na disku :disk', ['disk' => $this->disk]))->required()->maxLength(4096)
                        ->helperText(__('Například filmy/stare/a.mkv. Cílová složka musí existovat; na jiný disk přesunout nejde.'))])
                    ->action(fn ($record, array $data) => $this->attempt(__('Přesun selhal'), function () use ($record, $data) {
                        $this->files()->move($this->disk, $this->full($record->name), $data['to']);
                        Toast::success(__('Přesunuto'));
                    })),
                Action::make('delete')->busyWhile(fn () => RunningTasks::has(ManageDiskFiles::DELETE))->label(__('Smazat'))->icon('outline:trash')->color('danger')->hiddenLabel()->tooltip(__('Smazat'))
                    ->visible(fn ($record) => $this->writable && ! $record->locked)
                    ->requiresConfirmation()
                    ->modalHeading(fn ($record) => __('Smazat :name?', ['name' => $record->name]))
                    ->modalDescription(fn ($record) => $record->type === 'dir' ? __('Smaže složku i celý její obsah. Nejde to vrátit.') : __('Nejde to vrátit.'))
                    ->action(fn ($record) => $this->attempt(__('Smazání selhalo'), fn () => $this->files()->delete($this->disk, $this->full($record->name)))),
            ])
            ->headerActions([
                HeaderAction::make('upload')->label(__('Nahrát'))->icon('outline:arrow-up-tray')
                    ->visible(fn () => $this->writable)
                    ->modalDescription(__('Nahraje soubory do aktuální složky (každý nejvýš 512 MB; větší přes SFTP).'))
                    ->form([
                        Toggle::make('replace')->label(__('Přepsat existující soubory se stejným názvem'))->live(),
                        FileUpload::make('files')->label(__('Soubory'))->maxFiles(50)->maxSize(524288)->required()
                            ->storeFileUsing(function ($file, $get) {
                                $name = (string) $file->getClientOriginalName();
                                if (! ManageFiles::validName($name)) {
                                    $this->uploadErrors[] = __(':name: neplatný název', ['name' => $name]);

                                    return '';
                                }
                                try {
                                    $this->files()->upload($this->disk, $file->getRealPath(), $this->full($name), (bool) $get('replace'));
                                } catch (AgentException|\RuntimeException $e) {
                                    $this->uploadErrors[] = "{$name}: {$e->getMessage()}";

                                    return '';
                                }

                                return $this->full($name);
                            }),
                    ])
                    ->action(function (array $data) {
                        $done = Lang::count(count(array_filter((array) ($data['files'] ?? []))), ':count soubor', ':count soubory', ':count souborů');
                        $this->uploadErrors === []
                            ? Toast::success(__('Nahráno: :done', ['done' => $done]))
                            : Toast::error(__('Některé soubory se nenahrály'), implode("\n", $this->uploadErrors));
                        $this->uploadErrors = [];
                        $this->invalidateTable();
                    }),
                HeaderAction::make('newFolder')->label(__('Nová složka'))->icon('outline:folder-plus')->color('gray')
                    ->visible(fn () => $this->writable)
                    ->form([TextInput::make('name')->label(__('Název'))->required()->rules([$nameRule])])
                    ->action(fn (array $data) => $this->attempt(__('Složku se nepodařilo vytvořit'), function () use ($data) {
                        $this->files()->mkdir($this->disk, $this->full($data['name']));
                        Toast::success(__('Složka vytvořena'));
                    })),
                HeaderAction::make('writing')->label(fn () => $this->writable ? __('Jen ke čtení') : __('Povolit změny'))->icon('outline:lock-open')->color('gray')
                    ->visible(fn () => $this->error === null)
                    ->requiresConfirmation()
                    ->modalHeading(fn () => $this->writable ? __('Zakázat změny na disku :disk?', ['disk' => $this->disk]) : __('Povolit změny na disku :disk?', ['disk' => $this->disk]))
                    ->modalDescription(fn () => $this->writable ? __('Disk půjde dál procházet a soubory stahovat.') : __('Správci panelu budou moci na disk nahrávat, přesouvat a mazat soubory. Smazané soubory panel vrátit neumí. Složky s daty WSPanelu zůstanou zamčené.'))
                    ->action(fn () => $this->attempt(__('Nastavení se nepodařilo změnit'), fn () => $this->files()->allowWriting($this->disk, ! $this->writable))),
            ])
            ->emptyState($this->error ? __('Složku se nepodařilo načíst') : __('Prázdná složka'), $this->error ?? '', 'outline:folder-open')
            ->paginated(false);
    }

    public function render(): View
    {
        return view('livewire.server.disk-files');
    }
}
