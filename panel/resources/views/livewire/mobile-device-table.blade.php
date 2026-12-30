<div class="space-y-4" @if ($pairing || $pending->isNotEmpty()) wire:poll.2s @endif>
    @foreach ($pending as $device)
        <x-wire::section wire:key="pending-{{ $device->id }}" :heading="__('Telefon :name čeká na potvrzení', ['name' => $device->name])" :description="__('Potvrďte jen tehdy, když aplikace v telefonu ukazuje stejný kód.')">
            <p class="font-mono text-3xl font-semibold tracking-widest">{{ substr($device->verification_code, 0, 3) }} {{ substr($device->verification_code, 3) }}</p>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $device->ability->getLabel() }} · {{ $device->last_ip }}</p>
            <div class="mt-4 flex flex-wrap gap-2">
                <x-wire::button size="sm" wire:click="approve('{{ $device->id }}')">{{ __('Kód souhlasí, připojit') }}</x-wire::button>
                <x-wire::button size="sm" color="gray" outlined wire:click="cancel">{{ __('Odmítnout') }}</x-wire::button>
            </div>
        </x-wire::section>
    @endforeach

    @if ($pairing)
        <x-wire::section :heading="__('Naskenujte QR kód aplikací WSPanel')" :description="__('Platí do :time a jen pro jeden telefon. Nikomu ho neposílejte.', ['time' => \App\Support\ServerTime::at($pairing->expires_at)->format('H:i:s')])">
            <div class="inline-block rounded-lg bg-white p-2" role="img" aria-label="{{ __('QR kód pro připojení telefonu') }}">{!! $this->qr() !!}</div>
            <div class="mt-4 flex flex-wrap gap-2">
                <x-wire::button size="sm" color="gray" outlined :href="$uri">{{ __('Jsem na telefonu: otevřít aplikaci') }}</x-wire::button>
                <x-wire::button size="sm" color="gray" outlined wire:click="cancel">{{ __('Zrušit') }}</x-wire::button>
            </div>
        </x-wire::section>
    @elseif ($uri !== '' && $pending->isEmpty())
        <x-wire::callout color="warning" :heading="__('QR kód už neplatí')">{{ __('Zobrazte nový tlačítkem Připojit telefon.') }}</x-wire::callout>
    @endif

    <x-panel.table-section :heading="__('Připojené telefony')">
        {{ $this->table }}
    </x-panel.table-section>
</div>
