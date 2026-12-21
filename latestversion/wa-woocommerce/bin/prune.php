<?php

declare(strict_types=1);

/**
 * Housekeeping worker: remove stale webhook-dedup marks (>48h) and long-dead
 * conversation sessions (>7d). Safe to run from cron, e.g.:
 *
 *   0 3 * * * php /path/to/project/bin/prune.php
 */

require __DIR__ . '/../vendor/autoload.php';

use App\State\JsonStore;

$store = new JsonStore(dirname(__DIR__) . '/var');
$store->pruneOlderThan(48 * 3600);

echo '[' . date(DATE_ATOM) . "] prune complete\n";
