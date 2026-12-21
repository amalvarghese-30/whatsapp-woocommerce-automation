<?php

declare(strict_types=1);

namespace WACMS;

use GuzzleHttp\Client;
use Throwable;

final class Regenerator
{
    public static function title(array $row, string $promptKey = ''): string
    {
        $prompt = self::prompt('title', $row, $promptKey);
        $text = self::complete($prompt);
        $value = is_string($text['title'] ?? null) ? trim((string) $text['title']) : '';
        if ($value === '') {
            throw new \RuntimeException('Gemini returned no title');
        }

        return mb_substr(preg_replace('/\s+/u', ' ', $value) ?? $value, 0, 120);
    }

    public static function description(array $row, string $promptKey = ''): string
    {
        $prompt = self::prompt('description', $row, $promptKey);
        $text = self::complete($prompt);
        $value = is_string($text['description'] ?? null) ? trim((string) $text['description']) : '';
        if ($value === '') {
            throw new \RuntimeException('Gemini returned no description');
        }

        return mb_substr($value, 0, 4000);
    }

    private static function prompt(string $field, array $row, string $promptKey = ''): array
    {
        $context = [
            'current_title' => (string) ($row['title'] ?? ''),
            'current_description' => (string) ($row['description'] ?? ''),
            'whatsapp_text' => (string) ($row['raw_text'] ?? ''),
            'ai_analysis' => is_array($row['analysis'] ?? null) ? $row['analysis'] : [],
            'ai_tags' => is_array($row['ai_tags'] ?? null) ? $row['ai_tags'] : [],
            'category' => (string) ($row['category_label'] ?? ''),
            'audience' => (string) ($row['audience'] ?? ''),
            'mrp' => (string) ($row['mrp'] ?? ''),
            'retailer_tag' => (string) ($row['retailer_tag'] ?? ''),
        ];

        $templates = Settings::prompts();
        $key = $promptKey !== '' && isset($templates[$promptKey]) ? $promptKey : $field;
        $template = $templates[$key] ?? $templates[$field];

        return [
            'system' => (string) ($template['system'] ?? ''),
            'task' => (string) ($template['task'] ?? ''),
            'facts' => $context,
            'field' => $field,
        ];
    }

    private static function complete(array $prompt): array
    {
        $key = defined('WA_CMS_GEMINI_KEY') ? (string) WA_CMS_GEMINI_KEY : '';
        if ($key === '') {
            throw new \RuntimeException('Gemini key missing');
        }

        $model = Settings::model();
        $models = [(string) ($model['primary'] ?? 'gemini-2.5-flash')];
        foreach (explode(',', (string) ($model['fallbacks'] ?? '')) as $fallback) {
            $fallback = trim($fallback);
            if ($fallback !== '') {
                $models[] = $fallback;
            }
        }

        $client = new Client(['timeout' => 90, 'connect_timeout' => 15]);
        $last = 'unknown Gemini error';
        foreach (array_values(array_unique($models)) as $name) {
            try {
                $response = $client->post('https://generativelanguage.googleapis.com/v1beta/models/' . $name . ':generateContent', [
                    'query' => ['key' => $key],
                    'json' => [
                        'systemInstruction' => ['parts' => [['text' => (string) ($prompt['system'] ?? '')]]],
                        'contents' => [[
                            'role' => 'user',
                            'parts' => [['text' => wp_json_encode([
                                'task' => (string) ($prompt['task'] ?? ''),
                                'facts' => $prompt['facts'] ?? [],
                            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]],
                        ]],
                        'generationConfig' => [
                            'temperature' => (float) ($model['temperature'] ?? 0.35),
                            'maxOutputTokens' => (int) ($model['max_tokens'] ?? 1200),
                            'responseMimeType' => 'application/json',
                        ],
                    ],
                ]);

                $body = json_decode((string) $response->getBody(), true);
                $text = (string) ($body['candidates'][0]['content']['parts'][0]['text'] ?? '');
                $text = preg_replace('/^```(?:json)?\s*/i', '', trim($text)) ?? $text;
                $text = preg_replace('/\s*```$/', '', $text) ?? $text;
                $decoded = json_decode($text, true);

                return is_array($decoded) ? $decoded : ['raw' => $text];
            } catch (Throwable $e) {
                $last = $e->getMessage();
            }
        }

        throw new \RuntimeException('Gemini failed: ' . self::friendly($last));
    }

    private static function friendly(string $error): string
    {
        $error = preg_replace('/key=[^&\s]+/i', 'key=***', $error) ?? $error;

        return mb_substr($error, 0, 300);
    }
}
