<?php

use App\Services\SshRunner;
use App\Support\ExecSession;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('only lets the person who started a run reply to it', function () {
    $me = signIn();
    $id = ExecSession::start(1, $me->id);

    $this->postJson("/api/exec-sessions/{$id}/input", ['action' => 'send', 'text' => "yes"])->assertOk();
    $this->postJson("/api/exec-sessions/{$id}/input", ['action' => 'reboot'])->assertStatus(422);

    signIn();
    $this->postJson("/api/exec-sessions/{$id}/input", ['action' => 'send', 'text' => 'x'])->assertStatus(410);

    ExecSession::finish($id);
    $this->actingAs($me);
    $this->postJson("/api/exec-sessions/{$id}/input", ['action' => 'stop'])->assertStatus(410);
});

it('keeps only the last redraw of progress-bar lines', function () {
    expect(SshRunner::collapseCarriageReturns("a\n10%\r50%\r100%\nb\r\nc"))->toBe("a\n100%\nb\nc");
});

/* Against a real SSH server, like the file manager tests (FM_SSH_HOST etc.) */
describe('in a terminal over SSH', function () {
    beforeEach(function () {
        if (! getenv('FM_SSH_HOST')) {
            $this->markTestSkipped('Set FM_SSH_HOST to run the SSH tests.');
        }
        $this->user = signIn();
        $this->pid = $this->postJson('/api/projects', projectPayload([
            'ssh_host' => getenv('FM_SSH_HOST'),
            'ssh_username' => getenv('FM_SSH_USER'),
            'ssh_password' => getenv('FM_SSH_PASS'),
            'remote_path' => getenv('FM_SSH_ROOT'),
            'environment' => 'staging',
            'command_timeout' => 5,
        ]))->json('project.id');
        $this->run = function (string $cmd, string $session, callable $heartbeat, ?callable $onPacket = null): array {
            $packets = [];

            return [app(SshRunner::class)->execute(
                projectId: $this->pid,
                mode: 'adhoc_command',
                adhocCommand: $cmd,
                emit: function (array $p) use (&$packets, $onPacket): void {
                    $packets[] = $p;
                    $onPacket && $onPacket($p);
                },
                interactive: ['session' => $session, 'heartbeat' => $heartbeat],
            ), &$packets];
        };
    });

    it('answers a yes/no question typed in the console', function () {
        $s = ExecSession::start($this->pid, $this->user->id);
        $answered = false;
        [$result] = ($this->run)(
            "printf 'Import the legacy data now? (yes/no) [yes]:\\n> '; read a; echo \"answer=[\$a]\"; [ \"\$a\" = yes ]",
            $s,
            fn () => true,
            function (array $p) use ($s, &$answered): void {
                // Reply once the question is on screen, as the person would
                if (! $answered && ($p['type'] ?? '') === 'chunk' && str_contains($p['data'], '> ')) {
                    ExecSession::push($s, ['action' => 'send', 'text' => "yes"]);
                    $answered = true;
                }
            },
        );

        expect($result['status'])->toBe('success')
            ->and($result['exit_code'])->toBe(0)
            ->and(implode("\n", array_column($result['steps'], 'output')))->toContain('answer=[yes]')
            ->and(implode("\n", array_column($result['steps'], 'output')))->not->toContain("\r");
    });

    it('waits longer than the command time limit for a reply', function () {
        $s = ExecSession::start($this->pid, $this->user->id);
        $start = microtime(true);
        $pushed = false;
        [$result] = ($this->run)('read -p "Name: " n; echo "hi $n"', $s, function () use ($s, $start, &$pushed): bool {
            // Reply after 7 s: the project's limit is 5 s, but a waiting prompt isn't cut off
            if (! $pushed && microtime(true) - $start > 7) {
                ExecSession::push($s, ['action' => 'send', 'text' => "Lloyd"]);
                $pushed = true;
            }

            return true;
        });

        expect($result['status'])->toBe('success')->and(implode("\n", array_column($result['steps'], 'output')))->toContain('hi Lloyd');
    })->skip(fn () => ! getenv('FM_SSH_SLOW'), 'Set FM_SSH_SLOW=1 to run the slow wait test.');

    it('stops when Stop is pressed', function () {
        $s = ExecSession::start($this->pid, $this->user->id);
        ExecSession::push($s, ['action' => 'stop']);
        $t = microtime(true);
        [$result] = ($this->run)('sleep 60; echo never', $s, fn () => true);

        expect(microtime(true) - $t)->toBeLessThan(10)
            ->and($result['status'])->toBe('failed')
            ->and(implode("\n", array_column($result['steps'], 'output')))->toContain('[STOPPED] Stopped from the console.')
            ->and(implode("\n", array_column($result['steps'], 'output')))->not->toContain('never');
    });

    it('stops when the browser leaves the page, and ends the whole pipeline', function () {
        $s = ExecSession::start($this->pid, $this->user->id);
        $t = microtime(true);
        // heartbeat reports the browser gone; Ctrl+C is ignored by the command, so the channel is closed
        [$result] = ($this->run)("trap '' INT; sleep 60; echo never", $s, fn () => false);

        expect(microtime(true) - $t)->toBeLessThan(20)
            ->and($result['status'])->toBe('failed')
            ->and(implode("\n", array_column($result['steps'], 'output')))->toContain('The browser left the page');
    });
});
