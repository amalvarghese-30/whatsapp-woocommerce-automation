<?php

declare(strict_types=1);

$secretFile = getenv('WA_CMS_SECRETS_FILE') ?: '/home/wackybra/wa-cms-secrets.php';
if (is_file($secretFile)) {
    require_once $secretFile;
}

$env = static function (string $key, string $default = ''): string {
    $value = getenv($key);

    return $value === false ? $default : trim($value);
};

$define = static function (string $name, string $value): void {
    if (!defined($name)) {
        define($name, $value);
    }
};

$define('WA_CMS_INTAKE_TOKEN', $env('WA_CMS_INTAKE_TOKEN'));
$define('WA_CMS_WOO_URL', $env('WA_CMS_WOO_URL'));
$define('WA_CMS_WOO_KEY', $env('WA_CMS_WOO_KEY'));
$define('WA_CMS_WOO_SECRET', $env('WA_CMS_WOO_SECRET'));
$define('WA_CMS_WOO_USER', $env('WA_CMS_WOO_USER'));
$define('WA_CMS_WOO_APP_PASSWORD', $env('WA_CMS_WOO_APP_PASSWORD'));
$define('WA_CMS_GEMINI_KEY', $env('WA_CMS_GEMINI_KEY'));
$define('WA_CMS_GEMINI_MODEL', $env('WA_CMS_GEMINI_MODEL', 'gemini-3.5-flash-lite'));
$define('WA_CMS_GEMINI_FALLBACKS', $env('WA_CMS_GEMINI_FALLBACKS', 'gemini-3.8-flash,gemini-3.1-flash-lite'));
$define('WA_CMS_MEDIA_DIR', $env('WA_CMS_MEDIA_DIR'));
