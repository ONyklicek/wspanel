<?php

namespace App\Livewire\Pages;

use App\Livewire\Concerns\TranslatesPageText;
use Livewire\Attributes\Locked;
use NyonCode\WirePanels\Pages\Page;

/** The files on one of the server's data disks; opened from Disky a úložiště. */
class DiskFilesPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.disk-files';

    /** Server-wide: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Soubory na disku';

    protected static ?string $slug = 'storage-files';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $disk = '';

    public function mount(): void
    {
        $this->disk = request()->string('disk')->toString();
        abort_if($this->disk === '', 404);
    }
}
