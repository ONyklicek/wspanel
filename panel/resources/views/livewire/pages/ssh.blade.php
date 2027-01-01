<div class="space-y-6" wire:poll.15s="load">
    @if ($error)
        <x-wire::callout color="danger" :heading="__('Agent neodpovídá')">{{ $error }}</x-wire::callout>
    @endif

    <x-wire::section :heading="__('Teď připojení')" :description="__('Ukončení odpojí i to, co ve spojení běží. Přihlásit se ale jde znovu: chcete-li tomu zabránit, odeberte klíč, změňte heslo nebo adresu zakažte ve firewallu.')">
        @if ($sessions === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Přes SSH teď není nikdo připojený.') }}</p>
        @else
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                @foreach ($sessions as $s)
                    <li wire:key="ssh-{{ $s['id'] }}-{{ $s['leader'] }}" class="flex flex-wrap items-center justify-between gap-3 py-2">
                        <div class="min-w-0">
                            <p class="font-medium text-gray-900 dark:text-white">{{ $s['user'] }} <span class="font-mono text-xs font-normal text-gray-500 dark:text-gray-400">{{ $s['address'] }}</span></p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ ($s['tty'] ?? '') !== '' ? __('terminál') : __('bez terminálu (SFTP, příkaz nebo tunel)') }}@if (($s['since'] ?? '') !== ''), {{ __('připojeno :ago', ['ago' => \Illuminate\Support\Carbon::parse($s['since'])->diffForHumans()]) }}@endif
                                @if (($s['site'] ?? '') !== '') · {{ __('web :site', ['site' => $s['site']]) }} @endif
                            </p>
                        </div>
                        <x-wire::button size="xs" color="danger" outlined wire:click="end({{ \Illuminate\Support\Js::from($s['id']) }}, {{ (int) $s['leader'] }})"
                            wire:confirm="{{ __('Ukončit spojení :user z adresy :address? Rozdělaná práce v něm skončí.', ['user' => $s['user'], 'address' => $s['address']]) }}">{{ __('Ukončit') }}</x-wire::button>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-wire::section>

    <x-wire::section :heading="__('Přihlášení za posledních 24 hodin')" :description="__('Upozornění na nové přihlášení zapnete v Účet → Notifikace volbou Přihlášení na server.')">
        @if ($logins === [])
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ __('Nikdo se nepřihlásil.') }}</p>
        @else
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/5">
                @foreach ($logins as $l)
                    <li wire:key="login-{{ $l['at'] }}-{{ $loop->index }}" class="flex flex-wrap items-baseline justify-between gap-x-3 py-2">
                        <span class="min-w-0"><span class="font-medium text-gray-900 dark:text-white">{{ $l['user'] }}</span> <span class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $l['address'] }}</span>@if (($l['site'] ?? '') !== '') <span class="text-xs text-gray-500 dark:text-gray-400">{{ __('web :site', ['site' => $l['site']]) }}</span>@endif</span>
                        <span class="text-xs text-gray-500 dark:text-gray-400">{{ \Illuminate\Support\Carbon::createFromTimestamp(intdiv($l['at'], 1000000), \App\Support\ServerTime::zone())->format('j. n. H:i:s') }}</span>
                        <span class="w-full break-all text-xs text-gray-500 dark:text-gray-400">{{ \App\Actions\Security\SshLogins::how($l) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-wire::section>
</div>
