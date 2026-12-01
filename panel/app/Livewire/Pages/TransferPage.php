<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManageTransfer;
use App\Livewire\Concerns\TranslatesPageText;
use App\Models\SiteTransfer;
use App\Services\Agent\AgentException;
use App\Support\Toast;
use App\Wire\Actions\Action;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use NyonCode\WireForms\Components\CheckboxList;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WirePanels\Pages\Page;

/**
 * Server → Přenos webů: sites move from one WSPanel server to another. On
 * the old server a transfer is offered for the new one's address (a code);
 * on the new one the code connects, its sites are chosen, copied in the
 * background, synced again as needed and switched over.
 */
class TransferPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.transfer';

    /** Server-wide: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'Přenos webů';

    protected static ?string $slug = 'transfer';

    protected static ?string $navigationLabel = 'Přenos webů';

    protected static ?string $navigationIcon = 'outline:truck';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 47;

    /** @var array<string, mixed> */
    public array $state = [];

    /** @var array<string, mixed> */
    public array $source = [];

    public ?string $error = null;

    public ?string $sourceError = null;

    public function mount(): void
    {
        $this->refreshState();
        $this->refreshSource();
    }

    public function refreshState(): void
    {
        try {
            $this->state = app(ManageTransfer::class)->status();
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function refreshSource(): void
    {
        $this->source = [];
        $this->sourceError = null;
        if (empty($this->state['source'])) {
            return;
        }
        try {
            $this->source = app(ManageTransfer::class)->source();
        } catch (AgentException $e) {
            $this->sourceError = $e->getMessage();
        }
    }

    /** @return Collection<int, SiteTransfer> */
    public function transfers(): Collection
    {
        return SiteTransfer::query()->latest('id')->get();
    }

    /** @return list<array<string, mixed>> */
    public function sourceSites(): array
    {
        if (empty($this->state['source'])) {
            return [];
        }

        return rescue(fn () => app(ManageTransfer::class)->sourceSites(), [], report: false);
    }

    public function stepLabel(SiteTransfer $t): string
    {
        $step = (string) $t->currentStep();
        [$name, $arg] = array_pad(explode(':', $step, 2), 2, '');
        $label = __(ManageTransfer::STEPS[$name] ?? $name);

        return $name === 'db' ? $label.' '.substr($arg, strpos($arg, ':') + 1) : $label;
    }

    public function statusColor(string $status): string
    {
        return match ($status) {
            'synced' => 'info',
            'switched' => 'warning',
            'done' => 'success',
            'failed' => 'danger',
            default => 'gray',
        };
    }

    public function ago(mixed $at): string
    {
        return $at ? Carbon::parse($at)->diffForHumans() : '—';
    }

    // ------------------------------------------------------------ per transfer

    public function sync(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => app(ManageTransfer::class)->sync($t), __('Synchronizace začala'));
    }

    public function switchOver(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => app(ManageTransfer::class)->switchOver($t), __('Přepnutí začalo'));
    }

    public function cancelSwitch(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => app(ManageTransfer::class)->cancelSwitch($t), __('Web zase obsluhuje zdrojový server'));
    }

    public function retry(int $id): void
    {
        $this->each($id, fn (SiteTransfer $t) => app(ManageTransfer::class)->retry($t), __('Přenos pokračuje'));
    }

    public function finish(int $id, bool $force = false): void
    {
        $t = SiteTransfer::find($id);
        if ($t === null) {
            return;
        }
        try {
            if (app(ManageTransfer::class)->finish($t, $force)) {
                Toast::success(__('Přenos :domain dokončen', ['domain' => $t->domain]), __('Web si vystaví vlastní certifikát.'));
            } elseif ($force) {
                Toast::success(__('Přenos :domain dokončen', ['domain' => $t->domain]));
            } else {
                Toast::warning(__('Doména ještě neukazuje na tento server'), __('Změňte záznamy A/AAAA domény :domain na adresu tohoto serveru, nebo dokončete přenos i tak.', ['domain' => $t->domain]));
            }
        } catch (AgentException $e) {
            Toast::error(__('Přenos nejde dokončit'), $e->getMessage());
        }
    }

    public function forget(int $id): void
    {
        $t = SiteTransfer::find($id);
        if ($t !== null && ! $t->isBusy()) {
            $t->delete();
        }
    }

    private function each(int $id, callable $fn, string $ok): void
    {
        $t = SiteTransfer::find($id);
        if ($t === null) {
            return;
        }
        try {
            $fn($t);
            Toast::success($ok);
        } catch (AgentException $e) {
            Toast::error(__('Nejde to'), $e->getMessage());
        }
    }

    protected function headerActions(): array
    {
        $m = fn () => app(ManageTransfer::class);
        $connected = ! empty($this->state['source']);

        return [
            Action::make('begin')
                ->label(__('Přenést weby sem'))
                ->icon('outline:arrow-down-tray')
                ->visible($connected)
                ->slideOver()
                ->modalHeading(__('Přenést weby z :server', ['server' => (string) ($this->state['source']['name'] ?? $this->state['source']['address'] ?? '')]))
                ->modalDescription(__('Weby se zkopírují na pozadí i s klientem, databázemi, soubory, nastavením, workery a cronem. Na zdrojovém serveru dál běží, dokud je nepřepnete.'))
                ->form(fn () => [
                    CheckboxList::make('domains')->label(__('Weby'))->required()
                        ->options(collect($this->sourceSites())->reject(fn ($s) => $s['here'] || ($s['moved_to'] ?? '') !== '')->mapWithKeys(fn ($s) => [$s['domain'] => $s['domain'].' ('.$s['framework'].', '.$s['mode'].')'])->all()),
                ])
                ->modalSubmitActionLabel(__('Přenést'))
                ->action(function (array $data) use ($m) {
                    try {
                        $n = count($m()->begin(array_values((array) $data['domains'])));
                        Toast::success(trans_choice('{1} Přenos začal|[2,*] Začal přenos :count webů', $n, ['count' => $n]));
                    } catch (AgentException $e) {
                        Toast::error(__('Přenos nezačal'), $e->getMessage());
                    }
                }),
            Action::make('connect')
                ->label(__('Připojit zdrojový server'))
                ->icon('outline:link')
                ->visible(! $connected)
                ->slideOver()
                ->modalHeading(__('Připojit server, ze kterého weby přijdou'))
                ->modalDescription(__('Na starém serveru otevřete Server → Přenos webů → Nabídnout přenos, zadejte adresu tohoto serveru a opište sem kód. Spojení je šifrované a ověřené oběma stranami.'))
                ->form([
                    TextInput::make('address')->label(__('Adresa zdrojového serveru'))->required()->placeholder('203.0.113.10')->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port'))->integer()->default(ManageTransfer::DEFAULT_PORT)->rules(['nullable', 'integer', 'between:1,65535']),
                    TextInput::make('code')->label(__('Kód přenosu'))->required()->placeholder('WSPT1-…')->rules(['required', 'regex:/^WSPT1-[A-Z2-7]+-[A-Z2-7]+$/i']),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $m()->connect((string) $data['address'], (int) ($data['port'] ?: ManageTransfer::DEFAULT_PORT), (string) $data['code']);
                        Toast::success(__('Zdrojový server připojen'));
                    } catch (AgentException $e) {
                        Toast::error(__('Připojení se nepodařilo'), $e->getMessage());
                    }
                    $this->refreshState();
                    $this->refreshSource();
                }),
            Action::make('disconnect')
                ->label(__('Odpojit zdroj'))
                ->icon('outline:link-slash')
                ->color('gray')
                ->visible($connected)
                ->requiresConfirmation()
                ->modalDescription(__('Server zapomene zdroj a jeho port se pro tento server zavře. Přenesené weby tu zůstanou; přepnuté weby zdroj dál přeposílá sem, dokud je tam správce neodebere.'))
                ->action(function () use ($m) {
                    try {
                        $m()->disconnect();
                        Toast::success(__('Zdroj odpojen'));
                    } catch (AgentException $e) {
                        Toast::error(__('Odpojit nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                    $this->refreshSource();
                }),
            Action::make('offer')
                ->label(__('Nabídnout přenos'))
                ->icon('outline:arrow-up-tray')
                ->color('gray')
                ->slideOver()
                ->modalHeading(__('Nabídnout weby tohoto serveru jinému'))
                ->modalDescription(__('Pro adresu nového serveru se otevře port přenosu a vznikne jednorázový kód (platí 24 hodin). Nový server s ním uvidí weby tohoto serveru a může si je zkopírovat; tento server mu data jen posílá.'))
                ->form([
                    TextInput::make('allow')->label(__('Adresa nového serveru'))->required()->placeholder('198.51.100.20')
                        ->helperText(__('Adresa, ze které se nový server připojí (jeho veřejná IP, v LAN jeho vnitřní).'))->rules(['required', 'max:253']),
                    TextInput::make('port')->label(__('Port přenosu'))->integer()->default(ManageTransfer::DEFAULT_PORT)->rules(['nullable', 'integer', 'between:1024,65535']),
                ])
                ->action(function (array $data) use ($m) {
                    try {
                        $out = $m()->offer((string) $data['allow'], (int) ($data['port'] ?: ManageTransfer::DEFAULT_PORT));
                        Toast::secret(__('Kód přenosu pro :allow (platí 24 hodin)', ['allow' => $out['allow']]), (string) $out['code']);
                    } catch (AgentException $e) {
                        Toast::error(__('Přenos se nepodařilo nabídnout'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
            Action::make('revokeAll')
                ->label(__('Zrušit nabídku'))
                ->icon('outline:no-symbol')
                ->color('danger')
                ->visible(! empty($this->state['offer']) || ! empty($this->state['targets']))
                ->requiresConfirmation()
                ->modalDescription(__('Kód přestane platit, připojené servery už nic nedostanou a port přenosu se zavře. Přepnuté weby se dál přeposílají.'))
                ->form([Toggle::make('confirm')->label(__('Ano, odpojit všechny nové servery'))->rules(['accepted'])])
                ->action(function () use ($m) {
                    try {
                        $m()->revoke();
                        Toast::success(__('Nabídka zrušena'));
                    } catch (AgentException $e) {
                        Toast::error(__('Zrušit nejde'), $e->getMessage());
                    }
                    $this->refreshState();
                }),
        ];
    }
}
