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
use Illuminate\Support\Collection;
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
    public array $status = ['disks' => [], 'places' => [], 'others' => [], 'blank' => [], 'found' => [], 'used' => [], 'parts' => []];

    public ?string $error = null;

    protected function backgroundJobKeys(): array
    {
        return ['storage-move', 'storage-prepare', 'storage-attach', 'storage-detach', 'storage-drop', 'storage-grow'];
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
            $a['grow'] !== null => __('Za tímto diskem je :size nevyužitého místa. Zvětšete ho, nic se při tom nezastaví ani nepřesune.', ['size' => Number::fileSize($a['grow'], 1)]),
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

    /** Opens the formatting of one of the disks nothing uses. */
    public function prepareDisk(string $name): void
    {
        $this->mountAction('prepare');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && ($disk = $this->formattable()->get($name)) !== null) {
            $this->mountedActions[$top]['data'] = $this->formatDefaults($disk);
        }
    }

    /** Opens the connecting of one of the disks with data. */
    public function attachDisk(string $name): void
    {
        $this->mountAction('attach');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && $this->attachable()->has($name)) {
            $this->mountedActions[$top]['data']['disk'] = $name;
        }
    }

    /** @return Collection<string, array<string, mixed>> */
    private function attachable(): Collection
    {
        return collect($this->status['found'] ?? [])->filter(fn (array $d) => ($d['why'] ?? '') === '')->keyBy('name');
    }

    /** @param  array<string, mixed>  $d  one of the disks with data */
    public function foundText(array $d): string
    {
        $why = $d['why'] ?? '';

        return $why === '' ? __('Nepřipojený disk s daty. Připojením se nic nesmaže.') : __(ManageStorage::FOUND_WHY[$why] ?? ManageStorage::FOUND_WHY['type']);
    }

    /** Opens the growing of one of the disks. */
    public function growDisk(string $mount): void
    {
        $this->mountAction('grow');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && ($disk = $this->growable()->get($mount)) !== null) {
            $this->mountedActions[$top]['data'] = ['disk' => $mount, 'gb' => self::wholeGb($disk)];
        }
    }

    /** What can be done with the unused room of a disk, for its row. */
    public function growthText(array $disk): ?string
    {
        $grow = $disk['grow'] ?? null;
        if ($grow === null) {
            return null;
        }
        $what = ['size' => Number::fileSize($grow['by'], 1), 'part' => $grow['behind'] ?? ''];

        return match ($grow['blocked'] ?? '') {
            '' => $grow['kind'] === 'lvm' ? __('Ve skupině LVM a za ní je :size nevyužitého místa.', $what) : __('Disk má :size nevyužitého místa.', $what),
            'swap' => __('Disk má na konci :size nevyužitého místa, ale v cestě je oddíl :part se swapem. Panel oddíly nemaže ani neposouvá.', $what),
            default => __('Disk má na konci :size nevyužitého místa, ale v cestě je oddíl :part. Když ho nepotřebujete, odpojte ho a smažte.', $what),
        };
    }

    /** @return Collection<string, array<string, mixed>> the disks with room to grow into, by mount */
    private function growable(): Collection
    {
        return collect($this->status['disks'])->filter(fn (array $d) => ManageStorage::growth($d) !== null)->keyBy('mount');
    }

    private static function wholeGb(array $disk): int
    {
        return intdiv((int) ManageStorage::growth($disk)['by'], 1 << 30);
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

    private function growAction(): Action
    {
        $disks = $this->growable();
        $lvm = fn ($get = null) => $get !== null && ($disks[(string) $get('disk')]['grow']['kind'] ?? null) === 'lvm';

        return Action::make('grow')->busyWhile('storage-grow')
            ->label(__('Zvětšit disk'))
            ->icon('outline:arrows-pointing-out')
            ->color('gray')
            ->visible(fn () => $disks->isNotEmpty())
            ->modalHeading(__('Zvětšit disk o nevyužité místo'))
            ->modalDescription(__('Oddíl a souborový systém se zvětší za provozu, nic se nezastaví a data zůstanou, kde jsou. Zmenšit zpátky je panel neumí. Předem si udělejte zálohu nebo snapshot serveru.'))
            ->fillFormUsing(fn () => ['disk' => $disks->keys()->first(), 'gb' => $disks->isEmpty() ? null : self::wholeGb($disks->first())])
            ->form([
                Select::make('disk')->label(__('Disk'))->required()->live()->rules(['required', 'in:'.$disks->keys()->implode(',')])
                    ->options($disks->map(fn (array $d) => __(':mount (:device) – přibude až :size', ['mount' => $d['mount'], 'device' => $d['grow']['device'], 'size' => Number::fileSize($d['grow']['by'], 1)]))->all())
                    ->afterStateUpdated(fn ($set, $state) => $set('gb', isset($disks[$state]) ? self::wholeGb($disks[$state]) : null)),
                TextInput::make('gb')->label(__('Přidat (GB)'))->numeric()->visible($lvm)
                    ->rules(fn ($get) => $lvm($get) ? ['required', 'integer', 'min:1', 'max:'.self::wholeGb($disks[(string) $get('disk')])] : [])
                    ->helperText(__('Místo ve skupině LVM může využít kterýkoli její svazek. Nechte si rezervu, pokud chcete později zvětšit i jiný nebo dělat snapshoty.')),
            ])
            ->modalSubmitActionLabel(__('Zvětšit'))
            ->action(function (array $data) use ($disks) {
                $disk = $disks[$data['disk']];
                $gb = (int) ($data['gb'] ?? 0);
                // Everything but a chosen part of a volume group is taken whole.
                $by = $disk['grow']['kind'] === 'lvm' && $gb > 0 && $gb < self::wholeGb($disk) ? $gb << 30 : null;
                try {
                    $what = ['disk' => $disk['mount']];
                    $this->startBackgroundJob('storage-grow', app(ManageStorage::class)->grow($disk, $by), [
                        'title' => __('Zvětšení disku :disk', $what), 'done' => __('Disk :disk je větší', $what),
                    ]);
                } catch (AgentException $e) {
                    Toast::error(__('Disk se nepodařilo zvětšit'), $e->getMessage());
                }
            });
    }

    /** A disk made larger in the hypervisor while the server runs. */
    private function rescanAction(): Action
    {
        return Action::make('rescan')
            ->label(__('Načíst velikost disků'))
            ->icon('outline:arrow-path')
            ->color('gray')
            ->action(function () {
                try {
                    $grown = app(ManageStorage::class)->rescan();
                    $this->refreshStatus();
                    Toast::success($grown === [] ? __('Žádný disk není větší než dřív') : __('Větší než dřív: :disks', ['disks' => '/dev/'.implode(', /dev/', $grown)]));
                } catch (AgentException $e) {
                    Toast::error(__('Velikost disků se nepodařilo načíst'), $e->getMessage());
                }
            });
    }

    /** Formats a whole disk: an empty one, or one with something on it that is given up. */
    private function prepareAction(): Action
    {
        $disks = $this->formattable();
        $chosen = fn ($get = null): array => $disks[$get === null ? '' : (string) $get('disk')] ?? [];
        $parts = fn ($get = null): int => $get === null ? 1 : max(1, min(ManageStorage::MOST_PARTS, (int) $get('parts')));
        $folder = ['max:64', 'regex:/^(\/[A-Za-z0-9_][A-Za-z0-9._-]*)+$/'];
        $fields = [];
        for ($i = 1; $i <= ManageStorage::MOST_PARTS; $i++) {
            $fields[] = TextInput::make($i === 1 ? 'mount' : "mount$i")->visible(fn ($get = null) => $parts($get) >= $i)
                ->label(fn ($get = null) => $parts($get) === 1 ? __('Připojit do složky') : __(':n. část: složka', ['n' => $i]))
                ->rules(fn ($get) => $parts($get) >= $i ? ['required', ...$folder] : [])
                ->helperText(fn ($get = null) => $parts($get) === $i ? ($i === 1 ? __('Nová nebo prázdná složka, například /data.') : __('Poslední část dostane zbytek disku.')) : null);
            if ($i < ManageStorage::MOST_PARTS) {
                $fields[] = TextInput::make("gb$i")->numeric()->visible(fn ($get = null) => $parts($get) > $i)
                    ->label(__(':n. část: velikost (GB)', ['n' => $i]))
                    ->rules(fn ($get) => $parts($get) > $i ? ['required', 'integer', 'min:1', 'max:'.max(1, self::formatGb($chosen($get)) - 1)] : []);
            }
        }

        return Action::make('prepare')->busyWhile('storage-prepare')
            ->label(__('Naformátovat disk'))
            ->icon('outline:plus')
            ->color('gray')
            ->visible(fn () => $disks->isNotEmpty())
            ->modalHeading(__('Naformátovat disk'))
            ->modalDescription(__('Disk nebo jeho část se naformátuje a natrvalo připojí. Všechno, co tam je, se nenávratně smaže. Nabízí se jen to, co teď nic nepoužívá; připojený disk nejdřív odpojte.'))
            ->fillFormUsing(fn () => $this->formatDefaults($disks->first() ?? []))
            ->form([
                Select::make('disk')->label(__('Disk'))->required()->live()->rules(['required', 'in:'.$disks->keys()->implode(',')])
                    ->options($disks->map(fn (array $d) => $this->blankLabel($d))->all())
                    ->afterStateUpdated(function ($set, $state) use ($disks) {
                        foreach ($this->formatDefaults($disks[$state] ?? []) as $field => $value) {
                            $set($field, $value);
                        }
                    })
                    ->helperText(function ($get = null) use ($chosen) {
                        $d = $chosen($get);

                        return implode(' ', array_filter([
                            isset($d['content']) ? __('Smaže se: :what.', ['what' => $this->usedText($d)]) : null,
                            ($d['bus'] ?? null) === 'usb' ? __('Disk je připojený přes USB. Pro databáze a poštu se nehodí: když se odpojí, zastaví se.') : null,
                        ])) ?: null;
                    }),
                Select::make('fs')->label(__('Souborový systém'))->required()->live()->rules(['required', 'in:'.implode(',', array_keys(ManageStorage::FILESYSTEMS))])
                    ->options(array_map(fn (string $l) => __($l), ManageStorage::FILESYSTEMS))
                    ->helperText(fn ($get = null) => match ($get === null ? '' : $get('fs')) {
                        'xfs' => __('Hodí se na velké soubory. Zmenšit ho nejde žádným nástrojem.'),
                        'exfat' => __('Pro přenosný disk. Neumí linuxová práva, takže na něj nepůjdou přesunout data serveru.'),
                        default => null,
                    }),
                Select::make('parts')->label(__('Rozdělit'))->visible(fn ($get = null) => ! isset($chosen($get)['disk']))->live()->rules(['integer', 'between:1,'.ManageStorage::MOST_PARTS])
                    ->options([1 => __('Nerozdělovat, jeden disk'), 2 => __('Na 2 části'), 3 => __('Na 3 části'), 4 => __('Na 4 části')])
                    ->afterStateUpdated(function ($set, $get, $state) use ($chosen) {
                        $each = intdiv(self::formatGb($chosen($get)), max(1, (int) $state));
                        for ($i = 1; $i < ManageStorage::MOST_PARTS; $i++) {
                            $set("gb$i", max(1, $each));
                        }
                    })
                    ->helperText(__('Každá část se chová jako samostatný disk s vlastním volným místem. Zmenšit ji už potom nejde, zvětšit jen o místo hned za ní.')),
                ...$fields,
                Toggle::make('old_data')->label(__('Smazat i neznámá data'))->visible(fn ($get = null) => ! isset($chosen($get)['content']))
                    ->helperText(__('Zapněte jen u disku, který jste dřív používali a víte, že z něj nic nepotřebujete. Jinak panel disk s neznámým obsahem odmítne.')),
                TextInput::make('confirm')->label(__('Pro potvrzení napište název disku'))->placeholder(fn ($get = null) => $get === null ? null : $get('disk'))->required()
                    ->rules(fn ($get) => ['required', 'in:'.$get('disk')]),
            ])
            ->modalSubmitActionLabel(__('Naformátovat a připojit'))
            ->action(function (array $data) use ($disks) {
                $disk = $disks[$data['disk']];
                $one = isset($disk['disk']);
                $count = $one ? 1 : (int) ($data['parts'] ?? 1);
                $list = [];
                for ($i = 1; $i <= $count; $i++) {
                    $list[] = ['mount' => $data[$i === 1 ? 'mount' : "mount$i"], 'size' => $i === $count ? 0 : (int) $data["gb$i"] << 30];
                }
                $old = (bool) ($data['old_data'] ?? false);
                try {
                    $storage = app(ManageStorage::class);
                    $what = ['disk' => '/dev/'.$disk['name'], 'mount' => implode(', ', array_column($list, 'mount'))];
                    $this->startBackgroundJob('storage-prepare', match (true) {
                        $one => $storage->formatPart($disk, $list[0]['mount'], $data['fs']),
                        $count === 1 && ! isset($disk['content']) && $data['fs'] === 'ext4' => $storage->prepare($disk, $list[0]['mount'], $old),
                        default => $storage->format($disk, $list, $old, $data['fs']),
                    }, [
                        'title' => __('Příprava disku :disk', $what), 'done' => __('Disk :disk je připravený ve složce :mount', $what),
                    ]);
                } catch (AgentException $e) {
                    Toast::error(__('Disk se nepodařilo připravit'), $e->getMessage());
                }
            });
    }

    /** @return Collection<string, array<string, mixed>> the disks that can be formatted, by name */
    private function formattable(): Collection
    {
        return collect([...$this->status['blank'], ...array_filter($this->status['used'] ?? [], fn (array $d) => ($d['why'] ?? '') === ''), ...($this->status['parts'] ?? [])])->keyBy('name');
    }

    /** @return array<string, mixed> what the form starts with */
    private function formatDefaults(array $disk): array
    {
        $out = ['disk' => $disk['name'] ?? null, 'fs' => 'ext4', 'parts' => 1, 'old_data' => false, 'confirm' => ''];
        $taken = [];
        for ($i = 1; $i <= ManageStorage::MOST_PARTS; $i++) {
            $taken[] = $out[$i === 1 ? 'mount' : "mount$i"] = ManageStorage::freeMount($this->status, $taken);
        }

        return $out;
    }

    private static function formatGb(array $disk): int
    {
        return intdiv((int) ($disk['size'] ?? 0), 1 << 30);
    }

    /** @param  array<string, mixed>  $d  one of the disks with something on them */
    public function usedText(array $d): string
    {
        $parts = collect($d['parts'] ?? [$d])->map(fn (array $p) => implode(' ', array_filter([$p['name'], $p['type'] ?? '', ($p['label'] ?? '') !== '' ? '„'.$p['label'].'“' : '', '('.Number::fileSize($p['size'], 1).')'])));

        return $parts->isEmpty() ? __('prázdná tabulka oddílů') : $parts->implode(', ');
    }

    /** @param  array<string, mixed>  $d  one of the disks with something on them */
    public function usedWhy(array $d): ?string
    {
        return ($d['why'] ?? '') === '' ? null : __('Naformátovat nejde.').' '.__(ManageStorage::USED_WHY[$d['why']] ?? $d['why']);
    }

    /** @return array<string, mixed>|null the partition of that name, when nothing uses it */
    public function freePart(string $name): ?array
    {
        return collect($this->status['parts'] ?? [])->firstWhere('name', $name);
    }

    /** @return list<array<string, mixed>> free partitions with nothing on them that could be connected */
    public function otherParts(): array
    {
        return collect($this->status['parts'] ?? [])->whereNotIn('name', array_column($this->status['found'] ?? [], 'name'))->values()->all();
    }

    /** Opens the deleting of one of the partitions. */
    public function dropPart(string $name): void
    {
        $this->mountAction('drop');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && $this->droppable()->has($name)) {
            $this->mountedActions[$top]['data']['disk'] = $name;
        }
    }

    /** @return Collection<string, array<string, mixed>> the partitions whose room another one can take, by name */
    private function droppable(): Collection
    {
        return collect($this->status['parts'] ?? [])->filter(fn (array $p) => ($p['before'] ?? '') !== '')->keyBy('name');
    }

    private function dropAction(): Action
    {
        $parts = $this->droppable();

        return Action::make('drop')->busyWhile('storage-drop')
            ->label(__('Smazat část disku'))
            ->icon('outline:trash')
            ->color('danger')
            ->visible(fn () => $parts->isNotEmpty())
            ->modalHeading(__('Smazat část disku'))
            ->modalDescription(__('Část i všechno, co na ní je, se nenávratně smaže. Ostatní části disku běží dál. Uvolněné místo pak přidáte k části před ní tlačítkem Zvětšit…'))
            ->fillFormUsing(fn () => ['disk' => $parts->keys()->first(), 'confirm' => ''])
            ->form([
                Select::make('disk')->label(__('Část'))->required()->live()->rules(['required', 'in:'.$parts->keys()->implode(',')])
                    ->options($parts->map(fn (array $p) => $this->blankLabel($p))->all())
                    ->helperText(fn ($get = null) => ($p = $parts[$get === null ? '' : (string) $get('disk')] ?? null) === null ? null
                        : __('Smaže se: :what.', ['what' => $this->usedText($p)]).' '.__('Zvětšit potom půjde /dev/:name.', ['name' => $p['before']])),
                TextInput::make('confirm')->label(__('Pro potvrzení napište název části'))->placeholder(fn ($get = null) => $get === null ? null : $get('disk'))->required()
                    ->rules(fn ($get) => ['required', 'in:'.$get('disk')]),
            ])
            ->modalSubmitActionLabel(__('Smazat'))
            ->action(function (array $data) use ($parts) {
                try {
                    $what = ['disk' => '/dev/'.$data['disk']];
                    $this->startBackgroundJob('storage-drop', app(ManageStorage::class)->dropPart($parts[$data['disk']]), [
                        'title' => __('Mazání části :disk', $what), 'done' => __('Část :disk je smazaná', $what),
                    ]);
                } catch (AgentException $e) {
                    Toast::error(__('Část disku se nepodařilo smazat'), $e->getMessage());
                }
            });
    }

    /** Opens the disconnecting of one of the disks. */
    public function detachDisk(string $mount): void
    {
        $this->mountAction('detach');
        $top = count($this->mountedActions) - 1;
        if ($top >= 0 && $this->detachable()->has($mount)) {
            $this->mountedActions[$top]['data']['disk'] = $mount;
        }
    }

    /** @return Collection<string, array<string, mixed>> the disks nothing needs, by mount */
    private function detachable(): Collection
    {
        return collect($this->status['disks'])->filter(fn (array $d) => ($d['device'] ?? '') !== '' && ($d['stays'] ?? '') === '')->keyBy('mount');
    }

    public function canDetach(array $disk): bool
    {
        return $this->detachable()->has($disk['mount']);
    }

    public function staysText(array $disk): ?string
    {
        return ManageStorage::staysText($disk['stays'] ?? '', $disk['stays_by'] ?? '');
    }

    private function detachAction(): Action
    {
        $disks = $this->detachable();

        return Action::make('detach')->busyWhile('storage-detach')
            ->label(__('Odpojit disk'))
            ->icon('outline:link-slash')
            ->color('gray')
            ->visible(fn () => $disks->isNotEmpty())
            ->modalHeading(__('Odpojit disk'))
            ->modalDescription(__('Data na disku zůstanou, jen přestanou být na serveru dostupná, a disk se po restartu už sám nepřipojí. Potom ho můžete vyjmout, naformátovat nebo znovu připojit. Když s ním něco pracuje, panel ho neodpojí a řekne co.'))
            ->fillFormUsing(fn () => ['disk' => $disks->keys()->first()])
            ->form([
                Select::make('disk')->label(__('Disk'))->required()->rules(['required', 'in:'.$disks->keys()->implode(',')])
                    ->options($disks->map(fn (array $d) => implode(' · ', [$d['mount'], '/dev/'.$d['device'], $d['type'], Number::fileSize($d['total'], 1)]))->all()),
            ])
            ->modalSubmitActionLabel(__('Odpojit'))
            ->action(function (array $data) use ($disks) {
                try {
                    $what = ['disk' => $data['disk']];
                    $this->startBackgroundJob('storage-detach', app(ManageStorage::class)->detach($disks[$data['disk']]), [
                        'title' => __('Odpojení disku :disk', $what), 'done' => __('Disk :disk je odpojený', $what),
                    ]);
                } catch (AgentException $e) {
                    Toast::error(__('Disk se nepodařilo odpojit'), $e->getMessage());
                }
            });
    }

    private function attachAction(): Action
    {
        $found = $this->attachable();

        return Action::make('attach')->busyWhile('storage-attach')
            ->label(__('Připojit disk'))
            ->icon('outline:link')
            ->color('gray')
            ->visible(fn () => $found->isNotEmpty())
            ->modalHeading(__('Připojit disk s daty'))
            ->modalDescription(__('Disk se připojí tak, jak je: nic se nenaformátuje ani nesmaže a zůstane připojený i po restartu. Pokud nebyl naposledy čistě odpojený, systém při připojení opraví jeho souborový systém.'))
            ->fillFormUsing(fn () => ['disk' => $found->keys()->first(), 'mount' => ManageStorage::freeMount($this->status)])
            ->form([
                Select::make('disk')->label(__('Disk'))->required()->rules(['required', 'in:'.$found->keys()->implode(',')])
                    ->options($found->map(fn (array $d) => $this->foundLabel($d))->all()),
                TextInput::make('mount')->label(__('Připojit do složky'))->required()->rules(['required', 'max:64', 'regex:/^(\/[A-Za-z0-9_][A-Za-z0-9._-]*)+$/'])
                    ->helperText(__('Nová nebo prázdná složka, například /data.')),
            ])
            ->modalSubmitActionLabel(__('Připojit'))
            ->action(function (array $data) use ($found) {
                try {
                    $what = ['disk' => '/dev/'.$data['disk'], 'mount' => $data['mount']];
                    $this->startBackgroundJob('storage-attach', app(ManageStorage::class)->attach($found[$data['disk']], $data['mount']), [
                        'title' => __('Připojení disku :disk', $what), 'done' => __('Disk :disk je připojený ve složce :mount', $what),
                    ]);
                } catch (AgentException $e) {
                    Toast::error(__('Disk se nepodařilo připojit'), $e->getMessage());
                }
            });
    }

    /** @param  array<string, mixed>  $d  one of the disks with data */
    private function foundLabel(array $d): string
    {
        return implode(' · ', array_filter(['/dev/'.$d['name'], $d['label'] ?? '', $d['type'] ?? '', Number::fileSize($d['size'], 1), $d['model'] ?? '', $d['serial'] ?? '']));
    }

    /** @param  array<string, mixed>  $d  one of the empty disks */
    private function blankLabel(array $d): string
    {
        return implode(' · ', array_filter(['/dev/'.$d['name'], isset($d['disk']) ? __('část disku') : (isset($d['parts']) ? __('celý disk') : ''), Number::fileSize($d['size'], 1), $d['model'] ?? '', $d['serial'] ?? '']));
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
            $this->growAction(),
            $this->attachAction(),
            $this->prepareAction(),
            $this->detachAction(),
            $this->dropAction(),
            $this->rescanAction(),
        ];
    }
}
