<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use App\Support\ExecSession;
use App\Support\Ssh\Connection;
use App\Support\Ssh\FileConnection;
use App\Support\TerminalCleaner;
use RuntimeException;
use Throwable;

final class SshRunner
{
    /** @var array{session: string, heartbeat: callable, cursor: int, stopped: string|null}|null */
    private ?array $interactive = null;

    public function __construct(
        private ProjectRepository $projects,
        private EventLogger $logger,
        private ?SshProfileRepository $profiles = null,
        private ?Notifier $notifier = null
    ) {
    }

    /**
     * Tests an SSH connection using either a saved project's credentials or form-supplied overrides.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function testConnection(array $input): array
    {
        $projectId = isset($input['project_id']) && (int) $input['project_id'] > 0
            ? (int) $input['project_id']
            : null;

        $savedBundle = null;
        if ($projectId !== null) {
            $savedBundle = $this->projects->getWithDecryptedCredentials($projectId);
        }

        $profileId = isset($input['ssh_profile_id']) && (int) $input['ssh_profile_id'] > 0
            ? (int) $input['ssh_profile_id']
            : null;
        $profileBundle = null;
        if ($profileId !== null && $this->profiles !== null) {
            $profileBundle = $this->profiles->getWithDecryptedCredentials($profileId);
        }

        $sourceProjectId = ($projectId === null && !empty($input['reuse_source_credentials']) && isset($input['source_project_id']) && (int) $input['source_project_id'] > 0)
            ? (int) $input['source_project_id']
            : null;
        $fallbackBundle = $savedBundle;
        if ($fallbackBundle === null && $sourceProjectId !== null) {
            $fallbackBundle = $this->projects->getWithDecryptedCredentials($sourceProjectId);
        }

        $savedProject = $savedBundle['project'] ?? null;
        $linkedProfile = $profileBundle['profile'] ?? null;

        $host = trim((string) ($linkedProfile['ssh_host'] ?? ($input['ssh_host'] ?? ($savedProject['ssh_host'] ?? ''))));
        $port = (int) ($linkedProfile['ssh_port'] ?? ($input['ssh_port'] ?? ($savedProject['ssh_port'] ?? 22)));
        $username = trim((string) ($linkedProfile['ssh_username'] ?? ($input['ssh_username'] ?? ($savedProject['ssh_username'] ?? ''))));
        $authType = strtolower(trim((string) ($linkedProfile['ssh_auth_type'] ?? ($input['ssh_auth_type'] ?? ($savedProject['ssh_auth_type'] ?? 'password')))));
        $remotePath = trim((string) ($input['remote_path'] ?? ($savedProject['remote_path'] ?? '')));
        $timeout = max(3, min(60, (int) ($linkedProfile['ssh_timeout'] ?? ($input['ssh_timeout'] ?? ($savedProject['ssh_timeout'] ?? 15)))));

        $password = $profileBundle !== null ? $profileBundle['password'] : (string) ($input['ssh_password'] ?? '');
        if ($password === '' && $fallbackBundle !== null) {
            $password = $fallbackBundle['password'];
        }

        $rawPrivateKey = trim((string) ($input['ssh_private_key'] ?? ''));
        $privateKey = $profileBundle !== null ? $profileBundle['private_key'] : $rawPrivateKey;
        if ($privateKey === '' && $fallbackBundle !== null) {
            $privateKey = $fallbackBundle['private_key'];
        }

        $passphrase = $profileBundle !== null ? $profileBundle['passphrase'] : (string) ($input['ssh_passphrase'] ?? '');
        if ($passphrase === '' && $rawPrivateKey === '' && $fallbackBundle !== null) {
            $passphrase = $fallbackBundle['passphrase'];
        }

        if ($host === '' || $username === '') {
            throw new InvalidArgumentException('SSH Host and SSH Username are required to test the connection.');
        }

        $target = $this->projects->formatSshTarget($username, $host, $port, $remotePath);
        $startedAt = hrtime(true);

        try {
            $conn = $this->connect(
                host: $host,
                port: $port,
                username: $username,
                authType: $authType,
                password: $password,
                privateKey: $privateKey,
                passphrase: $passphrase,
                timeout: $timeout
            );
            $ssh = $conn['ssh'];
            $fingerprint = $conn['fingerprint'];
            $banner = $conn['server_banner'];

            $probeCmd = 'echo "USER=$(whoami)"; echo "HOST=$(hostname)"; echo "OS=$(uname -srm 2>/dev/null || uname -a)"; echo "HOME_PWD=$(pwd)"';
            if ($remotePath !== '') {
                $cdExpr = $this->buildCdTarget($remotePath);
                $probeCmd .= "; if cd {$cdExpr} 2>/dev/null; then echo \"PATH_CHECK=OK (\$(pwd))\"; else echo \"PATH_CHECK=MISSING ({$remotePath})\"; fi";
            }

            $ssh->setTimeout($timeout);
            $probeOutput = trim((string) $ssh->exec($probeCmd));
            $ssh->disconnect();

            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
            $pathMissing = str_contains($probeOutput, 'PATH_CHECK=MISSING');
            $previousFingerprint = (string) ($savedProject['host_fingerprint'] ?? '');
            $keyChanged = $previousFingerprint !== '' && $fingerprint !== '' && $previousFingerprint !== $fingerprint;

            if ($projectId !== null && $savedProject !== null) {
                $this->projects->updateHostFingerprint($projectId, $fingerprint);
                $this->logger->log([
                    'project_id'   => $projectId,
                    'project_name' => (string) $savedProject['name'],
                    'category'     => 'ssh',
                    'event_type'   => 'ssh_test',
                    'status'       => $pathMissing ? 'warning' : 'success',
                    'title'        => $pathMissing
                        ? sprintf('SSH authenticated (%dms), but remote path "%s" does not exist yet', $durationMs, $remotePath)
                        : sprintf('SSH connection test succeeded (%dms)', $durationMs),
                    'ssh_target'   => $target,
                    'command_text' => 'SSH Handshake + Environment Probe',
                    'output_log'   => implode("\n", array_filter([
                        "Target: {$target}",
                        "Auth Method: {$authType}",
                        $banner !== '' ? "Server Banner: {$banner}" : null,
                        $fingerprint !== '' ? "Host Fingerprint: {$fingerprint}" : null,
                        "Latency: {$durationMs} ms",
                        "--- Remote Probe ---",
                        $probeOutput,
                    ])),
                    'exit_code'    => 0,
                    'duration_ms'  => $durationMs,
                ]);
            }

            return [
                'connected'    => true,
                'path_ok'      => !$pathMissing,
                'duration_ms'  => $durationMs,
                'fingerprint'  => $fingerprint,
                'banner'       => $banner,
                'probe_output' => $probeOutput,
                'key_changed'  => $keyChanged,
                'message'      => ($pathMissing
                    ? "SSH authenticated in {$durationMs}ms, warning: remote directory '{$remotePath}' was not found."
                    : "SSH connection verified in {$durationMs}ms.")
                    . ($keyChanged ? " Note: the server host key changed and the new key is now trusted ({$fingerprint})." : ''),
            ];
        } catch (Throwable $e) {
            $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

            if ($projectId !== null && $savedProject !== null) {
                $this->logger->log([
                    'project_id'   => $projectId,
                    'project_name' => (string) $savedProject['name'],
                    'category'     => 'ssh',
                    'event_type'   => 'ssh_test',
                    'status'       => 'failed',
                    'title'        => 'SSH connection test failed: ' . $e->getMessage(),
                    'ssh_target'   => $target,
                    'command_text' => 'SSH Handshake + Environment Probe',
                    'output_log'   => sprintf("Target: %s\nAuth Method: %s\nError: %s", $target, $authType, $e->getMessage()),
                    'exit_code'    => 255,
                    'duration_ms'  => $durationMs,
                ]);
            }

            throw new RuntimeException($e->getMessage(), 0, $e);
        }
    }

    /**
     * Lists subdirectories on the remote server for interactive folder browsing.
     *
     * @return array{current_dir: string, parent_dir: ?string, directories: list<string>}
     */
    public function listRemoteDirectories(int $projectId, ?string $path = null): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) ($path ?? $project['remote_path']));
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: (string) $bundle['password'],
            privateKey: (string) $bundle['private_key'],
            passphrase: (string) $bundle['passphrase'],
            timeout: max(3, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $cmd = "cd {$cdTarget} 2>/dev/null && pwd && ls -1 -F 2>/dev/null | grep '/$' | head -n 40";
            $output = trim((string) $ssh->exec($cmd));
            $lines = array_filter(array_map('trim', explode("\n", $output)), static fn($l) => $l !== '');
            $pwd = !empty($lines) ? array_shift($lines) : $remotePath;
            $dirs = [];
            foreach ($lines as $line) {
                $dirName = rtrim($line, '/');
                if ($dirName !== '' && $dirName !== '.' && $dirName !== '..') {
                    $dirs[] = $dirName;
                }
            }
            sort($dirs);
            $parentDir = null;
            if ($pwd !== '/' && $pwd !== '~' && $pwd !== '') {
                $p = dirname($pwd);
                $parentDir = ($p !== '' && $p !== '.') ? $p : '/';
            }
            return [
                'current_dir' => $pwd,
                'parent_dir'  => $parentDir,
                'directories' => array_values($dirs),
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Executes either the full enabled deployment pipeline ('deploy_all'),
     * a single saved command ('single_command'), or an ad-hoc command ('adhoc_command').
     *
     * @param callable(array<string, mixed>):void|null $emit
     * @return array<string, mixed>
     */
    public function execute(
        int $projectId,
        string $mode = 'deploy_all',
        ?int $commandId = null,
        ?string $adhocCommand = null,
        ?callable $emit = null,
        ?string $customDirectory = null,
        string $trigger = 'manual',
        ?array $interactive = null
    ): array {
        @set_time_limit(0);
        @ignore_user_abort(true);

        // Interactive run from the browser console: commands get a terminal, replies typed in the
        // browser reach them, and the run ends when the person presses Stop or leaves the page.
        // ['session' => ExecSession id, 'heartbeat' => callable(): bool (false = browser gone)]
        $this->interactive = $interactive === null ? null : $interactive + ['cursor' => 0, 'stopped' => null];

        $send = static function (array $payload) use ($emit): void {
            if ($emit !== null) {
                $emit($payload);
            }
        };

        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $projectName = (string) $project['name'];
        $remotePath = (string) $project['remote_path'];
        if ($customDirectory !== null && trim($customDirectory) !== '') {
            $remotePath = trim($customDirectory);
        }
        $branch = (string) $project['repo_branch'];
        $env = (string) $project['environment'];
        $target = $this->projects->formatSshTarget(
            (string) $project['ssh_username'],
            (string) $project['ssh_host'],
            (int) $project['ssh_port'],
            $remotePath
        );

        // Determine steps to execute
        $stepsToRun = [];
        if ($mode === 'single_command') {
            if ($commandId === null || $commandId <= 0) {
                throw new InvalidArgumentException('Command ID is required for single command execution.');
            }
            $cmd = $this->projects->findCommand($projectId, $commandId);
            if (!$cmd) {
                throw new InvalidArgumentException('Deployment command not found.');
            }
            $stepsToRun[] = [
                'id'                => (int) $cmd['id'],
                'name'              => (string) $cmd['name'],
                'command'           => (string) $cmd['command'],
                'stop_on_error'     => true,
                'app_state_trigger' => (string) ($cmd['app_state_trigger'] ?? 'none'),
            ];
            $category = 'command';
            $eventType = 'single_command';
            $initialTitle = sprintf('Running command: %s', $cmd['name']);
            $commandSummary = (string) $cmd['command'];
        } elseif ($mode === 'adhoc_command') {
            $cleanAdhoc = trim((string) $adhocCommand);
            if ($cleanAdhoc === '') {
                throw new InvalidArgumentException('Command text cannot be empty.');
            }
            $firstLine = mb_substr(trim(explode("\n", $cleanAdhoc)[0]), 0, 80);
            $stepsToRun[] = [
                'id'                => null,
                'name'              => 'Quick Command: ' . $firstLine,
                'command'           => $cleanAdhoc,
                'stop_on_error'     => true,
                'app_state_trigger' => 'none',
            ];
            $category = 'command';
            $eventType = 'adhoc_command';
            $initialTitle = sprintf('Running quick command: %s', $firstLine);
            $commandSummary = $cleanAdhoc;
        } else {
            $mode = 'deploy_all';
            $allCommands = $this->projects->listCommands($projectId);
            foreach ($allCommands as $cmd) {
                if (!empty($cmd['is_enabled'])) {
                    $stepsToRun[] = [
                        'id'                => (int) $cmd['id'],
                        'name'              => (string) $cmd['name'],
                        'command'           => (string) $cmd['command'],
                        'stop_on_error'     => (bool) $cmd['stop_on_error'],
                        'app_state_trigger' => (string) ($cmd['app_state_trigger'] ?? 'none'),
                    ];
                }
            }

            if (!$stepsToRun) {
                throw new InvalidArgumentException('No enabled deployment commands found. Add or enable at least one command first.');
            }

            $category = 'deployment';
            $eventType = 'deploy_all';
            $initialTitle = sprintf('Deploying %s (%d steps)', $projectName, count($stepsToRun));
            $commandSummary = implode("\n", array_map(static fn(array $s): string => $s['command'], $stepsToRun));
        }

        $holdsLock = false;
        if ($mode === 'deploy_all') {
            if (!$this->projects->acquireDeployLock($projectId)) {
                throw new RuntimeException("A deployment for '{$projectName}' is already running. Wait for it to finish before starting another one.");
            }
            $holdsLock = true;
        }

        try {
            return $this->runSteps($projectId, $mode, $project, $bundle, $projectName, $remotePath, $branch, $env, $target, $stepsToRun, $category, $eventType, $initialTitle, $commandSummary, $send, $trigger);
        } finally {
            $this->interactive = null;
            if ($holdsLock) {
                $this->projects->releaseDeployLock($projectId);
            }
        }
    }

    /**
     * @param array<string, mixed> $project
     * @param array<string, mixed> $bundle
     * @param list<array<string, mixed>> $stepsToRun
     * @return array<string, mixed>
     */
    private function runSteps(
        int $projectId,
        string $mode,
        array $project,
        array $bundle,
        string $projectName,
        string $remotePath,
        string $branch,
        string $env,
        string $target,
        array $stepsToRun,
        string $category,
        string $eventType,
        string $initialTitle,
        string $commandSummary,
        callable $send,
        string $trigger = 'manual'
    ): array {
        $envVarsMap = is_array($bundle['env_vars_map'] ?? null) ? $bundle['env_vars_map'] : [];
        $extraSecrets = array_values(array_filter(array_merge(
            [(string) ($bundle['password'] ?? ''), (string) ($bundle['passphrase'] ?? '')],
            array_map('strval', array_values($envVarsMap))
        ), static fn(string $s): bool => $s !== ''));

        $redact = static fn(string $text): string => SecretRedactor::redact($text, $extraSecrets);

        $eventId = $this->logger->log([
            'project_id'   => $projectId,
            'project_name' => $projectName,
            'category'     => $category,
            'event_type'   => $eventType,
            'status'       => 'running',
            'title'        => $initialTitle,
            'ssh_target'   => $target,
            'command_text' => $redact($commandSummary),
            'completed'    => false,
        ]);

        if ($mode === 'deploy_all') {
            $this->projects->updateProjectDeployStatus($projectId, 'running', null);
        }

        // The project that ran a command most recently goes first on the dashboard
        try {
            $this->projects->moveToTop($projectId);
        } catch (Throwable) {
            // Ordering must never stop a run
        }

        $totalSteps = count($stepsToRun);
        $startedAt = hrtime(true);
        $transcript = [];
        $stepResults = [];
        $overallStatus = 'success';
        $finalExitCode = 0;

        $headerLine = sprintf(
            "[%s] Starting %s on %s",
            date('H:i:s'),
            $mode === 'deploy_all' ? 'full deployment' : 'command execution',
            $target
        );
        $transcript[] = $headerLine;

        $flushLive = function (string $extraTail = '') use ($eventId, &$transcript, &$stepResults, $redact): void {
            $body = implode("\n", $transcript);
            if ($extraTail !== '') {
                $body .= "\n" . rtrim($extraTail, "\r\n");
            }
            $this->logger->updateLiveProgress($eventId, $redact($body), $stepResults);
        };

        $send([
            'type'        => 'init',
            'event_id'    => $eventId,
            'mode'        => $mode,
            'target'      => $target,
            'total_steps' => $totalSteps,
            'message'     => $headerLine,
        ]);
        $flushLive();

        $ssh = null;
        try {
            $conn = $this->connect(
                host: (string) $project['ssh_host'],
                port: (int) $project['ssh_port'],
                username: (string) $project['ssh_username'],
                authType: (string) $project['ssh_auth_type'],
                password: $bundle['password'],
                privateKey: $bundle['private_key'],
                passphrase: $bundle['passphrase'],
                timeout: (int) $project['ssh_timeout'],
                expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
            );
            $ssh = $conn['ssh'];
            $fingerprint = $conn['fingerprint'];
            $this->projects->updateHostFingerprint($projectId, $fingerprint);

            $connLine = sprintf(
                "[%s] Authenticated via SSH (%s)%s",
                date('H:i:s'),
                $project['ssh_auth_type'],
                $fingerprint !== '' ? " • Host key {$fingerprint}" : ''
            );
            $transcript[] = $connLine;
            $send([
                'type'        => 'connected',
                'fingerprint' => $fingerprint,
                'message'     => $connLine,
            ]);
            $flushLive();

            $ssh->disableQuietMode();
            $ssh->setTimeout((int) $project['command_timeout']);

            $symlinkInfo = null;
            if ($mode === 'deploy_all') {
                if (!empty($project['backup_db_before_deploy'])) {
                    $this->runPreDeployBackup($ssh, $project, $remotePath, $send, $transcript);
                    $flushLive();
                }

                if (($project['deploy_strategy'] ?? 'direct') === 'symlink') {
                    $symlinkInfo = $this->prepareSymlinkRelease($ssh, $project, $remotePath, $send, $transcript);
                    if ($symlinkInfo !== null) {
                        $remotePath = $symlinkInfo['release_dir'];
                    }
                    $flushLive();
                }
            }

            foreach ($stepsToRun as $index => $step) {
                $stepNum = $index + 1;
                $stepStart = hrtime(true);
                $stepHeader = sprintf(
                    "\n[%s] === Step %d/%d: %s ===\n$ %s",
                    date('H:i:s'),
                    $stepNum,
                    $totalSteps,
                    $step['name'],
                    str_replace("\n", "\n  ", $redact($step['command']))
                );
                $transcript[] = $stepHeader;

                $send([
                    'type'        => 'step_start',
                    'step_number' => $stepNum,
                    'total_steps' => $totalSteps,
                    'command_id'  => $step['id'],
                    'name'        => $step['name'],
                    'command'     => $redact($step['command']),
                    'message'     => $stepHeader,
                ]);
                $flushLive();

                $wrappedCommand = $this->wrapRemoteCommand(
                    command: $step['command'],
                    remotePath: $remotePath,
                    branch: $branch,
                    environment: $env,
                    stopOnError: $step['stop_on_error'],
                    envVars: $envVarsMap
                );

                $stepOutput = '';
                $lastFlushAt = microtime(true);
                $onChunk = static function (string $chunk) use (&$stepOutput, &$lastFlushAt, $send, $stepNum, $redact, $flushLive): void {
                    $safeChunk = $redact($chunk);
                    $stepOutput .= $safeChunk;
                    $send([
                        'type'        => 'chunk',
                        'step_number' => $stepNum,
                        'data'        => $safeChunk,
                    ]);
                    $now = microtime(true);
                    if (($now - $lastFlushAt) >= 0.45) {
                        $lastFlushAt = $now;
                        $flushLive($stepOutput);
                    }
                };

                // Windows servers send screen-drawing codes and an empty screen; keep only the text
                $cleaner = new TerminalCleaner;
                $rawOnChunk = $onChunk;
                $onChunk = static function (string $chunk) use ($cleaner, $rawOnChunk): void {
                    $text = $cleaner->feed($chunk);
                    if ($text !== '') {
                        $rawOnChunk($text);
                    }
                };

                $stoppedBy = null;
                if ($this->interactive !== null) {
                    $run = $this->execInteractive($ssh, $wrappedCommand, $onChunk, (int) $project['command_timeout']);
                    $execResult = true;
                    $timedOut = false;
                    $rawExit = $run['exit'];
                    $stoppedBy = $run['stopped'];
                    // Progress bars redraw a line with \r; keep only the final state in the log
                    $stepOutput = self::collapseCarriageReturns($stepOutput);
                } else {
                    $execResult = $ssh->exec($wrappedCommand, $onChunk);
                    $timedOut = $ssh->isTimeout();
                    $rawExit = $ssh->getExitStatus();
                }
                $tail = $cleaner->finish();
                if ($tail !== '') {
                    $rawOnChunk($tail);
                }

                $stepDurationMs = (int) round((hrtime(true) - $stepStart) / 1_000_000);
                if ($stoppedBy !== null) {
                    $notice = $stoppedBy === 'disconnected'
                        ? "\n[STOPPED] The browser left the page, so the command was stopped."
                        : "\n[STOPPED] Stopped from the console.";
                    $stepOutput .= $notice;
                    $send(['type' => 'chunk', 'step_number' => $stepNum, 'data' => $notice . "\n"]);
                    // A stop always ends the whole run, whatever the step's stop-on-error setting
                    $step['stop_on_error'] = true;
                }

                if ($timedOut) {
                    $exitCode = 124;
                    $timeoutNotice = sprintf("\n[ERROR] Command timed out after %d seconds.", (int) $project['command_timeout']);
                    $stepOutput .= $timeoutNotice;
                    $send([
                        'type'        => 'chunk',
                        'step_number' => $stepNum,
                        'data'        => $timeoutNotice . "\n",
                    ]);
                } elseif ($execResult === false && $rawExit === false) {
                    $exitCode = 255;
                } else {
                    $exitCode = is_int($rawExit) ? $rawExit : 0;
                }

                if ($stepOutput !== '') {
                    $transcript[] = rtrim($stepOutput, "\r\n");
                }

                if ($step['id'] !== null) {
                    $this->projects->updateCommandExecutionMetrics((int) $step['id'], $exitCode, $stepDurationMs);
                }

                $stepSucceeded = ($exitCode === 0);
                $stepStatus = $stepSucceeded ? 'success' : ($step['stop_on_error'] ? 'failed' : 'warning');

                if ($stepSucceeded && !empty($step['app_state_trigger']) && in_array($step['app_state_trigger'], ['down', 'up'], true)) {
                    $this->projects->updateProjectAppState($projectId, $step['app_state_trigger']);
                }

                $currentProject = $this->projects->find($projectId);
                $currentAppStatus = $currentProject['app_status'] ?? 'unknown';

                $stepFooter = sprintf(
                    "[%s] -> Exit code %d (%s)",
                    date('H:i:s'),
                    $exitCode,
                    $this->formatDuration($stepDurationMs)
                );
                $transcript[] = $stepFooter;

                $stepRecord = [
                    'step_number' => $stepNum,
                    'command_id'  => $step['id'],
                    'name'        => $step['name'],
                    'command'     => $redact($step['command']),
                    'status'      => $stepStatus,
                    'exit_code'   => $exitCode,
                    'duration_ms' => $stepDurationMs,
                    'output'      => $redact($stepOutput),
                ];
                $stepResults[] = $stepRecord;

                $send([
                    'type'        => 'step_end',
                    'step_number' => $stepNum,
                    'command_id'  => $step['id'],
                    'status'      => $stepStatus,
                    'exit_code'   => $exitCode,
                    'duration_ms' => $stepDurationMs,
                    'app_status'  => $currentAppStatus,
                    'message'     => $stepFooter,
                ]);
                $flushLive();

                if (!$stepSucceeded) {
                    $finalExitCode = $exitCode;
                    if ($step['stop_on_error']) {
                        $overallStatus = 'failed';
                        $abortMsg = sprintf(
                            "\n[%s] Pipeline halted at step %d/%d due to non-zero exit code (%d).",
                            date('H:i:s'),
                            $stepNum,
                            $totalSteps,
                            $exitCode
                        );
                        $transcript[] = $abortMsg;
                        $send([
                            'type'    => 'aborted',
                            'message' => $abortMsg,
                        ]);
                        $flushLive();
                        break;
                    }
                }
            }

            if ($symlinkInfo !== null) {
                if ($overallStatus === 'success') {
                    $this->activateSymlinkRelease($ssh, $project, $symlinkInfo, $send, $transcript);
                } else {
                    $failMsg = "\n[ATOMIC] Deployment failed. Active release remains unchanged pointing to previous release.\n";
                    $transcript[] = $failMsg;
                    $send(['type' => 'chunk', 'step_number' => $totalSteps, 'data' => $failMsg]);
                }
            }

            if ($overallStatus === 'success' && $mode === 'deploy_all' && !empty($project['health_check_url'])) {
                $this->runHealthCheckVerification($project, $send, $transcript);
            }
        } catch (Throwable $e) {
            $overallStatus = 'failed';
            $finalExitCode = $finalExitCode !== 0 ? $finalExitCode : 255;
            $errLine = sprintf("\n[%s] [SSH ERROR] %s", date('H:i:s'), $redact($e->getMessage()));
            $transcript[] = $errLine;
            $send([
                'type'    => 'error',
                'message' => $redact($e->getMessage()),
            ]);
        } finally {
            if ($ssh instanceof SSH2 && $ssh->isConnected()) {
                $ssh->disconnect();
            }
        }

        $totalDurationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $completedStepsCount = count(array_filter(
            $stepResults,
            static fn(array $r): bool => $r['exit_code'] === 0
        ));

        if ($mode === 'deploy_all') {
            $finalTitle = $overallStatus === 'success'
                ? sprintf('Deployment succeeded (%d/%d steps in %s)', $completedStepsCount, $totalSteps, $this->formatDuration($totalDurationMs))
                : sprintf('Deployment failed (%d/%d steps completed, exit %d)', $completedStepsCount, $totalSteps, $finalExitCode);

            $this->projects->updateProjectDeployStatus($projectId, $overallStatus, $totalDurationMs);
        } else {
            $label = $stepsToRun[0]['name'] ?? 'Command';
            $finalTitle = $overallStatus === 'success'
                ? sprintf('%s — succeeded (%s)', $label, $this->formatDuration($totalDurationMs))
                : sprintf('%s — failed (exit %d)', $label, $finalExitCode);
        }

        $summaryLine = sprintf(
            "\n[%s] Finished with status: %s (%s)",
            date('H:i:s'),
            strtoupper($overallStatus),
            $this->formatDuration($totalDurationMs)
        );
        $transcript[] = $summaryLine;
        $fullTranscript = $redact(implode("\n", $transcript));

        $this->logger->finalize($eventId, [
            'status'      => $overallStatus,
            'title'       => $finalTitle,
            'output_log'  => $fullTranscript,
            'steps'       => $stepResults,
            'exit_code'   => $finalExitCode,
            'duration_ms' => $totalDurationMs,
        ]);

        if ($mode === 'deploy_all' && $this->notifier !== null) {
            $this->notifier->notifyDeployResult(
                $project,
                $overallStatus,
                $finalTitle,
                $totalDurationMs,
                $finalExitCode,
                ['trigger' => $trigger]
            );
        }

        $finalPayload = [
            'type'        => 'complete',
            'event_id'    => $eventId,
            'mode'        => $mode,
            'status'      => $overallStatus,
            'title'       => $finalTitle,
            'exit_code'   => $finalExitCode,
            'duration_ms' => $totalDurationMs,
            'steps'       => $stepResults,
            'project'     => $this->projects->find($projectId),
            'commands'    => $this->projects->listCommands($projectId),
        ];

        $send($finalPayload);

        return $finalPayload;
    }

    /**
     * @return array{ssh: SSH2, fingerprint: string, server_banner: string}
     */
    private function connect(
        string $host,
        int $port,
        string $username,
        string $authType,
        string $password,
        string $privateKey,
        string $passphrase,
        int $timeout,
        string $expectedFingerprint = '',
        bool $sftp = false
    ): array {
        // SFTP extends SSH2, so the host-key pinning and login below apply to file access too
        $ssh = $sftp ? new FileConnection($host, $port, $timeout) : new Connection($host, $port, $timeout);

        $hostKeyRaw = $ssh->getServerPublicHostKey();
        if ($hostKeyRaw === false) {
            throw new RuntimeException("Could not reach SSH server {$host}:{$port} (connection refused, timed out, or blocked by firewall).");
        }
        $fingerprint = $this->computeOpenSshFingerprint(is_string($hostKeyRaw) ? $hostKeyRaw : '');

        // Host key pinning: refuse to send credentials to a server whose key changed.
        if ($expectedFingerprint !== '' && $fingerprint !== '' && !hash_equals($expectedFingerprint, $fingerprint)) {
            $ssh->disconnect();
            throw new RuntimeException(
                "HOST KEY MISMATCH for {$host}:{$port}. Expected {$expectedFingerprint} but server presented {$fingerprint}. "
                . 'This can mean the server was reinstalled/migrated — or that someone is intercepting the connection. '
                . 'Credentials were NOT sent. If the change is expected, run "Test SSH Connection" in the project settings to trust the new key.'
            );
        }
        $serverIdent = $ssh->getServerIdentification();
        $banner = is_string($serverIdent) ? trim($serverIdent) : '';

        if ($authType === 'key') {
            if ($privateKey === '') {
                throw new RuntimeException('No SSH private key is stored for this project. Edit SSH settings to add one.');
            }
            $keyObj = $passphrase !== ''
                ? PublicKeyLoader::load($privateKey, $passphrase)
                : PublicKeyLoader::load($privateKey);

            if (!$ssh->login($username, $keyObj)) {
                throw new RuntimeException("SSH key authentication failed for {$username}@{$host}:{$port}.");
            }
        } else {
            if ($password === '') {
                throw new RuntimeException('No SSH password is stored for this project. Edit SSH settings to save your password.');
            }
            if (!$ssh->login($username, $password)) {
                throw new RuntimeException("SSH password authentication failed for {$username}@{$host}:{$port}.");
            }
        }

        return [
            'ssh'           => $ssh,
            'fingerprint'   => $fingerprint,
            'server_banner' => $banner,
        ];
    }

    /**
     * Runs one step inside a terminal (PTY) so prompts work, passing on what the person types in
     * the browser console. No time limit while the browser is connected: it ends when the
     * command exits, when Stop is pressed, or when the browser goes away.
     *
     * @param callable(string): void $onChunk
     * @return array{exit: int, stopped: string|null}
     */
    private function execInteractive(SSH2 $ssh, string $command, callable $onChunk, int $restoreTimeout): array
    {
        $ctx = &$this->interactive;
        $ssh->setWindowColumns(160);
        $ssh->setWindowRows(40);
        $ssh->enablePTY();
        $ssh->setTimeout(max(10, min(60, $restoreTimeout)));

        // Pagers (git log, systemctl…) would wait for a keypress nobody sees
        $command = "export PAGER=cat GIT_PAGER=cat SYSTEMD_PAGER= MANPAGER=cat\n" . $command;

        if ($ssh->exec($command) === false) {
            $ssh->disablePTY();
            $ssh->setTimeout($restoreTimeout);
            return ['exit' => 255, 'stopped' => null];
        }

        $ssh->setTimeout(0.25);
        $carry = '';
        $stopAt = null;
        $lastBeat = microtime(true);
        $emit = static function (string $data) use (&$carry, $onChunk): void {
            // The terminal sends \r\n line breaks; hold a trailing \r until the next chunk
            $data = $carry . $data;
            $carry = '';
            if (str_ends_with($data, "\r")) {
                $carry = "\r";
                $data = substr($data, 0, -1);
            }
            $data = str_replace("\r\n", "\n", $data);
            if ($data !== '') {
                $onChunk($data);
            }
        };
        $write = static function (string $data) use ($ssh): void {
            try {
                $ssh->write($data, SSH2::CHANNEL_EXEC);
            } catch (Throwable) {
                // The command already ended
            }
        };

        try {
            while (true) {
                $chunk = $ssh->read('', SSH2::READ_NEXT, SSH2::CHANNEL_EXEC);
                if (is_string($chunk) && $chunk !== '') {
                    $emit($chunk);
                } elseif (!$ssh->isTimeout() || !$ssh->isPTYOpen()) {
                    break; // the command finished and the channel closed
                }

                foreach (ExecSession::take($ctx['session'], $ctx['cursor']) as $msg) {
                    match ($msg['action'] ?? '') {
                        // Enter is sent as \r, like a real terminal (the server turns it into a newline)
                        'send'   => $write((string) ($msg['text'] ?? '') . "\r"),
                        'ctrl_c' => $write("\x03"),
                        'ctrl_d' => $write("\x04"),
                        'stop'   => $stopAt ??= (function () use ($write, &$ctx): float {
                            $ctx['stopped'] = 'stop';
                            $write("\x03");
                            return microtime(true);
                        })(),
                        default  => null,
                    };
                }

                $now = microtime(true);
                if ($now - $lastBeat >= 5) {
                    $lastBeat = $now;
                    // Keeps the Cloudflare tunnel from closing a quiet connection, and tells us
                    // when the browser has gone away
                    if (!($ctx['heartbeat'])() && $stopAt === null) {
                        $ctx['stopped'] = 'disconnected';
                        $write("\x03");
                        $stopAt = $now;
                    }
                }
                // Ctrl+C was ignored: close the channel (the server hangs up the command)
                if ($stopAt !== null && $now - $stopAt > 4) {
                    break;
                }
            }
        } finally {
            if ($carry !== '') {
                $onChunk("\n");
            }
            $exit = $ssh->getExitStatus();
            $ssh->disablePTY(); // closes the channel if it is still open
            $ssh->setTimeout($restoreTimeout);
        }

        return [
            'exit'    => is_int($exit) ? $exit : ($ctx['stopped'] !== null ? 130 : 255),
            'stopped' => $ctx['stopped'],
        ];
    }

    /** Keeps only the last redraw of lines rewritten with \r (progress bars). */
    public static function collapseCarriageReturns(string $text): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $text));
        foreach ($lines as $i => $line) {
            $trimmed = rtrim($line, "\r");
            $pos = strrpos($trimmed, "\r");
            $lines[$i] = $pos === false ? $trimmed : substr($trimmed, $pos + 1);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $envVars
     */
    private function wrapRemoteCommand(
        string $command,
        string $remotePath,
        string $branch,
        string $environment,
        bool $stopOnError,
        array $envVars = []
    ): string {
        // Normalize CRLF -> LF so Linux/macOS shells never encounter stray \r characters
        $clean = str_replace(["\r\n", "\r"], "\n", trim($command));

        // Expand {{VAR}} placeholders with project variables (and built-ins)
        $replacements = [
            '{{DEPLOY_BRANCH}}' => $branch,
            '{{DEPLOY_ENV}}'    => $environment,
            '{{REMOTE_PATH}}'   => $remotePath,
        ];
        foreach ($envVars as $k => $v) {
            $replacements['{{' . $k . '}}'] = $v;
        }
        $clean = strtr($clean, $replacements);

        $lines = [];
        $exports = [
            'DEPLOY_BRANCH=' . $this->posixQuote($branch),
            'DEPLOY_ENV=' . $this->posixQuote($environment),
        ];
        foreach ($envVars as $k => $v) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $k)) {
                $exports[] = $k . '=' . $this->posixQuote((string) $v);
            }
        }
        $lines[] = 'export ' . implode(' ', $exports);

        if ($remotePath !== '') {
            $cdTarget = $this->buildCdTarget($remotePath);
            $errMsg = $this->posixQuote("Remote working directory does not exist: {$remotePath}");
            $lines[] = "cd {$cdTarget} || { echo {$errMsg} >&2; exit 1; }";
        }

        if ($stopOnError && str_contains($clean, "\n")) {
            $lines[] = 'set -e';
        }

        $lines[] = $clean;

        return implode("\n", $lines);
    }

    private function buildCdTarget(string $remotePath): string
    {
        if ($remotePath === '~') {
            return '~';
        }
        if (str_starts_with($remotePath, '~/')) {
            return '~/' . $this->posixQuote(substr($remotePath, 2));
        }

        return $this->posixQuote($remotePath);
    }

    private function posixQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
    /**
     * Normalizes a shell script to POSIX LF line endings and trims outer whitespace
     * so Linux/macOS remote shells never encounter syntax errors from Windows CRLF (\r).
     */
    private function cleanScript(string $script): string
    {
        return str_replace(["\r\n", "\r"], "\n", trim($script));
    }

    private function computeOpenSshFingerprint(string $publicHostKey): string
    {
        if ($publicHostKey === '') {
            return '';
        }

        $parts = preg_split('/\s+/', trim($publicHostKey));
        if (!is_array($parts) || count($parts) < 2) {
            return '';
        }

        $blob = base64_decode($parts[1], true);
        if ($blob === false) {
            return '';
        }

        $algo = $parts[0];
        $hash = rtrim(base64_encode(hash('sha256', $blob, true)), '=');

        return "{$algo} SHA256:{$hash}";
    }

    private function formatDuration(int $ms): string
    {
        if ($ms < 1000) {
            return "{$ms}ms";
        }
        return number_format($ms / 1000, 2) . 's';
    }

    /**
     * Inspect remote server vital metrics (OS, uptime, load averages, RAM %, Disk %, active services).
     *
     * @return array<string, mixed>
     */
    public function getServerPulse(int $projectId): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $remotePath = trim((string) $project['remote_path']);
            $targetDir = ($remotePath !== '' && $remotePath !== '~') ? escapeshellarg($remotePath) : '~';

            $script = <<<'BASH'
echo "===OS==="
uname -srm 2>/dev/null || uname -a 2>/dev/null
echo "===UPTIME==="
uptime 2>/dev/null
echo "===MEMORY==="
free -m 2>/dev/null || cat /proc/meminfo 2>/dev/null | head -n 4
echo "===DISK==="
df -hP __TARGET_DIR__ 2>/dev/null || df -hP . 2>/dev/null || df -hP / 2>/dev/null
echo "===ACCOUNT_DISK==="
du -sh ~ 2>/dev/null || du -sh . 2>/dev/null
echo "===ACCOUNT_RSS==="
ps -u $(whoami) -o rss --no-headers 2>/dev/null | awk '{sum+=$1} END {print sum}'
echo "===ACCOUNT_PROCS==="
ps -u $(whoami) --no-headers 2>/dev/null | wc -l
echo "===ACCOUNT_PROCS_LIST==="
ps -u $(whoami) -o pid,rss,%cpu,comm --sort=-rss --no-headers 2>/dev/null | head -n 6
echo "===SERVICES==="
if command -v systemctl >/dev/null 2>&1; then
  for s in nginx apache2 caddy php8.4-fpm php8.3-fpm php8.2-fpm php8.1-fpm php8.0-fpm php7.4-fpm php-fpm mysql mariadb mysqld postgresql redis redis-server supervisor supervisord; do
    st=$(systemctl is-active "$s" 2>/dev/null)
    if [ "$st" = "active" ] || [ "$st" = "failed" ] || [ "$st" = "activating" ]; then
      echo "$s:$st"
    fi
  done
fi
echo "===PHP==="
php -v 2>/dev/null | head -n 1
BASH;
            $fullCmd = str_replace(["\r\n", "\r", '__TARGET_DIR__'], ["\n", "\n", $targetDir], $script);
            $rawOutput = (string) $ssh->exec($fullCmd);
            return $this->parseServerPulseOutput($rawOutput, (string) $project['remote_path'], (string) $project['ssh_username']);
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Reads remote .env and .env.example, comparing keys to detect missing environment variables.
     *
     * @return array<string, mixed>
     */
    public function getRemoteEnv(int $projectId): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $cmd = "cd {$cdTarget} && pwd && (if [ -f shared/.env ]; then cat shared/.env; elif [ -f .env ]; then cat .env; elif [ -f current/.env ]; then cat current/.env; else echo '__DEPLOYER_NO_ENV__'; fi) && echo '===EXAMPLE===' && (if [ -f .env.example ]; then cat .env.example; elif [ -f current/.env.example ]; then cat current/.env.example; else echo '__DEPLOYER_NO_EXAMPLE__'; fi)";
            $output = (string) $ssh->exec($cmd);

            $parts = explode('===EXAMPLE===', $output, 2);
            $envPart = $parts[0] ?? '';
            $examplePart = $parts[1] ?? '';

            $envLines = explode("\n", trim($envPart));
            $pwd = array_shift($envLines);
            $envBody = implode("\n", $envLines);

            $hasEnv = !str_contains($envBody, '__DEPLOYER_NO_ENV__');
            $hasExample = !str_contains($examplePart, '__DEPLOYER_NO_EXAMPLE__');

            $envContent = $hasEnv ? trim($envBody) : '';
            $exampleContent = $hasExample ? trim($examplePart) : '';

            $envKeys = $this->extractEnvKeys($envContent);
            $exampleKeys = $this->extractEnvKeys($exampleContent);

            $missingInEnv = array_values(array_diff($exampleKeys, $envKeys));
            $extraInEnv = array_values(array_diff($envKeys, $exampleKeys));

            return [
                'current_dir'    => $pwd,
                'has_env'        => $hasEnv,
                'env'            => $envContent,
                'has_example'    => $hasExample,
                'env_example'    => $exampleContent,
                'missing_keys'   => $missingInEnv,
                'extra_keys'     => $extraInEnv,
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Creates an automated timestamped backup and saves new remote .env content.
     *
     * @return array<string, mixed>
     */
    public function saveRemoteEnv(int $projectId, string $content): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $b64 = base64_encode($content);
            $timestamp = date('Ymd_His');

            $script = <<<BASH
cd {$cdTarget} || exit 1
TARGET_FILE=".env"
if [ -d "shared" ]; then
    TARGET_FILE="shared/.env"
fi
if [ -f "\$TARGET_FILE" ]; then
    cp "\$TARGET_FILE" "\${TARGET_FILE}.backup.{$timestamp}" || exit 2
fi
echo '{$b64}' | (base64 -d 2>/dev/null || base64 --decode) > "\$TARGET_FILE" || exit 3
chmod 600 "\$TARGET_FILE" 2>/dev/null || true
echo "SAVED:\$TARGET_FILE:\${TARGET_FILE}.backup.{$timestamp}"
BASH;

            $output = trim((string) $ssh->exec($this->cleanScript($script)));
            $exitCode = $ssh->getExitStatus();
            if ($exitCode !== 0) {
                throw new RuntimeException("Failed to save remote .env (exit code {$exitCode}): " . $output);
            }

            $this->logger->log([
                'project_id'   => $projectId,
                'project_name' => (string) $project['name'],
                'category'     => 'audit',
                'event_type'   => 'env_updated',
                'status'       => 'info',
                'title'        => 'Updated remote .env configuration',
                'ssh_target'   => $project['ssh_username'] . '@' . $project['ssh_host'],
                'output_log'   => "Remote .env updated. Backup created: .env.backup.{$timestamp}",
            ]);

            return [
                'ok'            => true,
                'message'       => 'Remote .env updated successfully.',
                'backup_file'   => ".env.backup.{$timestamp}",
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Discovers remote application error logs and fetches the tail of a specified or default log.
     *
     * @return array<string, mixed>
     */
    public function getRemoteLogs(int $projectId, ?string $requestedFile = null, int $lines = 300): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $lines = max(50, min(1500, $lines));

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var \phpseclib3\Net\SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);

            $scanScript = <<<BASH
cd {$cdTarget} 2>/dev/null || exit 1
FILES=\$(
    for d in "storage/logs" "shared/storage/logs" "logs"; do
        if [ -d "\$d" ]; then
            find "\$d" -maxdepth 2 -type f \( -name "*.log" -o -name "error_log" \) 2>/dev/null
        fi
    done
    [ -f "error_log" ] && echo "error_log"
    [ -f "../error_log" ] && echo "../error_log"
    if [ -d "../logs" ]; then
        find "../logs" -maxdepth 1 -type f \( -name "*.log" -o -name "error_log" \) 2>/dev/null
    fi
)
printf '%s\n' "\$FILES" | awk 'NF && !seen[\$0]++' | while IFS= read -r rf; do
    if [ -f "\$rf" ]; then
        meta=\$(ls -lh "\$rf" 2>/dev/null | awk '{print \$5 " " \$6 " " \$7 " " \$8}')
        printf '%s\t%s\n' "\$rf" "\$meta"
    fi
done
BASH;
            $scanOut = trim((string) $ssh->exec($this->cleanScript($scanScript)));
            $scanLines = array_filter(array_map('trim', explode("\n", $scanOut)), static fn($l) => $l !== '');

            $availableLogs = [];
            foreach ($scanLines as $line) {
                [$rf, $statRes] = array_pad(explode("\t", $line, 2), 2, '');
                $cleanRf = $this->sanitizeLogPath($rf);
                if ($cleanRf === null) {
                    continue;
                }
                $statRes = trim($statRes);
                $availableLogs[] = [
                    'path' => $cleanRf,
                    'name' => basename($cleanRf),
                    'size' => strtok($statRes, ' ') ?: '0B',
                    'meta' => $statRes,
                ];
            }

            $selectedFile = null;
            if ($requestedFile !== null && $requestedFile !== '') {
                $cleanReq = $this->sanitizeLogPath($requestedFile);
                if ($cleanReq !== null) {
                    $selectedFile = $cleanReq;
                }
            }

            if ($selectedFile === null) {
                foreach (['storage/logs/laravel.log', 'shared/storage/logs/laravel.log', 'error_log'] as $pref) {
                    foreach ($availableLogs as $al) {
                        if ($al['path'] === $pref) {
                            $selectedFile = $pref;
                            break 2;
                        }
                    }
                }
                if ($selectedFile === null && !empty($availableLogs)) {
                    $selectedFile = $availableLogs[0]['path'];
                }
            }

            $content = '';
            $fileSize = '0B';
            $fileLines = 0;
            $exists = false;

            if ($selectedFile !== null) {
                $quoted = $this->posixQuote($selectedFile);
                $fetchScript = <<<BASH
cd {$cdTarget} 2>/dev/null || exit 1
if [ -f {$quoted} ]; then
    echo "EXISTS"
    wc -l {$quoted} 2>/dev/null | awk '{print \$1}'
    ls -lh {$quoted} 2>/dev/null | awk '{print \$5}'
    echo "===CONTENT==="
    tail -n {$lines} {$quoted} 2>/dev/null
fi
BASH;
                $fetchOut = (string) $ssh->exec($this->cleanScript($fetchScript));
                if (str_starts_with(trim($fetchOut), 'EXISTS')) {
                    $exists = true;
                    $parts = explode("===CONTENT===\n", $fetchOut, 2);
                    if (isset($parts[0])) {
                        $metaLines = explode("\n", trim($parts[0]));
                        $fileLines = isset($metaLines[1]) ? (int) $metaLines[1] : 0;
                        $fileSize = isset($metaLines[2]) ? trim($metaLines[2]) : '0B';
                    }
                    $content = $parts[1] ?? '';
                }
            }

            return [
                'ok'             => true,
                'available_logs' => array_values($availableLogs),
                'selected_file'  => $selectedFile ?? '',
                'content'        => $content,
                'exists'         => $exists,
                'file_size'      => $fileSize,
                'line_count'     => $fileLines,
                'tail_lines'     => $lines,
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Truncates / clears a remote log file to empty (size 0).
     *
     * @return array<string, mixed>
     */
    public function clearRemoteLog(int $projectId, string $file): array
    {
        $cleanFile = $this->sanitizeLogPath($file);
        if ($cleanFile === null) {
            throw new \InvalidArgumentException('Invalid remote log file path.');
        }

        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var \phpseclib3\Net\SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $quoted = $this->posixQuote($cleanFile);

            $script = <<<BASH
cd {$cdTarget} 2>/dev/null || exit 1
if [ -f {$quoted} ]; then
    : > {$quoted} || truncate -s 0 {$quoted} 2>/dev/null || exit 2
    echo "CLEARED"
else
    echo "NOT_FOUND"
    exit 3
fi
BASH;
            $out = trim((string) $ssh->exec($this->cleanScript($script)));
            if (!str_contains($out, 'CLEARED')) {
                throw new \RuntimeException("Failed to clear remote log '{$cleanFile}': " . $out);
            }

            $this->logger->log([
                'project_id'   => $projectId,
                'project_name' => (string) $project['name'],
                'category'     => 'audit',
                'event_type'   => 'log_cleared',
                'status'       => 'info',
                'title'        => "Cleared remote error log: {$cleanFile}",
                'ssh_target'   => $project['ssh_username'] . '@' . $project['ssh_host'],
                'output_log'   => "Truncated remote log file '{$cleanFile}' to 0 bytes.",
            ]);

            return [
                'ok'           => true,
                'message'      => "Remote log '{$cleanFile}' has been cleared successfully.",
                'cleared_file' => $cleanFile,
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Download filename for a remote log, e.g. "my-app-laravel.log".
     */
    public function remoteLogDownloadName(int $projectId, string $file): string
    {
        $cleanFile = $this->sanitizeLogPath($file);
        if ($cleanFile === null) {
            throw new InvalidArgumentException('Invalid remote log file path.');
        }
        $project = $this->projects->find($projectId);
        if ($project === null) {
            throw new InvalidArgumentException('Project not found.');
        }
        $downloadFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($cleanFile));
        $projectSlug = preg_replace('/[^a-zA-Z0-9_-]/', '-', strtolower((string) $project['name'])) ?: 'project';

        return "{$projectSlug}-{$downloadFilename}";
    }

    /**
     * Streams the full remote log file, chunk by chunk, to $write (for a streamed download).
     *
     * @param callable(string): void $write
     */
    public function streamRemoteLogDownload(int $projectId, string $file, callable $write): void
    {
        $cleanFile = $this->sanitizeLogPath($file);
        if ($cleanFile === null) {
            throw new InvalidArgumentException('Invalid remote log file path.');
        }

        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var \phpseclib3\Net\SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $quoted = $this->posixQuote($cleanFile);

            $ssh->exec("cd {$cdTarget} 2>/dev/null && [ -f {$quoted} ] && cat {$quoted}", static function (string $chunk) use ($write): void {
                $write($chunk);
            });
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Sanitizes and validates a requested log file path to prevent directory traversal and injection.
     */
    /**
     * Reads a point-in-time snapshot of a remote log: its byte size at that moment and
     * (up to) the newest $maxBytes of that content. Pass the size to consumeRemoteLog()
     * later so only what was read gets removed.
     *
     * @return array{file: string, size: int, content: string, truncated: bool, project: array<string, mixed>}
     */
    public function snapshotRemoteLog(int $projectId, string $file, int $maxBytes = 2000000): array
    {
        $cleanFile = $this->sanitizeLogPath($file);
        if ($cleanFile === null) {
            throw new \InvalidArgumentException('Invalid remote log file path.');
        }
        $maxBytes = max(10000, min(5000000, $maxBytes));

        [$ssh, $project, $cdTarget] = $this->openLogSession($projectId);
        try {
            $q = $this->posixQuote($cleanFile);
            $script = <<<BASH
cd {$cdTarget} 2>/dev/null || exit 1
[ -f {$q} ] || { echo "NOT_FOUND"; exit 3; }
SIZE=\$(wc -c < {$q} | tr -d ' ')
echo "SIZE=\$SIZE"
echo "===CONTENT==="
if [ "\$SIZE" -gt {$maxBytes} ]; then head -c "\$SIZE" {$q} | tail -c {$maxBytes}; else head -c "\$SIZE" {$q}; fi
BASH;
            $out = (string) $ssh->exec($this->cleanScript($script));
            if (str_starts_with(trim($out), 'NOT_FOUND')) {
                throw new \RuntimeException("Remote log '{$cleanFile}' was not found.");
            }
            if (!preg_match('/^SIZE=(\d+)\n===CONTENT===\n/', $out, $m)) {
                throw new \RuntimeException("Could not read remote log '{$cleanFile}'.");
            }
            $size = (int) $m[1];
            return [
                'file'      => $cleanFile,
                'size'      => $size,
                'content'   => substr($out, strlen($m[0])),
                'truncated' => $size > $maxBytes,
                'project'   => $project,
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Snapshot of every Laravel log file that changed recently: storage/logs/laravel*.log
     * (and shared/storage/logs for release-based deploys), modified in the last 2 days.
     * Covers the "single" channel (laravel.log) and the "daily" channel
     * (laravel-YYYY-MM-DD.log) in one SSH connection.
     *
     * @return array{project: array<string, mixed>, files: list<array{file: string, size: int, content: string, truncated: bool}>}
     */
    public function snapshotLaravelLogs(int $projectId, int $maxBytesPerFile = 1500000): array
    {
        $max = max(10000, min(5000000, $maxBytesPerFile));
        [$ssh, $project, $cdTarget] = $this->openLogSession($projectId);
        try {
            $script = <<<BASH
cd {$cdTarget} 2>/dev/null || { echo "===NODIR==="; exit 1; }
for d in storage/logs shared/storage/logs; do
  [ -d "\$d" ] || continue
  find "\$d" -maxdepth 1 -type f -name 'laravel*.log' -mtime -2 2>/dev/null | sort | while IFS= read -r f; do
    s=\$(wc -c < "\$f" | tr -d ' ')
    if [ "\$s" -gt {$max} ]; then n={$max}; else n=\$s; fi
    printf '===FILE===|%s|%s|%s\\n' "\$f" "\$s" "\$n"
    head -c "\$s" "\$f" | tail -c "\$n"
    printf '\\n===END===\\n'
  done
done
echo "===DONE==="
BASH;
            $out = (string) $ssh->exec($this->cleanScript($script));
            if (str_contains($out, '===NODIR===')) {
                throw new \RuntimeException("Could not open the project folder '" . (string) $project['remote_path'] . "' on the server.");
            }
            if (!str_contains($out, '===DONE===')) {
                throw new \RuntimeException('Could not list the Laravel log files on the server.');
            }

            $files = [];
            $pos = 0;
            while (($h = strpos($out, '===FILE===|', $pos)) !== false) {
                $eol = strpos($out, "\n", $h);
                if ($eol === false) {
                    break;
                }
                $parts = explode('|', substr($out, $h, $eol - $h));
                if (count($parts) !== 4) {
                    break;
                }
                [, $file, $size, $n] = $parts;
                $n = (int) $n;
                $files[] = [
                    'file'      => $file,
                    'size'      => (int) $size,
                    'content'   => substr($out, $eol + 1, $n),
                    'truncated' => (int) $size > $n,
                ];
                $pos = $eol + 1 + $n + strlen("\n===END===\n");
            }
            return ['project' => $project, 'files' => $files];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Removes the first $bytes bytes of a remote log (the part already sent somewhere),
     * keeping anything written after the snapshot. Rewrites in place so the file keeps
     * its owner and permissions (Laravel must still be able to write to it).
     *
     * @return array{status: string, kept_bytes: int}
     */
    public function consumeRemoteLog(int $projectId, string $file, int $bytes): array
    {
        $cleanFile = $this->sanitizeLogPath($file);
        if ($cleanFile === null || $bytes < 0) {
            throw new \InvalidArgumentException('Invalid remote log file path.');
        }

        [$ssh, $project, $cdTarget] = $this->openLogSession($projectId);
        try {
            $q = $this->posixQuote($cleanFile);
            $script = <<<BASH
cd {$cdTarget} 2>/dev/null || exit 1
[ -f {$q} ] || { echo "NOT_FOUND"; exit 3; }
CUR=\$(wc -c < {$q} | tr -d ' ')
if [ "\$CUR" -lt {$bytes} ]; then echo "CHANGED \$CUR"; exit 0; fi
if [ "\$CUR" -eq {$bytes} ]; then : > {$q} && echo "CLEARED 0"; exit 0; fi
TMP=\$(mktemp 2>/dev/null || echo {$q}.sshhh.tmp)
tail -c +\$(({$bytes} + 1)) {$q} > "\$TMP" && cat "\$TMP" > {$q} && rm -f "\$TMP" && echo "CLEARED \$((CUR - {$bytes}))"
BASH;
            $out = trim((string) $ssh->exec($this->cleanScript($script)));
            if (preg_match('/^CLEARED (\d+)/', $out, $m)) {
                return ['status' => 'cleared', 'kept_bytes' => (int) $m[1]];
            }
            if (preg_match('/^CHANGED (\d+)/', $out, $m)) {
                // File was rotated or cleared by someone else since the snapshot: leave it alone.
                return ['status' => 'changed', 'kept_bytes' => (int) $m[1]];
            }
            throw new \RuntimeException("Failed to clear remote log '{$cleanFile}': " . ($out !== '' ? $out : 'no response'));
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * @return array{0: \phpseclib3\Net\SSH2, 1: array<string, mixed>, 2: string}
     */
    /**
     * SFTP session for the file manager, plus the project's folder on the server as an
     * absolute, symlink-resolved path. Uses the same credentials and host-key pinning as SSH.
     *
     * @return array{sftp: SFTP, project: array<string, mixed>, root: string, home: string}
     */
    public function openSftp(int $projectId): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(30, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? ''),
            sftp: true
        );
        /** @var SFTP $sftp */
        $sftp = $conn['ssh'];

        $home = rtrim((string) ($sftp->pwd() ?: '/'), '/') ?: '/';
        $remotePath = trim((string) $project['remote_path']);
        $wanted = match (true) {
            $remotePath === '' || $remotePath === '~' => $home,
            str_starts_with($remotePath, '~/') => rtrim($home, '/') . '/' . substr($remotePath, 2),
            str_starts_with($remotePath, '/') => $remotePath,
            default => rtrim($home, '/') . '/' . $remotePath,
        };
        // phpseclib's realpath() only tidies the text; symlinks are resolved on the server
        $root = RemoteFileManager::resolveOnServer($sftp, $wanted);
        if ($root === null || !$sftp->is_dir($root)) {
            $sftp->disconnect();
            throw new RuntimeException("The project folder '{$remotePath}' does not exist on the server.");
        }

        return ['sftp' => $sftp, 'project' => $project, 'root' => $root, 'home' => $home];
    }

    private function openLogSession(int $projectId): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(30, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        return [$conn['ssh'], $project, $this->buildCdTarget($remotePath)];
    }

    private function sanitizeLogPath(string $rawPath): ?string
    {
        $clean = trim(str_replace('\\', '/', $rawPath));
        $clean = preg_replace('#^\./+#', '', $clean) ?? $clean;
        if ($clean === '' || str_starts_with($clean, '/') || str_starts_with($clean, '~')) {
            return null;
        }
        if (str_contains($clean, '..')) {
            if ($clean !== '../error_log' && !preg_match('#^\.\./logs/[a-zA-Z0-9._-]+$#', $clean)) {
                return null;
            }
        }
        if (preg_match('/[;&|`$<>"\'\r\n\0]/', $clean)) {
            return null;
        }
        if (!preg_match('/(\.log|error_log|\.txt)$/i', $clean)) {
            return null;
        }
        return $clean;
    }

    /**
     * Checks HTTP health check URL and measures response time.
     *
     * @return array<string, mixed>
     */
    public function checkHealth(string $url): array
    {
        $url = trim($url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return [
                'ok'          => false,
                'status_code' => 0,
                'duration_ms' => 0,
                'error'       => 'Invalid URL provided.',
            ];
        }

        $start = hrtime(true);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT      => 'SSHhh-Deployer-HealthCheck/1.0',
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $durationMs = (int) round((hrtime(true) - $start) / 1_000_000);
        $isOk = ($errno === 0 && $code >= 200 && $code < 400);

        return [
            'ok'          => $isOk,
            'status_code' => $code,
            'duration_ms' => $durationMs,
            'error'       => $errno !== 0 ? $error : ($isOk ? null : "HTTP {$code}"),
            'snippet'     => is_string($body) ? mb_substr(strip_tags($body), 0, 160) : '',
        ];
    }

    /**
     * Lists releases in releases/ folder and detects active symlink.
     *
     * @return array<string, mixed>
     */
    public function listReleases(int $projectId): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            $remotePath = '~';
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $script = <<<BASH
cd {$cdTarget} || exit 1
CURRENT_LINK=""
if [ -L "current" ]; then
    CURRENT_LINK=$(readlink current | sed 's|.*/||')
fi
echo "CURRENT:\$CURRENT_LINK"
if [ -d "releases" ]; then
    cd releases
    ls -1 -dt 20* 2>/dev/null | head -n 25
fi
BASH;
            $output = trim((string) $ssh->exec($this->cleanScript($script)));
            $lines = array_filter(array_map('trim', explode("\n", $output)), static fn($l) => $l !== '');
            $currentRelease = '';
            $releases = [];

            foreach ($lines as $line) {
                if (str_starts_with($line, 'CURRENT:')) {
                    $currentRelease = trim(substr($line, 8));
                } elseif (preg_match('/^\d{8}_\d{6}$/', $line) || preg_match('/^\d{14}$/', $line)) {
                    $releases[] = [
                        'id'        => $line,
                        'is_active' => ($line === $currentRelease),
                        'date'      => $this->formatReleaseDate($line),
                    ];
                }
            }

            return [
                'deploy_strategy' => $project['deploy_strategy'],
                'current_release' => $currentRelease,
                'releases'        => $releases,
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    /**
     * Atomically rolls back 'current' symlink to a previous release.
     *
     * @return array<string, mixed>
     */
    public function rollbackRelease(int $projectId, ?string $targetRelease = null): array
    {
        $bundle = $this->projects->getWithDecryptedCredentials($projectId);
        $project = $bundle['project'];
        $remotePath = trim((string) $project['remote_path']);
        if ($remotePath === '') {
            throw new InvalidArgumentException('Remote path is not configured.');
        }

        $list = $this->listReleases($projectId);
        $releases = $list['releases'];
        if (empty($releases)) {
            throw new RuntimeException('No historical releases found on remote server to roll back to.');
        }

        $chosen = $targetRelease;
        if ($chosen === null || $chosen === '') {
            $currIdx = null;
            foreach ($releases as $idx => $r) {
                if ($r['is_active']) {
                    $currIdx = $idx;
                    break;
                }
            }
            if ($currIdx !== null && isset($releases[$currIdx + 1])) {
                $chosen = $releases[$currIdx + 1]['id'];
            } elseif (isset($releases[0]) && !$releases[0]['is_active']) {
                $chosen = $releases[0]['id'];
            } elseif (isset($releases[1])) {
                $chosen = $releases[1]['id'];
            } else {
                throw new RuntimeException('Only one release exists; cannot roll back further.');
            }
        }

        $found = false;
        foreach ($releases as $r) {
            if ($r['id'] === $chosen) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            throw new InvalidArgumentException("Release '{$chosen}' does not exist in releases directory.");
        }

        $conn = $this->connect(
            host: (string) $project['ssh_host'],
            port: (int) $project['ssh_port'],
            username: (string) $project['ssh_username'],
            authType: (string) $project['ssh_auth_type'],
            password: $bundle['password'],
            privateKey: $bundle['private_key'],
            passphrase: $bundle['passphrase'],
            timeout: max(5, min(20, (int) ($project['ssh_timeout'] ?? 10))),
            expectedFingerprint: (string) ($project['host_fingerprint'] ?? '')
        );

        /** @var SSH2 $ssh */
        $ssh = $conn['ssh'];

        try {
            $cdTarget = $this->buildCdTarget($remotePath);
            $script = <<<BASH
cd {$cdTarget} || exit 1
if [ ! -d "releases/{$chosen}" ]; then
    echo "ERROR: Target release directory does not exist."
    exit 2
fi
ln -sfn "releases/{$chosen}" current_new && mv -Tf current_new current || exit 3
if command -v php >/dev/null 2>&1; then
    (cd current && php artisan queue:restart 2>/dev/null || true)
fi
echo "ROLLBACK_OK"
BASH;
            $output = trim((string) $ssh->exec($this->cleanScript($script)));
            if (!str_contains($output, 'ROLLBACK_OK')) {
                throw new RuntimeException("Rollback failed: " . $output);
            }

            $this->projects->updateCurrentRelease($projectId, $chosen);

            $this->logger->log([
                'project_id'   => $projectId,
                'project_name' => (string) $project['name'],
                'category'     => 'deployment',
                'event_type'   => 'rollback',
                'status'       => 'warning',
                'title'        => "Rolled back to release {$chosen}",
                'ssh_target'   => $project['ssh_username'] . '@' . $project['ssh_host'],
                'output_log'   => "Atomic symlink 'current' repointed to releases/{$chosen}.\nArtisan queue workers signaled to restart.",
            ]);

            return [
                'ok'             => true,
                'rolled_back_to' => $chosen,
                'message'        => "Successfully rolled back to release {$chosen}.",
            ];
        } finally {
            if ($ssh->isConnected()) {
                $ssh->disconnect();
            }
        }
    }

    private function runPreDeployBackup(
        SSH2 $ssh,
        array $project,
        string $remotePath,
        callable $send,
        array &$transcript
    ): void {
        $start = hrtime(true);
        $cdTarget = $this->buildCdTarget($remotePath);
        $timestamp = date('Ymd_His');
        $backupFile = "storage/backups/db_backup_{$timestamp}.sql.gz";

        $msg = sprintf("[%s] [BACKUP] Creating pre-deploy database snapshot...", date('H:i:s'));
        $transcript[] = $msg;
        $send(['type' => 'chunk', 'step_number' => 0, 'data' => $msg . "\n"]);

        $backupScript = <<<BASH
cd {$cdTarget} || exit 1
mkdir -p storage/backups || exit 2
BACKUP_PATH="{$backupFile}"

# Extract DB credentials from .env if present
if [ -f ".env" ]; then
    DB_CONN=$(grep -E '^DB_CONNECTION=' .env | cut -d '=' -f2- | tr -d '"\047\r ')
    DB_H=$(grep -E '^DB_HOST=' .env | cut -d '=' -f2- | tr -d '"\047\r ')
    DB_P=$(grep -E '^DB_PORT=' .env | cut -d '=' -f2- | tr -d '"\047\r ')
    DB_D=$(grep -E '^DB_DATABASE=' .env | cut -d '=' -f2- | tr -d '"\047\r ')
    DB_U=$(grep -E '^DB_USERNAME=' .env | cut -d '=' -f2- | tr -d '"\047\r ')
    DB_PW=$(grep -E '^DB_PASSWORD=' .env | cut -d '=' -f2- | tr -d '"\047\r ')
fi

if [ "\$DB_CONN" = "sqlite" ] || [ -f "database/database.sqlite" ]; then
    SQLITE_FILE=\${DB_D:-database/database.sqlite}
    if [ -f "\$SQLITE_FILE" ]; then
        gzip -c "\$SQLITE_FILE" > "\$BACKUP_PATH"
        echo "SUCCESS:SQLITE:\$(ls -lh \$BACKUP_PATH | awk '{print \$5}')"
        exit 0
    fi
fi

if command -v mysqldump >/dev/null 2>&1 && [ -n "\$DB_D" ]; then
    MYSQL_PWD="\$DB_PW" mysqldump -h "\${DB_H:-127.0.0.1}" -P "\${DB_P:-3306}" -u "\${DB_U:-root}" "\$DB_D" 2>/dev/null | gzip > "\$BACKUP_PATH"
    if [ -s "\$BACKUP_PATH" ]; then
        echo "SUCCESS:MYSQL:\$(ls -lh \$BACKUP_PATH | awk '{print \$5}')"
        exit 0
    fi
fi

if command -v pg_dump >/dev/null 2>&1 && [ -n "\$DB_D" ]; then
    PGPASSWORD="\$DB_PW" pg_dump -h "\${DB_H:-127.0.0.1}" -p "\${DB_P:-5432}" -U "\${DB_U:-postgres}" "\$DB_D" 2>/dev/null | gzip > "\$BACKUP_PATH"
    if [ -s "\$BACKUP_PATH" ]; then
        echo "SUCCESS:POSTGRES:\$(ls -lh \$BACKUP_PATH | awk '{print \$5}')"
        exit 0
    fi
fi

echo "SKIPPED:No database found or dump utility unavailable."
BASH;

        $res = trim((string) $ssh->exec($this->cleanScript($backupScript)));
        $durationMs = (int) round((hrtime(true) - $start) / 1_000_000);

        if (str_starts_with($res, 'SUCCESS:')) {
            $parts = explode(':', $res);
            $size = $parts[2] ?? '';
            $okMsg = sprintf("[%s] [BACKUP] Snapshot saved: %s (%s) in %s\n", date('H:i:s'), $backupFile, $size, $this->formatDuration($durationMs));
            $transcript[] = $okMsg;
            $send(['type' => 'chunk', 'step_number' => 0, 'data' => $okMsg]);
        } else {
            $warnMsg = sprintf("[%s] [BACKUP] Notice: %s\n", date('H:i:s'), $res ?: 'Could not generate database snapshot (continuing pipeline).');
            $transcript[] = $warnMsg;
            $send(['type' => 'chunk', 'step_number' => 0, 'data' => $warnMsg]);
        }
    }

    private function prepareSymlinkRelease(
        SSH2 $ssh,
        array $project,
        string $basePath,
        callable $send,
        array &$transcript
    ): ?array {
        $timestamp = date('Ymd_His');
        $cdTarget = $this->buildCdTarget($basePath);
        $branchRaw = (string) ($project['repo_branch'] ?: 'main');
        $repoBranch = $this->posixQuote($branchRaw);

        $sharedDirs = $this->parseSharedEntries((string) ($project['shared_dirs'] ?? 'storage'));
        $sharedFiles = $this->parseSharedEntries((string) ($project['shared_files'] ?? '.env'));

        $msg = sprintf("[%s] [ATOMIC] Preparing zero-downtime release: releases/%s (fetching %s)", date('H:i:s'), $timestamp, $branchRaw);
        $transcript[] = $msg;
        $send(['type' => 'chunk', 'step_number' => 0, 'data' => $msg . "\n"]);

        $lines = [
            "cd {$cdTarget} || exit 1",
            "mkdir -p releases/{$timestamp} shared || exit 2",
            "if [ -d \".git\" ]; then",
            "    git fetch --prune origin {$repoBranch} 2>/dev/null || true",
            "    REF={$repoBranch}; git rev-parse --verify origin/{$branchRaw} >/dev/null 2>&1 && REF=" . $this->posixQuote("origin/{$branchRaw}"),
            "    git archive \"\$REF\" | tar -x -C \"releases/{$timestamp}\" || exit 3",
            "elif [ -d \"current/.git\" ]; then",
            "    (cd current && git fetch --prune origin {$repoBranch} 2>/dev/null || true)",
            "    REF={$repoBranch}; (cd current && git rev-parse --verify origin/{$branchRaw} >/dev/null 2>&1) && REF=" . $this->posixQuote("origin/{$branchRaw}"),
            "    (cd current && git archive \"\$REF\" | tar -x -C \"../releases/{$timestamp}\") || exit 3",
            "fi",
        ];

        foreach ($sharedDirs as $dir) {
            $qDir = $this->posixQuote($dir);
            $qRelDir = $this->posixQuote("releases/{$timestamp}/{$dir}");
            $qSharedDir = $this->posixQuote("shared/{$dir}");
            $qCurDir = $this->posixQuote("current/{$dir}");
            $upPrefix = str_repeat('../', 2 + substr_count($dir, '/'));
            $qLinkTarget = $this->posixQuote($upPrefix . "shared/{$dir}");

            $lines[] = "mkdir -p {$qSharedDir}";
            $lines[] = "if [ -z \"\$(ls -A {$qSharedDir} 2>/dev/null)\" ]; then if [ -d {$qDir} ] && [ ! -L {$qDir} ]; then cp -a {$qDir}/. {$qSharedDir}/ 2>/dev/null || true; elif [ -d {$qCurDir} ] && [ ! -L {$qCurDir} ]; then cp -a {$qCurDir}/. {$qSharedDir}/ 2>/dev/null || true; fi; fi";
            $lines[] = "mkdir -p \"\$(dirname {$qRelDir})\"";
            $lines[] = "rm -rf {$qRelDir}";
            $lines[] = "ln -sfn {$qLinkTarget} {$qRelDir}";
        }

        foreach ($sharedFiles as $file) {
            $qFile = $this->posixQuote($file);
            $qRelFile = $this->posixQuote("releases/{$timestamp}/{$file}");
            $qSharedFile = $this->posixQuote("shared/{$file}");
            $qCurFile = $this->posixQuote("current/{$file}");
            $upPrefix = str_repeat('../', 2 + substr_count($file, '/'));
            $qLinkTarget = $this->posixQuote($upPrefix . "shared/{$file}");

            $lines[] = "mkdir -p \"\$(dirname {$qSharedFile})\" \"\$(dirname {$qRelFile})\"";
            $lines[] = "if [ ! -f {$qSharedFile} ]; then if [ -f {$qFile} ] && [ ! -L {$qFile} ]; then cp {$qFile} {$qSharedFile}; elif [ -f {$qCurFile} ] && [ ! -L {$qCurFile} ]; then cp {$qCurFile} {$qSharedFile}; else touch {$qSharedFile}; fi; fi";
            $lines[] = "rm -f {$qRelFile}";
            $lines[] = "ln -sfn {$qLinkTarget} {$qRelFile}";
        }

        $lines[] = "echo \"RELEASE_PREPARED:releases/{$timestamp}\"";
        $script = implode("\n", $lines);

        $out = trim((string) $ssh->exec($this->cleanScript($script)));
        if (!str_contains($out, 'RELEASE_PREPARED')) {
            $warn = sprintf("[%s] [ATOMIC WARNING] Symlink prep issue: %s. Continuing in base directory.\n", date('H:i:s'), $out);
            $transcript[] = $warn;
            $send(['type' => 'chunk', 'step_number' => 0, 'data' => $warn]);
            return null;
        }

        return [
            'base_path'    => $basePath,
            'timestamp'    => $timestamp,
            'release_dir'  => rtrim($basePath, '/\\') . "/releases/{$timestamp}",
        ];
    }

    /**
     * Parses comma- or newline-separated relative directory/file paths, rejecting unsafe traversal.
     *
     * @return list<string>
     */
    private function parseSharedEntries(string $raw): array
    {
        $items = preg_split('/[\r\n,]+/', $raw) ?: [];
        $clean = [];
        foreach ($items as $item) {
            $path = trim(str_replace('\\', '/', $item), " \t/");
            if ($path === '' || str_starts_with($path, '~') || str_contains($path, '..')) {
                continue;
            }
            if (!preg_match('/^[A-Za-z0-9._\/-]+$/', $path)) {
                continue;
            }
            if (!in_array($path, $clean, true)) {
                $clean[] = $path;
            }
        }
        return $clean;
    }

    private function activateSymlinkRelease(
        SSH2 $ssh,
        array $project,
        array $symlinkInfo,
        callable $send,
        array &$transcript
    ): void {
        $basePath = $symlinkInfo['base_path'];
        $timestamp = $symlinkInfo['timestamp'];
        $cdTarget = $this->buildCdTarget($basePath);
        $keep = max(2, min(30, (int) ($project['releases_to_keep'] ?? 5)));

        $actScript = <<<BASH
cd {$cdTarget} || exit 1
ln -sfn "releases/{$timestamp}" current_new && mv -Tf current_new current || exit 2

if [ -d "releases" ]; then
    (cd releases && ls -1 -dt 20* 2>/dev/null | tail -n +$(({$keep} + 1)) | xargs rm -rf 2>/dev/null || true)
fi

echo "RELEASE_ACTIVE:{$timestamp}"
BASH;

        $out = trim((string) $ssh->exec($this->cleanScript($actScript)));
        if (str_contains($out, 'RELEASE_ACTIVE')) {
            $this->projects->updateCurrentRelease((int) $project['id'], $timestamp);
            $msg = sprintf("[%s] [ATOMIC] Zero-downtime release %s activated successfully! 'current' symlink updated.\n", date('H:i:s'), $timestamp);
            $transcript[] = $msg;
            $send(['type' => 'chunk', 'step_number' => 0, 'data' => $msg]);
        }
    }

    private function runHealthCheckVerification(
        array $project,
        callable $send,
        array &$transcript
    ): void {
        $url = (string) $project['health_check_url'];
        $msg = sprintf("[%s] [HEALTH] Checking health URL: %s", date('H:i:s'), $url);
        $transcript[] = $msg;
        $send(['type' => 'chunk', 'step_number' => 0, 'data' => $msg . "\n"]);

        $res = $this->checkHealth($url);
        $projectId = (int) $project['id'];

        if ($res['ok']) {
            $this->projects->updateHealthStatus($projectId, 'healthy', $res['status_code']);
            $okMsg = sprintf("[%s] [HEALTH VERIFIED] HTTP %d OK in %d ms! Site is responding normally.\n", date('H:i:s'), $res['status_code'], $res['duration_ms']);
            $transcript[] = $okMsg;
            $send(['type' => 'chunk', 'step_number' => 0, 'data' => $okMsg]);
        } else {
            $this->projects->updateHealthStatus($projectId, 'unhealthy', $res['status_code']);
            $failMsg = sprintf("[%s] [HEALTH WARNING] Health check returned %s (%d ms). Check server logs.\n", date('H:i:s'), $res['error'] ?? ('HTTP ' . $res['status_code']), $res['duration_ms']);
            $transcript[] = $failMsg;
            $send(['type' => 'chunk', 'step_number' => 0, 'data' => $failMsg]);
        }
    }

    private function parseServerPulseOutput(string $raw, string $remotePath, string $sshUsername = ''): array
    {
        $sections = [
            'os'                 => '',
            'uptime'             => '',
            'memory'             => '',
            'disk'               => '',
            'account_disk'       => '',
            'account_rss'        => '',
            'account_procs'      => '',
            'account_procs_list' => '',
            'services'           => '',
            'php'                => '',
        ];

        $currentSection = null;
        $lines = explode("\n", $raw);
        foreach ($lines as $line) {
            $trim = trim($line);
            if (preg_match('/^===([A-Z_]+)===$/', $trim, $m)) {
                $secName = strtolower($m[1]);
                $currentSection = array_key_exists($secName, $sections) ? $secName : null;
                continue;
            }
            if ($currentSection !== null) {
                $sections[$currentSection] .= $line . "\n";
            }
        }

        $os = trim($sections['os']);

        $uptimeRaw = trim($sections['uptime']);
        $loadAverages = [0.0, 0.0, 0.0];
        if (preg_match('/load average[s]?:\s*([0-9.]+),?\s*([0-9.]+),?\s*([0-9.]+)/i', $uptimeRaw, $lm)) {
            $loadAverages = [(float) $lm[1], (float) $lm[2], (float) $lm[3]];
        }

        $ram = [
            'total_mb'     => null,
            'used_mb'      => null,
            'free_mb'      => null,
            'used_percent' => null,
        ];
        foreach (explode("\n", $sections['memory']) as $mLine) {
            if (str_starts_with(trim($mLine), 'Mem:')) {
                $parts = preg_split('/\s+/', trim($mLine));
                if (count($parts) >= 3) {
                    $tot = (int) $parts[1];
                    $used = (int) $parts[2];
                    $ram['total_mb'] = $tot;
                    $ram['used_mb'] = $used;
                    $ram['free_mb'] = max(0, $tot - $used);
                    $ram['used_percent'] = $tot > 0 ? (int) round(($used / $tot) * 100) : 0;
                }
                break;
            }
        }

        $disk = [
            'filesystem'   => null,
            'size'         => null,
            'used'         => null,
            'avail'        => null,
            'used_percent' => null,
            'mount'        => null,
        ];
        $diskLines = array_values(array_filter(array_map('trim', explode("\n", $sections['disk']))));
        if (count($diskLines) >= 2) {
            $dataLine = $diskLines[1];
            $parts = preg_split('/\s+/', $dataLine);
            if (count($parts) >= 6) {
                $disk['filesystem'] = $parts[0];
                $disk['size'] = $parts[1];
                $disk['used'] = $parts[2];
                $disk['avail'] = $parts[3];
                $disk['used_percent'] = (int) rtrim($parts[4], '%');
                $disk['mount'] = $parts[5];
            }
        }

        // Account Plan Footprint
        $accountDiskRaw = trim($sections['account_disk']);
        $accountDisk = '0 MB';
        if (preg_match('/^([0-9.]+[KMGT]?)/i', $accountDiskRaw, $adm)) {
            $accountDisk = $adm[1];
        }

        $rssKb = (int) trim($sections['account_rss']);
        $accountRamMb = (int) round($rssKb / 1024);

        $accountProcCount = (int) trim($sections['account_procs']);

        $accountProcsList = [];
        foreach (explode("\n", trim($sections['account_procs_list'])) as $pLine) {
            $pLine = trim($pLine);
            if ($pLine === '') continue;
            $parts = preg_split('/\s+/', $pLine, 4);
            if (count($parts) >= 4) {
                $accountProcsList[] = [
                    'pid'     => $parts[0],
                    'rss_mb'  => round(((int) $parts[1]) / 1024, 1),
                    'cpu_pct' => (float) $parts[2],
                    'command' => $parts[3],
                ];
            }
        }

        // Identify if host is a massive shared/cluster node
        $isSharedHosting = false;
        if (($ram['total_mb'] !== null && $ram['total_mb'] > 32768) ||
            str_contains((string) ($disk['size'] ?? ''), 'T') ||
            preg_match('/^u[0-9]{6,}/i', $sshUsername)) {
            $isSharedHosting = true;
        }

        $services = [];
        foreach (explode("\n", trim($sections['services'])) as $sLine) {
            $sLine = trim($sLine);
            if (str_contains($sLine, ':')) {
                [$svc, $st] = explode(':', $sLine, 2);
                $services[] = [
                    'name'   => trim($svc),
                    'status' => trim($st),
                ];
            }
        }

        $php = trim($sections['php']);

        return [
            'is_shared_hosting' => $isSharedHosting,
            'account'           => [
                'username'      => $sshUsername,
                'disk_used'     => $accountDisk,
                'ram_used_mb'   => $accountRamMb,
                'process_count' => $accountProcCount,
                'processes'     => $accountProcsList,
            ],
            'host_node'         => [
                'os'            => $os,
                'uptime_raw'    => $uptimeRaw,
                'cpu_load'      => $loadAverages,
                'ram'           => $ram,
                'disk'          => $disk,
                'services'      => $services,
                'php_version'   => $php,
            ],
            // Backwards-compatible root keys
            'os'                => $os,
            'uptime_raw'        => $uptimeRaw,
            'cpu_load'          => $loadAverages,
            'ram'               => $ram,
            'disk'              => $disk,
            'services'          => $services,
            'php_version'       => $php,
        ];
    }

    private function extractEnvKeys(string $content): array
    {
        $keys = [];
        $lines = explode("\n", $content);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_contains($line, '=')) {
                $key = trim(explode('=', $line, 2)[0]);
                if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $key)) {
                    $keys[] = $key;
                }
            }
        }
        return array_values(array_unique($keys));
    }

    private function formatReleaseDate(string $rel): string
    {
        if (preg_match('/^(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})$/', $rel, $m)) {
            return "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
        }
        return $rel;
    }
}

