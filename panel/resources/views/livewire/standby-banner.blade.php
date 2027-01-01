{{-- Polled only on a server in a mirror; nothing is drawn while it serves. --}}
<div @if ($role !== '') wire:poll.10s="refresh" @endif>
    @if (in_array($role, ['standby', 'fenced'], true))
        <div class="mb-6" data-wire="mirror-standby-banner" aria-live="polite">
        <x-wire::callout color="info" icon="outline:square-2-stack"
                         :heading="$role === 'standby' ? __('Tento server je zrcadlo') : __('Tento server teď neobsluhuje weby')">
            <div class="flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                <p class="max-w-3xl">
                    @if ($role === 'standby')
                        {{ __('Spravujete tu server samotný (aktualizace, moduly, služby, zrcadlo). Weby, databáze a poštu spravujete na aktivním serveru: co by vzniklo tady, se při převzetí přepíše.') }}
                    @else
                        {{ __('Provoz se předává, nebo server čeká na potvrzení zrcadla. Weby, databáze a poštu teď neměňte; tento pruh se změní sám.') }}
                    @endif
                </p>
                @if ($url !== '')
                    <x-wire::button size="sm" :href="$url" icon="outline:arrow-top-right-on-square" class="shrink-0">{{ __('Otevřít panel aktivního serveru') }}</x-wire::button>
                @endif
            </div>
        </x-wire::callout>
        </div>
    @endif
</div>
