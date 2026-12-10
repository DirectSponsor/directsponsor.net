<?php
/**
 * Refresh the shared FX cache from the two price APIs.
 *
 * Run from cron on RN1, every 30 minutes, as the user Apache writes as:
 *   7,37 * * * * /usr/sbin/runuser -u www-data -- php /var/www/directsponsor.net/html/api/refresh-fx-rates.php >> /var/log/ds-fx-refresh.log 2>&1
 * (Off the top of the hour so its rename() does not collide with the 6-hourly
 * userdata backup tar at minute 0.)
 *
 * fundraiser-api.php and webhook.php read the file this writes. They still
 * fetch for themselves when it is missing or more than an hour old, so a
 * stopped cron costs one slow request, not a broken page.
 *
 * The file shape must match getFxRates() in fundraiser-api.php:
 *   {"updated": <unix time>, "btc_usd": <float>, "usd_rates": {...}}
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('DS_DATA_DIR', getenv('DS_USERDATA') ?: '/var/www/directsponsor.net/userdata');
define('FX_CACHE_FILE', DS_DATA_DIR . '/fx-rates.json');

function fxHttpGet($url, $timeout = 5) {
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
        return @file_get_contents($url, false, $ctx);
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => true]);
        $r = curl_exec($ch);
        curl_close($ch);
        return $r ?: false;
    }
    return false;
}

$btcUsd = 0;
$raw = fxHttpGet('https://mempool.space/api/v1/prices');
if ($raw) {
    $j = json_decode($raw, true);
    $btcUsd = (float)($j['USD'] ?? 0);
}

$usdRates = [];
$raw2 = fxHttpGet('https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json');
if ($raw2) {
    $j2 = json_decode($raw2, true);
    $usdRates = $j2['usd'] ?? [];
}

if ($btcUsd <= 0 || !is_array($usdRates) || empty($usdRates)) {
    // Leave the old file alone: a stale price beats no price.
    fwrite(STDERR, date('c') . " refresh failed: btc_usd={$btcUsd}, rates=" . count((array)$usdRates) . "\n");
    exit(1);
}

$new = ['updated' => time(), 'btc_usd' => $btcUsd, 'usd_rates' => $usdRates];
$tmp = FX_CACHE_FILE . '.tmp';
if (@file_put_contents($tmp, json_encode($new)) === false || !@rename($tmp, FX_CACHE_FILE)) {
    @unlink($tmp);
    fwrite(STDERR, date('c') . " refresh failed: cannot write " . FX_CACHE_FILE . "\n");
    exit(1);
}

echo date('c') . " updated: btc_usd={$btcUsd}, rates=" . count($usdRates) . "\n";
exit(0);
