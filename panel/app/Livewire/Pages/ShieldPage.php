<?php

namespace App\Livewire\Pages;

use App\Actions\Security\ManageShield;
use App\Livewire\Concerns\StaysCurrent;
use App\Livewire\Concerns\TranslatesPageText;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\ServerTime;
use App\Support\Toast;
use Illuminate\Support\Carbon;
use NyonCode\WirePanels\Pages\Page;

/** Protection of the sites: limits, who is blocked and what happened. */
class ShieldPage extends Page
{
    use StaysCurrent;
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.shield';

    protected static ?string $permission = 'admin';

    protected ?string $title = 'Ochrana webů';

    protected static ?string $slug = 'shield';

    protected static ?string $navigationLabel = 'Ochrana webů';

    protected static ?string $navigationIcon = 'outline:shield-exclamation';

    protected static ?string $navigationGroup = 'security';

    protected static int $navigationSort = 15;

    /** How many of the last events are shown. */
    public const SHOWN = 50;

    public bool $enabled = false;

    /** @var array<int, string> mode by the site's id */
    public array $modes = [];

    /** @var array<string, int|string> */
    public array $limits = ManageShield::LIMITS;

    public string $allow = '';

    public bool $formOpen = false;

    /** @var array<string, mixed> */
    public array $status = [];

    public ?string $error = null;

    public function mount(): void
    {
        $this->load();
    }

    public function load(): void
    {
        $shield = app(ManageShield::class);
        $s = $shield->settings();
        $this->enabled = $s['enabled'];
        $this->modes = Site::acrossClients()->pluck('id')->mapWithKeys(fn (int $id) => [$id => $s['sites'][$id] ?? 'report'])->all();
        if (! $this->formOpen) {
            [$this->limits, $this->allow] = [$s['limits'], implode("\n", $s['allow'])];
        }
        try {
            $st = $s['enabled'] ? $shield->status() : [];
            $this->status = $st === [] ? [] : ['events' => array_slice($st['events'], 0, self::SHOWN)] + array_diff_key($st, ['config' => 1]);
            $this->error = null;
        } catch (AgentException $e) {
            [$this->status, $this->error] = [[], $e->getMessage()];
        }
    }

    /** @return list<Site> */
    public function sites(): array
    {
        return Site::acrossClients()->orderBy('domain')->get(['id', 'domain'])->all();
    }

    public function enable(): void
    {
        $this->attempt(fn (ManageShield $s) => $s->enable(request()->ip()), __('Ochrana webů zapnuta'), __('Zatím jen hlásí. Blokování zapnete u jednotlivých webů.'));
    }

    public function disable(): void
    {
        $this->attempt(fn (ManageShield $s) => $s->disable(), __('Ochrana webů vypnuta'));
    }

    public function setMode(int $id, string $mode): void
    {
        abort_unless(in_array($mode, ManageShield::MODES, true), 422);
        $site = Site::acrossClients()->findOrFail($id);
        $this->attempt(fn (ManageShield $s) => $s->setMode($site, $mode), $site->domain.': '.ManageShield::modeLabel($mode));
    }

    public function setAll(string $mode): void
    {
        abort_unless(in_array($mode, ManageShield::MODES, true), 422);
        $this->attempt(fn (ManageShield $s) => $s->save(['sites' => array_fill_keys(array_keys($this->modes), $mode)]), __('Všechny weby').': '.ManageShield::modeLabel($mode));
    }

    /** "Pod útokem": a site's domain, or * for all. */
    public function strict(string $domain, bool $on): void
    {
        $this->attempt(fn (ManageShield $s) => $s->strict($domain, $on ? ManageShield::STRICT_MINUTES : 0),
            $on ? __('Režim Pod útokem zapnutý na hodinu') : __('Režim Pod útokem vypnutý'));
    }

    public function unblock(string $prefix): void
    {
        $this->attempt(fn (ManageShield $s) => $s->unblock($prefix), __(':ip odblokována', ['ip' => self::address($prefix)]));
    }

    public function edit(): void
    {
        $this->formOpen = false;
        $this->load();
        $this->resetErrorBag();
        $this->formOpen = true;
    }

    public function saveLimits(): void
    {
        $rules = [];
        foreach (ManageShield::BOUNDS as $key => [$least, $most]) {
            $rules['limits.'.$key] = ['required', 'integer', 'min:'.$least, 'max:'.$most];
        }
        $this->validate($rules, [], ['limits.requests' => __('požadavky'), 'limits.scans' => __('neexistující adresy'), 'limits.logins' => __('přihlášení'), 'limits.attack' => __('útok'), 'limits.minutes' => __('minuty')]);
        $allow = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', $this->allow) ?: [])));
        foreach ($allow as $a) {
            [$ip, $bits] = array_pad(explode('/', $a, 2), 2, null);
            $v6 = str_contains($ip, ':');
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (! ctype_digit($bits) || (int) $bits > ($v6 ? 128 : 32)))) {
                $this->addError('allow', __('Není adresa ani síť: :value', ['value' => $a]));

                return;
            }
        }
        if (count($allow) > 300) {
            $this->addError('allow', __('Nejvýš :n adres.', ['n' => 300]));

            return;
        }
        $limits = array_map(intval(...), array_intersect_key($this->limits, ManageShield::LIMITS));
        if ($this->attempt(fn (ManageShield $s) => $s->save(['limits' => $limits, 'allow' => $allow]), __('Nastavení ochrany uloženo'))) {
            $this->formOpen = false;
            $this->load();
        }
    }

    /** 203.0.113.7/32 is a single address. */
    public static function address(string $prefix): string
    {
        return str_ends_with($prefix, '/32') ? substr($prefix, 0, -3) : $prefix;
    }

    public static function at(int $time): string
    {
        return Carbon::createFromTimestamp($time, ServerTime::zone())->format('j. n. H:i');
    }

    private function attempt(\Closure $do, string $done, ?string $more = null): bool
    {
        try {
            $do(app(ManageShield::class));
            Toast::success($done, $more);
            $ok = true;
        } catch (AgentException $e) {
            Toast::error(__('Uložení selhalo'), $e->getMessage());
            $ok = false;
        }
        $this->load();

        return $ok;
    }

    protected function reloadState(): void
    {
        $this->load();
    }
}
