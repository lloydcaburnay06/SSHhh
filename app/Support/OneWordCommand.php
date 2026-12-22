<?php

namespace App\Support;

/**
 * Wraps a shell script so the SSH server receives it as a single word.
 *
 * OpenSSH on Windows with Git Bash as its shell starts `bash.exe -c <command>` without quoting
 * the command, so bash runs only its first word: `export DEPLOY_BRANCH=… \n cd … \n git pull`
 * becomes just `export`, which prints the environment and "succeeds". A command with no spaces,
 * quotes, braces or newlines survives that intact, and Linux servers run it the same way.
 *
 * The script travels base64-encoded, is written to a private temporary file (mktemp, mode 0600)
 * and run from there, so the terminal stays the script's input for prompts and Ctrl+C. The
 * file is removed afterwards and the script's exit code is passed on.
 */
final class OneWordCommand
{
    public static function wrap(string $script): string
    {
        $encoded = base64_encode($script); // only A-Z a-z 0-9 + / =

        // $IFS stands in for each space. No braces or quotes, because the Windows argument
        // parser strips them, and every $IFS is followed by a character that can't continue a
        // variable name ($IFS1 would be another variable). The script runs in the login shell's
        // bash, or in sh where there is no bash.
        return 'b='.$encoded
            .';f=$(mktemp)||exit$IFS$?'
            .';ok=;printf$IFS%s$IFS$b|base64$IFS-d>$f&&ok=y'
            .';s=$BASH;test$IFS:$s$IFS=$IFS:&&s=sh'
            .';test$IFS:$ok$IFS=$IFS:y&&$s$IFS$f'
            .';r=$?;rm$IFS-f$IFS$f;exit$IFS$r';
    }
}
