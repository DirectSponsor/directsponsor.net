<?php
declare(strict_types=1);

// Public read-only list of confirmed donations to the Click for Charity fundraiser.
// Reads confirmed project_donation entries from the transaction ledger only.
// Does not create invoices or change any payment state.

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    exit(0);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

define('DS_DATA_DIR', getenv('DS_USERDATA') ?: '/var/www/directsponsor.net/userdata');
define('DATA_DIR', DS_DATA_DIR . '/data');

function ds_cfc_load_ledger(string $file): array {
    if (!is_file($file)) {
        return [];
    }
    $fp = @fopen($file, 'r');
    if (!$fp || !flock($fp, LOCK_SH)) {
        if ($fp) {
            fclose($fp);
        }
        return [];
    }
    $raw = stream_get_contents($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    $j = $raw ? json_decode($raw, true) : null;
    return is_array($j) ? $j : [];
}

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = (int)($_GET['limit'] ?? 50);
$limit = max(1, min(100, $limit));

$ledger = ds_cfc_load_ledger(DATA_DIR . '/transaction-ledger.json');
$rows = is_array($ledger['transactions'] ?? null) ? $ledger['transactions'] : [];

$confirmed = [];
$totalSats = 0;
foreach ($rows as $row) {
    if (!is_array($row)) {
        continue;
    }
    if (($row['type'] ?? '') !== 'project_donation') {
        continue;
    }
    $recipient = (string)($row['recipient_username'] ?? ($row['recipient'] ?? ''));
    if ($recipient !== 'clickforcharity') {
        continue;
    }
    $donationId = (string)($row['donation_id'] ?? '');
    if ($donationId === '') {
        continue;
    }
    $amount = max(0, (int)($row['amount_sats'] ?? 0));
    $name = trim((string)($row['donor_name'] ?? ''));
    if ($name === '') {
        $name = 'Anonymous';
    }
    $message = (string)($row['donor_message'] ?? '');
    $message = trim($message);
    if (function_exists('mb_substr')) {
        $message = mb_substr($message, 0, 100, 'UTF-8');
    } else {
        $message = substr($message, 0, 100);
    }
    $confirmed[] = [
        'donation_id'   => $donationId,
        'timestamp'     => (string)($row['timestamp'] ?? ''),
        'amount_sats'   => $amount,
        'donor_name'    => $name,
        'donor_message' => $message,
    ];
    $totalSats += $amount;
}

usort($confirmed, static function (array $a, array $b): int {
    $cmp = strcmp((string)$b['timestamp'], (string)$a['timestamp']);
    if ($cmp !== 0) {
        return $cmp;
    }
    return strcmp((string)$b['donation_id'], (string)$a['donation_id']);
});

$total = count($confirmed);
$offset = ($page - 1) * $limit;
$slice = array_slice($confirmed, $offset, $limit);
$hasMore = ($offset + count($slice)) < $total;

echo json_encode([
    'success'    => true,
    'page'       => $page,
    'limit'      => $limit,
    'total'      => $total,
    'total_sats' => $totalSats,
    'has_more'   => $hasMore,
    'donations'  => $slice,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
