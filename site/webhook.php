<?php
// DirectSponsor Data Directory Configuration  
define('DS_DATA_DIR', '/var/www/directsponsor.net/userdata');
define('PROJECTS_DIR', DS_DATA_DIR . '/projects');
define('SITE_INCOME_DIR', DS_DATA_DIR . '/payments/data/site-income');
define('PROJECT_DONATIONS_DIR',   DS_DATA_DIR . '/data/project-donations-pending');
define('SPONSORSHIP_PAY_DIR',     DS_DATA_DIR . '/data/sponsorship-payments-pending');
define('SPONSORSHIP_GROUPS_DIR',  DS_DATA_DIR . '/sponsorship-groups');
define('LOGS_DIR', DS_DATA_DIR . '/logs');
define('DATA_DIR', DS_DATA_DIR . '/data');
define('LOG_FILE', LOGS_DIR . '/webhook.log');
define('FX_CACHE_FILE', DS_DATA_DIR . '/fx-rates.json');
define('FX_CACHE_TTL', 3600); // seconds — refresh rates once per hour

/**
 * Smart Dual-System Webhook Processor
 * Handles both site income and project donation confirmations
 * Updated: 2025-10-12 - Smart routing between systems + transaction logging
 */

// Simple accounts logging - no complex transaction logger needed

// Security headers
header('Content-Type: application/json');
header('X-Content-Type-Options: nosniff');

// Only allow POST requests
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// Configuration
define('WEBHOOK_SECRET', getenv('COINOS_WEBHOOK_SECRET') ?: 'your-webhook-secret-here');

// DEBUG lines are off unless the flag file exists. Deliberately the same flag as
// the payment log: `touch userdata/logs/payment-debug.on` switches both on.
define('WEBHOOK_LOG_MAX_BYTES', 1048576);
define('WEBHOOK_LOG_DEBUG_FLAG', LOGS_DIR . '/payment-debug.on');

/**
 * Log webhook events. Step-by-step lines are DEBUG; only the confirmed payment,
 * state changes and anything that goes wrong are written by default.
 */
function logWebhook($message, $level = 'INFO') {
    if ($level === 'DEBUG' && !file_exists(WEBHOOK_LOG_DEBUG_FLAG)) {
        return;
    }

    if (!is_dir(LOGS_DIR)) {
        mkdir(LOGS_DIR, 0755, true);
    }

    // Rotate at 1MB and keep one older file, so the pair stays near 2MB.
    clearstatcache(true, LOG_FILE);
    if (is_file(LOG_FILE) && filesize(LOG_FILE) > WEBHOOK_LOG_MAX_BYTES) {
        @rename(LOG_FILE, LOG_FILE . '.1');
    }

    $timestamp = date('Y-m-d H:i:s');
    $logEntry = "[$timestamp] [$level] $message" . PHP_EOL;
    file_put_contents(LOG_FILE, $logEntry, FILE_APPEND | LOCK_EX);
}

/**
 * Load JSON data from file with locking
 */
function loadJsonData($filepath) {
    if (!file_exists($filepath)) {
        return [];
    }
    
    $handle = fopen($filepath, 'r');
    if (!$handle || !flock($handle, LOCK_SH)) {
        return [];
    }
    
    $content = fread($handle, filesize($filepath) ?: 0);
    flock($handle, LOCK_UN);
    fclose($handle);
    
    return json_decode($content, true) ?: [];
}

/**
 * Save JSON data to file with locking
 */
function saveJsonData($filepath, $data) {
    $tempFile = $filepath . '.tmp';
    
    $handle = fopen($tempFile, 'w');
    if (!$handle || !flock($handle, LOCK_EX)) {
        return false;
    }
    
    fwrite($handle, json_encode($data, JSON_PRETTY_PRINT));
    flock($handle, LOCK_UN);
    fclose($handle);
    
    return rename($tempFile, $filepath);
}


/**
 * FX helpers — mirrored from fundraiser-api.php to avoid include conflicts.
 * Prefixed wh_ so they can coexist if ever included together.
 */
function whHttpGet($url, $timeout = 5) {
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'ignore_errors' => true]]);
        return @file_get_contents($url, false, $ctx);
    }
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => true]);
        $r = curl_exec($ch); curl_close($ch);
        return $r ?: false;
    }
    return false;
}

function whGetFxRates() {
    static $mem = null;
    if ($mem !== null) return $mem;
    $stale = null;
    if (file_exists(FX_CACHE_FILE)) {
        $stale = json_decode(file_get_contents(FX_CACHE_FILE), true);
        if ($stale && isset($stale['updated']) && (time() - $stale['updated']) < FX_CACHE_TTL) {
            $mem = $stale; return $mem;
        }
    }
    $btcUsd = 0;
    $raw = whHttpGet('https://mempool.space/api/v1/prices');
    if ($raw) { $j = json_decode($raw, true); $btcUsd = (float)($j['USD'] ?? 0); }
    $usdRates = [];
    $raw2 = whHttpGet('https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json');
    if ($raw2) { $j2 = json_decode($raw2, true); $usdRates = $j2['usd'] ?? []; }
    if ($btcUsd > 0 && !empty($usdRates)) {
        $new = ['updated' => time(), 'btc_usd' => $btcUsd, 'usd_rates' => $usdRates];
        $tmp = FX_CACHE_FILE . '.tmp';
        if (@file_put_contents($tmp, json_encode($new)) !== false) @rename($tmp, FX_CACHE_FILE);
        $mem = $new;
    } else {
        $mem = $stale ?: ['updated' => 0, 'btc_usd' => 0, 'usd_rates' => []];
    }
    return $mem;
}

/** Convert a fiat amount to sats at current rates. Returns 0 on failure. */
function whFiatToSats($amount, $currency, $rates) {
    $btcUsd = (float)($rates['btc_usd'] ?? 0);
    if ($btcUsd <= 0 || $amount <= 0) return 0;
    $cur = strtolower(trim($currency));
    if ($cur === 'usd') {
        $usdAmount = (float)$amount;
    } else {
        $rate = (float)($rates['usd_rates'][$cur] ?? 0);
        if ($rate <= 0) return 0;
        $usdAmount = (float)$amount / $rate;
    }
    return (int)round($usdAmount / $btcUsd * 100000000);
}

/**
 * Fetch a user's basic profile from the central auth server — same lazy-load
 * source used by simple-profile.php's fetchProfileFromAuthServer(). Prefixed
 * wh_ to avoid collisions if ever included together.
 */
function wh_fetchAuthProfile($userId) {
    $authUrl = "https://auth.directsponsor.org/api/sync.php?action=get&user_id=" . urlencode($userId) . "&data_type=profile";
    $ch = curl_init($authUrl);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_FOLLOWLOCATION => true]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);
        if ($data && $data['success'] && isset($data['data'])) {
            return $data['data'];
        }
    }
    return null;
}

/**
 * Find the donor's local profile file, lazily creating it (seeded from the
 * auth server) if this is their first-ever write to directsponsor.net —
 * donating is often a brand new user's first action here, before they've
 * ever loaded their own profile page. Mirrors the lazy-load pattern in
 * simple-profile.php::loadProfileData() so both paths converge on the same
 * file. Returns the exact verified identity's path, or null if the existing
 * file conflicts with it; never pick another user's file by username.
 */
function wh_ensureDonorProfileFile($donorUserId, $donorUsername) {
    if (!ctype_digit((string)$donorUserId) || !$donorUsername ||
        preg_match('~[\\x00/]~', $donorUsername)) return null;

    $profileFile = DS_DATA_DIR . '/profiles/' . $donorUserId . '-' . $donorUsername . '.txt';
    if (file_exists($profileFile)) {
        $profile = json_decode(file_get_contents($profileFile), true);
        if (!is_array($profile) ||
            !in_array((string)($profile['user_id'] ?? ''), [(string)$donorUserId, "$donorUserId-$donorUsername"], true) ||
            ($profile['username'] ?? '') !== $donorUsername) return null;
        return $profileFile;
    }

    $authProfile = wh_fetchAuthProfile($donorUserId);
    $newProfile = [
        'user_id'       => $donorUserId,
        'username'      => $donorUsername,
        'display_name'  => $authProfile['display_name'] ?? $donorUsername,
        'picture'       => $authProfile['picture'] ?? '',
        'bio'           => $authProfile['bio'] ?? '',
        'roles'         => ['member'],
        'donations_made' => [],
        'last_profile_update' => time(),
    ];
    file_put_contents($profileFile, json_encode($newProfile, JSON_PRETTY_PRINT));
    logWebhook("Created local profile for donor $donorUsername (user_id=$donorUserId) — first directsponsor.net write");
    return $profileFile;
}

/**
 * Extract payment hash from BOLT11 invoice
 */
function extractPaymentHash($bolt11) {
    // This is a simplified extraction - in production, use a proper BOLT11 decoder
    // For now, we'll use the invoice string itself as the identifier
    return $bolt11;
}

/**
 * Process payment confirmation - handles both site income and project donations
 */
function processPaymentConfirmation($webhookData) {
    logWebhook("Processing payment confirmation for invoice: " . ($webhookData['hash'] ?? 'unknown'), 'DEBUG');
    
    // Try PROJECT DONATIONS first
    $projectPending = loadJsonData(PROJECT_DONATIONS_DIR . '/pending.json');
    $matchedDonation = null;
    $foundIndex = -1;
    $isProjectDonation = false;
    
    foreach ($projectPending as $index => $donation) {
        if (
            (isset($webhookData['hash']) && $donation['payment_hash'] === $webhookData['hash']) ||
            (isset($webhookData['hash']) && $donation['invoice'] === $webhookData['hash']) ||
            (isset($webhookData['id']) && $donation['coinos_id'] === $webhookData['id'])
        ) {
            $foundIndex = $index;
            $matchedDonation = $donation;
            $isProjectDonation = true;
            logWebhook("Found PROJECT DONATION match for project: " . $donation['project_id'], 'DEBUG');
            break;
        }
    }
    
    // If not found in project donations, try SPONSORSHIP payments
    $isSponsorshipPayment = false;
    if ($matchedDonation === null) {
        $spPending = loadJsonData(SPONSORSHIP_PAY_DIR . '/pending.json');
        foreach ($spPending as $index => $payment) {
            if (
                (isset($webhookData['hash']) && $payment['payment_hash'] === $webhookData['hash']) ||
                (isset($webhookData['hash']) && $payment['invoice']      === $webhookData['hash'])
            ) {
                $foundIndex           = $index;
                $matchedDonation      = $payment;
                $isSponsorshipPayment = true;
                logWebhook("Found SPONSORSHIP PAYMENT match for recipient: " . $payment['recipient'], 'DEBUG');
                break;
            }
        }
    }

    // If not found in sponsorship payments, try SITE INCOME donations
    if ($matchedDonation === null) {
        $sitePending = loadJsonData(SITE_INCOME_DIR . '/pending.json');
        foreach ($sitePending as $index => $donation) {
            if (
                (isset($webhookData['hash']) && $donation['payment_hash'] === $webhookData['hash']) ||
                (isset($webhookData['hash']) && $donation['invoice'] === $webhookData['hash']) ||
                (isset($webhookData['id']) && $donation['coinos_id'] === $webhookData['id'])
            ) {
                $foundIndex = $index;
                $matchedDonation = $donation;
                $isProjectDonation = false;
                logWebhook("Found SITE INCOME donation match", 'DEBUG');
                break;
            }
        }
    }
    
    if ($matchedDonation === null) {
        logWebhook("No matching pending donation found in any system", 'WARNING');
        return false;
    }
    
    // Process based on donation type
    if ($isProjectDonation) {
        return processProjectDonation($matchedDonation, $foundIndex, $webhookData);
    } elseif ($isSponsorshipPayment) {
        return processSponsorshipPayment($matchedDonation, $foundIndex, $webhookData);
    } else {
        return processSiteIncomeDonation($matchedDonation, $foundIndex, $webhookData);
    }
}

/**
 * Find project HTML file in user directory structure
 */
function findProjectHtmlFile($projectId, $username = null) {
    // If username provided, check that user's directory first
    if ($username) {
        $userDir = PROJECTS_DIR . '/' . $username;
        $htmlFile = $userDir . '/active/' . $projectId . '.html';
        if (file_exists($htmlFile)) {
            return ['file' => $htmlFile, 'completed' => false, 'username' => $username];
        }
    }
    
    // Fall back: search all user directories
    $userDirs = glob(PROJECTS_DIR . '/*', GLOB_ONLYDIR);
    foreach ($userDirs as $userDir) {
        $basename = basename($userDir);
        // Skip completed and img directories
        if ($basename === 'completed' || $basename === 'img') {
            continue;
        }
        // Skip already-checked username
        if ($username && $basename === $username) {
            continue;
        }
        
        $htmlFile = $userDir . '/active/' . $projectId . '.html';
        if (file_exists($htmlFile)) {
            return ['file' => $htmlFile, 'completed' => false, 'username' => $basename];
        }
    }
    
    // Not found in active projects - check if it's in completed
    $completedDirs = glob(PROJECTS_DIR . '/*/completed', GLOB_ONLYDIR);
    foreach ($completedDirs as $completedDir) {
        $htmlFile = $completedDir . '/' . $projectId . '.html';
        if (file_exists($htmlFile)) {
            logWebhook("Project $projectId already completed - donation arrived late");
            return ['file' => $htmlFile, 'completed' => true];
        }
    }
    
    return null;
}

/**
 * Find next available active project
 */
function findNextActiveProject() {
    $userDirs = glob(PROJECTS_DIR . '/*', GLOB_ONLYDIR);
    $allProjects = [];
    
    foreach ($userDirs as $userDir) {
        $basename = basename($userDir);
        if ($basename === 'completed' || $basename === 'img') {
            continue;
        }
        
        $htmlFiles = glob($userDir . '/active/*.html');
        foreach ($htmlFiles as $htmlFile) {
            $filename = basename($htmlFile, '.html');
            if (preg_match('/^(\d+)$/', $filename, $matches)) {
                $allProjects[] = ['id' => $matches[1], 'file' => $htmlFile];
            }
        }
    }
    
    if (empty($allProjects)) {
        return null;
    }
    
    // Sort by project ID (lowest first)
    usort($allProjects, function($a, $b) {
        return intval($a['id']) - intval($b['id']);
    });
    
    return $allProjects[0];
}

/**
 * Update HTML file with new donation using file locking
 */
function updateProjectHtml($htmlFile, $donation, $amountSats) {
    $lockFile = $htmlFile . '.lock';
    $fp = fopen($lockFile, 'w');
    if (!$fp || !flock($fp, LOCK_EX)) {
        logWebhook("Failed to acquire lock for $htmlFile", 'ERROR');
        return false;
    }
    
    try {
        $html = file_get_contents($htmlFile);
        if ($html === false) {
            logWebhook("Failed to read HTML file: $htmlFile", 'ERROR');
            return false;
        }
        logWebhook("Read HTML file OK, length: " . strlen($html), 'DEBUG');
        
        // Update current amount (match HTML template format with hyphens)
        if (preg_match('/<!-- current-amount -->([^<]+)<!-- end current-amount -->/', $html, $matches)) {
            // Remove commas and parse current amount
            $currentAmount = intval(str_replace(',', '', trim($matches[1])));
            $newAmount = $currentAmount + $amountSats;
            // Format with commas for readability
            $html = preg_replace(
                '/<!-- current-amount -->[^<]+<!-- end current-amount -->/',
                "<!-- current-amount -->" . number_format($newAmount) . "<!-- end current-amount -->",
                $html
            );
        }

        
        // Add to recent donations list (keep last 10)
        $msgHtml = !empty($donation['donor_message'])
            ? "\n                <span class=\"donation-message\">" . htmlspecialchars($donation['donor_message']) . "</span>"
            : '';
        $donationHtml = sprintf(
            "            <li>\n                <strong>%s</strong> donated <strong>%d sats</strong>\n                <span class=\"donation-time\">%s</span>%s\n            </li>\n",
            htmlspecialchars($donation['donor_name']),
            $amountSats,
            date('M j, Y'),
            $msgHtml
        );
        
        if (preg_match('/<!-- recent_donations -->(.*?)<!-- end recent_donations -->/s', $html, $matches)) {
            $existingDonations = $matches[1];
            // Add new donation at the top
            $newDonations = $donationHtml . $existingDonations;
            
            $newDonations = trim($newDonations) . "\n        ";
            
            $html = preg_replace(
                '/<!-- recent_donations -->.*?<!-- end recent_donations -->/s',
                "<!-- recent_donations -->\n        " . $newDonations . "<!-- end recent_donations -->",
                $html
            );
        }
        
        // Write atomically
        $tempFile = $htmlFile . '.tmp';
        $written = file_put_contents($tempFile, $html);
        if ($written === false) {
            logWebhook("Failed to write temp file: $tempFile", 'ERROR');
            return false;
        }
        logWebhook("Wrote temp file OK ($written bytes)", 'DEBUG');
        
        if (!rename($tempFile, $htmlFile)) {
            logWebhook("Failed to rename $tempFile to $htmlFile", 'ERROR');
            @unlink($tempFile);
            return false;
        }
        logWebhook("Renamed temp file to $htmlFile OK", 'DEBUG');
        
        return true;
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
        @unlink($lockFile);
    }
}

/**
 * Process project donation confirmation
 */
function processProjectDonation($donation, $foundIndex, $webhookData) {
    logWebhook("Processing PROJECT donation for project: " . $donation['project_id'], 'DEBUG');
    
    // Find project HTML file - use username from pending donation if available
    $projectInfo = findProjectHtmlFile($donation['project_id'], $donation['username'] ?? null);
    
    if (!$projectInfo) {
        logWebhook("Project file not found for project: " . $donation['project_id'], 'ERROR');
        return false;
    }
    
    // If project already completed (race condition — two donors crossed the goal simultaneously),
    // just update the completed file's balance directly. No redirect.
    if ($projectInfo['completed']) {
        logWebhook("Project {$donation['project_id']} already completed — updating completed file balance");
    }
    
    $amountSats = intval($donation['amount_sats']);
    
    // Update HTML file with donation
    if (!updateProjectHtml($projectInfo['file'], $donation, $amountSats)) {
        logWebhook("Failed to update project HTML file", 'ERROR');
        return false;
    }

    // --- Goal-reached check ---
    // Fiat goal (goal-currency + goal-fiat-amount): convert to sats at live rate and compare.
    // Legacy sats-only (target-amount): compare directly.
    $htmlContent = file_get_contents($projectInfo['file']);
    $currentAmount     = 0;
    $targetAmount      = 0;
    $goalCurrency_gc   = '';
    $goalFiatAmount_gc = 0.0;
    if (preg_match('/<!-- current-amount -->([^<]+)<!-- end current-amount -->/', $htmlContent, $m)) {
        $currentAmount = intval(str_replace(',', '', trim($m[1])));
    }
    if (preg_match('/<!-- target-amount -->([^<]+)<!-- end target-amount -->/', $htmlContent, $m)) {
        $targetAmount = intval(str_replace(',', '', trim($m[1])));
    }
    if (preg_match('/<!-- goal-currency -->([^<]+)<!-- end goal-currency -->/', $htmlContent, $m)) {
        $goalCurrency_gc = trim($m[1]);
    }
    if (preg_match('/<!-- goal-fiat-amount -->([^<]+)<!-- end goal-fiat-amount -->/', $htmlContent, $m)) {
        $goalFiatAmount_gc = (float)trim($m[1]);
    }

    $goalReached = false;
    if ($goalCurrency_gc && $goalFiatAmount_gc > 0) {
        // Fiat goal: convert to sats at today's live rate
        $rates_gc    = whGetFxRates();
        $goalSats_gc = whFiatToSats($goalFiatAmount_gc, $goalCurrency_gc, $rates_gc);
        if ($goalSats_gc > 0) {
            $goalReached = ($currentAmount >= $goalSats_gc);
            logWebhook("Goal check: currentSats=$currentAmount >= goalSats=$goalSats_gc (from $goalFiatAmount_gc $goalCurrency_gc) => " . ($goalReached ? 'REACHED' : 'not yet'), 'DEBUG');
        } else {
            logWebhook("Goal check: FX rate unavailable, skipping completion check", 'WARNING');
        }
    } elseif ($targetAmount > 0) {
        // Legacy sats-only target
        $goalReached = ($currentAmount >= $targetAmount);
        logWebhook("Goal check (sats): currentSats=$currentAmount >= targetSats=$targetAmount => " . ($goalReached ? 'REACHED' : 'not yet'), 'DEBUG');
    }

    if ($goalReached) {
        $username    = $projectInfo['username'];
        $completedId = $donation['project_id'];
        logWebhook("Goal reached for project $completedId (user: $username). currentSats=$currentAmount goalFiat=$goalFiatAmount_gc $goalCurrency_gc");

        // Move to completed/
        $completedDir = PROJECTS_DIR . '/' . $username . '/completed';
        if (!is_dir($completedDir)) mkdir($completedDir, 0755, true);
        $completedDest = $completedDir . '/' . $completedId . '.html';
        if (rename($projectInfo['file'], $completedDest)) {
            logWebhook("Moved $completedId.html to completed/ for $username");
            // Mark status as completed inside the file so the fundraiser page disables donations
            $completedHtml = file_get_contents($completedDest);
            if ($completedHtml !== false) {
                $completedHtml = preg_replace(
                    '/<!-- status -->.*?<!-- end status -->/s',
                    '<!-- status -->completed<!-- end status -->',
                    $completedHtml
                );
                file_put_contents($completedDest, $completedHtml);
            }
        } else {
            logWebhook("Failed to move $completedId.html to completed/", 'ERROR');
        }

        // Find next queued project for this recipient (lowest numbered remaining)
        $nextFiles = glob(PROJECTS_DIR . '/' . $username . '/active/*.html') ?: [];
        $nextProjectFile = null;
        $lowestNum = PHP_INT_MAX;
        foreach ($nextFiles as $f) {
            if (preg_match('/\/(\d+)\.html$/', $f, $nm)) {
                if (intval($nm[1]) < $lowestNum) {
                    $lowestNum = intval($nm[1]);
                    $nextProjectFile = $f;
                }
            }
        }

        // Log overpayment (not carried over — shown on completed project page instead)
        if ($targetAmount > 0 && $currentAmount > $targetAmount) {
            logWebhook("Overpayment of " . ($currentAmount - $targetAmount) . " sats on project $completedId — shown on project page");
        }
        if ($nextProjectFile) {
            logWebhook("Next project now active: " . basename($nextProjectFile));
        } else {
            logWebhook("No next project queued for $username");
        }
    }
    // --- End goal-reached check ---

    // Remove from pending
    $projectPending = loadJsonData(PROJECT_DONATIONS_DIR . '/pending.json');
    array_splice($projectPending, $foundIndex, 1);
    saveJsonData(PROJECT_DONATIONS_DIR . '/pending.json', $projectPending);
    
    // Log to transaction ledger (append-only record)
    // One timestamp for the ledger and the donor profile: reconcile.py matches them on it,
    // and a separate date() call can tick over during the auth lookup (2026-12-06).
    $confirmedAt = date('Y-m-d H:i:s');
    $ledgerEntry = [
        'timestamp' => $confirmedAt,
        'type' => 'project_donation',
        'project_id' => $donation['project_id'],
        'donation_id' => $donation['donation_id'],
        'donor_username' => !empty($donation['donor_verified']) ? ($donation['donor_username'] ?? null) : null,
        'donor_user_id' => !empty($donation['donor_verified']) ? ($donation['donor_user_id'] ?? null) : null,
        'donor_name' => $donation['donor_name'],
        'donor_message' => $donation['donor_message'] ?? '',
        'recipient_username' => $projectInfo['username'] ?? null,
        'amount_sats' => $amountSats,
        'payment_hash' => $donation['payment_hash']
    ];
    
    $ledgerFile = DATA_DIR . '/transaction-ledger.json';
    $ledger = loadJsonData($ledgerFile);
    if (!isset($ledger['transactions'])) {
        $ledger['transactions'] = [];
    }
    $ledger['transactions'][] = $ledgerEntry;
    saveJsonData($ledgerFile, $ledger);

    // Also write directly to donor's profile so profile page needs no ledger scan
    $donorUsername = !empty($donation['donor_verified']) ? ($donation['donor_username'] ?? null) : null;
    $donorUserId   = !empty($donation['donor_verified']) ? ($donation['donor_user_id'] ?? null) : null;
    if ($donorUsername) {
        $profileFile = wh_ensureDonorProfileFile($donorUserId, $donorUsername);
        if ($profileFile) {
            $profileData = json_decode(file_get_contents($profileFile), true) ?: [];
            if (!isset($profileData['donations_made'])) $profileData['donations_made'] = [];
            $profileData['donations_made'][] = [
                'timestamp'    => $confirmedAt,
                'donation_id'  => $donation['donation_id'],
                'project_id'   => $donation['project_id'],
                'recipient'    => $projectInfo['username'] ?? null,
                'amount_sats'  => $amountSats,
                'donor_name'   => $donation['donor_name'],
                'donor_message' => $donation['donor_message'] ?? '',
            ];
            file_put_contents($profileFile, json_encode($profileData, JSON_PRETTY_PRINT));
            logWebhook("Appended donation to donor profile: $donorUsername");
        } else {
            logWebhook("Could not append donation to donor profile for $donorUsername — invalid or conflicting donor identity", 'WARNING');
        }
    }

    logWebhook("Project donation confirmed: {$amountSats} sats to project {$donation['project_id']}");
    return true;
}

/**
 * Process sponsorship payment confirmation
 */
function processSponsorshipPayment($payment, $foundIndex, $webhookData) {
    $recipient       = $payment['recipient'];
    $sponsorUsername = $payment['sponsor_username'];
    $amountSats      = (int)$payment['amount_sats'];
    $month           = $payment['month'] ?? date('Y-m');
    logWebhook("Processing SPONSORSHIP payment: {$amountSats} sats from {$sponsorUsername} to {$recipient} ({$month})", 'DEBUG');

    // Update group member record
    $slug      = preg_replace('/[^a-z0-9_\-]/', '', strtolower($recipient));
    $groupFile = SPONSORSHIP_GROUPS_DIR . '/' . $slug . '.json';
    if (!file_exists($groupFile)) {
        logWebhook("Sponsorship group file not found for {$recipient}", 'ERROR');
    } else {
        $group   = json_decode(file_get_contents($groupFile), true);
        $members = $group['members'] ?? [];
        $idx     = -1;
        foreach ($members as $i => $m) {
            if (($m['username'] ?? '') === $sponsorUsername) { $idx = $i; break; }
        }
        if ($idx === -1) {
            logWebhook("Sponsor {$sponsorUsername} not found in group {$recipient} — recording payment anyway", 'WARNING');
        } else {
            if (!isset($members[$idx]['payments'])) $members[$idx]['payments'] = [];
            $members[$idx]['payments'][] = [
                'date'        => date('Y-m-d'),
                'month'       => $month,
                'amount_sats' => $amountSats,
                'slots'       => $payment['slots'],
            ];
            $members[$idx]['last_paid']       = date('Y-m-d');
            $members[$idx]['last_paid_month'] = $month;
            $group['members'] = $members;
            file_put_contents($groupFile, json_encode($group, JSON_PRETTY_PRINT));
            logWebhook("Updated last_paid and payments[] for {$sponsorUsername} in group {$recipient}");
        }
    }

    // Remove from pending
    $spPending = loadJsonData(SPONSORSHIP_PAY_DIR . '/pending.json');
    array_splice($spPending, $foundIndex, 1);
    saveJsonData(SPONSORSHIP_PAY_DIR . '/pending.json', $spPending);

    // Append to transaction ledger
    $ledger = loadJsonData(DATA_DIR . '/transaction-ledger.json');
    if (!isset($ledger['transactions'])) $ledger['transactions'] = [];
    $ledger['transactions'][] = [
        'timestamp'        => date('Y-m-d H:i:s'),
        'type'             => 'sponsorship_payment',
        'recipient'        => $recipient,
        'sponsor_username' => $sponsorUsername,
        'sponsor_name'     => $payment['sponsor_name'],
        'slots'            => $payment['slots'],
        'month'            => $month,
        'amount_sats'      => $amountSats,
        'payment_hash'     => $payment['payment_hash'],
    ];
    saveJsonData(DATA_DIR . '/transaction-ledger.json', $ledger);

    logWebhook("Sponsorship payment confirmed: {$amountSats} sats from {$sponsorUsername} to {$recipient}");
    return true;
}

/**
 * Process site income donation confirmation (legacy system)
 */
function processSiteIncomeDonation($matchedDonation, $foundIndex, $webhookData) {
    logWebhook("Processing SITE INCOME donation", 'DEBUG');
    
    // Load site income data
    $pending = loadJsonData(SITE_INCOME_DIR . '/pending.json');
    $donations = loadJsonData(SITE_INCOME_DIR . '/site-income.json');
    $totals = loadJsonData(SITE_INCOME_DIR . '/totals.json');
    
    // Move from pending to confirmed donations
    $confirmedDonation = $matchedDonation;
    $confirmedDonation['confirmed_at'] = date('Y-m-d H:i:s');
    $confirmedDonation['webhook_data'] = $webhookData;
    
    // Check if this is a system distribution
    if (strtolower(trim($confirmedDonation['donor_name'])) === 'system') {
        $confirmedDonation['is_system_distribution'] = true;
        $confirmedDonation['distribution_type'] = 'operating_account';
        logWebhook("Marked as system distribution: {$confirmedDonation['amount_sats']} sats");
    }
    
    // Add to donations array
    $donations[] = $confirmedDonation;
    
    // Remove from pending array
    array_splice($pending, $foundIndex, 1);
    
    // Update totals
    $totals['total_donations']++;
    $totals['total_amount_sats'] += intval($confirmedDonation['amount_sats']);
    $totals['last_updated'] = date('Y-m-d H:i:s');
    
    // Update monthly totals
    $month = date('Y-m', strtotime($confirmedDonation['confirmed_at']));
    if (!isset($totals['monthly_totals'][$month])) {
        $totals['monthly_totals'][$month] = [
            'count' => 0,
            'amount_sats' => 0
        ];
    }
    $totals['monthly_totals'][$month]['count']++;
    $totals['monthly_totals'][$month]['amount_sats'] += intval($confirmedDonation['amount_sats']);
    
    // Save all data
    $success = true;
    $success &= saveJsonData(SITE_INCOME_DIR . '/pending.json', $pending);
    $success &= saveJsonData(SITE_INCOME_DIR . '/site-income.json', $donations);
    $success &= saveJsonData(SITE_INCOME_DIR . '/totals.json', $totals);
    
    if ($success) {
        // Site income confirmations not logged - "kitty" money until distributed
        
        logWebhook("Site income donation confirmed: " . $confirmedDonation['donor_name']);
        return true;
    } else {
        logWebhook("Failed to save site income donation data", 'ERROR');
        return false;
    }
}

/**
 * Fetch recent payments from a recipient's Coinos wallet (read-only API key).
 */
function wh_coinosGetPayments($apiKey) {
    $ch = curl_init('https://coinos.io/api/payments');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $apiKey, 'Accept: application/json'],
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!$resp || $code !== 200) return null;
    $data = json_decode($resp, true);
    return is_array($data['payments'] ?? null) ? $data['payments'] : null;
}

/**
 * Fallback for Coinos internal payments whose webhook arrives without our secret
 * (and with a Coinos-generated mirror invoice hash). Verify the exact payment
 * against the recipient's Coinos wallet before applying it.
 */
function tryVerifySponsorshipWithoutSecret($webhookData) {
    $hash   = isset($webhookData['hash']) && is_string($webhookData['hash']) ? $webhookData['hash'] : '';
    $amount = isset($webhookData['amount']) ? (int)$webhookData['amount'] : 0;
    if ($hash === '' || $amount <= 0) return false;

    $spPending = loadJsonData(SPONSORSHIP_PAY_DIR . '/pending.json');
    foreach ($spPending as $index => $payment) {
        if ((int)($payment['amount_sats'] ?? 0) !== $amount) continue;
        $createdAt = strtotime(($payment['created_at'] ?? '') . ' UTC');
        if (!$createdAt || time() - $createdAt > 86400) continue;

        $recipient     = $payment['recipient'] ?? '';
        $dueMonth      = $payment['month'] ?? '';
        $recipientSlug = preg_replace('/[^a-z0-9_\-]/', '', strtolower($recipient));
        $files         = glob(DS_DATA_DIR . '/profiles/*-' . $recipientSlug . '.txt') ?: [];
        if (!$files) continue;
        $rp     = json_decode(file_get_contents($files[0]), true);
        $apiKey = $rp['coinos_api_key'] ?? '';
        if (!$apiKey) continue;

        $payments = wh_coinosGetPayments($apiKey);
        if ($payments === null) continue;
        foreach ($payments as $cp) {
            if (empty($cp['confirmed'])) continue;
            if ((int)($cp['amount'] ?? 0) !== $amount) continue;
            if (($cp['hash'] ?? '') !== $hash) continue;
            $memo = (string)($cp['memo'] ?? '');
            if ($dueMonth !== '' && strpos($memo, 'Sponsorship ' . $dueMonth) !== 0) continue;
            $cpCreated = (int)($cp['created'] ?? 0);
            if ($cpCreated > 0 && ($cpCreated / 1000) < $createdAt - 300) continue;

            logWebhook("Verified sponsorship payment with Coinos without webhook secret: {$amount} sats from " . ($payment['sponsor_username'] ?? 'unknown') . " to {$recipient}", 'WARNING');
            return processSponsorshipPayment($payment, $index, $webhookData);
        }
    }
    return false;
}

// Main webhook processing
try {
    // Get raw POST data
    $rawPayload = file_get_contents('php://input');
    logWebhook("Webhook received, payload length: " . strlen($rawPayload), 'DEBUG');
    
    // Parse JSON payload
    $webhookData = json_decode($rawPayload, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        logWebhook("Invalid JSON payload: " . json_last_error_msg(), 'ERROR');
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON']);
        exit;
    }

    // Verify secret — Coinos sends it in the body, not as an HTTP header.
    // Some internal Coinos payments omit it; verify those against Coinos directly.
    $secretOk = isset($webhookData['secret']) && is_string($webhookData['secret']) && hash_equals(WEBHOOK_SECRET, $webhookData['secret']);
    if (!$secretOk) {
        logWebhook("Missing or invalid webhook secret", 'ERROR');
        if (tryVerifySponsorshipWithoutSecret($webhookData)) {
            logWebhook("Webhook processed successfully");
            echo json_encode(['success' => true, 'message' => 'Payment confirmed']);
            exit;
        }
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    logWebhook("Webhook data parsed: [secret redacted]", 'DEBUG');
    
    // Process payment confirmation
    if (processPaymentConfirmation($webhookData)) {
        logWebhook("Webhook processed successfully");
        echo json_encode(['success' => true, 'message' => 'Payment confirmed']);
    } else {
        logWebhook("Webhook processing failed", 'WARNING');
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Processing failed']);
    }
    
} catch (Exception $e) {
    logWebhook("Webhook error: " . $e->getMessage(), 'ERROR');
    http_response_code(500);
    echo json_encode(['error' => 'Internal server error']);
}

/**
 * Write confirmed donation directly to accounts file (no scanning needed!)
 */
function writeToAccounts($donation, $project, $confirmedDonation) {
    try {
        // Create accounts entry directly from webhook data
        $accountEntry = [
            'id' => 'TX-' . date('Y') . '-' . uniqid(),
            'timestamp' => $confirmedDonation['confirmed_at'],
            'type' => 'project_donation',
            'amount_sats' => intval($donation['amount_sats']),
            'project_id' => $project['project_id'],
            'donor_name' => $donation['donor_name'] ?? 'Anonymous',
            'donor_message' => $donation['donor_message'] ?? '',
            'recipient_name' => $project['recipient_name'],
            'payment_method' => 'lightning',
            'invoice_id' => $donation['donation_id'] ?? null,
            'notes' => 'Direct to ' . $project['title'] . ' project',
            'system' => 'project-donations',
            'processed_by' => 'system',
            'confirmed_at' => $confirmedDonation['confirmed_at'],
            'created_at' => $donation['created_at'] ?? $confirmedDonation['confirmed_at']
        ];
        
        // Append to simple accounts ledger file
        $accountsFile = DATA_DIR . "/accounts-ledger.json";
        
        // Load existing accounts
        $accounts = [];
        if (file_exists($accountsFile)) {
            $content = @file_get_contents($accountsFile);
            if ($content !== false) {
                $accounts = json_decode($content, true) ?: [];
            }
        }
        
        // Add new entry
        $accounts[] = $accountEntry;
        
        // Keep last 10000 entries (performance management)
        if (count($accounts) > 10000) {
            $accounts = array_slice($accounts, -10000);
        }
        
        // Save atomically
        $tempFile = $accountsFile . '.tmp';
        if (file_put_contents($tempFile, json_encode($accounts, JSON_PRETTY_PRINT), LOCK_EX)) {
            rename($tempFile, $accountsFile);
            logWebhook("Added to accounts: {$donation['amount_sats']} sats to {$project['project_id']}");
        } else {
            logWebhook("Failed to write to accounts file", 'WARNING');
        }
        
    } catch (Exception $e) {
        logWebhook("Accounts write error: " . $e->getMessage(), 'WARNING');
        // Never fail webhook for this
    }
}
