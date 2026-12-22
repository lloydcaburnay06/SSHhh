<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Workspace;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class ProjectRepository
{
    public function __construct(
        private PDO $pdo,
        private Crypto $crypto,
        private EventLogger $logger,
        private Workspace $workspace,
        private ?LoginThrottle $throttle = null
    ) {
    }

    /** Owner of the current workspace: every projects query is limited to it. */
    private function uid(): int
    {
        return $this->workspace->owner();
    }

    /**
     * Throws unless the project belongs to the current workspace (guards child tables
     * such as project_commands that are looked up by project id).
     */
    public function assertOwned(int $projectId): void
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM `projects` WHERE `id` = :id AND `user_id` = :uid LIMIT 1');
        $stmt->execute([':id' => $projectId, ':uid' => $this->uid()]);
        if ($stmt->fetchColumn() === false) {
            throw new InvalidArgumentException('Project not found.');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAll(): array
    {
        $this->recoverStaleRuns();

        $sql = <<<'SQL'
            SELECT
                p.*,
                sp.`name` AS `ssh_profile_name`,
                sp.`ssh_password_encrypted` AS `profile_password_encrypted`,
                sp.`ssh_private_key_encrypted` AS `profile_private_key_encrypted`,
                sp.`ssh_passphrase_encrypted` AS `profile_passphrase_encrypted`,
                (SELECT COUNT(*) FROM `project_commands` c WHERE c.`project_id` = p.`id`) AS `command_count`,
                (SELECT COUNT(*) FROM `project_commands` c WHERE c.`project_id` = p.`id` AND c.`is_enabled` = 1) AS `enabled_command_count`,
                (SELECT COUNT(*) FROM `event_logs` e WHERE e.`project_id` = p.`id` AND e.`category` = 'deployment') AS `deployment_count`
            FROM `projects` p
            LEFT JOIN `ssh_profiles` sp ON sp.`id` = p.`ssh_profile_id`
            WHERE p.`user_id` = :uid
            ORDER BY p.`sort_order` ASC, p.`id` DESC
        SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':uid' => $this->uid()]);
        $rows = $stmt->fetchAll();
        return array_map([$this, 'sanitizeProjectRow'], $rows);
    }

    /**
     * Persists user-arranged priority ordering across all projects without altering `updated_at`.
     *
     * @param array<int, mixed> $orderedIds
     * @return array<int, array<string, mixed>>
     */
    public function reorder(array $orderedIds): array
    {
        $cleanIds = [];
        foreach ($orderedIds as $rawId) {
            $pid = (int) $rawId;
            if ($pid > 0 && !in_array($pid, $cleanIds, true)) {
                $cleanIds[] = $pid;
            }
        }

        if ($cleanIds === []) {
            throw new InvalidArgumentException('Project order list cannot be empty.');
        }

        $allDbIds = array_map(
            'intval',
            $this->scopedColumn('SELECT `id` FROM `projects` WHERE `user_id` = :uid ORDER BY `sort_order` ASC, `id` DESC')
        );
        $existingSet = array_flip($allDbIds);

        $finalOrder = [];
        foreach ($cleanIds as $pid) {
            if (isset($existingSet[$pid])) {
                $finalOrder[] = $pid;
            }
        }
        foreach ($allDbIds as $pid) {
            if (!in_array($pid, $finalOrder, true)) {
                $finalOrder[] = $pid;
            }
        }

        DB::beginTransaction();
        try {
            $stmt = $this->pdo->prepare(
                'UPDATE `projects` SET `sort_order` = :sort_order, `updated_at` = `updated_at` WHERE `id` = :id AND `user_id` = :uid'
            );
            $pos = 1;
            foreach ($finalOrder as $pid) {
                $stmt->execute([
                    ':sort_order' => $pos++,
                    ':id'         => $pid,
                    ':uid'        => $this->uid(),
                ]);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->listAll();
    }

    /**
     * @return array{total_projects:int,total_deployments:int,successful_deployments:int,failed_deployments:int}
     */
    public function getDashboardStats(): array
    {
        $totalProjects = (int) ($this->scopedColumn('SELECT COUNT(*) FROM `projects` WHERE `user_id` = :uid')[0] ?? 0);
        $downProjects = (int) ($this->scopedColumn("SELECT COUNT(*) FROM `projects` WHERE `user_id` = :uid AND `app_status` = 'down'")[0] ?? 0);
        $deployStatsStmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                COUNT(*) AS `total`,
                SUM(CASE WHEN `status` = 'success' THEN 1 ELSE 0 END) AS `succeeded`,
                SUM(CASE WHEN `status` = 'failed' THEN 1 ELSE 0 END) AS `failed`
            FROM `event_logs`
            WHERE `user_id` = :uid AND `category` = 'deployment'
        SQL);
        $deployStatsStmt->execute([':uid' => $this->uid()]);
        $dRow = $deployStatsStmt->fetch() ?: [];

        return [
            'total_projects'         => $totalProjects,
            'down_projects'          => $downProjects,
            'total_deployments'      => (int) ($dRow['total'] ?? 0),
            'successful_deployments' => (int) ($dRow['succeeded'] ?? 0),
            'failed_deployments'     => (int) ($dRow['failed'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $sql = <<<'SQL'
            SELECT
                p.*,
                sp.`name` AS `ssh_profile_name`,
                sp.`ssh_password_encrypted` AS `profile_password_encrypted`,
                sp.`ssh_private_key_encrypted` AS `profile_private_key_encrypted`,
                sp.`ssh_passphrase_encrypted` AS `profile_passphrase_encrypted`,
                (SELECT COUNT(*) FROM `project_commands` c WHERE c.`project_id` = p.`id`) AS `command_count`,
                (SELECT COUNT(*) FROM `project_commands` c WHERE c.`project_id` = p.`id` AND c.`is_enabled` = 1) AS `enabled_command_count`,
                (SELECT COUNT(*) FROM `event_logs` e WHERE e.`project_id` = p.`id` AND e.`category` = 'deployment') AS `deployment_count`
            FROM `projects` p
            LEFT JOIN `ssh_profiles` sp ON sp.`id` = p.`ssh_profile_id`
            WHERE p.`id` = :id AND p.`user_id` = :uid
            LIMIT 1
        SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':id' => $id, ':uid' => $this->uid()]);
        $row = $stmt->fetch();

        return $row ? $this->sanitizeProjectRow($row) : null;
    }

    /**
     * Internal use by SshRunner/VaultBackup only — never expose over HTTP responses.
     *
     * @return array{
     *   project: array<string, mixed>,
     *   password: string,
     *   private_key: string,
     *   passphrase: string,
     *   env_vars: string,
     *   env_vars_map: array<string, string>
     * }
     */
    public function getWithDecryptedCredentials(int $id, bool $resolveLinkedProfile = true): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `projects` WHERE `id` = :id AND `user_id` = :uid LIMIT 1');
        $stmt->execute([':id' => $id, ':uid' => $this->uid()]);
        $row = $stmt->fetch();

        if (!$row) {
            throw new InvalidArgumentException('Project not found.');
        }

        $password = '';
        $privateKey = '';
        $passphrase = '';
        $envVars = '';

        try {
            $profileId = isset($row['ssh_profile_id']) && $row['ssh_profile_id'] !== null ? (int) $row['ssh_profile_id'] : null;
            if ($resolveLinkedProfile && $profileId !== null && $profileId > 0) {
                $pStmt = $this->pdo->prepare('SELECT * FROM `ssh_profiles` WHERE `id` = :pid AND `user_id` = :uid LIMIT 1');
                $pStmt->execute([':pid' => $profileId, ':uid' => $this->uid()]);
                $prof = $pStmt->fetch();
                if ($prof) {
                    $row['ssh_host'] = $prof['ssh_host'];
                    $row['ssh_port'] = $prof['ssh_port'];
                    $row['ssh_username'] = $prof['ssh_username'];
                    $row['ssh_auth_type'] = $prof['ssh_auth_type'];
                    $row['ssh_timeout'] = $prof['ssh_timeout'];
                    $row['host_fingerprint'] = $prof['host_fingerprint'] ?? $row['host_fingerprint'];
                    $row['ssh_profile_name'] = $prof['name'];
                    $row['profile_password_encrypted'] = $prof['ssh_password_encrypted'];
                    $row['profile_private_key_encrypted'] = $prof['ssh_private_key_encrypted'];
                    $row['profile_passphrase_encrypted'] = $prof['ssh_passphrase_encrypted'];

                    $password = !empty($prof['ssh_password_encrypted'])
                        ? $this->crypto->decrypt((string) $prof['ssh_password_encrypted'], 'ssh-profile-password')
                        : '';
                    $privateKey = !empty($prof['ssh_private_key_encrypted'])
                        ? $this->crypto->decrypt((string) $prof['ssh_private_key_encrypted'], 'ssh-profile-key')
                        : '';
                    $passphrase = !empty($prof['ssh_passphrase_encrypted'])
                        ? $this->crypto->decrypt((string) $prof['ssh_passphrase_encrypted'], 'ssh-profile-passphrase')
                        : '';
                }
            } else {
                $password = !empty($row['ssh_password_encrypted'])
                    ? $this->crypto->decrypt((string) $row['ssh_password_encrypted'], 'ssh-password')
                    : '';

                $privateKey = !empty($row['ssh_private_key_encrypted'])
                    ? $this->crypto->decrypt((string) $row['ssh_private_key_encrypted'], 'ssh-private-key')
                    : '';

                $passphrase = !empty($row['ssh_passphrase_encrypted'])
                    ? $this->crypto->decrypt((string) $row['ssh_passphrase_encrypted'], 'ssh-passphrase')
                    : '';
            }

            if (!empty($row['env_vars_encrypted'])) {
                $envVars = $this->crypto->decrypt((string) $row['env_vars_encrypted'], 'project-env-vars');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException(
                "Could not decrypt SSH credentials for project '{$row['name']}'. The encryption key (storage/secret.key) was newly generated when cloning this repository. Please edit this project in the dashboard and re-enter its SSH password or private key.",
                0,
                $e
            );
        }

        return [
            'project'      => $this->sanitizeProjectRow($row),
            'password'     => $password,
            'private_key'  => $privateKey,
            'passphrase'   => $passphrase,
            'env_vars'     => $envVars,
            'env_vars_map' => self::parseEnvVars($envVars),
        ];
    }

    public function getDecryptedEnvVars(int $id): string
    {
        return $this->getWithDecryptedCredentials($id, false)['env_vars'];
    }

    /**
     * Parses KEY=VALUE lines into an associative array for SSH environment export & {{VAR}} substitution.
     *
     * @return array<string, string>
     */
    public static function parseEnvVars(string $raw): array
    {
        $map = [];
        $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];
        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '' || str_starts_with($trim, '#')) {
                continue;
            }
            if (str_starts_with($trim, 'export ')) {
                $trim = trim(substr($trim, 7));
            }
            if (!str_contains($trim, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $trim, 2);
            $k = trim($k);
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $k)) {
                continue;
            }
            $v = trim($v);
            if ((str_starts_with($v, '"') && str_ends_with($v, '"') && strlen($v) >= 2)
                || (str_starts_with($v, "'") && str_ends_with($v, "'") && strlen($v) >= 2)
            ) {
                $v = substr($v, 1, -1);
            }
            $map[$k] = $v;
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $sourceProjectId = isset($input['source_project_id']) && (int) $input['source_project_id'] > 0
            ? (int) $input['source_project_id']
            : null;
        $reuseSourceCredentials = $sourceProjectId !== null && !empty($input['reuse_source_credentials']);
        $sourceBundle = $reuseSourceCredentials
            ? $this->getWithDecryptedCredentials($sourceProjectId)
            : null;
        $sourceProjectMeta = $sourceBundle['project']
            ?? ($sourceProjectId !== null ? $this->find($sourceProjectId) : null);

        $resolvedInput = $input;
        $reusedFromSourceVault = false;
        if ($sourceBundle !== null) {
            $rawPassword = (string) ($input['ssh_password'] ?? '');
            $rawPrivateKey = trim((string) ($input['ssh_private_key'] ?? ''));
            $rawPassphrase = (string) ($input['ssh_passphrase'] ?? '');

            if ($rawPassword === '' && $sourceBundle['password'] !== '') {
                $resolvedInput['ssh_password'] = $sourceBundle['password'];
                $reusedFromSourceVault = true;
            }
            if ($rawPrivateKey === '' && $sourceBundle['private_key'] !== '') {
                $resolvedInput['ssh_private_key'] = $sourceBundle['private_key'];
                if ($rawPassphrase === '' && $sourceBundle['passphrase'] !== '') {
                    $resolvedInput['ssh_passphrase'] = $sourceBundle['passphrase'];
                }
                $reusedFromSourceVault = true;
            }
        }

        $profileId = isset($resolvedInput['ssh_profile_id']) && (int) $resolvedInput['ssh_profile_id'] > 0
            ? (int) $resolvedInput['ssh_profile_id']
            : null;
        $linkedProfile = $this->resolveLinkedProfileRow($profileId);
        if ($linkedProfile !== null) {
            $resolvedInput['ssh_host'] = $linkedProfile['ssh_host'];
            $resolvedInput['ssh_port'] = $linkedProfile['ssh_port'];
            $resolvedInput['ssh_username'] = $linkedProfile['ssh_username'];
            $resolvedInput['ssh_auth_type'] = $linkedProfile['ssh_auth_type'];
            $resolvedInput['ssh_timeout'] = $linkedProfile['ssh_timeout'];
        }

        $data = $this->validateProjectInput($resolvedInput, true, $linkedProfile !== null);

        // Pre-validate template project before opening transaction if cloning from an existing project
        $preset = trim((string) ($input['preset'] ?? 'git_basic'));
        $templateProject = null;
        $clonedCommands = null;
        if (str_starts_with($preset, 'project:')) {
            $templateProjectId = (int) substr($preset, 8);
            $templateProject = $templateProjectId > 0 ? $this->find($templateProjectId) : null;
            if (!$templateProject) {
                throw new InvalidArgumentException('Selected command template project was not found.');
            }
            $clonedCommands = $this->listCommands($templateProjectId);
        }

        $passwordEnc = ($linkedProfile === null && $data['ssh_password'] !== '')
            ? $this->crypto->encrypt($data['ssh_password'], 'ssh-password')
            : null;

        $privateKeyEnc = ($linkedProfile === null && $data['ssh_private_key'] !== '')
            ? $this->crypto->encrypt($data['ssh_private_key'], 'ssh-private-key')
            : null;

        $passphraseEnc = ($linkedProfile === null && $data['ssh_passphrase'] !== '')
            ? $this->crypto->encrypt($data['ssh_passphrase'], 'ssh-passphrase')
            : null;

        $envVarsEnc = $data['env_vars'] !== ''
            ? $this->crypto->encrypt($data['env_vars'], 'project-env-vars')
            : null;

        DB::beginTransaction();
        try {
            $nextSortOrder = (int) ($this->scopedColumn('SELECT COALESCE(MAX(`sort_order`), 0) FROM `projects` WHERE `user_id` = :uid')[0] ?? 0) + 1;

            $stmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO `projects` (
                    `user_id`,
                    `name`,
                    `environment`,
                    `sort_order`,
                    `description`,
                    `repo_branch`,
                    `remote_path`,
                    `ssh_profile_id`,
                    `ssh_host`,
                    `ssh_port`,
                    `ssh_username`,
                    `ssh_auth_type`,
                    `ssh_password_encrypted`,
                    `ssh_private_key_encrypted`,
                    `ssh_passphrase_encrypted`,
                    `env_vars_encrypted`,
                    `ssh_timeout`,
                    `command_timeout`,
                    `host_fingerprint`,
                    `health_check_url`,
                    `backup_db_before_deploy`,
                    `backup_db_driver`,
                    `webhook_enabled`,
                    `webhook_token`,
                    `webhook_branch`,
                    `deploy_strategy`,
                    `releases_to_keep`,
                    `shared_dirs`,
                    `shared_files`
                ) VALUES (
                    :uid,
                    :name,
                    :environment,
                    :sort_order,
                    :description,
                    :repo_branch,
                    :remote_path,
                    :ssh_profile_id,
                    :ssh_host,
                    :ssh_port,
                    :ssh_username,
                    :ssh_auth_type,
                    :ssh_password_encrypted,
                    :ssh_private_key_encrypted,
                    :ssh_passphrase_encrypted,
                    :env_vars_encrypted,
                    :ssh_timeout,
                    :command_timeout,
                    :host_fingerprint,
                    :health_check_url,
                    :backup_db_before_deploy,
                    :backup_db_driver,
                    :webhook_enabled,
                    :webhook_token,
                    :webhook_branch,
                    :deploy_strategy,
                    :releases_to_keep,
                    :shared_dirs,
                    :shared_files
                )
            SQL);

            $webhookToken = bin2hex(random_bytes(24));

            $stmt->execute([
                ':uid'                      => $this->uid(),
                ':name'                     => $data['name'],
                ':environment'              => $data['environment'],
                ':sort_order'               => $nextSortOrder,
                ':description'              => $data['description'],
                ':repo_branch'              => $data['repo_branch'],
                ':remote_path'              => $data['remote_path'],
                ':ssh_profile_id'           => $linkedProfile ? (int) $linkedProfile['id'] : null,
                ':ssh_host'                 => $data['ssh_host'],
                ':ssh_port'                 => $data['ssh_port'],
                ':ssh_username'             => $data['ssh_username'],
                ':ssh_auth_type'            => $data['ssh_auth_type'],
                ':ssh_password_encrypted'   => $passwordEnc,
                ':ssh_private_key_encrypted'=> $privateKeyEnc,
                ':ssh_passphrase_encrypted' => $passphraseEnc,
                ':env_vars_encrypted'       => $envVarsEnc,
                ':ssh_timeout'              => $data['ssh_timeout'],
                ':command_timeout'          => $data['command_timeout'],
                ':host_fingerprint'         => $linkedProfile['host_fingerprint'] ?? ($input['host_fingerprint'] ?? null),
                ':health_check_url'         => $data['health_check_url'],
                ':backup_db_before_deploy'  => $data['backup_db_before_deploy'],
                ':backup_db_driver'         => $data['backup_db_driver'],
                ':webhook_enabled'          => $data['webhook_enabled'],
                ':webhook_token'            => $webhookToken,
                ':webhook_branch'           => $data['webhook_branch'],
                ':deploy_strategy'          => $data['deploy_strategy'],
                ':releases_to_keep'         => $data['releases_to_keep'],
                ':shared_dirs'              => $data['shared_dirs'],
                ':shared_files'             => $data['shared_files'],
            ]);

            $projectId = (int) $this->pdo->lastInsertId();

            // Seed command pipeline from either a cloned project template or a built-in starter preset
            $cmdStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO `project_commands` (`project_id`, `name`, `command`, `sort_order`, `is_enabled`, `stop_on_error`, `app_state_trigger`)
                VALUES (:project_id, :name, :command, :sort_order, :is_enabled, :stop_on_error, :app_state_trigger)
            SQL);

            $order = 1;
            $seededCount = 0;
            if ($templateProject !== null && is_array($clonedCommands)) {
                foreach ($clonedCommands as $cmd) {
                    $cmdStmt->execute([
                        ':project_id'        => $projectId,
                        ':name'              => (string) $cmd['name'],
                        ':command'           => (string) $cmd['command'],
                        ':sort_order'        => $order++,
                        ':is_enabled'        => !empty($cmd['is_enabled']) ? 1 : 0,
                        ':stop_on_error'     => !empty($cmd['stop_on_error']) ? 1 : 0,
                        ':app_state_trigger' => in_array($cmd['app_state_trigger'] ?? 'none', ['none', 'down', 'up'], true) ? (string) $cmd['app_state_trigger'] : 'none',
                    ]);
                    $seededCount++;
                }
                $templateSummary = sprintf(
                    'Cloned %d commands from "%s" (#%d)',
                    $seededCount,
                    (string) $templateProject['name'],
                    (int) $templateProject['id']
                );
            } else {
                $starterCommands = $this->getStarterPresetCommands($preset, $data['repo_branch']);
                foreach ($starterCommands as $cmd) {
                    $cmdStmt->execute([
                        ':project_id'        => $projectId,
                        ':name'              => $cmd['name'],
                        ':command'           => $cmd['command'],
                        ':sort_order'        => $order++,
                        ':is_enabled'        => 1,
                        ':stop_on_error'     => 1,
                        ':app_state_trigger' => (string) ($cmd['app_state_trigger'] ?? 'none'),
                    ]);
                    $seededCount++;
                }
                $templateSummary = sprintf('%d (%s preset)', $seededCount, $preset !== '' ? $preset : 'git_basic');
            }

            $target = $this->formatSshTarget($data['ssh_username'], $data['ssh_host'], $data['ssh_port'], $data['remote_path']);
            $vaultStatus = ($passwordEnc !== null || $privateKeyEnc !== null)
                ? ($reusedFromSourceVault ? 're-encrypted from source vault with fresh AES-256-GCM IV' : 'encrypted with AES-256-GCM')
                : 'no secret stored yet';

            $eventTitle = $sourceProjectMeta !== null
                ? sprintf(
                    'Created project "%s" (%s) duplicated from "%s"',
                    $data['name'],
                    strtoupper($data['environment']),
                    (string) $sourceProjectMeta['name']
                )
                : sprintf('Created project "%s" (%s)', $data['name'], strtoupper($data['environment']));

            $this->logger->log([
                'project_id'   => $projectId,
                'project_name' => $data['name'],
                'category'     => 'audit',
                'event_type'   => 'project_created',
                'status'       => 'info',
                'title'        => $eventTitle,
                'ssh_target'   => $target,
                'output_log'   => sprintf(
                    "Project initialized.\nEnvironment: %s\nBranch: %s\nSSH Target: %s\nAuth Method: %s (%s)\nCommand Template: %s",
                    $data['environment'],
                    $data['repo_branch'],
                    $target,
                    $data['ssh_auth_type'],
                    $vaultStatus,
                    $templateSummary
                ),
            ]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $created = $this->find($projectId);
        if (!$created) {
            throw new RuntimeException('Failed to load newly created project.');
        }

        return $created;
    }

    /**
     * Updates project details and/or SSH settings while keeping existing encrypted credentials if blank.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $id, array $input): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `projects` WHERE `id` = :id AND `user_id` = :uid LIMIT 1');
        $stmt->execute([':id' => $id, ':uid' => $this->uid()]);
        $existing = $stmt->fetch();

        if (!$existing) {
            throw new InvalidArgumentException('Project not found.');
        }

        $profileId = array_key_exists('ssh_profile_id', $input)
            ? ((int) $input['ssh_profile_id'] > 0 ? (int) $input['ssh_profile_id'] : null)
            : ($existing['ssh_profile_id'] !== null ? (int) $existing['ssh_profile_id'] : null);
        $linkedProfile = $this->resolveLinkedProfileRow($profileId);

        // Allow partial updates (e.g. updating SSH settings only or project info only)
        $mergedInput = [
            'name'                    => $input['name'] ?? $existing['name'],
            'environment'             => $input['environment'] ?? $existing['environment'],
            'description'             => array_key_exists('description', $input) ? $input['description'] : $existing['description'],
            'repo_branch'             => $input['repo_branch'] ?? $existing['repo_branch'],
            'remote_path'             => array_key_exists('remote_path', $input) ? $input['remote_path'] : $existing['remote_path'],
            'ssh_host'                => $linkedProfile ? $linkedProfile['ssh_host'] : ($input['ssh_host'] ?? $existing['ssh_host']),
            'ssh_port'                => $linkedProfile ? $linkedProfile['ssh_port'] : ($input['ssh_port'] ?? $existing['ssh_port']),
            'ssh_username'            => $linkedProfile ? $linkedProfile['ssh_username'] : ($input['ssh_username'] ?? $existing['ssh_username']),
            'ssh_auth_type'           => $linkedProfile ? $linkedProfile['ssh_auth_type'] : ($input['ssh_auth_type'] ?? $existing['ssh_auth_type']),
            'ssh_timeout'             => $linkedProfile ? $linkedProfile['ssh_timeout'] : ($input['ssh_timeout'] ?? $existing['ssh_timeout']),
            'command_timeout'         => $input['command_timeout'] ?? $existing['command_timeout'],
            'ssh_password'            => $input['ssh_password'] ?? '',
            'ssh_private_key'         => $input['ssh_private_key'] ?? '',
            'ssh_passphrase'          => $input['ssh_passphrase'] ?? '',
            'env_vars'                => array_key_exists('env_vars', $input) ? (string) $input['env_vars'] : null,
            'health_check_url'        => array_key_exists('health_check_url', $input) ? $input['health_check_url'] : $existing['health_check_url'],
            'backup_db_before_deploy' => array_key_exists('backup_db_before_deploy', $input) ? $input['backup_db_before_deploy'] : $existing['backup_db_before_deploy'],
            'backup_db_driver'        => $input['backup_db_driver'] ?? ($existing['backup_db_driver'] ?? 'auto'),
            'webhook_enabled'         => array_key_exists('webhook_enabled', $input) ? $input['webhook_enabled'] : $existing['webhook_enabled'],
            'webhook_branch'          => $input['webhook_branch'] ?? ($existing['webhook_branch'] ?? 'main'),
            'deploy_strategy'         => $input['deploy_strategy'] ?? ($existing['deploy_strategy'] ?? 'direct'),
            'releases_to_keep'        => $input['releases_to_keep'] ?? ($existing['releases_to_keep'] ?? 5),
            'shared_dirs'             => array_key_exists('shared_dirs', $input) ? $input['shared_dirs'] : ($existing['shared_dirs'] ?? 'storage'),
            'shared_files'            => array_key_exists('shared_files', $input) ? $input['shared_files'] : ($existing['shared_files'] ?? '.env'),
        ];

        $data = $this->validateProjectInput($mergedInput, false, $linkedProfile !== null);

        $passwordEnc = $existing['ssh_password_encrypted'];
        $passwordChanged = false;
        if ($linkedProfile !== null) {
            $passwordEnc = null;
        } elseif (!empty($input['clear_password'])) {
            $passwordEnc = null;
            $passwordChanged = true;
        } elseif ($data['ssh_password'] !== '') {
            $passwordEnc = $this->crypto->encrypt($data['ssh_password'], 'ssh-password');
            $passwordChanged = true;
        }

        $privateKeyEnc = $existing['ssh_private_key_encrypted'];
        $keyChanged = false;
        if ($linkedProfile !== null) {
            $privateKeyEnc = null;
        } elseif (!empty($input['clear_private_key'])) {
            $privateKeyEnc = null;
            $keyChanged = true;
        } elseif ($data['ssh_private_key'] !== '') {
            $privateKeyEnc = $this->crypto->encrypt($data['ssh_private_key'], 'ssh-private-key');
            $keyChanged = true;
        }

        $passphraseEnc = $existing['ssh_passphrase_encrypted'];
        $passphraseChanged = false;
        if ($linkedProfile !== null) {
            $passphraseEnc = null;
        } elseif (!empty($input['clear_passphrase'])) {
            $passphraseEnc = null;
            $passphraseChanged = true;
        } elseif ($data['ssh_passphrase'] !== '') {
            $passphraseEnc = $this->crypto->encrypt($data['ssh_passphrase'], 'ssh-passphrase');
            $passphraseChanged = true;
        }

        $envVarsEnc = $existing['env_vars_encrypted'] ?? null;
        if (array_key_exists('env_vars', $input)) {
            $rawVars = trim((string) $input['env_vars']);
            $envVarsEnc = $rawVars !== '' ? $this->crypto->encrypt($rawVars, 'project-env-vars') : null;
        }

        $hostChanged = ($existing['ssh_host'] !== $data['ssh_host']) || ((int) $existing['ssh_port'] !== $data['ssh_port']);
        $fingerprint = $linkedProfile !== null
            ? ($linkedProfile['host_fingerprint'] ?? null)
            : ($hostChanged ? null : $existing['host_fingerprint']);

        $updStmt = $this->pdo->prepare(<<<'SQL'
            UPDATE `projects` SET
                `name` = :name,
                `environment` = :environment,
                `description` = :description,
                `repo_branch` = :repo_branch,
                `remote_path` = :remote_path,
                `ssh_profile_id` = :ssh_profile_id,
                `ssh_host` = :ssh_host,
                `ssh_port` = :ssh_port,
                `ssh_username` = :ssh_username,
                `ssh_auth_type` = :ssh_auth_type,
                `ssh_password_encrypted` = :ssh_password_encrypted,
                `ssh_private_key_encrypted` = :ssh_private_key_encrypted,
                `ssh_passphrase_encrypted` = :ssh_passphrase_encrypted,
                `env_vars_encrypted` = :env_vars_encrypted,
                `ssh_timeout` = :ssh_timeout,
                `command_timeout` = :command_timeout,
                `host_fingerprint` = :host_fingerprint,
                `health_check_url` = :health_check_url,
                `backup_db_before_deploy` = :backup_db_before_deploy,
                `backup_db_driver` = :backup_db_driver,
                `webhook_enabled` = :webhook_enabled,
                `webhook_branch` = :webhook_branch,
                `deploy_strategy` = :deploy_strategy,
                `releases_to_keep` = :releases_to_keep,
                `shared_dirs` = :shared_dirs,
                `shared_files` = :shared_files
            WHERE `id` = :id AND `user_id` = :uid
        SQL);

        $updStmt->execute([
            ':name'                      => $data['name'],
            ':environment'               => $data['environment'],
            ':description'               => $data['description'],
            ':repo_branch'               => $data['repo_branch'],
            ':remote_path'               => $data['remote_path'],
            ':ssh_profile_id'            => $linkedProfile ? (int) $linkedProfile['id'] : null,
            ':ssh_host'                  => $data['ssh_host'],
            ':ssh_port'                  => $data['ssh_port'],
            ':ssh_username'              => $data['ssh_username'],
            ':ssh_auth_type'             => $data['ssh_auth_type'],
            ':ssh_password_encrypted'    => $passwordEnc,
            ':ssh_private_key_encrypted' => $privateKeyEnc,
            ':ssh_passphrase_encrypted'  => $passphraseEnc,
            ':env_vars_encrypted'        => $envVarsEnc,
            ':ssh_timeout'               => $data['ssh_timeout'],
            ':command_timeout'           => $data['command_timeout'],
            ':host_fingerprint'          => $fingerprint,
            ':health_check_url'         => $data['health_check_url'],
            ':backup_db_before_deploy'  => $data['backup_db_before_deploy'],
            ':backup_db_driver'         => $data['backup_db_driver'],
            ':webhook_enabled'          => $data['webhook_enabled'],
            ':webhook_branch'           => $data['webhook_branch'],
            ':deploy_strategy'          => $data['deploy_strategy'],
            ':releases_to_keep'         => $data['releases_to_keep'],
            ':shared_dirs'              => $data['shared_dirs'],
            ':shared_files'             => $data['shared_files'],
            ':id'                        => $id,
            ':uid'                       => $this->uid(),
        ]);

        // Build clean, secret-free audit diff
        $changes = [];
        $sshTouched = false;
        foreach (['name', 'environment', 'repo_branch', 'remote_path', 'description'] as $field) {
            if ((string) ($existing[$field] ?? '') !== (string) ($data[$field] ?? '')) {
                $changes[] = sprintf('%s: "%s" -> "%s"', $field, (string) ($existing[$field] ?? ''), (string) ($data[$field] ?? ''));
            }
        }
        foreach (['ssh_host', 'ssh_port', 'ssh_username', 'ssh_auth_type', 'ssh_timeout', 'command_timeout'] as $sField) {
            if ((string) ($existing[$sField] ?? '') !== (string) ($data[$sField] ?? '')) {
                $changes[] = sprintf('%s: "%s" -> "%s"', $sField, (string) ($existing[$sField] ?? ''), (string) ($data[$sField] ?? ''));
                $sshTouched = true;
            }
        }
        if ($passwordChanged) {
            $changes[] = $passwordEnc !== null
                ? 'ssh_password: updated & encrypted (AES-256-GCM)'
                : 'ssh_password: cleared';
            $sshTouched = true;
        }
        if ($keyChanged) {
            $changes[] = $privateKeyEnc !== null
                ? 'ssh_private_key: updated & encrypted (AES-256-GCM)'
                : 'ssh_private_key: cleared';
            $sshTouched = true;
        }
        if ($passphraseChanged) {
            $changes[] = $passphraseEnc !== null
                ? 'ssh_passphrase: updated & encrypted (AES-256-GCM)'
                : 'ssh_passphrase: cleared';
            $sshTouched = true;
        }

        if ($changes) {
            $target = $this->formatSshTarget($data['ssh_username'], $data['ssh_host'], $data['ssh_port'], $data['remote_path']);
            $this->logger->log([
                'project_id'   => $id,
                'project_name' => $data['name'],
                'category'     => 'audit',
                'event_type'   => $sshTouched ? 'ssh_updated' : 'project_updated',
                'status'       => 'info',
                'title'        => $sshTouched
                    ? 'Updated project & SSH configuration'
                    : 'Updated project settings',
                'ssh_target'   => $target,
                'output_log'   => "Configuration changes applied:\n- " . implode("\n- ", $changes),
            ]);
        }

        $updated = $this->find($id);
        if (!$updated) {
            throw new RuntimeException('Failed to reload project after update.');
        }

        return $updated;
    }

    public function delete(int $id): void
    {
        $project = $this->find($id);
        if (!$project) {
            throw new InvalidArgumentException('Project not found.');
        }

        $target = $this->formatSshTarget(
            (string) $project['ssh_username'],
            (string) $project['ssh_host'],
            (int) $project['ssh_port'],
            (string) $project['remote_path']
        );

        $this->logger->log([
            'project_id'   => $id,
            'project_name' => (string) $project['name'],
            'category'     => 'audit',
            'event_type'   => 'project_deleted',
            'status'       => 'warning',
            'title'        => sprintf('Deleted project "%s"', $project['name']),
            'ssh_target'   => $target,
        ]);

        $stmt = $this->pdo->prepare('DELETE FROM `projects` WHERE `id` = :id AND `user_id` = :uid');
        $stmt->execute([':id' => $id, ':uid' => $this->uid()]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCommands(int $projectId): array
    {
        $this->assertOwned($projectId);
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM `project_commands`
            WHERE `project_id` = :project_id
            ORDER BY `sort_order` ASC, `id` ASC
        SQL);
        $stmt->execute([':project_id' => $projectId]);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = $this->hydrateCommandRow($row);
        }
        return $items;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCommand(int $projectId, int $commandId): ?array
    {
        $this->assertOwned($projectId);
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT *
            FROM `project_commands`
            WHERE `id` = :id AND `project_id` = :project_id
            LIMIT 1
        SQL);
        $stmt->execute([':id' => $commandId, ':project_id' => $projectId]);
        $row = $stmt->fetch();

        return $row ? $this->hydrateCommandRow($row) : null;
    }

    /**
     * Atomically syncs the entire ordered deployment command list for a project.
     *
     * @param array<int, array<string, mixed>> $commandsInput
     * @return array<int, array<string, mixed>>
     */
    public function syncCommands(int $projectId, array $commandsInput, bool $silentIfUnchanged = true): array
    {
        $project = $this->find($projectId);
        if (!$project) {
            throw new InvalidArgumentException('Project not found.');
        }

        $existingRows = $this->listCommands($projectId);
        $existingMap = [];
        foreach ($existingRows as $row) {
            $existingMap[(int) $row['id']] = $row;
        }

        $normalized = [];
        $order = 1;
        foreach ($commandsInput as $idx => $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $cmdText = trim((string) ($raw['command'] ?? ''));
            $nameText = trim((string) ($raw['name'] ?? ''));

            if ($cmdText === '') {
                throw new InvalidArgumentException(sprintf('Step #%d cannot have an empty shell command.', $idx + 1));
            }
            if ($nameText === '') {
                // Auto-derive label from first line of command if omitted
                $firstLine = trim(explode("\n", $cmdText)[0]);
                $nameText = mb_substr($firstLine, 0, 80);
            }

            $cmdId = isset($raw['id']) && (int) $raw['id'] > 0 ? (int) $raw['id'] : null;
            if ($cmdId !== null && !isset($existingMap[$cmdId])) {
                $cmdId = null;
            }

            $normalized[] = [
                'id'                => $cmdId,
                'name'              => mb_substr($nameText, 0, 150),
                'command'           => $cmdText,
                'sort_order'        => $order++,
                'is_enabled'        => !empty($raw['is_enabled']) ? 1 : 0,
                'stop_on_error'     => array_key_exists('stop_on_error', $raw) ? (!empty($raw['stop_on_error']) ? 1 : 0) : 1,
                'app_state_trigger' => in_array($raw['app_state_trigger'] ?? 'none', ['none', 'down', 'up'], true) ? (string) ($raw['app_state_trigger'] ?? 'none') : 'none',
            ];
        }

        // Detect whether anything actually changed
        $addedCount = 0;
        $updatedCount = 0;
        $keptIds = [];
        foreach ($normalized as $item) {
            if ($item['id'] === null) {
                $addedCount++;
            } else {
                $keptIds[] = $item['id'];
                $prev = $existingMap[$item['id']];
                if (
                    $prev['name'] !== $item['name']
                    || $prev['command'] !== $item['command']
                    || (int) $prev['sort_order'] !== $item['sort_order']
                    || (int) $prev['is_enabled'] !== $item['is_enabled']
                    || (int) $prev['stop_on_error'] !== $item['stop_on_error']
                    || (string) ($prev['app_state_trigger'] ?? 'none') !== $item['app_state_trigger']
                ) {
                    $updatedCount++;
                }
            }
        }
        $deletedIds = array_values(array_diff(array_keys($existingMap), $keptIds));
        $deletedCount = count($deletedIds);
        $hasChanges = ($addedCount > 0 || $updatedCount > 0 || $deletedCount > 0);

        if (!$hasChanges && $silentIfUnchanged) {
            return $existingRows;
        }

        DB::beginTransaction();
        try {
            if ($deletedIds) {
                $placeholders = implode(',', array_fill(0, count($deletedIds), '?'));
                $delStmt = $this->pdo->prepare(
                    "DELETE FROM `project_commands` WHERE `project_id` = ? AND `id` IN ({$placeholders})"
                );
                $delStmt->execute(array_merge([$projectId], $deletedIds));
            }

            $insStmt = $this->pdo->prepare(<<<'SQL'
                INSERT INTO `project_commands` (
                    `project_id`, `name`, `command`, `sort_order`, `is_enabled`, `stop_on_error`, `app_state_trigger`
                ) VALUES (
                    :project_id, :name, :command, :sort_order, :is_enabled, :stop_on_error, :app_state_trigger
                )
            SQL);

            $updStmt = $this->pdo->prepare(<<<'SQL'
                UPDATE `project_commands` SET
                    `name` = :name,
                    `command` = :command,
                    `sort_order` = :sort_order,
                    `is_enabled` = :is_enabled,
                    `stop_on_error` = :stop_on_error,
                    `app_state_trigger` = :app_state_trigger
                WHERE `id` = :id AND `project_id` = :project_id
            SQL);

            foreach ($normalized as $item) {
                if ($item['id'] === null) {
                    $insStmt->execute([
                        ':project_id'        => $projectId,
                        ':name'              => $item['name'],
                        ':command'           => $item['command'],
                        ':sort_order'        => $item['sort_order'],
                        ':is_enabled'        => $item['is_enabled'],
                        ':stop_on_error'     => $item['stop_on_error'],
                        ':app_state_trigger' => $item['app_state_trigger'],
                    ]);
                } else {
                    $updStmt->execute([
                        ':id'                => $item['id'],
                        ':project_id'        => $projectId,
                        ':name'              => $item['name'],
                        ':command'           => $item['command'],
                        ':sort_order'        => $item['sort_order'],
                        ':is_enabled'        => $item['is_enabled'],
                        ':stop_on_error'     => $item['stop_on_error'],
                        ':app_state_trigger' => $item['app_state_trigger'],
                    ]);
                }
            }

            if ($hasChanges) {
                $summaryLines = [];
                foreach ($normalized as $item) {
                    $flag = $item['is_enabled'] ? 'ENABLED' : 'SKIPPED';
                    $summaryLines[] = sprintf('#%d [%s] %s: %s', $item['sort_order'], $flag, $item['name'], $item['command']);
                }

                $this->logger->log([
                    'project_id'   => $projectId,
                    'project_name' => (string) $project['name'],
                    'category'     => 'audit',
                    'event_type'   => 'commands_saved',
                    'status'       => 'info',
                    'title'        => sprintf(
                        'Saved deployment commands (%d total: +%d added, %d edited, -%d removed)',
                        count($normalized),
                        $addedCount,
                        $updatedCount,
                        $deletedCount
                    ),
                    'output_log'   => $summaryLines
                        ? ("Active command pipeline:\n" . implode("\n", $summaryLines))
                        : 'All deployment commands were removed.',
                ]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $this->listCommands($projectId);
    }

    public function updateCommandExecutionMetrics(int $commandId, int $exitCode, int $durationMs): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            UPDATE `project_commands`
            SET `last_exit_code` = :exit_code,
                `last_run_at` = :last_run_at,
                `last_duration_ms` = :duration_ms
            WHERE `id` = :id
        SQL);
        $stmt->execute([
            ':exit_code'   => $exitCode,
            ':last_run_at' => date('Y-m-d H:i:s'),
            ':duration_ms' => $durationMs,
            ':id'          => $commandId,
        ]);
    }

    /**
     * Per-project deploy lock (MySQL GET_LOCK). The lock belongs to this PHP
     * request's DB connection, so MySQL frees it automatically if PHP dies.
     */
    public function acquireDeployLock(int $projectId): bool
    {
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $stmt->execute([':name' => $this->deployLockName($projectId)]);
        return (int) $stmt->fetchColumn() === 1;
    }

    public function releaseDeployLock(int $projectId): void
    {
        try {
            $stmt = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $stmt->execute([':name' => $this->deployLockName($projectId)]);
        } catch (\Throwable) {
            // Lock is released anyway when the connection closes
        }
    }

    private function deployLockName(int $projectId): string
    {
        $db = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        return substr('sshhh_deploy_' . $db . '_' . $projectId, 0, 64);
    }

    /**
     * Marks deployments stuck in "running" as failed when no process holds their
     * lock anymore (PHP crashed, Apache restarted, PC went to sleep, ...).
     */
    public function recoverStaleRuns(): void
    {
        try {
            $ids = $this->pdo->query("SELECT `id` FROM `projects` WHERE `last_deploy_status` = 'running'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) {
                $id = (int) $id;
                $stmt = $this->pdo->prepare('SELECT IS_FREE_LOCK(:name)');
                $stmt->execute([':name' => $this->deployLockName($id)]);
                if ((int) $stmt->fetchColumn() !== 1) {
                    continue; // still genuinely running
                }
                $this->pdo->prepare("UPDATE `projects` SET `last_deploy_status` = 'failed' WHERE `id` = :id AND `last_deploy_status` = 'running'")
                    ->execute([':id' => $id]);
                $this->pdo->prepare(<<<'SQL'
                    UPDATE `event_logs`
                    SET `status` = 'failed',
                        `title` = CONCAT(`title`, ' — interrupted (process stopped before finishing)'),
                        `completed_at` = NOW()
                    WHERE `project_id` = :id AND `status` = 'running' AND `category` = 'deployment'
                SQL)->execute([':id' => $id]);
            }
        } catch (\Throwable) {
            // Never block the dashboard over recovery
        }
    }

    public function updateProjectDeployStatus(int $projectId, string $status, ?int $durationMs = null): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            UPDATE `projects`
            SET `last_deploy_status` = :status,
                `last_deployed_at` = :deployed_at,
                `last_deploy_duration_ms` = :duration_ms
            WHERE `id` = :id AND `user_id` = :uid
        SQL);
        $stmt->execute([
            ':status'      => $status,
            ':deployed_at' => date('Y-m-d H:i:s'),
            ':duration_ms' => $durationMs,
            ':id'          => $projectId,
            ':uid'         => $this->uid(),
        ]);
    }

    public function updateProjectAppState(int $projectId, string $state): void
    {
        $valid = ['unknown', 'up', 'down'];
        if (!in_array($state, $valid, true)) {
            throw new InvalidArgumentException(sprintf('Invalid app status "%s".', $state));
        }

        $stmt = $this->pdo->prepare('UPDATE `projects` SET `app_status` = :state, `app_status_updated_at` = NOW() WHERE `id` = :id AND `user_id` = :uid');
        $stmt->execute([':state' => $state, ':id' => $projectId, ':uid' => $this->uid()]);

        $project = $this->find($projectId);
        if ($project) {
            $target = $this->formatSshTarget((string) $project['ssh_username'], (string) $project['ssh_host'], (int) $project['ssh_port'], (string) $project['remote_path']);
            $this->logger->log([
                'project_id'   => $projectId,
                'project_name' => (string) $project['name'],
                'category'     => 'audit',
                'event_type'   => 'app_state_changed',
                'status'       => $state === 'down' ? 'warning' : ($state === 'up' ? 'success' : 'info'),
                'title'        => sprintf('App status changed to %s', strtoupper($state)),
                'ssh_target'   => $target,
                'output_log'   => sprintf('Project "%s" application status marked as %s.', $project['name'], strtoupper($state)),
            ]);
        }
    }

    public function updateHostFingerprint(int $projectId, string $fingerprint): void
    {
        if ($fingerprint === '') {
            return;
        }
        $fp = mb_substr($fingerprint, 0, 255);
        $stmt = $this->pdo->prepare('UPDATE `projects` SET `host_fingerprint` = :fp WHERE `id` = :id AND `user_id` = :uid');
        $stmt->execute([':fp' => $fp, ':id' => $projectId, ':uid' => $this->uid()]);

        $pStmt = $this->pdo->prepare('SELECT `ssh_profile_id` FROM `projects` WHERE `id` = :id AND `user_id` = :uid LIMIT 1');
        $pStmt->execute([':id' => $projectId, ':uid' => $this->uid()]);
        $profileId = (int) ($pStmt->fetchColumn() ?: 0);
        if ($profileId > 0) {
            $this->pdo->prepare('UPDATE `ssh_profiles` SET `host_fingerprint` = :fp WHERE `id` = :pid AND `user_id` = :uid')
                ->execute([':fp' => $fp, ':pid' => $profileId, ':uid' => $this->uid()]);
            $this->pdo->prepare('UPDATE `projects` SET `host_fingerprint` = :fp WHERE `ssh_profile_id` = :pid AND `user_id` = :uid')
                ->execute([':fp' => $fp, ':pid' => $profileId, ':uid' => $this->uid()]);
        }
    }

    public function regenerateWebhookToken(int $projectId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->assertOwned($projectId);
        $stmt = $this->pdo->prepare('UPDATE `projects` SET `webhook_token` = :token WHERE `id` = :id AND `user_id` = :uid');
        $stmt->execute([':token' => $token, ':id' => $projectId, ':uid' => $this->uid()]);
        return $token;
    }

    public function findByWebhookToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM `projects` WHERE `webhook_token` = :token LIMIT 1');
        $stmt->execute([':token' => $token]);
        $row = $stmt->fetch();
        if (!$row || !hash_equals((string) ($row['webhook_token'] ?? ''), $token)) {
            $this->throttle?->recordFailure(request()?->ip() ?? 'unknown');
            return null;
        }
        return $this->sanitizeProjectRow($row);
    }

    public function updateHealthStatus(int $projectId, string $status, ?int $responseCode = null): void
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            UPDATE `projects` SET
                `last_health_status` = :status,
                `last_health_checked_at` = NOW(),
                `last_health_response_code` = :code
            WHERE `id` = :id AND `user_id` = :uid
        SQL);
        $stmt->execute([
            ':status' => in_array($status, ['healthy', 'unhealthy', 'unknown'], true) ? $status : 'unknown',
            ':code'   => $responseCode,
            ':id'     => $projectId,
            ':uid'    => $this->uid(),
        ]);
    }

    public function updateCurrentRelease(int $projectId, string $releaseId): void
    {
        $stmt = $this->pdo->prepare('UPDATE `projects` SET `current_release_id` = :rel WHERE `id` = :id AND `user_id` = :uid');
        $stmt->execute([':rel' => mb_substr($releaseId, 0, 60), ':id' => $projectId, ':uid' => $this->uid()]);
    }

    /**
     * @return list<mixed> first column of a query that takes only :uid
     */
    /**
     * Puts a project first in its owner's list (the dashboard order), leaving the others in
     * their order. Uses the project's own owner, so webhook runs work too.
     */
    public function moveToTop(int $projectId): void
    {
        $stmt = $this->pdo->prepare('SELECT `user_id`, `sort_order` FROM `projects` WHERE `id` = :id');
        $stmt->execute([':id' => $projectId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $stmt = $this->pdo->prepare('SELECT MIN(`sort_order`) AS m, SUM(`sort_order` = :so) AS ties FROM `projects` WHERE `user_id` = :uid');
        $stmt->execute([':uid' => (int) $row['user_id'], ':so' => (int) $row['sort_order']]);
        $agg = $stmt->fetch(PDO::FETCH_ASSOC);
        if ((int) $row['sort_order'] === (int) $agg['m'] && (int) $agg['ties'] === 1) {
            return; // already first
        }

        $this->pdo->prepare('UPDATE `projects` SET `sort_order` = :so, `updated_at` = `updated_at` WHERE `id` = :id')
            ->execute([':so' => (int) $agg['m'] - 1, ':id' => $projectId]);
    }

    private function scopedColumn(string $sql): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':uid' => $this->uid()]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function formatSshTarget(string $user, string $host, int $port, string $path = ''): string
    {
        $base = sprintf('%s@%s:%d', $user, $host, $port);
        return $path !== '' ? sprintf('%s (%s)', $base, $path) : $base;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveLinkedProfileRow(?int $profileId): ?array
    {
        if ($profileId === null || $profileId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM `ssh_profiles` WHERE `id` = :id AND `user_id` = :uid LIMIT 1');
        $stmt->execute([':id' => $profileId, ':uid' => $this->uid()]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new InvalidArgumentException('Selected SSH Server Profile was not found.');
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function validateProjectInput(array $input, bool $isCreate, bool $usesLinkedProfile = false): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Project name is required.');
        }

        $env = strtolower(trim((string) ($input['environment'] ?? 'production')));
        if (!in_array($env, ['production', 'staging', 'development', 'testing'], true)) {
            $env = 'production';
        }

        $description = trim((string) ($input['description'] ?? ''));
        $branch = trim((string) ($input['repo_branch'] ?? 'main')) ?: 'main';
        $remotePath = trim((string) ($input['remote_path'] ?? ''));

        $sshHost = trim((string) ($input['ssh_host'] ?? ''));
        if ($sshHost === '') {
            throw new InvalidArgumentException('SSH Host / IP address is required.');
        }
        if (preg_match('/[\s\/\\\\]/', $sshHost)) {
            throw new InvalidArgumentException('SSH Host must be a valid hostname or IP address without spaces or slashes.');
        }

        $sshPort = (int) ($input['ssh_port'] ?? 22);
        if ($sshPort < 1 || $sshPort > 65535) {
            throw new InvalidArgumentException('SSH Port must be between 1 and 65535.');
        }

        $sshUser = trim((string) ($input['ssh_username'] ?? ''));
        if ($sshUser === '') {
            throw new InvalidArgumentException('SSH Username is required.');
        }

        $authType = strtolower(trim((string) ($input['ssh_auth_type'] ?? 'password')));
        if (!in_array($authType, ['password', 'key'], true)) {
            $authType = 'password';
        }

        $sshTimeout = max(3, min(120, (int) ($input['ssh_timeout'] ?? 15)));
        $commandTimeout = max(5, min(3600, (int) ($input['command_timeout'] ?? 300)));

        $password = (string) ($input['ssh_password'] ?? '');
        $privateKey = trim((string) ($input['ssh_private_key'] ?? ''));
        $passphrase = (string) ($input['ssh_passphrase'] ?? '');

        if (!$usesLinkedProfile && $isCreate && $authType === 'password' && $password === '') {
            throw new InvalidArgumentException('SSH Password is required for password authentication.');
        }
        if (!$usesLinkedProfile && $isCreate && $authType === 'key' && $privateKey === '') {
            throw new InvalidArgumentException('SSH Private Key is required for key authentication.');
        }

        $healthCheckUrl = trim((string) ($input['health_check_url'] ?? ''));
        if ($healthCheckUrl !== '' && !preg_match('#^https?://#i', $healthCheckUrl)) {
            throw new InvalidArgumentException('Health Check URL must start with http:// or https://');
        }

        $backupDb = !empty($input['backup_db_before_deploy']) ? 1 : 0;
        $dbDriver = strtolower(trim((string) ($input['backup_db_driver'] ?? 'auto')));
        if (!in_array($dbDriver, ['auto', 'mysql', 'postgres', 'sqlite'], true)) {
            $dbDriver = 'auto';
        }

        $webhookEnabled = !empty($input['webhook_enabled']) ? 1 : 0;
        $webhookBranch = trim((string) ($input['webhook_branch'] ?? 'main')) ?: 'main';

        $deployStrategy = strtolower(trim((string) ($input['deploy_strategy'] ?? 'direct')));
        if (!in_array($deployStrategy, ['direct', 'symlink'], true)) {
            $deployStrategy = 'direct';
        }

        $releasesToKeep = max(2, min(30, (int) ($input['releases_to_keep'] ?? 5)));
        $sharedDirs = trim((string) ($input['shared_dirs'] ?? 'storage'));
        $sharedFiles = trim((string) ($input['shared_files'] ?? '.env'));
        $envVars = trim((string) ($input['env_vars'] ?? ''));

        return [
            'name'                    => mb_substr($name, 0, 150),
            'environment'             => $env,
            'description'             => $description !== '' ? $description : null,
            'repo_branch'             => mb_substr($branch, 0, 120),
            'remote_path'             => mb_substr($remotePath, 0, 500),
            'ssh_host'                => mb_substr($sshHost, 0, 255),
            'ssh_port'                => $sshPort,
            'ssh_username'            => mb_substr($sshUser, 0, 120),
            'ssh_auth_type'           => $authType,
            'ssh_password'            => $password,
            'ssh_private_key'         => $privateKey,
            'ssh_passphrase'          => $passphrase,
            'env_vars'                => $envVars,
            'ssh_timeout'             => $sshTimeout,
            'command_timeout'         => $commandTimeout,
            'health_check_url'        => $healthCheckUrl !== '' ? mb_substr($healthCheckUrl, 0, 500) : null,
            'backup_db_before_deploy' => $backupDb,
            'backup_db_driver'        => $dbDriver,
            'webhook_enabled'         => $webhookEnabled,
            'webhook_branch'          => mb_substr($webhookBranch, 0, 120),
            'deploy_strategy'         => $deployStrategy,
            'releases_to_keep'        => $releasesToKeep,
            'shared_dirs'             => $sharedDirs,
            'shared_files'            => $sharedFiles,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function sanitizeProjectRow(array $row): array
    {
        $hasProfile = !empty($row['ssh_profile_id']);
        $hasPassword = $hasProfile
            ? !empty($row['profile_password_encrypted'])
            : !empty($row['ssh_password_encrypted']);
        $hasKey = $hasProfile
            ? !empty($row['profile_private_key_encrypted'])
            : !empty($row['ssh_private_key_encrypted']);
        $hasPassphrase = $hasProfile
            ? !empty($row['profile_passphrase_encrypted'])
            : !empty($row['ssh_passphrase_encrypted']);
        $hasEnvVars = !empty($row['env_vars_encrypted']);

        unset(
            $row['ssh_password_encrypted'],
            $row['ssh_private_key_encrypted'],
            $row['ssh_passphrase_encrypted'],
            $row['profile_password_encrypted'],
            $row['profile_private_key_encrypted'],
            $row['profile_passphrase_encrypted'],
            $row['env_vars_encrypted']
        );

        $row['id'] = (int) $row['id'];
        $row['sort_order'] = isset($row['sort_order']) ? (int) $row['sort_order'] : 0;
        $row['ssh_profile_id'] = isset($row['ssh_profile_id']) && $row['ssh_profile_id'] !== null ? (int) $row['ssh_profile_id'] : null;
        $row['ssh_profile_name'] = isset($row['ssh_profile_name']) && $row['ssh_profile_name'] !== null ? (string) $row['ssh_profile_name'] : null;
        $row['ssh_port'] = (int) $row['ssh_port'];
        $row['ssh_timeout'] = (int) $row['ssh_timeout'];
        $row['command_timeout'] = (int) $row['command_timeout'];
        $row['last_deploy_duration_ms'] = $row['last_deploy_duration_ms'] !== null ? (int) $row['last_deploy_duration_ms'] : null;
        $row['command_count'] = isset($row['command_count']) ? (int) $row['command_count'] : 0;
        $row['enabled_command_count'] = isset($row['enabled_command_count']) ? (int) $row['enabled_command_count'] : 0;
        $row['deployment_count'] = isset($row['deployment_count']) ? (int) $row['deployment_count'] : 0;
        $row['has_password'] = $hasPassword;
        $row['has_private_key'] = $hasKey;
        $row['has_passphrase'] = $hasPassphrase;
        $row['has_env_vars'] = $hasEnvVars;
        $row['app_status'] = (string) ($row['app_status'] ?? 'unknown');
        $row['app_status_updated_at'] = $row['app_status_updated_at'] ?? null;
        $row['health_check_url'] = !empty($row['health_check_url']) ? (string) $row['health_check_url'] : null;
        $row['last_health_status'] = (string) ($row['last_health_status'] ?? 'unknown');
        $row['last_health_checked_at'] = $row['last_health_checked_at'] ?? null;
        $row['last_health_response_code'] = isset($row['last_health_response_code']) && $row['last_health_response_code'] !== null
            ? (int) $row['last_health_response_code']
            : null;
        $row['backup_db_before_deploy'] = !empty($row['backup_db_before_deploy']) ? 1 : 0;
        $row['backup_db_driver'] = (string) ($row['backup_db_driver'] ?? 'auto');
        $row['webhook_enabled'] = !empty($row['webhook_enabled']) ? 1 : 0;
        $row['webhook_token'] = (string) ($row['webhook_token'] ?? '');
        $row['webhook_branch'] = (string) ($row['webhook_branch'] ?? 'main');
        $row['deploy_strategy'] = in_array($row['deploy_strategy'] ?? '', ['direct', 'symlink'], true) ? (string) $row['deploy_strategy'] : 'direct';
        $row['releases_to_keep'] = isset($row['releases_to_keep']) ? (int) $row['releases_to_keep'] : 5;
        $row['shared_dirs'] = (string) ($row['shared_dirs'] ?? 'storage');
        $row['shared_files'] = (string) ($row['shared_files'] ?? '.env');
        $row['current_release_id'] = $row['current_release_id'] ?? null;

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateCommandRow(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['project_id'] = (int) $row['project_id'];
        $row['sort_order'] = (int) $row['sort_order'];
        $row['is_enabled'] = (bool) $row['is_enabled'];
        $row['stop_on_error'] = (bool) $row['stop_on_error'];
        $row['app_state_trigger'] = (string) ($row['app_state_trigger'] ?? 'none');
        $row['last_exit_code'] = $row['last_exit_code'] !== null ? (int) $row['last_exit_code'] : null;
        $row['last_duration_ms'] = $row['last_duration_ms'] !== null ? (int) $row['last_duration_ms'] : null;

        return $row;
    }

    /**
     * @return array<int, array{name:string,command:string,app_state_trigger?:string}>
     */
    private function getStarterPresetCommands(string $preset, string $branch): array
    {
        $safeBranch = preg_replace('/[^a-zA-Z0-9._\/-]/', '', $branch) ?: 'main';

        return match ($preset) {
            'laravel' => [
                ['name' => 'Enable maintenance mode', 'command' => 'php artisan down || true', 'app_state_trigger' => 'down'],
                ['name' => 'Pull latest code', 'command' => "git pull origin {$safeBranch}", 'app_state_trigger' => 'none'],
                ['name' => 'Install Composer dependencies', 'command' => 'composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev', 'app_state_trigger' => 'none'],
                ['name' => 'Run database migrations', 'command' => 'php artisan migrate --force', 'app_state_trigger' => 'none'],
                ['name' => 'Rebuild config & route cache', 'command' => 'php artisan optimize', 'app_state_trigger' => 'none'],
                ['name' => 'Bring application live', 'command' => 'php artisan up', 'app_state_trigger' => 'up'],
            ],
            'php_composer' => [
                ['name' => 'Check repository status', 'command' => 'git status -sb'],
                ['name' => 'Pull latest code', 'command' => "git pull origin {$safeBranch}"],
                ['name' => 'Install Composer packages', 'command' => 'composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev'],
            ],
            'node_pm2' => [
                ['name' => 'Pull latest code', 'command' => "git pull origin {$safeBranch}"],
                ['name' => 'Install Node dependencies', 'command' => 'npm ci'],
                ['name' => 'Build production bundle', 'command' => 'npm run build'],
                ['name' => 'Reload PM2 process', 'command' => 'pm2 reload all'],
            ],
            'empty' => [],
            default => [
                ['name' => 'Verify current branch & status', 'command' => 'git status -sb'],
                ['name' => 'Pull latest changes', 'command' => "git pull origin {$safeBranch}"],
            ],
        };
    }
}

