<?php

namespace App\Livewire\Pages;

use App\Actions\Sites\ManageEnvironment;
use App\Actions\Sites\ManageSharedValues;
use App\Livewire\Concerns\TranslatesPageText;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\CurrentClient;
use App\Support\Toast;
use NyonCode\WirePanels\Pages\Page;

/** Values shared by more sites, used in their Prostředí as ${{ shared.NAME }}. */
class SharedValuesPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.shared-values';

    protected ?string $title = 'Společné hodnoty';

    protected static ?string $slug = 'shared-values';

    protected static ?string $navigationLabel = 'Společné hodnoty';

    protected static ?string $navigationIcon = 'outline:variable';

    protected static ?string $navigationGroup = 'hosting';

    protected static int $navigationSort = 35;

    /** @var list<array<string, mixed>> */
    public array $values = [];

    public ?string $error = null;

    public bool $formOpen = false;

    /** The value being edited (null = a new one). */
    public ?string $editing = null;

    public string $name = '';

    public string $value = '';

    public bool $secret = false;

    /** Was it secret: an empty value then means "leave it". */
    public bool $wasSecret = false;

    public bool $all = false;

    /** @var list<string> */
    public array $sites = [];

    public function mount(): void
    {
        $this->load();
    }

    public function isClient(): bool
    {
        return CurrentClient::restricted();
    }

    /** @return list<string> */
    public function siteOptions(): array
    {
        return Site::query()->orderBy('domain')->pluck('domain')->all();
    }

    public function load(): void
    {
        try {
            $this->values = app(ManageSharedValues::class)->list();
            $this->error = null;
        } catch (AgentException $e) {
            [$this->values, $this->error] = [[], $e->getMessage()];
        }
    }

    public function add(): void
    {
        $this->cancel();
        $this->formOpen = true;
    }

    public function edit(string $name): void
    {
        $v = collect($this->values)->firstWhere('name', $name);
        if ($v === null) {
            return;
        }
        $this->cancel();
        [$this->editing, $this->name, $this->value, $this->secret, $this->wasSecret, $this->all, $this->sites, $this->formOpen]
            = [$name, $name, (string) ($v['value'] ?? ''), (bool) $v['secret'], (bool) $v['secret'], (bool) $v['all'], array_values($v['sites'] ?? []), true];
    }

    public function cancel(): void
    {
        $this->reset('editing', 'name', 'value', 'secret', 'wasSecret', 'all', 'sites', 'formOpen');
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->name = trim($this->name);
        $keep = $this->editing !== null && $this->wasSecret && $this->value === '';
        $this->validate([
            'name' => ['required', 'regex:'.ManageSharedValues::NAME_RULE, function (string $a, mixed $v, \Closure $fail) {
                if ($this->editing === null && collect($this->values)->contains('name', $v)) {
                    $fail(__('Už existuje: upravte ji v seznamu.'));
                }
            }],
            'value' => [$keep && $this->secret ? 'nullable' : 'required', 'string', 'max:8192', 'not_regex:/[\r\n\x00]/'],
            'sites' => [$this->all ? 'nullable' : 'required', 'array'],
            'sites.*' => ['string', 'max:253'],
        ], ['name.regex' => __('Písmena, číslice a _, začíná písmenem.'), 'value.not_regex' => __('Jeden řádek.'), 'sites.required' => __('Vyberte aspoň jeden web.')],
            ['name' => __('název'), 'value' => __('hodnota')]);
        try {
            $name = $this->editing ?? $this->name;
            $out = app(ManageSharedValues::class)->set($name, $keep ? null : $this->value, $this->secret, $this->all, $this->sites);
            $changed = $out['sites'] === [] ? null : __('Přepsáno u webů: :sites', ['sites' => implode(', ', $out['sites'])]);
            $out['problems'] === []
                ? Toast::success(__('Společná hodnota :name uložena', ['name' => $name]), $changed)
                : Toast::error(__('Uloženo, ale u některých webů se nepřepsala'), implode("\n", $out['problems']));
            $this->cancel();
        } catch (AgentException $e) {
            Toast::error(__('Uložení selhalo'), $e->getMessage());
        }
        $this->load();
    }

    public function remove(string $name): void
    {
        try {
            app(ManageSharedValues::class)->remove($name);
            Toast::success(__(':key smazána', ['key' => $name]));
        } catch (AgentException $e) {
            Toast::error(__('Smazání selhalo'), $e->getMessage());
        }
        $this->load();
    }

    public static function reference(string $name): string
    {
        return ManageEnvironment::reference('shared.'.$name);
    }
}
