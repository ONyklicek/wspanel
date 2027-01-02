@php($vulns = $this->vulnerabilities())
<x-wire::section :heading="__('Zranitelné balíčky')" :description="__('Nainstalované balíčky se známou bezpečnostní chybou podle Debianu. Panel jen upozorní, aktualizaci spustíte výš.')">
    <div class="mb-3 flex flex-wrap items-center gap-3 text-sm text-gray-500 dark:text-gray-400">
        @if (($vulns['supported'] ?? false) && ($vulns['checked'] ?? null))
            <span>{{ __('Zkontrolováno :time', ['time' => \App\Livewire\Pages\UpdatesPage::at($vulns['checked'])]) }}</span>
        @elseif ($vulns === null)
            <span>{{ __('Zatím nezkontrolováno, kontrola běží jednou denně.') }}</span>
        @endif
        <x-wire::button size="xs" color="gray" outlined wire:click="checkVulnerabilities" wire:loading.attr="disabled" wire:target="checkVulnerabilities" :disabled="isset($backgroundJobs['vulnerabilities'])"><x-panel.spinner target="checkVulnerabilities" :busy="isset($backgroundJobs['vulnerabilities'])" />{{ __('Zkontrolovat teď') }}</x-wire::button>
    </div>
    @if ($vulns !== null && ! ($vulns['supported'] ?? false))
        <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Seznam je jen pro Debian, tento systém kontrolovat nejde.') }}</p>
    @elseif ($vulns !== null)
        @if (! ($vulns['kev'] ?? false))
            <p class="mb-3 text-sm text-amber-700 dark:text-amber-400">{{ __('Seznam zranitelností, které útočníci používají (CISA), se nepodařilo stáhnout.') }}</p>
        @endif
        @forelse ($vulns['packages'] ?? [] as $p)
            @php($exploited = collect($p['findings'])->contains('exploited', true))
            <details class="border-b border-gray-100 py-2 text-sm last:border-0 dark:border-white/5" wire:key="vuln-{{ $p['source'] }}-{{ $p['version'] }}">
                <summary class="cursor-pointer">
                    <span class="font-mono text-xs font-medium">{{ $p['source'] }}</span>
                    <span class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $p['version'] }}</span>
                    @if ($exploited)<x-wire::badge color="danger">{{ __('útočníci ji používají') }}</x-wire::badge>@endif
                    <x-wire::badge :color="collect($p['findings'])->contains('fixed', true) ? 'warning' : 'gray'">{{ collect($p['findings'])->contains('fixed', true) ? __('oprava je k dispozici') : __('oprava zatím není') }}</x-wire::badge>
                    <span class="text-gray-500 dark:text-gray-400">{{ \App\Support\Lang::count(count($p['findings']), ':count chyba', ':count chyby', ':count chyb') }}</span>
                </summary>
                <p class="mt-2 break-all font-mono text-xs text-gray-500 dark:text-gray-400">{{ implode(', ', $p['packages']) }}</p>
                <ul class="mt-2 space-y-1">
                    @foreach (array_slice($p['findings'], 0, 50) as $f)
                        <li><a href="{{ \App\Actions\System\ManageVulnerabilities::url($f['id']) }}" target="_blank" rel="noopener noreferrer" class="font-mono text-xs text-primary-600 hover:underline dark:text-primary-400">{{ $f['id'] }}</a>
                            @if ($f['exploited'] ?? false)<x-wire::badge color="danger">{{ __('útočníci ji používají') }}</x-wire::badge>@endif
                            <span class="text-gray-600 dark:text-gray-300">{{ $f['summary'] ?? '' }}</span></li>
                    @endforeach
                </ul>
            </details>
        @empty
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádný balíček nečeká na bezpečnostní opravu.') }}</p>
        @endforelse
        @if (($vulns['unfixed'] ?? 0) > 0)
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ __('Dalších chyb, ke kterým Debian opravu zatím nevydal a útoky na ně CISA neeviduje: :n.', ['n' => $vulns['unfixed']]) }}</p>
        @endif
    @endif
</x-wire::section>
