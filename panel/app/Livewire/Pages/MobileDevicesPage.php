<?php

namespace App\Livewire\Pages;

use App\Livewire\Concerns\TranslatesPageText;
use NyonCode\WirePanels\Pages\Page;

/** The signed-in user's phones (the mobile app), while the module is on. */
class MobileDevicesPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.mobile-devices';

    protected static ?string $permission = 'mobile';

    protected ?string $title = 'Mobilní aplikace';

    protected static ?string $slug = 'mobile-devices';

    protected static ?string $navigationLabel = 'Mobilní aplikace';

    protected static ?string $navigationIcon = 'outline:device-phone-mobile';

    protected static ?string $navigationGroup = 'account';

    protected static int $navigationSort = 15;
}
