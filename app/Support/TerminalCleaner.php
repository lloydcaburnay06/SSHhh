<?php

namespace App\Support;

/**
 * Turns raw terminal output into plain log text, chunk by chunk.
 *
 * Windows SSH servers run commands in a Windows console and send a picture of its screen:
 * codes that clear the screen and move the cursor, a window title, and a full screen of empty
 * rows that the real text is then written over. A log is not a terminal, so those codes would
 * show as junk and the empty screen as dozens of blank lines. This keeps the text and the
 * colour codes (the log shows colours) and drops the rest, including the empty screen.
 */
final class TerminalCleaner
{
    /** An escape sequence that may be cut off at the end of a chunk. */
    private string $carry = '';

    /** True after a clear-screen, until real text arrives. */
    private bool $afterClear = false;

    /** Blank rows seen after a clear-screen, held until we know whether they are the empty screen. */
    private string $pendingBlank = '';

    public function feed(string $data): string
    {
        $data = $this->carry.$data;
        $this->carry = '';

        // Hold back an escape sequence the next chunk will finish
        if (preg_match('/\x1b(?:\[[0-?]*[ -\/]*|\][^\x07\x1b]*(?:\x1b)?)?\z/', $data, $m, PREG_OFFSET_CAPTURE)) {
            $this->carry = $m[0][0];
            $data = substr($data, 0, $m[0][1]);
        }

        $out = '';
        $parts = preg_split(
            '/(\x1b\[[0-?]*[ -\/]*[@-~]|\x1b\][^\x07\x1b]*(?:\x07|\x1b\\\\)|\x1b[@-Z\\\\-_])/',
            $data,
            -1,
            PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY
        );
        foreach ($parts as $part) {
            if ($part[0] === "\x1b") {
                $out .= $this->escape($part);
            } else {
                $out .= $this->text($part);
            }
        }

        return $out;
    }

    /** Whatever is still held back once the command has ended. */
    public function finish(): string
    {
        $out = $this->pendingBlank === '' ? '' : self::keepColours($this->pendingBlank);
        $this->pendingBlank = '';
        $this->carry = '';
        $this->afterClear = false;

        return $out;
    }

    public static function clean(string $text): string
    {
        $cleaner = new self;

        return $cleaner->feed($text).$cleaner->finish();
    }

    private function escape(string $seq): string
    {
        if (! str_starts_with($seq, "\x1b[")) {
            return ''; // window title and other non-CSI codes
        }

        $final = substr($seq, -1);
        if ($final === 'm') {
            // Colours: keep them, in order with any rows still held back
            if ($this->afterClear) {
                $this->pendingBlank .= $seq;

                return '';
            }

            return $seq;
        }
        if ($final === 'J') {
            $this->afterClear = true; // clear screen: an empty screen of rows usually follows

            return '';
        }
        if (($final === 'H' || $final === 'f') && $this->afterClear) {
            // Back to the top: the rows since the clear were the empty screen
            $held = self::keepColours($this->pendingBlank);
            $this->pendingBlank = '';

            return $held;
        }

        return ''; // cursor moves, hide/show cursor, mode switches
    }

    private function text(string $text): string
    {
        if (! $this->afterClear) {
            return $text;
        }

        $blank = strspn($text, " \t\r\n");
        $this->pendingBlank .= substr($text, 0, $blank);
        if ($blank === strlen($text)) {
            return '';
        }

        // Real text: the screen is drawn, so the rows before it were blank output after all
        $out = $this->pendingBlank.substr($text, $blank);
        $this->pendingBlank = '';
        $this->afterClear = false;

        return $out;
    }

    private static function keepColours(string $held): string
    {
        preg_match_all('/\x1b\[[0-9;]*m/', $held, $m);

        return implode('', $m[0]);
    }
}
