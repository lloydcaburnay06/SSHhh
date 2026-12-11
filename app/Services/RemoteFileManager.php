<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use phpseclib3\Net\SFTP;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * File manager over SFTP for a project's folder on its server.
 *
 * Every path from the browser is relative to the project folder (remote_path). Paths are
 * normalised, ".." can never climb above the project folder, and symlinks that resolve
 * outside it are refused. Every change is written to the project's event log, and files are
 * copied to ~/.sshhh-backups/<project>/ (outside the web root) before they are overwritten
 * or deleted.
 */
final class RemoteFileManager
{
    /** Largest file opened in the editor. */
    public const MAX_EDIT_BYTES = 2 * 1024 * 1024;

    /** Largest file backed up before overwrite/delete (bigger files are changed without a copy). */
    public const MAX_BACKUP_BYTES = 20 * 1024 * 1024;

    /** Backups kept per file. */
    private const KEEP_BACKUPS = 20;

    private const MAX_LIST = 3000;

    public function __construct(private SshRunner $runner, private EventLogger $logger)
    {
    }

    /**
     * @return array{path: string, root: string, entries: list<array<string, mixed>>, truncated: bool}
     */
    public function list(int $projectId, string $path): array
    {
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($path): array {
            $rel = self::normalize($path);
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel);
            if (!$sftp->is_dir($abs)) {
                throw new InvalidArgumentException("'" . ($rel ?: '/') . "' is not a folder.");
            }

            $raw = $sftp->rawlist($abs);
            if (!is_array($raw)) {
                throw new RuntimeException("Could not read the folder '" . ($rel ?: '/') . "' (permission denied?).");
            }

            $entries = [];
            foreach ($raw as $name => $attr) {
                $name = (string) $name;
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $type = match ((int) ($attr['type'] ?? 0)) {
                    NET_SFTP_TYPE_DIRECTORY => 'dir',
                    NET_SFTP_TYPE_SYMLINK   => 'link',
                    NET_SFTP_TYPE_REGULAR   => 'file',
                    default                 => 'other',
                };
                if ($type === 'link') {
                    // Show where a symlink points, and whether it is a folder we may open
                    $target = self::resolveOnServer($sftp, $abs . '/' . $name);
                    $inside = $target !== null && self::isInside($ctx['root'], $target);
                    $type = $inside && $sftp->is_dir($target) ? 'dir' : ($inside ? 'file' : 'link');
                }
                $entries[] = [
                    'name'  => $name,
                    'path'  => ltrim($rel . '/' . $name, '/'),
                    'type'  => $type,
                    'size'  => isset($attr['size']) ? (int) $attr['size'] : null,
                    'mtime' => isset($attr['mtime']) ? (int) $attr['mtime'] : null,
                    'perms' => isset($attr['mode']) ? substr(sprintf('%o', (int) $attr['mode']), -4) : null,
                ];
                if (count($entries) >= self::MAX_LIST) {
                    break;
                }
            }

            usort($entries, static function (array $a, array $b): int {
                $rank = static fn(string $t): int => $t === 'dir' ? 0 : 1;
                return [$rank($a['type']), strtolower($a['name'])] <=> [$rank($b['type']), strtolower($b['name'])];
            });

            return ['path' => $rel, 'root' => $ctx['root'], 'entries' => $entries, 'truncated' => count($raw) - 2 > self::MAX_LIST];
        });
    }

    /**
     * @return array{path: string, content: string, hash: string, size: int, mtime: int|null, eol: string, editable: bool, reason: string|null}
     */
    public function read(int $projectId, string $path): array
    {
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($path): array {
            $rel = self::normalize($path);
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel);
            if (!$sftp->is_file($abs)) {
                throw new InvalidArgumentException("'{$rel}' is not a file.");
            }
            $size = (int) $sftp->filesize($abs);
            $mtime = $sftp->filemtime($abs);
            $base = ['path' => $rel, 'size' => $size, 'mtime' => is_int($mtime) ? $mtime : null, 'content' => '', 'hash' => '', 'eol' => "\n"];

            if ($size > self::MAX_EDIT_BYTES) {
                return $base + ['editable' => false, 'reason' => 'This file is larger than 2 MB. Download it instead.'];
            }
            $content = $sftp->get($abs);
            if (!is_string($content)) {
                throw new RuntimeException("Could not read '{$rel}' (permission denied?).");
            }
            if (self::looksBinary($content)) {
                return array_merge($base, ['editable' => false, 'reason' => 'This is a binary file (image, archive, …). Download it instead.']);
            }

            return array_merge($base, [
                'content'  => $content,
                'hash'     => sha1($content),
                'eol'      => substr_count($content, "\r\n") > substr_count($content, "\n") / 2 ? "\r\n" : "\n",
                'editable' => true,
                'reason'   => null,
            ]);
        });
    }

    /**
     * Saves editor content. $baseHash is the hash returned by read(): if the file changed on the
     * server since then, nothing is written (HTTP 409) so nobody overwrites someone else's edit.
     *
     * @return array{path: string, hash: string, size: int, backup: string|null, message: string}
     */
    public function save(int $projectId, string $path, string $content, string $baseHash, string $eol = "\n"): array
    {
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($projectId, $path, $content, $baseHash, $eol): array {
            $rel = self::normalize($path);
            if ($rel === '') {
                throw new InvalidArgumentException('Choose a file to save.');
            }
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel);
            if (!$sftp->is_file($abs)) {
                throw new InvalidArgumentException("'{$rel}' is not a file.");
            }

            $current = $sftp->get($abs);
            if (!is_string($current)) {
                throw new RuntimeException("Could not read '{$rel}' before saving (permission denied?).");
            }
            if ($baseHash === '' || !hash_equals(sha1($current), $baseHash)) {
                throw new HttpException(409, "'{$rel}' was changed on the server after you opened it. Reload the file, then make your changes again.");
            }

            // Browsers turn line breaks into \n; keep the file's own line endings
            $content = str_replace(["\r\n", "\r"], "\n", $content);
            if ($eol === "\r\n") {
                $content = str_replace("\n", "\r\n", $content);
            }
            if (strlen($content) > self::MAX_EDIT_BYTES) {
                throw new InvalidArgumentException('The file is larger than 2 MB after editing.');
            }
            if ($content === $current) {
                return ['path' => $rel, 'hash' => sha1($content), 'size' => strlen($content), 'backup' => null, 'message' => 'No changes to save.'];
            }

            $backup = $this->backup($sftp, $ctx, $projectId, $rel, $current);
            // Writing over the existing file keeps its owner and permissions
            if (!$sftp->put($abs, $content)) {
                throw new RuntimeException("Could not write '{$rel}' (permission denied?)." . ($backup ? " The previous version is saved at {$backup}." : ''));
            }

            $this->audit($ctx, 'file_saved', "Edited {$rel}", "Saved {$rel} (" . self::size(strlen($current)) . ' → ' . self::size(strlen($content)) . ')' . ($backup ? "\nBackup of the previous version: {$backup}" : ''));

            return [
                'path'    => $rel,
                'hash'    => sha1($content),
                'size'    => strlen($content),
                'backup'  => $backup,
                'message' => "Saved {$rel}." . ($backup ? ' The previous version was backed up.' : ''),
            ];
        });
    }

    /**
     * Streams a file to $write in 1 MB chunks (any size).
     *
     * @param callable(string): void $write
     */
    public function download(int $projectId, string $path, callable $write): void
    {
        $this->session($projectId, function (SFTP $sftp, array $ctx) use ($path, $write): void {
            $rel = self::normalize($path);
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel);
            if (!$sftp->is_file($abs)) {
                throw new InvalidArgumentException("'{$rel}' is not a file.");
            }
            $size = (int) $sftp->filesize($abs);
            $chunk = 1024 * 1024;
            for ($offset = 0; $offset < $size; $offset += $chunk) {
                $data = $sftp->get($abs, false, $offset, min($chunk, $size - $offset));
                if (!is_string($data)) {
                    throw new RuntimeException("Could not read '{$rel}'.");
                }
                $write($data);
            }
        });
    }

    /** Checks a file exists before a download starts (so errors come back as JSON). */
    public function assertFile(int $projectId, string $path): string
    {
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($path): string {
            $rel = self::normalize($path);
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel);
            if (!$sftp->is_file($abs)) {
                throw new InvalidArgumentException("'{$rel}' is not a file.");
            }
            return basename($rel);
        });
    }

    /**
     * @param list<array{name: string, tmp: string, size: int}> $files local uploaded files
     * @return array{uploaded: list<string>, message: string}
     */
    public function upload(int $projectId, string $dir, array $files, bool $overwrite): array
    {
        if ($files === []) {
            throw new InvalidArgumentException('Choose at least one file to upload.');
        }
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($projectId, $dir, $files, $overwrite): array {
            $relDir = self::normalize($dir);
            $absDir = $this->resolveExisting($sftp, $ctx['root'], $relDir);
            if (!$sftp->is_dir($absDir)) {
                throw new InvalidArgumentException("'" . ($relDir ?: '/') . "' is not a folder.");
            }

            $targets = [];
            $exists = [];
            foreach ($files as $f) {
                $name = self::validName($f['name']);
                $rel = ltrim($relDir . '/' . $name, '/');
                $targets[] = [$f, $rel, $absDir . '/' . $name];
                if ($sftp->file_exists($absDir . '/' . $name)) {
                    if ($sftp->is_dir($absDir . '/' . $name)) {
                        throw new InvalidArgumentException("A folder named '{$name}' already exists here.");
                    }
                    $exists[] = $name;
                }
            }
            if ($exists !== [] && !$overwrite) {
                throw new HttpException(409, 'Already exists: ' . implode(', ', $exists) . '. Choose "Replace" to overwrite.');
            }

            $done = [];
            $backups = [];
            foreach ($targets as [$f, $rel, $abs]) {
                if (in_array(basename($rel), $exists, true)) {
                    $old = (int) $sftp->filesize($abs) <= self::MAX_BACKUP_BYTES ? $sftp->get($abs) : null;
                    if (is_string($old) && ($b = $this->backup($sftp, $ctx, $projectId, $rel, $old)) !== null) {
                        $backups[] = $b;
                    }
                }
                if (!$sftp->put($abs, $f['tmp'], SFTP::SOURCE_LOCAL_FILE)) {
                    throw new RuntimeException("Could not upload '{$rel}' (permission denied?)." . ($done ? ' Uploaded before the error: ' . implode(', ', $done) : ''));
                }
                $done[] = $rel;
            }

            $this->audit($ctx, 'file_uploaded', 'Uploaded ' . (count($done) === 1 ? $done[0] : count($done) . ' files to ' . ($relDir ?: '/')),
                "Uploaded:\n- " . implode("\n- ", $done) . ($backups ? "\nReplaced files were backed up:\n- " . implode("\n- ", $backups) : ''));

            return ['uploaded' => $done, 'message' => 'Uploaded ' . count($done) . ' file' . (count($done) === 1 ? '' : 's') . '.'];
        });
    }

    /** @return array{path: string, message: string} */
    public function create(int $projectId, string $dir, string $name, string $kind): array
    {
        if (!in_array($kind, ['file', 'folder'], true)) {
            throw new InvalidArgumentException('Choose file or folder.');
        }
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($dir, $name, $kind): array {
            $relDir = self::normalize($dir);
            $absDir = $this->resolveExisting($sftp, $ctx['root'], $relDir);
            if (!$sftp->is_dir($absDir)) {
                throw new InvalidArgumentException("'" . ($relDir ?: '/') . "' is not a folder.");
            }
            $name = self::validName($name);
            $rel = ltrim($relDir . '/' . $name, '/');
            $abs = $absDir . '/' . $name;
            if ($sftp->file_exists($abs)) {
                throw new HttpException(409, "'{$rel}' already exists.");
            }
            $ok = $kind === 'folder' ? $sftp->mkdir($abs) : $sftp->put($abs, '');
            if (!$ok) {
                throw new RuntimeException("Could not create '{$rel}' (permission denied?).");
            }
            $this->audit($ctx, $kind === 'folder' ? 'folder_created' : 'file_created', ($kind === 'folder' ? 'Created folder ' : 'Created file ') . $rel, null);

            return ['path' => $rel, 'message' => ($kind === 'folder' ? 'Folder' : 'File') . " '{$name}' created."];
        });
    }

    /** Renames within the same folder. @return array{path: string, message: string} */
    public function rename(int $projectId, string $path, string $newName): array
    {
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($path, $newName): array {
            $rel = self::normalize($path);
            if ($rel === '') {
                throw new InvalidArgumentException("The project folder itself can't be renamed here.");
            }
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel, followFinalLink: false);
            $newName = self::validName($newName);
            $parent = dirname($rel) === '.' ? '' : dirname($rel);
            $newRel = ltrim($parent . '/' . $newName, '/');
            $newAbs = dirname($abs) . '/' . $newName;
            if ($newRel === $rel) {
                return ['path' => $rel, 'message' => 'Name unchanged.'];
            }
            if ($sftp->file_exists($newAbs)) {
                throw new HttpException(409, "'{$newRel}' already exists.");
            }
            if (!$sftp->rename($abs, $newAbs)) {
                throw new RuntimeException("Could not rename '{$rel}' (permission denied?).");
            }
            $this->audit($ctx, 'file_renamed', "Renamed {$rel} → {$newName}", null);

            return ['path' => $newRel, 'message' => "Renamed to '{$newName}'."];
        });
    }

    /**
     * Deletes a file (backed up first) or a folder with everything in it. Folders need
     * $confirm to equal the folder name, as typed by the user.
     *
     * @return array{message: string, backup: string|null}
     */
    public function delete(int $projectId, string $path, string $confirm): array
    {
        return $this->session($projectId, function (SFTP $sftp, array $ctx) use ($projectId, $path, $confirm): array {
            $rel = self::normalize($path);
            if ($rel === '') {
                throw new InvalidArgumentException("The project folder itself can't be deleted.");
            }
            $abs = $this->resolveExisting($sftp, $ctx['root'], $rel, followFinalLink: false);
            $stat = $sftp->lstat($abs);
            $isLink = is_array($stat) && (int) ($stat['type'] ?? 0) === NET_SFTP_TYPE_SYMLINK;
            $isDir = !$isLink && $sftp->is_dir($abs);

            if ($isDir) {
                if ($confirm !== basename($rel)) {
                    throw new InvalidArgumentException("To delete a folder and everything in it, type its name ('" . basename($rel) . "') to confirm.");
                }
                if (!$sftp->delete($abs, true)) {
                    throw new RuntimeException("Could not delete the folder '{$rel}' (permission denied?). Some files may already be gone.");
                }
                $this->audit($ctx, 'folder_deleted', "Deleted folder {$rel}", "Deleted the folder {$rel} and everything in it (folders are not backed up).");
                return ['message' => "Folder '" . basename($rel) . "' deleted.", 'backup' => null];
            }

            $backup = null;
            if (!$isLink && (int) $sftp->filesize($abs) <= self::MAX_BACKUP_BYTES) {
                $old = $sftp->get($abs);
                if (is_string($old)) {
                    $backup = $this->backup($sftp, $ctx, $projectId, $rel, $old);
                }
            }
            if (!$sftp->delete($abs, false)) {
                throw new RuntimeException("Could not delete '{$rel}' (permission denied?).");
            }
            $this->audit($ctx, 'file_deleted', "Deleted {$rel}", $backup ? "A copy was kept at {$backup}" : 'No backup (symlink or file over 20 MB).');

            return ['message' => "'" . basename($rel) . "' deleted." . ($backup ? ' A backup copy was kept.' : ''), 'backup' => $backup];
        });
    }

    // ------------------------------------------------------------------------------------

    /**
     * Normalises a browser-supplied path to a clean relative path ('' = project folder).
     * Never lets ".." climb above the project folder.
     */
    public static function normalize(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new InvalidArgumentException('Invalid path.');
        }
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if ($parts === []) {
                    throw new InvalidArgumentException('That path is outside the project folder.');
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        return implode('/', $parts);
    }

    public static function validName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255
            || preg_match('#[/\\\\\x00-\x1F]#', $name)) {
            throw new InvalidArgumentException("'{$name}' is not a valid name (no slashes, not empty, at most 255 characters).");
        }
        return $name;
    }

    public static function isInside(string $root, string $abs): bool
    {
        $root = rtrim($root, '/');
        return $abs === $root || str_starts_with($abs, ($root === '' ? '' : $root) . '/');
    }

    public static function looksBinary(string $content): bool
    {
        $sample = substr($content, 0, 8000);
        return str_contains($sample, "\0") || ($sample !== '' && !mb_check_encoding($sample, 'UTF-8') && !mb_check_encoding(substr($sample, 0, -3), 'UTF-8'));
    }

    /**
     * Resolves every symlink in an absolute path by asking the server (lstat + readlink per
     * part), like realpath(3). phpseclib's own realpath() only normalises the text, so it can't
     * be trusted to keep symlinks inside the project folder. Returns null if a part is missing
     * or links loop.
     */
    public static function resolveOnServer(SFTP $sftp, string $path): ?string
    {
        $todo = array_values(array_filter(explode('/', $path), static fn(string $p): bool => $p !== '' && $p !== '.'));
        $done = [];
        $hops = 0;
        while ($todo !== []) {
            $part = array_shift($todo);
            if ($part === '..') {
                array_pop($done);
                continue;
            }
            $candidate = '/' . implode('/', [...$done, $part]);
            $stat = $sftp->lstat($candidate);
            if (!is_array($stat)) {
                return null;
            }
            if ((int) ($stat['type'] ?? 0) !== NET_SFTP_TYPE_SYMLINK) {
                $done[] = $part;
                continue;
            }
            if (++$hops > 40) {
                return null;
            }
            $target = $sftp->readlink($candidate);
            if (!is_string($target) || $target === '') {
                return null;
            }
            $next = array_values(array_filter(explode('/', $target), static fn(string $p): bool => $p !== '' && $p !== '.'));
            if (str_starts_with($target, '/')) {
                $done = [];
            }
            $todo = [...$next, ...$todo];
        }

        return '/' . implode('/', $done);
    }

    /**
     * Absolute path of an existing item inside the project folder. Symlinks are resolved and
     * must still point inside it (unless $followFinalLink is false: rename/delete act on the
     * link itself, so only its parent folder is resolved).
     */
    private function resolveExisting(SFTP $sftp, string $root, string $rel, bool $followFinalLink = true): string
    {
        $abs = $rel === '' ? $root : $root . '/' . $rel;
        if (!$followFinalLink && $rel !== '') {
            $parent = self::resolveOnServer($sftp, dirname($abs));
            if ($parent === null || !self::isInside($root, $parent)) {
                throw new InvalidArgumentException('That path is outside the project folder.');
            }
            $abs = rtrim($parent, '/') . '/' . basename($rel);
            if (!is_array($sftp->lstat($abs))) {
                throw new InvalidArgumentException("'{$rel}' was not found. It may have been moved or deleted.");
            }
            return $abs;
        }
        if (!$sftp->file_exists($abs)) {
            throw new InvalidArgumentException("'" . ($rel ?: '/') . "' was not found. It may have been moved or deleted.");
        }
        $real = self::resolveOnServer($sftp, $abs);
        if ($real === null || !self::isInside($root, $real)) {
            throw new InvalidArgumentException("'{$rel}' points outside the project folder, so it can't be opened here.");
        }
        return $real;
    }

    /**
     * Copies the current content to ~/.sshhh-backups/<project id>/<path>.<timestamp> (outside
     * the web root) and keeps the newest KEEP_BACKUPS copies of that file. Returns the backup
     * path, or null if the copy could not be made (the change still goes ahead).
     *
     * @param array{home: string} $ctx
     */
    private function backup(SFTP $sftp, array $ctx, int $projectId, string $rel, string $content): ?string
    {
        if (strlen($content) > self::MAX_BACKUP_BYTES) {
            return null;
        }
        try {
            $dir = rtrim($ctx['home'], '/') . '/.sshhh-backups/' . $projectId . '/' . (dirname($rel) === '.' ? '' : dirname($rel));
            $dir = rtrim($dir, '/');
            if (!$sftp->is_dir($dir) && !$sftp->mkdir($dir, 0700, true)) {
                return null;
            }
            $name = basename($rel) . '.' . date('Ymd-His');
            if (!$sftp->put($dir . '/' . $name, $content)) {
                return null;
            }
            $sftp->chmod(0600, $dir . '/' . $name);

            // Keep only the newest copies of this file
            $prefix = basename($rel) . '.';
            $copies = array_values(array_filter(
                (array) $sftp->nlist($dir),
                static fn($n): bool => is_string($n) && str_starts_with($n, $prefix) && preg_match('/\.\d{8}-\d{6}$/', $n) === 1
            ));
            sort($copies);
            foreach (array_slice($copies, 0, max(0, count($copies) - self::KEEP_BACKUPS)) as $old) {
                $sftp->delete($dir . '/' . $old, false);
            }

            return '~/.sshhh-backups/' . $projectId . '/' . ltrim((dirname($rel) === '.' ? '' : dirname($rel)) . '/' . $name, '/');
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array{project: array<string, mixed>} $ctx */
    private function audit(array $ctx, string $type, string $title, ?string $detail): void
    {
        try {
            $p = $ctx['project'];
            $this->logger->log([
                'project_id'   => (int) $p['id'],
                'project_name' => (string) $p['name'],
                'category'     => 'audit',
                'event_type'   => $type,
                'status'       => 'success',
                'title'        => $title,
                'ssh_target'   => $p['ssh_username'] . '@' . $p['ssh_host'],
                'command_text' => 'File manager (SFTP)',
                'output_log'   => $detail,
            ]);
        } catch (Throwable) {
            // Logging must never undo a change that already happened
        }
    }

    private static function size(int $bytes): string
    {
        return $bytes < 1024 ? $bytes . ' B' : ($bytes < 1048576 ? round($bytes / 1024, 1) . ' KB' : round($bytes / 1048576, 1) . ' MB');
    }

    /**
     * @template T
     * @param callable(SFTP, array{project: array<string, mixed>, root: string, home: string}): T $fn
     * @return T
     */
    private function session(int $projectId, callable $fn): mixed
    {
        $conn = $this->runner->openSftp($projectId);
        try {
            return $fn($conn['sftp'], $conn);
        } finally {
            if ($conn['sftp']->isConnected()) {
                $conn['sftp']->disconnect();
            }
        }
    }
}
