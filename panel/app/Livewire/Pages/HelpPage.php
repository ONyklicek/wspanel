<?php

namespace App\Livewire\Pages;

use App\Livewire\Concerns\TranslatesPageText;
use App\Support\Handbook;
use App\Wire\Actions\Action;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use NyonCode\WirePanels\Pages\Page;

/**
 * The handbook (docs-site/) inside the panel, in the viewer's language; the
 * same pages as the public site, which the header action opens.
 */
class HelpPage extends Page
{
    use TranslatesPageText;

    protected static string $view = 'livewire.pages.help';

    protected static ?string $slug = 'help';

    protected static ?string $navigationLabel = 'Dokumentace';

    protected static ?string $navigationIcon = 'outline:book-open';

    protected static ?string $navigationGroup = 'help';

    protected static int $navigationSort = 10;

    /** A handbook path (sites/create), or a former page's name (weby). */
    #[Url]
    public string $doc = Handbook::DEFAULT;

    /** The page shown: the one asked for when the handbook has it, else the first. */
    public function page(): string
    {
        return Handbook::resolve($this->doc);
    }

    public function getTitle(): ?string
    {
        return Handbook::pages()[$this->page()] ?? __('Dokumentace');
    }

    /** The same page on the public site, in the viewer's language. */
    public function handbookUrl(): string
    {
        $base = rtrim((string) config('panel.handbook_url'), '/').'/';

        return $base.(Handbook::lang() === 'en' ? 'en/' : '').$this->page();
    }

    protected function headerActions(): array
    {
        return [
            Action::make('handbook')
                ->label(__('Online příručka'))
                ->icon('outline:arrow-top-right-on-square')
                ->color('gray')
                ->url($this->handbookUrl(), true),
        ];
    }

    public function renderedDoc(): Htmlable
    {
        $html = Handbook::render(
            $this->page(),
            fn (string $path) => self::url(parameters: ['doc' => $path]),
            fn (string $file) => route('help.image', ['file' => $file]),
        );

        return new HtmlString($html ?? '<p>'.e(__('Dokumentace není nainstalovaná.')).'</p>');
    }

    /** A picture of the handbook, by a plain file name only. */
    public static function imagePath(string $file): ?string
    {
        return Handbook::imagePath($file);
    }
}
