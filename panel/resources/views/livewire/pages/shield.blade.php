@use('App\Actions\Security\ManageShield')
@use('App\Livewire\Pages\ShieldPage')
@php($strict = $status['strict'] ?? [])
@php($input = 'w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5')
<div class="space-y-6">
    @if ($error)
        <x-panel.agent-error :error="$error" />
    @endif

    @foreach ($status['attacks'] ?? [] as $a)
        <x-wire::callout color="danger" :heading="__('Útok na :domain', ['domain' => $a['domain']])" wire:key="attack-{{ $a['domain'] }}">
            <p>{{ __('Od :time, nejvíc :n požadavků za minutu z :c adres.', ['time' => ShieldPage::at($a['since']), 'n' => $a['peak'], 'c' => $a['clients']]) }}</p>
            @unless (isset($strict[$a['domain']]) || isset($strict['*']))
                <div class="mt-3"><x-wire::button size="sm" color="danger" wire:click="strict({{ \Illuminate\Support\Js::from($a['domain']) }}, true)">{{ __('Zapnout režim Pod útokem') }}</x-wire::button></div>
            @endunless
        </x-wire::callout>
    @endforeach

    <x-panel.card :heading="__('Ochrana webů')" :description="__('Sleduje požadavky na weby a pozná, kdo jich posílá příliš mnoho, skenuje web nebo zkouší hesla. Blokuje ve firewallu, jen porty 80 a 443 a jen na čas.')">
        <x-slot:status><x-wire::badge :color="$enabled ? 'success' : 'gray'">{{ $enabled ? __('zapnuto') : __('vypnuto') }}</x-wire::badge></x-slot:status>
        <x-slot:buttons>
            @if ($enabled)
                <x-wire::button size="sm" color="gray" outlined wire:click="edit">{{ __('Limity a výjimky') }}</x-wire::button>
                @if (isset($strict['*']))
                    <x-wire::button size="sm" color="gray" outlined wire:click="strict('*', false)">{{ __('Ukončit Pod útokem') }}</x-wire::button>
                @else
                    <x-wire::button size="sm" color="danger" outlined wire:click="strict('*', true)" wire:confirm="{{ __('Na hodinu zpřísnit limity na čtvrtinu a blokovat u všech webů?') }}">{{ __('Pod útokem: všechny weby') }}</x-wire::button>
                @endif
                <x-wire::button size="sm" color="gray" outlined wire:click="disable" wire:confirm="{{ __('Vypnout ochranu a odblokovat všechny adresy?') }}">{{ __('Vypnout') }}</x-wire::button>
            @else
                <x-wire::button size="sm" wire:click="enable">{{ __('Zapnout') }}</x-wire::button>
            @endif
        </x-slot:buttons>
        <p class="text-sm text-gray-600 dark:text-gray-300">
            @if (isset($strict['*']))
                {{ __('Režim Pod útokem platí pro všechny weby do :time.', ['time' => ShieldPage::at($strict['*'])]) }}
            @elseif ($enabled)
                {{ __('Nový web začíná v režimu Jen hlásí. Zablokovaná adresa se nedostane na žádný web serveru.') }}
            @else
                {{ __('Po zapnutí jen hlásí, nikoho neblokuje. Velký útok, který zahltí linku, server sám nezastaví.') }}
            @endif
        </p>
    </x-panel.card>

    @if ($enabled)
        <x-wire::section :heading="__('Weby')" :description="__('Nejdřív nechte web pár dní jen hlásit a podívejte se, koho by ochrana zablokovala.')">
            @php($sites = $this->sites())
            @if ($sites === [])
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím žádný web.') }}</p>
            @else
                <div class="mb-3 flex flex-wrap gap-2">
                    <x-wire::button size="xs" color="gray" outlined wire:click="setAll('report')">{{ __('Všechny jen hlásit') }}</x-wire::button>
                    <x-wire::button size="xs" color="gray" outlined wire:click="setAll('block')" wire:confirm="{{ __('Zapnout blokování u všech webů?') }}">{{ __('Všechny blokovat') }}</x-wire::button>
                </div>
                <ul class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($sites as $site)
                        <li class="flex flex-wrap items-center justify-between gap-3 py-2" wire:key="site-{{ $site->id }}">
                            <span class="min-w-0 break-all text-sm">{{ $site->domain }}
                                @if (isset($strict[$site->domain]))
                                    <x-wire::badge color="danger">{{ __('Pod útokem do :time', ['time' => ShieldPage::at($strict[$site->domain])]) }}</x-wire::badge>
                                @endif
                            </span>
                            <span class="flex items-center gap-2">
                                <select aria-label="{{ __('Režim ochrany: :domain', ['domain' => $site->domain]) }}" wire:change="setMode({{ $site->id }}, $event.target.value)" class="rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                                    @foreach (ManageShield::MODES as $mode)
                                        <option value="{{ $mode }}" @selected(($modes[$site->id] ?? 'report') === $mode)>{{ ManageShield::modeLabel($mode) }}</option>
                                    @endforeach
                                </select>
                                @if (isset($strict[$site->domain]))
                                    <x-wire::button size="xs" color="gray" outlined wire:click="strict({{ \Illuminate\Support\Js::from($site->domain) }}, false)">{{ __('Ukončit Pod útokem') }}</x-wire::button>
                                @else
                                    <x-wire::button size="xs" color="danger" outlined wire:click="strict({{ \Illuminate\Support\Js::from($site->domain) }}, true)" wire:confirm="{{ __('Na hodinu zpřísnit limity na čtvrtinu a blokovat na webu :domain?', ['domain' => $site->domain]) }}">{{ __('Pod útokem') }}</x-wire::button>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-wire::section>

        <x-wire::section :heading="__('Teď zablokované')" :description="__('Kdo se po odblokování vrátí, je zablokovaný na čtyřnásobek času, nejvýš na den.')">
            @forelse ($status['blocks'] ?? [] as $b)
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 py-2 text-sm last:border-0 dark:border-white/5" wire:key="block-{{ $b['prefix'] }}">
                    <span class="min-w-0"><span class="font-mono text-xs">{{ ShieldPage::address($b['prefix']) }}</span>
                        <span class="text-gray-500 dark:text-gray-400">{{ $b['domain'] }} · {{ ManageShield::describe($b) }} · {{ __('do :time', ['time' => ShieldPage::at($b['until'])]) }}</span></span>
                    <x-wire::button size="xs" color="gray" outlined wire:click="unblock({{ \Illuminate\Support\Js::from($b['prefix']) }})">{{ __('Odblokovat') }}</x-wire::button>
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Žádná adresa teď není zablokovaná') }}.</p>
            @endforelse
        </x-wire::section>

        <x-wire::section :heading="__('Poslední události')" :description="__('Stejná adresa se hlásí nejvýš jednou za hodinu.')">
            @forelse ($status['events'] ?? [] as $i => $e)
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-gray-100 py-2 text-sm last:border-0 dark:border-white/5" wire:key="event-{{ $e['at'] }}-{{ $i }}">
                    <span class="text-gray-500 dark:text-gray-400">{{ ShieldPage::at($e['at']) }}</span>
                    <x-wire::badge :color="$e['blocked'] ? 'danger' : ($e['kind'] === 'attack' ? 'warning' : 'gray')">{{ $e['blocked'] ? __('zablokováno') : __('hlášení') }}</x-wire::badge>
                    @if (($e['prefix'] ?? '') !== '')<span class="font-mono text-xs">{{ ShieldPage::address($e['prefix']) }}</span>@endif
                    <span>{{ $e['domain'] }} · {{ ManageShield::describe($e) }}</span>
                </div>
            @empty
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Zatím nic podezřelého.') }}</p>
            @endforelse
        </x-wire::section>
    @endif

    <x-wire-modals::modal wire:model="formOpen" id="shield-form" :heading="__('Limity a výjimky')" width="lg">
        <form id="shield-limits" wire:submit="saveLimits" class="space-y-4">
            @foreach ([
                'requests' => [__('Požadavků z jedné adresy za minutu'), __('Obrázky, styly a skripty se počítají desetinou. Síť smí pětkrát tolik.')],
                'scans' => [__('Neexistujících adres za minutu'), __('Různé adresy, na které web odpoví chybou. Typické cíle skenerů se počítají pětkrát.')],
                'logins' => [__('Pokusů o přihlášení za minutu'), __('Odeslání formuláře na adresy jako /login nebo /wp-login.php.')],
                'attack' => [__('Útok: požadavků na celý web za minutu'), __('Aspoň z 50 adres a pětkrát víc, než je na webu běžné.')],
                'minutes' => [__('První zablokování trvá (minuty)'), ''],
            ] as $key => [$label, $hint])
                <div wire:key="limit-{{ $key }}">
                    <label for="limit-{{ $key }}" class="mb-1 block text-sm font-medium">{{ $label }}</label>
                    <input id="limit-{{ $key }}" type="number" min="{{ ManageShield::BOUNDS[$key][0] }}" max="{{ ManageShield::BOUNDS[$key][1] }}" wire:model="limits.{{ $key }}" class="{{ $input }}">
                    @if ($hint !== '')<p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $hint }}</p>@endif
                    @error('limits.'.$key)<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                </div>
            @endforeach
            <div>
                <label for="shield-allow" class="mb-1 block text-sm font-medium">{{ __('Nikdy neblokovat') }}</label>
                <textarea id="shield-allow" rows="4" wire:model="allow" placeholder="203.0.113.7&#10;198.51.100.0/24" class="{{ $input }} font-mono"></textarea>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ __('Adresy a sítě, každá na vlastní řádek: kancelář, monitoring, vlastní proxy před serverem. Místní síť, adresy s přístupem do panelu a Cloudflare se neblokují nikdy.') }}</p>
                @error('allow')<p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
            </div>
        </form>
        <x-slot:footer>
            <div class="flex justify-end gap-2">
                <x-wire::button type="button" color="gray" outlined wire:click="$set('formOpen', false)">{{ __('Zrušit') }}</x-wire::button>
                <x-wire::button type="submit" form="shield-limits">{{ __('Uložit') }}</x-wire::button>
            </div>
        </x-slot:footer>
    </x-wire-modals::modal>
</div>
