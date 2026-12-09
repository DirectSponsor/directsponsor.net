<?php
// DirectSponsor Data Directory Configuration
define('DS_DATA_DIR', getenv('DS_USERDATA') ?: '/var/www/directsponsor.net/userdata');
define('PROJECTS_DIR', DS_DATA_DIR . '/projects');
define('FX_CACHE_FILE', DS_DATA_DIR . '/fx-rates.json');
define('FX_CACHE_TTL', 3600); // seconds — refresh rates once per hour

function httpGet($url, $timeout = 5) {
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

/** Read the FX cache file. Returns null when it is missing or unreadable. Never fetches. */
function readFxCache() {
    if (!file_exists(FX_CACHE_FILE)) return null;
    $data = json_decode(@file_get_contents(FX_CACHE_FILE), true);
    return is_array($data) ? $data : null;
}

/**
 * FX rates, cached for one hour. With $allowFetch false this reads the cache only
 * and never touches the network, so a page load cannot wait on the price APIs.
 */
function getFxRates($allowFetch = true) {
    static $mem = null;
    if ($mem !== null) return $mem;
    $stale = readFxCache();
    if ($stale && isset($stale['updated']) && (time() - $stale['updated']) < FX_CACHE_TTL) {
        $mem = $stale;
        return $mem;
    }
    if (!$allowFetch) {
        // No memo here: a later call in the same request must still be able to fetch.
        return $stale ?: ['updated' => 0, 'btc_usd' => 0, 'usd_rates' => []];
    }
    // Fetch BTC/USD price
    $btcUsd = 0;
    $raw = httpGet('https://mempool.space/api/v1/prices');
    if ($raw) { $j = json_decode($raw, true); $btcUsd = (float)($j['USD'] ?? 0); }
    // Fetch all fiat rates relative to USD (free CDN-hosted API, no key required)
    $usdRates = [];
    $raw2 = httpGet('https://cdn.jsdelivr.net/npm/@fawazahmed0/currency-api@latest/v1/currencies/usd.json');
    if ($raw2) { $j2 = json_decode($raw2, true); $usdRates = $j2['usd'] ?? []; }
    if ($btcUsd > 0 && !empty($usdRates)) {
        $new = ['updated' => time(), 'btc_usd' => $btcUsd, 'usd_rates' => $usdRates];
        $tmp = FX_CACHE_FILE . '.tmp';
        if (@file_put_contents($tmp, json_encode($new)) !== false) { @rename($tmp, FX_CACHE_FILE); }
        $mem = $new;
    } else {
        $mem = $stale ?: ['updated' => 0, 'btc_usd' => 0, 'usd_rates' => []];
    }
    return $mem;
}

function fiatToSats($amount, $currency, $rates) {
    $btcUsd = (float)($rates['btc_usd'] ?? 0);
    if ($btcUsd <= 0 || $amount <= 0) return 0;
    $cur = strtolower(trim($currency));
    if ($cur === 'usd') {
        $usdAmount = (float)$amount;
    } else {
        $rate = (float)($rates['usd_rates'][$cur] ?? 0); // units of currency per 1 USD
        if ($rate <= 0) return 0;
        $usdAmount = (float)$amount / $rate;
    }
    return (int)round($usdAmount / $btcUsd * 100000000);
}

/**
 * Fundraiser API v2 - Simplified
 * 
 * Directory structure: /projects/username/001.html, /projects/username/002.html, etc.
 * Active project = lowest numbered HTML file in user's directory
 * Completed projects in: /projects/username/completed/
 */

function extractByComments($html, $tag, $default = '') {
    $pattern = '/<!-- ' . preg_quote($tag, '/') . ' -->(.*?)<!-- end ' . preg_quote($tag, '/') . ' -->/s';
    if (preg_match($pattern, $html, $matches)) {
        return trim($matches[1]);
    }
    return $default;
}

function parseRecentDonations($html) {
    $block = extractByComments($html, 'recent_donations', '');
    if (!$block) return [];
    $donations = [];
    preg_match_all('/<li>(.*?)<\/li>/s', $block, $items);
    foreach ($items[1] as $item) {
        $name   = '';
        $amount = 0;
        $date   = '';
        if (preg_match('/<strong>([^<]+)<\/strong>\s*donated\s*<strong>(\d+)\s*sats<\/strong>/i', $item, $m)) {
            $name   = trim($m[1]);
            $amount = (int)$m[2];
        }
        if (preg_match('/<span[^>]*class=["\']donation-time["\'][^>]*>([^<]+)<\/span>/i', $item, $m)) {
            $date = trim($m[1]);
        }
        $message = '';
        if (preg_match('/<span[^>]*class=["\']donation-message["\'][^>]*>([^<]+)<\/span>/i', $item, $m)) {
            $message = trim($m[1]);
        }
        if ($amount > 0) {
            $donations[] = ['note' => $name ?: 'Anonymous', 'amount' => $amount, 'date' => $date, 'donor_message' => $message];
        }
    }
    return $donations;
}

function parseProjectFromHTML($htmlFile, $projectId) {
    $html = file_get_contents($htmlFile);
    if ($html === false) {
        return null;
    }
    
    // Extract owner from HTML comment
    $owner = null;
    if (preg_match('/<!-- OWNER: ([^\s]+) -->/', $html, $matches)) {
        $owner = $matches[1];
    }
    
    // Get current amount directly from HTML file (NOT from ledger)
    $currentAmount = (int)str_replace(',', '', extractByComments($html, 'current-amount', '0'));
    
    // Extract data using comment tags
    return [
        'project_id' => $projectId,
        'title' => extractByComments($html, 'title', 'Untitled Project'),
        'description' => extractByComments($html, 'description', ''),
        'full_description' => extractByComments($html, 'full-description', ''),
        'recipient_user_id' => extractByComments($html, 'recipient-name', ''),
        'recipient_name' => extractByComments($html, 'recipient-name', ''),
        'target_amount' => (int)str_replace(',', '', extractByComments($html, 'target-amount', '0')),
        'current_amount' => $currentAmount, // Live balance from donations
        'currency' => 'sats',
        'category' => extractByComments($html, 'category', 'General'),
        'status' => extractByComments($html, 'status', 'active'),
        'promote' => extractByComments($html, 'promote', 'no') === 'yes' ? 'yes' : 'no',
        'created_date' => time(),
        'last_updated' => filemtime($htmlFile),
        'lightning_address' => extractByComments($html, 'lightning-address', ''),
        'website_url' => extractByComments($html, 'website-url', ''),
        'image_url' => extractByComments($html, 'image-url', ''),
        'location' => extractByComments($html, 'location', ''),
        'owner' => $owner,
        'filename' => basename($htmlFile),
        'recent_donations'  => parseRecentDonations($html),
        'goal_currency'     => extractByComments($html, 'goal-currency', ''),
        'goal_fiat_amount'  => (float)extractByComments($html, 'goal-fiat-amount', '0'),
    ];
}

function convertToFundraiserFormat($projectData) {
    // Build direct URL to project HTML file
    $projectUrl = '/projects/' . ($projectData['owner'] ?? 'unknown') . '/' . $projectData['project_id'] . '.html';

    // Resolve goal in sats: use fiat goal if set, otherwise fall back to stored sats target
    $goalCurrency   = trim($projectData['goal_currency'] ?? '');
    $goalFiatAmount = (float)($projectData['goal_fiat_amount'] ?? 0);
    $targetSats     = (int)($projectData['target_amount'] ?? 0);
    if ($goalCurrency && $goalFiatAmount > 0) {
        $rates    = getFxRates();
        $calcSats = fiatToSats($goalFiatAmount, $goalCurrency, $rates);
        if ($calcSats > 0) $targetSats = $calcSats;
    }

    return [
        'id' => $projectData['project_id'],
        'url' => $projectUrl, // Direct link to standalone HTML file
        'title' => $projectData['title'],
        'tagline' => substr($projectData['description'], 0, 100) . '...',
        'description' => $projectData['description'],
        'story' => $projectData['full_description'] ?: $projectData['description'],
        'owner_user_id' => $projectData['owner'] ?? 'Anonymous',
        'goal_amount' => $targetSats,
        'goal_currency'    => $goalCurrency,
        'goal_fiat_amount' => $goalFiatAmount,
        'current_amount' => $projectData['current_amount'] ?? 0,
        'currency' => $projectData['currency'] ?? 'sats',
        'category' => $projectData['category'] ?? 'General',
        'type' => 'one-time',
        'status' => $projectData['status'] ?? 'active',
        'promote' => $projectData['promote'] ?? 'no',
        'created_date' => $projectData['created_date'] ?? time(),
        'last_updated' => $projectData['last_updated'] ?? null,
        'lightning_address' => $projectData['lightning_address'] ?? null,
        'website_url' => $projectData['website_url'] ?? null,
        'image_url' => $projectData['image_url'] ?: null,
        'hero_image' => null,
        'verification' => ['verified' => true, 'verified_by' => 'admin'],
        'recent_donations' => $projectData['recent_donations'] ?? [],
        'updates' => [],
        'contact_info' => [
            'location' => $projectData['location'] ?? null
        ],
        'filename' => $projectData['filename'] ?? null
    ];
}

/**
 * Get active project for a user (lowest numbered HTML file)
 */
function getActiveProjectForUser($username) {
    $userDir = PROJECTS_DIR . '/' . $username;
    if (!is_dir($userDir)) {
        return null;
    }
    
    $htmlFiles = glob($userDir . '/active/*.html');
    $projectNumbers = [];
    
    foreach ($htmlFiles as $file) {
        if (preg_match('/\/(\d+)\.html$/', $file, $matches)) {
            $projectNumbers[$matches[1]] = $file;
        }
    }
    
    if (empty($projectNumbers)) {
        return null;
    }
    
    ksort($projectNumbers); // Sort by project number
    $lowestNumber = key($projectNumbers);
    return [$lowestNumber, $projectNumbers[$lowestNumber]];
}

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

$action = $_GET['action'] ?? '';

if ($action === 'price') {
    // BTC/USD price only, for the donate modal's USD hint. Same 1-hour cache as the
    // goals, and this is the request allowed to refresh it.
    $rates = getFxRates();
    echo json_encode([
        'success' => true,
        'btc_usd' => (float)($rates['btc_usd'] ?? 0),
        'updated' => (int)($rates['updated'] ?? 0),
    ]);

} else if ($action === 'list') {
    // List all active projects (one per user - lowest numbered)
    try {
        $projects = [];
        
        if (is_dir(PROJECTS_DIR)) {
            $userDirs = glob(PROJECTS_DIR . '/*', GLOB_ONLYDIR);
            foreach ($userDirs as $userDir) {
                $username = basename($userDir);
                
                // Skip special directories
                if (in_array($username, ['completed', 'images', 'img'])) continue;
                
                // Get active project (lowest numbered)
                $activeProject = getActiveProjectForUser($username);
                if ($activeProject) {
                    list($projectId, $projectFile) = $activeProject;
                    $projectData = parseProjectFromHTML($projectFile, $projectId);
                    if ($projectData && ($projectData['status'] ?? '') !== 'hidden') {
                        $projects[] = convertToFundraiserFormat($projectData);
                    }
                }
            }
        }
        
        echo json_encode([
            'success' => true,
            'fundraisers' => $projects
        ]);
        
    } catch (Exception $e) {
        echo json_encode([
            'success' => false,
            'error' => 'Failed to load projects: ' . $e->getMessage()
        ]);
    }
} else if ($action === 'get') {
    // Get specific project by ID (searches all users, or specific user if username given)
    $fundraiserId = preg_replace('/[^a-z0-9_-]/i', '', $_GET['id'] ?? '');
    $hintUsername = preg_replace('/[^a-z0-9_-]/i', '', $_GET['username'] ?? '');
    
    if (!$fundraiserId) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Fundraiser ID required'
        ]);
        exit;
    }
    
    try {
        $projectData = null;
        
        if (is_dir(PROJECTS_DIR)) {
            if ($hintUsername) {
                // Check active/ first, then completed/ for the hinted user only
                foreach (['active', 'completed'] as $subdir) {
                    $projectFile = PROJECTS_DIR . '/' . $hintUsername . '/' . $subdir . '/' . $fundraiserId . '.html';
                    if (file_exists($projectFile)) {
                        $projectData = parseProjectFromHTML($projectFile, $fundraiserId);
                        break;
                    }
                }
            } else {
                // No username hint — search all user active/ directories only
                $userDirs = glob(PROJECTS_DIR . '/*', GLOB_ONLYDIR);
                foreach ($userDirs as $userDir) {
                    $username = basename($userDir);
                    if (in_array($username, ['completed', 'images', 'img'])) continue;
                    $projectFile = $userDir . '/active/' . $fundraiserId . '.html';
                    if (file_exists($projectFile)) {
                        $projectData = parseProjectFromHTML($projectFile, $fundraiserId);
                        if ($projectData) break;
                    }
                }
            }
        }
        
        if (!$projectData) {
            http_response_code(404);
            echo json_encode([
                'success' => false,
                'error' => 'Fundraiser not found'
            ]);
            exit;
        }
        
        $fundraiser = convertToFundraiserFormat($projectData);

        // BTC/USD for the donate modal's dollar hint, from the cache only. A stale cache
        // must not hold the page for up to ten seconds; the modal refreshes it with
        // action=price when it opens. 0 means no hint until then.
        $cachedFx = getFxRates(false);
        $fundraiser['btc_usd'] = (float)($cachedFx['btc_usd'] ?? 0);

        echo json_encode([
            'success' => true,
            'fundraiser' => $fundraiser
        ]);
        
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode([
            'success' => false,
            'error' => 'Failed to load fundraiser: ' . $e->getMessage()
        ]);
    }
} else if ($action === 'user_projects') {
    // Get all projects (active + completed) for a specific user
    $username = preg_replace('/[^a-z0-9_-]/i', '', $_GET['username'] ?? '');
    if (!$username) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Username required']);
        exit;
    }

    $userDir = PROJECTS_DIR . '/' . $username;
    if (!is_dir($userDir)) {
        echo json_encode(['success' => true, 'active' => [], 'completed' => []]);
        exit;
    }

    $active = [];
    foreach (glob($userDir . '/active/*.html') ?: [] as $file) {
        if (preg_match('/\/(\d+)\.html$/', $file, $m)) {
            $p = parseProjectFromHTML($file, $m[1]);
            if ($p) $active[] = convertToFundraiserFormat($p);
        }
    }

    $completed = [];
    foreach (glob($userDir . '/completed/*.html') ?: [] as $file) {
        if (preg_match('/\/(\d+)\.html$/', $file, $m)) {
            $p = parseProjectFromHTML($file, $m[1]);
            if ($p) $completed[] = convertToFundraiserFormat($p);
        }
    }

    echo json_encode(['success' => true, 'active' => $active, 'completed' => $completed]);

} else {
    http_response_code(400);
    echo json_encode([
        'success' => false,
        'error' => 'Invalid action. Supported actions: list, get, user_projects, price'
    ]);
}
?>
