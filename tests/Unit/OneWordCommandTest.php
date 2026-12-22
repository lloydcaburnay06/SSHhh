<?php

use App\Support\OneWordCommand;

$script = "export DEPLOY_BRANCH='main' X='a b'\ncd / || exit 1\necho \"branch=\$DEPLOY_BRANCH x=\$X\"\nfor i in 1 2; do echo line \$i; done\nexit 7";

it('has no characters a Windows command line would split or strip', function () use ($script) {
    expect(OneWordCommand::wrap($script))->not->toMatch('/[\s"\'{}\\\\]/');
});

it('runs the whole script and keeps its exit code', function () use ($script) {
    $bash = PHP_OS_FAMILY === 'Windows' ? 'C:\Program Files\Git\bin\bash.exe' : '/bin/bash';
    if (! is_file($bash)) {
        $this->markTestSkipped('bash is not installed');
    }

    // Unquoted, as OpenSSH for Windows starts the shell: the command must arrive as one word
    $commandLine = PHP_OS_FAMILY === 'Windows'
        ? '"'.$bash.'" -c '.OneWordCommand::wrap($script)
        : [$bash, '-c', OneWordCommand::wrap($script)];
    $p = proc_open($commandLine, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    $exit = proc_close($p);

    expect($out)->toBe("branch=main x=a b\nline 1\nline 2\n")
        ->and($exit)->toBe(7);
});
