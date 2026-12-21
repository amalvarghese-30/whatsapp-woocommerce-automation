<?php

declare(strict_types=1);

namespace App\WhatsApp;

use App\Support\CurlResolver;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\GuzzleException;

/**
 * WhatsApp Cloud API client (send text / buttons / list, download media).
 * Sends are retried once with backoff on rate limits and 5xx responses.
 */
class Client
{
    private HttpClient $http;
    private string $accessToken;
    private string $phoneNumberId;
    private string $apiUrl;
    private bool $directDns = false;

    public function __construct(string $accessToken, string $phoneNumberId, string $apiUrl = 'https://graph.facebook.com/v21.0')
    {
        $this->accessToken = $accessToken;
        $this->phoneNumberId = $phoneNumberId;
        $this->apiUrl = rtrim($apiUrl, '/');
        $this->http = new HttpClient(['timeout' => 45, 'connect_timeout' => 15]);
    }

    public function apiUrl(): string
    {
        return $this->apiUrl;
    }

    public function accessToken(): string
    {
        return $this->accessToken;
    }

    public function phoneNumberId(): string
    {
        return $this->phoneNumberId;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function options(string $url, array $options): array
    {
        if (!$this->directDns) {
            return $options;
        }
        $dns = CurlResolver::options($url);
        if ($dns === []) {
            return $options;
        }
        $options['curl'] = ($options['curl'] ?? []) + $dns['curl'];

        return $options;
    }

    /** @param array<string, mixed> $payload */
    protected function post(array $payload): array
    {
        $payload = array_filter($payload, static fn ($v) => $v !== null);
        $url = $this->apiUrl . '/' . $this->phoneNumberId . '/messages';

        $attempts = 2;
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $res = $this->http->post($url, $this->options($url, [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->accessToken,
                        'Content-Type' => 'application/json',
                    ],
                    'json' => $payload,
                    'http_errors' => false,
                ]));
            } catch (GuzzleException $e) {
                $lastError = $e->getMessage();
                if (!$this->directDns && CurlResolver::isThreadFailure($e) && $attempt < $attempts) {
                    $this->directDns = true;
                    continue;
                }
                if ($attempt < $attempts) {
                    usleep(500000);
                    continue;
                }
                break;
            }

            $status = $res->getStatusCode();
            if ($status < 300) {
                $decoded = json_decode((string) $res->getBody(), true);

                return is_array($decoded) ? $decoded : [];
            }

            $body = json_decode((string) $res->getBody(), true) ?: [];
            $lastError = (string) ($body['error']['message'] ?? 'HTTP ' . $status);

            $retryable = $status === 429 || $status >= 500;
            if ($retryable && $attempt < $attempts) {
                usleep(700000);
                continue;
            }

            throw new \RuntimeException('WhatsApp send failed: ' . $lastError);
        }

        throw new \RuntimeException('WhatsApp send failed: ' . ($lastError ?? 'unknown error'));
    }

    public function sendText(string $to, string $text): array
    {
        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => $text, 'preview_url' => false],
        ]);
    }

    /**
     * Up to 3 reply buttons.
     *
     * @param array<int, array{id: string, title: string}> $buttons explicit ids so previews can carry version tokens
     */
    public function sendButtons(string $to, string $body, array $buttons, ?string $header = null): array
    {
        if (count($buttons) > 3) {
            throw new \InvalidArgumentException('WhatsApp interactive buttons support a maximum of 3.');
        }

        $rows = [];
        foreach ($buttons as $button) {
            $rows[] = [
                'type' => 'reply',
                'reply' => ['id' => $button['id'], 'title' => $button['title']],
            ];
        }

        $interactive = [
            'type' => 'button',
            'body' => ['text' => $body],
            'action' => ['buttons' => $rows],
        ];
        if ($header !== null && $header !== '') {
            $interactive = ['header' => ['type' => 'text', 'text' => $header]] + $interactive;
        }

        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => $interactive,
        ]);
    }

    /**
     * List message — supports up to 10 rows, used for preview actions and category picks.
     *
     * @param array<int, array{id: string, title: string}> $rows
     */
    public function sendList(string $to, string $body, string $buttonText, array $rows, string $sectionTitle = 'Actions'): array
    {
        $listRows = [];
        foreach (array_slice($rows, 0, 10) as $row) {
            $listRows[] = [
                'id' => (string) $row['id'],
                'title' => mb_substr((string) $row['title'], 0, 24),
            ];
        }

        $body = mb_substr($body, 0, 1024);

        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => mb_substr($buttonText, 0, 20),
                    'sections' => [
                        ['title' => mb_substr($sectionTitle, 0, 24), 'rows' => $listRows],
                    ],
                ],
            ],
        ]);
    }

    /**
     * Call-to-action URL button — one button that opens a page outside WhatsApp.
     * Used for the hosted category picker, which needs a search field that a
     * chat message cannot render.
     */
    public function sendCtaUrl(string $to, string $body, string $buttonText, string $url): array
    {
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException('CTA URL must be an absolute http(s) URL.');
        }

        return $this->post([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'interactive',
            'interactive' => [
                'type' => 'cta_url',
                'body' => ['text' => $body],
                'action' => [
                    'name' => 'cta_url',
                    'parameters' => [
                        'display_text' => mb_substr($buttonText, 0, 20),
                        'url' => $url,
                    ],
                ],
            ],
        ]);
    }

    public function downloadMedia(string $mediaId): string
    {
        $attempts = 3;
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $url = $this->getMediaUrl($mediaId);
                if ($url === null || $url === '') {
                    throw new \RuntimeException('Media URL not found for id ' . $mediaId);
                }

                // Media bytes are much larger than an API call and the CDN can
                // be slow; give the body download its own generous timeout.
                $res = $this->http->get($url, $this->options($url, [
                    'headers' => ['Authorization' => 'Bearer ' . $this->accessToken],
                    'timeout' => 120,
                    'connect_timeout' => 15,
                ]));

                return $res->getBody()->getContents();
            } catch (GuzzleException | \RuntimeException $e) {
                $lastError = $e;
                if (!$this->directDns && CurlResolver::isThreadFailure($e) && $attempt < $attempts) {
                    $this->directDns = true;
                    continue;
                }
                $status = $this->statusOf($e);
                if (in_array($status, [400, 401, 403, 404, 415], true)) {
                    break; // expired/unauthorized media id: retrying cannot help
                }
                if ($attempt < $attempts) {
                    usleep(300000 * $attempt);
                }
            }
        }

        throw new \RuntimeException('media download failed: ' . ($lastError?->getMessage() ?? 'unknown'));
    }

    public function getMediaUrl(string $mediaId): ?string
    {
        $attempts = 3;
        $lastError = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $url = $this->apiUrl . '/' . $mediaId;
            try {
                $res = $this->http->get($url, $this->options($url, [
                    'headers' => ['Authorization' => 'Bearer ' . $this->accessToken],
                ]));

                $data = json_decode((string) $res->getBody(), true);
                if (is_array($data) && isset($data['url'])) {
                    return (string) $data['url'];
                }

                return null;
            } catch (GuzzleException $e) {
                $lastError = $e;
                if (!$this->directDns && CurlResolver::isThreadFailure($e) && $attempt < $attempts) {
                    $this->directDns = true;
                    continue;
                }
                $status = $this->statusOf($e);
                if (in_array($status, [400, 401, 403, 404, 415], true)) {
                    break;
                }
                if ($attempt < $attempts) {
                    usleep(300000 * $attempt);
                }
            }
        }

        if ($lastError !== null) {
            throw new \RuntimeException('media metadata lookup failed: ' . $lastError->getMessage());
        }

        return null;
    }

    private function statusOf(\Throwable $e): int
    {
        if ($e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()) {
            return $e->getResponse()->getStatusCode();
        }

        return 0;
    }
}
