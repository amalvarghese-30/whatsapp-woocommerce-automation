<?php

declare(strict_types=1);

namespace App\Support;

final class Logger
{
    /** @var array<int, string> */
    private static array $secrets = [];

    private string $dir;
    private bool $enabled;
    private int $retentionDays;

    public function __construct(string $dir, bool $enabled = true, int $retentionDays = 30)
    {
        $this->dir = rtrim($dir, '/');
        $this->enabled = $enabled;
        $this->retentionDays = max(0, $retentionDays);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $this->prune();
    }

    /** Register secret values that must never appear in logs. */
    public static function registerSecrets(array $secrets): void
    {
        foreach ($secrets as $secret) {
            if (is_string($secret) && strlen($secret) >= 8) {
                self::$secrets[] = $secret;
            }
        }
    }

    public function log(string $level, string $event, array $context = []): void
    {
        if (!$this->enabled) {
            return;
        }

        $entry = [
            'ts' => date(DATE_ATOM),
            'level' => $level,
            'event' => $event,
            'context' => $this->redact($context),
        ];

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false) {
            $line = json_encode(['ts' => date(DATE_ATOM), 'level' => $level, 'event' => $event, 'context' => ['redact_error' => true]]);
        }

        $written = @file_put_contents(
            $this->dir . '/app-' . date('Ymd') . '.log',
            $line . PHP_EOL,
            LOCK_EX | FILE_APPEND
        );

        if ($written === false) {
            // Never let a broken log directory fail silently: surface it once
            // per request in the PHP error log, then carry on serving WhatsApp.
            static $warned = false;
            if (!$warned) {
                $warned = true;
                error_log('WA logger: cannot write to ' . $this->dir);
            }
        }
    }

    /** Delete daily files older than the retention window, at most once a day. */
    private function prune(): void
    {
        if (!$this->enabled || $this->retentionDays <= 0 || !is_dir($this->dir)) {
            return;
        }

        $marker = $this->dir . '/.last-prune';
        $last = @filemtime($marker);
        if ($last !== false && $last > time() - 86400) {
            return;
        }

        @touch($marker);

        $cutoff = strtotime('-' . $this->retentionDays . ' days') ?: time();
        foreach (glob($this->dir . '/app-*.log') ?: [] as $file) {
            if (!preg_match('/app-(\d{8})\.log$/', basename($file), $m)) {
                continue;
            }
            $stamp = strtotime($m[1] . ' 00:00:00');
            if ($stamp !== false && $stamp < $cutoff) {
                @unlink($file);
            }
        }
    }

    public function info(string $event, array $context = []): void
    {
        $this->log('info', $event, $context);
    }

    public function warn(string $event, array $context = []): void
    {
        $this->log('warn', $event, $context);
    }

    public function error(string $event, array $context = []): void
    {
        $this->log('error', $event, $context);
    }

    /** One-way hash for correlating a sender across log lines without storing the raw number. */
    public static function correlationId(string $sender): string
    {
        return substr(hash('sha256', $sender), 0, 12);
    }

    private function redact(array $context): array
    {
        $redactedKeys = ['token', 'secret', 'password', 'authorization', 'app_password', 'access_token', 'api_key', 'key'];

        $walk = function (array $data) use (&$walk, $redactedKeys) {
            $out = [];
            foreach ($data as $k => $v) {
                if (is_string($k)) {
                    $lower = strtolower($k);
                    foreach ($redactedKeys as $bad) {
                        if (str_contains($lower, $bad)) {
                            $v = '[redacted]';
                            break;
                        }
                    }
                }
                if (is_array($v)) {
                    $v = $walk($v);
                } elseif (is_string($v)) {
                    $v = $this->scrub($v);
                }
                $out[$k] = $v;
            }

            return $out;
        };

        return $walk($context);
    }

    private function scrub(string $value): string
    {
        foreach (self::$secrets as $secret) {
            if (str_contains($value, $secret)) {
                $value = str_replace($secret, '[redacted]', $value);
            }
        }

        // Redact bearer tokens / app passwords that follow common patterns.
        $value = (string) preg_replace('/\bEAA[a-zA-Z0-9]{10,}\b/', '[redacted]', $value);
        $value = (string) preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $value);

        return $value;
    }
}
