<div class="space-y-4 sm:space-y-6">
    <p class="text-sm text-gray-500 dark:text-gray-400">
        <a href="{{ \App\Livewire\Pages\StoragePage::url() }}" class="text-primary-600 hover:underline dark:text-primary-400">{{ __('Disky a úložiště') }}</a>
        · {{ __('Složky, ve kterých má WSPanel databáze, poštu a zálohy, otevřít nejde.') }}
    </p>
    @livewire(\App\Livewire\Server\DiskFiles::class, ['disk' => $disk], key('disk-files-'.$disk))
</div>
