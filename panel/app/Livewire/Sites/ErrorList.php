<?php

namespace App\Livewire\Sites;

use App\Models\Site;
use App\Models\SiteErrorIssue;
use App\Support\Toast;
use App\Wire\Actions\Action;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Component;
use NyonCode\WireCore\Actions\ViewAction;
use NyonCode\WireCore\Infolists\Components\TextEntry;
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
                BadgeColumn::make('level')->label(__('Úroveň'))->colors(['error' => 'danger', 'warning' => 'warning'])
                    ->formatStateUsing(fn ($state) => $state === 'warning' ? __('varování') : __('chyba')),
                TextColumn::make('count')->label(__('Výskytů'))->numeric()->sortable()->alignRight(),
                TextColumn::make('last_seen')->label(__('Naposledy'))->since()->sortable(),
                TextColumn::make('first_seen')->label(__('Poprvé'))->since()->sortable()->toggleable(),
                TextColumn::make('last_release')->label(__('Release'))->placeholder('—')->toggleable(),
                BadgeColumn::make('status')->label(__('Stav'))->colors(['open' => 'danger', 'resolved' => 'success', 'ignored' => 'gray'])
                    ->formatStateUsing(fn ($state) => __(self::STATUSES[$state] ?? $state)),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Stav'))->default('open')
                    ->options(collect(self::STATUSES)->map(fn ($l) => __($l))->all()),
                SelectFilter::make('level')->label(__('Úroveň'))->options(['error' => __('chyba'), 'warning' => __('varování')]),
            ])
            ->actions([
                ViewAction::make()->label(__('Detail'))->slideOver()->modalWidth('3xl')
                    ->infolist([
                        TextEntry::make('type')->label(__('Typ')),
                        TextEntry::make('message')->label(__('Zpráva')),
                        TextEntry::make('location')->label(__('Místo'))->placeholder('—')->copyable(),
                        TextEntry::make('seen')->label(__('Výskyty'))->state(fn (SiteErrorIssue $record) => __(':n× · poprvé :first · naposledy :last', [
                            'n' => $record->count, 'first' => $record->first_seen->setTimezone(config('app.timezone'))->format('j. n. Y H:i'),
                            'last' => $record->last_seen->setTimezone(config('app.timezone'))->format('j. n. Y H:i')])),
                        TextEntry::make('releases')->label(__('Release'))->state(fn (SiteErrorIssue $record) => $record->first_release === $record->last_release
                            ? ($record->last_release ?? '—') : __(':first → :last', ['first' => $record->first_release ?? '?', 'last' => $record->last_release ?? '?'])),
                        TextEntry::make('trace')->label(__('Zásobník volání'))->state(fn (SiteErrorIssue $record) => $record->trace === [] ? [__('bez zásobníku')] : $record->trace)
                            ->listWithLineBreaks()->extraAttributes(['class' => 'font-mono text-xs break-all']),
                    ]),
                Action::make('resolve')->label(__('Vyřešeno'))->icon('outline:check')->color('success')
                    ->visible(fn (SiteErrorIssue $record) => $record->status !== 'resolved')
                    ->action(fn (SiteErrorIssue $record) => $this->setStatus($record, 'resolved')),
                Action::make('ignore')->label(__('Ignorovat'))->icon('outline:eye-slash')->color('gray')
                    ->visible(fn (SiteErrorIssue $record) => $record->status === 'open')
                    ->action(fn (SiteErrorIssue $record) => $this->setStatus($record, 'ignored')),
                Action::make('reopen')->label(__('Znovu otevřít'))->icon('outline:arrow-uturn-left')->color('gray')
                    ->visible(fn (SiteErrorIssue $record) => $record->status !== 'open')
                    ->action(fn (SiteErrorIssue $record) => $this->setStatus($record, 'open')),
            ])
            ->emptyState(__('Žádné chyby'), __('Panel čte log chyb PHP a logy Laravelu a Symfony každou minutu.'), 'outline:check-circle');
    }

    private function setStatus(SiteErrorIssue $record, string $status): void
    {
        abort_unless($record->site_id === $this->getSite()->id, 404);
        $record->update(['status' => $status, 'resolved_at' => $status === 'resolved' ? now() : null]);
        Toast::success(match ($status) {
            'resolved' => __('Označeno jako vyřešené: když se chyba vrátí, panel dá vědět'),
            'ignored' => __('Chyba se ignoruje'),
            default => __('Chyba znovu otevřena'),
        });
    }

    public function render(): View
    {
        return view('livewire.sites.error-list');
    }
}
