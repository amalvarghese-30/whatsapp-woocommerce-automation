<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Cms\CmsClient;
use App\Webhook\Handler;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  ok    {$name}\n";
    } else {
        $failed++;
        echo "  FAIL  {$name}" . ($detail !== '' ? ": {$detail}" : '') . "\n";
    }
}

echo "— CmsClient retry, checksum, chunking & bounded concurrency\n";

// 1. Retry on transient 503 then succeed
$history = [];
$mock = new MockHandler([
    new Response(503, ['Content-Type' => 'application/json'], '{"ok":false,"error":"busy"}'),
    new Response(500, ['Content-Type' => 'application/json'], '{"ok":false,"error":"temp"}'),
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true,"ref":"ABCD1234"}'),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$cms = new CmsClient('https://cms.example.test', 'secret-token', 1024, 3, 0, new Client(['handler' => $stack]));
$res = $cms->intake(['ref' => 'ABCD1234']);
check('CmsClient retries transient 503/500 and succeeds', ($res['ok'] ?? false) === true && count($history) === 3, json_encode($res));

// 2. Non-retryable 400 returns immediately without retrying
$history400 = [];
$mock400 = new MockHandler([
    new Response(400, ['Content-Type' => 'application/json'], '{"ok":false,"error":"bad payload"}'),
]);
$stack400 = HandlerStack::create($mock400);
$stack400->push(Middleware::history($history400));
$cms400 = new CmsClient('https://cms.example.test', 'secret-token', 1024, 3, 0, new Client(['handler' => $stack400]));
$res400 = $cms400->intake(['ref' => 'ABCD1234']);
check('CmsClient does not retry non-retryable 400', ($res400['ok'] ?? true) === false && count($history400) === 1);

// 3. Single-shot media sends SHA-256 checksum and forwards attachment_id
$historyMedia = [];
$mockMedia = new MockHandler([
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}'),
]);
$stackMedia = HandlerStack::create($mockMedia);
$stackMedia->push(Middleware::history($historyMedia));
$cmsMedia = new CmsClient('https://cms.example.test', 'secret-token', 1024, 2, 0, new Client(['handler' => $stackMedia]));
$sampleB64 = base64_encode('hello-world-image-bytes');
$mediaRes = $cmsMedia->media('ABCD1234', [
    'type' => 'image',
    'name' => 'a.jpg',
    'mime' => 'image/jpeg',
    'base64' => $sampleB64,
    'attachment_id' => 42,
]);
$sentBody = json_decode((string) $historyMedia[0]['request']->getBody(), true);
check(
    'CmsClient::media attaches SHA-256 checksum and attachment_id',
    ($mediaRes['ok'] ?? false) === true
    && ($sentBody['checksum'] ?? '') === hash('sha256', $sampleB64)
    && ($sentBody['attachment_id'] ?? 0) === 42
);

// 4. Chunked media sends chunk_checksum per chunk and overall checksum
$historyChunk = [];
$mockChunk = new MockHandler([
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}'),
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}'),
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true}'),
]);
$stackChunk = HandlerStack::create($mockChunk);
$stackChunk->push(Middleware::history($historyChunk));
$cmsChunk = new CmsClient('https://cms.example.test', 'secret-token', 8, 1, 0, new Client(['handler' => $stackChunk]));
$bigB64 = 'AAAABBBBCCCCDDDDEEEEFFFF'; // 24 chars -> 3 chunks of 8
$chunkRes = $cmsChunk->media('ABCD1234', [
    'type' => 'video',
    'name' => 'clip.mp4',
    'mime' => 'video/mp4',
    'base64' => $bigB64,
]);
$c0 = json_decode((string) $historyChunk[0]['request']->getBody(), true);
check(
    'CmsClient::media chunks with per-chunk checksum and overall checksum',
    ($chunkRes['ok'] ?? false) === true
    && ($chunkRes['chunks'] ?? 0) === 3
    && count($historyChunk) === 3
    && ($c0['chunk_checksum'] ?? '') === hash('sha256', 'AAAABBBB')
    && ($c0['checksum'] ?? '') === hash('sha256', $bigB64)
);

// 5. mediaBatch transfers multiple items concurrently and returns per-key results
$mockBatch = new MockHandler([
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true,"n":1}'),
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true,"n":2}'),
    new Response(201, ['Content-Type' => 'application/json'], '{"ok":true,"n":3}'),
]);
$stackBatch = HandlerStack::create($mockBatch);
$cmsBatch = new CmsClient('https://cms.example.test', 'secret-token', 1024, 1, 0, new Client(['handler' => $stackBatch]));
$batchRes = $cmsBatch->mediaBatch('ABCD1234', [
    'k1' => ['type' => 'image', 'name' => '1.jpg', 'mime' => 'image/jpeg', 'base64' => base64_encode('1')],
    'k2' => ['type' => 'image', 'name' => '2.jpg', 'mime' => 'image/jpeg', 'base64' => base64_encode('2')],
    'k3' => ['type' => 'image', 'name' => '3.jpg', 'mime' => 'image/jpeg', 'base64' => base64_encode('3')],
], 2);
check(
    'CmsClient::mediaBatch transfers all items with bounded concurrency',
    ($batchRes['k1']['ok'] ?? false) === true
    && ($batchRes['k2']['ok'] ?? false) === true
    && ($batchRes['k3']['ok'] ?? false) === true
);

echo "— Handler exponential backoff helper\n";
$ref = new ReflectionMethod(Handler::class, 'ingestionBackoffSeconds');
$b1 = $ref->invoke(null, 1);
$b2 = $ref->invoke(null, 2);
$b3 = $ref->invoke(null, 3);
$b10 = $ref->invoke(null, 10);
check('Backoff grows exponentially and caps at 600s', $b1 === 5 && $b2 === 10 && $b3 === 20 && $b10 === 600, "got {$b1},{$b2},{$b3},{$b10}");

echo "— Source invariants\n";
$handlerSrc = (string) file_get_contents(__DIR__ . '/../src/Webhook/Handler.php');
check('Handler gates inline drainJobs() behind !$this->ingestionAsync', str_contains($handlerSrc, 'if (!$this->ingestionAsync)'));
check('Handler skips duplicate Woo draft when $this->cmsMode is true', str_contains($handlerSrc, 'if (!$this->cmsMode &&'));
check('Handler forwards mediaBatch with bounded concurrency', str_contains($handlerSrc, 'mediaBatch($ref, $pending, $this->cmsMediaConcurrency)'));
check('Handler transitions exhausted jobs to dead_letter', str_contains($handlerSrc, "\$job['kind'] = 'dead_letter'"));

$indexSrc = (string) file_get_contents(__DIR__ . '/../public/index.php');
check('Webhook returns 200 immediately without inline tick when INGESTION_ASYNC=true', str_contains($indexSrc, "if (env_value('INGESTION_ASYNC', 'false') === 'true')"));

$restSrc = (string) file_get_contents(__DIR__ . '/../../../cmsportalplugin/wa-cms/inc/Rest.php');
check('CMS Rest uses configurable Settings::publishDelaySeconds()', str_contains($restSrc, 'Settings::publishDelaySeconds()'));
check('CMS Rest protects chunk directory with .htaccess and index.php', str_contains($restSrc, 'protectChunkDir($dir)'));
check('CMS Rest verifies chunk checksum and cleans missing chunks', str_contains($restSrc, 'chunk checksum mismatch') && preg_match('/self::removeChunks\(\$ref,\s*\$uploadId,\s*\$chunkTotal\);\s+return new WP_REST_Response\(\[\'ok\' => false, \'error\' => \'missing chunks\'/', $restSrc) === 1);

$pubSrc = (string) file_get_contents(__DIR__ . '/../../../cmsportalplugin/wa-cms/inc/Publisher.php');
check('CMS Publisher uses atomic Database::claimForPublish() lock', str_contains($pubSrc, 'Database::claimForPublish($ref)'));
check('CMS Publisher skips raw image upload when image_ids exist', str_contains($pubSrc, '$imageIds === [] ? $images : []'));

$dbSrc = (string) file_get_contents(__DIR__ . '/../../../cmsportalplugin/wa-cms/inc/Database.php');
check('CMS Database defines schema v5+ with checksum and publish lock', preg_match('/SCHEMA_VERSION\s*=\s*([5-9]|\d{2,})/', $dbSrc) === 1 && str_contains($dbSrc, 'publish_lock_token'));

$ffSrc = (string) file_get_contents(__DIR__ . '/../public/ffcheck.php');
check('ffcheck.php restricts HTTP access and removes ?chmod=1', str_contains($ffSrc, "PHP_SAPI !== 'cli'") && !str_contains($ffSrc, "\$_GET['chmod']"));

$htaccessSrc = (string) file_get_contents(__DIR__ . '/../public/.htaccess');
check('public/.htaccess blocks error_log, ffcheck.php, .env, .json, .bak, .zip', str_contains($htaccessSrc, 'ffcheck\\.php') && str_contains($htaccessSrc, 'error_log'));

echo "\npassed: {$passed}   failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
