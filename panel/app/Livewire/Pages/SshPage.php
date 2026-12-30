<?php

namespace App\Livewire\Pages;

use App\Actions\Security\SshLogins;
use App\Livewire\Concerns\TranslatesPageText;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use NyonCode\WirePanels\Pages\Page;

/** Who is connected to the server over SSH, ending it, and the last day's sign-ins. */
class SshPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.ssh';

    protected static ?string $permission = 'admin';

    protected ?string $title = 'Přihlášení přes SSH';

    protected static ?string $slug = 'ssh';

    protected static ?string $navigationLabel = 'SSH';

    protected static ?string $navigationIcon = 'outline:command-line';

    protected static ?string $navigationGroup = 'security';

    protected static int $navigationSort = 25;

    /** How many sign-ins the page shows. */
    private const SHOWN = 100;

    /** @var list<array<string, mixed>> */
    public array $sessions = [];

    /** @var list<array<string, mixed>> */
    public array $logins = [];

    public ?string $error = null;

    public function mount(): void
    {
        $this->load();
    }

    public function load(): void
    {
        try {
            $ssh = app(SshLogins::class);
            $this->sessions = $ssh->sessions();
            $this->logins = array_slice($ssh->recent(), 0, self::SHOWN);
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function end(string $id, int $leader): void
    {
        try {
            app(SshLogins::class)->end($id, $leader);
            Toast::success(__('Spojení ukončeno'));
        } catch (AgentException $e) {
            Toast::error(__('Spojení se nepodařilo ukončit'), $e->getMessage());
        }
        $this->load();
    }
}
