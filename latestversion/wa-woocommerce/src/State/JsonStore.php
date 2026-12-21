<?php

declare(strict_types=1);

namespace App\State;

class JsonStore
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = $dir;
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    public function basePath(): string
    {
        return $this->dir;
    }

    public function get(string $key): ?array
    {
        $file = $this->file($key);
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    public function set(string $key, array $data): void
    {
        $tmp = $this->file($key) . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        rename($tmp, $this->file($key));
    }

    public function delete(string $key): void
    {
        $file = $this->file($key);
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * Every persisted conversation (files that carry a state + sender).
     * Dedup marks, prune markers and claim files are ignored.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allSessions(): array
    {
        $files = glob($this->dir . '/*.json');
        if ($files === false) {
            return [];
        }

        $sessions = [];
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (!is_array($data) || !isset($data['state'], $data['from'])) {
                continue;
            }
            if (!is_string($data['from']) || $data['from'] === '') {
                continue;
            }
            $sessions[] = $data;
        }

        return $sessions;
    }

    /**
     * Journaled messages waiting to be (re)processed. Entries are written by
     * Handler::onMessage before any work and removed only after the message
     * has been handled, so a crashed worker cannot lose a media message.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allInbox(): array
    {
        $files = glob($this->dir . '/*.json');
        if ($files === false) {
            return [];
        }

        $entries = [];
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (!is_array($data) || empty($data['__inbox'])) {
                continue;
            }
            if (!is_array($data['message'] ?? null)) {
                continue;
            }
            $entries[] = $data;
        }

        usort($entries, static fn (array $a, array $b) => (int) ($a['at'] ?? 0) <=> (int) ($b['at'] ?? 0));

        return $entries;
    }

    /**
     * Background ingestion jobs (queued by the webhook, drained by cron /tick).
     * Each carries its own self-contained snapshot so the sender's live
     * conversation can be freed immediately after handoff.
     *
     * @return array<int, array<string, mixed>>
     */
    public function allJobs(): array
    {
        $files = glob($this->dir . '/*.json');
        if ($files === false) {
            return [];
        }

        $jobs = [];
        foreach ($files as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (!is_array($data) || empty($data['__job'])) {
                continue;
            }
            if (!isset($data['ref'], $data['from'])) {
                continue;
            }
            $jobs[] = $data;
        }

        usort($jobs, static fn (array $a, array $b) => (int) ($a['created_at'] ?? 0) <=> (int) ($b['created_at'] ?? 0));

        return $jobs;
    }

    /**
     * Read-modify-write a key under an exclusive per-key mutex. Used for
     * appends (images/text) so two concurrent webhook deliveries cannot
     * overwrite each other's additions.
     *
     * @param callable(array): array $fn
     * @return array the value written back
     */
    public function mutate(string $key, callable $fn): array
    {
        $lock = $this->lock('mutate:' . $key);
        try {
            $current = $this->get($key) ?? [];
            $next = $fn($current);
            if (!is_array($next)) {
                throw new \RuntimeException('mutate callback must return an array');
            }
            $this->set($key, $next);

            return $next;
        } finally {
            if ($lock !== null) {
                $this->unlock($lock);
            }
        }
    }

    /**
     * Exclusive blocking lock on a logical key. Returns a handle for unlock(),
     * or null if the lock could not be opened.
     *
     * @return resource|null
     */
    public function lock(string $key)
    {
        $file = $this->dir . '/' . hash('sha256', 'lock:' . $key) . '.lock';
        $handle = @fopen($file, 'c');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /** @param resource|null $handle */
    public function unlock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Non-blocking "processing" claim with a TTL. Persisted (not in-memory),
     * so it works across PHP workers. Call releaseClaim() when finished; a
     * crashed worker's claim expires after $ttlSeconds.
     */
    public function claim(string $key, int $ttlSeconds = 300): bool
    {
        $file = $this->dir . '/' . hash('sha256', 'claim:' . $key) . '.claim';
        $handle = @fopen($file, 'c+');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);

            return false;
        }

        $raw = stream_get_contents($handle);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $at = is_array($data) ? (int) ($data['at'] ?? 0) : 0;
        if ($at > 0 && (time() - $at) < $ttlSeconds) {
            flock($handle, LOCK_UN);
            fclose($handle);

            return false;
        }

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode(['at' => time(), 'pid' => getmypid()]));
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        return true;
    }

    public function releaseClaim(string $key): void
    {
        $file = $this->dir . '/' . hash('sha256', 'claim:' . $key) . '.claim';
        if (is_file($file)) {
            @unlink($file);
        }
    }

    private function file(string $key): string
    {
        return $this->dir . '/' . hash('sha256', $key) . '.json';
    }

    /** Test helper: the on-disk path used for a key (for secret-leak assertions). */
    public function getFileNameForTests(string $key): string
    {
        return $this->file($key);
    }

    /**
     * Housekeeping: remove old webhook-dedup marks (48h) and long-dead session files (7d).
     * Conversation state files younger than 7 days are always preserved.
     */
    public function pruneOlderThan(int $maxAge): void
    {
        $files = glob($this->dir . '/*.json');
        if ($files === false) {
            return;
        }

        $now = time();
        foreach ($files as $file) {
            $mtime = @filemtime($file);
            if ($mtime === false || $now - $mtime <= $maxAge) {
                continue;
            }

            $age = $now - $mtime;
            $data = json_decode((string) @file_get_contents($file), true);

            if (is_array($data) && isset($data['status'], $data['at']) && !isset($data['state'])) {
                // webhook dedup mark
                if ($age > 48 * 3600) {
                    @unlink($file);
                }
                continue;
            }

            if ($age > 7 * 86400) {
                @unlink($file);
            }
        }
    }
}