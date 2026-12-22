<?php

use App\Support\TerminalCleaner;

// What a Windows SSH server sends: screen setup, an empty 40-row screen, back to the top, a title, the text
function windowsScreen(string $text): string
{
    return "\e[?9001h\e[?1004h\e[?25l\e[2J\e[m\e[H".str_repeat("\n", 38)
        ."\e[H\e]0;C:\\WINDOWS\\system32\\conhost.exe\x07\e[?25h".$text."\e[?9001l\e[?1004l\n";
}

it('drops the empty screen and screen codes from Windows output', function () {
    expect(TerminalCleaner::clean(windowsScreen("On branch main\nnothing to commit\n")))
        ->toBe("\e[mOn branch main\nnothing to commit\n\n");
});

it('gives the same result however the output is split into chunks', function () {
    $raw = windowsScreen("\e[32mDONE\e[0m Migrated\n");
    $expected = TerminalCleaner::clean($raw);

    foreach ([1, 2, 3, 7] as $size) {
        $cleaner = new TerminalCleaner;
        $out = '';
        foreach (str_split($raw, $size) as $chunk) {
            $out .= $cleaner->feed($chunk);
        }
        expect($out.$cleaner->finish())->toBe($expected);
    }
    expect($expected)->toContain("\e[32mDONE\e[0m Migrated");
});

it('leaves ordinary Linux output alone, colours and blank lines included', function () {
    $linux = "\e[32m  INFO \e[39m Nothing to migrate.\n\n\nDone\n";

    expect(TerminalCleaner::clean($linux))->toBe($linux);
});

it('keeps blank lines that follow a clear screen when real text comes next', function () {
    expect(TerminalCleaner::clean("\e[2J\n\nhello\n"))->toBe("\n\nhello\n");
});
