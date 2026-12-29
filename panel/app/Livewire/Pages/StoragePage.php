<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageStorage;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Services\Agent\AgentException;
use App\Services\Notify\Alerts;
use App\Services\Storage\DiskForecast;
use App\Services\Storage\StorageAdvice;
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

    /** @return list<array<string, mixed>> what to do about the disks, the most urgent first */
    public function advice(): array
    {
        return StorageAdvice::for($this->status, app(DiskForecast::class)->soon($this->status['disks']));
    }

    /** @param  array<string, mixed>  $a  one of advice() */
    public function adviceTitle(array $a): string
    {
        return match ($a['reason']) {
            'full' => __('Na disku :mount dochází místo, zbývá :free', ['mount' => $a['mount'], 'free' => Number::fileSize($a['free'], 1)]),
            'soon' => Alerts::fullIn($a['mount'], $a['days']),
            default => __('Disk :mount je malý, zbývá na něm :free', ['mount' => $a['mount'], 'free' => Number::fileSize($a['free'], 1)]),
        };
    }

    /** @param  array<string, mixed>  $a  one of advice() */
    public function adviceText(array $a): string
    {
        return match (true) {
            $a['kind'] !== null => __('Nejvíc pomůže přesunout :what na :to, kde je volno :free.', ['what' => $this->kindLabel($a['kind']), 'to' => $a['to'], 'free' => Number::fileSize($a['to_free'], 1)]),
            $a['blank'] !== null => __('Přesunout teď není kam. V serveru je nepoužitý disk /dev/:name: naformátujte ho a připojte přes /etc/fstab, pak na něj půjde přesunout data.', ['name' => $a['blank']]),
            default => __('Přesunem se tu místo získat nedá. Smažte, co není potřeba (staré zálohy, logy), nebo disk zvětšete.'),
        };
    }

    /** Opens the move with the advised choice filled in; what is offered is checked there. */
    public function moveAdvised(string $kind, string $disk): void
    {
        $this->mountAction('move');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && array_key_exists($disk, ManageStorage::targets($this->status, $kind))) {
            $this->mountedActions[$top]['data'] = ['kind' => $kind, 'disk' => $disk];
        }
    }

    /** When the disk will be full, once it is worth saying. */
    public function forecast(array $disk): ?string
    {
        $days = app(DiskForecast::class)->daysLeft($disk['mount'], (int) $disk['free']);

        return $days !== null && $days <= 90 ? Alerts::fullIn($disk['mount'], $days) : null;
    }

    public function forecastReady(): bool
    {
        return app(DiskForecast::class)->ready();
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
