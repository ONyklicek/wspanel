@php($packages = collect($updates['packages'] ?? []))
<div class="space-y-6">
    @include('partials.background-jobs')
    @if ($error)
        <x-panel.agent-error :error="$error" />
    @endif
    @if ($updates['reboot_scheduled'] ?? null)
        <x-wire::callout color="info" :heading="__('Restart serveru je naplánovaný')">
            <div class="flex flex-wrap items-center gap-3">
                <span>{{ __('Server se restartuje :when.', ['when' => \App\Livewire\Pages\UpdatesPage::at($updates['reboot_scheduled'])]) }}</span>
                <x-wire::button size="xs" color="gray" outlined wire:click="cancelReboot" wire:loading.attr="disabled" wire:target="cancelReboot"><x-panel.spinner target="cancelReboot" />{{ __('Zrušit restart') }}</x-wire::button>
            </div>
        </x-wire::callout>
    @endif
    @if ($updates['reboot_required'] ?? false)
        <x-wire::callout color="warning" :heading="__('Server potřebuje restart')">
            {{ __('Aktualizace jádra nebo knihoven se projeví až po restartu serveru') }}{{ ! empty($updates['reboot_packages']) ? ' ('.implode(', ', $updates['reboot_packages']).')' : '' }}.
        </x-wire::callout>
    @endif

    @php($release = \App\Support\PanelRelease::available())
    @php($lastCheck = \App\Support\PanelRelease::last())
    @php($upState = $upgrade['state'] ?? 'none')
    @php($behind = $release ? app(\App\Actions\System\ManageUpdates::class)->standbyBehind($release['version']) : null)
    <x-wire::section heading="WSPanel" :description="__('Panel, agent a jejich služby. Aktualizace ponechá nastavení, účty, weby i data; panel je při ní pár minut nedostupný, weby jen na několik sekund.')">
        @if ($upState === 'running')
            {{-- During the upgrade the panel restarts: plain requests, not Livewire. --}}
            {{-- Polled with plain requests every 2 s, the log redrawn each time. --}}
            <div class="mb-4" x-data="{ down: false, log: @js($upgrade['log'] ?? []) }" x-init="setInterval(async () => {
                    try {
                        const r = await fetch(@js(route('updates.upgrade-status')), { cache: 'no-store', headers: { Accept: 'application/json' } });
                        if (! r.ok) { down = true; return; }
                        const s = await r.json();
                        down = false;
                        if (Array.isArray(s.log) && s.log.length) { log = s.log; }
                        if (s.state !== 'running') { window.location.reload(); }
                    } catch (e) { down = true; }
                }, 2000)">
                <x-wire::callout color="info" :heading="__('Probíhá aktualizace na :version', ['version' => $upgrade['version'] ?? '…'])">
                    <p x-show="! down">{{ __('Stahuje se a instaluje nové vydání. Stránka se po dokončení obnoví sama.') }}</p>
                    <p x-show="down" x-cloak>{{ __('Panel se právě restartuje, chvíli nebude odpovídat. Stránka se obnoví sama.') }}</p>
                    <pre x-ref="log" x-show="log.length" x-text="log.join('\n')"
                        x-effect="log; $nextTick(() => { const el = $refs.log; if (el.dataset.free !== '1') el.scrollTop = el.scrollHeight })"
                        @scroll="$el.dataset.free = ($el.scrollHeight - $el.scrollTop - $el.clientHeight > 8) ? '1' : '0'"
                        style="max-height: calc(20lh + 1.5rem)" class="mt-2 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-gray-950 p-3 font-mono text-xs leading-5 text-gray-100"></pre>
                </x-wire::callout>
            </div>
        @elseif ($upState === 'failed')
            <div class="mb-4">
            <x-wire::callout color="danger" :heading="__('Aktualizace na :version se nepodařila', ['version' => $upgrade['version'] ?? '?'])">
                <p>{{ __('Panel běží dál na předchozí verzi, nebo se vraťte příkazem na serveru: sudo wspanel-rollback') }}</p>
                @if (($upgrade['log'] ?? []) !== [])
                    <pre x-data x-init="$el.scrollTop = $el.scrollHeight" style="max-height: calc(20lh + 1.5rem)" class="mt-2 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-gray-950 p-3 font-mono text-xs leading-5 text-gray-100">{{ implode("\n", array_slice($upgrade['log'], -100)) }}</pre>
                @endif
            </x-wire::callout>
            </div>
        @elseif ($upState === 'done' && isset($upgrade['version']) && $upgrade['version'] === \App\Support\PanelRelease::current())
            <div class="mb-4"><x-wire::callout color="success" :heading="__('Aktualizováno na :version', ['version' => $upgrade['version']])" /></div>
        @endif

        @if ($behind && $upState !== 'running')
            <div class="mb-4"><x-wire::callout color="warning" :heading="__('Nejdřív aktualizujte zrcadlo')">{{ \App\Actions\System\ManageUpdates::behindText($behind) }}</x-wire::callout></div>
        @endif

        <div class="flex flex-wrap items-center gap-x-6 gap-y-2 text-sm">
            <span>{{ __('Tento server:') }} <strong class="font-mono">{{ \App\Support\PanelRelease::current() ?? __('sestaveno ze zdrojáků') }}</strong></span>
            @if (\App\Support\PanelRelease::checkable())
                @if ($release)
                    <span>{{ __('Nové vydání:') }}
                        <a href="{{ $release['url'] }}" target="_blank" rel="noopener" class="font-mono font-semibold text-primary-600 hover:underline dark:text-primary-400">{{ $release['version'] }}</a>
                    </span>
                    @if ($upState !== 'running' && $behind)
                        <x-wire::button size="sm" color="warning" outlined wire:click="upgradePanel(true)" wire:loading.attr="disabled" wire:target="upgradePanel"
                            wire:confirm="{{ \App\Actions\System\ManageUpdates::behindText($behind) }} {{ __('Dokud se verze liší, automatické přepnutí nefunguje. Opravdu aktualizovat tento server hned?') }}"><x-panel.spinner target="upgradePanel" icon="outline:arrow-down-tray" />{{ __('Přesto aktualizovat na :version', ['version' => $release['version']]) }}</x-wire::button>
                    @elseif ($upState !== 'running')
                        <x-wire::button size="sm" wire:click="upgradePanel" wire:loading.attr="disabled" wire:target="upgradePanel"
                            wire:confirm="{{ __('Aktualizovat WSPanel na :version? Panel bude pár minut nedostupný, weby jen několik sekund. Nastavení, účty i data zůstanou; před aktualizací se uloží stav pro návrat (wspanel-rollback).', ['version' => $release['version']]) }}"><x-panel.spinner target="upgradePanel" icon="outline:arrow-down-tray" />{{ __('Aktualizovat na :version', ['version' => $release['version']]) }}</x-wire::button>
                    @endif
                @else
                    @if ($lastCheck['version'] ?? null)
                        <x-wire::badge color="success">{{ __('aktuální') }}</x-wire::badge>
                    @else
                        <span class="text-gray-500 dark:text-gray-400">{{ __('nové vydání zatím nezjištěno') }}</span>
                    @endif
                    <x-wire::button size="sm" color="gray" outlined wire:click="checkRelease" wire:loading.attr="disabled" wire:target="checkRelease"><x-panel.spinner target="checkRelease" icon="outline:arrow-path" />{{ __('Zkontrolovat aktualizace') }}</x-wire::button>
                @endif
            @endif
        </div>
        @if (\App\Support\PanelRelease::checkable())
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                {{ __('Kontroluje se každých :hours hodin v :repo', ['hours' => \App\Support\PanelRelease::EVERY, 'repo' => \App\Support\PanelRelease::repo()]) }}@if ($lastCheck['checked_at'] ?? null){{ __(', naposledy :when', ['when' => \Illuminate\Support\Carbon::parse($lastCheck['checked_at'])->diffForHumans()]) }}@endif.
                @if ($lastCheck['error'] ?? null)<span class="text-red-600 dark:text-red-400">{{ $lastCheck['error'] }}</span>@endif
            </p>
            <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                <span class="text-gray-600 dark:text-gray-300">{{ __('Testovací verze (release candidates):') }}
                    <strong>{{ \App\Support\PanelRelease::preReleases() ? __('nabízejí se') : __('ne, jen stabilní verze') }}</strong></span>
                <x-wire::button size="xs" color="gray" outlined wire:click="togglePreReleases" wire:loading.attr="disabled" wire:target="togglePreReleases"
                    :wire:confirm="\App\Support\PanelRelease::preReleases() ? null : __('Nabízet i testovací verze (release candidates)? Přinášejí nové funkce dřív, ale mohou obsahovat chyby; pro produkční server je lepší jen stabilní verze.')"><x-panel.spinner target="togglePreReleases" />{{ \App\Support\PanelRelease::preReleases() ? __('Jen stabilní') : __('Nabízet i testovací') }}</x-wire::button>
            </div>
            <details class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                <summary class="cursor-pointer">{{ __('Aktualizace z příkazové řádky') }}</summary>
                <pre class="mt-1 overflow-x-auto rounded-lg bg-gray-950 px-3 py-2 font-mono text-xs text-gray-100">{{ \App\Support\PanelRelease::upgradeCommand() }}</pre>
            </details>
        @else
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">{{ __('Tento server nebyl nainstalován z vydání (chybí verze nebo repozitář v PANEL_VERSION a PANEL_RELEASE_REPO), nové verze se proto nekontrolují.') }}</p>
        @endif
    </x-wire::section>

    @php($shown = $this->shownPackages())
    @php($securityCount = $packages->where('security', true)->count())
    @php($busy = $this->upgrading())
    @php($upgrading = $busy ? $this->upgradingNames : [])
    <div class="rounded-xl border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between border-b last:border-b-0 border-gray-200 px-4 py-4 sm:px-6 dark:border-gray-700">
            <div class="min-w-0 flex-1">
                <h3 class="text-base font-semibold text-gray-900 dark:text-white">{{ __('Balíčky systému') }}</h3>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    @if ($packages->isEmpty())
                        {{ __('Systém je aktuální.') }}
                    @else
                        {{ \App\Support\Lang::count($packages->count(), ':count balíček k aktualizaci', ':count balíčky k aktualizaci', ':count balíčků k aktualizaci') }}@if ($securityCount), <span class="font-medium text-red-600 dark:text-red-400">{{ __('bezpečnostních: :n', ['n' => $securityCount]) }}</span>@endif
                    @endif
                </p>
            </div>
            <x-wire::button size="sm" color="gray" outlined wire:click="refresh" wire:loading.attr="disabled" wire:target="refresh" :disabled="isset($backgroundJobs['updates-refresh'])"><x-panel.spinner target="refresh" icon="outline:arrow-path" :busy="isset($backgroundJobs['updates-refresh'])" />{{ __('Zkontrolovat znovu') }}</x-wire::button>
        </div>

        @if ($busy)
            {{-- apt's output, live: the agent reads it from the journal of the upgrade's unit. --}}
            <div wire:poll.2s="pollSysLog" class="border-b last:border-b-0 border-gray-200 px-4 py-3 sm:px-6 dark:border-gray-700">
                <p class="mb-2 text-sm font-medium">{{ $sysLogTitle }}</p>
                @include('partials.live-log', ['event' => 'sys-upgrade-log', 'initial' => \App\Support\ConsoleText::html(implode("\n", $this->sysLog())), 'empty' => __('Čeká se na výstup aktualizace…'),
                    'lines' => 20, 'class' => 'overflow-auto whitespace-pre-wrap break-all rounded-lg bg-gray-950 p-3 font-mono text-xs leading-5 text-gray-100'])
            </div>
        @elseif ($sysLogTitle !== null)
            <details x-data @toggle="$el.open && $nextTick(() => { const p = $el.querySelector('pre'); p.scrollTop = p.scrollHeight })" class="border-b last:border-b-0 border-gray-200 px-4 py-3 text-sm sm:px-6 dark:border-gray-700">
                <summary class="cursor-pointer text-gray-600 dark:text-gray-300">{{ __('Výstup poslední aktualizace') }}@if ($sysLogTitle !== '') ({{ $sysLogTitle }})@endif</summary>
                <pre style="max-height: calc(20lh + 1.5rem)" class="mt-2 overflow-auto whitespace-pre-wrap break-all rounded-lg bg-gray-950 p-3 font-mono text-xs leading-5 text-gray-100">{{ implode("\n", $this->sysLog()) ?: __('Výstup už není k dispozici.') }}</pre>
            </details>
        @endif

        @if ($packages->isNotEmpty())
            <div class="flex flex-wrap items-center gap-3 border-b border-gray-100 px-4 py-3 sm:px-6 dark:border-white/5">
                @if ($securityCount)
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="securityOnly" class="rounded border-gray-300">{{ __('Jen bezpečnostní') }}</label>
                @endif
                <span class="ms-auto text-sm text-gray-500 dark:text-gray-400">{{ $selected === [] ? __('Zaškrtněte balíčky, nebo aktualizujte jednotlivě.') : \App\Support\Lang::count(count($selected), 'Vybrán :count balíček', 'Vybrány :count balíčky', 'Vybráno :count balíčků') }}</span>
                @if ($selected !== [])
                    <x-wire::button size="sm" color="gray" outlined wire:click="$set('selected', [])">{{ __('Zrušit výběr') }}</x-wire::button>
                    <x-wire::button size="sm" wire:click="upgradeSelected" wire:loading.attr="disabled" wire:target="upgradeSelected" :disabled="$busy"
                        wire:confirm="{{ __('Aktualizovat vybrané balíčky? Konfigurační soubory, které panel upravil, zůstanou.') }}"><x-panel.spinner target="upgradeSelected" icon="outline:arrow-down-tray" :busy="$busy" />{{ __('Aktualizovat vybrané (:n)', ['n' => count($selected)]) }}</x-wire::button>
                @endif
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="bg-gray-50 text-xs text-gray-500 dark:text-gray-400 dark:bg-white/5">
                        <tr>
                            <th class="w-10 py-2 ps-4 sm:ps-6"><input type="checkbox" wire:click="toggleAll" @checked($shown !== [] && array_diff(array_column($shown, 'name'), $selected) === []) aria-label="{{ __('Vybrat vše') }}" class="rounded border-gray-300"></th>
                            <th class="py-2 pe-3 font-medium">{{ __('Balíček') }}</th>
                            <th class="py-2 pe-3 font-medium">{{ __('Verze') }}</th>
                            <th class="py-2 pe-4 sm:pe-6"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($shown as $p)
                            <tr wire:key="u-{{ $p['name'] }}" @class(['bg-primary-50/50 dark:bg-primary-500/5' => in_array($p['name'], $selected, true)])>
                                <td class="py-2 ps-4 sm:ps-6"><input type="checkbox" wire:model.live="selected" value="{{ $p['name'] }}" aria-label="{{ $p['name'] }}" class="rounded border-gray-300"></td>
                                <td class="py-2 pe-3">
                                    <span class="font-mono text-xs font-medium">{{ $p['name'] }}</span>
                                    @if ($p['security'])<x-wire::badge color="danger">{{ __('bezpečnostní') }}</x-wire::badge>@endif
                                </td>
                                <td class="py-2 pe-3 font-mono text-xs">
                                    <span class="text-gray-500 dark:text-gray-400">{{ $p['from'] ?: '—' }}</span>
                                    <span class="px-1 text-gray-500 dark:text-gray-400">→</span>
                                    <span>{{ $p['to'] }}</span>
                                </td>
                                <td class="whitespace-nowrap py-2 pe-4 text-right sm:pe-6">
                                    <x-wire::button size="xs" color="gray" outlined wire:click="upgradeOne({{ \Illuminate\Support\Js::from($p['name']) }})" wire:loading.attr="disabled" wire:target="upgradeOne({{ \Illuminate\Support\Js::from($p['name']) }})" :disabled="$busy"><x-panel.spinner :target="'upgradeOne('.\Illuminate\Support\Js::from($p['name']).')'" :busy="$busy && in_array($p['name'], $upgrading, true)" />{{ __('Aktualizovat') }}</x-wire::button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    @include('partials.vulnerabilities')

    <x-wire::section :heading="__('Automaticky')">
        <dl class="grid gap-4 text-sm sm:grid-cols-3">
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Bezpečnostní aktualizace') }}</dt>
                <dd class="mt-1 flex items-center gap-2">
                    <x-wire::badge :color="($updates['auto_security'] ?? false) ? 'success' : 'gray'">{{ ($updates['auto_security'] ?? false) ? __('zapnuto (denně)') : __('vypnuto') }}</x-wire::badge>
                    <x-wire::button size="xs" color="gray" outlined wire:click="toggleAuto" wire:loading.attr="disabled" wire:target="toggleAuto" :disabled="isset($backgroundJobs['updates-auto'])"><x-panel.spinner target="toggleAuto" :busy="isset($backgroundJobs['updates-auto'])" />{{ ($updates['auto_security'] ?? false) ? __('Vypnout') : __('Zapnout') }}</x-wire::button>
                </dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">{{ __('Restart po aktualizaci') }}</dt>
                <dd class="mt-1"><x-wire::badge :color="($updates['auto_reboot'] ?? false) ? 'success' : 'gray'">{{ ($updates['auto_reboot'] ?? false) ? __('v :time, když je potřeba', ['time' => $updates['auto_reboot_time'] ?: '04:00']) : __('vypnuto') }}</x-wire::badge></dd>
            </div>
            @if ($updates['booted_at'] ?? null)
                <div>
                    <dt class="text-gray-500 dark:text-gray-400">{{ __('Server běží od') }}</dt>
                    <dd class="mt-1">{{ \App\Livewire\Pages\UpdatesPage::at($updates['booted_at']) }}</dd>
                </div>
            @endif
        </dl>
    </x-wire::section>
</div>
