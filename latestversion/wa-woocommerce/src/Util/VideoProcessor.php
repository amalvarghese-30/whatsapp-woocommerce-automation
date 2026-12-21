<?php

declare(strict_types=1);

namespace App\Util;

/**
 * Turns a video into still frames for the vision model.
 *
 * The frames are an internal detail of analysis only: a WooCommerce product
 * image must be an image, so a video never becomes gallery media. This class
 * keeps that boundary in one place.
 *
 * Requires ffmpeg on the host. When it is missing, available() reports false
 * and the handler tells the operator to send photos instead of failing.
 */
class VideoProcessor
{
    /** Where ffmpeg usually lives when the web server has a minimal PATH. */
    private const BINARIES = [
        '/opt/homebrew/bin/ffmpeg',
        '/usr/local/bin/ffmpeg',
        '/usr/bin/ffmpeg',
        '/bin/ffmpeg',
    ];

    private string $binary;
    private string $probe;
    private int $maxFrames;
    private int $maxDimension;

    /** @var array<string, bool> */
    private array $checked = [];
    private bool $resolved = false;
    private string $lastError = '';

    public function __construct(string $binary = 'ffmpeg', int $maxFrames = 3, int $maxDimension = 1024)
    {
        $this->binary = $binary !== '' ? $binary : 'ffmpeg';
        $this->probe = $this->probeFor($this->binary);
        $this->maxFrames = max(1, $maxFrames);
        $this->maxDimension = max(320, $maxDimension);
    }

    /** True when the host can actually extract frames. */
    public function available(): bool
    {
        $this->resolve();

        return $this->canRun($this->binary);
    }

    /**
     * Non-secret capability flags for the /health endpoint.
     *
     * @return array<string, bool|string>
     */
    public function diagnostics(): array
    {
        $this->resolve();

        return [
            'ffmpeg' => $this->canRun($this->binary),
            'ffprobe' => $this->canRun($this->probe),
            'binary' => basename($this->binary),
            'proc_open' => function_exists('proc_open'),
            'exec' => function_exists('exec'),
            'shell_exec' => function_exists('shell_exec'),
            'gd' => extension_loaded('gd'),
            'fileinfo' => extension_loaded('fileinfo'),
            'os' => PHP_OS_FAMILY,
        ];
    }

    /**
     * Extract up to maxFrames representative stills.
     *
     * @return array<int, array{name: string, mime: string, base64: string}>
     * @throws \RuntimeException when ffmpeg is missing or yields no frame
     */
    public function extract(string $bytes, string $mime, string $name): array
    {
        if ($bytes === '') {
            throw new \RuntimeException('The video was empty.');
        }
        if (!$this->available()) {
            throw new \RuntimeException($this->unavailableReason());
        }

        $dir = $this->tempDir();
        $input = $dir . '/input.' . $this->extension($mime);

        try {
            if (@file_put_contents($input, $bytes) === false) {
                throw new \RuntimeException('Could not stage the video for processing.');
            }

            $duration = $this->duration($input);
            $frames = $duration !== null && $duration > 0.4
                ? $this->seekFrames($input, $dir, $duration)
                : [];

            if ($frames === []) {
                // Unknown duration, or seeks landed on nothing usable: let
                // ffmpeg pick representative frames from the whole stream.
                $frames = $this->thumbnailFrames($input, $dir);
            }

            $frames = $this->dedupe($frames);
            if ($frames === []) {
                throw new \RuntimeException('No frame could be read from the video.' . $this->errorTail());
            }

            $out = [];
            foreach (array_slice($frames, 0, $this->maxFrames) as $i => $frame) {
                $out[] = [
                    'name' => $this->frameName($name, $i + 1),
                    'mime' => 'image/jpeg',
                    'base64' => $frame,
                ];
            }

            return $out;
        } finally {
            $this->removeDir($dir);
        }
    }

    /**
     * @return array<int, string> base64 JPEG payloads
     */
    private function seekFrames(string $input, string $dir, float $duration): array
    {
        $percentages = $this->maxFrames >= 3
            ? [0.15, 0.5, 0.85]
            : ($this->maxFrames === 2 ? [0.25, 0.75] : [0.5]);
        $percentages = array_slice($percentages, 0, $this->maxFrames);

        $frames = [];
        foreach ($percentages as $i => $pct) {
            $at = max(0.0, min($duration - 0.1, $duration * $pct));
            $file = $dir . '/seek-' . $i . '.jpg';
            $this->run([
                $this->binary,
                '-hide_banner', '-loglevel', 'error',
                '-ss', number_format($at, 3, '.', ''),
                '-threads', '1',
                '-i', $input,
                '-an',
                '-threads', '1',
                '-frames:v', '1',
                '-vf', 'scale=min(' . $this->maxDimension . '\,iw):-2',
                '-q:v', '4',
                '-y', $file,
            ]);
            $frame = $this->read($file);
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /**
     * @return array<int, string> base64 JPEG payloads
     */
    private function thumbnailFrames(string $input, string $dir): array
    {
        $pattern = $dir . '/thumb-%d.jpg';
        $this->run([
            $this->binary,
            '-hide_banner', '-loglevel', 'error',
            '-threads', '1',
            '-i', $input,
            '-an',
            '-threads', '1',
            '-vf', 'thumbnail=30,scale=min(' . $this->maxDimension . '\,iw):-2',
            '-frames:v', (string) $this->maxFrames,
            '-q:v', '4',
            '-y', $pattern,
        ]);

        $frames = [];
        for ($i = 1; $i <= $this->maxFrames; $i++) {
            $frame = $this->read($dir . '/thumb-' . $i . '.jpg');
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /** Container duration in seconds, or null when nothing can say. */
    private function duration(string $input): ?float
    {
        if ($this->canRun($this->probe)) {
            $output = $this->run([
                $this->probe,
                '-v', 'error',
                '-show_entries', 'format=duration',
                '-of', 'default=nw=1:nk=1',
                $input,
            ]);

            $value = trim($output);
            if ($value !== '' && is_numeric($value)) {
                return (float) $value;
            }
        }

        // ffprobe is optional: ffmpeg itself prints the duration on stderr
        // while complaining that no output file was given.
        $this->run([$this->binary, '-hide_banner', '-i', $input]);
        if (preg_match('/Duration:\s*(\d+):(\d{2}):(\d{2}(?:\.\d+)?)/', $this->lastError, $match) === 1) {
            $seconds = ((int) $match[1]) * 3600 + ((int) $match[2]) * 60 + (float) $match[3];
            if ($seconds > 0) {
                return $seconds;
            }
        }

        return null;
    }

    private function read(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $bytes = @file_get_contents($file);
        if ($bytes === false || strlen($bytes) < 512) {
            return null;
        }

        return base64_encode($bytes);
    }

    /**
     * @param array<int, string> $frames
     * @return array<int, string>
     */
    private function dedupe(array $frames): array
    {
        $seen = [];
        $out = [];
        foreach ($frames as $frame) {
            $hash = hash('sha256', $frame);
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;
            $out[] = $frame;
        }

        return $out;
    }

    /**
     * Run a command without a shell and without letting it hang the worker.
     *
     * @param array<int, string> $command
     */
    private function run(array $command): string
    {
        $this->lastError = '';

        if (function_exists('proc_open')) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];

            $process = @proc_open($command, $descriptors, $pipes);
            if (is_resource($process)) {
                fclose($pipes[0]);
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);

                $stdout = '';
                $stderr = '';
                $deadline = microtime(true) + 25.0;

                while (true) {
                    $stdout .= (string) stream_get_contents($pipes[1]);
                    // Drain stderr so a chatty ffmpeg cannot fill the pipe and
                    // block, but keep it: it says why a decode failed.
                    $stderr .= (string) stream_get_contents($pipes[2]);

                    $status = proc_get_status($process);
                    if (!$status['running']) {
                        break;
                    }
                    if (microtime(true) > $deadline) {
                        proc_terminate($process, 9);
                        $stderr .= ' (killed after 25s timeout)';
                        break;
                    }
                    usleep(20_000);
                }

                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                $this->lastError = $stderr;

                return $stdout;
            }
        }

        return $this->runViaShell($command);
    }

    /**
     * @param array<int, string> $command
     */
    private function runViaShell(array $command): string
    {
        if (!function_exists('escapeshellarg')) {
            return '';
        }

        $line = implode(' ', array_map('escapeshellarg', $command));
        $timeout = $this->timeoutBinary();
        if ($timeout !== null) {
            $line = escapeshellarg($timeout) . ' 25 ' . $line;
        }
        $line .= ' 2>/dev/null';

        if (function_exists('exec')) {
            $output = [];
            $status = 0;
            @exec($line, $output, $status);

            return implode("\n", $output);
        }

        if (function_exists('shell_exec')) {
            return (string) @shell_exec($line);
        }

        return '';
    }

    private function canRun(string $binary): bool
    {
        if (array_key_exists($binary, $this->checked)) {
            return $this->checked[$binary];
        }
        if (!$this->canShellOut()) {
            return $this->checked[$binary] = false;
        }

        $output = $this->run([$binary, '-version']);

        return $this->checked[$binary] = stripos($output, 'ffmpeg version') !== false
            || stripos($output, 'ffprobe version') !== false;
    }

    private function canShellOut(): bool
    {
        return function_exists('proc_open')
            || function_exists('exec')
            || function_exists('shell_exec');
    }

    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }
        $this->resolved = true;

        if ($this->canRun($this->binary)) {
            return;
        }
        if (str_contains($this->binary, '/') || str_contains($this->binary, '\\')) {
            return;
        }

        $candidates = array_merge([dirname(__DIR__, 2) . '/bin/ffmpeg'], self::BINARIES);
        foreach (array_unique($candidates) as $candidate) {
            if ($this->canRun($candidate)) {
                $this->binary = $candidate;
                $this->probe = $this->probeFor($candidate);

                return;
            }
        }
    }

    private function probeFor(string $binary): string
    {
        // Keep a custom path working: /opt/bin/ffmpeg -> /opt/bin/ffprobe.
        return str_ends_with($binary, 'ffmpeg')
            ? substr($binary, 0, -6) . 'ffprobe'
            : 'ffprobe';
    }

    private function timeoutBinary(): ?string
    {
        foreach (['/usr/bin/timeout', '/bin/timeout'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function unavailableReason(): string
    {
        if (!$this->canShellOut()) {
            return 'ffmpeg is unavailable: proc_open, exec and shell_exec are all disabled.';
        }

        return 'ffmpeg is not installed or cannot be executed on this host.';
    }

    /** The tail of the most recent ffmpeg stderr, for the log line. */
    private function errorTail(): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $this->lastError));
        if ($text === '') {
            return '';
        }

        return ' ffmpeg: ' . substr($text, -400);
    }

    private function tempDir(): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/') . '/wa-video-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create a workspace for the video.');
        }

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }

    private function extension(string $mime): string
    {
        return match (strtolower($mime)) {
            'video/3gpp', 'video/3gp' => '3gp',
            'video/quicktime' => 'mov',
            default => 'mp4',
        };
    }

    private function frameName(string $name, int $index): string
    {
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^a-zA-Z0-9\-_]/', '-', $base), '-');

        return ($base !== '' ? $base : 'video') . '-frame-' . $index . '.jpg';
    }
}
