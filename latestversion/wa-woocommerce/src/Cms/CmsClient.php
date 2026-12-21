<?php

declare(strict_types=1);

namespace App\Cms;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use Throwable;

class CmsClient
{
    private const MEDIA_CHUNK_BASE64_CHARS = 2097152;
    private const DEFAULT_MAX_RETRIES = 3;
    private const DEFAULT_BACKOFF_MS = 250;

    private Client $http;
    private string $url;
    private string $token;
    private int $chunkSize;
    private int $maxRetries;
    private int $backoffMs;

    public function __construct(
        string $url,
        string $token,
        int $chunkSize = self::MEDIA_CHUNK_BASE64_CHARS,
        int $maxRetries = self::DEFAULT_MAX_RETRIES,
        int $backoffMs = self::DEFAULT_BACKOFF_MS,
        ?Client $http = null
    ) {
        $this->url = rtrim($url, '/');
        $this->token = $token;
        $this->chunkSize = max(4, $chunkSize - ($chunkSize % 4));
        $this->maxRetries = max(0, $maxRetries);
        $this->backoffMs = max(0, $backoffMs);
        $this->http = $http ?? new Client(['timeout' => 60, 'connect_timeout' => 15]);
    }

    /** @return array{ok: bool, ref?: string, error?: string} */
    public function intake(array $payload): array
    {
        return $this->post('/wp-json/wa-cms/v1/intake', $payload);
    }

    /**
     * @return array{ok: bool, published?: bool, already_published?: bool, direct_publish?: bool, status?: string, error?: string, product_id?: int, permalink?: string}
     */
    public function finalize(string $ref): array
    {
        return $this->post('/wp-json/wa-cms/v1/intake/' . rawurlencode($ref) . '/finalize', ['ref' => $ref]);
    }

    /** @return array{ok: bool, error?: string, checksum?: string, chunks?: int, duplicate?: bool} */
    public function media(string $ref, array $payload): array
    {
        $base64 = preg_replace('/\s+/', '', (string) ($payload['base64'] ?? '')) ?? '';
        $checksum = (string) ($payload['checksum'] ?? hash('sha256', $base64));
        $payload['checksum'] = $checksum;

        if (strlen($base64) <= $this->chunkSize) {
            $payload['base64'] = $base64;

            return $this->post('/wp-json/wa-cms/v1/intake/' . rawurlencode($ref) . '/media', $payload);
        }

        $chunks = self::splitBase64($base64, $this->chunkSize);
        $uploadId = hash('sha256', implode('|', [
            $ref,
            (string) ($payload['type'] ?? 'image'),
            (string) ($payload['name'] ?? 'media'),
            (string) ($payload['mime'] ?? ''),
            (string) strlen($base64),
            (string) count($chunks),
            $checksum,
        ]));
        $common = [
            'type' => (string) ($payload['type'] ?? 'image'),
            'name' => (string) ($payload['name'] ?? 'media'),
            'mime' => (string) ($payload['mime'] ?? ''),
            'sort_order' => $payload['sort_order'] ?? 0,
            'is_primary' => $payload['is_primary'] ?? false,
            'include_in_product' => $payload['include_in_product'] ?? true,
            'checksum' => $checksum,
        ];
        if (!empty($payload['attachment_id'])) {
            $common['attachment_id'] = (int) $payload['attachment_id'];
        }
        $chunkTotal = count($chunks);
        foreach ($chunks as $index => $chunk) {
            $result = $this->post('/wp-json/wa-cms/v1/intake/' . rawurlencode($ref) . '/media-chunk', $common + [
                'upload_id' => $uploadId,
                'chunk_index' => $index,
                'chunk_total' => $chunkTotal,
                'chunk_checksum' => hash('sha256', $chunk),
                'base64' => $chunk,
            ]);
            if (($result['ok'] ?? false) !== true) {
                return $result;
            }
        }

        return ['ok' => true, 'checksum' => $checksum, 'chunks' => $chunkTotal];
    }

    /**
     * Transfer multiple single-shot media items concurrently using a bounded pool.
     * Oversized items requiring chunking fall back to sequential chunk upload with retries.
     *
     * @param array<int|string, array<string, mixed>> $entries
     * @return array<int|string, array{ok: bool, error?: string, checksum?: string, duplicate?: bool}>
     */
    public function mediaBatch(string $ref, array $entries, int $concurrency = 3): array
    {
        if ($this->url === '' || $this->token === '') {
            $failed = [];
            foreach ($entries as $key => $_) {
                $failed[$key] = ['ok' => false, 'error' => 'CMS not configured'];
            }
            return $failed;
        }

        $concurrency = max(1, min(8, $concurrency));
        $results = [];
        $small = [];
        $large = [];

        foreach ($entries as $key => $entry) {
            $base64 = preg_replace('/\s+/', '', (string) ($entry['base64'] ?? '')) ?? '';
            $entry['base64'] = $base64;
            $entry['checksum'] = (string) ($entry['checksum'] ?? hash('sha256', $base64));
            if (strlen($base64) <= $this->chunkSize) {
                $small[$key] = $entry;
            } else {
                $large[$key] = $entry;
            }
        }

        if ($small !== []) {
            $endpoint = $this->url . '/wp-json/wa-cms/v1/intake/' . rawurlencode($ref) . '/media';
            $keys = array_keys($small);
            $requests = function () use ($small, $keys, $endpoint) {
                foreach ($keys as $key) {
                    yield $key => new Request(
                        'POST',
                        $endpoint,
                        [
                            'X-WA-CMS-TOKEN' => $this->token,
                            'Content-Type' => 'application/json',
                        ],
                        json_encode($small[$key]) ?: '{}'
                    );
                }
            };

            $pool = new Pool($this->http, $requests(), [
                'concurrency' => $concurrency,
                'fulfilled' => function ($response, $key) use (&$results, $small): void {
                    $body = json_decode((string) $response->getBody(), true);
                    $results[$key] = is_array($body)
                        ? ($body + ['checksum' => $small[$key]['checksum']])
                        : ['ok' => false, 'error' => 'invalid CMS response'];
                },
                'rejected' => function ($reason, $key) use (&$results, $ref, $small): void {
                    // Retry individual failed item with backoff so one transient error never sinks the batch.
                    $results[$key] = $this->media($ref, $small[$key]);
                },
            ]);
            $pool->promise()->wait();
        }

        foreach ($large as $key => $entry) {
            $results[$key] = $this->media($ref, $entry);
        }

        return $results;
    }

    /** @return array<int, string> */
    public static function splitBase64(string $base64, int $size = self::MEDIA_CHUNK_BASE64_CHARS): array
    {
        $base64 = preg_replace('/\s+/', '', $base64) ?? '';
        if ($base64 === '') {
            return [];
        }

        $size = max(4, $size);
        $size -= $size % 4;
        $chunks = [];
        for ($offset = 0; $offset < strlen($base64); $offset += $size) {
            $chunks[] = substr($base64, $offset, $size);
        }

        return $chunks;
    }

    /** @param array<string, mixed> $payload */
    private function post(string $path, array $payload): array
    {
        if ($this->url === '' || $this->token === '') {
            return ['ok' => false, 'error' => 'CMS not configured'];
        }

        $attempt = 0;
        $lastError = 'request failed';

        while ($attempt <= $this->maxRetries) {
            try {
                $response = $this->http->post($this->url . $path, [
                    'headers' => ['X-WA-CMS-TOKEN' => $this->token],
                    'json' => $payload,
                ]);
                $status = $response->getStatusCode();
                $body = json_decode((string) $response->getBody(), true);

                if (in_array($status, [429, 500, 502, 503, 504], true) && $attempt < $this->maxRetries) {
                    $lastError = 'HTTP ' . $status;
                    $this->sleepBackoff($attempt);
                    $attempt++;
                    continue;
                }

                return is_array($body) ? $body : ['ok' => false, 'error' => 'invalid CMS response'];
            } catch (ConnectException $e) {
                $lastError = $e->getMessage();
                if ($attempt >= $this->maxRetries) {
                    break;
                }
                $this->sleepBackoff($attempt);
                $attempt++;
            } catch (RequestException $e) {
                $lastError = $e->getMessage();
                $status = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;
                $retryable = $status === 0 || in_array($status, [429, 500, 502, 503, 504], true);
                if (!$retryable || $attempt >= $this->maxRetries) {
                    break;
                }
                $this->sleepBackoff($attempt);
                $attempt++;
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => $e->getMessage()];
            }
        }

        return ['ok' => false, 'error' => $lastError];
    }

    private function sleepBackoff(int $attempt): void
    {
        if ($this->backoffMs <= 0) {
            return;
        }
        $delayMs = $this->backoffMs * (2 ** $attempt);
        usleep(min($delayMs, 5000) * 1000);
    }
}
