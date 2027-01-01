<?php

namespace App\Support;

/**
 * Command output made for a terminal, shown in a page. Laravel's two-column
 * lines ("nyoncode/wire-panels ........ DONE", migrations) pad with dots to
 * the terminal's width; in a narrower box the line wraps and DONE ends up
 * alone below it. The dots are what a terminal needed, not the output. Nor
 * are the codes that move the cursor or name the window; those for colours
 * become colours of the page (html, part) or are dropped (tidy).
 */
final class ConsoleText
{
    /** ESC [ … letter (colours, cursor), ESC ] … BEL (titles, links), ESC and one or two characters. */
    private const CODES = '/\e(?:\[[0-?]*[ -\/]*[@-~]|\][^\x07\e]*(?:\x07|\e\\\\)|[ -\/]*[0-OQ-WYZ\\\\^-~])/';

    /** The beginning of such a code at the very end of the text. */
    private const UNFINISHED = '/\e(?:\[[0-?]*[ -\/]*|\][^\x07\e]{0,2048}\e?|[ -\/]*)\z/';

    /** ESC [ numbers m: a colour or a style. */
    private const STYLE = '/\e\[([0-9;:]*)m/';

    /** As plain text (the phone, messages): without colours. */
    public static function tidy(string $text): string
    {
        return self::dots((string) preg_replace(self::CODES, '', $text));
    }

    /** As HTML with the command's own colours; for the dark box logs are shown in. */
    public static function html(string $text): string
    {
        return self::part($text, 0, false)[0];
    }

    /**
     * A part of output that still grows, read up to $offset, as HTML: a code
     * cut in half at its end is left for the next read, and a colour that is
     * on at its end goes on there.
     *
     * @param  string  $style  what the previous part ended with
     * @return array{0: string, 1: int, 2: string} the HTML, the offset to read from next, the style it ends with
     */
    public static function part(string $text, int $offset, bool $more, string $style = ''): array
    {
        [$text, $offset] = self::whole($text, $offset, $more);
        $text = self::dots((string) preg_replace_callback(self::CODES, fn (array $m) => preg_match(self::STYLE, $m[0]) ? $m[0] : '', $text));

        $on = self::styles([], $style);
        $html = '';
        foreach (preg_split(self::STYLE, $text, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $piece) {
            if ($i % 2 === 1) {
                $on = self::styles($on, $piece === '' ? '0' : $piece);
            } elseif ($piece !== '') {
                $html .= self::span($piece, $on);
            }
        }

        return [$html, $offset, implode(';', $on)];
    }

    /**
     * The same as plain text.
     *
     * @return array{0: string, 1: int}
     */
    public static function plainPart(string $text, int $offset, bool $more): array
    {
        [$text, $offset] = self::whole($text, $offset, $more);

        return [self::tidy($text), $offset];
    }

    /** @return array{0: string, 1: int} */
    private static function whole(string $text, int $offset, bool $more): array
    {
        if ($more && preg_match(self::UNFINISHED, $text, $m)) {
            return [substr($text, 0, -strlen($m[0])), $offset - strlen($m[0])];
        }

        return [$text, $offset];
    }

    private static function dots(string $text): string
    {
        return (string) preg_replace('/ ((?:\e\[[0-9;:]*m)*)\.{3,}((?:\e\[[0-9;:]*m)*) /', ' $1…$2 ', $text);
    }

    /**
     * What is on after the codes: bold, dim, italic, underline, the colours.
     *
     * @param  array<string, string>  $on
     * @return array<string, string> kind => its code
     */
    private static function styles(array $on, string $codes): array
    {
        $c = $codes === '' ? [] : array_map(intval(...), preg_split('/[;:]/', $codes) ?: []);
        for ($i = 0; $i < count($c); $i++) {
            $n = $c[$i];
            if ($n === 38 || $n === 48) { // 38;5;n or 38;2;r;g;b
                $take = match ($c[$i + 1] ?? 0) {
                    5 => 3, 2 => 5, default => 0
                };
                if ($take === 0 || count($c) < $i + $take) {
                    break;
                }
                $on[$n === 38 ? 'fg' : 'bg'] = implode(';', array_map(fn (int $v) => min($v, 255), array_slice($c, $i, $take)));
                $i += $take - 1;

                continue;
            }
            match (true) {
                $n === 0 => $on = [],
                in_array($n, [1, 2, 3, 4, 7], true) => $on['s'.$n] = (string) $n,
                $n === 22 => $on = array_diff_key($on, ['s1' => 1, 's2' => 1]),
                in_array($n, [23, 24, 27], true) => $on = array_diff_key($on, ['s'.($n - 20) => 1]),
                ($n >= 30 && $n <= 37) || ($n >= 90 && $n <= 97) => $on['fg'] = (string) $n,
                ($n >= 40 && $n <= 47) || ($n >= 100 && $n <= 107) => $on['bg'] = (string) $n,
                $n === 39 => $on = array_diff_key($on, ['fg' => 1]),
                $n === 49 => $on = array_diff_key($on, ['bg' => 1]),
                default => null,
            };
        }

        return $on;
    }

    /** @param  array<string, string>  $on */
    private static function span(string $text, array $on): string
    {
        $classes = $css = [];
        foreach ($on as $kind => $code) {
            if (strlen($code) > 3) {
                $css[] = ($kind === 'fg' ? 'color' : 'background-color').':'.self::rgb(array_map(intval(...), explode(';', $code)));
            } else {
                $classes[] = 'ansi-'.$code; // resources/css/app.css
            }
        }
        if ($on === []) {
            return e($text);
        }

        return '<span'.($classes ? ' class="'.implode(' ', $classes).'"' : '').($css ? ' style="'.implode(';', $css).'"' : '').'>'.e($text).'</span>';
    }

    /** @param  list<int>  $c  38;2;r;g;b or 38;5;n (the 16 named, a 6×6×6 cube, 24 greys) */
    private static function rgb(array $c): string
    {
        if ($c[1] === 2) {
            return "rgb({$c[2]},{$c[3]},{$c[4]})";
        }
        $n = $c[2];
        if ($n < 16) {
            return 'var(--ansi-'.$n.')';
        }
        if ($n >= 232) {
            $v = 8 + 10 * ($n - 232);

            return "rgb({$v},{$v},{$v})";
        }
        [$r, $g, $b] = array_map(fn (int $v) => $v === 0 ? 0 : 55 + 40 * $v, [intdiv($n - 16, 36), intdiv($n - 16, 6) % 6, ($n - 16) % 6]);

        return "rgb({$r},{$g},{$b})";
    }
}
