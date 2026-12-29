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
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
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
        return ['storage-move', 'storage-prepare'];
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
            $a['blank'] !== null => __('Přesunout teď není kam. V serveru je nepoužitý disk /dev/:name. Připravte ho a pak na něj půjde přesunout data.', ['name' => $a['blank']]),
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

    /** Opens the preparation of one of the empty disks. */
    public function prepareDisk(string $name): void
    {
        $this->mountAction('prepare');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && collect($this->status['blank'])->contains('name', $name)) {
            $this->mountedActions[$top]['data']['disk'] = $name;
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

    private function prepareAction(): Action
    {
        $blank = collect($this->status['blank'])->keyBy('name');

        return Action::make('prepare')->busyWhile('storage-prepare')
            ->label(__('Připravit disk'))
            ->icon('outline:plus')
            ->color('gray')
            ->visible(fn () => $blank->isNotEmpty())
            ->modalHeading(__('Připravit prázdný disk'))
            ->modalDescription(__('Celý disk se naformátuje na ext4 a natrvalo připojí. Co na něm je, se nenávratně smaže. Panel odmítne disk, na kterém najde oddíly nebo data, který něco používá nebo který podle SMART selhává. Velký disk ale nečte celý, jen vzorky po celé ploše. Připravte proto jen disk, o kterém víte, že z něj nic nepotřebujete.'))
            ->fillFormUsing(fn () => ['disk' => $blank->keys()->first(), 'mount' => ManageStorage::freeMount($this->status), 'old_data' => false])
            ->form([
                Select::make('disk')->label(__('Disk'))->required()->live()->rules(['required', 'in:'.$blank->keys()->implode(',')])
                    ->options($blank->map(fn (array $d) => $this->blankLabel($d))->all())
                    ->helperText(fn ($get = null) => ($blank[$get === null ? '' : (string) $get('disk')]['bus'] ?? null) === 'usb' ? __('Disk je připojený přes USB. Pro databáze a poštu se nehodí: když se odpojí, zastaví se.') : null),
                TextInput::make('mount')->label(__('Připojit do složky'))->required()->rules(['required', 'max:64', 'regex:/^(\/[A-Za-z0-9_][A-Za-z0-9._-]*)+$/'])
                    ->helperText(__('Nová nebo prázdná složka, například /data.')),
                Toggle::make('old_data')->label(__('Smazat i neznámá data'))
                    ->helperText(__('Zapněte jen u disku, který jste dřív používali a víte, že z něj nic nepotřebujete. Jinak panel disk s neznámým obsahem odmítne.')),
                TextInput::make('confirm')->label(__('Pro potvrzení napište název disku'))->placeholder(fn ($get = null) => $get === null ? null : $get('disk'))->required()
                    ->rules(fn ($get) => ['required', 'in:'.$get('disk')]),
            ])
            ->modalSubmitActionLabel(__('Naformátovat a připojit'))
            ->action(function (array $data) use ($blank) {
                try {
                    $what = ['disk' => '/dev/'.$data['disk'], 'mount' => $data['mount']];
                    $this->startBackgroundJob('storage-prepare', app(ManageStorage::class)->prepare($blank[$data['disk']], $data['mount'], (bool) ($data['old_data'] ?? false)), [
                        'title' => __('Příprava disku :disk', $what), 'done' => __('Disk :disk je připravený ve složce :mount', $what),
                    ]);
                } catch (AgentException $e) {
                    Toast::error(__('Disk se nepodařilo připravit'), $e->getMessage());
                }
            });
    }

    /** @param  array<string, mixed>  $d  one of the empty disks */
    private function blankLabel(array $d): string
    {
        return implode(' · ', array_filter(['/dev/'.$d['name'], Number::fileSize($d['size'], 1), $d['model'] ?? '', $d['serial'] ?? '']));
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
            $this->prepareAction(),
        ];
    }
}
