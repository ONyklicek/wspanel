<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageStorage;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use App\Wire\Actions\Action;
use Illuminate\Support\Number;
use NyonCode\WireForms\Components\Select;
use NyonCode\WirePanels\Pages\Page;

/** The server's disks, what is kept on them, and moving it to another one. */
class StoragePage extends Page
{
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.storage';

    /** Server-wide settings: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Disky a úložiště';

    protected static ?string $slug = 'storage';

    protected static ?string $navigationLabel = 'Disky a úložiště';

    protected static ?string $navigationIcon = 'outline:archive-box';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 44;

    /** @var array<string, mixed> */
    public array $status = ['disks' => [], 'places' => [], 'others' => [], 'blank' => []];

    public ?string $error = null;

    protected function backgroundJobKeys(): array
    {
        return ['storage-move'];
    }

    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        $this->refreshStatus();
    }

    public function mount(): void
    {
        $this->refreshStatus();
    }

    public function refreshStatus(): void
    {
        try {
            $this->status = app(ManageStorage::class)->status();
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function kindLabel(string $kind): string
    {
        return __(ManageStorage::KINDS[$kind] ?? $kind);
    }

    /** What lies on a disk, for its row. */
    public function contents(string $mount): string
    {
        return collect([...$this->status['places'], ...$this->status['others']])->where('disk', $mount)
            ->map(fn (array $p) => $this->kindLabel($p['kind']))->implode(', ');
    }

    public function whyNot(array $disk): ?string
    {
        return isset($disk['why']) ? __(ManageStorage::WHY[$disk['why']] ?? $disk['why']) : null;
    }

    /** What kind of thing it is: a service has to stop for the end of the move. */
    private function isService(?string $kind): bool
    {
        return (bool) (collect($this->status['places'])->firstWhere('kind', $kind)['service'] ?? false);
    }

    private function outage(string $kind): string
    {
        return $kind === 'mail'
            ? __('Schránky budou na konci přesunu chvíli nedostupné. Příchozí pošta počká ve frontě a doručí se potom.')
            : __('Databáze se na konci přesunu zastaví, než se dokopírují poslední změny. Weby, které ji používají, a případně i panel do té doby nepojedou: obvykle desítky sekund, u velkých databází i několik minut. Vyberte klidnou dobu.');
    }

    /** The size; "more than" when there was too much to count. */
    public function size(array $place): string
    {
        $size = Number::fileSize($place['size'] ?? 0, 1);

        return ($place['counted'] ?? true) ? $size : __('víc než :size', ['size' => $size]);
    }

    protected function headerActions(): array
    {
        $kinds = collect($this->status['places'])->filter(fn (array $p) => ManageStorage::targets($this->status, $p['kind']) !== [])
            ->mapWithKeys(fn (array $p) => [$p['kind'] => $this->kindLabel($p['kind']).' ('.$this->size($p).')'])->all();

        return [
            Action::make('move')->busyWhile('storage-move')
                ->label(__('Přesunout data'))
                ->icon('outline:arrows-right-left')
                ->visible(fn () => $kinds !== [])
                ->modalHeading(__('Přesunout data na jiný disk'))
                ->modalDescription(__('Kopírování běží na pozadí a vše mezitím funguje dál. Každý soubor se po zkopírování ověří a původní se smažou až nakonec. Cesta k datům zůstane stejná.'))
                ->fillFormUsing(fn () => ['kind' => array_key_first($kinds)])
                ->form([
                    Select::make('kind')->label(__('Co'))->options($kinds)->required()->live()->rules(['required', 'in:'.implode(',', array_keys($kinds))])
                        ->afterStateUpdated(fn ($set) => $set('disk', null))
                        ->helperText(fn ($get = null) => $get !== null && $this->isService($get('kind')) ? $this->outage((string) $get('kind')) : null),
                    Select::make('disk')->label(__('Kam'))->required()
                        ->options(fn ($get = null) => $get === null ? [] : ManageStorage::targets($this->status, (string) $get('kind')))
                        ->rules(fn ($get) => ['required', 'in:'.implode(',', array_keys(ManageStorage::targets($this->status, (string) $get('kind'))))])
                        ->helperText(__('Na disku vznikne složka wspanel-data.')),
                ])
                ->modalSubmitActionLabel(__('Přesunout'))
                ->action(function (array $data) {
                    try {
                        $what = ['what' => $this->kindLabel($data['kind'])];
                        $this->startBackgroundJob('storage-move', app(ManageStorage::class)->move($data['kind'], $data['disk']), [
                            'title' => __('Přesun na jiný disk: :what', $what), 'done' => __('Přesunuto na jiný disk: :what', $what),
                        ]);
                    } catch (AgentException $e) {
                        Toast::error(__('Data se nepodařilo přesunout'), $e->getMessage());
                    }
                }),
        ];
    }
}
