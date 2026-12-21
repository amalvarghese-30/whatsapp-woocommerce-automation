<?php

declare(strict_types=1);

// Phase 13 — End-to-End Mocked Staging Pipeline Check
// Exercises: Signature, Session isolation, Webhook dedup, Private MediaStorage,
// CmsClient retry/checksum/mediaBatch, worker flock overlap lock, and metrics.
// Note: External Meta/AI/WooCommerce HTTP calls are MOCKED via Guzzle MockHandler.

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../../../cmsportalplugin/wa-cms/inc/MediaStorage.php';

use App\Cms\CmsClient;
use App\State\Conversation;
use App\State\JsonStore;
use App\Webhook\Signature;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use WACMS\MediaStorage;

$passed = 0;
$failed = 0;
$metrics = [];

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

$tmpState = sys_get_temp_dir() . '/wa-e2e-state-' . bin2hex(random_bytes(4));
$tmpMedia = sys_get_temp_dir() . '/wa-e2e-media-' . bin2hex(random_bytes(4));
MediaStorage::setBaseDir($tmpMedia);

try {
    echo "— 1. Webhook signature & event dedup\n";
    $secret = 'staging-webhook-secret';
    $rawPayload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['id' => 'wamid.test1', 'from' => '919000000001', 'type' => 'text', 'text' => ['body' => 'START']]]]]]]]]);
    $sig = 'sha256=' . hash_hmac('sha256', (string) $rawPayload, $secret);
    $t0 = microtime(true);
    check('Valid X-Hub-Signature-256 accepted', Signature::verify((string) $rawPayload, $sig, $secret));
    check('Tampered signature rejected', !Signature::verify((string) $rawPayload, 'sha256=' . str_repeat('0', 64), $secret));
    $metrics['signature_check_ms'] = round((microtime(true) - $t0) * 1000, 2);

    echo "— 2. Session creation, isolation & duplicate message protection\n";
    $store = new JsonStore($tmpState);
    $conv = new Conversation($store, 3600);
    $sA = $conv->fresh();
    $sA['state'] = Conversation::STATE_COLLECTING;
    $sA['submission_id'] = bin2hex(random_bytes(8));
    $sA['from'] = '919000000001';
    $conv->save('919000000001', $sA);

    $sB = $conv->fresh();
    $sB['state'] = Conversation::STATE_COLLECTING;
    $sB['submission_id'] = bin2hex(random_bytes(8));
    $sB['from'] = '919000000002';
    $conv->save('919000000002', $sB);

    check('Concurrent senders receive distinct submission IDs', $conv->get('919000000001')['submission_id'] !== $conv->get('919000000002')['submission_id']);
    check('Atomic claim prevents duplicate job execution', $store->claim('job:E2ETEST1', 60) && !$store->claim('job:E2ETEST1', 60));
    $store->releaseClaim('job:E2ETEST1');
    check('Released claim can be re-acquired', $store->claim('job:E2ETEST1', 60));
    $store->releaseClaim('job:E2ETEST1');

    echo "— 3. Mixed media staging into private filesystem storage\n";
    $ref = strtoupper(substr($sA['submission_id'], 0, 8));
    $t1 = microtime(true);
    $imgBytes = "\xFF\xD8\xFF\xE0" . random_bytes(200 * 1024);
    $vidBytes = "\x00\x00\x00\x18ftypmp42" . random_bytes(512 * 1024);

    $imgStored = MediaStorage::putBytes($ref, $imgBytes, 'image/jpeg');
    $vStream = fopen('php://temp', 'r+b');
    fwrite($vStream, $vidBytes);
    rewind($vStream);
    $vidStored = MediaStorage::putFromStream($ref, $vStream, 'video/mp4');
    fclose($vStream);
    $metrics['staging_media_write_ms'] = round((microtime(true) - $t1) * 1000, 2);

    check('Image staged privately with verified checksum', ($imgStored['ok'] ?? false) === true && MediaStorage::verifyIntegrity($imgStored));
    check('Video streamed privately with verified checksum', ($vidStored['ok'] ?? false) === true && MediaStorage::verifyIntegrity($vidStored));
    check('Duplicate image upload deduplicated to same key', MediaStorage::putBytes($ref, $imgBytes, 'image/jpeg')['storage_key'] === $imgStored['storage_key']);

    echo "— 4. Mocked CMS intake, bounded concurrent mediaBatch, retry & finalize (300s delay)\n";
    $history = [];
    $mock = new MockHandler([
        new Response(503, ['Content-Type' => 'application/json'], '{"ok":false,"error":"temporary"}'),
        new Response(201, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'ref' => $ref])),
        new Response(201, ['Content-Type' => 'application/json'], '{"ok":true,"storage_backend":"filesystem"}'),
        new Response(201, ['Content-Type' => 'application/json'], '{"ok":true,"storage_backend":"filesystem"}'),
        new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'queued' => true, 'status' => 'PROCESSING', 'delay_seconds' => 300, 'ref' => $ref])),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $cms = new CmsClient('https://staging.example.test', 'staging-token', 2097152, 2, 0, new Client(['handler' => $stack]));

    $t2 = microtime(true);
    $intake = $cms->intake(['ref' => $ref, 'title' => 'Staging Test Watch', 'mrp' => '1999', 'sale_price' => '1499']);
    $batch = $cms->mediaBatch($ref, [
        'img1' => ['type' => 'image', 'name' => 'p1.jpg', 'mime' => 'image/jpeg', 'base64' => base64_encode($imgBytes)],
        'vid1' => ['type' => 'video', 'name' => 'v1.mp4', 'mime' => 'video/mp4', 'base64' => base64_encode($vidBytes)],
    ], 3);
    $final = $cms->finalize($ref);
    $metrics['mocked_cms_pipeline_ms'] = round((microtime(true) - $t2) * 1000, 2);

    check('CMS intake recovered from transient 503', ($intake['ok'] ?? false) === true);
    check('CMS mediaBatch uploaded image + video with checksums', ($batch['img1']['ok'] ?? false) === true && ($batch['vid1']['ok'] ?? false) === true);
    check('CMS finalize scheduled publish with 300s delay', ($final['ok'] ?? false) === true && ($final['delay_seconds'] ?? 0) === 300);

    echo "— 5. Worker overlap lock (flock) verification\n";
    $lockPath = $tmpState . '/worker.lock';
    $h1 = fopen($lockPath, 'c+');
    $h2 = fopen($lockPath, 'c+');
    $got1 = is_resource($h1) && flock($h1, LOCK_EX | LOCK_NB);
    $got2 = is_resource($h2) && flock($h2, LOCK_EX | LOCK_NB);
    check('Non-blocking flock prevents overlapping cron workers', $got1 && !$got2);
    if (is_resource($h1)) {
        flock($h1, LOCK_UN);
        fclose($h1);
    }
    if (is_resource($h2)) {
        fclose($h2);
    }

    $metrics['peak_memory_mb'] = round(memory_get_peak_usage(true) / (1024 * 1024), 2);
} finally {
    foreach ([$tmpState, $tmpMedia] as $dir) {
        if (is_dir($dir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($dir);
        }
    }
    MediaStorage::setBaseDir(null);
}

echo "\nmetrics: " . json_encode($metrics, JSON_UNESCAPED_SLASHES) . "\n";
echo "passed: {$passed}   failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
