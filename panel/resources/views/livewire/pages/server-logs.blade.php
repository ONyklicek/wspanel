<div class="space-y-4" @if ($follow) wire:poll.5s @endif>
    @php(['lines' => $lines, 'missing' => $missing, 'error' => $error] = $this->records())
    <x-wire::section :heading="__('Záznamy')" :description="__('Záznamy služeb serveru z journalu, nejnovější dole. Logy jednotlivých webů jsou na jejich detailu.')">
        <div class="mb-3 flex flex-wrap items-center gap-3">
            <select wire:model.live="source" aria-label="{{ __('Zdroj') }}" class="rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5">
                @foreach (\App\Livewire\Pages\ServerLogsPage::SOURCES as $key => $label)
                    <option value="{{ $key }}">{{ __($label) }}</option>
                @endforeach
            </select>
            <select wire:model.live="since" aria-label="{{ __('Období') }}" class="rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5">
                @foreach (['15m' => __('posledních 15 minut'), '1h' => __('poslední hodina'), '24h' => __('posledních 24 hodin'), '7d' => __('posledních 7 dní')] as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <select wire:model.live="priority" aria-label="{{ __('Závažnost') }}" class="rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5">
                <option value="all">{{ __('vše') }}</option>
                <option value="warning">{{ __('varování a chyby') }}</option>
                <option value="err">{{ __('jen chyby') }}</option>
            </select>
            <input type="search" wire:model.live.debounce.500ms="filter" maxlength="200" placeholder="{{ __('Hledat (adresa, ID zprávy, IP…)') }}"
                   class="min-w-40 flex-1 rounded-lg border-gray-300 text-sm shadow-sm dark:border-white/10 dark:bg-white/5" />
            <label class="flex items-center gap-2 text-sm">
                <input type="checkbox" wire:model.live="follow" class="rounded border-gray-300 dark:border-white/10 dark:bg-white/5" />
                {{ __('Sledovat živě') }}
            </label>
            <x-wire::button wire:click="$refresh" color="gray" outlined icon="outline:arrow-path">{{ __('Obnovit') }}</x-wire::button>
        </div>
        @if ($error)
            <p class="text-sm text-red-600 dark:text-red-400">{{ $error }}</p>
        @else
            <p class="mb-2 text-xs text-gray-500 dark:text-gray-400">{{ \App\Support\Lang::count(count($lines), ':count záznam', ':count záznamy', ':count záznamů') }}{{ count($lines) >= 1000 ? __(' (zobrazeno posledních 1000)') : '' }}</p>
            @include('livewire.sites.log-text', ['text' => $lines !== [] ? implode("\n", $lines) : ($missing ? __('Tato služba není na serveru nainstalovaná.') : __('V tomto období nic.'))])
        @endif
    </x-wire::section>
</div>
