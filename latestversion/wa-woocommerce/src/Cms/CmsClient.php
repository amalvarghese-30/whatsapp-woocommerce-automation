<?php

declare(strict_types=1);

namespace App\Cms;

use GuzzleHttp\Client;
use Throwable;

class CmsClient
{
    private const MEDIA_CHUNK_BASE64_CHARS = 1048576;

    private Client $http;
    private string $url;
    private string $token;

    public function __construct(string $url, string $token)
    {
        $this->url = rtrim($url, '/');
        $this->token = $token;
        $this->http = new Client(['timeout' => 60, 'connect_timeout' => 15]);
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

    /** @return array{ok: bool, error?: string} */
    public function media(string $ref, array $payload): array
    {
        $base64 = preg_replace('/\s+/', '', (string) ($payload['base64'] ?? '')) ?? '';
        if (strlen($base64) <= self::MEDIA_CHUNK_BASE64_CHARS) {
            $payload['base64'] = $base64;

            return $this->post('/wp-json/wa-cms/v1/intake/' . rawurlencode($ref) . '/media', $payload);
        }

        $chunks = self::splitBase64($base64);
        $uploadId = hash('sha256', implode('|', [
            $ref,
            (string) ($payload['type'] ?? 'image'),
            (string) ($payload['name'] ?? 'media'),
            (string) ($payload['mime'] ?? ''),
            (string) strlen($base64),
            (string) count($chunks),
        ]));
        $common = [
            'type' => (string) ($payload['type'] ?? 'image'),
            'name' => (string) ($payload['name'] ?? 'media'),
            'mime' => (string) ($payload['mime'] ?? ''),
            'sort_order' => $payload['sort_order'] ?? 0,
            'is_primary' => $payload['is_primary'] ?? false,
            'include_in_product' => $payload['include_in_product'] ?? true,
        ];
        foreach ($chunks as $index => $chunk) {
            $result = $this->post('/wp-json/wa-cms/v1/intake/' . rawurlencode($ref) . '/media-chunk', $common + [
                'upload_id' => $uploadId,
                'chunk_index' => $index,
                'chunk_total' => count($chunks),
                'base64' => $chunk,
            ]);
            if (($result['ok'] ?? false) !== true) {
                return $result;
            }
        }

        return ['ok' => true];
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

        try {
            $response = $this->http->post($this->url . $path, [
                'headers' => ['X-WA-CMS-TOKEN' => $this->token],
                'json' => $payload,
            ]);
            $body = json_decode((string) $response->getBody(), true);

            return is_array($body) ? $body : ['ok' => false, 'error' => 'invalid CMS response'];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
