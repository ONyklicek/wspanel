<?php

namespace App\Livewire\Sites;

use App\Actions\Monitoring\SiteErrors;
use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Services\Agent\AgentException;
use App\Support\ServerTime;
use App\Support\Toast;
use App\Wire\Actions\Action;
use App\Wire\Actions\HeaderAction;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Component;
use NyonCode\WireCore\Actions\ActionGroup;
use NyonCode\WireCore\Actions\BulkAction;
use NyonCode\WireCore\Actions\ViewAction;
use NyonCode\WireCore\Infolists\Components\TextEntry;
use NyonCode\WireForms\Components\Toggle;
use NyonCode\WireTable\Columns\BadgeColumn;
use NyonCode\WireTable\Columns\TextColumn;
use NyonCode\WireTable\Concerns\WithTable;
use NyonCode\WireTable\Filters\SelectFilter;
use NyonCode\WireTable\Table;

/** A site's application errors, one row per issue (the Errors tab). */
class ErrorList extends Component
{
    use WithTable;

    public int $site;

    public const STATUSES = ['open' => 'Otevřené', 'resolved' => 'Vyřešené', 'ignored' => 'Ignorované'];

    public function getSite(): Site
    {
        return Site::findOrFail($this->site); // the client scope: only an own site
    }

    public function table(Table $table): Table
    {
        $site = $this->getSite();

        return $table
            ->stackedOnMobile()
            ->query(SiteErrorIssue::query()->where('site_id', $site->id))
            ->defaultSort('last_seen', 'desc')
            ->poll('30s')
            ->columns([
                TextColumn::make('type')->label(__('Chyba'))->weight('medium')->searchable(['type', 'message', 'location'])->wrap()
                    ->description(fn (SiteErrorIssue $record) => Str::limit($record->message, 200).($record->location !== '' ? ' · '.$record->location : '')),
                BadgeColumn::make('level')->label(__('Úroveň'))->colors([__('chyba') => 'danger', __('varování') => 'warning'])
                    ->formatStateUsing(fn ($state) => $state === 'warning' ? __('varování') : __('chyba')),
                TextColumn::make('count')->label(__('Výskytů'))->numeric()->sortable()->alignRight(),
                TextColumn::make('last_seen')->label(__('Naposledy'))->since()->sortable()
                    ->description(fn (SiteErrorIssue $record) => __('poprvé :when', ['when' => $record->first_seen->diffForHumans()])),
                TextColumn::make('last_release')->label(__('Release'))->placeholder('—')->toggleable(),
                BadgeColumn::make('status')->label(__('Stav'))->colors([__(self::STATUSES['open']) => 'danger', __(self::STATUSES['resolved']) => 'success', __(self::STATUSES['ignored']) => 'gray'])
                    ->formatStateUsing(fn ($state) => __(self::STATUSES[$state] ?? $state)),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Stav'))->default('open')
                    ->options(collect(self::STATUSES)->map(fn ($l) => __($l))->all()),
                SelectFilter::make('level')->label(__('Úroveň'))->options(['error' => __('chyba'), 'warning' => __('varování')]),
            ])
            ->actions([
                ViewAction::make()->label(__('Detail'))->modalHeading(__('Detail chyby'))->slideOver()->modalWidth('3xl')
                    ->infolist([
                        TextEntry::make('type')->label(__('Typ')),
                        TextEntry::make('message')->label(__('Zpráva')),
                        TextEntry::make('location')->label(__('Místo'))->placeholder('—')->copyable(),
                        TextEntry::make('seen')->label(__('Výskyty'))->state(fn (SiteErrorIssue $record) => __(':n× · poprvé :first · naposledy :last', [
                            'n' => $record->count, 'first' => $record->first_seen->setTimezone(ServerTime::zone())->format('j. n. Y H:i'),
                            'last' => $record->last_seen->setTimezone(ServerTime::zone())->format('j. n. Y H:i')])),
                        TextEntry::make('releases')->label(__('Release'))->state(fn (SiteErrorIssue $record) => $record->first_release === $record->last_release
                            ? ($record->last_release ?? '—') : __(':first → :last', ['first' => $record->first_release ?? '?', 'last' => $record->last_release ?? '?'])),
                        TextEntry::make('trace')->label(__('Zásobník volání'))->state(fn (SiteErrorIssue $record) => $record->trace === [] ? [__('bez zásobníku')] : $record->trace)
                            ->listWithLineBreaks()->extraAttributes(['class' => 'font-mono text-xs break-all']),
                    ]),
                ActionGroup::make([
                    Action::make('resolve')->label(__('Vyřešeno'))->icon('outline:check')->color('success')
                        ->visible(fn (SiteErrorIssue $record) => $record->status !== 'resolved')
                        ->action(fn (SiteErrorIssue $record) => $this->setStatus($record, 'resolved')),
                    Action::make('ignore')->label(__('Ignorovat'))->icon('outline:eye-slash')->color('gray')
                        ->visible(fn (SiteErrorIssue $record) => $record->status === 'open')
                        ->action(fn (SiteErrorIssue $record) => $this->setStatus($record, 'ignored')),
                    Action::make('reopen')->label(__('Znovu otevřít'))->icon('outline:arrow-uturn-left')->color('gray')
                        ->visible(fn (SiteErrorIssue $record) => $record->status !== 'open')
                        ->action(fn (SiteErrorIssue $record) => $this->setStatus($record, 'open')),
                    Action::make('delete')->label(__('Smazat'))->icon('outline:trash')->color('danger')->requiresConfirmation()
                        ->modalHeading(__('Smazat chybu?'))
                        ->modalDescription(__('Když se chyba objeví znovu, panel ji ohlásí jako novou.'))
                        ->action(fn (SiteErrorIssue $record) => $this->attempt(fn (SiteErrors $errors) => $this->deleted($errors->delete($this->getSite(), [$record->id])))),
                ]),
            ])
            ->bulkActions([
                BulkAction::make('resolveSelected')->label(__('Vyřešeno'))->icon('outline:check')->color('success')
                    ->action(fn ($records) => $this->attempt(function (SiteErrors $errors) use ($records) {
                        $own = $records->where('site_id', $this->getSite()->id)->where('status', '!=', 'resolved');
                        $own->each(fn (SiteErrorIssue $i) => $errors->setStatus($i, 'resolved'));
                        $this->resolved($own->count());
                    })),
                BulkAction::make('deleteSelected')->label(__('Smazat'))->icon('outline:trash')->color('danger')->requiresConfirmation()
                    ->modalHeading(__('Smazat vybrané chyby?'))
                    ->modalDescription(__('Když se chyba objeví znovu, panel ji ohlásí jako novou.'))
                    ->action(fn ($records) => $this->attempt(fn (SiteErrors $errors) => $this->deleted($errors->delete($this->getSite(), $records->pluck('id')->all())))),
            ])
            ->headerActions([
                HeaderAction::make('resolveAll')->label(__('Vyřešit vše'))->icon('outline:check')->color('gray')->requiresConfirmation()
                    ->modalHeading(__('Označit všechny otevřené chyby jako vyřešené?'))
                    ->modalDescription(__('I ty, které filtr právě neukazuje. Když se některá vrátí, panel dá vědět.'))
                    ->action(fn () => $this->attempt(fn (SiteErrors $errors) => $this->resolved($errors->resolveAll($this->getSite())))),
                HeaderAction::make('deleteAll')->label(__('Smazat vše'))->icon('outline:trash')->color('danger')->outlined()
                    ->modalHeading(__('Smazat všechny chyby webu?'))
                    ->modalDescription(__('Smaže otevřené i vyřešené chyby a graf, i ty, které filtr právě neukazuje. Když se některá objeví znovu, panel ji ohlásí jako novou.'))
                    ->form([Toggle::make('ignored')->label(__('Smazat i ignorované (při dalším výskytu se zase ohlásí)'))->default(false)])
                    ->action(fn (array $data) => $this->attempt(fn (SiteErrors $errors) => $this->deleted($errors->deleteAll($this->getSite(), (bool) ($data['ignored'] ?? false))))),
            ])
            ->emptyState(__('Žádné chyby'), __('Panel čte log chyb PHP a logy Laravelu a Symfony každou minutu.'), 'outline:check-circle');
    }

    private function setStatus(SiteErrorIssue $record, string $status): void
    {
        abort_unless($record->site_id === $this->getSite()->id, 404);
        $this->attempt(function (SiteErrors $errors) use ($record, $status) {
            $errors->setStatus($record, $status);
            Toast::success(match ($status) {
                'resolved' => __('Označeno jako vyřešené: když se chyba vrátí, panel dá vědět'),
                'ignored' => __('Chyba se ignoruje'),
                default => __('Chyba znovu otevřena'),
            });
        });
    }

    /** @param  callable(SiteErrors): mixed  $do */
    private function attempt(callable $do): void
    {
        try {
            $do(app(SiteErrors::class));
            $this->dispatch('site-errors-changed'); // the page's numbers and chart
        } catch (AgentException $e) {
            Toast::error(__('Změna selhala'), $e->getMessage());
        }
    }

    private function resolved(int $n): void
    {
        Toast::success(__('Vyřešeno chyb: :n', ['n' => $n]));
    }

    private function deleted(int $n): void
    {
        Toast::success(__('Smazáno chyb: :n', ['n' => $n]));
    }

    public function render(): View
    {
        return view('livewire.sites.error-list');
    }
}
