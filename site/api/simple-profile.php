<?php
// DirectSponsor Data Directory Configuration
define('DS_DATA_DIR', getenv('DS_USERDATA') ?: '/var/www/directsponsor.net/userdata');
define('USERDATA_DIR', DS_DATA_DIR);

function nostr_build_kind0_content($profile, $username) {
    $meta = ['name' => $username, 'nip05' => $username . '@directsponsor.net'];
    if (!empty($profile['display_name']))      $meta['display_name'] = $profile['display_name'];
    if (!empty($profile['bio']))               $meta['about']        = trim(strip_tags($profile['bio']));
    if (!empty($profile['website']))           $meta['website']      = $profile['website'];
    if (!empty($profile['lightning_address'])) $meta['lud16']        = $profile['lightning_address'];
    if (!empty($profile['picture'])) {
        $pic = $profile['picture'];
        if (strpos($pic, 'http') !== 0) $pic = 'https://directsponsor.net' . $pic;
        $meta['picture'] = $pic;
    }
    return json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function nostr_publish_ws($event_json, $host, $port, $ssl = false) {
    $scheme = $ssl ? 'ssl' : 'tcp';
    $ctx = $ssl ? stream_context_create(['ssl' => [
        'verify_peer' => true, 'verify_peer_name' => true,
        'SNI_enabled' => true, 'peer_name' => $host,
    ]]) : null;
    $sock = $ctx
        ? @stream_socket_client("$scheme://$host:$port", $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $ctx)
        : @stream_socket_client("$scheme://$host:$port", $errno, $errstr, 5);
    if (!$sock) return false;
    $wsHost = $ssl ? $host : "$host:$port";
    $key = base64_encode(random_bytes(16));
    fwrite($sock, "GET / HTTP/1.1\r\nHost: $wsHost\r\nUpgrade: websocket\r\n"
        . "Connection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n");
    $resp = '';
    while (!feof($sock)) { $resp .= fread($sock, 1024); if (strpos($resp, "\r\n\r\n") !== false) break; }
    if (strpos($resp, '101') === false) { fclose($sock); return false; }
    $msg = '["EVENT",' . $event_json . ']';
    $len = strlen($msg); $mask = random_bytes(4); $masked = '';
    for ($i = 0; $i < $len; $i++) $masked .= chr(ord($msg[$i]) ^ ord($mask[$i % 4]));
    $frame = ($len <= 125) ? chr(0x81).chr(0x80|$len).$mask.$masked : chr(0x81).chr(0xFE).pack('n',$len).$mask.$masked;
    fwrite($sock, $frame);
    stream_set_timeout($sock, 2); fread($sock, 256); fclose($sock);
    return true;
}

$nostr_external_relays = require_once __DIR__ . '/nostr-relays.php';
require_once __DIR__ . '/nostr-nip65.php';

/**
 * DirectSponsor Simple Profile API
 * 
 * A lightweight profile management system for infrequently updated user data.
 * Designed to complement coins-balance.php with efficient sync strategy:
 * - Balance data = frequent updates, small files, sync often
 * - Profile data = rare updates, larger files, sync rarely
 * 
 * FILE STRUCTURE:
 * {
 *   "user_id": "12345",
 *   "level": 3,
 *   "username": "player123",
 *   "email": "",
 *   "joined_date": 1693334400,
 *   "settings": {
 *     "notifications": true,
 *     "theme": "default"
 *   },
 *   "stats": {
 *     "total_claims": 45,
 *     "total_games_played": 128,
 *     "total_won": 247.50
 *   },
 *   "roles": ["member"],
 *   "fundraiser_permissions": [],
 *   "public_profile": false,
 *   "last_profile_update": 1693334500
 * }
 * 
 * FEATURES:
 * - Simple read/write operations like nano
 * - Focused on infrequently updated data (level, settings, stats)
 * - Matches the simple architecture of balance system
 * - Minimal file I/O for sync efficiency
 * 
 * ENDPOINTS:
 * GET  ?action=profile        - Returns user profile data
 * POST ?action=update_profile - Updates profile fields
 * POST ?action=update_level   - Updates user level specifically
 * POST ?action=update_stats   - Updates user statistics
 * 
 * @author DirectSponsor Dev Team
 * @version 1.0
 * @date 2025-08-31
 */

require_once __DIR__ . '/jwt-verify.php';

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

/**
 * Find profile file by username (searches all profile files)
 * @param string $username Username to search for
 * @return string|null Path to profile file, or null if not found
 */
function findProfileByUsername($username) {
    $profilesDir = USERDATA_DIR . '/profiles';
    if (!is_dir($profilesDir)) {
        return null;
    }
    
    // Get all profile files
    $files = glob($profilesDir . '/*.txt');
    
    foreach ($files as $file) {
        $data = json_decode(file_get_contents($file), true);
        if ($data && isset($data['username']) && $data['username'] === $username) {
            return $file;
        }
    }
    
    return null;
}

/**
 * Search for profiles matching a partial username
 * @param string $query Partial username to search for
 * @param int $limit Maximum number of results (default 10)
 * @return array Array of matching profiles
 */
function searchProfiles($query, $limit = 10) {
    $profilesDir = USERDATA_DIR . '/profiles';
    if (!is_dir($profilesDir)) {
        return [];
    }
    
    $query = strtolower(trim($query));
    if (empty($query)) {
        return [];
    }
    
    $files = glob($profilesDir . '/*.txt');
    $matches = [];
    
    foreach ($files as $file) {
        $data = json_decode(file_get_contents($file), true);
        if (!$data || !isset($data['username'])) {
            continue;
        }
        
        $username = strtolower($data['username']);
        $userId = $data['user_id'] ?? '';
        
        // Check if query matches username or user_id (PHP 7.4 compatible)
        if (strpos($username, $query) !== false || strpos(strtolower($userId), $query) !== false) {
            $matches[] = [
                'user_id' => $data['user_id'],
                'username' => $data['username'],
                'display_name' => $data['display_name'] ?? $data['username'],
                'picture' => $data['picture'] ?? '',
                'roles' => $data['roles'] ?? ['member']
            ];
            
            if (count($matches) >= $limit) {
                break;
            }
        }
    }
    
    return $matches;
}

/**
 * Fetch profile data from auth server sync API
 * @param string $userId User ID
 * @return array|null Profile data from auth server, or null on failure
 */
function fetchProfileFromAuthServer($userId) {
    $authUrl = "https://auth.directsponsor.org/api/sync.php?action=get&user_id=" . urlencode($userId) . "&data_type=profile";
    
    // Use curl for better error handling
    $ch = curl_init($authUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    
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
 * Load user profile data with default structure
 * @param string $profileFile Path to profile file
 * @param string $userId User ID for default data
 * @param string $username Username hint for seeding new profiles (optional)
 * @return array Profile data structure
 */
function loadProfileData($profileFile, $userId, $username = '') {
    if (file_exists($profileFile)) {
        $data = json_decode(file_get_contents($profileFile), true);
        if ($data && is_array($data)) {
            // Ensure all required fields exist
            $data = array_merge([
                'user_id' => $userId,
                'level' => 1,
                'username' => '',
                'display_name' => '',
                'picture' => '',
                'email' => '',
                'bio' => '',
                'location' => '',
                'website' => '',
                'joined_date' => time(),
                'settings' => [
                    'notifications' => true,
                    'theme' => 'default'
                ],
                'stats' => [
                    'total_claims' => 0,
                    'total_games_played' => 0,
                    'total_won' => 0
                ],
                'roles' => ['member'],
                'fundraiser_permissions' => [],
                'public_profile' => false,
                'last_profile_update' => time()
            ], $data);
            // Backfill username if blank but a hint is available
            if (empty($data['username']) && !empty($username)) {
                $data['username'] = $username;
                if (empty($data['display_name'])) $data['display_name'] = $username;
                saveProfileData($profileFile, $data);
            }
            // Migrate legacy 'avatar' field to 'picture'
            if (!array_key_exists('picture', $data) && !empty($data['avatar'])) {
                $av = $data['avatar'];
                $data['picture'] = (strpos($av, 'uploaded:') === 0) ? substr($av, 9) : (strpos($av, 'http') === 0 ? $av : '');
                unset($data['avatar']);
                saveProfileData($profileFile, $data);
            }
            return $data;
        }
    }
    
    // LAZY LOADING: File doesn't exist locally, try fetching from auth server
    $authProfile = fetchProfileFromAuthServer($userId);
    if ($authProfile) {
        // Merge auth server data with default structure
        $data = array_merge([
            'user_id' => $userId,
            'level' => 1,
            'username' => $username,
            'display_name' => $authProfile['display_name'] ?? $authProfile['username'] ?? '',
            'picture' => $authProfile['picture'] ?? '',
            'email' => '',
            'bio' => $authProfile['bio'] ?? '',
            'location' => $authProfile['location'] ?? '',
            'website' => $authProfile['website'] ?? '',
            'joined_date' => time(),
            'settings' => [
                'notifications' => true,
                'theme' => 'default'
            ],
            'stats' => [
                'total_claims' => 0,
                'total_games_played' => 0,
                'total_won' => 0
            ],
            'roles' => ['member'],
            'fundraiser_permissions' => [],
            'public_profile' => false,
            'last_profile_update' => time()
        ]);
        
        // Cache the profile locally for future requests
        saveProfileData($profileFile, $data);
        
        return $data;
    }
    
    // Default structure for new users — seed with username if provided, then save
    $newProfile = [
        'user_id' => $userId,
        'level' => 1,
        'username' => $username,
        'display_name' => '',
        'picture' => '',
        'email' => '',
        'bio' => '',
        'location' => '',
        'website' => '',
        'joined_date' => time(),
        'settings' => [
            'notifications' => true,
            'theme' => 'default'
        ],
        'stats' => [
            'total_claims' => 0,
            'total_games_played' => 0,
            'total_won' => 0
        ],
        'roles' => ['member'],
        'fundraiser_permissions' => [],
        'public_profile' => false,
        'last_profile_update' => time()
    ];
    // Persist immediately so the profile file exists for future requests
    saveProfileData($profileFile, $newProfile);
    return $newProfile;
}

/**
 * Save profile data to file
 * @param string $profileFile Path to profile file
 * @param array $data Profile data to save
 * @return bool Success status
 */
function saveProfileData($profileFile, $data) {
    $data['last_profile_update'] = time();
    
    // Ensure directory exists
    $dir = dirname($profileFile);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    
    return file_put_contents($profileFile, json_encode($data, JSON_PRETTY_PRINT)) !== false;
}

// Main API Logic
$action = $_GET['action'] ?? '';

// Handle search action separately (it has its own auth check)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'search') {
    // SEARCH USERS - Find users by partial username (admin only)
    $_sc = getCallerFromJwt(json_decode(file_get_contents('php://input'), true) ?: []);
    if (!$_sc) {
        http_response_code(401);
        echo json_encode(['error' => 'Authentication required']);
        exit;
    }
    if (!ctype_digit($_sc['user_id']) || $_sc['username'] === '' ||
        preg_match('~[\\x00/]~', $_sc['username'])) {
        http_response_code(401);
        echo json_encode(['error' => 'Authentication required']);
        exit;
    }
    $requesterFile = USERDATA_DIR . "/profiles/{$_sc['user_id']}-{$_sc['username']}.txt";
    $requesterData = is_file($requesterFile) ? json_decode(file_get_contents($requesterFile), true) : null;
    
    if (!in_array((string)($requesterData['user_id'] ?? ''), [$_sc['user_id'], $_sc['user_id'] . '-' . $_sc['username']], true) ||
        ($requesterData['username'] ?? '') !== $_sc['username'] ||
        !in_array('admin', $requesterData['roles'] ?? [])) {
        http_response_code(403);
        echo json_encode(['error' => 'Admin access required']);
        exit;
    }
    
    $query = $_GET['query'] ?? '';
    $limit = intval($_GET['limit'] ?? 10);
    
    $results = searchProfiles($query, $limit);
    
    echo json_encode([
        'success' => true,
        'query' => $query,
        'results' => $results,
        'count' => count($results)
    ]);
    exit;
}

// Agent recipient roster: expose usernames only, never the underlying profile data.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'recipients') {
    $tokenFile = getenv('DS_AGENT_TOKEN_FILE') ?: '/etc/ds-agent-token';
    $expected = is_readable($tokenFile) ? trim(file_get_contents($tokenFile)) : '';
    $provided = $_SERVER['HTTP_X_AGENT_TOKEN'] ?? '';
    if ($expected === '' || !is_string($provided) || !hash_equals($expected, $provided)) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden']);
        exit;
    }
    $profilesDir = USERDATA_DIR . '/profiles';
    if (!is_dir($profilesDir)) {
        http_response_code(500);
        echo json_encode(['error' => 'Profiles unavailable']);
        exit;
    }
    $usernames = [];
    foreach (glob($profilesDir . '/*.txt') ?: [] as $file) {
        if (!preg_match('/^([0-9]+)-([a-z0-9_-]+)\.txt$/', basename($file), $match)) continue;
        $profile = json_decode(file_get_contents($file), true);
        if (!is_array($profile) ||
            (string)($profile['user_id'] ?? '') !== $match[1] ||
            ($profile['username'] ?? '') !== $match[2] ||
            !is_array($profile['roles'] ?? null) ||
            !in_array('recipient', $profile['roles'], true)) continue;
        $usernames[$match[2]] = true;
    }
    $usernames = array_keys($usernames);
    sort($usernames, SORT_STRING);
    echo json_encode(['success' => true, 'usernames' => $usernames]);
    exit;
}

// PUBLIC PROFILE - no auth required, lookup by username
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'public_profile') {
    $pubUsername = trim($_GET['username'] ?? '');
    if (!$pubUsername) {
        http_response_code(400);
        echo json_encode(['error' => 'Username required']);
        exit;
    }
    $pubFile = findProfileByUsername($pubUsername);
    if (!$pubFile) {
        http_response_code(404);
        echo json_encode(['error' => 'User not found']);
        exit;
    }
    $pubData = json_decode(file_get_contents($pubFile), true) ?: [];
    $donationsPublic = !empty($pubData['donations_public']);
    $includeDonations = isset($_GET['include_donations']) && $donationsPublic;
    $donationsList = [];
    if ($includeDonations) {
        $raw = $pubData['donations_made'] ?? [];
        usort($raw, function($a, $b) { return strcmp($b['timestamp'], $a['timestamp']); });
        $donationsList = $raw;
    }
    echo json_encode([
        'success'   => true,
        'profile'   => [
            'username'         => $pubData['username']         ?? $pubUsername,
            'display_name'     => $pubData['display_name']     ?? '',
            'picture'          => $pubData['picture']          ?? '',
            'bio'              => $pubData['bio']              ?? '',
            'location'         => $pubData['location']         ?? '',
            'website'          => $pubData['website']          ?? '',
            'roles'            => $pubData['roles']            ?? ['member'],
            'joined_date'      => $pubData['joined_date']      ?? null,
            'donations_public' => $donationsPublic,
        ],
        'donations' => $donationsList,
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Use POST with a valid login for your profile']);
    exit;
}

$_postBody = json_decode(file_get_contents('php://input'), true) ?: [];
$_caller = getCallerFromJwt($_postBody);
if (!$_caller || !ctype_digit($_caller['user_id']) ||
    preg_match('~[\\x00/]~', $_caller['username'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Authentication required']);
    exit;
}
$userId = $_caller['user_id'];
$usernameHint = $_caller['username'];
$profileFile = USERDATA_DIR . "/profiles/{$userId}-{$usernameHint}.txt";
if (file_exists($profileFile)) {
    $existing = json_decode(file_get_contents($profileFile), true);
    if (!is_array($existing) ||
        !in_array((string)($existing['user_id'] ?? ''), [$userId, "$userId-$usernameHint"], true) ||
        ($existing['username'] ?? '') !== $usernameHint) {
        http_response_code(409);
        echo json_encode(['error' => 'Profile identity mismatch; contact support']);
        exit;
    }
}

if ($action === 'profile') {
    // Own profile, including first-visit creation, needs a verified login.
    $data = loadProfileData($profileFile, $userId, $usernameHint);
    
    echo json_encode([
        'success' => true,
        'profile' => $data
    ]);
    
} elseif ($action === 'update_profile') {
    // UPDATE PROFILE - Update multiple profile fields
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Load current data
    $data = loadProfileData($profileFile, $userId);
    
    // Update fields (only allow safe fields to be updated) - roles excluded for security
    $allowedFields = ['display_name', 'picture', 'email', 'bio', 'location', 'website', 'settings', 'public_profile', 'coinos_username', 'coinos_api_key', 'lightning_address', 'donations_public'];
    foreach ($allowedFields as $field) {
        if (isset($input[$field])) {
            if ($field === 'settings' && is_array($input[$field])) {
                // Merge settings instead of replacing
                $data[$field] = array_merge($data[$field], $input[$field]);
            } else {
                $data[$field] = $input[$field];
            }
        }
    }
    
    // Save updated data
    if (saveProfileData($profileFile, $data)) {
        // Re-publish Nostr Kind 0 metadata if this user has a keypair
        if (!empty($data['nostr_privkey']) && !empty($data['username'])) {
            global $nostr_external_relays;
            $kind0Event = json_encode(['kind' => 0, 'created_at' => time(), 'tags' => [],
                'content' => nostr_build_kind0_content($data, $data['username'])], JSON_UNESCAPED_UNICODE);
            $kind0Signed = shell_exec('/usr/bin/python3 /opt/strfry/nostr-sign.py sign '
                . escapeshellarg($data['nostr_privkey']) . ' '
                . escapeshellarg($kind0Event) . ' 2>/dev/null');
            if ($kind0Signed) {
                nostr_publish_ws(trim($kind0Signed), '127.0.0.1', 7777);
                foreach ($nostr_external_relays as $r) {
                    nostr_publish_ws(trim($kind0Signed), $r['host'], $r['port'], $r['ssl']);
                }
            }
            if (nostr_publish_relay_list($data['nostr_privkey'], $data, $nostr_external_relays)) {
                saveProfileData($profileFile, $data);
            }
        }
        echo json_encode([
            'success' => true,
            'message' => 'Profile updated successfully',
            'profile' => $data
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save profile data']);
    }
    
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update_level') {
    // UPDATE LEVEL - Specifically for level changes (used by levels system)
    $input = json_decode(file_get_contents('php://input'), true);
    $newLevel = intval($input['level'] ?? 0);
    
    if ($newLevel < 1 || $newLevel > 12) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid level (must be 1-12)']);
        exit;
    }
    
    // Load current data
    $data = loadProfileData($profileFile, $userId);
    
    // Update level
    $data['level'] = $newLevel;
    
    // Save updated data
    if (saveProfileData($profileFile, $data)) {
        echo json_encode([
            'success' => true,
            'new_level' => $newLevel,
            'message' => 'Level updated successfully'
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save level data']);
    }
    
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'update_stats') {
    // UPDATE STATS - Increment user statistics
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Load current data
    $data = loadProfileData($profileFile, $userId);
    
    // Update stats (only allow incrementing)
    $allowedStats = ['total_claims', 'total_games_played', 'total_won'];
    foreach ($allowedStats as $stat) {
        if (isset($input[$stat])) {
            $increment = floatval($input[$stat]);
            if ($increment > 0) {
                $data['stats'][$stat] = ($data['stats'][$stat] ?? 0) + $increment;
            }
        }
    }
    
    // Save updated data
    if (saveProfileData($profileFile, $data)) {
        echo json_encode([
            'success' => true,
            'stats' => $data['stats'],
            'message' => 'Stats updated successfully'
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save stats data']);
    }

} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'manage_roles') {
    // MANAGE ROLES - Admin only function to add/remove roles
    $input = json_decode(file_get_contents('php://input'), true);
    
    // Load current admin's verified profile to check permissions
    $adminProfile = loadProfileData($profileFile, $userId, $usernameHint);
    
    // Check if current user is admin
    if (!in_array('admin', $adminProfile['roles'] ?? [])) {
        http_response_code(403);
        echo json_encode(['error' => 'Admin access required']);
        exit;
    }
    
    $targetUserId = preg_replace('/[^a-z0-9_\-]/i', '', $input['target_user_id'] ?? '');
    $operation = $input['operation'] ?? ''; // 'add' or 'remove'
    $role = $input['role'] ?? '';
    
    if (!$targetUserId || !in_array($operation, ['add', 'remove']) || !$role) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid parameters - need target_user_id, operation (add/remove), and role']);
        exit;
    }
    
    // Load target user's profile
    if (strpos((string)$targetUserId, '-') !== false) {
        $targetProfileFile = USERDATA_DIR . "/profiles/{$targetUserId}.txt";
    } else {
        $glob = glob(USERDATA_DIR . "/profiles/{$targetUserId}-*.txt");
        $targetProfileFile = $glob ? $glob[0] : USERDATA_DIR . "/profiles/{$targetUserId}.txt";
    }
    if (!is_file($targetProfileFile)) {
        http_response_code(404);
        echo json_encode(['error' => 'Target profile not found']);
        exit;
    }
    $targetData = loadProfileData($targetProfileFile, $targetUserId);
    
    // Perform role operation
    $roles = $targetData['roles'] ?? ['member'];
    
    if ($operation === 'add' && !in_array($role, $roles)) {
        $roles[] = $role;
    } elseif ($operation === 'remove' && in_array($role, $roles)) {
        $roles = array_values(array_filter($roles, function($r) use ($role) { return $r !== $role; }));
        // Ensure at least 'member' role remains
        if (empty($roles)) {
            $roles = ['member'];
        }
    }
    
    $targetData['roles'] = $roles;
    
    // Save updated data
    $targetData['roles'] = $roles;
    if (saveProfileData($targetProfileFile, $targetData)) {
        echo json_encode([
            'success' => true,
            'target_user' => $targetUserId,
            'new_roles' => $roles,
            'message' => "Role {$operation} successful"
        ]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to save role changes']);
    }
    
} elseif ($action === 'check_roles') {
    // CHECK ROLES - Check if user has specific roles
    $requiredRoles = explode(',', $_GET['roles'] ?? '');
    
    $data = loadProfileData($profileFile, $userId, $usernameHint);
    $userRoles = $data['roles'] ?? ['member'];
    
    $hasRoles = [];
    foreach ($requiredRoles as $role) {
        $hasRoles[trim($role)] = in_array(trim($role), $userRoles);
    }
    
    echo json_encode([
        'success' => true,
        'user_id' => $userId,
        'user_roles' => $userRoles,
        'role_checks' => $hasRoles
    ]);
    
} elseif ($action === 'my_donations') {
    // MY DONATIONS - Read directly from the user's profile file (written by webhook on confirmation)
    $data = loadProfileData($profileFile, $userId, $usernameHint);
    $donations = $data['donations_made'] ?? [];
    // Most recent first
    usort($donations, function($a, $b) { return strcmp($b['timestamp'], $a['timestamp']); });
    echo json_encode(['donations' => $donations]);

} else {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request']);
}
?>
