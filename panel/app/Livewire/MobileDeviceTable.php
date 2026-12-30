<?php

namespace App\Livewire;

use App\Actions\Mobile\ManageMobileDevices;
use App\Enums\DeviceAbility;
use App\Models\MobileDevice;
use App\Models\MobilePairing;
use App\Services\Mobile\PushRelay;
use App\Support\ServerTime;
use App\Support\Toast;
use App\Wire\Actions\Action;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;
use NyonCode\WireForms\Components\Radio;
use NyonCode\WireForms\Components\TextInput;
use NyonCode\WireTable\Columns\BadgeColumn;
use NyonCode\WireTable\Columns\TextColumn;
use NyonCode\WireTable\Concerns\WithTable;
use NyonCode\WireTable\Table;

/** The signed-in user's phones: pairing with a QR code, confirming, removing. */
class MobileDeviceTable extends Component
{
    use WithTable;

    #[Locked]
    public ?int $pairingId = null;

    /** What the QR code says; only in the browser of the person pairing. */
    #[Locked]
    public string $uri = '';

    public function boot(): void
    {
        abort_unless(Gate::allows('mobile'), 404);
    }

    /** The QR code on the screen: until a phone scans it or its time is up. */
    public function pairing(): ?MobilePairing
    {
        return $this->pairingId === null ? null : MobilePairing::query()->where('user_id', auth()->id())
            ->whereNull('used_at')->where('expires_at', '>', now())->find($this->pairingId);
    }

    /** @return Collection<int, MobileDevice> */
    public function pending(): Collection
    {
        return MobileDevice::query()->pending()->latest()->get();
    }

    public function qr(): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(360, 2), new SvgImageBackEnd)))->writeString($this->uri);

        return trim(substr($svg, (int) strpos($svg, "\n") + 1)); // without the XML declaration
    }

    public function approve(string $id): void
    {
        $device = MobileDevice::query()->pending()->find($id);
        if ($device === null) {
            Toast::error(__('Telefon už na potvrzení nečeká'), __('Zobrazte nový QR kód a zkuste to znovu.'));

            return;
        }
        app(ManageMobileDevices::class)->approve($device);
        $this->reset('pairingId', 'uri');
        Toast::success(__('Telefon :name připojen', ['name' => $device->name]));
    }

    public function cancel(): void
    {
        app(ManageMobileDevices::class)->cancel(auth()->user());
        $this->reset('pairingId', 'uri');
    }

    public function table(Table $table): Table
    {
        return $table
            ->stackedOnMobile()
            ->query(MobileDevice::query()->active())
            ->columns([
                TextColumn::make('name')->label(__('Telefon'))->weight('medium')
                    ->description(fn (MobileDevice $d) => implode(' · ', array_filter([$d->platform === 'ios' ? 'iOS' : 'Android', $d->model, $d->app_version]))),
                BadgeColumn::make('ability')->label(__('Smí'))->state(fn (MobileDevice $d) => $d->ability->getLabel())
                    ->colorUsing(fn ($state) => collect(DeviceAbility::cases())->first(fn (DeviceAbility $a) => $a->getLabel() === $state)?->getColor() ?? 'gray'),
                TextColumn::make('last_used_at')->label(__('Naposledy'))->formatStateUsing(fn ($state) => $state?->diffForHumans() ?? __('nepoužit'))
                    ->description(fn (MobileDevice $d) => $d->last_ip),
                BadgeColumn::make('push')->label(__('Notifikace'))->visible(fn () => PushRelay::url() !== null)
                    ->state(fn (MobileDevice $d) => $d->hasPush() ? ($d->push_error === null ? __('zapnuto') : __('nedoručeno')) : __('vypnuto'))
                    ->colors([__('zapnuto') => 'success', __('nedoručeno') => 'warning', __('vypnuto') => 'gray'])
                    ->tooltip(fn (MobileDevice $d) => $d->push_error),
                TextColumn::make('approved_at')->label(__('Připojen'))->formatStateUsing(fn ($state) => $state === null ? null : ServerTime::at($state)->format('j. n. Y')),
            ])
            ->headerActions([
                Action::make('pair')->label(__('Připojit telefon'))->icon('outline:qr-code')
                    ->modalDescription(__('Zobrazí QR kód, který platí pět minut a pro jeden telefon.'))
                    ->form([
                        Radio::make('ability')->label(__('Telefon smí'))
                            ->options(collect(DeviceAbility::cases())->mapWithKeys(fn (DeviceAbility $a) => [$a->value => $a->getLabel()])->all())
                            ->default(DeviceAbility::Operate->value)->rules(['in:read,operate,manage'])->required(),
                        TextInput::make('password')->label(__('Vaše heslo do panelu'))->password()->required()->rules(['string', 'max:200']),
                    ])
                    ->action(function (array $data) {
                        $this->startPairing(DeviceAbility::from($data['ability']), (string) $data['password']);
                    }),
            ])
            ->actions([
                Action::make('revoke')->label(__('Odebrat'))->icon('outline:trash')->color('danger')->requiresConfirmation()
                    ->modalHeading(fn (MobileDevice $record) => __('Odebrat telefon :name?', ['name' => $record->name]))
                    ->modalDescription(__('Telefon se k panelu hned přestane dostávat. Znovu ho připojíte novým QR kódem.'))
                    ->action(function (MobileDevice $record) {
                        app(ManageMobileDevices::class)->revoke($record);
                        Toast::success(__('Telefon odebrán'));
                    }),
            ])
            ->emptyState(__('Zatím žádný telefon'), __('Připojte telefon QR kódem z aplikace WSPanel.'), 'outline:device-phone-mobile')
            ->searchable(false)
            ->paginated(false);
    }

    /** With the password again: a panel left open must not be enough to pair a phone. */
    private function startPairing(DeviceAbility $ability, string $password): void
    {
        $user = auth()->user();
        $key = 'mobile-pair:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            Toast::error(__('Příliš mnoho pokusů'), __('Zkuste to znovu za chvíli.'));

            return;
        }
        if (! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($key, 300);
            Toast::error(__('Heslo nesouhlasí'));

            return;
        }
        RateLimiter::clear($key);
        try {
            $started = app(ManageMobileDevices::class)->start($user, $ability);
        } catch (AuthorizationException $e) {
            Toast::error(__('Telefon nejde připojit'), $e->getMessage());

            return;
        }
        $this->pairingId = $started['pairing']->id;
        $this->uri = $started['uri'];
    }

    public function render(): View
    {
        return view('livewire.mobile-device-table', ['pairing' => $this->pairing(), 'pending' => $this->pending()]);
    }
}
