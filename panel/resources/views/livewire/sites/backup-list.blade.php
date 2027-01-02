<div class="space-y-3">
    <p class="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-300">
        <x-wire::icon name="outline:clock" class="h-4 w-4 shrink-0 text-gray-400" />
        {{ $this->scheduleLabel() }}
    </p>
    @if ($test = $this->restoreTest())
        <p @class(['flex items-center gap-2 text-sm', 'text-gray-600 dark:text-gray-300' => $test['ok'], 'text-red-700 dark:text-red-400' => ! $test['ok']])>
            <x-wire::icon :name="$test['ok'] ? 'outline:check-badge' : 'outline:exclamation-triangle'" :class="'h-4 w-4 shrink-0 '.($test['ok'] ? 'text-green-600 dark:text-green-400' : '')" />
            {{ $test['text'] }}
        </p>
    @endif
    @if ($offsiteError)
        <p class="flex items-center gap-2 text-sm text-amber-700 dark:text-amber-400">
            <x-wire::icon name="outline:exclamation-triangle" class="h-4 w-4 shrink-0" />
            {{ __('Kopie v úložišti se nepodařilo načíst:') }} {{ $offsiteError }}
        </p>
    @elseif (! $offsite)
        <p class="text-sm text-gray-500 dark:text-gray-400">
            {{ __('Zálohy jsou jen na systémovém disku. Kopírování do úložiště nastavíte v') }} <a href="{{ \App\Livewire\Pages\OffsitePage::url() }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ __('Server → Úložiště záloh') }}</a>.
        </p>
    @endif
    {{ $this->table }}
</div>
