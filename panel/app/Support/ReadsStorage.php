<?php

namespace App\Support;

use App\Actions\Server\ManageStorage;
use App\Services\Notify\Alerts;
use App\Services\Storage\DiskForecast;
use App\Services\Storage\StorageAdvice;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * What the agent's storage.status means, in words: the same on the panel's
 * page and in the mobile app. The class keeps the status in $status.
 */
trait ReadsStorage
{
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

    /** When the disk will be full, once it is worth saying. */
    public function forecast(array $disk): ?string
    {
        $days = app(DiskForecast::class)->daysLeft($disk['mount'], (int) $disk['free']);

        return $days !== null && $days <= 90 ? Alerts::fullIn($disk['mount'], $days) : null;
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
}
