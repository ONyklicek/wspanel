<?php

namespace Tests\Unit;

use App\Support\ConsoleText;
use Tests\TestCase;

class ConsoleTextTest extends TestCase
{
    public function test_the_dots_a_terminal_pads_with_are_shortened(): void
    {
        $this->assertSame('  nyoncode/wire-panels … DONE', ConsoleText::tidy('  nyoncode/wire-panels '.str_repeat('.', 50).' DONE'));
        $this->assertSame('  2026_01_01_create_users_table … 3.51ms DONE', ConsoleText::tidy('  2026_01_01_create_users_table ........ 3.51ms DONE'));
        $this->assertSame('Loading... done', ConsoleText::tidy('Loading... done')); // an ellipsis in a sentence stays
    }

    public function test_codes_for_a_terminal_are_dropped(): void
    {
        $this->assertSame('│ What  │ Count │', ConsoleText::tidy("│\e[2m What \e[22m │\e[2m Count \e[22m│"));
        $this->assertSame('red, link, menu', ConsoleText::tidy("\e[38;5;196mred\e[0m, \e]8;;https://example.com\e\\link\e]8;;\e\\, \e[2K\e[?25h\e(Bmenu"));
        $this->assertSame('[2m stays, [x] too', ConsoleText::tidy('[2m stays, [x] too'));
    }

    public function test_colours_become_colours_of_the_page_and_the_text_stays_text(): void
    {
        $this->assertSame('│<span class="ansi-2"> Count </span>│', ConsoleText::html("│\e[2m Count \e[22m│"));
        $this->assertSame('<span class="ansi-1 ansi-32">OK</span> &lt;b&gt;', ConsoleText::html("\e[1;32mOK\e[0m <b>"));
        $this->assertSame('<span style="color:rgb(255,0,0)">a</span><span style="background-color:rgb(1,2,3)">b</span>', ConsoleText::html("\e[38;5;196ma\e[39;48;2;1;2;3mb\e[m"));
        $this->assertSame('  <span class="ansi-90">…</span> DONE', ConsoleText::html("  \e[90m..........\e[39m DONE"));
        $this->assertSame('bad', ConsoleText::html("\e[38;5mbad"));
    }

    public function test_a_code_cut_in_half_waits_and_a_colour_goes_on_in_the_next_part(): void
    {
        $whole = "│\e[2m Počet \e[22m│\e[32m<ok>\e[39m";
        for ($cut = 0; $cut <= strlen($whole); $cut++) {
            [$first, $offset, $style] = ConsoleText::part(substr($whole, 0, $cut), $cut, true);
            [$rest, $end] = ConsoleText::part(substr($whole, $offset), strlen($whole), false, $style);
            $seen = str_replace(['</span><span class="ansi-2">', '</span><span class="ansi-32">'], '', $first.$rest);
            if (mb_check_encoding(substr($whole, 0, $offset), 'UTF-8') && ! preg_match('/&(lt|gt|amp);[a-z]*$/', $first)) {
                $this->assertSame('│<span class="ansi-2"> Počet </span>│<span class="ansi-32">&lt;ok&gt;</span>', $seen, "cut at {$cut}");
            }
            $this->assertSame(strlen($whole), $end);

            [$a, $o] = ConsoleText::plainPart(substr($whole, 0, $cut), $cut, true);
            $this->assertSame('│ Počet │<ok>', $a.ConsoleText::plainPart(substr($whole, $o), strlen($whole), false)[0]);
        }
    }
}
