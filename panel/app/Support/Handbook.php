<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The handbook (docs-site/, VitePress) read inside the panel: the same
 * Markdown the public site is built from, Czech at the root and English
 * under en/, with the table of contents in .vitepress/toc.json.
 *
 * Only what the handbook uses of VitePress is understood: frontmatter,
 * `::: tip|info|warning|danger|details [title]` containers, `{#id}` heading
 * anchors, <kbd>, and site-absolute links and pictures (/sites/create#x,
 * /img/x.png). Any other HTML is shown as text.
 */
final class Handbook
{
    public const DEFAULT = 'guide/introduction';

    /** The pages of the former in-panel documentation (docs/*.md): old links keep working. */
    public const LEGACY = [
        'README' => 'guide/panel-tour',
        'instalace' => 'installation/install',
        'hyper-v' => 'installation/hyper-v',
        'zrcadlo' => 'high-availability/mirror',
        'windows-dns' => 'high-availability/windows-dns',
        'klienti' => 'clients/overview',
        'weby' => 'sites/create',
        'herni-servery' => 'games/overview',
        'herni-balicky' => 'games/packages',
        'deploy' => 'deploy/overview',
        'github' => 'deploy/github',
        'nasazeni-projektu' => 'deploy/existing-project',
        'databaze' => 'databases/overview',
        'ssh-sftp' => 'sites/files',
        'posta' => 'mail/overview',
        'notifikace' => 'server/notifications',
        'api' => 'reference/api',
        'dns' => 'network/dns',
        'vytizeni' => 'server/monitoring',
        'bezpecnost' => 'server/security',
        'reseni-problemu' => 'reference/troubleshooting',
        'sites/migration' => 'migration/backup-import',
        'sites/transfer' => 'migration/wspanel',
    ];

    private const CONTAINERS = ['tip', 'info', 'warning', 'danger', 'details'];

    /** Container titles when the page names none, as VitePress has them per language. */
    private const TITLES = [
        'cs' => ['tip' => 'Tip', 'info' => 'Poznámka', 'warning' => 'Pozor', 'danger' => 'Nebezpečí', 'details' => 'Podrobnosti'],
        'en' => ['tip' => 'Tip', 'info' => 'Info', 'warning' => 'Warning', 'danger' => 'Danger', 'details' => 'Details'],
    ];

    /** @var list<array{base: string, cs: string, en: string, pages: list<array{path: string, cs: string, en: string}>}>|null */
    private static ?array $toc = null;

    /** Installed panel: the handbook is copied into resources/docs; in the repository it sits next to panel/. */
    public static function root(): string
    {
        return is_dir(resource_path('docs')) ? resource_path('docs') : base_path('../docs-site');
    }

    /** The handbook's language for the panel's: Czech, or English for anything else. */
    public static function lang(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'cs' ? 'cs' : 'en';
    }

    /** @return list<array{base: string, cs: string, en: string, pages: list<array{path: string, cs: string, en: string}>}> */
    public static function toc(): array
    {
        if (self::$toc === null) {
            $file = self::root().'/.vitepress/toc.json';
            $toc = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            self::$toc = is_array($toc) ? $toc : [];
        }

        return self::$toc;
    }

    /**
     * The table of contents in one language.
     *
     * @return list<array{title: string, pages: array<string, string>}> path => title
     */
    public static function sections(?string $lang = null): array
    {
        $lang = $lang ?? self::lang();

        return array_map(fn (array $section) => [
            'title' => (string) $section[$lang],
            'pages' => collect($section['pages'])
                ->mapWithKeys(fn (array $page) => [$section['base'].'/'.$page['path'] => (string) $page[$lang]])
                ->all(),
        ], self::toc());
    }

    /** @return array<string, string> every page: path => title */
    public static function pages(?string $lang = null): array
    {
        return array_merge(...array_column(self::sections($lang), 'pages'));
    }

    /** A page of the handbook for what a link asks: its path, a former page's name, or the first page. */
    public static function resolve(?string $doc): string
    {
        $doc = trim((string) $doc, '/');

        return match (true) {
            array_key_exists($doc, self::pages()) => $doc,
            array_key_exists($doc, self::LEGACY) => self::LEGACY[$doc],
            default => self::DEFAULT,
        };
    }

    public static function file(string $path, ?string $lang = null): ?string
    {
        if (! array_key_exists($path, self::pages())) {
            return null;
        }
        $file = self::root().'/'.(self::lang($lang) === 'en' ? 'en/' : '').$path.'.md';

        return is_file($file) ? $file : null;
    }

    /** A picture of the handbook (public/img), by a plain file name only. */
    public static function imagePath(string $file): ?string
    {
        if (! preg_match('/^[a-z0-9-]+\.(png|jpg|webp)$/i', $file)) {
            return null;
        }
        $path = self::root().'/public/img/'.$file;

        return is_file($path) ? $path : null;
    }

    /**
     * One page as HTML.
     *
     * @param  callable(string): string  $pageUrl  a handbook path => where the panel shows it
     * @param  callable(string): string  $imageUrl  a picture's file name => its address
     */
    public static function render(string $path, callable $pageUrl, callable $imageUrl, ?string $lang = null): ?string
    {
        $lang = self::lang($lang);
        $file = self::file($path, $lang);
        if ($file === null) {
            return null;
        }

        $markdown = (string) file_get_contents($file);
        $markdown = (string) preg_replace('/\A---\R.*?\R---\R/s', '', $markdown);

        $blocks = [];
        $html = self::renderBlocks($markdown, $lang, $blocks);
        // Containers rendered on their own come back in place of their tokens, innermost last.
        for ($i = count($blocks) - 1; $i >= 0; $i--) {
            $html = str_replace(["<p>WSPBLOCK{$i}X</p>", "WSPBLOCK{$i}X"], $blocks[$i], $html);
        }

        $html = self::anchorHeadings($html);
        $html = (string) preg_replace('#&lt;kbd&gt;(.*?)&lt;/kbd&gt;#', '<kbd>$1</kbd>', $html);

        return self::rewriteLinks($html, $pageUrl, $imageUrl);
    }

    /**
     * Markdown to HTML with its containers taken out first: each is rendered on
     * its own, wrapped, and left behind as a token paragraph.
     *
     * @param  list<string>  $blocks
     */
    private static function renderBlocks(string $markdown, string $lang, array &$blocks): string
    {
        $out = [];
        $stack = [];
        $fence = null;

        foreach (preg_split('/\R/', $markdown) as $line) {
            if (preg_match('/^\s*(`{3,}|~{3,})/', $line, $m)) {
                if ($fence === null) {
                    $fence = $m[1][0];
                } elseif ($m[1][0] === $fence) {
                    $fence = null;
                }
            } elseif ($fence === null && preg_match('/^:::\s*('.implode('|', self::CONTAINERS).')(?:\s+(.*))?$/', $line, $m)) {
                $stack[] = ['type' => $m[1], 'title' => trim($m[2] ?? ''), 'lines' => []];

                continue;
            } elseif ($fence === null && $stack !== [] && preg_match('/^:::\s*$/', $line)) {
                $box = array_pop($stack);
                $token = self::container($box['type'], $box['title'] !== '' ? $box['title'] : self::TITLES[$lang][$box['type']],
                    self::renderBlocks(implode("\n", $box['lines']), $lang, $blocks), $blocks);
                $lines = ['', $token, ''];
                if ($stack === []) {
                    array_push($out, ...$lines);
                } else {
                    array_push($stack[count($stack) - 1]['lines'], ...$lines);
                }

                continue;
            } elseif ($fence === null && preg_match('/^(#{1,6}\s.*?)\s*\{#([A-Za-z0-9_-]+)\}\s*$/', $line, $m)) {
                $line = $m[1].' WSPID'.$m[2].'X';
            }

            if ($stack === []) {
                $out[] = $line;
            } else {
                $stack[count($stack) - 1]['lines'][] = $line;
            }
        }

        return Str::markdown(implode("\n", $out), [
            'html_input' => 'escape',
            'allow_unsafe_links' => false,
        ]);
    }

    /** @param  list<string>  $blocks */
    private static function container(string $type, string $title, string $body, array &$blocks): string
    {
        $blocks[] = $type === 'details'
            ? '<details class="wsp-callout wsp-callout-details"><summary>'.e($title).'</summary>'.$body.'</details>'
            : '<div class="wsp-callout wsp-callout-'.$type.'"><p class="wsp-callout-title">'.e($title).'</p>'.$body.'</div>';

        return 'WSPBLOCK'.(count($blocks) - 1).'X';
    }

    /** Every heading gets the id VitePress gives it, so links between pages land on the same spot. */
    private static function anchorHeadings(string $html): string
    {
        $seen = [];

        return (string) preg_replace_callback('#<h([1-6])>(.*?)</h\1>#s', function (array $m) use (&$seen) {
            [$level, $inner] = [$m[1], $m[2]];
            if (preg_match('/\s*WSPID([A-Za-z0-9_-]+)X/', $inner, $id)) {
                $inner = str_replace($id[0], '', $inner);
                $slug = $id[1];
            } else {
                $base = self::slug(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5));
                $n = $seen[$base] ?? 0;
                $seen[$base] = $n + 1;
                $slug = $n === 0 ? $base : "{$base}-{$n}";
            }
            $link = $level === '1' ? '' : ' <a class="heading-permalink" href="#'.e($slug).'" aria-hidden="true">#</a>';

            return "<h{$level} id=\"".e($slug)."\">{$inner}{$link}</h{$level}>";
        }, $html);
    }

    /** The slug VitePress makes of a heading (@mdit-vue/shared slugify). */
    public static function slug(string $text): string
    {
        $text = class_exists(\Normalizer::class) ? (string) \Normalizer::normalize($text, \Normalizer::FORM_KD) : $text;
        $text = (string) preg_replace('/[\x{0300}-\x{036F}]/u', '', $text);
        $text = (string) preg_replace('/[\x{0000}-\x{001F}]/u', '', $text);
        $text = (string) preg_replace('/[\s~`!@#$%^&*()\-_+=\[\]{}|\\\\;:"\'“”‘’<>,.?\/]+/u', '-', $text);
        $text = trim((string) preg_replace('/-{2,}/', '-', $text), '-');
        $text = (string) preg_replace('/^(\d)/', '_$1', $text);

        return mb_strtolower($text);
    }

    /**
     * @param  callable(string): string  $pageUrl
     * @param  callable(string): string  $imageUrl
     */
    private static function rewriteLinks(string $html, callable $pageUrl, callable $imageUrl): string
    {
        $pages = self::pages();

        $html = (string) preg_replace_callback('#<img src="/img/([A-Za-z0-9-]+\.(?:png|jpg|webp))"#', fn (array $m) => '<img src="'.e($imageUrl($m[1])).'" loading="lazy"', $html);

        return (string) preg_replace_callback('#<a href="([^"]*)"#', function (array $m) use ($pages, $pageUrl, $imageUrl) {
            $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
            if (preg_match('#^https?://#', $href)) {
                return '<a href="'.e($href).'" target="_blank" rel="noopener"';
            }
            if (preg_match('#^/img/([A-Za-z0-9-]+\.(?:png|jpg|webp))$#', $href, $img)) {
                return '<a href="'.e($imageUrl($img[1])).'"';
            }
            if (! str_starts_with($href, '/')) {
                return $m[0];
            }
            [$path, $hash] = array_pad(explode('#', $href, 2), 2, null);
            $path = trim((string) preg_replace('#^/en(?=/|$)#', '', $path), '/');
            $path = array_key_exists($path, $pages) ? $path : self::DEFAULT;

            return '<a href="'.e($pageUrl($path).($hash !== null ? '#'.$hash : '')).'"';
        }, $html);
    }
}
