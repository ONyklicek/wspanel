<?php

namespace App\Livewire\Pages;

use App\Actions\Server\ManagePhp;
use App\Enums\SiteMode;
use App\Livewire\Concerns\TranslatesPageText;
use App\Livewire\Concerns\WatchesBackgroundJobs;
use App\Models\Site;
use App\Services\Agent\AgentException;
use App\Support\RuntimeLifecycle;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Forms\Options;
use NyonCode\WireForms\Components\Select;
use NyonCode\WirePanels\Pages\Page;

/**
 * PHP on the server: the PHP-FPM versions (classic sites) with their
 * extensions, and the PHP built into FrankenPHP (worker sites).
 */
class PhpPage extends Page
{
    use TranslatesPageText;
    use WatchesBackgroundJobs;

    protected static string $view = 'livewire.pages.php';

    /** Server-wide settings: administrators only. */
    protected static ?string $permission = 'admin';

    protected ?string $title = 'PHP';

    protected static ?string $slug = 'php';

    protected static ?string $navigationLabel = 'PHP';

    protected static ?string $navigationIcon = 'outline:code-bracket';

    protected static ?string $navigationGroup = 'server';

    protected static int $navigationSort = 25;

    /** @var array<string, mixed> */
    public array $status = [];

    public ?string $error = null;

    protected function backgroundJobKeys(): array
    {
        return ['php'];
    }

    /** A job of this page ended: the page as it is now. */
    protected function backgroundJobFinished(string $key, bool $ok): void
    {
        $this->refreshStatus();
    }

    public function mount(): void
    {
        $this->refreshStatus();
    }

    public function refreshStatus(): void
    {
        try {
            $this->status = app(ManagePhp::class)->status();
            $this->error = null;
        } catch (AgentException $e) {
            $this->error = $e->getMessage();
        }
    }

    /** @return array<string, list<string>> domains per PHP version (classic sites) */
    public function sitesByVersion(): array
    {
        return Site::query()->where('mode', SiteMode::Classic)->orderBy('domain')->get(['domain', 'php_version'])
            ->groupBy('php_version')->map(fn ($s) => $s->pluck('domain')->all())->all();
    }

    /** @return list<string> */
    public function workerSites(): array
    {
        return Site::query()->where('mode', SiteMode::Worker)->orderBy('domain')->pluck('domain')->all();
    }

    protected function headerActions(): array
    {
        $installable = $this->status['installable'] ?? [];
        $new = $this->status['new'] ?? [];

        return [
            Action::make('installVersion')->busyWhile('php')
                ->label(__('Doinstalovat verzi PHP'))
                ->icon('outline:plus')
                ->visible($installable !== [])
                ->modalDescription(__('Nainstaluje PHP-FPM a obvyklá rozšíření (intl, mbstring, xml, curl, zip, gd, redis…) včetně ovladačů databází. Weby pak verzi zvolí v Nastavení → Běh a PHP → Verze.')
                    .($new === [] ? '' : ' '.__('Verze označené jako nové vydal repozitář až po této verzi panelu: nastaví se stejně jako ostatní, jen s nimi panel zatím nebyl vyzkoušen.')))
                ->form([Select::make('version')->rules([Options::rule()])->label(__('Verze'))->required()
                    ->options(collect($installable)->mapWithKeys(fn ($v) => [$v => in_array($v, $new, true) ? "PHP {$v} (".__('nová').')' : "PHP {$v}"])->all())])
                ->action(function (array $data) {
                    try {
                        app(ManagePhp::class)->install($data['version']);
                    } catch (AgentException $e) {
                        Toast::error(__('Instalace selhala'), $e->getMessage());
                    }
                    $this->loadBackgroundJobs();
                }),
        ];
    }

    protected function actions(): array
    {
        $actions = [];
        foreach ($this->status['versions'] ?? [] as $v) {
            $actions[] = $this->addExtensionAction($v['version']);
            $actions[] = $this->removeExtensionAction($v['version']);
            $actions[] = $this->moveSitesAction($v['version']);
            $actions[] = $this->removeVersionAction($v['version']);
        }

        return $actions;
    }

    /** @return array<string, mixed> */
    private function version(string $version): array
    {
        return collect($this->status['versions'] ?? [])->firstWhere('version', $version) ?? [];
    }

    public function addExtensionAction(string $version): Action
    {
        $v = $this->version($version);
        $missing = array_values(array_diff($v['available'] ?? [], $v['extensions'] ?? []));

        return Action::make('addExtension_'.str_replace('.', '_', $version))
            ->label(__('Přidat rozšíření'))
            ->icon('outline:plus')
            ->color('gray')
            ->size('sm')
            ->disabled($missing === [])
            ->modalHeading(__('PHP :version: přidat rozšíření', ['version' => $version]))
            ->modalDescription(__('Nainstaluje balíček php').$version.__('-… z repozitáře a plynule znovu načte PHP-FPM.'))
            ->form([Select::make('extension')->label(__('Rozšíření'))->searchable()->required()->rules([Options::rule()])
                ->options(array_combine($missing, $missing))])
            ->action(fn (array $data) => $this->runExtension($version, $data['extension'], 'install'));
    }

    public function removeExtensionAction(string $version): Action
    {
        $installed = $this->version($version)['extensions'] ?? [];

        return Action::make('removeExtension_'.str_replace('.', '_', $version))
            ->label(__('Odebrat rozšíření'))
            ->icon('outline:minus')
            ->color('gray')
            ->size('sm')
            ->disabled($installed === [])
            ->modalHeading(__('PHP :version: odebrat rozšíření', ['version' => $version]))
            ->modalDescription(__('Weby na této verzi, které rozšíření používají, přestanou fungovat.'))
            ->form([Select::make('extension')->label(__('Rozšíření'))->searchable()->required()->rules([Options::rule()])
                ->options(array_combine($installed, $installed))])
            ->modalSubmitActionLabel(__('Odebrat'))
            ->action(fn (array $data) => $this->runExtension($version, $data['extension'], 'remove'));
    }

    /**
     * Support of a version: the end of life, and how close it is.
     *
     * @return array{state: ?string, eol: ?string}
     */
    public function support(string $version): array
    {
        return ['state' => RuntimeLifecycle::state('php', $version), 'eol' => RuntimeLifecycle::eol('php', $version)?->format('j. n. Y')];
    }

    /** @return list<string> the other installed versions, newest first */
    private function otherVersions(string $version): array
    {
        return collect($this->status['versions'] ?? [])->pluck('version')->reject(fn ($v) => $v === $version)
            ->sort(SORT_NATURAL)->reverse()->values()->all();
    }

    public function moveSitesAction(string $version): Action
    {
        $sites = $this->sitesByVersion()[$version] ?? [];
        $targets = $this->otherVersions($version);

        return Action::make('moveSites_'.str_replace('.', '_', $version))
            ->label(__('Převést weby'))
            ->icon('outline:arrows-right-left')
            ->color('gray')
            ->size('sm')
            ->disabled($sites === [] || $targets === [])
            ->modalHeading(__('PHP :version: převést weby', ['version' => $version]))
            ->modalDescription(__('Každý web dostane nový PHP-FPM pool na zvolené verzi; starý zmizí, až nový odpovídá. Rozšíření, která web potřebuje, musí mít i cílová verze. Weby: :sites', ['sites' => implode(', ', $sites)]))
            ->form([Select::make('to')->label(__('Na verzi'))->required()->rules([Options::rule()])
                ->options(collect($targets)->mapWithKeys(fn ($v) => [$v => "PHP {$v}"])->all())->default($targets[0] ?? null)])
            ->modalSubmitActionLabel(__('Převést'))
            ->action(function (array $data) use ($version) {
                $moved = app(ManagePhp::class)->moveSites($version, $data['to']);
                Toast::success(__('Převod webů spuštěn'), __(':count webů přechází na PHP :to.', ['count' => count($moved), 'to' => $data['to']]));
            });
    }

    public function removeVersionAction(string $version): Action
    {
        $v = $this->version($version);
        $sites = $this->sitesByVersion()[$version] ?? [];

        return Action::make('removeVersion_'.str_replace('.', '_', $version))->busyWhile('php')
            ->label(__('Odebrat verzi'))
            ->icon('outline:trash')
            ->color('danger')
            ->size('sm')
            ->disabled(($v['default'] ?? false) || $sites !== [])
            ->tooltip(match (true) {
                $v['default'] ?? false => __('Výchozí PHP panelu a nových webů zůstává.'),
                $sites !== [] => __('Nejdřív převeďte weby na jinou verzi.'),
                default => null,
            })
            ->modalHeading(__('Odebrat PHP :version?', ['version' => $version]))
            ->modalDescription(__('Odinstaluje PHP-FPM :version se všemi rozšířeními a nastavením. Žádný web ho nepoužívá.', ['version' => $version]))
            ->requiresConfirmation()
            ->modalSubmitActionLabel(__('Odebrat'))
            ->action(function () use ($version) {
                try {
                    app(ManagePhp::class)->remove($version);
                } catch (AgentException $e) {
                    Toast::error(__('Odebrání selhalo'), $e->getMessage());
                }
                $this->loadBackgroundJobs();
            });
    }

    private function runExtension(string $version, string $extension, string $action): void
    {
        try {
            app(ManagePhp::class)->extension($version, $extension, $action);
        } catch (AgentException $e) {
            Toast::error(__('Změna rozšíření selhala'), $e->getMessage());
        }
        $this->loadBackgroundJobs();
    }
}
