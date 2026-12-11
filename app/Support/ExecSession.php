<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Mailbox between a running interactive command (one long streaming request) and the browser
 * that started it. The browser posts replies / Ctrl+C / Stop through a second request; the
 * running command picks them up a few times per second. Typed text is never logged.
 */
final class ExecSession
{
    private const TTL = 86400;

    /** Starts a session for the signed-in user and returns its id. */
    public static function start(int $projectId, int $userId): string
    {
        $id = Str::random(32);
        Cache::put(self::key($id, 'meta'), ['project_id' => $projectId, 'user_id' => $userId, 'open' => true], self::TTL);
        Cache::put(self::key($id, 'n'), 0, self::TTL);

        return $id;
    }

    /** Whether $userId started this session and it is still running. */
    public static function ownedBy(string $id, int $userId): bool
    {
        $meta = self::valid($id) ? Cache::get(self::key($id, 'meta')) : null;

        return is_array($meta) && ($meta['open'] ?? false) && (int) $meta['user_id'] === $userId;
    }

    /** @param array{action: string, text?: string} $message */
    public static function push(string $id, array $message): void
    {
        $n = (int) Cache::increment(self::key($id, 'n'));
        Cache::put(self::key($id, 'msg:'.$n), $message, self::TTL);
    }

    /**
     * Messages sent since $cursor (which is advanced).
     *
     * @return list<array{action: string, text?: string}>
     */
    public static function take(string $id, int &$cursor): array
    {
        $n = (int) Cache::get(self::key($id, 'n'), 0);
        $out = [];
        while ($cursor < $n) {
            $cursor++;
            $msg = Cache::pull(self::key($id, 'msg:'.$cursor));
            if (is_array($msg)) {
                $out[] = $msg;
            }
        }

        return $out;
    }

    public static function finish(string $id): void
    {
        $n = (int) Cache::get(self::key($id, 'n'), 0);
        for ($i = 1; $i <= $n; $i++) {
            Cache::forget(self::key($id, 'msg:'.$i));
        }
        Cache::forget(self::key($id, 'n'));
        Cache::forget(self::key($id, 'meta'));
    }

    public static function valid(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9]{32}$/', $id) === 1;
    }

    private static function key(string $id, string $part): string
    {
        return 'exec-session:'.$id.':'.$part;
    }
}
