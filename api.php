<?php
// api.php - Unified Norland & Norland WAMP PHP/MySQL/SQLite REST API

ob_start();
ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Cache-Control: no-store, no-cache, must-revalidate');

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && preg_match('#^https?://(localhost|127\.0\.0\.1|([a-z0-9-]+\.)*edsonprucka\.com)(:\d+)?$#i', $origin)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
}
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($requestMethod === 'OPTIONS') {
    ob_end_clean();
    http_response_code(200);
    exit;
}

function respond(array $data, int $code = 200): void {
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($code);
    echo json_encode($data);
    exit;
}

register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (ob_get_length()) {
            ob_clean();
        }
        http_response_code(500);
        echo json_encode(['status' => 'error', 'message' => 'Internal server error occurred.']);
    }
});

require_once __DIR__ . '/db_setup.php';
require_once __DIR__ . '/config.php';

try {
    $pdo = getDbConnection();
} catch (Throwable $e) {
    respond(['status' => 'error', 'message' => 'Database connection failed: ' . $e->getMessage()], 500);
}

$action = $_GET['action'] ?? ($_POST['action'] ?? '');
$rawBody = file_get_contents('php://input');
$jsonInput = json_decode($rawBody ?: '{}', true);
if (!is_array($jsonInput)) {
    $jsonInput = [];
}
$input = array_merge($_POST, $jsonInput);
if (empty($input) && isset($test_input) && is_array($test_input)) {
    $input = $test_input;
} elseif (empty($input) && isset($GLOBALS['test_input']) && is_array($GLOBALS['test_input'])) {
    $input = $GLOBALS['test_input'];
}

function getBearerToken(): ?string {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    $auth = $headers['Authorization'] ?? $headers['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('/Bearer\s+(.+)/i', $auth, $m)) {
        return trim($m[1]);
    }
    return $_GET['token'] ?? null;
}

function logTelemetry(PDO $pdo, string $cat, string $actorName, ?string $actorId, string $ipNode, string $desc, string $sev, array $payload = []): void {
    $eventId = 'LOG-' . rand(9100, 9999);
    $stmt = $pdo->prepare("
        INSERT INTO datalogs (event_id, category, actor_name, actor_norland_id, ip_node, description, severity, payload_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$eventId, $cat, $actorName, $actorId, $ipNode, $desc, $sev, json_encode($payload)]);

    // Stream Live Network DataLogs Explorer events to the linked Norland Office Operations WhatsApp group
    if (stripos($cat, 'WHATSAPP_') !== 0 && ($payload['source'] ?? '') !== 'whatsapp' && function_exists('getAppSetting') && function_exists('callWhatsAppBot')) {
        try {
            $streamEnabled = getAppSetting($pdo, 'wa_live_logs_enabled', '1');
            $opsJid = trim(getAppSetting($pdo, 'wa_norwell_group_jid', ''));
            if ($streamEnabled !== '0' && $opsJid !== '') {
                $eatNow = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('H:i');
                $actor = trim($actorName) !== '' ? $actorName : 'System';
                $sevIcon = $sev === 'WARNING' ? '⚠️' : ($sev === 'CRITICAL' || $sev === 'ERROR' ? '🚨' : '📋');
                $waMsg = "{$sevIcon} *{$actor}*, {$cat} at {$eatNow} EAT — {$desc} (`{$eventId}`)";
                @callWhatsAppBot('POST', '/send', ['to' => $opsJid, 'message' => $waMsg], 2);
            }
        } catch (Throwable $e) {}
    }
}

function createSessionToken(PDO $pdo, string $norlandId): string {
    $token = 'nl_tok_' . bin2hex(random_bytes(20));
    $stmt = $pdo->prepare("INSERT INTO user_sessions (token, norland_id) VALUES (?, ?)");
    $stmt->execute([$token, $norlandId]);
    return $token;
}

function getAuthenticatedUser(PDO $pdo): ?array {
    $token = getBearerToken();
    if (!$token) return null;

    $stmt = $pdo->prepare("
        SELECT d.* FROM user_sessions s
        JOIN distributors d ON d.norland_id = s.norland_id
        WHERE s.token = ?
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $user = $stmt->fetch() ?: null;
    if ($user && strtolower($user['status'] ?? 'Active') === 'suspended') {
        return null;
    }
    return $user;
}

function gaugeIncomeTier(float $m1, float $m2, float $m3): array {
    $monthsAt300 = ($m1 >= 300 ? 1 : 0) + ($m2 >= 300 ? 1 : 0) + ($m3 >= 300 ? 1 : 0);
    $monthsAt500 = ($m1 >= 500 ? 1 : 0) + ($m2 >= 500 ? 1 : 0) + ($m3 >= 500 ? 1 : 0);

    if ($monthsAt500 === 3) {
        $tier = 'High Performer';
        $rule = '$500+ Monthly (3/3 Months)';
    } elseif ($monthsAt300 === 3) {
        $tier = 'Middle Level';
        $rule = '$300+ Consistently (3/3 Months)';
    } else {
        $tier = 'Entry Level';
        $rule = $monthsAt300 >= 1 ? "{$monthsAt300}/3 Months at \$300+" : 'Building Toward $300/mo';
    }

    return [
        'tier' => $tier,
        'rule' => $rule,
        'months' => [$m1, $m2, $m3],
        'avg_monthly' => round(($m1 + $m2 + $m3) / 3, 2)
    ];
}

function collectDownlinesRecursive(PDO $pdo, string $sponsorId, int $level = 1): array {
    $stmt = $pdo->prepare("SELECT id, norland_id, username, role, name, email, phone, country, sponsor_id, leg, rank_title, personal_bv, group_bv, total_sales_usd, income_m1_usd, income_m2_usd, income_m3_usd, avatar_url, status, created_at, member_status, existing_norland_id, entry_tier, current_monthly_sales, projected_monthly_sales, cluster_category, consecutive_months_maintained, masterclass_claimed FROM distributors WHERE sponsor_id = ?");
    $stmt->execute([$sponsorId]);
    $children = $stmt->fetchAll();

    $result = [];
    foreach ($children as $child) {
        $child['level'] = $level;
        $child['income_status'] = gaugeIncomeTier(
            (float) ($child['income_m1_usd'] ?? 0),
            (float) ($child['income_m2_usd'] ?? 0),
            (float) ($child['income_m3_usd'] ?? 0)
        );
        $result[] = $child;
        $descendants = collectDownlinesRecursive($pdo, $child['norland_id'], $level + 1);
        foreach ($descendants as $desc) {
            $result[] = $desc;
        }
    }
    return $result;
}

function isStaffRole(string $role): bool {
    return in_array(strtolower($role), ['superadmin', 'admin', 'manager', 'receptionist', 'inventory_manager', 'event_manager', 'order_scheduler', 'doctor'], true);
}

function requiresStaffOtp(array $user): bool {
    if (!isStaffRole($user['role'] ?? '')) return false;
    $email = strtolower(trim($user['email'] ?? ''));
    return !in_array($email, ['edson@norwell.com', 'edson@norland.com'], true);
}

function canViewFinancialData(?array $user): bool {
    if (!$user) return false;
    return in_array(strtolower($user['role'] ?? ''), ['superadmin', 'admin', 'manager'], true);
}

function ensureBackordersTable(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $autoInc = $driver === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS backorders (
            id {$autoInc},
            reference VARCHAR(64) NOT NULL,
            payment_reference VARCHAR(80) DEFAULT NULL,
            customer_name VARCHAR(140) NOT NULL,
            customer_phone VARCHAR(40) DEFAULT NULL,
            customer_norland_id VARCHAR(40) DEFAULT NULL,
            product_id INT NOT NULL,
            product_code VARCHAR(40) NOT NULL,
            product_name VARCHAR(200) NOT NULL,
            qty_ordered INT NOT NULL DEFAULT 1,
            qty_fulfilled INT NOT NULL DEFAULT 0,
            qty_pending INT NOT NULL DEFAULT 1,
            unit_price_usd DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            client_type VARCHAR(32) NOT NULL DEFAULT 'CASH',
            status VARCHAR(20) NOT NULL DEFAULT 'OPEN',
            notes TEXT DEFAULT NULL,
            created_by VARCHAR(120) DEFAULT NULL,
            fulfilled_by VARCHAR(120) DEFAULT NULL,
            fulfilled_at VARCHAR(40) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function getPendingBackorderMap(PDO $pdo): array {
    ensureBackordersTable($pdo);
    $rows = $pdo->query("SELECT product_id, COALESCE(SUM(qty_pending), 0) AS pending FROM backorders WHERE status = 'OPEN' GROUP BY product_id")->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['product_id']] = (int)$r['pending'];
    }
    return $map;
}

function hasStaffPermission(?array $user, string $perm): bool {
    if (!$user) return false;
    $role = strtolower($user['role'] ?? '');
    if (in_array($role, ['superadmin', 'admin'], true)) return true;
    if (in_array($role, ['manager', 'receptionist'], true)) {
        return in_array($perm, ['medical', 'inventory', 'orders', 'events'], true);
    }
    $perms = json_decode($user['permissions_json'] ?? '[]', true);
    if (is_array($perms) && in_array($perm, $perms, true)) return true;
    return ($role === 'inventory_manager' && $perm === 'inventory')
        || ($role === 'event_manager' && $perm === 'events')
        || ($role === 'order_scheduler' && $perm === 'orders')
        || ($role === 'doctor' && $perm === 'medical');
}

// ================= ROUTER =================

function sanitizeSafeUrl(string $url): string {
    $clean = trim($url);
    if ($clean === '') return '';
    if (preg_match('/^\s*(javascript|vbscript|data\s*:\s*text\/html)/i', $clean)) {
        return '';
    }
    return $clean;
}

function sanitizeRichHtml(string $html): string {
    $clean = preg_replace('/<\s*(script|iframe|object|embed|form)\b[^>]*>.*?<\s*\/\s*\1\s*>/is', '', $html);
    $clean = preg_replace('/<\s*(script|iframe|object|embed|meta|link|base)\b[^>]*\/?>/is', '', $clean);
    $clean = preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/is', '', $clean);
    $clean = preg_replace('/(href|src)\s*=\s*(["\'])\s*(?:javascript|vbscript|data\s*:\s*text\/html):.*?\2/is', '$1="#"', $clean);
    return $clean;
}

function ensureLoginAttemptsTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            attempt_key VARCHAR(120) PRIMARY KEY,
            fail_count INT NOT NULL DEFAULT 0,
            first_failed_at INT NOT NULL DEFAULT 0,
            locked_until INT NOT NULL DEFAULT 0
        )
    ");
}

function checkLoginRateLimit(PDO $pdo, string $ip, string $identifier): void {
    ensureLoginAttemptsTable($pdo);
    $key = hash('sha256', $ip . '|' . strtolower(trim($identifier)));
    $st = $pdo->prepare("SELECT fail_count, first_failed_at, locked_until FROM login_attempts WHERE attempt_key = ? LIMIT 1");
    $st->execute([$key]);
    $row = $st->fetch();
    $now = time();
    if ($row && (int)$row['locked_until'] > $now) {
        $mins = max(1, (int)ceil(((int)$row['locked_until'] - $now) / 60));
        respond(['status' => 'error', 'message' => "Too many failed login attempts. Please try again in {$mins} minute(s)."], 429);
    }
}

function recordLoginFailure(PDO $pdo, string $ip, string $identifier): void {
    ensureLoginAttemptsTable($pdo);
    $key = hash('sha256', $ip . '|' . strtolower(trim($identifier)));
    $now = time();
    $st = $pdo->prepare("SELECT fail_count, first_failed_at FROM login_attempts WHERE attempt_key = ? LIMIT 1");
    $st->execute([$key]);
    $row = $st->fetch();
    $count = 1;
    $first = $now;
    if ($row && ($now - (int)$row['first_failed_at']) <= 600) {
        $count = (int)$row['fail_count'] + 1;
        $first = (int)$row['first_failed_at'];
    }
    $lockedUntil = ($count >= 8) ? ($now + 900) : 0;
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->prepare("INSERT OR REPLACE INTO login_attempts (attempt_key, fail_count, first_failed_at, locked_until) VALUES (?, ?, ?, ?)")->execute([$key, $count, $first, $lockedUntil]);
    } else {
        $pdo->prepare("INSERT INTO login_attempts (attempt_key, fail_count, first_failed_at, locked_until) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE fail_count=VALUES(fail_count), first_failed_at=VALUES(first_failed_at), locked_until=VALUES(locked_until)")->execute([$key, $count, $first, $lockedUntil]);
    }
    if ($lockedUntil > 0) {
        logTelemetry($pdo, 'SECURITY_ALERT', $identifier ?: 'Unknown', null, $ip, "Locked login for 15m after {$count} failed attempts", 'WARNING', ['ip' => $ip, 'identifier' => $identifier]);
    }
}

function clearLoginFailures(PDO $pdo, string $ip, string $identifier): void {
    ensureLoginAttemptsTable($pdo);
    $key = hash('sha256', $ip . '|' . strtolower(trim($identifier)));
    $pdo->prepare("DELETE FROM login_attempts WHERE attempt_key = ?")->execute([$key]);
}

function ensureStaffOtpTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS staff_otp_challenges (
            otp_token VARCHAR(80) PRIMARY KEY,
            norland_id VARCHAR(32) NOT NULL,
            email VARCHAR(160) NOT NULL,
            otp_hash VARCHAR(255) NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            expires_at INT NOT NULL,
            used INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function maskEmailAddress(string $email): string {
    if (!str_contains($email, '@')) return $email;
    [$local, $domain] = explode('@', $email, 2);
    $keep = substr($local, 0, min(2, strlen($local)));
    return $keep . str_repeat('*', max(2, strlen($local) - strlen($keep))) . '@' . $domain;
}

function issueStaffOtpChallenge(PDO $pdo, array $user, string $methodLabel = 'password'): array {
    ensureStaffOtpTable($pdo);
    $otpCode = (string)random_int(100000, 999999);
    $otpToken = 'otp_' . bin2hex(random_bytes(20));
    $otpHash = password_hash($otpCode, PASSWORD_DEFAULT);
    $expiresAt = time() + 600; // 10 minutes

    $pdo->prepare("DELETE FROM staff_otp_challenges WHERE norland_id = ? AND used = 0")->execute([$user['norland_id']]);
    $pdo->prepare("INSERT INTO staff_otp_challenges (otp_token, norland_id, email, otp_hash, attempts, expires_at, used) VALUES (?, ?, ?, ?, 0, ?, 0)")
        ->execute([$otpToken, $user['norland_id'], $user['email'], $otpHash, $expiresAt]);

    $safeName = htmlspecialchars($user['name'] ?? 'Staff Member');
    $safeRole = htmlspecialchars(strtoupper($user['role'] ?? 'STAFF'));
    $html = "
      <div style='font-family:Arial,sans-serif;max-width:560px;margin:0 auto;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden'>
        <div style='background:#0f172a;color:#fff;padding:20px 24px'>
          <p style='margin:0;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#fbbf24'>EDSON PRUCKA • STAFF SECURITY OTP</p>
          <h2 style='margin:6px 0 0;font-size:19px'>Verify Your Staff Access</h2>
        </div>
        <div style='padding:24px;color:#1e293b;font-size:14px;line-height:1.6'>
          <p>Hello <strong>{$safeName}</strong> ({$safeRole}),</p>
          <p>Use the 6-digit One-Time Password (OTP) below to finalize your sign-in to the Norland Operations Portal:</p>
          <div style='margin:20px 0;padding:16px;background:#f8fafc;border:2px dashed #4f46e5;border-radius:12px;text-align:center'>
            <span style='font-family:monospace;font-size:32px;font-weight:900;letter-spacing:8px;color:#0f172a'>{$otpCode}</span>
          </div>
          <p style='font-size:12px;color:#64748b'>This code expires in <strong>10 minutes</strong>. If you did not initiate this sign-in, contact the Super Admin immediately.</p>
        </div>
      </div>
    ";
    $mailRes = sendResendEmail($user['email'], "Staff Login OTP: {$otpCode} • Edson Prucka Portal", $html);
    logTelemetry($pdo, 'STAFF_OTP_ISSUED', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Issued 6-digit staff OTP ({$methodLabel}) to " . maskEmailAddress($user['email']), !empty($mailRes['sent']) ? 'INFO' : 'WARNING', ['sent' => !empty($mailRes['sent']), 'reason' => $mailRes['reason'] ?? null]);

    return [
        'status' => 'otp_required',
        'otp_required' => true,
        'otp_token' => $otpToken,
        'masked_email' => maskEmailAddress($user['email']),
        'email_sent' => !empty($mailRes['sent']),
        'message' => !empty($mailRes['sent'])
            ? ('A 6-digit verification OTP has been sent to ' . maskEmailAddress($user['email']) . '.')
            : ('OTP generated for ' . maskEmailAddress($user['email']) . ' (Email delivery note: ' . ($mailRes['reason'] ?? 'check Resend config') . ').')
    ];
}

if ($action === 'verify_staff_otp' && $requestMethod === 'POST') {
    ensureStaffOtpTable($pdo);
    $otpToken = trim($input['otp_token'] ?? '');
    $otpCode = preg_replace('/\D/', '', trim($input['otp_code'] ?? ''));

    if ($otpToken === '' || strlen($otpCode) !== 6) {
        respond(['status' => 'error', 'message' => 'Valid OTP token and 6-digit code are required.'], 422);
    }

    $st = $pdo->prepare("SELECT * FROM staff_otp_challenges WHERE otp_token = ? LIMIT 1");
    $st->execute([$otpToken]);
    $challenge = $st->fetch();
    if (!$challenge || (int)$challenge['used'] === 1) {
        respond(['status' => 'error', 'message' => 'OTP session is invalid or already used. Please sign in again.'], 401);
    }
    if ((int)$challenge['expires_at'] < time()) {
        respond(['status' => 'error', 'message' => 'This OTP has expired. Click Resend OTP or sign in again.'], 401);
    }
    if ((int)$challenge['attempts'] >= 5) {
        respond(['status' => 'error', 'message' => 'Too many incorrect OTP attempts. Please sign in again.'], 429);
    }

    if (!password_verify($otpCode, $challenge['otp_hash'])) {
        $pdo->prepare("UPDATE staff_otp_challenges SET attempts = attempts + 1 WHERE otp_token = ?")->execute([$otpToken]);
        logTelemetry($pdo, 'SECURITY_ALERT', $challenge['email'], $challenge['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Invalid staff OTP attempt", 'WARNING', ['attempts' => (int)$challenge['attempts'] + 1]);
        respond(['status' => 'error', 'message' => 'Incorrect 6-digit OTP code. Please check your email and try again.'], 401);
    }

    $pdo->prepare("UPDATE staff_otp_challenges SET used = 1 WHERE otp_token = ?")->execute([$otpToken]);
    $uStmt = $pdo->prepare("SELECT * FROM distributors WHERE norland_id = ? LIMIT 1");
    $uStmt->execute([$challenge['norland_id']]);
    $user = $uStmt->fetch();
    if (!$user) {
        respond(['status' => 'error', 'message' => 'Staff account not found.'], 404);
    }

    $token = createSessionToken($pdo, $user['norland_id']);
    logTelemetry($pdo, 'AUTH_LOGIN', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$user['name']} verified Staff OTP and signed in ({$user['role']})", 'SUCCESS', ['method' => 'staff_otp_2fa', 'role' => $user['role']]);
    unset($user['password_hash']);
    respond(['status' => 'success', 'token' => $token, 'user' => $user, 'redirect' => './admin.html']);
}

if ($action === 'resend_staff_otp' && $requestMethod === 'POST') {
    ensureStaffOtpTable($pdo);
    $otpToken = trim($input['otp_token'] ?? '');
    if ($otpToken === '') {
        respond(['status' => 'error', 'message' => 'OTP token is required.'], 422);
    }
    $st = $pdo->prepare("SELECT norland_id FROM staff_otp_challenges WHERE otp_token = ? AND used = 0 LIMIT 1");
    $st->execute([$otpToken]);
    $nlId = $st->fetchColumn();
    if (!$nlId) {
        respond(['status' => 'error', 'message' => 'OTP session expired. Please sign in again.'], 401);
    }
    $uStmt = $pdo->prepare("SELECT * FROM distributors WHERE norland_id = ? LIMIT 1");
    $uStmt->execute([$nlId]);
    $user = $uStmt->fetch();
    if (!$user) respond(['status' => 'error', 'message' => 'User not found.'], 404);
    respond(issueStaffOtpChallenge($pdo, $user, 'otp_resend'));
}

if ($action === 'login' && $requestMethod === 'POST') {
    $identifier = trim($input['identifier'] ?? '');
    $password = (string) ($input['password'] ?? '');
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

    if ($identifier === '' || $password === '') {
        respond(['status' => 'error', 'message' => 'Please enter your username / Norland ID and password.'], 422);
    }

    checkLoginRateLimit($pdo, $clientIp, $identifier);

    $stmt = $pdo->prepare("SELECT * FROM distributors WHERE LOWER(norland_id) = LOWER(?) OR LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?) LIMIT 1");
    $stmt->execute([$identifier, $identifier, $identifier]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        recordLoginFailure($pdo, $clientIp, $identifier);
        logTelemetry($pdo, 'AUTH_LOGIN', $identifier, null, $clientIp, "Failed login attempt for '$identifier'", 'WARNING', ['identifier' => $identifier]);
        respond(['status' => 'error', 'message' => 'Invalid username, Norland ID, or password.'], 401);
    }
    clearLoginFailures($pdo, $clientIp, $identifier);

    if (strtolower($user['status'] ?? 'Active') === 'suspended') {
        respond(['status' => 'error', 'message' => 'Your account has been suspended. Please contact the Super Admin.'], 403);
    }

    $expectedRole = strtolower(trim($input['expected_role'] ?? ''));
    $actualRole = strtolower(trim($user['role'] ?? 'distributor'));
    if ($expectedRole !== '') {
        $roleMatches = ($expectedRole === $actualRole) || ($expectedRole === 'superadmin' && $actualRole === 'admin');
        if (!$roleMatches) {
            logTelemetry($pdo, 'SECURITY_ALERT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Blocked role-layer sign-in attempt: {$user['name']} ({$actualRole}) tried '{$expectedRole}' layer", 'WARNING', ['expected_role' => $expectedRole, 'actual_role' => $actualRole]);
            respond(['status' => 'error', 'message' => "Access Layer Denied: Your account role is '{$actualRole}', so you cannot sign in as '{$expectedRole}'."], 403);
        }
    }

    if (requiresStaffOtp($user)) {
        respond(issueStaffOtpChallenge($pdo, $user, 'password'));
    }

    $token = createSessionToken($pdo, $user['norland_id']);
    logTelemetry($pdo, 'AUTH_LOGIN', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$user['name']} signed in ({$user['role']})", 'SUCCESS', ['norland_id' => $user['norland_id'], 'role' => $user['role']]);

    unset($user['password_hash']);
    $redirect = isStaffRole($user['role'] ?? '') ? './admin.html' : './mockup.html';
    respond(['status' => 'success', 'token' => $token, 'user' => $user, 'redirect' => $redirect]);
}

if ($action === 'register' && $requestMethod === 'POST') {
    $authAdmin = getAuthenticatedUser($pdo);
    if (!$authAdmin || !in_array(strtolower($authAdmin['role'] ?? ''), ['superadmin', 'admin'], true)) {
        respond(['status' => 'error', 'message' => 'Only Admin has permission to add or register new users.'], 403);
    }

    $name = trim($input['name'] ?? '');
    $email = trim($input['email'] ?? '');
    $phone = trim($input['phone'] ?? '');
    $country = trim($input['country'] ?? 'KE');
    $sponsorId = trim($input['sponsor_id'] ?? '');
    $password = (string) ($input['password'] ?? '');

    // Member status classification: EXISTING Norland Member vs NEW Prospect
    $memberStatus = strtoupper(trim($input['member_status'] ?? 'NEW'));
    if ($memberStatus !== 'EXISTING') {
        $memberStatus = 'NEW';
    }
    $existingNorlandId = trim($input['existing_norland_id'] ?? '');
    $norlandIdInput = trim($input['norland_id'] ?? $existingNorlandId);
    $currentRank = trim($input['current_rank'] ?? ($input['rank_title'] ?? 'Distributor'));
    $entryTier = trim($input['entry_tier'] ?? ($memberStatus === 'EXISTING' ? $currentRank : 'Senior Member (Standard)'));

    // Performance and Clustering Fields (PV defaults to 50 if omitted)
    $personalBv = max(0, (int)($input['pv'] ?? ($input['personal_bv'] ?? ($input['current_bv'] ?? 50))));
    $currentMonthlySales = (float)($input['current_monthly_sales'] ?? ($input['current_sales'] ?? 0.0));
    $projectedMonthlySales = (float)($input['projected_monthly_sales'] ?? ($input['projected_sales'] ?? 0.0));

    // Dynamic Clustering logic: Graduate, Middle Level, High Potential
    if ($projectedMonthlySales >= 3000.0 || $currentMonthlySales >= 3000.0 || $personalBv >= 3000) {
        $clusterCategory = 'High Potential';
    } elseif ($projectedMonthlySales >= 1000.0 || $currentMonthlySales >= 1000.0 || $personalBv >= 1000) {
        $clusterCategory = 'Middle Level';
    } else {
        $clusterCategory = 'Graduate';
    }
    $consecutiveMonthsMaintained = 1;
    $masterclassClaimed = 0;

    if ($name === '' || $email === '' || strlen($password) < 6) {
        respond(['status' => 'error', 'message' => 'Name, valid email, and password (6+ chars) are required.'], 422);
    }

    $check = $pdo->prepare("SELECT id FROM distributors WHERE email = ? LIMIT 1");
    $check->execute([$email]);
    if ($check->fetch()) {
        respond(['status' => 'error', 'message' => 'An account with this email already exists. Please log in.'], 409);
    }

    // Determine Norland ID (use provided Norland ID if given, otherwise auto-generate)
    if ($norlandIdInput !== '') {
        $cleanId = strtoupper(preg_replace('/[^a-zA-Z0-9_-]/', '', $norlandIdInput));
        if (!str_starts_with($cleanId, 'NL-')) {
            $cleanId = 'NL-' . $cleanId;
        }
        $checkId = $pdo->prepare("SELECT id FROM distributors WHERE norland_id = ? LIMIT 1");
        $checkId->execute([$cleanId]);
        if ($checkId->fetch()) {
            respond(['status' => 'error', 'message' => "Norland ID $cleanId is already registered in the system. Please log in."], 409);
        }
        $norlandId = $cleanId;
        $rankTitle = $currentRank ?: 'Distributor';
    } else {
        $norlandId = 'NL-' . rand(10000, 99999);
        $rankTitle = $memberStatus === 'EXISTING' ? $currentRank : 'Distributor';
    }

    if ($sponsorId === '') {
        $sponsorId = 'NL-778201';
    } else {
        $spCheck = $pdo->prepare("SELECT norland_id FROM distributors WHERE norland_id = ? LIMIT 1");
        $spCheck->execute([$sponsorId]);
        if (!$spCheck->fetch()) {
            $sponsorId = 'NL-778201';
        }
    }

    $username = strtolower(preg_replace('/[^a-z0-9]/i', '.', $name)) . rand(10, 99);
    $leg = (rand(0, 1) === 0) ? 'LEFT' : 'RIGHT';
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $stmt = $pdo->prepare("
        INSERT INTO distributors (
            norland_id, username, role, name, email, phone, country,
            password_hash, sponsor_id, leg, rank_title, personal_bv, group_bv,
            total_sales_usd, avatar_url, member_status, existing_norland_id, entry_tier,
            current_monthly_sales, projected_monthly_sales, cluster_category, consecutive_months_maintained, masterclass_claimed
        ) VALUES (?, ?, 'distributor', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, './new-3.jpg', ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $norlandId, $username, $name, $email, $phone, $country,
        $hash, $sponsorId, $leg, $rankTitle, $personalBv, $personalBv, $currentMonthlySales,
        $memberStatus, $existingNorlandId ?: null, $entryTier,
        $currentMonthlySales, $projectedMonthlySales, $clusterCategory, $consecutiveMonthsMaintained, $masterclassClaimed
    ]);

    // Accumulate PV upward through every upline in the sponsorship tree (Me <- A <- B)
    if ($personalBv > 0 && $sponsorId !== '') {
        $visited = [$norlandId => true];
        $curUpline = $sponsorId;
        $upFetch = $pdo->prepare("SELECT norland_id, sponsor_id FROM distributors WHERE norland_id = ? LIMIT 1");
        $upAdd = $pdo->prepare("UPDATE distributors SET group_bv = group_bv + ? WHERE norland_id = ?");
        while ($curUpline !== '' && !isset($visited[$curUpline])) {
            $visited[$curUpline] = true;
            $upFetch->execute([$curUpline]);
            $uRow = $upFetch->fetch();
            if (!$uRow) break;
            $upAdd->execute([$personalBv, $curUpline]);
            $curUpline = trim($uRow['sponsor_id'] ?? '');
        }
    }

    // Increment site subscribers count
    $pdo->exec("UPDATE site_metrics SET metric_value = metric_value + 1 WHERE metric_key = 'site_subscribers'");

    $descText = ($memberStatus === 'EXISTING') 
        ? "Existing Norland Member $name ($norlandId - $rankTitle) enrolled under $sponsorId"
        : "New distributor $name ($country) enrolled under $sponsorId";

    logTelemetry($pdo, 'DOWNLINE_EVENT', $name, $norlandId, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $descText, 'SUCCESS', [
        'norland_id' => $norlandId,
        'country' => $country,
        'sponsor_id' => $sponsorId,
        'member_status' => $memberStatus,
        'existing_id' => $existingNorlandId,
        'rank' => $rankTitle
    ]);

    $uStmt = $pdo->prepare("SELECT id, norland_id, username, role, name, email, phone, country, sponsor_id, leg, rank_title, personal_bv, group_bv, total_sales_usd, avatar_url, status, member_status, existing_norland_id, entry_tier, current_monthly_sales, projected_monthly_sales, cluster_category, consecutive_months_maintained, masterclass_claimed FROM distributors WHERE norland_id = ?");
    $uStmt->execute([$norlandId]);
    $createdUser = $uStmt->fetch();

    // Send curated Norland Member Welcome Email via Resend
    $safeName = htmlspecialchars($name);
    $safeId = htmlspecialchars($norlandId);
    $safeCountry = htmlspecialchars($country);
    $safeSponsor = htmlspecialchars($sponsorId);
    $safeRank = htmlspecialchars($rankTitle);
    $welcomeHtml = "
      <div style='font-family:Arial,sans-serif;max-width:620px;margin:0 auto;border:1px solid #e2e8f0;border-radius:16px;overflow:hidden'>
        <div style='background:linear-gradient(135deg,#040914,#1e293b);color:#fff;padding:28px 26px'>
          <p style='margin:0;font-size:11px;letter-spacing:2px;text-transform:uppercase;color:#fbbf24;font-weight:bold'>EDSON PRUCKA • NORLAND GLOBAL COMMUNITY</p>
          <h1 style='margin:8px 0 0;font-size:24px;line-height:1.25'>Welcome to the Family, {$safeName}!</h1>
          <p style='margin:8px 0 0;font-size:13px;color:#cbd5e1'>You are officially connected to East Africa's Blue &amp; Silver Diamond Leadership Ecosystem.</p>
        </div>
        <div style='padding:26px;color:#1e293b;font-size:14px;line-height:1.7'>
          <p>Dear <strong>{$safeName}</strong>,</p>
          <p>Congratulations on joining the <strong>Edson Prucka &amp; Norland Community</strong>! Whether you are building cellular wellness with Norland formulations or scaling your leadership team across borders, we are thrilled to walk this journey with you.</p>
          <div style='margin:18px 0;padding:16px 18px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px'>
            <p style='margin:0 0 6px;font-size:12px;text-transform:uppercase;letter-spacing:1px;color:#64748b;font-weight:bold'>Your Member Credentials</p>
            <p style='margin:4px 0'><strong>Norland ID:</strong> <span style='font-family:monospace;color:#4f46e5;font-weight:bold'>{$safeId}</span></p>
            <p style='margin:4px 0'><strong>Tier / Rank:</strong> {$safeRank} • <strong>Hub:</strong> {$safeCountry}</p>
            <p style='margin:4px 0'><strong>Upline Sponsor:</strong> {$safeSponsor}</p>
          </div>
          <p style='margin:14px 0 6px;font-weight:bold;color:#0f172a'>Your 72-Hour Quick-Start Checklist:</p>
          <ol style='margin:0 0 18px;padding-left:20px'>
            <li><strong>Sign In:</strong> Access your portal using your email (or Google account) and Norland ID.</li>
            <li><strong>Tuesday Masterclasses:</strong> Plug into weekly duplication &amp; leadership sessions.</li>
            <li><strong>Explore Products &amp; Clinic:</strong> Experience flagship Norland formulations firsthand.</li>
          </ol>
          <div style='margin:22px 0;text-align:center'>
            <a href='https://edsonprucka.com/frontend/login.html' style='display:inline-block;padding:12px 24px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:10px;font-weight:bold;margin-right:8px'>Log In to Your Portal</a>
            <a href='https://edsonprucka.com/frontend/masterclasses.html' style='display:inline-block;padding:12px 24px;background:#0f172a;color:#fff;text-decoration:none;border-radius:10px;font-weight:bold'>Watch Masterclasses</a>
          </div>
          <p style='margin:0 0 14px;text-align:center;font-size:12px;color:#64748b'>Direct login link: <a href='https://edsonprucka.com/frontend/login.html' style='color:#4f46e5'>https://edsonprucka.com/frontend/login.html</a></p>
          <p style='margin:0;color:#475569;font-size:13px'>To your growth and legacy,<br/><strong>Edson Prucka &amp; The Norland Leadership Team</strong></p>
        </div>
      </div>
    ";
    $welcomeMail = sendResendEmail($email, "Welcome to the Edson Prucka & Norland Community, {$name}!", $welcomeHtml);

    respond(['status' => 'success', 'user' => $createdUser, 'welcome_email_sent' => !empty($welcomeMail['sent'])]);
}

if ($action === 'google_login' && $requestMethod === 'POST') {
    $email = trim($input['email'] ?? ($_POST['email'] ?? ''));
    $credential = trim($input['credential'] ?? ($input['id_token'] ?? ''));
    $name = trim($input['name'] ?? '');
    $avatar = trim($input['picture'] ?? ($input['avatar_url'] ?? ''));

    // If Google OAuth JWT credential was provided, verify via Google tokeninfo (if configured) and decode payload
    if ($credential) {
        $verifiedPayload = null;
        $configuredClientId = defined('GOOGLE_CLIENT_ID') ? trim(GOOGLE_CLIENT_ID) : '';
        if ($configuredClientId !== '' && !str_contains($configuredClientId, 'your-google-client-id') && function_exists('curl_init')) {
            $ch = curl_init('https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($credential));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            $tiRaw = curl_exec($ch);
            $tiCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($tiCode === 200 && $tiRaw) {
                $ti = json_decode($tiRaw, true);
                if (is_array($ti) && !empty($ti['email'])) {
                    if (!empty($ti['aud']) && $ti['aud'] !== $configuredClientId) {
                        respond(['status' => 'error', 'message' => 'Google OAuth token audience mismatch.'], 403);
                    }
                    if (isset($ti['email_verified']) && ($ti['email_verified'] === 'false' || $ti['email_verified'] === false)) {
                        respond(['status' => 'error', 'message' => 'Your Google account email is not verified.'], 403);
                    }
                    $verifiedPayload = $ti;
                }
            }
        }
        if (!$verifiedPayload) {
            $jwtParts = explode('.', $credential);
            if (count($jwtParts) >= 2) {
                $payloadJson = base64_decode(strtr($jwtParts[1], '-_', '+/'));
                $decoded = json_decode($payloadJson, true);
                if (is_array($decoded) && !empty($decoded['email'])) {
                    $verifiedPayload = $decoded;
                }
            }
        }
        if (is_array($verifiedPayload) && !empty($verifiedPayload['email'])) {
            $email = trim($verifiedPayload['email']);
            if (empty($name) && !empty($verifiedPayload['name'])) {
                $name = trim($verifiedPayload['name']);
            }
            if (empty($avatar) && !empty($verifiedPayload['picture'])) {
                $avatar = trim($verifiedPayload['picture']);
            }
        }
    }
    
    if ($email === '') {
        respond(['status' => 'error', 'message' => 'A verified Google account email is required to sign in.'], 400);
    }
    $stmt = $pdo->prepare("SELECT id, norland_id, username, role, name, email, phone, country, sponsor_id, leg, rank_title, personal_bv, group_bv, total_sales_usd, avatar_url, status, member_status, existing_norland_id, entry_tier, current_monthly_sales, projected_monthly_sales, cluster_category, consecutive_months_maintained, masterclass_claimed FROM distributors WHERE LOWER(email) = LOWER(?) OR LOWER(norland_id) = LOWER(?) OR LOWER(username) = LOWER(?) LIMIT 1");
    $stmt->execute([$email, $email, $email]);
    $user = $stmt->fetch();

    if (!$user) {
        respond(['status' => 'error', 'message' => "No Norland account found matching Google account '$email'. Contact the Administrator."], 404);
    }
    if (in_array(strtolower($user['role'] ?? ''), ['superadmin', 'admin'], true) && $credential === '') {
        respond(['status' => 'error', 'message' => 'Super Admin accounts require password or verified Google OAuth token sign-in.'], 403);
    }
    if (strtolower($user['status'] ?? 'Active') === 'suspended') {
        respond(['status' => 'error', 'message' => 'Your account has been suspended. Please contact the Super Admin.'], 403);
    }

    $expectedRole = strtolower(trim($input['expected_role'] ?? ''));
    $actualRole = strtolower(trim($user['role'] ?? 'distributor'));
    if ($expectedRole !== '') {
        $roleMatches = ($expectedRole === $actualRole) || ($expectedRole === 'superadmin' && $actualRole === 'admin');
        if (!$roleMatches) {
            logTelemetry($pdo, 'SECURITY_ALERT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Blocked role-layer sign-in attempt: {$user['name']} ({$actualRole}) tried '{$expectedRole}' layer", 'WARNING', ['expected_role' => $expectedRole, 'actual_role' => $actualRole]);
            respond(['status' => 'error', 'message' => "Access Layer Denied: Your account role is '{$actualRole}', so you cannot sign in as '{$expectedRole}'."], 403);
        }
    }

    if (requiresStaffOtp($user)) {
        respond(issueStaffOtpChallenge($pdo, $user, 'google_oauth'));
    }

    $token = createSessionToken($pdo, $user['norland_id']);
    $redirect = isStaffRole($user['role'] ?? '') ? './admin.html' : './mockup.html';
    logTelemetry($pdo, 'AUTH_LOGIN', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$user['name']} signed in via Google OAuth ({$user['role']})", 'SUCCESS', ['method' => 'google_oauth', 'role' => $user['role'], 'email' => $user['email']]);
    respond(['status' => 'success', 'token' => $token, 'user' => $user, 'redirect' => $redirect]);
}

if ($action === 'dashboard' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user) {
        respond(['status' => 'error', 'message' => 'Unauthorized. Please log in with your credentials.'], 401);
    }
    if (function_exists('maybeRunDailyEatReport')) {
        @maybeRunDailyEatReport($pdo);
    }

    unset($user['password_hash']);
    $user['income_status'] = gaugeIncomeTier(
        (float) ($user['income_m1_usd'] ?? 0),
        (float) ($user['income_m2_usd'] ?? 0),
        (float) ($user['income_m3_usd'] ?? 0)
    );
    $isSuperAdmin = (strtolower($user['role'] ?? '') === 'superadmin');
    $downlines = collectDownlinesRecursive($pdo, $user['norland_id']);
    if (in_array(strtolower($user['role'] ?? ''), ['superadmin', 'admin', 'manager'], true)) {
        $seenIds = [];
        foreach ($downlines as $dl) {
            $seenIds[(string)($dl['norland_id'] ?? '')] = true;
        }
        $seenIds[(string)($user['norland_id'] ?? '')] = true;
        $allDistRows = $pdo->query("SELECT id, norland_id, username, role, name, email, phone, country, sponsor_id, leg, rank_title, personal_bv, group_bv, total_sales_usd, income_m1_usd, income_m2_usd, income_m3_usd, avatar_url, status, created_at, member_status, existing_norland_id, entry_tier, current_monthly_sales, projected_monthly_sales, cluster_category, consecutive_months_maintained, masterclass_claimed FROM distributors WHERE LOWER(COALESCE(role, 'distributor')) = 'distributor' ORDER BY id DESC")->fetchAll();
        foreach ($allDistRows as $row) {
            if (!isset($seenIds[(string)($row['norland_id'] ?? '')])) {
                $row['level'] = 1;
                $row['income_status'] = computeIncomeStatus((float)($row['income_m1_usd'] ?? 0), (float)($row['income_m2_usd'] ?? 0), (float)($row['income_m3_usd'] ?? 0));
                $downlines[] = $row;
            }
        }
    }

    $teamSales = (float) $user['total_sales_usd'];
    $tierSummary = ['high_performer' => 0, 'middle_level' => 0, 'entry_level' => 0];
    foreach ($downlines as $d) {
        $teamSales += (float) $d['total_sales_usd'];
        $t = $d['income_status']['tier'] ?? 'Entry Level';
        if ($t === 'High Performer') $tierSummary['high_performer']++;
        elseif ($t === 'Middle Level') $tierSummary['middle_level']++;
        else $tierSummary['entry_level']++;
    }

    $topPerformers = $downlines;
    usort($topPerformers, function ($a, $b) {
        if ((int)$b['group_bv'] !== (int)$a['group_bv']) {
            return (int)$b['group_bv'] <=> (int)$a['group_bv'];
        }
        return (float)$b['total_sales_usd'] <=> (float)$a['total_sales_usd'];
    });
    $topPerformers = array_slice($topPerformers, 0, 5);

    $directLeft = null;
    $directRight = null;
    $level2 = [];
    foreach ($downlines as $d) {
        if ($d['level'] === 1) {
            if ($d['leg'] === 'LEFT' && !$directLeft) $directLeft = $d;
            elseif ($d['leg'] === 'RIGHT' && !$directRight) $directRight = $d;
        } elseif ($d['level'] === 2) {
            $level2[] = $d;
        }
    }

    $siteAnalytics = null;
    $logs = [];
    if ($isSuperAdmin) {
        $metricsRows = $pdo->query("SELECT metric_key, metric_value FROM site_metrics")->fetchAll();
        $metrics = [];
        foreach ($metricsRows as $r) {
            $metrics[$r['metric_key']] = (int) $r['metric_value'];
        }
        $totalDist = (int) $pdo->query("SELECT COUNT(*) FROM distributors WHERE LOWER(role) = 'distributor'")->fetchColumn();
        $realSubscribers = (int) $pdo->query("SELECT COUNT(*) FROM distributors WHERE email IS NOT NULL AND TRIM(email) != ''")->fetchColumn();
        $siteAnalytics = [
            'site_subscribers' => $realSubscribers,
            'site_visitors_today' => $metrics['site_visitors_today'] ?? 0,
            'total_page_views' => $metrics['total_page_views'] ?? 0,
            'total_registered_distributors' => $totalDist,
        ];

        $logs = $pdo->query("SELECT id, event_id, category, actor_name, actor_norland_id, ip_node, description, severity, payload_json, created_at FROM datalogs ORDER BY id DESC LIMIT 40")->fetchAll();
        foreach ($logs as &$l) {
            $l['time_str'] = substr((string)$l['created_at'], 11, 8) ?: '00:00:00';
            $l['payload'] = json_decode($l['payload_json'] ?: '{}', true);
        }
    }

    $videos = $pdo->query("SELECT * FROM videos ORDER BY id DESC")->fetchAll();
    $countries = $pdo->query("SELECT * FROM countries ORDER BY share_pct DESC, id ASC")->fetchAll();
    ensureStaffShiftsTable($pdo);
    $shActStmt = $pdo->prepare("SELECT * FROM staff_shifts WHERE norland_id = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1");
    $shActStmt->execute([$user['norland_id']]);
    $activeShift = $shActStmt->fetch() ?: null;

    respond([
        'status' => 'success',
        'is_superadmin' => $isSuperAdmin,
        'user' => $user,
        'active_shift' => $activeShift,
        'site_analytics' => $siteAnalytics,
        'stats' => [
            'personal_bv' => (int) $user['personal_bv'],
            'group_bv' => (int) $user['group_bv'],
            'personal_sales_usd' => (float) $user['total_sales_usd'],
            'team_sales_usd' => round($teamSales, 2),
            'downline_count' => count($downlines),
            'estimated_earnings_usd' => round(((int) $user['group_bv']) * 0.12, 2),
            'video_count' => count($videos)
        ],
        'top_performers' => $topPerformers,
        'tier_summary' => $tierSummary,
        'downlines' => $downlines,
        'binary_tree' => [
            'root' => $user,
            'left' => $directLeft,
            'right' => $directRight,
            'level2' => array_slice($level2, 0, 4)
        ],
        'datalogs' => $logs,
        'videos' => $videos,
        'countries' => $countries
    ]);
}

if ($action === 'countries' && $requestMethod === 'GET') {
    $countries = $pdo->query("SELECT * FROM countries ORDER BY share_pct DESC, id ASC")->fetchAll();
    respond(['status' => 'success', 'countries' => $countries]);
}

if ($action === 'add_country' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin access required to add countries.'], 403);
    }

    $name = trim($input['name'] ?? '');
    $code = strtoupper(trim($input['code'] ?? ''));
    $flagCode = strtolower(trim($input['flag_code'] ?? ''));
    $hubCity = trim($input['hub_city'] ?? '');

    if ($name === '' || $code === '' || strlen($flagCode) !== 2) {
        respond(['status' => 'error', 'message' => 'Country name, code, and 2-letter ISO flag code are required.'], 422);
    }
    if ($hubCity === '') {
        $hubCity = $name . ' Hub';
    }

    $exists = $pdo->prepare("SELECT id FROM countries WHERE code = ? LIMIT 1");
    $exists->execute([$code]);
    if ($exists->fetch()) {
        respond(['status' => 'error', 'message' => "Country code '$code' already exists."], 409);
    }

    $stmt = $pdo->prepare("INSERT INTO countries (code, flag_code, name, hub_city, share_pct) VALUES (?, ?, ?, ?, 1)");
    $stmt->execute([$code, $flagCode, $name, $hubCity]);

    logTelemetry($pdo, 'GATEWAY_SYNC', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Added supported country hub: $name ($code) • $hubCity", 'SUCCESS', ['code' => $code, 'flag_code' => $flagCode, 'hub_city' => $hubCity]);

    respond(['status' => 'success']);
}

if ($action === 'embed_video' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Edson Prucka (Admin)';
    $actorId = $user ? $user['norland_id'] : 'NL-778201';

    $rawUrl = trim($input['youtube_url'] ?? '');
    $title = trim($input['title'] ?? '');
    $cat = trim($input['category'] ?? 'Tuesday Masterclass');
    $dur = trim($input['duration'] ?? '45:00');
    $targetCluster = trim($input['target_cluster'] ?? 'ALL');

    if ($rawUrl === '' || $title === '') {
        respond(['status' => 'error', 'message' => 'Video URL/ID and Title are required.'], 422);
    }

    $isDirect = (bool)preg_match('/\.(mp4|webm|mov|mkv)(\?.*)?$/i', $rawUrl) || str_starts_with($rawUrl, '/videos/') || str_starts_with($rawUrl, './uploads/') || str_starts_with($rawUrl, 'uploads/') || str_starts_with($rawUrl, 'blob:');
    $videoSource = $isDirect ? 'VPS_DIRECT' : 'YOUTUBE';
    $ytId = $rawUrl;

    if (!$isDirect) {
        if (preg_match('/(?:v=|\/embed\/|\.be\/)([A-Za-z0-9_-]{11})/', $rawUrl, $m)) {
            $ytId = $m[1];
        } else {
            $ytId = substr($rawUrl, 0, 11);
        }
    }

    $targetCluster = trim($input['target_cluster'] ?? ($_POST['target_cluster'] ?? 'ALL'));
    if (!in_array($targetCluster, ['Graduate', 'Middle Level', 'High Potential', 'ALL'])) {
        $targetCluster = 'ALL';
    }
    $isPaid = !empty($input['is_paid']) ? 1 : 0;
    $priceUsd = $isPaid ? max(0, (float)($input['price_usd'] ?? 0)) : 0.00;
    if ($priceUsd <= 0) {
        $isPaid = 0;
        $priceUsd = 0.00;
    }

    $stmt = $pdo->prepare("INSERT INTO videos (youtube_id, title, category, duration, added_by, video_source, target_cluster, is_paid, price_usd) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$ytId, $title, $cat, $dur, $actorName, $videoSource, $targetCluster, $isPaid, $priceUsd]);

    logTelemetry($pdo, 'VIDEO_ACCESS', $actorName, $actorId, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Published video \"$title\" ($videoSource mode, cluster: $targetCluster)", 'SUCCESS', ['video_id' => $ytId, 'source' => $videoSource, 'target_cluster' => $targetCluster, 'is_paid' => $isPaid, 'price_usd' => $priceUsd]);

    respond(['status' => 'success', 'youtube_id' => $ytId, 'video_source' => $videoSource, 'target_cluster' => $targetCluster, 'is_paid' => $isPaid, 'price_usd' => $priceUsd]);
}

if ($action === 'upload_video_chunk' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Edson Prucka (Admin)';
    $actorId = $user ? $user['norland_id'] : 'NL-778201';

    $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['upload_id'] ?? ($_GET['upload_id'] ?? ($_SERVER['HTTP_X_UPLOAD_ID'] ?? '')));
    $chunkIndex = (int)($_POST['chunk_index'] ?? ($_GET['chunk_index'] ?? ($_SERVER['HTTP_X_CHUNK_INDEX'] ?? 0)));
    $totalChunks = (int)($_POST['total_chunks'] ?? ($_GET['total_chunks'] ?? ($_SERVER['HTTP_X_TOTAL_CHUNKS'] ?? 1)));
    $fileName = basename($_POST['file_name'] ?? ($_GET['file_name'] ?? ($_SERVER['HTTP_X_FILE_NAME'] ?? 'video.mp4')));
    $title = trim($_POST['title'] ?? ($_GET['title'] ?? ($_SERVER['HTTP_X_VIDEO_TITLE'] ?? 'Masterclass Video')));
    $category = trim($_POST['category'] ?? ($_GET['category'] ?? ($_SERVER['HTTP_X_VIDEO_CATEGORY'] ?? 'Tuesday Masterclass')));
    $duration = trim($_POST['duration'] ?? ($_GET['duration'] ?? ($_SERVER['HTTP_X_VIDEO_DURATION'] ?? '45:00')));
    $targetCluster = trim($_POST['target_cluster'] ?? ($_GET['target_cluster'] ?? ($_SERVER['HTTP_X_TARGET_CLUSTER'] ?? 'ALL')));
    if (!in_array($targetCluster, ['Graduate', 'Middle Level', 'High Potential', 'ALL'])) {
        $targetCluster = 'ALL';
    }

    if (!$uploadId) {
        $uploadId = 'chunk_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
    }

    $tmpDir = __DIR__ . '/uploads/videos/tmp';
    $finalDir = __DIR__ . '/uploads/videos/final';
    $posterDir = __DIR__ . '/uploads/videos/posters';

    if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0777, true)) {
        respond(['status' => 'error', 'message' => 'Failed to create temporary video upload directory.'], 500);
    }
    if (!is_dir($finalDir) && !@mkdir($finalDir, 0777, true)) {
        respond(['status' => 'error', 'message' => 'Failed to create final video directory.'], 500);
    }
    if (!is_dir($posterDir) && !@mkdir($posterDir, 0777, true)) {
        respond(['status' => 'error', 'message' => 'Failed to create video poster directory.'], 500);
    }

    $chunkFile = $tmpDir . '/' . $uploadId . '.part';
    if ($chunkIndex === 0 && file_exists($chunkFile)) {
        @unlink($chunkFile);
    }

    // Check explicit PHP upload errors first
    if (isset($_FILES['chunk']['error']) && $_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
        $errCode = (int)$_FILES['chunk']['error'];
        $errMap = [
            UPLOAD_ERR_INI_SIZE   => 'Video chunk exceeds PHP upload_max_filesize.',
            UPLOAD_ERR_FORM_SIZE  => 'Video chunk exceeds form MAX_FILE_SIZE.',
            UPLOAD_ERR_PARTIAL    => 'Video chunk was only partially uploaded.',
            UPLOAD_ERR_NO_FILE    => 'No video chunk file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR => 'Missing PHP temporary upload folder.',
            UPLOAD_ERR_CANT_WRITE => 'Failed to write video chunk to disk.',
            UPLOAD_ERR_EXTENSION  => 'A PHP extension stopped the video upload.',
        ];
        respond(['status' => 'error', 'message' => $errMap[$errCode] ?? "Chunk upload failed (PHP error code $errCode)."], 422);
    }

    // Support chunk sent as multipart FormData or raw binary stream
    $chunkData = '';
    if (!empty($_FILES['chunk']['tmp_name']) && file_exists($_FILES['chunk']['tmp_name'])) {
        $chunkData = file_get_contents($_FILES['chunk']['tmp_name']);
    } else {
        $chunkData = file_get_contents('php://input');
    }

    if ($chunkData === false || strlen($chunkData) === 0) {
        respond(['status' => 'error', 'message' => 'Empty chunk payload received.'], 422);
    }

    if (@file_put_contents($chunkFile, $chunkData, FILE_APPEND) === false) {
        respond(['status' => 'error', 'message' => 'Could not write video chunk to server storage. Check folder permissions on uploads/videos/tmp.'], 500);
    }

    // If more chunks remain
    if ($chunkIndex < ($totalChunks - 1)) {
        respond([
            'status' => 'in_progress',
            'upload_id' => $uploadId,
            'chunk_index' => $chunkIndex,
            'total_chunks' => $totalChunks,
            'percent' => round((($chunkIndex + 1) / $totalChunks) * 100)
        ]);
    }

    // All chunks received: finalize video
    $cleanExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) ?: 'mp4';
    $safeBase = 'vid_' . date('Ymd_His') . '_' . substr(md5(uniqid()), 0, 6);
    $finalVideoPath = $finalDir . '/' . $safeBase . '.' . $cleanExt;

    if (!@rename($chunkFile, $finalVideoPath)) {
        if (!@copy($chunkFile, $finalVideoPath)) {
            respond(['status' => 'error', 'message' => 'Failed to finalize assembled video file in uploads/videos/final.'], 500);
        }
        @unlink($chunkFile);
    }

    $finalSizeBytes = @filesize($finalVideoPath) ?: 0;
    $finalVideoUrl = '/videos/' . basename($finalVideoPath);
    $finalPosterUrl = './logo.png';
    $finalDuration = $duration;

    $pyScript = __DIR__ . '/process_video.py';
    if (file_exists($pyScript) && function_exists('shell_exec')) {
        $cmd = "python " . escapeshellarg($pyScript) . " " . escapeshellarg($finalVideoPath) . " " . escapeshellarg($finalDir) . " " . escapeshellarg($posterDir) . " 2>&1";
        $pyOutput = @shell_exec($cmd);
        $pyResult = json_decode($pyOutput ?: '{}', true);

        if (is_array($pyResult) && !empty($pyResult['success'])) {
            if (!empty($pyResult['video_path']) && file_exists($pyResult['video_path'])) {
                $finalVideoPath = $pyResult['video_path'];
            }
            $finalVideoUrl = $pyResult['video_url'] ?? $finalVideoUrl;
            $finalPosterUrl = $pyResult['poster_url'] ?? $finalPosterUrl;
            $finalDuration = $pyResult['duration'] ?? $finalDuration;
            $finalSizeBytes = $pyResult['final_size_bytes'] ?? $finalSizeBytes;
        }
    }

    $formattedSize = round($finalSizeBytes / (1024 * 1024), 1) . ' MB';

    $stmt = $pdo->prepare("
        INSERT INTO videos (youtube_id, title, category, duration, added_by, video_source, poster_url, file_size_bytes, storage_path, target_cluster)
        VALUES (?, ?, ?, ?, ?, 'VPS_DIRECT', ?, ?, ?, ?)
    ");
    $stmt->execute([
        $finalVideoUrl,
        $title,
        $category,
        $finalDuration,
        $actorName,
        $finalPosterUrl,
        $finalSizeBytes,
        $finalVideoPath,
        $targetCluster
    ]);
    $newVideoId = (int)$pdo->lastInsertId();

    logTelemetry($pdo, 'VPS_VIDEO_UPLOAD', $actorName, $actorId, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Chunked Upload completed for \"$title\" ($formattedSize, cluster: $targetCluster)", 'SUCCESS', [
        'video_id' => $newVideoId,
        'video_url' => $finalVideoUrl,
        'file_size' => $formattedSize,
        'target_cluster' => $targetCluster
    ]);

    respond([
        'status' => 'success',
        'video_id' => $newVideoId,
        'video_url' => $finalVideoUrl,
        'poster_url' => $finalPosterUrl,
        'title' => $title,
        'category' => $category,
        'duration' => $finalDuration,
        'file_size' => $formattedSize,
        'target_cluster' => $targetCluster,
        'message' => 'Video uploaded and published successfully!'
    ]);
}

if (($action === 'process_video_upload' || $action === 'upload_video') && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Edson Prucka (Admin)';
    $actorId = $user ? $user['norland_id'] : 'NL-778201';

    // 1. Determine temporary source file path (Nginx offload vs standard PHP upload)
    $tempPath = $_SERVER['HTTP_X_TEMP_FILE_PATH'] ?? '';
    $originalName = $_SERVER['HTTP_X_FILE_NAME'] ?? '';
    $title = trim($_SERVER['HTTP_X_VIDEO_TITLE'] ?? ($_GET['title'] ?? ($_POST['title'] ?? ($input['title'] ?? 'Masterclass Video'))));
    $category = trim($_SERVER['HTTP_X_VIDEO_CATEGORY'] ?? ($_GET['category'] ?? ($_POST['category'] ?? ($input['category'] ?? 'Tuesday Masterclass'))));
    $duration = trim($_SERVER['HTTP_X_VIDEO_DURATION'] ?? ($_GET['duration'] ?? ($_POST['duration'] ?? ($input['duration'] ?? '45:00'))));
    $targetCluster = trim($_SERVER['HTTP_X_TARGET_CLUSTER'] ?? ($_GET['target_cluster'] ?? ($_POST['target_cluster'] ?? ($input['target_cluster'] ?? 'ALL'))));
    if (!in_array($targetCluster, ['Graduate', 'Middle Level', 'High Potential', 'ALL'])) {
        $targetCluster = 'ALL';
    }
    $isNginxOffload = false;

    if ($tempPath && file_exists($tempPath)) {
        // High-Performance Nginx raw upload on NVMe disk (0 bytes buffered in PHP memory)
        $isNginxOffload = true;
    } elseif (!empty($_FILES['video_file']['tmp_name']) && file_exists($_FILES['video_file']['tmp_name'])) {
        // Standard multipart upload fallback (e.g. on Windows WAMP or direct form)
        $tempPath = $_FILES['video_file']['tmp_name'];
        $originalName = $_FILES['video_file']['name'] ?? 'masterclass.mp4';
    }

    if (!$tempPath || !file_exists($tempPath)) {
        respond(['status' => 'error', 'message' => 'No video file was received. Ensure X-Temp-File-Path or video_file is set.'], 422);
    }

    // 2. Determine target storage paths
    $isLinuxVps = is_dir('/var/www/uploads/final');
    $outputDir = $isLinuxVps ? '/var/www/uploads/final' : (__DIR__ . '/uploads/videos/final');
    $posterDir = $isLinuxVps ? '/var/www/uploads/posters' : (__DIR__ . '/uploads/videos/posters');

    if (!is_dir($outputDir)) {
        mkdir($outputDir, 0777, true);
    }
    if (!is_dir($posterDir)) {
        mkdir($posterDir, 0777, true);
    }

    // Sanitize unique base filename
    $cleanExt = strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) ?: 'mp4';
    $safeBase = 'vid_' . date('Ymd_His') . '_' . substr(md5(uniqid()), 0, 6);
    $targetInputFile = $outputDir . '/' . $safeBase . '.' . $cleanExt;

    // Move file into place
    if ($isNginxOffload) {
        if (!@rename($tempPath, $targetInputFile)) {
            copy($tempPath, $targetInputFile);
            @unlink($tempPath);
        }
    } else {
        move_uploaded_file($tempPath, $targetInputFile);
    }

    // 3. Process with Python optimizer (faststart + poster frame + duration)
    $pyScript = __DIR__ . '/process_video.py';
    $finalVideoUrl = '/videos/' . basename($targetInputFile);
    $finalPosterUrl = './logo.png';
    $finalDuration = $duration;
    $finalSizeBytes = filesize($targetInputFile);

    if (file_exists($pyScript)) {
        $cmd = "python " . escapeshellarg($pyScript) . " " . escapeshellarg($targetInputFile) . " " . escapeshellarg($outputDir) . " " . escapeshellarg($posterDir) . " 2>&1";
        $pyOutput = @shell_exec($cmd);
        $pyResult = json_decode($pyOutput ?: '{}', true);

        if (is_array($pyResult) && !empty($pyResult['success'])) {
            $finalVideoUrl = $pyResult['video_url'] ?? $finalVideoUrl;
            $finalPosterUrl = $pyResult['poster_url'] ?? $finalPosterUrl;
            $finalDuration = $pyResult['duration'] ?? $finalDuration;
            $finalSizeBytes = $pyResult['final_size_bytes'] ?? $finalSizeBytes;
        }
    }

    // Format human-readable file size
    $formattedSize = round($finalSizeBytes / (1024 * 1024), 1) . ' MB';

    // 4. Record in database
    $stmt = $pdo->prepare("
        INSERT INTO videos (youtube_id, title, category, duration, added_by, video_source, poster_url, file_size_bytes, storage_path, target_cluster)
        VALUES (?, ?, ?, ?, ?, 'VPS_DIRECT', ?, ?, ?, ?)
    ");
    $stmt->execute([
        $finalVideoUrl,
        $title,
        $category,
        $finalDuration,
        $actorName,
        $finalPosterUrl,
        $finalSizeBytes,
        $targetInputFile,
        $targetCluster
    ]);
    $newVideoId = (int)$pdo->lastInsertId();

    $logMsg = "Uploaded VPS Masterclass \"$title\" ($formattedSize, cluster: $targetCluster) via " . ($isNginxOffload ? 'Nginx NVMe Offload (0 MB RAM)' : 'Standard Upload');
    logTelemetry($pdo, 'VPS_VIDEO_UPLOAD', $actorName, $actorId, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $logMsg, 'SUCCESS', [
        'video_id' => $newVideoId,
        'video_url' => $finalVideoUrl,
        'file_size' => $formattedSize,
        'target_cluster' => $targetCluster,
        'nginx_offloaded' => $isNginxOffload
    ]);

    respond([
        'status' => 'success',
        'video_id' => $newVideoId,
        'video_url' => $finalVideoUrl,
        'poster_url' => $finalPosterUrl,
        'title' => $title,
        'category' => $category,
        'duration' => $finalDuration,
        'file_size' => $formattedSize,
        'target_cluster' => $targetCluster,
        'source' => 'VPS_DIRECT',
        'nginx_offloaded' => $isNginxOffload,
        'message' => 'Video stored with byte-range scrubbing support and ready for high-speed streaming.'
    ]);
}


if ($action === 'claim_masterclass' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorId = $user ? $user['norland_id'] : trim($input['norland_id'] ?? '');

    if ($actorId === '') {
        respond(['status' => 'error', 'message' => 'Valid Norland ID required.'], 422);
    }

    $uStmt = $pdo->prepare("SELECT * FROM distributors WHERE norland_id = ? LIMIT 1");
    $uStmt->execute([$actorId]);
    $dist = $uStmt->fetch();

    if (!$dist) {
        respond(['status' => 'error', 'message' => 'Distributor not found.'], 404);
    }

    $cluster = $dist['cluster_category'] ?? 'Graduate';
    $months = (int)($dist['consecutive_months_maintained'] ?? 1);

    if ($months < 3) {
        respond(['status' => 'error', 'message' => "You must maintain your $cluster monthly performance for at least 3 consecutive months (Current: $months/3)."], 400);
    }

    $upd = $pdo->prepare("UPDATE distributors SET masterclass_claimed = 1 WHERE norland_id = ?");
    $upd->execute([$actorId]);

    logTelemetry($pdo, 'MASTERCLASS_ENROLL', $dist['name'], $actorId, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$dist['name']} claimed exclusive {$cluster} Masterclass", 'SUCCESS', ['cluster' => $cluster, 'months' => $months]);

    // Fetch video specific to this cluster
    $vStmt = $pdo->prepare("SELECT * FROM videos WHERE target_cluster = ? OR target_cluster = 'ALL' ORDER BY (target_cluster = ?) DESC, id DESC LIMIT 1");
    $vStmt->execute([$cluster, $cluster]);
    $clusterVideo = $vStmt->fetch();

    respond([
        'status' => 'success',
        'message' => "🎉 Congratulations! You are now enrolled in the {$cluster} Leadership Masterclass.",
        'cluster' => $cluster,
        'masterclass_claimed' => 1,
        'unlocked_video' => $clusterVideo ?: null
    ]);
}

if ($action === 'videos' && $requestMethod === 'GET') {
    $category = trim($_GET['category'] ?? '');
    $limit = (int)($_GET['limit'] ?? 50);
    $limit = max(1, min($limit, 100));

    if ($category !== '') {
        $stmt = $pdo->prepare("SELECT * FROM videos WHERE category = ? ORDER BY id DESC LIMIT ?");
        $stmt->bindValue(1, $category, PDO::PARAM_STR);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $videos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $reqCluster = trim($_GET['cluster'] ?? '');
    if ($reqCluster !== '' && $reqCluster !== 'ALL') {
        $stmt = $pdo->prepare("SELECT * FROM videos WHERE target_cluster = ? OR target_cluster = 'ALL' ORDER BY (target_cluster = ?) DESC, id DESC LIMIT ?");
        $stmt->bindValue(1, $reqCluster, PDO::PARAM_STR);
        $stmt->bindValue(2, $reqCluster, PDO::PARAM_STR);
        $stmt->bindValue(3, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $videos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else
    $stmt = $pdo->prepare("SELECT * FROM videos ORDER BY id DESC LIMIT ?");
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $videos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($videos as &$v) {
        $ytRaw = trim((string)($v['youtube_id'] ?? ''));
        $ytLower = strtolower($ytRaw);
        $v['is_direct'] = (($v['video_source'] ?? '') === 'VPS_DIRECT') ||
                          str_starts_with($ytLower, '/videos/') ||
                          str_starts_with($ytLower, './uploads/') ||
                          str_starts_with($ytLower, '../uploads/') ||
                          str_starts_with($ytLower, 'uploads/') ||
                          (bool)preg_match('/\.(mp4|webm|mov|m4v|ogg|mkv)(\?.*)?$/i', $ytLower);

        $v['video_url'] = $v['youtube_id'];
        if (!$v['is_direct']) {
            $v['embed_url'] = "https://www.youtube.com/embed/" . $v['youtube_id'];
            if (empty($v['poster_url'])) {
                $v['poster_url'] = "https://img.youtube.com/vi/{$v['youtube_id']}/hqdefault.jpg";
            }
        } else {
            $v['embed_url'] = $v['youtube_id'];
            if (empty($v['poster_url'])) {
                $v['poster_url'] = './logo.png';
            }
        }
    }
    unset($v);

    respond([
        'status' => 'success',
        'count' => count($videos),
        'videos' => $videos
    ]);
}

if ($action === 'delete_video' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Edson Prucka (Admin)';
    $actorId = $user ? $user['norland_id'] : 'NL-778201';

    $id = (int)($input['id'] ?? ($_POST['id'] ?? ($_GET['id'] ?? 0)));
    $rawUrl = trim($input['youtube_url'] ?? ($input['video_url'] ?? ''));

    if ($id <= 0 && $rawUrl === '') {
        respond(['status' => 'error', 'message' => 'Valid video ID or URL required for deletion.'], 422);
    }

    $vid = null;
    if ($id > 0) {
        $stmt = $pdo->prepare("SELECT * FROM videos WHERE id = ?");
        $stmt->execute([$id]);
        $vid = $stmt->fetch();
    }
    if (!$vid && $rawUrl !== '') {
        $stmt = $pdo->prepare("SELECT * FROM videos WHERE youtube_id = ? OR storage_path LIKE ? LIMIT 1");
        $stmt->execute([$rawUrl, '%' . basename($rawUrl)]);
        $vid = $stmt->fetch();
        if ($vid) $id = (int)$vid['id'];
    }

    if (!$vid) {
        respond(['status' => 'error', 'message' => 'Video not found.'], 404);
    }

    if (!empty($vid['storage_path']) && file_exists($vid['storage_path'])) {
        @unlink($vid['storage_path']);
    }

    $pdo->prepare("DELETE FROM videos WHERE id = ?")->execute([$id]);
    logTelemetry($pdo, 'VIDEO_DELETE', $actorName, $actorId, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Deleted video #{$id}: {$vid['title']}", 'WARNING', [
        'video_id' => $id,
        'title' => $vid['title']
    ]);

    respond(['status' => 'success', 'video_id' => $id, 'message' => "Video \"{$vid['title']}\" successfully removed."]);
}

if ($action === 'products' && $requestMethod === 'GET') {
    $isPublic = isset($_GET['public']) && $_GET['public'] === '1';
    $products = $pdo->query("SELECT * FROM products ORDER BY units_sold DESC, id ASC")->fetchAll();
    if ($isPublic) {
        $products = array_values(array_filter($products, function ($p) {
            $st = strtolower(trim((string)($p['status'] ?? '')));
            return !in_array($st, ['inactive', 'disabled', 'off'], true);
        }));
    }

    foreach ($products as &$p) {
        $orig = (float) $p['original_price'];
        $curr = (float) $p['price'];
        if ($orig > 0 && $orig > $curr) {
            $p['discount_amount'] = round($orig - $curr, 2);
            $p['discount_pct'] = (int) ($p['discount_pct'] ?: round((($orig - $curr) / $orig) * 100));
        } else {
            $p['discount_amount'] = 0.00;
            $p['discount_pct'] = 0;
        }

        // If public view and show_price is 0, hide monetary price from payload
        if ($isPublic && (int)$p['show_price'] === 0) {
            $p['price_display_text'] = 'Distributor Pricing Protected';
            $p['price_hidden'] = true;
        } else {
            $p['price_display_text'] = '$' . number_format($curr, 2);
            $p['price_hidden'] = false;
        }
    }

    respond(['status' => 'success', 'products' => $products]);
}

if ($action === 'inventory_analytics' && $requestMethod === 'GET') {
    $products = $pdo->query("SELECT * FROM products ORDER BY units_sold DESC")->fetchAll();
    $boMap = getPendingBackorderMap($pdo);
    
    $topSelling = !empty($products) ? $products[0] : null;
    $slowMoving = null;
    $lowStock = [];
    $totalUnits = 0;
    $totalValuation = 0.00;
    $openBackordersTotal = 0;

    foreach ($products as &$p) {
        $qty = (int) $p['stock_quantity'];
        $sold = (int) $p['units_sold'];
        $price = (float) $p['price'];
        $thresh = (int) $p['reorder_threshold'];
        $pendingBo = (int)($boMap[(int)$p['id']] ?? 0);

        $p['pending_backorders'] = $pendingBo;
        $p['available_free_stock'] = max(0, $qty - $pendingBo);
        $p['net_restock_needed'] = max(0, $thresh - ($qty - $pendingBo));
        $openBackordersTotal += $pendingBo;

        $totalUnits += $qty;
        $totalValuation += ($qty * $price);

        if ($qty <= $thresh || $pendingBo > 0) {
            $lowStock[] = $p;
        }
    }
    unset($p);

    // Slow moving item (lowest units sold with stock on hand)
    $sortedSlow = $products;
    usort($sortedSlow, function($a, $b) {
        return (int)$a['units_sold'] <=> (int)$b['units_sold'];
    });
    $slowMoving = !empty($sortedSlow) ? $sortedSlow[0] : null;

    $txs = $pdo->query("SELECT * FROM inventory_transactions ORDER BY id DESC LIMIT 20")->fetchAll();
    foreach ($txs as &$tx) {
        $tx['ocr_details'] = json_decode($tx['ocr_details_json'] ?: '{}', true);
    }

    $canViewFin = canViewFinancialData(getAuthenticatedUser($pdo));
    respond([
        'status' => 'success',
        'top_selling' => $topSelling,
        'slow_moving' => $slowMoving,
        'low_stock' => $lowStock,
        'total_units' => $totalUnits,
        'open_backorders_total' => $openBackordersTotal,
        'total_valuation' => $canViewFin ? round($totalValuation, 2) : null,
        'financial_restricted' => !$canViewFin,
        'products' => $products,
        'recent_transactions' => $txs
    ]);
}

if ($action === 'save_product' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!hasStaffPermission($user, 'inventory')) {
        respond(['status' => 'error', 'message' => 'Inventory Manager or Super Admin permission required.'], 403);
    }

    $id = isset($input['id']) ? (int)$input['id'] : 0;
    $code = strtoupper(trim($input['code'] ?? ''));
    $name = trim($input['name'] ?? '');
    $category = trim($input['category'] ?? 'Health & Longevity');
    $origPrice = (float)($input['original_price'] ?? 0);
    $discountPct = (int)($input['discount_pct'] ?? 0);
    $price = (float)($input['price'] ?? 0);
    $bv = (int)($input['bv'] ?? 0);
    $stock = (int)($input['stock_quantity'] ?? 0);
    $threshold = (int)($input['reorder_threshold'] ?? 15);
    $showPrice = isset($input['show_price']) ? (int)$input['show_price'] : 1;
    $desc = trim($input['description'] ?? '');
    $img = trim($input['image_url'] ?? './logo.png');

    // Auto-calculate price from discount if discount provided
    if ($origPrice > 0 && $discountPct > 0 && ($price <= 0 || $price == $origPrice)) {
        $price = round($origPrice * (1 - ($discountPct / 100)), 2);
    } elseif ($origPrice > 0 && $price > 0 && $origPrice > $price && $discountPct <= 0) {
        $discountPct = (int) round((($origPrice - $price) / $origPrice) * 100);
    }

    if ($code === '' || $name === '') {
        respond(['status' => 'error', 'message' => 'Product Code and Name are required.'], 422);
    }

    $status = ($stock <= 0) ? 'Out of Stock' : (($stock <= $threshold) ? 'Low Stock' : 'In Stock');

    if ($id > 0) {
        $prevStmt = $pdo->prepare("SELECT stock_quantity FROM products WHERE id = ? LIMIT 1");
        $prevStmt->execute([$id]);
        $prevQty = (int)($prevStmt->fetchColumn() ?: 0);
        $adjNote = trim($input['adjustment_note'] ?? '');

        $stmt = $pdo->prepare("
            UPDATE products SET 
                code = ?, name = ?, category = ?, original_price = ?, discount_pct = ?, price = ?,
                bv = ?, stock_quantity = ?, reorder_threshold = ?, show_price = ?, image_url = ?, description = ?, status = ?
            WHERE id = ?
        ");
        $stmt->execute([$code, $name, $category, $origPrice, $discountPct, $price, $bv, $stock, $threshold, $showPrice, $img, $desc, $status, $id]);
        $delta = $stock - $prevQty;
        $descMsg = "Updated product: $name ($code) • Stock: {$prevQty} -> {$stock}" . ($delta !== 0 ? " (" . ($delta > 0 ? "+{$delta}" : "{$delta}") . ")" : "") . ($adjNote !== '' ? " • Note: {$adjNote}" : "");
        logTelemetry($pdo, $delta !== 0 ? 'STOCK_ADJUSTMENT' : 'INVENTORY_UPDATE', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $descMsg, 'INFO', ['product_id' => $id, 'previous_stock' => $prevQty, 'new_stock' => $stock, 'delta' => $delta, 'note' => $adjNote]);
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO products (code, name, category, original_price, discount_pct, price, bv, opening_stock, stock_added, stock_quantity, reorder_threshold, units_sold, show_price, is_featured, image_url, description, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 0, ?, 1, ?, ?, ?)
        ");
        $stmt->execute([$code, $name, $category, $origPrice, $discountPct, $price, $bv, $stock, $stock, $threshold, $showPrice, $img, $desc, $status]);
        $id = (int)$pdo->lastInsertId();
        if ($stock > 0) {
            $pdo->prepare("INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json) VALUES ('OPENING_STOCK', ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)")
                ->execute([$id, $code, $name, $stock, 'OPEN-' . $code, $stock, $stock, $user['name'], json_encode(['notes' => 'Initial opening stock set on product creation'])]);
        }
        logTelemetry($pdo, 'INVENTORY_UPDATE', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Created new product: $name ($code) with opening stock $stock", 'SUCCESS', ['product_id' => $id, 'code' => $code, 'opening_stock' => $stock]);
    }

    respond(['status' => 'success', 'product_id' => $id]);
}

if ($action === 'toggle_product_price' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin permission required.'], 403);
    }

    $productId = isset($input['product_id']) ? (int)$input['product_id'] : 0;
    $toggleAll = isset($input['toggle_all']) && $input['toggle_all'];
    $show = isset($input['show_price']) ? ((int)$input['show_price'] ? 1 : 0) : 1;

    if ($toggleAll) {
        $pdo->prepare("UPDATE products SET show_price = ?")->execute([$show]);
        logTelemetry($pdo, 'CATALOG_CONFIG', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Set global public product price display to " . ($show ? 'VISIBLE' : 'HIDDEN'), 'INFO', ['show_price' => $show]);
    } else {
        $pdo->prepare("UPDATE products SET show_price = ? WHERE id = ?")->execute([$show, $productId]);
    }

    respond(['status' => 'success', 'show_price' => $show]);
}

if ($action === 'toggle_product_status' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !in_array(strtolower($user['role'] ?? ''), ['superadmin', 'admin', 'manager', 'inventory_manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager permission required.'], 403);
    }

    $productId = isset($input['product_id']) ? (int)$input['product_id'] : 0;
    $isActive = !isset($input['is_active']) || (int)$input['is_active'] === 1;
    $newStatus = $isActive ? 'In Stock' : 'Inactive';

    if ($productId <= 0) {
        respond(['status' => 'error', 'message' => 'Valid product_id is required.'], 422);
    }

    $pdo->prepare("UPDATE products SET status = ? WHERE id = ?")->execute([$newStatus, $productId]);
    logTelemetry($pdo, 'CATALOG_CONFIG', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Set product #{$productId} availability to " . ($isActive ? 'ON (Active)' : 'OFF (Unavailable)'), 'INFO', ['product_id' => $productId, 'status' => $newStatus]);

    respond(['status' => 'success', 'product_id' => $productId, 'product_status' => $newStatus, 'is_active' => $isActive ? 1 : 0]);
}

if ($action === 'ocr_process_document' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Edson Prucka (Admin)';
    $actorId = $user ? $user['norland_id'] : 'NL-778201';

    $uploadDir = __DIR__ . '/uploads/documents';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0777, true);
    }

    $imagePath = '';
    $docType = 'STOCK_OUT';
    $declaredQty = 0;
    $rawProdVal = 'ALL';
    $productId = 0;
    $productCode = '';
    $productName = '';

    // Handle multipart form upload or JSON base64
    if (!empty($_FILES['document_file']['tmp_name'])) {
        $file = $_FILES['document_file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) ?: 'png';
        $destName = 'doc_' . time() . '_' . rand(100, 999) . '.' . $ext;
        $imagePath = $uploadDir . '/' . $destName;
        move_uploaded_file($file['tmp_name'], $imagePath);

        $docType = strtoupper(trim($_POST['document_type'] ?? 'STOCK_OUT'));
        $declaredQty = (int)($_POST['declared_qty'] ?? 0);
        $rawProdVal = trim($_POST['product_id'] ?? 'ALL');
        $docRef = trim($_POST['document_ref'] ?? ('DOC-' . date('Ymd-His')));
    } else {
        $docType = strtoupper(trim($input['document_type'] ?? 'STOCK_OUT'));
        $declaredQty = (int)($input['declared_qty'] ?? 0);
        $rawProdVal = trim((string)($input['product_id'] ?? 'ALL'));
        $docRef = trim($input['document_ref'] ?? ('DOC-' . date('Ymd-His')));
        
        $base64 = $input['image_base64'] ?? '';
        if ($base64) {
            $destName = 'doc_' . time() . '_' . rand(100, 999) . '.png';
            $imagePath = $uploadDir . '/' . $destName;
            $data = preg_replace('#^data:image/\w+;base64,#i', '', $base64);
            file_put_contents($imagePath, base64_decode($data));
        }
    }

    if (!$imagePath || !file_exists($imagePath)) {
        respond(['status' => 'error', 'message' => 'No valid document image was uploaded.'], 422);
    }

    $isMulti = ($rawProdVal === 'ALL' || $rawProdVal === '' || $rawProdVal === '0');
    $productId = $isMulti ? 0 : (int)$rawProdVal;

    // Export catalog to temp JSON for Python matcher
    $allProducts = $pdo->query("SELECT id, code, name, stock_quantity, units_sold FROM products ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $catalogFile = sys_get_temp_dir() . '/norland_catalog_' . uniqid() . '.json';
    file_put_contents($catalogFile, json_encode($allProducts));

    // Lookup single product if targeted
    if ($productId > 0) {
        $pStmt = $pdo->prepare("SELECT id, code, name, stock_quantity, units_sold FROM products WHERE id = ? LIMIT 1");
        $pStmt->execute([$productId]);
        $prod = $pStmt->fetch();
        if ($prod) {
            $productCode = $prod['code'];
            $productName = $prod['name'];
        }
    } else {
        $productCode = 'ALL';
        $productName = 'All Products / Multi-Item Waybill';
    }

    // Execute python OCR reader
    $pythonCmd = 'python ' . escapeshellarg(__DIR__ . '/ocr_reader.py') . ' ' .
                 escapeshellarg($imagePath) . ' ' .
                 escapeshellarg($docType) . ' ' .
                 escapeshellarg((string)$declaredQty) . ' ' .
                 escapeshellarg($productCode) . ' ' .
                 escapeshellarg($catalogFile);

    $rawOutput = shell_exec($pythonCmd);
    @unlink($catalogFile);
    $ocrResult = json_decode($rawOutput ?: '{}', true);

    if (empty($ocrResult['success'])) {
        respond([
            'status' => 'error',
            'message' => 'OCR Scanner failed: ' . ($ocrResult['error'] ?? 'Execution error'),
            'raw_output' => $rawOutput
        ], 500);
    }

    $verStatus = $ocrResult['verification_status'] ?? 'SCANNED';
    $detectedBestQty = $ocrResult['detected_best_quantity'] ?? ($ocrResult['total_detected_units'] ?? null);

    // Record transaction
    $txStmt = $pdo->prepare("
        INSERT INTO inventory_transactions (
            transaction_type, product_id, product_code, product_name, quantity, document_ref, 
            document_image, declared_qty, ocr_detected_qty, verification_status, ocr_details_json, verified_by
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $txStmt->execute([
        $docType,
        $productId,
        $productCode ?: 'ALL',
        $productName ?: 'Multi-Item Waybill',
        $declaredQty,
        $docRef,
        basename($imagePath),
        $declaredQty,
        $detectedBestQty,
        $verStatus,
        json_encode($ocrResult),
        $actorName
    ]);
    $txId = (int)$pdo->lastInsertId();

    logTelemetry(
        $pdo,
        'OCR_VERIFICATION',
        $actorName,
        $actorId,
        $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
        "Scanned $docType document ($docRef): " . $ocrResult['status_title'],
        ($verStatus === 'VERIFIED_MATCH') ? 'SUCCESS' : (($verStatus === 'DISCREPANCY') ? 'WARNING' : 'INFO'),
        ['tx_id' => $txId, 'declared_qty' => $declaredQty, 'ocr_detected_qty' => $detectedBestQty, 'match' => $ocrResult['matched'], 'is_multi' => $ocrResult['is_multi_product'] ?? false]
    );

    respond([
        'status' => 'success',
        'transaction_id' => $txId,
        'is_multi_product' => $ocrResult['is_multi_product'] ?? false,
        'verification' => $ocrResult,
        'detected_products' => $ocrResult['detected_products'] ?? [],
        'total_detected_units' => $ocrResult['total_detected_units'] ?? 0,
        'product' => [
            'id' => $productId,
            'code' => $productCode,
            'name' => $productName
        ]
    ]);
}

if ($action === 'apply_stock_movement' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin permission required.'], 403);
    }

    $docType = strtoupper(trim($input['document_type'] ?? 'STOCK_OUT'));
    $txId = (int)($input['transaction_id'] ?? 0);
    $items = $input['items'] ?? null;

    // Bulk Multi-Product Movement
    if (is_array($items) && count($items) > 0) {
        $pdo->beginTransaction();
        $updatedList = [];
        $totalUnits = 0;

        foreach ($items as $item) {
            $pid = (int)($item['product_id'] ?? 0);
            $qty = (int)($item['quantity'] ?? 0);
            if ($pid <= 0 || $qty <= 0) continue;

            $pStmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
            $pStmt->execute([$pid]);
            $prod = $pStmt->fetch();
            if (!$prod) continue;

            $curStock = (int)$prod['stock_quantity'];
            $curSold = (int)$prod['units_sold'];

            if ($docType === 'STOCK_IN') {
                $newStock = $curStock + $qty;
                $newAdded = (int)($prod['stock_added'] ?? 0) + $qty;
                $pdo->prepare("UPDATE products SET stock_quantity = ?, stock_added = ? WHERE id = ?")->execute([$newStock, $newAdded, $pid]);
            } else {
                $newStock = max(0, $curStock - $qty);
                $newSold = $curSold + $qty;
                $pdo->prepare("UPDATE products SET stock_quantity = ?, units_sold = ? WHERE id = ?")->execute([$newStock, $newSold, $pid]);
            }

            $totalUnits += $qty;
            $updatedList[] = [
                'product_id' => $pid,
                'code' => $prod['code'],
                'name' => $prod['name'],
                'qty' => $qty,
                'new_stock' => $newStock
            ];
        }

        $pdo->commit();

        if ($txId > 0) {
            $pdo->prepare("UPDATE inventory_transactions SET verification_status = 'APPLIED_TO_LEDGER' WHERE id = ?")->execute([$txId]);
        }

        $desc = "Applied multi-product $docType: {$totalUnits} units across " . count($updatedList) . " products.";
        logTelemetry($pdo, 'INVENTORY_LEDGER', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $desc, 'SUCCESS', ['items_count' => count($updatedList), 'total_units' => $totalUnits, 'type' => $docType]);

        respond([
            'status' => 'success',
            'is_bulk' => true,
            'total_units' => $totalUnits,
            'updated_products' => $updatedList,
            'message' => $desc
        ]);
    }

    // Single Product Movement (Fallback / targeted)
    $productId = (int)($input['product_id'] ?? 0);
    $qty = (int)($input['quantity'] ?? 0);

    if ($productId <= 0 || $qty <= 0) {
        respond(['status' => 'error', 'message' => 'Valid product and positive quantity required.'], 422);
    }

    $pStmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
    $pStmt->execute([$productId]);
    $prod = $pStmt->fetch();
    if (!$prod) {
        respond(['status' => 'error', 'message' => 'Product not found.'], 404);
    }

    $currentStock = (int)$prod['stock_quantity'];
    $currentSold = (int)$prod['units_sold'];

    if ($docType === 'STOCK_IN') {
        $newStock = $currentStock + $qty;
        $newAdded = (int)($prod['stock_added'] ?? 0) + $qty;
        $pdo->prepare("UPDATE products SET stock_quantity = ?, stock_added = ? WHERE id = ?")->execute([$newStock, $newAdded, $productId]);
        $desc = "Stock-In credited +{$qty} units to {$prod['name']}. New balance: {$newStock}";
    } else {
        $newStock = max(0, $currentStock - $qty);
        $newSold = $currentSold + $qty;
        $pdo->prepare("UPDATE products SET stock_quantity = ?, units_sold = ? WHERE id = ?")->execute([$newStock, $newSold, $productId]);
        $desc = "Stock-Out dispatched -{$qty} units from {$prod['name']}. Balance: {$newStock}, Total Sold: {$newSold}";
    }

    if ($txId > 0) {
        $pdo->prepare("UPDATE inventory_transactions SET verification_status = 'APPLIED_TO_LEDGER' WHERE id = ?")->execute([$txId]);
    }

    logTelemetry($pdo, 'INVENTORY_LEDGER', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $desc, 'SUCCESS', ['product_id' => $productId, 'qty' => $qty, 'type' => $docType, 'new_stock' => $newStock]);

    respond([
        'status' => 'success',
        'product_id' => $productId,
        'new_stock' => $newStock,
        'message' => $desc
    ]);
}

if ($action === 'blog_posts' && $requestMethod === 'GET') {
    $includeDrafts = !empty($_GET['include_drafts']);
    if ($includeDrafts) {
        $authUser = getAuthenticatedUser($pdo);
        if ($authUser && isStaffRole($authUser['role'] ?? '')) {
            $posts = $pdo->query("SELECT * FROM blog_posts ORDER BY id DESC")->fetchAll();
            respond(['status' => 'success', 'posts' => $posts]);
        }
    }
    $posts = $pdo->query("SELECT * FROM blog_posts WHERE COALESCE(is_published, 1) = 1 ORDER BY id DESC")->fetchAll();
    respond(['status' => 'success', 'posts' => $posts]);
}

if ($action === 'save_blog_post' && $requestMethod === 'POST') {
    $authUser = getAuthenticatedUser($pdo);
    if (!$authUser || !isStaffRole($authUser['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }
    $id = isset($input['id']) ? (int)$input['id'] : 0;
    $title = strip_tags(trim($input['title'] ?? ''));
    $category = strip_tags(trim($input['category'] ?? 'Leadership'));
    $excerpt = strip_tags(trim($input['excerpt'] ?? ''));
    $bodyHtml = sanitizeRichHtml(trim($input['body_html'] ?? ''));
    $imgUrl = sanitizeSafeUrl(trim($input['img_url'] ?? './new-3.jpg')) ?: './new-3.jpg';
    $readTime = strip_tags(trim($input['read_time'] ?? '5 min read'));
    $author = strip_tags(trim($input['author'] ?? 'Edson Prucka'));
    $dateStr = strip_tags(trim($input['date_str'] ?? date('M d, Y')));
    $isPublished = isset($input['is_published']) ? ((int)$input['is_published'] === 1 ? 1 : 0)
        : (strtoupper(trim((string)($input['status'] ?? 'PUBLISHED'))) === 'DRAFT' ? 0 : 1);

    if ($title === '') {
        respond(['status' => 'error', 'message' => 'Article title is required.'], 422);
    }

    if ($id > 0) {
        $stmt = $pdo->prepare("
            UPDATE blog_posts SET 
                title = ?, category = ?, excerpt = ?, body_html = ?, img_url = ?, read_time = ?, author = ?, date_str = ?, is_published = ?
            WHERE id = ?
        ");
        $stmt->execute([$title, $category, $excerpt, $bodyHtml, $imgUrl, $readTime, $author, $dateStr, $isPublished, $id]);
        $postId = $id;
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO blog_posts (title, category, date_str, read_time, img_url, excerpt, body_html, author, is_published)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$title, $category, $dateStr, $readTime, $imgUrl, $excerpt, $bodyHtml, $author, $isPublished]);
        $postId = (int)$pdo->lastInsertId();
    }

    $logAction = $isPublished ? 'BLOG_PUBLISH' : 'BLOG_DRAFT';
    $logMsg = $isPublished ? "Published blog post: \"{$title}\"" : "Saved blog draft: \"{$title}\"";
    logTelemetry($pdo, $logAction, $author, null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', $logMsg, 'SUCCESS', ['post_id' => $postId, 'is_published' => $isPublished]);
    $emailSummary = null;
    if ($isPublished === 1 && $id === 0) {
        $safeTitle = htmlspecialchars($title);
        $safeExcerpt = htmlspecialchars($excerpt ?: 'Read the latest leadership and health science dispatch from Edson Prucka.');
        $emailSummary = broadcastImmediateResendEmail($pdo, 'blog', "New Blog: {$title}", "<p>Hello Partner,</p><p>A new article has just been published on Edson Prucka Academy:</p><h3 style='margin:12px 0 6px;color:#0f172a'>{$safeTitle}</h3><p>{$safeExcerpt}</p><p><a href='https://edsonprucka.com/frontend/blog.html' style='display:inline-block;padding:10px 18px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:8px;font-weight:bold'>Read Full Article</a></p>");
    }
    respond(['status' => 'success', 'id' => $postId, 'post_id' => $postId, 'is_published' => $isPublished, 'email_dispatch' => $emailSummary]);
}

if ($action === 'delete_blog_post' && $requestMethod === 'POST') {
    $id = (int)($input['id'] ?? 0);
    if ($id > 0) {
        $pdo->prepare("DELETE FROM blog_posts WHERE id = ?")->execute([$id]);
    }
    respond(['status' => 'success']);
}

if ($action === 'gallery' && $requestMethod === 'GET') {
    $cat = trim($_GET['cat'] ?? 'all');
    if ($cat !== 'all' && $cat !== 'ALL' && $cat !== '') {
        $stmt = $pdo->prepare("SELECT * FROM gallery WHERE cat = ? ORDER BY id DESC");
        $stmt->execute([$cat]);
        $items = $stmt->fetchAll();
    } else {
        $items = $pdo->query("SELECT * FROM gallery ORDER BY id DESC")->fetchAll();
    }
    respond(['status' => 'success', 'gallery' => $items]);
}

if ($action === 'add_gallery_item' && $requestMethod === 'POST') {
    $authUser = getAuthenticatedUser($pdo);
    if (!$authUser || !isStaffRole($authUser['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }
    $imgUrl = sanitizeSafeUrl(trim($input['img_url'] ?? ($input['img'] ?? '')));
    $title = strip_tags(trim($input['title'] ?? ''));
    $cat = strip_tags(trim($input['cat'] ?? 'awards'));
    $label = strip_tags(trim($input['label'] ?? 'Awards & Trophies'));

    if ($imgUrl === '' || $title === '') {
        respond(['status' => 'error', 'message' => 'Image URL and Title are required.'], 422);
    }

    $stmt = $pdo->prepare("INSERT INTO gallery (img_url, title, cat, label) VALUES (?, ?, ?, ?)");
    $stmt->execute([$imgUrl, $title, $cat, $label]);
    $newId = (int)$pdo->lastInsertId();

    respond(['status' => 'success', 'item' => [
        'id' => $newId,
        'img_url' => $imgUrl,
        'title' => $title,
        'cat' => $cat,
        'label' => $label
    ]]);
}

if ($action === 'delete_gallery_item' && $requestMethod === 'POST') {
    $id = (int)($input['id'] ?? 0);
    $img = trim($input['img'] ?? ($input['img_url'] ?? ''));
    $deleted = 0;
    if ($id > 0) {
        $st = $pdo->prepare("DELETE FROM gallery WHERE id = ?");
        $st->execute([$id]);
        $deleted = $st->rowCount();
    }
    if ($deleted === 0 && $img !== '') {
        $st = $pdo->prepare("DELETE FROM gallery WHERE img_url = ?");
        $st->execute([$img]);
        $deleted = $st->rowCount();
    }
    respond(['status' => 'success', 'deleted' => $deleted]);
}

// ================= PAYMENT GATEWAYS INTEGRATION (PAYSTACK & IOTECH IN USD) =================

function isDemoGatewayCredential(string $value): bool {
    $v = strtolower(trim($value));
    if ($v === '') return true;
    foreach (['norland', 'sample', 'placeholder', 'your_', 'test_demo'] as $marker) {
        if (str_contains($v, $marker)) return true;
    }
    return false;
}

function getIotecAccessToken(): array {
    $clientId = defined('IOTECH_CLIENT_ID') ? IOTECH_CLIENT_ID : '';
    $clientSecret = defined('IOTECH_CLIENT_SECRET') ? IOTECH_CLIENT_SECRET : '';
    $authUrl = defined('IOTECH_AUTH_URL') ? IOTECH_AUTH_URL : 'https://id.iotec.io/connect/token';

    $ch = curl_init($authUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'grant_type' => 'client_credentials',
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
    ]);
    $res = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErr || $res === false) {
        return ['ok' => false, 'error' => 'ioTec auth connection failed: ' . $curlErr];
    }
    $parsed = json_decode($res, true);
    if ($httpCode >= 400 || empty($parsed['access_token'])) {
        $msg = $parsed['error_description'] ?? $parsed['error'] ?? ('HTTP ' . $httpCode);
        return ['ok' => false, 'error' => 'ioTec auth failed: ' . $msg];
    }
    return ['ok' => true, 'access_token' => $parsed['access_token']];
}

if ($action === 'events' && $requestMethod === 'GET') {
    $events = $pdo->query("SELECT * FROM events WHERE is_active = 1 ORDER BY id DESC")->fetchAll();
    respond(['status' => 'success', 'events' => $events]);
}

if ($action === 'save_event' && $requestMethod === 'POST') {
    $id = (int)($input['id'] ?? 0);
    $code = strtoupper(trim($input['code'] ?? ('EVT-' . strtoupper(bin2hex(random_bytes(3))))));
    $title = trim($input['title'] ?? '');
    $eventDate = trim($input['event_date'] ?? '');
    $venue = trim($input['venue'] ?? '');
    $description = trim($input['description'] ?? '');
    $generalPrice = max(0, (float)($input['general_price_usd'] ?? 25.00));
    $vipPrice = max(0, (float)($input['vip_price_usd'] ?? 75.00));
    $imageUrl = trim($input['image_url'] ?? './pruckasss.jpg') ?: './pruckasss.jpg';

    if ($title === '' || $eventDate === '' || $venue === '') {
        respond(['status' => 'error', 'message' => 'Event title, date, and venue are required.'], 422);
    }

    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE events SET code = ?, title = ?, event_date = ?, venue = ?, description = ?, general_price_usd = ?, vip_price_usd = ?, image_url = ? WHERE id = ?");
        $stmt->execute([$code, $title, $eventDate, $venue, $description, $generalPrice, $vipPrice, $imageUrl, $id]);
    } else {
        $stmt = $pdo->prepare("INSERT INTO events (code, title, event_date, venue, description, general_price_usd, vip_price_usd, image_url, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->execute([$code, $title, $eventDate, $venue, $description, $generalPrice, $vipPrice, $imageUrl]);
        $id = (int)$pdo->lastInsertId();
        $safeTitle = htmlspecialchars($title);
        $safeDate = htmlspecialchars($eventDate);
        $safeVenue = htmlspecialchars($venue);
        $safeDesc = htmlspecialchars($description ?: 'Reserve your General or VIP pass now.');
        broadcastImmediateResendEmail($pdo, 'event_invite', "You're Invited: {$title} ({$eventDate})", "<p>Hello Partner,</p><p>You are invited to our upcoming Norland event:</p><p><strong>{$safeTitle}</strong><br/>Date: {$safeDate}<br/>Venue: {$safeVenue}</p><p>{$safeDesc}</p><p><a href='https://edsonprucka.com/frontend/index.html#events' style='display:inline-block;padding:10px 18px;background:#0f172a;color:#fff;text-decoration:none;border-radius:8px;font-weight:bold'>Book Your Pass</a></p>");
    }
    respond(['status' => 'success', 'id' => $id, 'code' => $code]);
}

if ($action === 'delete_event' && $requestMethod === 'POST') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) {
        respond(['status' => 'error', 'message' => 'Event ID is required.'], 422);
    }
    $pdo->prepare("UPDATE events SET is_active = 0 WHERE id = ?")->execute([$id]);
    respond(['status' => 'success']);
}

if ($action === 'upload_product_image' && $requestMethod === 'POST') {
    $uploadDir = __DIR__ . '/uploads/products';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0775, true);
    }

    if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION) ?: 'png');
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
            respond(['status' => 'error', 'message' => 'Unsupported image format.'], 422);
        }
        $fileName = 'prod_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        $target = $uploadDir . '/' . $fileName;
        if (!move_uploaded_file($_FILES['image']['tmp_name'], $target)) {
            respond(['status' => 'error', 'message' => 'Failed to save uploaded product image.'], 500);
        }
        respond(['status' => 'success', 'url' => '../uploads/products/' . $fileName, 'public_url' => './uploads/products/' . $fileName]);
    }

    $b64 = trim($input['image_data'] ?? '');
    if ($b64 !== '' && preg_match('/^data:image\/(png|jpeg|jpg|webp|gif);base64,(.+)$/i', $b64, $m)) {
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        $bin = base64_decode($m[2]);
        if ($bin === false) {
            respond(['status' => 'error', 'message' => 'Invalid base64 image payload.'], 422);
        }
        $fileName = 'prod_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        file_put_contents($uploadDir . '/' . $fileName, $bin);
        respond(['status' => 'success', 'url' => '../uploads/products/' . $fileName, 'public_url' => './uploads/products/' . $fileName]);
    }

    respond(['status' => 'error', 'message' => 'No image file provided.'], 422);
}

if ($action === 'upload_blog_image' && $requestMethod === 'POST') {
    $uploadDir = __DIR__ . '/uploads/blog';
    if (!is_dir($uploadDir)) {
        @mkdir($uploadDir, 0775, true);
    }
    if (!empty($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION) ?: 'jpg');
        if (!in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif'], true)) {
            respond(['status' => 'error', 'message' => 'Unsupported image format.'], 422);
        }
        $fileName = 'blog_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        $target = $uploadDir . '/' . $fileName;
        if (!move_uploaded_file($_FILES['image']['tmp_name'], $target)) {
            respond(['status' => 'error', 'message' => 'Failed to save blog header image.'], 500);
        }
        respond(['status' => 'success', 'url' => '../uploads/blog/' . $fileName]);
    }
    respond(['status' => 'error', 'message' => 'No image file provided.'], 422);
}

if ($action === 'manual_stock_movement' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Warehouse Operator';
    $productId = (int)($input['product_id'] ?? 0);
    $txType = strtoupper(trim($input['transaction_type'] ?? 'STOCK_IN'));
    if (!in_array($txType, ['STOCK_IN', 'STOCK_OUT'], true)) {
        $txType = 'STOCK_IN';
    }
    $qty = max(1, (int)($input['quantity'] ?? 0));
    $docRef = trim($input['document_ref'] ?? '') ?: ('RCPT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(3))));
    $note = trim($input['note'] ?? 'Physical warehouse count verified');
    $docImageData = trim($input['document_image'] ?? '');
    $savedDocPath = null;

    if ($docImageData !== '' && preg_match('/^data:image\/(png|jpeg|jpg|webp|gif);base64,(.+)$/i', $docImageData, $m)) {
        $docDir = __DIR__ . '/uploads/documents';
        if (!is_dir($docDir)) @mkdir($docDir, 0775, true);
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        $docFile = 'doc_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        $bin = base64_decode($m[2]);
        if ($bin !== false) {
            file_put_contents($docDir . '/' . $docFile, $bin);
            $savedDocPath = '../uploads/documents/' . $docFile;
        }
    }

    $pStmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
    $pStmt->execute([$productId]);
    $prod = $pStmt->fetch();
    if (!$prod) {
        respond(['status' => 'error', 'message' => 'Product not found.'], 404);
    }

    $curStock = (int)$prod['stock_quantity'];
    if ($txType === 'STOCK_OUT' && $curStock < $qty) {
        respond(['status' => 'error', 'message' => "Cannot stock out {$qty} units; only {$curStock} in store."], 422);
    }

    $newStock = ($txType === 'STOCK_IN') ? ($curStock + $qty) : max(0, $curStock - $qty);
    $newAdded = ($txType === 'STOCK_IN') ? ((int)($prod['stock_added'] ?? 0) + $qty) : (int)($prod['stock_added'] ?? 0);
    $newSold = ($txType === 'STOCK_OUT') ? ((int)$prod['units_sold'] + $qty) : (int)$prod['units_sold'];
    $reorder = (int)$prod['reorder_threshold'];
    $newStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');

    $pdo->prepare("UPDATE products SET stock_quantity = ?, stock_added = ?, units_sold = ?, status = ? WHERE id = ?")
        ->execute([$newStock, $newAdded, $newSold, $newStatus, $prod['id']]);

    $details = [
        'notes' => $note,
        'mode' => 'PHYSICAL_MANUAL',
        'previous_stock' => $curStock,
        'new_stock' => $newStock,
        'has_supporting_doc' => $savedDocPath !== null,
        'timestamp' => date('Y-m-d H:i:s')
    ];

    $ins = $pdo->prepare("
        INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, document_image, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)
    ");
    $ins->execute([$txType, $prod['id'], $prod['code'], $prod['name'], $qty, $docRef, $savedDocPath, $qty, $qty, $actorName, json_encode($details)]);
    $txId = (int)$pdo->lastInsertId();

    logTelemetry($pdo, 'BV_TRANSACTION', $actorName, $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$txType}: {$qty}x {$prod['name']} ({$curStock} -> {$newStock}) Ref: {$docRef}", 'SUCCESS', $details);

    $boMap = getPendingBackorderMap($pdo);
    $prodPendingBo = (int)($boMap[(int)$prod['id']] ?? 0);
    respond([
        'status' => 'success',
        'pending_backorders' => $prodPendingBo,
        'receipt' => [
            'id' => $txId,
            'document_ref' => $docRef,
            'document_image' => $savedDocPath,
            'transaction_type' => $txType,
            'product_code' => $prod['code'],
            'product_name' => $prod['name'],
            'quantity' => $qty,
            'previous_stock' => $curStock,
            'new_stock' => $newStock,
            'verified_by' => $actorName,
            'note' => $note,
            'created_at' => date('Y-m-d H:i:s')
        ]
    ]);
}

if ($action === 'batch_stock_in' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Inventory or Manager access required for Stock In.'], 403);
    }
    $dateBrought = trim($input['date_brought'] ?? date('Y-m-d'));
    $invoiceNo = trim($input['invoice_number'] ?? $dateBrought) ?: $dateBrought;
    $supplier = trim($input['supplier_name'] ?? 'External Supplier / Norland');
    $notes = trim($input['notes'] ?? '');
    $items = is_array($input['items'] ?? null) ? $input['items'] : [];

    if (empty($items)) {
        respond(['status' => 'error', 'message' => 'Add at least one incoming product.'], 422);
    }

    $pdo->beginTransaction();
    try {
        $processed = [];
        $totalUnits = 0;
        foreach ($items as $it) {
            $prodId = (int)($it['product_id'] ?? 0);
            $qty = max(1, (int)($it['quantity'] ?? 0));
            if ($prodId <= 0 || $qty <= 0) continue;

            $pStmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
            $pStmt->execute([$prodId]);
            $prod = $pStmt->fetch();
            if (!$prod) throw new Exception("Product #{$prodId} not found.");

            $curStock = (int)$prod['stock_quantity'];
            $newStock = $curStock + $qty;
            $newAdded = (int)($prod['stock_added'] ?? 0) + $qty;
            $reorder = (int)$prod['reorder_threshold'];
            $newStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');

            $pdo->prepare("UPDATE products SET stock_quantity = ?, stock_added = ?, status = ? WHERE id = ?")
                ->execute([$newStock, $newAdded, $newStatus, $prod['id']]);

            $details = [
                'notes' => "Stock In from {$supplier} (Date Brought: {$dateBrought}, Invoice: {$invoiceNo}). {$notes}",
                'date_brought' => $dateBrought,
                'invoice_number' => $invoiceNo,
                'supplier' => $supplier,
                'previous_stock' => $curStock,
                'new_stock' => $newStock
            ];
            $pdo->prepare("
                INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
                VALUES ('STOCK_IN', ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)
            ")->execute([
                $prod['id'],
                $prod['code'],
                $prod['name'],
                $qty,
                $invoiceNo,
                $qty,
                $qty,
                $user['name'],
                json_encode($details)
            ]);

            $totalUnits += $qty;
            $processed[] = [
                'id' => $prod['id'],
                'code' => $prod['code'],
                'name' => $prod['name'],
                'previous_stock' => $curStock,
                'quantity' => $qty,
                'new_stock' => $newStock
            ];
        }
        if (empty($processed)) throw new Exception('No valid products to stock in.');
        $pdo->commit();

        logTelemetry($pdo, 'STOCK_IN_BATCH', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Stock In Invoice {$invoiceNo} ({$totalUnits} units from {$supplier})", 'SUCCESS', ['invoice_number' => $invoiceNo, 'date_brought' => $dateBrought, 'total_units' => $totalUnits]);
        respond([
            'status' => 'success',
            'invoice_number' => $invoiceNo,
            'date_brought' => $dateBrought,
            'supplier_name' => $supplier,
            'received_by' => $user['name'],
            'total_units' => $totalUnits,
            'items' => $processed
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

if ($action === 'daily_briefing' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !isStaffRole($user['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }

    $today = date('Y-m-d');
    $yesterday = date('Y-m-d', strtotime('-1 day'));

    $stYSig = $pdo->prepare("SELECT COUNT(*) FROM distributors WHERE DATE(created_at) = ?");
    $stYSig->execute([$yesterday]);
    $ySignups = (int)$stYSig->fetchColumn();

    $stTSig = $pdo->prepare("SELECT COUNT(*) FROM distributors WHERE DATE(created_at) = ?");
    $stTSig->execute([$today]);
    $tSignups = (int)$stTSig->fetchColumn();

    $stYSales = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE status = 'COMPLETED' AND DATE(created_at) = ?");
    $stYSales->execute([$yesterday]);
    $ySalesUsd = (float)$stYSales->fetchColumn();

    $stYOrd = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE status = 'COMPLETED' AND DATE(created_at) = ?");
    $stYOrd->execute([$yesterday]);
    $yOrdersCount = (int)$stYOrd->fetchColumn();

    $stYCons = $pdo->prepare("SELECT COUNT(*) FROM medical_consultations WHERE DATE(created_at) = ?");
    $stYCons->execute([$yesterday]);
    $yConsults = (int)$stYCons->fetchColumn();

    $stYIn = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM inventory_transactions WHERE transaction_type = 'STOCK_IN' AND DATE(created_at) = ?");
    $stYIn->execute([$yesterday]);
    $yStockIn = (int)$stYIn->fetchColumn();

    $stYOut = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM inventory_transactions WHERE transaction_type = 'STOCK_OUT' AND DATE(created_at) = ?");
    $stYOut->execute([$yesterday]);
    $yStockOut = (int)$stYOut->fetchColumn();

    $totalUnitsNow = (int)$pdo->query("SELECT COALESCE(SUM(stock_quantity), 0) FROM products")->fetchColumn();
    $lowStockCount = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE stock_quantity <= reorder_threshold")->fetchColumn();
    $pendingRxCount = (int)$pdo->query("SELECT COUNT(*) FROM medical_prescriptions WHERE status = 'PENDING_DISPENSE'")->fetchColumn();
    $stApts = $pdo->prepare("SELECT COUNT(*) FROM medical_appointments WHERE scheduled_at LIKE ? OR status IN ('SCHEDULED','CHECKED_IN')");
    $stApts->execute([$today . '%']);
    $todayAptsCount = (int)$stApts->fetchColumn();

    // Check if Morning or Evening stock verification already completed today
    $mornRef = "VERIFY-AM-{$today}";
    $eveRef = "VERIFY-PM-{$today}";
    $mStmt = $pdo->prepare("SELECT verified_by, created_at FROM inventory_transactions WHERE document_ref = ? ORDER BY id DESC LIMIT 1");
    $mStmt->execute([$mornRef]);
    $morningVer = $mStmt->fetch() ?: null;

    $eStmt = $pdo->prepare("SELECT verified_by, created_at FROM inventory_transactions WHERE document_ref = ? ORDER BY id DESC LIMIT 1");
    $eStmt->execute([$eveRef]);
    $eveningVer = $eStmt->fetch() ?: null;

    respond([
        'status' => 'success',
        'today' => $today,
        'yesterday' => $yesterday,
        'staff_name' => $user['name'],
        'role' => strtolower($user['role'] ?? 'staff'),
        'insights' => [
            'yesterday_signups' => $ySignups,
            'today_signups' => $tSignups,
            'yesterday_sales_usd' => canViewFinancialData($user) ? round($ySalesUsd, 2) : null,
            'financial_restricted' => !canViewFinancialData($user),
            'yesterday_orders_count' => $yOrdersCount,
            'yesterday_consultations' => $yConsults,
            'yesterday_stock_in' => $yStockIn,
            'yesterday_stock_out' => $yStockOut,
            'current_total_units' => $totalUnitsNow,
            'low_stock_count' => $lowStockCount,
            'pending_rx_count' => $pendingRxCount,
            'active_appointments' => $todayAptsCount
        ],
        'verifications' => [
            'morning' => $morningVer,
            'evening' => $eveningVer
        ]
    ]);
}

if ($action === 'verify_stock_session' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Manager or Inventory access required to verify stock.'], 403);
    }
    $sessionType = strtoupper(trim($input['session_type'] ?? 'MORNING'));
    if (!in_array($sessionType, ['MORNING', 'EVENING'], true)) $sessionType = 'MORNING';
    $notes = trim($input['notes'] ?? 'Physical stock count verified and matched.');
    $today = date('Y-m-d');
    $ref = ($sessionType === 'MORNING' ? 'VERIFY-AM-' : 'VERIFY-PM-') . $today;

    $totalUnits = (int)$pdo->query("SELECT COALESCE(SUM(stock_quantity), 0) FROM products")->fetchColumn();
    $firstProd = $pdo->query("SELECT id, code, name FROM products ORDER BY id ASC LIMIT 1")->fetch();
    $pid = $firstProd ? (int)$firstProd['id'] : 1;

    $pdo->prepare("
        INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
        VALUES ('STOCK_IN', ?, 'AUDIT', ?, 0, ?, ?, ?, 'VERIFIED_MATCH', ?, ?)
    ")->execute([
        $pid,
        $sessionType === 'MORNING' ? 'Morning Opening Stock Confirmation' : 'Evening Closing Stock Confirmation',
        $ref,
        $totalUnits,
        $totalUnits,
        $user['name'],
        json_encode(['session_type' => $sessionType, 'total_units' => $totalUnits, 'notes' => $notes, 'verified_at' => date('Y-m-d H:i:s')])
    ]);

    logTelemetry($pdo, 'STOCK_VERIFICATION', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$sessionType} stock verification confirmed by {$user['name']} ({$totalUnits} total units)", 'SUCCESS', ['session_type' => $sessionType, 'total_units' => $totalUnits, 'notes' => $notes]);
    respond(['status' => 'success', 'session_type' => $sessionType, 'reference' => $ref, 'total_units' => $totalUnits, 'verified_by' => $user['name']]);
}

if ($action === 'set_opening_stock' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $actorName = $user ? $user['name'] : 'Super Admin';
    $productId = (int)($input['product_id'] ?? 0);
    $openingQty = max(0, (int)($input['opening_stock'] ?? 0));
    $docRef = trim($input['document_ref'] ?? '') ?: ('OPEN-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2))));

    $pStmt = $pdo->prepare("SELECT * FROM products WHERE id = ? LIMIT 1");
    $pStmt->execute([$productId]);
    $prod = $pStmt->fetch();
    if (!$prod) {
        respond(['status' => 'error', 'message' => 'Product not found.'], 404);
    }

    $reorder = (int)$prod['reorder_threshold'];
    $newStatus = $openingQty <= 0 ? 'Out of Stock' : ($openingQty <= $reorder ? 'Low Stock' : 'In Stock');

    $pdo->prepare("UPDATE products SET opening_stock = ?, stock_added = 0, units_sold = 0, stock_quantity = ?, status = ? WHERE id = ?")
        ->execute([$openingQty, $openingQty, $newStatus, $prod['id']]);

    $pdo->prepare("INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json) VALUES ('OPENING_STOCK', ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)")
        ->execute([$prod['id'], $prod['code'], $prod['name'], $openingQty, $docRef, $openingQty, $openingQty, $actorName, json_encode(['notes' => "Opening stock reset to {$openingQty} units"])]);

    $openNote = trim($input['notes'] ?? '');
    logTelemetry($pdo, 'STOCK_ADJUSTMENT', $actorName, $user ? $user['norland_id'] : null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Set Opening Stock for {$prod['name']} ({$prod['code']}) to {$openingQty} units" . ($openNote !== '' ? " • Note: {$openNote}" : ""), 'INFO', ['product_id' => $prod['id'], 'opening_stock' => $openingQty, 'ref' => $docRef, 'note' => $openNote]);

    respond(['status' => 'success', 'opening_stock' => $openingQty, 'stock_quantity' => $openingQty]);
}

function buildNorwellTicketHtml(array $payment, string $ticketCode): string {
    $name = htmlspecialchars($payment['customer_name'] ?? 'Valued Guest', ENT_QUOTES, 'UTF-8');
    $email = htmlspecialchars($payment['customer_email'] ?? '', ENT_QUOTES, 'UTF-8');
    $phone = htmlspecialchars($payment['customer_phone'] ?? '', ENT_QUOTES, 'UTF-8');
    $eventTitle = htmlspecialchars($payment['product_name'] ?? 'Norland Leadership Summit', ENT_QUOTES, 'UTF-8');
    $isVip = str_contains(strtoupper($payment['product_code'] ?? ''), 'VIP');
    $tierLabel = $isVip ? 'VIP EXECUTIVE PASS' : 'GENERAL PASS';
    $tierBg = $isVip ? '#f59e0b' : '#0ea5e9';
    $qty = (int)($payment['quantity'] ?? 1);
    $amt = number_format((float)($payment['amount_usd'] ?? 0), 2);
    $ref = htmlspecialchars($payment['reference'] ?? '', ENT_QUOTES, 'UTF-8');
    $tkt = htmlspecialchars($ticketCode, ENT_QUOTES, 'UTF-8');

    return "
    <div style='font-family:Arial,Helvetica,sans-serif;background:#f1f5f9;padding:24px;'>
      <div style='max-width:560px;margin:0 auto;background:#040914;border-radius:20px;overflow:hidden;border:2px solid #fbbf24;color:#ffffff;'>
        <div style='background:linear-gradient(135deg,#040914 0%,#0b1930 100%);padding:24px 28px;border-bottom:1px dashed rgba(251,191,36,0.4);'>
          <table width='100%' cellpadding='0' cellspacing='0'><tr>
            <td><span style='font-size:11px;font-weight:800;letter-spacing:2px;color:#fbbf24;text-transform:uppercase;'>NORLAND GLOBAL • OFFICIAL EVENT PASS</span><h1 style='margin:6px 0 0;font-size:22px;font-weight:900;color:#ffffff;'>{$eventTitle}</h1></td>
            <td align='right'><span style='display:inline-block;padding:6px 12px;border-radius:999px;background:{$tierBg};color:#040914;font-size:11px;font-weight:900;letter-spacing:1px;'>{$tierLabel}</span></td>
          </tr></table>
        </div>
        <div style='padding:24px 28px;background:#071120;'>
          <div style='background:#0b1930;border:1px solid rgba(56,189,248,0.25);border-radius:14px;padding:16px;text-align:center;margin-bottom:20px;'>
            <div style='font-size:10px;text-transform:uppercase;letter-spacing:2px;color:#94a3b8;font-weight:700;'>ADMIT {$qty} • VERIFIED TICKET CODE</div>
            <div style='font-size:26px;font-weight:900;letter-spacing:3px;color:#fbbf24;font-family:monospace;margin-top:4px;'>{$tkt}</div>
          </div>
          <table width='100%' cellpadding='6' cellspacing='0' style='font-size:13px;color:#e2e8f0;'>
            <tr><td style='color:#94a3b8;'>Attendee Name:</td><td align='right' style='font-weight:700;'>{$name}</td></tr>
            <tr><td style='color:#94a3b8;'>Email:</td><td align='right'>{$email}</td></tr>
            <tr><td style='color:#94a3b8;'>Phone / WhatsApp:</td><td align='right'>{$phone}</td></tr>
            <tr><td style='color:#94a3b8;'>Payment Ref:</td><td align='right' style='font-family:monospace;'>{$ref}</td></tr>
            <tr><td style='color:#94a3b8;'>Amount Paid:</td><td align='right' style='font-weight:900;color:#34d399;'>\${$amt} USD</td></tr>
          </table>
        </div>
        <div style='padding:14px 28px;background:#040914;font-size:11px;color:#94a3b8;text-align:center;border-top:1px solid rgba(255,255,255,0.08);'>
          Present this Norland Pass at the registration desk for instant QR/ID check-in.
        </div>
      </div>
    </div>";
}

function sendResendEmail(string $to, string $subject, string $html): array {
    $apiKey = defined('RESEND_API_KEY') ? trim(RESEND_API_KEY) : '';
    $from = defined('RESEND_FROM_EMAIL') ? trim(RESEND_FROM_EMAIL) : 'Edson Prucka <info@edsonprucka.com>';
    if ($apiKey === '' || isDemoGatewayCredential($apiKey)) {
        return ['sent' => false, 'reason' => 'Resend API key not configured yet'];
    }
    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 15);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'from' => $from,
        'to' => [$to],
        'subject' => $subject,
        'html' => $html
    ]));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json'
    ]);
    $res = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $parsed = json_decode($res ?: '{}', true);
    if ($httpCode >= 200 && $httpCode < 300 && !empty($parsed['id'])) {
        return ['sent' => true, 'id' => $parsed['id']];
    }
    return ['sent' => false, 'reason' => $parsed['message'] ?? ('HTTP ' . $httpCode)];
}

function buildStoreReminderHtml(PDO $pdo): string {
    $prods = $pdo->query("SELECT code, name, category, price, bv, stock_quantity FROM products WHERE LOWER(COALESCE(status, 'In Stock')) NOT IN ('inactive', 'disabled', 'off') ORDER BY is_featured DESC, stock_quantity DESC, id ASC LIMIT 4")->fetchAll();
    $officeAddr = "Cham Towers, Kampala Road, Room 159, Level 1";
    $itemsHtml = '';
    foreach ($prods as $p) {
        $pName = htmlspecialchars($p['name'] ?? 'Product');
        $pCode = htmlspecialchars($p['code'] ?? '');
        $pBv = (int)($p['bv'] ?? 0);
        $pUsd = number_format((float)($p['price'] ?? 0), 2);
        $fxEmail = getLatestUsdUgxRate(false);
        $pUgx = number_format((int)round((float)($p['price'] ?? 0) * (float)($fxEmail['rate'] ?? 4350)));
        $stockNote = ((int)($p['stock_quantity'] ?? 0) > 0) ? ((int)$p['stock_quantity'] . ' in stock') : 'Available via Order Desk';
        $itemsHtml .= "<li style='margin-bottom:6px'><strong>{$pName}</strong> <span style='color:#64748b;font-size:12px'>({$pCode} • {$pBv} BV • UGX {$pUgx} / \${$pUsd} • {$stockNote})</span></li>";
    }
    $listBlock = $itemsHtml !== '' ? "<ul style='margin:0 0 14px;padding-left:18px;font-size:13px;color:#1e293b'>{$itemsHtml}</ul>" : '';
    return "
      <div style='margin-top:20px;padding:18px;background:#fffbeb;border:1px solid #fde68a;border-radius:12px'>
        <p style='margin:0 0 6px;font-size:11px;font-weight:bold;color:#92400e;text-transform:uppercase;letter-spacing:1px'>In-Store Products &amp; Clinic Desk • Kampala</p>
        <p style='margin:0 0 10px;font-size:13px;color:#451a03'>Visit us at <strong>{$officeAddr}</strong> or order online to restock your Norland wellness products and schedule client consultations (Full Checkup: UGX 250,000):</p>
        {$listBlock}
        <div>
          <a href='https://edsonprucka.com/frontend/index.html#products' style='display:inline-block;padding:9px 15px;background:#0f172a;color:#fff;text-decoration:none;border-radius:8px;font-size:12px;font-weight:bold;margin-right:8px;margin-bottom:6px'>Browse Store &amp; Order →</a>
          <a href='https://edsonprucka.com/frontend/clinic.html' style='display:inline-block;padding:9px 15px;background:#059669;color:#fff;text-decoration:none;border-radius:8px;font-size:12px;font-weight:bold;margin-bottom:6px'>Book Clinic Checkup →</a>
        </div>
      </div>
    ";
}

function broadcastImmediateResendEmail(PDO $pdo, string $campaignType, string $subject, string $bodyHtml, string $scope = 'all', string $customRaw = '', string $targetCluster = 'ALL', string $masterclassTitle = '', bool $includeStoreReminder = false, int $blogId = 0): array {
    $targets = [];
    if ($scope === 'custom' && $customRaw !== '') {
        foreach (preg_split('/[\s,;]+/', $customRaw) as $em) {
            $em = trim($em);
            if (filter_var($em, FILTER_VALIDATE_EMAIL)) $targets[] = $em;
        }
    } else {
        $sql = "SELECT DISTINCT email FROM distributors WHERE email IS NOT NULL AND TRIM(email) != '' AND LOWER(COALESCE(status,'Active')) != 'suspended'";
        $params = [];
        if ($scope === 'distributors') {
            $sql .= " AND LOWER(role) = 'distributor'";
        } elseif ($scope === 'staff') {
            $sql .= " AND LOWER(role) != 'distributor'";
        }
        if ($targetCluster !== '' && strtoupper($targetCluster) !== 'ALL' && $scope !== 'staff') {
            $sql .= " AND LOWER(COALESCE(cluster_category, 'Graduate')) = LOWER(?)";
            $params[] = $targetCluster;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $targets = $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
    $targets = array_values(array_unique(array_filter($targets, fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    if (empty($targets)) {
        return ['total_targeted' => 0, 'sent_count' => 0, 'failed_count' => 0, 'failures' => [['reason' => 'No valid recipient emails found for the selected audience/cluster.']]];
    }

    $badgeMap = [
        'blog' => 'NEW BLOG DISPATCH',
        'event_invite' => 'EVENT INVITATION & TICKETS',
        'masterclass_reminder' => 'MASTERCLASS REMINDER',
        'store_reminder' => 'STORE & SAMPLES SPOTLIGHT',
        'announcement' => 'NORLAND UPDATE'
    ];
    $badge = $badgeMap[$campaignType] ?? 'NORLAND UPDATE';
    $safeCluster = ($targetCluster !== '' && strtoupper($targetCluster) !== 'ALL') ? htmlspecialchars($targetCluster) . ' Cluster' : 'All Partners';

    $blogBanner = '';
    $blogRow = null;
    if ($blogId > 0) {
        $bStmt = $pdo->prepare("SELECT id, title, category, date_str, read_time, excerpt, body_html, author FROM blog_posts WHERE id = ? LIMIT 1");
        $bStmt->execute([$blogId]);
        $blogRow = $bStmt->fetch();
        if ($blogRow) {
            $bTitle = htmlspecialchars($blogRow['title'] ?? 'Leadership Dispatch');
            $bCat = htmlspecialchars($blogRow['category'] ?? 'Leadership');
            $bDate = htmlspecialchars($blogRow['date_str'] ?? '');
            $bRead = htmlspecialchars($blogRow['read_time'] ?? '5 min read');
            $bExcerpt = trim($blogRow['excerpt'] ?? '');
            if ($bExcerpt === '') {
                $bExcerpt = mb_substr(trim(strip_tags($blogRow['body_html'] ?? '')), 0, 260) . '...';
            }
            $safeExcerpt = htmlspecialchars($bExcerpt);
            $blogBanner = "
              <div style='margin-bottom:16px;padding:14px 16px;background:#f8fafc;border-left:4px solid #0f172a;border-radius:8px;border:1px solid #e2e8f0'>
                <p style='margin:0;font-size:11px;font-weight:bold;color:#475569;text-transform:uppercase'>Featured Blog • {$bCat} • {$bDate} • {$bRead}</p>
                <p style='margin:6px 0;font-size:16px;font-weight:bold;color:#0f172a'>{$bTitle}</p>
                <p style='margin:0 0 10px;font-size:13px;color:#334155;line-height:1.5'>{$safeExcerpt}</p>
                <a href='https://edsonprucka.com/frontend/index.html#blog' style='display:inline-block;padding:8px 14px;background:#0f172a;color:#fff;text-decoration:none;border-radius:8px;font-size:12px;font-weight:bold'>Read Full Article →</a>
              </div>
            ";
        }
    }

    $mcBanner = '';
    if ($masterclassTitle !== '') {
        $safeMc = htmlspecialchars($masterclassTitle);
        $mcBanner = "
          <div style='margin-bottom:18px;padding:16px 18px;background:#eef2ff;border:1px solid #c7d2fe;border-left:5px solid #4f46e5;border-radius:10px'>
            <p style='margin:0;font-size:11px;font-weight:bold;color:#4338ca;text-transform:uppercase;letter-spacing:1px'>Featured Masterclass • {$safeCluster}</p>
            <p style='margin:6px 0 12px;font-size:16px;font-weight:bold;color:#0f172a'>{$safeMc}</p>
            <div>
              <a href='https://edsonprucka.com/frontend/masterclasses.html' style='display:inline-block;padding:9px 15px;background:#4f46e5;color:#fff;text-decoration:none;border-radius:8px;font-size:12px;font-weight:bold;margin-right:8px;margin-bottom:4px'>Watch / Join Masterclass →</a>
              <a href='https://edsonprucka.com/frontend/login.html' style='display:inline-block;padding:9px 15px;background:#fff;color:#312e81;border:1px solid #a5b4fc;text-decoration:none;border-radius:8px;font-size:12px;font-weight:bold;margin-bottom:4px'>Sign Up / Claim Seat →</a>
            </div>
          </div>
        ";
    }

    if ($subject === '') {
        if ($blogRow) {
            $subject = 'New Dispatch: ' . ($blogRow['title'] ?? 'Leadership Article') . ' • Edson Prucka';
        } elseif ($masterclassTitle !== '') {
            $subject = "You're Invited: {$masterclassTitle} ({$safeCluster})";
        } elseif ($campaignType === 'store_reminder') {
            $subject = "In Stock at Cham Towers: Norland Products & Clinic Checkups ({$safeCluster})";
        } else {
            $subject = "Norland Global Update • {$safeCluster}";
        }
    }
    if (trim($bodyHtml) === '') {
        $bodyHtml = "<p>Hello <strong>{$safeCluster}</strong>,</p><p>We have an important update ready for you from the Edson Prucka Leadership Desk at Cham Towers, Kampala Road, Room 159, Level 1. Review the highlight above and stay connected with our live sessions and store desk this week.</p>";
    } elseif (strip_tags($bodyHtml) === $bodyHtml) {
        $bodyHtml = '<p>' . nl2br(htmlspecialchars(trim($bodyHtml))) . '</p>';
    }

    $storeBlock = $includeStoreReminder ? buildStoreReminderHtml($pdo) : '';
    $wrappedHtml = "
      <div style='font-family:Arial,sans-serif;max-width:620px;margin:0 auto;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden'>
        <div style='background:#0f172a;color:#fff;padding:20px 24px'>
          <p style='margin:0;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#fbbf24'>{$badge}</p>
          <h2 style='margin:6px 0 0;font-size:19px'>" . htmlspecialchars($subject) . "</h2>
        </div>
        <div style='padding:22px 24px;color:#1e293b;font-size:14px;line-height:1.65'>{$mcBanner}{$blogBanner}{$bodyHtml}{$storeBlock}</div>
        <div style='background:#f8fafc;padding:14px 24px;font-size:11px;color:#64748b;border-top:1px solid #e2e8f0'>
          Edson Prucka • Norland Global Academy • Cham Towers, Kampala Road, Room 159, Level 1 • <a href='https://edsonprucka.com' style='color:#4f46e5'>edsonprucka.com</a>
        </div>
      </div>
    ";

    $sentCount = 0;
    $failures = [];
    foreach ($targets as $to) {
        $r = sendResendEmail($to, $subject, $wrappedHtml);
        if (!empty($r['sent'])) {
            $sentCount++;
        } else {
            $failures[] = ['email' => $to, 'reason' => $r['reason'] ?? 'Failed'];
        }
    }
    return [
        'total_targeted' => count($targets),
        'sent_count' => $sentCount,
        'failed_count' => count($failures),
        'failures' => array_slice($failures, 0, 5)
    ];
}

function getLatestUsdUgxRate(bool $forceRefresh = false): array {
    $today = date('Y-m-d');
    $manualFile = __DIR__ . '/uploads/manual_fx_usd_ugx.json';
    if (file_exists($manualFile)) {
        $manual = json_decode(@file_get_contents($manualFile) ?: '{}', true);
        if (is_array($manual) && !empty($manual['rate']) && (float)$manual['rate'] > 100) {
            return [
                'base' => 'USD',
                'target' => 'UGX',
                'rate' => round((float)$manual['rate'], 2),
                'date' => (string)($manual['date'] ?? $today),
                'fetched_at' => (string)($manual['updated_at'] ?? date('Y-m-d H:i:s')),
                'source' => 'manual_admin'
            ];
        }
    }

    $envRaw = function_exists('getEnvValue') ? trim((string)getEnvValue('UGX_TO_USD_RATE', '')) : '';
    if ($envRaw !== '' && (float)$envRaw > 100) {
        return [
            'base' => 'USD',
            'target' => 'UGX',
            'rate' => round((float)$envRaw, 2),
            'date' => $today,
            'fetched_at' => date('Y-m-d H:i:s'),
            'source' => 'env_config'
        ];
    }

    $fallback = defined('UGX_TO_USD_RATE') && UGX_TO_USD_RATE > 100 ? (float)UGX_TO_USD_RATE : 4350.0;
    $cacheFile = __DIR__ . '/uploads/fx_usd_ugx.json';

    if (!$forceRefresh && file_exists($cacheFile)) {
        $cached = json_decode(@file_get_contents($cacheFile) ?: '{}', true);
        if (is_array($cached) && ($cached['date'] ?? '') === $today && !empty($cached['rate']) && (float)$cached['rate'] > 100) {
            return $cached;
        }
    }

    $endpoints = [
        'https://open.er-api.com/v6/latest/USD',
        'https://api.exchangerate-api.com/v4/latest/USD'
    ];
    foreach ($endpoints as $url) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $res = @curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($res && $code >= 200 && $code < 300) {
            $parsed = json_decode($res, true);
            $ugx = (float)($parsed['rates']['UGX'] ?? 0);
            if ($ugx > 100) {
                $effectiveRate = max(round($ugx, 2), $fallback);
                $payload = [
                    'base' => 'USD',
                    'target' => 'UGX',
                    'rate' => $effectiveRate,
                    'date' => $today,
                    'fetched_at' => date('Y-m-d H:i:s'),
                    'source' => parse_url($url, PHP_URL_HOST) ?: 'live_fx'
                ];
                if (!is_dir(__DIR__ . '/uploads')) @mkdir(__DIR__ . '/uploads', 0777, true);
                @file_put_contents($cacheFile, json_encode($payload));
                return $payload;
            }
        }
    }

    if (file_exists($cacheFile)) {
        $cached = json_decode(@file_get_contents($cacheFile) ?: '{}', true);
        if (is_array($cached) && !empty($cached['rate']) && (float)$cached['rate'] > 100) return $cached;
    }

    return [
        'base' => 'USD',
        'target' => 'UGX',
        'rate' => $fallback,
        'date' => $today,
        'fetched_at' => date('Y-m-d H:i:s'),
        'source' => 'config_fallback'
    ];
}

if ($action === 'fx_rate' && $requestMethod === 'GET') {
    $fx = getLatestUsdUgxRate(false);
    respond(array_merge(['status' => 'success'], $fx));
}

if ($action === 'set_fx_rate' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required to set exchange rate.'], 403);
    }
    $rate = round((float)($input['rate'] ?? 0), 2);
    if ($rate <= 100 || $rate > 100000) {
        respond(['status' => 'error', 'message' => 'Please enter a valid UGX per 1 USD rate (e.g. 3700).'], 400);
    }
    $today = date('Y-m-d');
    $payload = [
        'base' => 'USD',
        'target' => 'UGX',
        'rate' => $rate,
        'date' => $today,
        'updated_at' => date('Y-m-d H:i:s'),
        'updated_by' => $user['name'] ?? 'Admin',
        'source' => 'manual_admin'
    ];
    if (!is_dir(__DIR__ . '/uploads')) @mkdir(__DIR__ . '/uploads', 0775, true);
    @file_put_contents(__DIR__ . '/uploads/manual_fx_usd_ugx.json', json_encode($payload));
    @file_put_contents(__DIR__ . '/uploads/fx_usd_ugx.json', json_encode($payload));
    logTelemetry($pdo, 'FX_RATE_UPDATE', $user['name'] ?? 'Admin', $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Updated system exchange rate to 1 USD = {$rate} UGX", 'INFO', ['rate' => $rate]);
    respond(array_merge(['status' => 'success', 'message' => "Exchange rate updated to 1 USD = {$rate} UGX."], $payload));
}

if ($action === 'refresh_fx_rate' && $requestMethod === 'POST') {
    $fx = getLatestUsdUgxRate(true);
    respond(array_merge(['status' => 'success'], $fx));
}

if ($action === 'payment_config' && $requestMethod === 'GET') {
    $fx = getLatestUsdUgxRate(false);
    $psPub = defined('PAYSTACK_PUBLIC_KEY') ? PAYSTACK_PUBLIC_KEY : 'pk_test_norwell_paystack_usd';
    $psSec = defined('PAYSTACK_SECRET_KEY') ? PAYSTACK_SECRET_KEY : '';
    $ioCid = defined('IOTECH_CLIENT_ID') ? IOTECH_CLIENT_ID : '';
    $ioSec = defined('IOTECH_CLIENT_SECRET') ? IOTECH_CLIENT_SECRET : '';

    respond([
        'status' => 'success',
        'config' => [
            'paystack_public_key' => $psPub,
            'paystack_currency' => defined('PAYSTACK_CURRENCY') ? PAYSTACK_CURRENCY : 'USD',
            'paystack_mode' => (isDemoGatewayCredential($psPub) || isDemoGatewayCredential($psSec)) ? 'demo' : 'live',
            'iotech_currency' => defined('IOTECH_CURRENCY') ? IOTECH_CURRENCY : 'USD',
            'iotech_mode' => (isDemoGatewayCredential($ioCid) || isDemoGatewayCredential($ioSec)) ? 'demo' : 'live',
            'google_client_id' => defined('GOOGLE_CLIENT_ID') ? GOOGLE_CLIENT_ID : '',
            'ug_delivery_fee_ugx' => defined('UG_DELIVERY_FEE_UGX') ? UG_DELIVERY_FEE_UGX : 10000,
            'ugx_to_usd_rate' => $fx['rate'] ?? (defined('UGX_TO_USD_RATE') ? UGX_TO_USD_RATE : 3700),
            'fx_date' => $fx['date'] ?? date('Y-m-d'),
            'fx_source' => $fx['source'] ?? 'config',
            'whatsapp_order_number' => defined('WHATSAPP_ORDER_NUMBER') ? WHATSAPP_ORDER_NUMBER : '254700100100'
        ]
    ]);
}

function formatUgandanPhoneNumber(string $phone): string {
    $digits = preg_replace('/[^\d]/', '', $phone);
    if ($digits === '') return '256700000000';
    if (str_starts_with($digits, '256')) return $digits;
    if (str_starts_with($digits, '0')) return '256' . substr($digits, 1);
    return '256' . $digits;
}

if ($action === 'payment_status' && $requestMethod === 'GET') {
    $ref = trim($_GET['reference'] ?? '');
    if ($ref === '') respond(['status' => 'error', 'message' => 'Reference required.'], 422);
    $st = $pdo->prepare("SELECT id, reference, gateway, payment_method, item_type, amount_usd, currency, customer_name, customer_email, customer_phone, product_code, product_name, quantity, status, ticket_code, raw_response, created_at FROM payments WHERE reference = ? LIMIT 1");
    $st->execute([$ref]);
    $row = $st->fetch();
    if (!$row) respond(['status' => 'error', 'message' => 'Payment not found.'], 404);
    $fx = getLatestUsdUgxRate(false);
    $row['amount_ugx'] = (int)round(((float)$row['amount_usd']) * (float)$fx['rate']);
    $row['fx_rate'] = (float)$fx['rate'];
    respond(['status' => 'success', 'payment' => $row]);
}

if ($action === 'sandbox_confirm_payment' && $requestMethod === 'POST') {
    $ref = trim($input['reference'] ?? '');
    $decision = strtolower(trim($input['decision'] ?? 'approve'));
    if ($ref === '') respond(['status' => 'error', 'message' => 'Reference required.'], 422);
    $st = $pdo->prepare("SELECT * FROM payments WHERE reference = ? LIMIT 1");
    $st->execute([$ref]);
    $pay = $st->fetch();
    if (!$pay) respond(['status' => 'error', 'message' => 'Payment not found.'], 404);

    $meta = json_decode($pay['raw_response'] ?? '{}', true) ?: [];
    if ($decision === 'decline' || $decision === 'cancel') {
        $meta['sandbox_declined'] = true;
        $pdo->prepare("UPDATE payments SET status = 'FAILED', raw_response = ? WHERE reference = ?")->execute([json_encode($meta), $ref]);
        respond(['status' => 'error', 'declined' => true, 'message' => 'Payment was declined by customer.'], 400);
    }

    $meta['sandbox_approved'] = true;
    $meta['sandbox_approved_at'] = date('Y-m-d H:i:s');
    $pdo->prepare("UPDATE payments SET raw_response = ? WHERE reference = ?")->execute([json_encode($meta), $ref]);
    respond(['status' => 'success', 'approved' => true, 'reference' => $ref]);
}

if ($action === 'initiate_payment' && $requestMethod === 'POST') {
    $gateway = strtolower(trim($input['gateway'] ?? 'paystack'));
    $method = strtolower(trim($input['payment_method'] ?? ($gateway === 'iotech' ? 'mobile_money' : 'card')));
    $country = strtoupper(trim($input['country'] ?? ''));
    $preferredCurrency = strtoupper(trim($input['preferred_currency'] ?? ''));
    $amount = (float)($input['amount_usd'] ?? $input['amount'] ?? 0);
    $currency = 'USD'; // Ledger base currency in USD
    $customerName = trim($input['customer_name'] ?? 'Valued Customer');
    $customerEmail = trim($input['customer_email'] ?? 'customer@example.com');
    $customerPhone = trim($input['customer_phone'] ?? '');
    $productCode = trim($input['product_code'] ?? 'NL-PROD');
    $productName = trim($input['product_name'] ?? 'Norland Product');
    $quantity = max(1, (int)($input['quantity'] ?? 1));
    $cartItems = is_array($input['cart_items'] ?? null) ? $input['cart_items'] : [];
    $itemType = strtolower(trim($input['item_type'] ?? 'product'));
    if (!in_array($itemType, ['product', 'masterclass', 'event_ticket', 'consultation'], true)) {
        $itemType = 'product';
    }
    $momoNetwork = strtoupper(trim($input['momo_network'] ?? 'MTN'));

    if (!in_array($gateway, ['paystack', 'iotech'], true)) {
        respond(['status' => 'error', 'message' => 'Unsupported payment gateway specified.'], 400);
    }
    if ($amount <= 0) {
        respond(['status' => 'error', 'message' => 'Payment amount must be greater than $0.00 USD.'], 422);
    }
    if (!filter_var($customerEmail, FILTER_VALIDATE_EMAIL)) {
        respond(['status' => 'error', 'message' => 'A valid customer email address is required for USD checkout receipt.'], 422);
    }
    if ($gateway === 'iotech' && $method === 'mobile_money' && $customerPhone === '') {
        respond(['status' => 'error', 'message' => 'A valid mobile phone number is required for ioTec Mobile Money.'], 422);
    }

    // Store Stock Check for online product purchases (single product or multi-item cart)
    if ($itemType === 'product') {
        $itemsToCheck = !empty($cartItems) ? $cartItems : [['code' => $productCode, 'quantity' => $quantity]];
        foreach ($itemsToCheck as $ci) {
            $ciCode = trim($ci['code'] ?? '');
            $ciQty = max(1, (int)($ci['quantity'] ?? 1));
            if ($ciCode === '') continue;
            $pChk = $pdo->prepare("SELECT id, name, stock_quantity FROM products WHERE code = ? LIMIT 1");
            $pChk->execute([$ciCode]);
            $storeProd = $pChk->fetch();
            if ($storeProd) {
                $availStock = (int)$storeProd['stock_quantity'];
                if ($availStock <= 0) {
                    respond(['status' => 'error', 'message' => "Sorry, {$storeProd['name']} is currently out of stock."], 422);
                }
                if ($availStock < $ciQty) {
                    respond(['status' => 'error', 'message' => "Only {$availStock} unit(s) of {$storeProd['name']} available in store stock."], 422);
                }
            }
        }
    }

    $refPrefix = ($gateway === 'paystack') ? 'PAY-PS-' : ($method === 'mobile_money' ? 'PAY-IOTEC-MOMO-' : 'PAY-IOTEC-CARD-');
    $reference = $refPrefix . strtoupper(bin2hex(random_bytes(6)));

    $initMeta = [];
    if ($country !== '') $initMeta['country'] = $country;
    if ($preferredCurrency !== '') $initMeta['preferred_currency'] = $preferredCurrency;
    if (!empty($cartItems)) $initMeta['cart_items'] = $cartItems;
    if ($itemType === 'consultation') {
        $initMeta['scheduled_at'] = trim($input['scheduled_at'] ?? '');
        $initMeta['reason'] = trim($input['reason'] ?? 'Medical Consultation');
        $aptIdMeta = (int)($input['appointment_id'] ?? 0);
        if ($aptIdMeta > 0) {
            $initMeta['appointment_id'] = $aptIdMeta;
            $initMeta['send_to_doctor'] = !isset($input['send_to_doctor']) || !empty($input['send_to_doctor']);
        }
    }
    $initRaw = !empty($initMeta) ? json_encode($initMeta) : null;

    // Record initial pending payment
    $stmt = $pdo->prepare("INSERT INTO payments (reference, gateway, payment_method, item_type, amount_usd, currency, customer_name, customer_email, customer_phone, product_code, product_name, quantity, status, raw_response) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?)");
    $stmt->execute([$reference, $gateway, $method, $itemType, $amount, $currency, $customerName, $customerEmail, $customerPhone, $productCode, $productName, $quantity, $initRaw]);

    logTelemetry($pdo, 'PAYMENT_INIT', $customerName, null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Initiated USD {$itemType} payment of \${$amount} via " . strtoupper($gateway) . " ({$method})", 'INFO', [
        'reference' => $reference,
        'gateway' => $gateway,
        'method' => $method,
        'item_type' => $itemType,
        'amount_usd' => $amount,
        'product' => $productName
    ]);

    // Paystack Gateway Handling (USD / KES M-Pesa Kenya)
    if ($gateway === 'paystack') {
        $paystackPublic = defined('PAYSTACK_PUBLIC_KEY') ? PAYSTACK_PUBLIC_KEY : 'pk_test_norwell_paystack_usd';
        $paystackSecret = defined('PAYSTACK_SECRET_KEY') ? PAYSTACK_SECRET_KEY : '';
        $defaultPsCurrency = defined('PAYSTACK_CURRENCY') ? PAYSTACK_CURRENCY : 'USD';
        $paystackCurrency = ($preferredCurrency === 'KES' || $country === 'KE')
            ? 'KES'
            : (($preferredCurrency === 'USD' || $country === 'GLOBAL') ? 'USD' : $defaultPsCurrency);
        $paystackAmountMinor = ($paystackCurrency === 'KES')
            ? (int)round($amount * 129.5 * 100)
            : (int)round($amount * 100);
        $paystackChannels = ($paystackCurrency === 'KES' && in_array($method, ['mobile_money', 'mpesa'], true))
            ? ['mobile_money']
            : (($method === 'card') ? ['card', 'bank'] : ['card', 'mobile_money', 'bank']);
        $isDemo = isDemoGatewayCredential($paystackSecret) || isDemoGatewayCredential($paystackPublic);
        $authorizationUrl = '';
        $accessCode = '';

        if ($isDemo) {
            $authorizationUrl = './paywall.html?reference=' . rawurlencode($reference);
        }

        if (!$isDemo) {
            $ch = curl_init('https://api.paystack.co/transaction/initialize');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
                'email' => $customerEmail,
                'amount' => $paystackAmountMinor,
                'currency' => $paystackCurrency,
                'channels' => $paystackChannels,
                'reference' => $reference,
                'metadata' => [
                    'customer_name' => $customerName,
                    'customer_phone' => $customerPhone,
                    'country' => $country ?: 'GLOBAL',
                    'product_code' => $productCode,
                    'product_name' => $productName,
                    'quantity' => $quantity
                ]
            ]));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $paystackSecret,
                'Content-Type: application/json'
            ]);
            $res = curl_exec($ch);
            $curlErr = curl_error($ch);
            curl_close($ch);

            $parsed = json_decode($res ?: '{}', true);
            // Fallback to KES if merchant account rejects USD currency (Gita pattern)
            if (($curlErr === '' && $res !== false) && empty($parsed['status']) && $paystackCurrency === 'USD' && str_contains(strtolower($parsed['message'] ?? ''), 'currency')) {
                $kesAmount = (int)round($amount * 129.5 * 100);
                $ch2 = curl_init('https://api.paystack.co/transaction/initialize');
                curl_setopt($ch2, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch2, CURLOPT_POST, true);
                curl_setopt($ch2, CURLOPT_TIMEOUT, 15);
                curl_setopt($ch2, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch2, CURLOPT_POSTFIELDS, json_encode([
                    'email' => $customerEmail,
                    'amount' => $kesAmount,
                    'currency' => 'KES',
                    'reference' => $reference,
                    'metadata' => ['customer_name' => $customerName, 'original_usd' => $amount]
                ]));
                curl_setopt($ch2, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . $paystackSecret, 'Content-Type: application/json']);
                $res = curl_exec($ch2);
                $curlErr = curl_error($ch2);
                curl_close($ch2);
                $parsed = json_decode($res ?: '{}', true);
            }

            if ($curlErr || $res === false) {
                respond(['status' => 'error', 'message' => 'Unable to reach Paystack gateway: ' . $curlErr], 502);
            }
            if (empty($parsed['status']) || empty($parsed['data']['authorization_url'])) {
                respond(['status' => 'error', 'message' => 'Paystack initialization failed: ' . ($parsed['message'] ?? 'Unknown error')], 400);
            }
            $authorizationUrl = $parsed['data']['authorization_url'];
            $accessCode = $parsed['data']['access_code'] ?? '';
        }

        respond([
            'status' => 'success',
            'gateway' => 'paystack',
            'payment_method' => $method,
            'country' => $country ?: 'GLOBAL',
            'reference' => $reference,
            'amount' => $amount,
            'amount_usd' => $amount,
            'paystack_amount_minor' => $paystackAmountMinor,
            'currency' => $paystackCurrency,
            'channels' => $paystackChannels,
            'is_demo' => $isDemo,
            'public_key' => $paystackPublic,
            'paystack_public_key' => $paystackPublic,
            'authorization_url' => $authorizationUrl,
            'access_code' => $accessCode,
            'customer_email' => $customerEmail,
            'customer_name' => $customerName
        ]);
    }

    // ioTec Pay Gateway Handling (Mobile Money & Card in USD)
    if ($gateway === 'iotech') {
        $ioCid = defined('IOTECH_CLIENT_ID') ? IOTECH_CLIENT_ID : '';
        $ioSec = defined('IOTECH_CLIENT_SECRET') ? IOTECH_CLIENT_SECRET : '';
        $ioBase = rtrim(defined('IOTECH_API_BASE') ? IOTECH_API_BASE : 'https://pay.iotec.io/api', '/');
        $ioWallet = defined('IOTECH_WALLET_ID') ? IOTECH_WALLET_ID : '';
        $ioCurrency = defined('IOTECH_CURRENCY') ? IOTECH_CURRENCY : 'USD';
        $isDemo = isDemoGatewayCredential($ioCid) || isDemoGatewayCredential($ioSec);

        $iotecRequestId = null;
        $authorizationUrl = './paywall.html?reference=' . rawurlencode($reference) . ($isDemo ? '' : '&mode=waiting');
        $waitingStk = false;

        if (!$isDemo) {
            $tokenRes = getIotecAccessToken();
            if (!$tokenRes['ok']) {
                respond(['status' => 'error', 'message' => $tokenRes['error']], 502);
            }

            $fx = getLatestUsdUgxRate(false);
            $ugxAmount = (int)round($amount * (float)$fx['rate']);
            $sendCurrency = ($method === 'mobile_money') ? 'UGX' : $ioCurrency;
            $sendAmount = ($sendCurrency === 'UGX') ? $ugxAmount : $amount;

            if ($method === 'card') {
                $endpoint = $ioBase . '/collections/collect/card';
                $payload = [
                    'category' => 'Card',
                    'currency' => $sendCurrency,
                    'walletId' => $ioWallet,
                    'externalId' => $reference,
                    'payer' => $customerEmail,
                    'payerName' => $customerName,
                    'amount' => $sendAmount,
                ];
            } else {
                $endpoint = $ioBase . '/collections/collect';
                $payload = [
                    'category' => 'MobileMoney',
                    'currency' => 'UGX',
                    'walletId' => $ioWallet,
                    'externalId' => $reference,
                    'payer' => formatUgandanPhoneNumber($customerPhone),
                    'payerName' => $customerName,
                    'payerNote' => "Norland {$productName} (x{$quantity})",
                    'amount' => $ugxAmount,
                    'payeeNote' => 'Norland Global Official',
                    'transactionChargesCategory' => 'ChargeWallet',
                ];
            }

            $ch = curl_init($endpoint);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $tokenRes['access_token'],
                'Content-Type: application/json',
                'Accept: application/json',
            ]);
            $res = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($curlErr || $res === false) {
                respond(['status' => 'error', 'message' => 'Unable to reach ioTec Pay gateway: ' . $curlErr], 502);
            }
            $parsed = json_decode($res ?: '{}', true);
            if ($httpCode >= 400) {
                $errMsg = $parsed['message'] ?? $parsed['title'] ?? ('HTTP ' . $httpCode);
                respond(['status' => 'error', 'message' => 'ioTec collection failed: ' . $errMsg], 400);
            }
            $iotecRequestId = $parsed['id'] ?? $parsed['requestId'] ?? null;
            $cardUrl = $parsed['cardRedirectUrl'] ?? ($parsed['redirectUrl'] ?? ($parsed['paymentUrl'] ?? ($parsed['url'] ?? null)));
            if ($cardUrl) {
                $authorizationUrl = $cardUrl;
            } else {
                $waitingStk = true;
            }
            $prevMeta = json_decode($initRaw ?? '{}', true) ?: [];
            $prevMeta['iotec_response'] = $parsed;
            $pdo->prepare("UPDATE payments SET raw_response = ? WHERE reference = ?")
                ->execute([json_encode($prevMeta), $reference]);
        }

        $instruction = ($method === 'mobile_money')
            ? "A {$momoNetwork} mobile money prompt for \${$amount} USD has been dispatched to {$customerPhone}. Please check your handset to enter your PIN."
            : "Card payment of \${$amount} USD initialized via ioTec Secure 3D-Card Processing.";

        respond([
            'status' => 'success',
            'gateway' => 'iotech',
            'payment_method' => $method,
            'reference' => $reference,
            'iotec_request_id' => $iotecRequestId,
            'authorization_url' => $authorizationUrl,
            'waiting_stk' => $waitingStk,
            'amount' => $amount,
            'amount_usd' => $amount,
            'currency' => $ioCurrency,
            'is_demo' => $isDemo,
            'instruction' => $instruction,
            'customer_phone' => $customerPhone,
            'customer_email' => $customerEmail,
            'customer_name' => $customerName
        ]);
    }
}

if ($action === 'verify_payment' && $requestMethod === 'POST') {
    $reference = trim($input['reference'] ?? ($_GET['reference'] ?? ''));
    if (!$reference) {
        respond(['status' => 'error', 'message' => 'Transaction reference is required.'], 422);
    }

    $stmt = $pdo->prepare("SELECT * FROM payments WHERE reference = ? LIMIT 1");
    $stmt->execute([$reference]);
    $payment = $stmt->fetch();
    if (!$payment) {
        respond(['status' => 'error', 'message' => 'Payment record not found for reference: ' . $reference], 404);
    }

    // Idempotent: already verified
    if ($payment['status'] === 'COMPLETED') {
        respond([
            'status' => 'success',
            'verified' => true,
            'payment' => $payment,
            'message' => "Payment of \${$payment['amount_usd']} USD already confirmed via " . strtoupper($payment['gateway']) . "!"
        ]);
    }

    $verified = false;
    $failed = false;
    $rawRes = null;

    if ($payment['gateway'] === 'paystack') {
        $secret = defined('PAYSTACK_SECRET_KEY') ? PAYSTACK_SECRET_KEY : '';
        if (!isDemoGatewayCredential($secret)) {
            $ch = curl_init("https://api.paystack.co/transaction/verify/" . rawurlencode($reference));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $secret,
                'Content-Type: application/json'
            ]);
            $res = curl_exec($ch);
            curl_close($ch);
            $parsed = json_decode($res ?: '{}', true);
            $rawRes = $parsed;
            $txStatus = strtolower($parsed['data']['status'] ?? '');
            if (!empty($parsed['status']) && $txStatus === 'success') {
                $verified = true;
            } elseif (in_array($txStatus, ['failed', 'abandoned'], true)) {
                $failed = true;
            }
        } else {
            $meta = json_decode($payment['raw_response'] ?? '{}', true) ?: [];
            if (!empty($meta['sandbox_approved'])) {
                $verified = true;
                $rawRes = array_merge($meta, ['simulated' => true, 'gateway' => 'paystack', 'verified_at' => date('Y-m-d H:i:s')]);
            } elseif (!empty($meta['sandbox_declined'])) {
                $failed = true;
                $rawRes = $meta;
            }
        }
    } elseif ($payment['gateway'] === 'iotech') {
        $ioCid = defined('IOTECH_CLIENT_ID') ? IOTECH_CLIENT_ID : '';
        $ioSec = defined('IOTECH_CLIENT_SECRET') ? IOTECH_CLIENT_SECRET : '';
        $ioBase = rtrim(defined('IOTECH_API_BASE') ? IOTECH_API_BASE : 'https://pay.iotec.io/api', '/');

        if (!isDemoGatewayCredential($ioCid) && !isDemoGatewayCredential($ioSec)) {
            $tokenRes = getIotecAccessToken();
            if (!$tokenRes['ok']) {
                respond(['status' => 'error', 'verified' => false, 'message' => $tokenRes['error']], 502);
            }
            $prevRaw = json_decode($payment['raw_response'] ?? '{}', true) ?: [];
            $ioResp = $prevRaw['iotec_response'] ?? $prevRaw;
            $reqId = $ioResp['id'] ?? $ioResp['requestId'] ?? null;
            $statusUrl = $reqId
                ? ($ioBase . '/collections/status/' . rawurlencode($reqId))
                : ($ioBase . '/collections/external-id/' . rawurlencode($reference));

            $ch = curl_init($statusUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 15);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $tokenRes['access_token'],
                'Accept: application/json',
            ]);
            $res = curl_exec($ch);
            curl_close($ch);
            $parsed = json_decode($res ?: '{}', true);
            $rawRes = $parsed;
            $ioStatus = strtolower($parsed['status'] ?? '');
            if (in_array($ioStatus, ['success', 'succeeded', 'completed', 'successful'], true)) {
                $verified = true;
            } elseif (in_array($ioStatus, ['failed', 'rejected', 'cancelled'], true)) {
                $failed = true;
            }
        } else {
            $meta = json_decode($payment['raw_response'] ?? '{}', true) ?: [];
            if (!empty($meta['sandbox_approved'])) {
                $verified = true;
                $rawRes = array_merge($meta, ['simulated' => true, 'gateway' => 'iotech', 'method' => $payment['payment_method'], 'verified_at' => date('Y-m-d H:i:s')]);
            } elseif (!empty($meta['sandbox_declined'])) {
                $failed = true;
                $rawRes = $meta;
            }
        }
    }

    if ($verified) {
        $ticketCode = $payment['ticket_code'] ?? null;
        if (($payment['item_type'] ?? 'product') === 'event_ticket' && empty($ticketCode)) {
            $ticketCode = 'TKT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
        }
        $uStmt = $pdo->prepare("UPDATE payments SET status = 'COMPLETED', ticket_code = ?, raw_response = ? WHERE reference = ?");
        $uStmt->execute([$ticketCode, json_encode($rawRes), $reference]);

        $prevPaymentMeta = json_decode($payment['raw_response'] ?? '{}', true) ?: [];
        if (($payment['item_type'] ?? 'product') === 'consultation') {
            $existingAptId = (int)($prevPaymentMeta['appointment_id'] ?? 0);
            if ($existingAptId > 0) {
                $sendToDoc = !isset($prevPaymentMeta['send_to_doctor']) || !empty($prevPaymentMeta['send_to_doctor']);
                $newAptStatus = $sendToDoc ? 'CHECKED_IN' : 'SCHEDULED';
                $pdo->prepare("UPDATE medical_appointments SET payment_status = 'PAID', payment_reference = ?, consultation_fee_usd = ?, status = ? WHERE id = ?")
                    ->execute([$reference, $payment['amount_usd'], $newAptStatus, $existingAptId]);
            } else {
                $chkApt = $pdo->prepare("SELECT id FROM medical_appointments WHERE payment_reference = ? LIMIT 1");
                $chkApt->execute([$reference]);
                if (!$chkApt->fetch()) {
                    $aptCode = 'APT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
                    $schedAt = trim($prevPaymentMeta['scheduled_at'] ?? '') ?: date('Y-m-d 10:00', strtotime('+1 day'));
                    $reason = trim($prevPaymentMeta['reason'] ?? '') ?: 'Online Paid Medical Consultation';
                    $pdo->prepare("
                        INSERT INTO medical_appointments (appointment_code, patient_name, patient_phone, patient_email, scheduled_at, reason, consultation_fee_usd, payment_reference, payment_status, status, scheduled_by)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PAID', 'SCHEDULED', 'Online Checkout')
                    ")->execute([
                        $aptCode,
                        $payment['customer_name'],
                        $payment['customer_phone'],
                        $payment['customer_email'],
                        $schedAt,
                        $reason,
                        $payment['amount_usd'],
                        $reference
                    ]);
                }
            }
        }
        $cartItemsToDeduct = !empty($prevPaymentMeta['cart_items']) && is_array($prevPaymentMeta['cart_items'])
            ? $prevPaymentMeta['cart_items']
            : (!empty($payment['product_code']) ? [['code' => $payment['product_code'], 'quantity' => max(1, (int)$payment['quantity'])]] : []);

        // Auto-deduct store stock & log STOCK_OUT for verified online product purchases (single or cart)
        $newStock = null;
        if (($payment['item_type'] ?? 'product') === 'product' && !empty($cartItemsToDeduct)) {
            foreach ($cartItemsToDeduct as $ci) {
                $ciCode = trim($ci['code'] ?? '');
                if ($ciCode === '') continue;
                $pStmt = $pdo->prepare("SELECT id, code, name, stock_quantity, reorder_threshold, units_sold FROM products WHERE code = ? LIMIT 1");
                $pStmt->execute([$ciCode]);
                $prod = $pStmt->fetch();
                if ($prod) {
                    $qtyPurchased = max(1, (int)($ci['quantity'] ?? 1));
                    $curStock = (int)$prod['stock_quantity'];
                    $newStock = max(0, $curStock - $qtyPurchased);
                    $newSold = (int)$prod['units_sold'] + $qtyPurchased;
                    $reorder = (int)$prod['reorder_threshold'];
                    $newStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');

                    $pdo->prepare("UPDATE products SET stock_quantity = ?, units_sold = ?, status = ? WHERE id = ?")
                        ->execute([$newStock, $newSold, $newStatus, $prod['id']]);

                    $txStmt = $pdo->prepare("
                        INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
                        VALUES ('STOCK_OUT', ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)
                    ");
                    $txStmt->execute([
                        $prod['id'],
                        $prod['code'],
                        $prod['name'],
                        $qtyPurchased,
                        $reference,
                        $qtyPurchased,
                        $qtyPurchased,
                        'Online Checkout (' . strtoupper($payment['gateway']) . ')',
                        json_encode([
                            'notes' => "Auto-deducted from store stock via online USD checkout ({$payment['customer_name']}).",
                            'reference' => $reference,
                            'previous_stock' => $curStock,
                            'new_stock' => $newStock
                        ])
                    ]);
                }
            }
        }

        logTelemetry($pdo, 'PAYMENT_SETTLED', $payment['customer_name'], null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Payment verified \${$payment['amount_usd']} USD via " . strtoupper($payment['gateway']) . " ({$payment['payment_method']})", 'SUCCESS', [
            'reference' => $reference,
            'gateway' => $payment['gateway'],
            'item_type' => $payment['item_type'] ?? 'product',
            'ticket_code' => $ticketCode,
            'amount_usd' => $payment['amount_usd'],
            'product' => $payment['product_name'],
            'new_stock' => $newStock
        ]);

        $payment['status'] = 'COMPLETED';
        $payment['ticket_code'] = $ticketCode;

        $emailStatus = null;
        if (($payment['item_type'] ?? 'product') === 'event_ticket' && !empty($payment['customer_email']) && $ticketCode) {
            $ticketHtml = buildNorwellTicketHtml($payment, $ticketCode);
            $emailStatus = sendResendEmail(
                $payment['customer_email'],
                "Your Norland Event Pass ({$ticketCode}) — {$payment['product_name']}",
                $ticketHtml
            );
        }

        respond([
            'status' => 'success',
            'verified' => true,
            'ticket_code' => $ticketCode,
            'email_status' => $emailStatus,
            'new_stock' => $newStock,
            'payment' => $payment,
            'message' => "Payment of \${$payment['amount_usd']} USD successfully confirmed via " . strtoupper($payment['gateway']) . "!"
        ]);
    } elseif ($failed) {
        $uStmt = $pdo->prepare("UPDATE payments SET status = 'FAILED', raw_response = ? WHERE reference = ?");
        $uStmt->execute([json_encode($rawRes), $reference]);
        respond(['status' => 'error', 'verified' => false, 'message' => 'Payment was declined or failed at the gateway.'], 400);
    } else {
        respond(['status' => 'pending', 'verified' => false, 'pending' => true, 'message' => 'Payment is still awaiting confirmation from the gateway.'], 202);
    }
}

if ($action === 'payments' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user) {
        respond(['status' => 'error', 'message' => 'Authentication required.'], 401);
    }
    if (canViewFinancialData($user)) {
        $payments = $pdo->query("SELECT * FROM payments ORDER BY id DESC LIMIT 100")->fetchAll();
    } elseif (!isStaffRole($user['role'] ?? '') && !empty($user['email'])) {
        $stmt = $pdo->prepare("SELECT * FROM payments WHERE customer_email = ? ORDER BY id DESC LIMIT 50");
        $stmt->execute([$user['email']]);
        $payments = $stmt->fetchAll();
    } else {
        respond(['status' => 'error', 'message' => 'Only Super Admin or Manager can access financial payment records.'], 403);
    }
    respond(['status' => 'success', 'payments' => $payments]);
}

if ($action === 'schedule_order' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!hasStaffPermission($user, 'orders')) {
        respond(['status' => 'error', 'message' => 'Order Scheduler or Super Admin permission required.'], 403);
    }
    $ref = trim($input['reference'] ?? '');
    $deliveryStatus = strtoupper(trim($input['delivery_status'] ?? 'SCHEDULED'));
    $scheduledDate = trim($input['scheduled_delivery_date'] ?? '');
    if ($ref === '') {
        respond(['status' => 'error', 'message' => 'Order reference is required.'], 422);
    }
    $pdo->prepare("UPDATE payments SET delivery_status = ?, scheduled_delivery_date = ? WHERE reference = ?")
        ->execute([$deliveryStatus, $scheduledDate, $ref]);
    logTelemetry($pdo, 'ORDER_SCHEDULED', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Scheduled order {$ref} as {$deliveryStatus} ({$scheduledDate})", 'INFO', ['reference' => $ref, 'delivery_status' => $deliveryStatus, 'scheduled_delivery_date' => $scheduledDate]);
    respond(['status' => 'success', 'reference' => $ref, 'delivery_status' => $deliveryStatus, 'scheduled_delivery_date' => $scheduledDate]);
}

if ($action === 'staff_users' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin access required.'], 403);
    }
    $staff = $pdo->query("SELECT id, norland_id, username, role, name, email, phone, permissions_json, status, created_at FROM distributors WHERE LOWER(role) IN ('superadmin', 'admin', 'manager', 'receptionist', 'inventory_manager', 'event_manager', 'order_scheduler', 'doctor') ORDER BY id DESC")->fetchAll();
    respond(['status' => 'success', 'staff' => $staff]);
}

if ($action === 'save_staff_user' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin access required.'], 403);
    }
    $id = (int)($input['id'] ?? 0);
    $name = trim($input['name'] ?? '');
    $email = trim($input['email'] ?? '');
    $phone = trim($input['phone'] ?? '');
    $username = trim($input['username'] ?? '');
    $password = (string)($input['password'] ?? '');
    $role = strtolower(trim($input['role'] ?? 'inventory_manager'));
    if (!isStaffRole($role)) $role = 'inventory_manager';
    $perms = is_array($input['permissions'] ?? null) ? $input['permissions'] : [];
    $permsJson = json_encode(array_values(array_unique($perms)));

    if ($name === '' || $email === '') {
        respond(['status' => 'error', 'message' => 'Staff Name and Email are required.'], 422);
    }
    if ($username === '') {
        $username = strtolower(preg_replace('/[^a-zA-Z0-9]/', '.', explode('@', $email)[0]));
    }

    if ($id > 0) {
        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE distributors SET name = ?, email = ?, phone = ?, username = ?, role = ?, permissions_json = ?, password_hash = ? WHERE id = ?")
                ->execute([$name, $email, $phone, $username, $role, $permsJson, $hash, $id]);
        } else {
            $pdo->prepare("UPDATE distributors SET name = ?, email = ?, phone = ?, username = ?, role = ?, permissions_json = ? WHERE id = ?")
                ->execute([$name, $email, $phone, $username, $role, $permsJson, $id]);
        }
    } else {
        if ($password === '') {
            respond(['status' => 'error', 'message' => 'Initial password is required for new staff users.'], 422);
        }
        $chk = $pdo->prepare("SELECT id, norland_id, name, email, phone, username, role, permissions_json FROM distributors WHERE LOWER(email) = LOWER(?) LIMIT 1");
        $chk->execute([$email]);
        $existingUser = $chk->fetch();
        if ($existingUser) {
            respond([
                'status' => 'error',
                'duplicate_email' => true,
                'existing_user' => $existingUser,
                'message' => "A user with email '{$email}' already exists ({$existingUser['name']} • Role: {$existingUser['role']}). You can update their role/permissions instead."
            ], 409);
        }
        $nlId = 'NL-STF-' . strtoupper(bin2hex(random_bytes(2)));
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare("INSERT INTO distributors (norland_id, username, role, name, email, phone, country, password_hash, rank_title, permissions_json, status) VALUES (?, ?, ?, ?, ?, ?, 'UG', ?, 'Staff Operator', ?, 'Active')")
            ->execute([$nlId, $username, $role, $name, $email, $phone, $hash, $permsJson]);
        $id = (int)$pdo->lastInsertId();
    }

    // Send Staff Invite Email via Resend when newly created or password set
    $inviteEmail = null;
    if ($password !== '' && $email !== '') {
        $modsHtml = !empty($perms) ? implode(', ', array_map('strtoupper', $perms)) : strtoupper($role);
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeRole = htmlspecialchars(strtoupper($role), ENT_QUOTES, 'UTF-8');
        $safeEmail = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
        $safeUser = htmlspecialchars($username, ENT_QUOTES, 'UTF-8');
        $safePass = htmlspecialchars($password, ENT_QUOTES, 'UTF-8');
        $inviteHtml = "
        <div style='font-family:Arial,sans-serif;background:#f8fafc;padding:24px;'>
          <div style='max-width:540px;margin:0 auto;background:#040914;color:#ffffff;border-radius:18px;overflow:hidden;border:2px solid #fbbf24;'>
            <div style='padding:24px;border-bottom:1px solid rgba(255,255,255,0.1);'>
              <span style='font-size:10px;font-weight:800;letter-spacing:2px;color:#fbbf24;text-transform:uppercase;'>NORLAND GLOBAL • ADMIN INVITATION</span>
              <h1 style='margin:6px 0 0;font-size:20px;font-weight:900;'>Welcome to the Norland Operations Team, {$safeName}!</h1>
            </div>
            <div style='padding:24px;background:#071120;font-size:13px;line-height:1.6;color:#e2e8f0;'>
              <p>You have been invited by the Super Admin to manage: <strong style='color:#38bdf8;'>{$modsHtml}</strong> (Role: <strong>{$safeRole}</strong>).</p>
              <div style='background:#0b1930;border:1px solid rgba(255,255,255,0.12);border-radius:12px;padding:16px;margin:16px 0;'>
                <div><strong>Email / Login:</strong> {$safeEmail} (or <code>{$safeUser}</code>)</div>
                <div><strong>Temporary Password:</strong> <code style='color:#fbbf24;font-weight:900;'>{$safePass}</code></div>
              </div>
              <p>You can sign in using your email and password above, or with your Google account ({$safeEmail}) once registered.</p>
              <div style='margin:20px 0 12px;text-align:center;'>
                <a href='https://edsonprucka.com/frontend/login.html' style='display:inline-block;padding:12px 26px;background:#10b981;color:#040914;text-decoration:none;border-radius:10px;font-weight:900;font-size:13px;letter-spacing:0.5px;'>Log In to Operations Portal</a>
              </div>
              <p style='margin:0;text-align:center;font-size:11px;color:#94a3b8;'>Login URL: <a href='https://edsonprucka.com/frontend/login.html' style='color:#38bdf8;'>https://edsonprucka.com/frontend/login.html</a></p>
            </div>
          </div>
        </div>";
        $inviteEmail = sendResendEmail($email, "You're Invited: Norland Operations Portal ({$safeRole})", $inviteHtml);
    }

    logTelemetry($pdo, 'STAFF_ADMIN', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Saved staff user {$name} ({$role})", 'SUCCESS', ['staff_id' => $id, 'role' => $role, 'permissions' => $perms, 'invite_email' => $inviteEmail]);
    respond(['status' => 'success', 'id' => $id, 'invite_email' => $inviteEmail]);
}

if ($action === 'change_password' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !isStaffRole($user['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff or Admin authentication required.'], 403);
    }
    $newPass = (string)($input['new_password'] ?? '');
    if (strlen($newPass) < 6) {
        respond(['status' => 'error', 'message' => 'New password must be at least 6 characters.'], 422);
    }
    $hash = password_hash($newPass, PASSWORD_DEFAULT);
    $pdo->prepare("UPDATE distributors SET password_hash = ? WHERE id = ?")->execute([$hash, $user['id']]);
    logTelemetry($pdo, 'AUTH_PASSWORD', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Updated portal password for {$user['name']}", 'SUCCESS', []);
    respond(['status' => 'success', 'message' => 'Password updated successfully!']);
}

if (($action === 'delete_staff_user' || $action === 'delete_user') && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin access required.'], 403);
    }
    $id = (int)($input['id'] ?? 0);
    $tStmt = $pdo->prepare("SELECT norland_id, name FROM distributors WHERE id = ? LIMIT 1");
    $tStmt->execute([$id]);
    $target = $tStmt->fetch();
    if ($target && $target['norland_id'] !== 'NL-778201') {
        $pdo->prepare("DELETE FROM user_sessions WHERE norland_id = ?")->execute([$target['norland_id']]);
        $pdo->prepare("DELETE FROM distributors WHERE id = ?")->execute([$id]);
        logTelemetry($pdo, 'STAFF_ADMIN', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Deleted user {$target['name']} ({$target['norland_id']})", 'WARNING', ['deleted_id' => $id]);
    }
    respond(['status' => 'success']);
}

if ($action === 'toggle_user_status' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin access required.'], 403);
    }
    $id = (int)($input['id'] ?? 0);
    $tStmt = $pdo->prepare("SELECT id, norland_id, name, status FROM distributors WHERE id = ? LIMIT 1");
    $tStmt->execute([$id]);
    $target = $tStmt->fetch();
    if (!$target) {
        respond(['status' => 'error', 'message' => 'User not found.'], 404);
    }
    if ($target['norland_id'] === 'NL-778201') {
        respond(['status' => 'error', 'message' => 'Primary Super Admin cannot be suspended.'], 422);
    }
    $newStatus = trim($input['status'] ?? '');
    if (!in_array($newStatus, ['Active', 'Suspended'], true)) {
        $newStatus = (strtolower($target['status'] ?? 'Active') === 'suspended') ? 'Active' : 'Suspended';
    }
    $pdo->prepare("UPDATE distributors SET status = ? WHERE id = ?")->execute([$newStatus, $id]);
    if ($newStatus === 'Suspended') {
        $pdo->prepare("DELETE FROM user_sessions WHERE norland_id = ?")->execute([$target['norland_id']]);
    }
    logTelemetry($pdo, 'STAFF_ADMIN', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Set user {$target['name']} status to {$newStatus}", 'INFO', ['user_id' => $id, 'status' => $newStatus]);
    respond(['status' => 'success', 'id' => $id, 'new_status' => $newStatus]);
}

if ($action === 'change_user_role' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || $user['role'] !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin access required to change user roles.'], 403);
    }
    $id = (int)($input['id'] ?? 0);
    $newRole = strtolower(trim($input['role'] ?? ''));
    $allowedRoles = ['superadmin', 'manager', 'doctor', 'inventory_manager', 'event_manager', 'order_scheduler', 'distributor'];
    if (!in_array($newRole, $allowedRoles, true)) {
        respond(['status' => 'error', 'message' => 'Invalid role. Allowed: ' . implode(', ', $allowedRoles)], 422);
    }
    $tStmt = $pdo->prepare("SELECT id, norland_id, name, role FROM distributors WHERE id = ? LIMIT 1");
    $tStmt->execute([$id]);
    $target = $tStmt->fetch();
    if (!$target) {
        respond(['status' => 'error', 'message' => 'User not found.'], 404);
    }
    if ($target['norland_id'] === 'NL-778201' && $newRole !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Primary Super Admin role cannot be changed.'], 422);
    }

    $perms = is_array($input['permissions'] ?? null) ? $input['permissions'] : null;
    if ($perms === null) {
        if ($newRole === 'superadmin') $perms = ['inventory', 'events', 'orders', 'medical'];
        elseif ($newRole === 'manager') $perms = ['inventory', 'events', 'orders', 'medical'];
        elseif ($newRole === 'doctor') $perms = ['medical'];
        elseif ($newRole === 'inventory_manager') $perms = ['inventory'];
        elseif ($newRole === 'event_manager') $perms = ['events'];
        elseif ($newRole === 'order_scheduler') $perms = ['orders'];
        else $perms = [];
    }
    $permsJson = json_encode(array_values(array_unique($perms)));

    $pdo->prepare("UPDATE distributors SET role = ?, permissions_json = ? WHERE id = ?")
        ->execute([$newRole, $permsJson, $id]);

    logTelemetry($pdo, 'STAFF_ADMIN', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Changed {$target['name']} role from {$target['role']} to {$newRole}", 'SUCCESS', ['user_id' => $id, 'old_role' => $target['role'], 'new_role' => $newRole]);
    respond(['status' => 'success', 'id' => $id, 'role' => $newRole, 'permissions' => $perms]);
}

if ($action === 'event_bookings' && $requestMethod === 'GET') {
    $bookings = $pdo->query("SELECT * FROM payments WHERE item_type = 'event_ticket' ORDER BY id DESC LIMIT 200")->fetchAll();
    respond(['status' => 'success', 'bookings' => $bookings]);
}

// ================= HOSPITAL / CLINIC MODULE (CONSULTATIONS, APPOINTMENTS, DIAGNOSIS & DISPENSING) =================

if ($action === 'clinic_overview' && $requestMethod === 'GET') {
    ensureVirtualVisitColumns($pdo);
    $user = getAuthenticatedUser($pdo);
    if (!$user || !isStaffRole($user['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }

    $consultationRev = (float)$pdo->query("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'consultation' AND status = 'COMPLETED'")->fetchColumn();
    $pendingConsultRev = (float)$pdo->query("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'consultation' AND status = 'PENDING'")->fetchColumn();
    $paidConsultCount = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE item_type = 'consultation' AND status = 'COMPLETED'")->fetchColumn();

    $appointments = $pdo->query("SELECT * FROM medical_appointments ORDER BY id DESC LIMIT 150")->fetchAll();
    $consultations = $pdo->query("SELECT * FROM medical_consultations ORDER BY id DESC LIMIT 150")->fetchAll();
    $prescriptions = $pdo->query("
        SELECT p.*, COALESCE(pr.stock_quantity, 0) AS current_stock, COALESCE(pr.price, 0) AS unit_price
        FROM medical_prescriptions p
        LEFT JOIN products pr ON pr.id = p.product_id
        ORDER BY CASE WHEN p.status = 'PENDING_DISPENSE' THEN 0 ELSE 1 END, p.id DESC
        LIMIT 200
    ")->fetchAll();
    $doctors = $pdo->query("SELECT id, norland_id, name, email, phone, role FROM distributors WHERE role IN ('doctor', 'superadmin', 'manager') AND status = 'Active' ORDER BY CASE WHEN role = 'doctor' THEN 0 ELSE 1 END, name ASC")->fetchAll();
    $consultPayments = $pdo->query("SELECT * FROM payments WHERE item_type = 'consultation' ORDER BY id DESC LIMIT 100")->fetchAll();

    $dispensedUnits = 0;
    $dispensedValue = 0.0;
    $pendingRxCount = 0;
    $dispensedRxCount = 0;
    foreach ($prescriptions as $rx) {
        if ($rx['status'] === 'DISPENSED') {
            $dispensedRxCount++;
            $qty = (int)$rx['quantity'];
            $dispensedUnits += $qty;
            $dispensedValue += $qty * (float)($rx['unit_price'] ?? 0);
        } elseif ($rx['status'] === 'PENDING_DISPENSE') {
            $pendingRxCount++;
        }
    }

    respond([
        'status' => 'success',
        'revenue' => [
            'consultation_revenue_usd' => round($consultationRev, 2),
            'pending_consultation_usd' => round($pendingConsultRev, 2),
            'paid_consultations_count' => $paidConsultCount,
            'appointments_total' => count($appointments),
            'pending_prescriptions_count' => $pendingRxCount,
            'dispensed_prescriptions_count' => $dispensedRxCount,
            'dispensed_units_total' => $dispensedUnits,
            'dispensed_value_usd' => round($dispensedValue, 2)
        ],
        'doctors' => $doctors,
        'appointments' => $appointments,
        'consultations' => $consultations,
        'prescriptions' => $prescriptions,
        'consultation_payments' => $consultPayments
    ]);
}

function ensureVirtualVisitColumns(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try { $pdo->exec("ALTER TABLE medical_appointments ADD COLUMN visit_type VARCHAR(16) NOT NULL DEFAULT 'IN_PERSON'"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE medical_appointments ADD COLUMN meeting_link VARCHAR(255) DEFAULT NULL"); } catch (Throwable $e) {}
}

if ($action === 'book_virtual_consultation' && $requestMethod === 'POST') {
    ensureVirtualVisitColumns($pdo);
    $patientName = trim($input['patient_name'] ?? '');
    $patientPhone = trim($input['patient_phone'] ?? '');
    $patientEmail = trim($input['patient_email'] ?? '');
    $scheduledAt = trim($input['scheduled_at'] ?? '');
    $reason = trim($input['reason'] ?? 'Free Virtual Wellness Consultation');

    if ($patientName === '' || $patientPhone === '' || $scheduledAt === '') {
        respond(['status' => 'error', 'message' => 'Name, phone/WhatsApp, and preferred date & time are required.'], 400);
    }

    $docRow = $pdo->query("SELECT id, name FROM users WHERE LOWER(role) = 'doctor' ORDER BY id ASC LIMIT 1")->fetch();
    $doctorId = $docRow ? (int)$docRow['id'] : null;
    $doctorName = $docRow ? $docRow['name'] : 'On-Duty Doctor';
    $aptCode = 'APT-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));

    $stmt = $pdo->prepare("INSERT INTO medical_appointments (appointment_code, patient_name, patient_phone, patient_email, doctor_id, doctor_name, scheduled_at, reason, consultation_fee_usd, payment_status, status, notes, booked_by, visit_type, meeting_link) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 'FREE', 'SCHEDULED', 'Booked online (Free Virtual Consultation)', 'Public Clinic Portal', 'VIRTUAL', '')");
    $stmt->execute([$aptCode, $patientName, $patientPhone, $patientEmail, $doctorId, $doctorName, $scheduledAt, $reason]);
    $aptId = (int)$pdo->lastInsertId();

    logTelemetry($pdo, 'CLINIC_APPOINTMENT', $patientName, null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Public FREE virtual consultation {$aptCode} booked with {$doctorName}", 'INFO', ['appointment_id' => $aptId, 'visit_type' => 'VIRTUAL', 'payment_status' => 'FREE']);
    respond(['status' => 'success', 'appointment_code' => $aptCode, 'message' => "Free virtual consultation ({$aptCode}) scheduled with {$doctorName}."]);
}

if ($action === 'schedule_appointment' && $requestMethod === 'POST') {
    ensureVirtualVisitColumns($pdo);
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager', 'receptionist', 'doctor'], true)) {
        respond(['status' => 'error', 'message' => 'Receptionist, Doctor, Manager, or Super Admin access required to schedule medical appointments.'], 403);
    }

    $patientName = trim($input['patient_name'] ?? '');
    $patientPhone = trim($input['patient_phone'] ?? '');
    $patientEmail = trim($input['patient_email'] ?? '');
    $doctorId = (int)($input['doctor_id'] ?? 0);
    $scheduledAt = trim($input['scheduled_at'] ?? '');
    $reason = trim($input['reason'] ?? 'General Medical Consultation');
    $feeUsd = max(0, (float)($input['consultation_fee_usd'] ?? 20));
    $paymentStatus = strtoupper(trim($input['payment_status'] ?? 'PENDING'));
    if (!in_array($paymentStatus, ['PAID', 'PENDING', 'WAIVED'], true)) {
        $paymentStatus = 'PENDING';
    }
    $notes = trim($input['notes'] ?? '');
    $visitType = strtoupper(trim($input['visit_type'] ?? 'IN_PERSON')) === 'VIRTUAL' ? 'VIRTUAL' : 'IN_PERSON';
    $meetingLink = trim($input['meeting_link'] ?? '');
    if ($visitType === 'VIRTUAL') {
        // Virtual consultations are free: no fee, no payment record, but still scheduled for the doctor's queue.
        $feeUsd = 0.0;
        $paymentStatus = 'FREE';
        if ($meetingLink !== '' && !preg_match('#^https?://#i', $meetingLink)) {
            $meetingLink = 'https://' . $meetingLink;
        }
    }

    if ($patientName === '' || $scheduledAt === '') {
        respond(['status' => 'error', 'message' => 'Patient name and appointment date/time are required.'], 422);
    }

    $doctorName = trim($input['doctor_name'] ?? '');
    if ($doctorId > 0) {
        $dStmt = $pdo->prepare("SELECT id, name FROM distributors WHERE id = ? LIMIT 1");
        $dStmt->execute([$doctorId]);
        $doc = $dStmt->fetch();
        if ($doc) $doctorName = $doc['name'];
    }

    $aptCode = 'APT-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $payRef = null;
    if ($paymentStatus === 'PAID' && $feeUsd > 0) {
        $payRef = 'CON-DESK-' . strtoupper(bin2hex(random_bytes(5)));
        $pdo->prepare("
            INSERT INTO payments (reference, gateway, payment_method, item_type, amount_usd, currency, customer_name, customer_email, customer_phone, product_code, product_name, quantity, status, raw_response)
            VALUES (?, 'clinic_desk', 'desk', 'consultation', ?, 'USD', ?, ?, ?, 'CONSULT-01', ?, 1, 'COMPLETED', ?)
        ")->execute([
            $payRef,
            $feeUsd,
            $patientName,
            $patientEmail ?: 'clinic-patient@norland.com',
            $patientPhone,
            "Medical Consultation ({$aptCode})",
            json_encode(['recorded_by' => $user['name'], 'scheduled_at' => $scheduledAt])
        ]);
    }

    $pdo->prepare("
        INSERT INTO medical_appointments (appointment_code, patient_name, patient_phone, patient_email, doctor_id, doctor_name, scheduled_at, reason, consultation_fee_usd, payment_reference, payment_status, status, scheduled_by, notes, visit_type, meeting_link)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'SCHEDULED', ?, ?, ?, ?)
    ")->execute([
        $aptCode,
        $patientName,
        $patientPhone,
        $patientEmail,
        $doctorId > 0 ? $doctorId : null,
        $doctorName ?: 'On-Duty Doctor',
        $scheduledAt,
        $reason,
        $feeUsd,
        $payRef,
        $paymentStatus,
        $user['name'],
        $notes,
        $visitType,
        $meetingLink !== '' ? $meetingLink : null
    ]);
    $aptId = (int)$pdo->lastInsertId();

    $kindLabel = $visitType === 'VIRTUAL' ? 'FREE virtual consultation' : 'medical appointment';
    logTelemetry($pdo, 'CLINIC_APPOINTMENT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Scheduled {$kindLabel} {$aptCode} for {$patientName} with {$doctorName}", 'INFO', ['appointment_id' => $aptId, 'fee_usd' => $feeUsd, 'payment_status' => $paymentStatus, 'visit_type' => $visitType]);
    respond(['status' => 'success', 'id' => $aptId, 'appointment_code' => $aptCode, 'visit_type' => $visitType]);
}

if ($action === 'update_appointment_status' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !isStaffRole($user['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }
    $id = (int)($input['id'] ?? 0);
    $status = strtoupper(trim($input['status'] ?? ''));
    if (!in_array($status, ['SCHEDULED', 'CHECKED_IN', 'IN_CONSULTATION', 'COMPLETED', 'CANCELLED'], true)) {
        respond(['status' => 'error', 'message' => 'Invalid appointment status.'], 422);
    }
    $pdo->prepare("UPDATE medical_appointments SET status = ? WHERE id = ?")->execute([$status, $id]);
    logTelemetry($pdo, 'CLINIC_APPOINTMENT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Updated appointment #{$id} status to {$status}", 'INFO', ['appointment_id' => $id, 'status' => $status]);
    respond(['status' => 'success', 'id' => $id, 'new_status' => $status]);
}

if ($action === 'collect_clinic_fee' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !hasStaffPermission($user, 'medical') || strtolower($user['role'] ?? '') === 'doctor') {
        respond(['status' => 'error', 'message' => 'Receptionist, Manager, or Super Admin permission required to collect clinic fees.'], 403);
    }
    $id = (int)($input['id'] ?? 0);
    $feeUgx = max(0, (float)($input['fee_ugx'] ?? 250000));
    $discountUgx = max(0, (float)($input['discount_ugx'] ?? 0));
    $discountNote = trim((string)($input['discount_note'] ?? ''));
    $fx = getLatestUsdUgxRate(false);
    $rate = (float)($fx['rate'] ?? 4350);
    $feeUsd = round($feeUgx / ($rate > 0 ? $rate : 4350), 2);
    $sendToDoctor = !isset($input['send_to_doctor']) || !empty($input['send_to_doctor']);

    $st = $pdo->prepare("SELECT * FROM medical_appointments WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $apt = $st->fetch();
    if (!$apt) respond(['status' => 'error', 'message' => 'Appointment not found.'], 404);

    $newStatus = $sendToDoctor ? 'CHECKED_IN' : $apt['status'];
    $payMethod = trim($input['payment_method'] ?? 'cash') ?: 'cash';
    $payRef = trim((string)($apt['payment_reference'] ?? ''));
    if ($payRef === '' && $feeUsd > 0) {
        $payRef = 'CON-DESK-' . strtoupper(bin2hex(random_bytes(5)));
        $pdo->prepare("
            INSERT INTO payments (reference, gateway, payment_method, item_type, amount_usd, currency, customer_name, customer_email, customer_phone, product_code, product_name, quantity, status, raw_response)
            VALUES (?, 'clinic_desk', ?, 'consultation', ?, 'USD', ?, ?, ?, 'CONSULT-01', ?, 1, 'COMPLETED', ?)
        ")->execute([
            $payRef,
            $payMethod,
            $feeUsd,
            $apt['patient_name'],
            $apt['patient_email'] ?: 'clinic-patient@norland.com',
            $apt['patient_phone'] ?: '',
            "Medical Consultation ({$apt['appointment_code']})",
            json_encode([
                'recorded_by' => $user['name'],
                'appointment_id' => $id,
                'fee_ugx' => $feeUgx,
                'discount_ugx' => $discountUgx,
                'discount_note' => $discountNote
            ])
        ]);
    }
    $pdo->prepare("UPDATE medical_appointments SET payment_status = 'PAID', payment_reference = COALESCE(NULLIF(payment_reference, ''), ?), consultation_fee_usd = ?, status = ? WHERE id = ?")
        ->execute([$payRef ?: null, $feeUsd, $newStatus, $id]);

    $discSuffix = $discountUgx > 0 ? (" [Cash Discount: UGX " . number_format($discountUgx) . ($discountNote !== '' ? " - {$discountNote}" : '') . "]") : '';
    logTelemetry($pdo, 'CLINIC_FEE_COLLECTED', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Collected UGX " . number_format($feeUgx) . " (\${$feeUsd}) via {$payMethod} for {$apt['patient_name']} ({$apt['appointment_code']}){$discSuffix} and set status {$newStatus}", 'SUCCESS', ['appointment_id' => $id, 'fee_ugx' => $feeUgx, 'discount_ugx' => $discountUgx, 'discount_note' => $discountNote, 'fee_usd' => $feeUsd, 'payment_method' => $payMethod, 'payment_reference' => $payRef, 'status' => $newStatus]);

    respond(['status' => 'success', 'id' => $id, 'fee_ugx' => $feeUgx, 'discount_ugx' => $discountUgx, 'fee_usd' => $feeUsd, 'payment_reference' => $payRef, 'new_status' => $newStatus]);
}

function ensureStaffShiftsTable(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $autoInc = ($driver === 'sqlite') ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS staff_shifts (
            id {$autoInc},
            norland_id VARCHAR(32) NOT NULL,
            staff_name VARCHAR(120) NOT NULL,
            role VARCHAR(32) NOT NULL,
            shift_date VARCHAR(16) NOT NULL,
            checked_in_at VARCHAR(40) NOT NULL,
            checked_out_at VARCHAR(40) DEFAULT NULL,
            duration_minutes INT DEFAULT 0,
            notes TEXT DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function endActiveShiftForUser(PDO $pdo, array $user, string $notes = ''): ?array {
    ensureStaffShiftsTable($pdo);
    $st = $pdo->prepare("SELECT * FROM staff_shifts WHERE norland_id = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1");
    $st->execute([$user['norland_id']]);
    $active = $st->fetch();
    if (!$active) return null;

    $eatTz = new DateTimeZone('Africa/Nairobi');
    $nowEat = new DateTimeImmutable('now', $eatTz);
    $outStamp = $nowEat->format('Y-m-d H:i:s') . ' EAT';
    $inRaw = str_replace(' EAT', '', (string)$active['checked_in_at']);
    $inTime = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $inRaw, $eatTz) ?: $nowEat;
    $mins = max(1, (int)round(($nowEat->getTimestamp() - $inTime->getTimestamp()) / 60));

    $pdo->prepare("UPDATE staff_shifts SET checked_out_at = ?, duration_minutes = ?, notes = ?, status = 'COMPLETED' WHERE id = ?")
        ->execute([$outStamp, $mins, $notes !== '' ? $notes : ($active['notes'] ?? ''), (int)$active['id']]);

    logTelemetry($pdo, 'SHIFT_CHECKOUT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$user['name']} ({$user['role']}) ended shift at {$outStamp} ({$mins} mins)" . ($notes !== '' ? " • {$notes}" : ""), 'INFO', ['shift_id' => (int)$active['id'], 'duration_minutes' => $mins]);

    $active['checked_out_at'] = $outStamp;
    $active['duration_minutes'] = $mins;
    $active['status'] = 'COMPLETED';
    return $active;
}

if ($action === 'shift_checkin' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !isStaffRole($user['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }
    ensureStaffShiftsTable($pdo);
    // Close any lingering active shift before starting a fresh one
    endActiveShiftForUser($pdo, $user, 'Auto-closed on new shift check-in');

    $eatNow = new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi'));
    $today = $eatNow->format('Y-m-d');
    $stamp = $eatNow->format('Y-m-d H:i:s') . ' EAT';
    $key = 'shift_checkin_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $user['norland_id']) . '_' . $today;
    setAppSetting($pdo, $key, $stamp);

    $pdo->prepare("INSERT INTO staff_shifts (norland_id, staff_name, role, shift_date, checked_in_at, status) VALUES (?, ?, ?, ?, ?, 'ACTIVE')")
        ->execute([$user['norland_id'], $user['name'], $user['role'], $today, $stamp]);
    $shiftId = (int)$pdo->lastInsertId();

    logTelemetry($pdo, 'SHIFT_CHECKIN', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$user['name']} ({$user['role']}) checked in & started shift at {$stamp}", 'SUCCESS', ['shift_id' => $shiftId, 'role' => $user['role'], 'checked_in_at' => $stamp]);
    respond(['status' => 'success', 'shift_id' => $shiftId, 'checked_in_at' => $stamp, 'date' => $today, 'status_label' => 'ACTIVE']);
}

if ($action === 'shift_checkout' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !isStaffRole($user['role'] ?? '')) {
        respond(['status' => 'error', 'message' => 'Staff authentication required.'], 403);
    }
    $notes = trim($input['notes'] ?? '');
    $ended = endActiveShiftForUser($pdo, $user, $notes);
    if (!$ended) {
        respond(['status' => 'error', 'message' => 'No active shift found to end.'], 404);
    }
    respond(['status' => 'success', 'shift' => $ended, 'message' => "Shift ended ({$ended['duration_minutes']} mins recorded)."]);
}

if ($action === 'submit_consultation' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['doctor', 'superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Doctor or Admin access required to record diagnosis.'], 403);
    }

    $appointmentId = (int)($input['appointment_id'] ?? 0);
    $symptoms = trim($input['symptoms'] ?? '');
    $diagnosis = trim($input['diagnosis'] ?? '');
    $clinicalNotes = trim($input['clinical_notes'] ?? '');
    $medications = is_array($input['medications'] ?? null) ? $input['medications'] : [];

    if ($appointmentId <= 0 || $diagnosis === '') {
        respond(['status' => 'error', 'message' => 'Appointment selection and clinical diagnosis are required.'], 422);
    }

    $aStmt = $pdo->prepare("SELECT * FROM medical_appointments WHERE id = ? LIMIT 1");
    $aStmt->execute([$appointmentId]);
    $apt = $aStmt->fetch();
    if (!$apt) {
        respond(['status' => 'error', 'message' => 'Appointment not found.'], 404);
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            INSERT INTO medical_consultations (appointment_id, patient_name, patient_phone, doctor_id, doctor_name, symptoms, diagnosis, clinical_notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $appointmentId,
            $apt['patient_name'],
            $apt['patient_phone'],
            $user['id'],
            $user['name'],
            $symptoms,
            $diagnosis,
            $clinicalNotes
        ]);
        $consultId = (int)$pdo->lastInsertId();

        $rxCount = 0;
        foreach ($medications as $med) {
            $prodId = (int)($med['product_id'] ?? 0);
            $qty = max(1, (int)($med['quantity'] ?? 1));
            $dosage = trim($med['dosage_instructions'] ?? 'As directed');
            if ($prodId <= 0) continue;

            $pStmt = $pdo->prepare("SELECT id, code, name FROM products WHERE id = ? LIMIT 1");
            $pStmt->execute([$prodId]);
            $prod = $pStmt->fetch();
            if (!$prod) {
                throw new Exception("Selected medication product #{$prodId} not found in catalog.");
            }

            $pdo->prepare("
                INSERT INTO medical_prescriptions (consultation_id, appointment_id, patient_name, doctor_name, product_id, product_code, product_name, quantity, dosage_instructions, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'PENDING_DISPENSE')
            ")->execute([
                $consultId,
                $appointmentId,
                $apt['patient_name'],
                $user['name'],
                $prod['id'],
                $prod['code'],
                $prod['name'],
                $qty,
                $dosage
            ]);
            $rxCount++;
        }

        $pdo->prepare("UPDATE medical_appointments SET status = 'COMPLETED' WHERE id = ?")->execute([$appointmentId]);
        $pdo->commit();

        logTelemetry($pdo, 'CLINIC_DIAGNOSIS', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Doctor recorded diagnosis for {$apt['patient_name']} ({$apt['appointment_code']}) with {$rxCount} medication request(s)", 'SUCCESS', ['consultation_id' => $consultId, 'appointment_id' => $appointmentId, 'rx_count' => $rxCount]);
        respond(['status' => 'success', 'consultation_id' => $consultId, 'prescriptions_created' => $rxCount]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

if ($action === 'dispense_prescription' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Only Store Manager or Super Admin can dispense and cross out medications from stock.'], 403);
    }

    $rxId = (int)($input['prescription_id'] ?? 0);
    $explanation = trim($input['dispense_explanation'] ?? '');
    if ($rxId <= 0) {
        respond(['status' => 'error', 'message' => 'Prescription ID is required.'], 422);
    }
    if (strlen($explanation) < 5) {
        respond(['status' => 'error', 'message' => 'Please enter a clear check-in explanation of the client receiving this medication.'], 422);
    }

    $pdo->beginTransaction();
    try {
        $rxStmt = $pdo->prepare("SELECT * FROM medical_prescriptions WHERE id = ? LIMIT 1");
        $rxStmt->execute([$rxId]);
        $rx = $rxStmt->fetch();
        if (!$rx) {
            throw new Exception('Prescription request not found.');
        }
        if ($rx['status'] !== 'PENDING_DISPENSE') {
            throw new Exception('This medication request has already been processed (' . $rx['status'] . ').');
        }

        $pStmt = $pdo->prepare("SELECT id, code, name, stock_quantity, reorder_threshold, units_sold FROM products WHERE id = ? LIMIT 1");
        $pStmt->execute([$rx['product_id']]);
        $prod = $pStmt->fetch();
        if (!$prod) {
            throw new Exception('Product not found in inventory.');
        }

        $qty = max(1, (int)$rx['quantity']);
        $curStock = (int)$prod['stock_quantity'];
        if ($curStock < $qty) {
            throw new Exception("Insufficient stock for {$prod['name']}: Doctor requested {$qty} unit(s), but only {$curStock} unit(s) remain in stock.");
        }

        $newStock = $curStock - $qty;
        $newSold = (int)$prod['units_sold'] + $qty;
        $reorder = (int)$prod['reorder_threshold'];
        $newProdStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');

        $pdo->prepare("UPDATE products SET stock_quantity = ?, units_sold = ?, status = ? WHERE id = ?")
            ->execute([$newStock, $newSold, $newProdStatus, $prod['id']]);

        $docRef = "RX-{$rxId} / APT-{$rx['appointment_id']}";
        $pdo->prepare("
            INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
            VALUES ('STOCK_OUT', ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)
        ")->execute([
            $prod['id'],
            $prod['code'],
            $prod['name'],
            $qty,
            $docRef,
            $qty,
            $qty,
            $user['name'] . ' (Clinic Dispense)',
            json_encode([
                'notes' => "Clinic Dispense for {$rx['patient_name']} (Requested by Dr. {$rx['doctor_name']}): {$explanation}",
                'patient_name' => $rx['patient_name'],
                'doctor_name' => $rx['doctor_name'],
                'previous_stock' => $curStock,
                'new_stock' => $newStock
            ])
        ]);

        $dispensedAt = date('Y-m-d H:i:s');
        $pdo->prepare("
            UPDATE medical_prescriptions
            SET status = 'DISPENSED', dispensed_by = ?, dispense_explanation = ?, dispensed_at = ?
            WHERE id = ?
        ")->execute([$user['name'], $explanation, $dispensedAt, $rxId]);

        $pdo->commit();

        logTelemetry($pdo, 'CLINIC_DISPENSE', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Dispensed {$qty}x {$prod['name']} to {$rx['patient_name']} (Rx #{$rxId})", 'SUCCESS', ['prescription_id' => $rxId, 'product_code' => $prod['code'], 'qty' => $qty, 'new_stock' => $newStock, 'explanation' => $explanation]);
        respond(['status' => 'success', 'prescription_id' => $rxId, 'new_stock' => $newStock]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

// ================= POS COUNTER SALES & NORLAND E-WALLET VARIANCE =================

function commitPosStockAndBackorders(PDO $pdo, array $user, string $ref, string $clientType, string $customerName, string $customerPhone, string $customerNorlandId, string $notes, array $items, bool $allowBackorder = true): array {
    ensureBackordersTable($pdo);
    $totalValueUsd = 0.0;
    $totalUnits = 0;
    $totalFulfilledNow = 0;
    $totalBackordered = 0;
    $summaryNames = [];
    $firstCode = '';

    foreach ($items as $it) {
        $prodId = (int)($it['product_id'] ?? 0);
        $qty = max(1, (int)($it['quantity'] ?? 1));
        if ($prodId <= 0) continue;

        $pStmt = $pdo->prepare("SELECT id, code, name, price, stock_quantity, reorder_threshold, units_sold FROM products WHERE id = ? LIMIT 1");
        $pStmt->execute([$prodId]);
        $prod = $pStmt->fetch();
        if (!$prod) {
            throw new Exception("Product #{$prodId} not found.");
        }
        $curStock = max(0, (int)$prod['stock_quantity']);
        $fulfilledNow = min($curStock, $qty);
        $backorderQty = max(0, $qty - $fulfilledNow);

        if ($backorderQty > 0 && !$allowBackorder) {
            throw new Exception("Insufficient stock for {$prod['name']}: requested {$qty}, available {$curStock}. Enable Backorder to reserve {$backorderQty} unit(s).");
        }

        $newStock = $curStock - $fulfilledNow;
        $newSold = (int)$prod['units_sold'] + $fulfilledNow;
        $reorder = (int)$prod['reorder_threshold'];
        $newStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');

        if ($fulfilledNow > 0) {
            $pdo->prepare("UPDATE products SET stock_quantity = ?, units_sold = ?, status = ? WHERE id = ?")
                ->execute([$newStock, $newSold, $newStatus, $prod['id']]);
        }

        $lineVal = (float)$prod['price'] * $qty;
        $totalValueUsd += $lineVal;
        $totalUnits += $qty;
        $totalFulfilledNow += $fulfilledNow;
        $totalBackordered += $backorderQty;
        $summaryNames[] = $backorderQty > 0
            ? "{$qty}x {$prod['name']} ({$fulfilledNow} now, {$backorderQty} BO)"
            : "{$qty}x {$prod['name']}";
        if ($firstCode === '') $firstCode = $prod['code'];

        if ($fulfilledNow > 0) {
            $verifStatus = ($clientType === 'NORLAND_EWALLET') ? 'EWALLET_VARIANCE' : 'APPLIED_TO_LEDGER';
            $ledgerNote = ($clientType === 'NORLAND_EWALLET')
                ? "Norland E-Wallet Pickup Variance — Member {$customerName} ({$customerNorlandId}). {$notes}"
                : "POS {$clientType} Sale — {$customerName}. {$notes}";

            $pdo->prepare("
                INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
                VALUES ('STOCK_OUT', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $prod['id'],
                $prod['code'],
                $prod['name'],
                $fulfilledNow,
                $ref,
                $fulfilledNow,
                $fulfilledNow,
                $verifStatus,
                $user['name'] . ' (POS)',
                json_encode([
                    'notes' => trim($ledgerNote),
                    'client_type' => $clientType,
                    'customer_norland_id' => $customerNorlandId,
                    'stock_value_usd' => round((float)$prod['price'] * $fulfilledNow, 2),
                    'previous_stock' => $curStock,
                    'new_stock' => $newStock,
                    'backorder_qty' => $backorderQty
                ])
            ]);
        }

        if ($backorderQty > 0) {
            $boRef = 'BO-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
            $pdo->prepare("
                INSERT INTO backorders (reference, payment_reference, customer_name, customer_phone, customer_norland_id, product_id, product_code, product_name, qty_ordered, qty_fulfilled, qty_pending, unit_price_usd, client_type, status, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN', ?, ?)
            ")->execute([
                $boRef,
                $ref,
                $customerName,
                $customerPhone,
                $customerNorlandId,
                $prod['id'],
                $prod['code'],
                $prod['name'],
                $qty,
                $fulfilledNow,
                $backorderQty,
                (float)$prod['price'],
                $clientType,
                $notes,
                $user['name']
            ]);
        }
    }

    if ($totalUnits <= 0) {
        throw new Exception('No valid products selected.');
    }

    return [
        'total_value_usd' => round($totalValueUsd, 2),
        'total_units' => $totalUnits,
        'fulfilled_now' => $totalFulfilledNow,
        'backordered_units' => $totalBackordered,
        'summary_names' => $summaryNames,
        'first_code' => $firstCode
    ];
}

if ($action === 'pos_summary' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Manager or Inventory access required for POS.'], 403);
    }
    ensureBackordersTable($pdo);

    $cashSalesUsd = (float)$pdo->query("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type IN ('pos_cash', 'pos_iotec_momo') AND status = 'COMPLETED'")->fetchColumn();
    $ewalletRows = $pdo->query("SELECT * FROM payments WHERE item_type IN ('pos_cash', 'pos_iotec_momo', 'pos_ewallet_variance') AND status = 'COMPLETED' ORDER BY id DESC LIMIT 80")->fetchAll();

    $ewalletVarianceUsd = 0.0;
    $ewalletUnits = 0;
    $cashCount = 0;
    $ewalletCount = 0;
    foreach ($ewalletRows as &$row) {
        $meta = json_decode($row['raw_response'] ?? '{}', true) ?: [];
        $row['ewallet_stock_value_usd'] = (float)($meta['ewallet_stock_value_usd'] ?? 0);
        $row['customer_norland_id'] = $meta['customer_norland_id'] ?? '';
        $row['notes'] = $meta['notes'] ?? '';
        $row['cash_denominations'] = $meta['cash_denominations'] ?? null;
        $row['cash_tendered_ugx'] = (int)($meta['cash_tendered_ugx'] ?? 0);
        $row['change_due_ugx'] = (int)($meta['change_due_ugx'] ?? 0);
        $row['backordered_units'] = (int)($meta['backordered_units'] ?? 0);
        if ($row['item_type'] === 'pos_ewallet_variance') {
            $ewalletCount++;
            $ewalletVarianceUsd += $row['ewallet_stock_value_usd'];
            $ewalletUnits += (int)$row['quantity'];
        } else {
            $cashCount++;
        }
    }
    unset($row);

    $openBackorders = $pdo->query("
        SELECT b.*, COALESCE(p.stock_quantity, 0) AS current_shelf_stock
        FROM backorders b
        LEFT JOIN products p ON p.id = b.product_id
        WHERE b.status = 'OPEN'
        ORDER BY b.id DESC
    ")->fetchAll();

    $allBackorders = $pdo->query("
        SELECT b.*, COALESCE(p.stock_quantity, 0) AS current_shelf_stock
        FROM backorders b
        LEFT JOIN products p ON p.id = b.product_id
        ORDER BY CASE WHEN b.status = 'OPEN' THEN 0 ELSE 1 END, b.id DESC
        LIMIT 250
    ")->fetchAll();

    $canViewFin = canViewFinancialData($user);
    respond([
        'status' => 'success',
        'financial_restricted' => !$canViewFin,
        'summary' => [
            'cash_sales_usd' => $canViewFin ? round($cashSalesUsd, 2) : null,
            'cash_sales_count' => $cashCount,
            'ewallet_variance_usd' => $canViewFin ? round($ewalletVarianceUsd, 2) : null,
            'ewallet_pickups_count' => $ewalletCount,
            'ewallet_units_picked_up' => $ewalletUnits,
            'open_backorders_count' => count($openBackorders),
            'open_backorders_units' => array_sum(array_map(fn($b) => (int)$b['qty_pending'], $openBackorders))
        ],
        'open_backorders' => $openBackorders,
        'all_backorders' => $allBackorders,
        'recent_pos_sales' => $canViewFin ? $ewalletRows : []
    ]);
}

if ($action === 'pos_checkout' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Manager or Inventory access required to clear POS sales.'], 403);
    }

    $clientType = strtoupper(trim($input['client_type'] ?? 'CASH'));
    if (!in_array($clientType, ['CASH', 'IOTEC_MOMO', 'NORLAND_EWALLET'], true)) {
        respond(['status' => 'error', 'message' => 'Client type must be CASH, IOTEC_MOMO, or NORLAND_EWALLET.'], 422);
    }

    $customerName = trim($input['customer_name'] ?? 'Walk-in Client') ?: 'Walk-in Client';
    $customerPhone = trim($input['customer_phone'] ?? '');
    $customerNorlandId = trim($input['customer_norland_id'] ?? '');
    $notes = trim($input['notes'] ?? '');
    $allowBackorder = !isset($input['allow_backorder']) || !empty($input['allow_backorder']);
    $items = is_array($input['items'] ?? null) ? $input['items'] : [];
    $cashDenoms = is_array($input['cash_denominations'] ?? null) ? $input['cash_denominations'] : null;
    $cashTenderedUgx = max(0, (int)($input['cash_tendered_ugx'] ?? 0));
    $changeDueUgx = (int)($input['change_due_ugx'] ?? 0);

    if ($clientType === 'NORLAND_EWALLET' && $customerNorlandId === '') {
        respond(['status' => 'error', 'message' => 'Norland Member ID is required for Norland E-Wallet stock pickup.'], 422);
    }
    if ($clientType === 'IOTEC_MOMO' && $customerPhone === '') {
        respond(['status' => 'error', 'message' => 'Client Mobile Money phone number (+256...) is required for ioTec prompt.'], 422);
    }
    if (empty($items)) {
        respond(['status' => 'error', 'message' => 'Add at least one product to the POS cart.'], 422);
    }

    // Handle ioTec Mobile Money STK Push Prompt before deducting stock
    if ($clientType === 'IOTEC_MOMO') {
        $calcUsd = 0.0;
        $calcUnits = 0;
        $names = [];
        $firstCode = '';
        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $q = max(1, (int)($it['quantity'] ?? 1));
            $stP = $pdo->prepare("SELECT id, code, name, price, stock_quantity FROM products WHERE id = ? LIMIT 1");
            $stP->execute([$pid]);
            $pr = $stP->fetch();
            if (!$pr) respond(['status' => 'error', 'message' => "Product #{$pid} not found."], 404);
            if (!$allowBackorder && (int)$pr['stock_quantity'] < $q) {
                respond(['status' => 'error', 'message' => "Insufficient stock for {$pr['name']} (available: {$pr['stock_quantity']}). Enable Backorder to continue."], 422);
            }
            $calcUsd += (float)$pr['price'] * $q;
            $calcUnits += $q;
            $names[] = "{$q}x {$pr['name']}";
            if ($firstCode === '') $firstCode = $pr['code'];
        }
        $calcUsd = round($calcUsd, 2);
        $fx = getLatestUsdUgxRate(false);
        $ugxAmount = max(500, (int)round($calcUsd * (float)($fx['rate'] ?? 4350)));
        $ref = 'POS-IOTEC-' . strtoupper(bin2hex(random_bytes(4)));

        $ioCid = defined('IOTECH_CLIENT_ID') ? IOTECH_CLIENT_ID : '';
        $ioSec = defined('IOTECH_CLIENT_SECRET') ? IOTECH_CLIENT_SECRET : '';
        $ioBase = rtrim(defined('IOTECH_API_BASE') ? IOTECH_API_BASE : 'https://pay.iotec.io/api', '/');
        $ioWallet = defined('IOTECH_WALLET_ID') ? IOTECH_WALLET_ID : '';
        $isDemo = isDemoGatewayCredential($ioCid) || isDemoGatewayCredential($ioSec);
        $formattedPhone = formatUgandanPhoneNumber($customerPhone);
        $iotecResp = ['demo' => $isDemo];

        if (!$isDemo) {
            $tokenRes = getIotecAccessToken();
            if (!$tokenRes['ok']) {
                respond(['status' => 'error', 'message' => $tokenRes['error']], 502);
            }
            $payload = [
                'category' => 'MobileMoney',
                'currency' => 'UGX',
                'walletId' => $ioWallet,
                'externalId' => $ref,
                'payer' => $formattedPhone,
                'payerName' => $customerName,
                'payerNote' => 'Norland POS: ' . mb_substr(implode(', ', $names), 0, 50),
                'amount' => $ugxAmount,
                'payeeNote' => 'Norland POS Counter',
                'transactionChargesCategory' => 'ChargeWallet',
            ];
            $ch = curl_init($ioBase . '/collections/collect');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $tokenRes['access_token'],
                'Content-Type: application/json',
                'Accept: application/json',
            ]);
            $res = curl_exec($ch);
            $curlErr = curl_error($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($curlErr || $res === false) {
                respond(['status' => 'error', 'message' => 'Unable to reach ioTec Pay gateway: ' . $curlErr], 502);
            }
            $parsed = json_decode($res ?: '{}', true);
            if ($httpCode >= 400) {
                $errMsg = $parsed['message'] ?? $parsed['title'] ?? ('HTTP ' . $httpCode);
                respond(['status' => 'error', 'message' => 'ioTec prompt failed: ' . $errMsg], 400);
            }
            $iotecResp = $parsed;
        }

        $pdo->prepare("
            INSERT INTO payments (reference, gateway, payment_method, item_type, amount_usd, currency, customer_name, customer_email, customer_phone, product_code, product_name, quantity, status, delivery_status, raw_response)
            VALUES (?, 'iotech', 'mobile_money', 'pos_iotec_momo', ?, 'USD', ?, 'pos-counter@norland.com', ?, ?, ?, ?, 'PENDING', 'PENDING', ?)
        ")->execute([
            $ref,
            $calcUsd,
            $customerName,
            $formattedPhone,
            $firstCode,
            implode(', ', $names),
            $calcUnits,
            json_encode([
                'client_type' => 'IOTEC_MOMO',
                'amount_ugx' => $ugxAmount,
                'allow_backorder' => $allowBackorder,
                'items' => $items,
                'notes' => $notes,
                'initiated_by' => $user['name'],
                'iotec_response' => $iotecResp
            ])
        ]);

        logTelemetry($pdo, 'POS_IOTEC_PROMPT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Dispatched POS ioTec Mobile Money prompt {$ref} (UGX " . number_format($ugxAmount) . ") to {$formattedPhone}", 'INFO', ['reference' => $ref, 'amount_ugx' => $ugxAmount, 'phone' => $formattedPhone]);

        respond([
            'status' => 'pending_iotec',
            'reference' => $ref,
            'amount_usd' => $calcUsd,
            'amount_ugx' => $ugxAmount,
            'phone' => $formattedPhone,
            'is_demo' => $isDemo,
            'message' => "Mobile Money prompt for UGX " . number_format($ugxAmount) . " sent to {$formattedPhone}. Waiting for client PIN..."
        ]);
    }

    $pdo->beginTransaction();
    try {
        $ref = ($clientType === 'NORLAND_EWALLET' ? 'POS-EWALLET-' : 'POS-CASH-') . strtoupper(bin2hex(random_bytes(4)));
        $commit = commitPosStockAndBackorders($pdo, $user, $ref, $clientType, $customerName, $customerPhone, $customerNorlandId, $notes, $items, $allowBackorder);

        $isEwallet = ($clientType === 'NORLAND_EWALLET');
        $cashCollected = $isEwallet ? 0.00 : $commit['total_value_usd'];
        $gateway = $isEwallet ? 'norland_ewallet' : 'pos_cash';
        $method = $isEwallet ? 'ewallet_pickup' : 'cash';
        $itemType = $isEwallet ? 'pos_ewallet_variance' : 'pos_cash';
        $delivStatus = $commit['backordered_units'] > 0 ? 'PARTIAL_BACKORDER' : 'DELIVERED';

        $pdo->prepare("
            INSERT INTO payments (reference, gateway, payment_method, item_type, amount_usd, currency, customer_name, customer_email, customer_phone, product_code, product_name, quantity, status, delivery_status, raw_response)
            VALUES (?, ?, ?, ?, ?, 'USD', ?, 'pos-counter@norland.com', ?, ?, ?, ?, 'COMPLETED', ?, ?)
        ")->execute([
            $ref,
            $gateway,
            $method,
            $itemType,
            $cashCollected,
            $customerName,
            $customerPhone,
            $commit['first_code'],
            implode(', ', $commit['summary_names']),
            $commit['total_units'],
            $delivStatus,
            json_encode([
                'client_type' => $clientType,
                'customer_norland_id' => $customerNorlandId,
                'ewallet_stock_value_usd' => $isEwallet ? $commit['total_value_usd'] : 0.0,
                'cash_collected_usd' => $cashCollected,
                'cash_denominations' => $cashDenoms,
                'cash_tendered_ugx' => $cashTenderedUgx,
                'change_due_ugx' => $changeDueUgx,
                'fulfilled_now' => $commit['fulfilled_now'],
                'backordered_units' => $commit['backordered_units'],
                'cleared_by' => $user['name'],
                'notes' => $notes
            ])
        ]);

        $pdo->commit();

        $boSuffix = $commit['backordered_units'] > 0 ? " ({$commit['fulfilled_now']} fulfilled now, {$commit['backordered_units']} placed on BACKORDER)" : "";
        $denomSuffix = ($clientType === 'CASH' && $cashTenderedUgx > 0) ? (" • Cash Tendered: UGX " . number_format($cashTenderedUgx) . ", Change: UGX " . number_format(max(0, $changeDueUgx))) : "";
        logTelemetry($pdo, $isEwallet ? 'POS_EWALLET_VARIANCE' : 'POS_CASH_SALE', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            $isEwallet
                ? "POS E-Wallet Variance {$ref}: {$commit['total_units']} units (\${$commit['total_value_usd']} stock value) by {$customerName} ({$customerNorlandId}){$boSuffix}"
                : "POS Cash Sale {$ref}: {$commit['total_units']} units (\${$cashCollected} USD) to {$customerName}{$boSuffix}{$denomSuffix}",
            $isEwallet ? 'WARNING' : 'SUCCESS',
            ['reference' => $ref, 'client_type' => $clientType, 'stock_value_usd' => $commit['total_value_usd'], 'cash_collected_usd' => $cashCollected, 'backordered_units' => $commit['backordered_units'], 'cash_denominations' => $cashDenoms]
        );

        respond([
            'status' => 'success',
            'reference' => $ref,
            'client_type' => $clientType,
            'total_units' => $commit['total_units'],
            'fulfilled_now' => $commit['fulfilled_now'],
            'backordered_units' => $commit['backordered_units'],
            'total_stock_value_usd' => $commit['total_value_usd'],
            'cash_collected_usd' => $cashCollected,
            'ewallet_variance_usd' => $isEwallet ? $commit['total_value_usd'] : 0.0
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

if ($action === 'pos_verify_iotec' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'POS permission required.'], 403);
    }
    $ref = trim($input['reference'] ?? '');
    $manualConfirm = !empty($input['manual_confirm']);
    if ($ref === '') respond(['status' => 'error', 'message' => 'Payment reference is required.'], 422);

    $st = $pdo->prepare("SELECT * FROM payments WHERE reference = ? LIMIT 1");
    $st->execute([$ref]);
    $payment = $st->fetch();
    if (!$payment) respond(['status' => 'error', 'message' => 'POS payment session not found.'], 404);
    if ($payment['status'] === 'COMPLETED') {
        $meta = json_decode($payment['raw_response'] ?? '{}', true) ?: [];
        respond(['status' => 'success', 'payment_state' => 'COMPLETED', 'reference' => $ref, 'backordered_units' => (int)($meta['backordered_units'] ?? 0)]);
    }

    $meta = json_decode($payment['raw_response'] ?? '{}', true) ?: [];
    $ioCid = defined('IOTECH_CLIENT_ID') ? IOTECH_CLIENT_ID : '';
    $ioSec = defined('IOTECH_CLIENT_SECRET') ? IOTECH_CLIENT_SECRET : '';
    $ioBase = rtrim(defined('IOTECH_API_BASE') ? IOTECH_API_BASE : 'https://pay.iotec.io/api', '/');
    $isDemo = isDemoGatewayCredential($ioCid) || isDemoGatewayCredential($ioSec);

    $verified = false;
    $failed = false;

    if ($manualConfirm) {
        $verified = true;
        $meta['manual_confirmed_by'] = $user['name'];
    } elseif (!$isDemo) {
        $tokenRes = getIotecAccessToken();
        if ($tokenRes['ok']) {
            $ioResp = $meta['iotec_response'] ?? [];
            $reqId = $ioResp['id'] ?? $ioResp['requestId'] ?? null;
            $statusUrl = $reqId
                ? ($ioBase . '/collections/status/' . rawurlencode($reqId))
                : ($ioBase . '/collections/external-id/' . rawurlencode($ref));
            $ch = curl_init($statusUrl);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 12);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $tokenRes['access_token'],
                'Accept: application/json',
            ]);
            $res = curl_exec($ch);
            curl_close($ch);
            $parsed = json_decode($res ?: '{}', true);
            $meta['iotec_last_check'] = $parsed;
            $ioStatus = strtolower($parsed['status'] ?? '');
            if (in_array($ioStatus, ['success', 'succeeded', 'completed', 'successful'], true)) {
                $verified = true;
            } elseif (in_array($ioStatus, ['failed', 'rejected', 'cancelled'], true)) {
                $failed = true;
            }
        }
    }

    if ($failed) {
        $pdo->prepare("UPDATE payments SET status = 'FAILED', raw_response = ? WHERE reference = ?")
            ->execute([json_encode($meta), $ref]);
        respond(['status' => 'success', 'payment_state' => 'FAILED', 'message' => 'Client cancelled or Mobile Money prompt failed.']);
    }

    if (!$verified) {
        respond(['status' => 'success', 'payment_state' => 'PENDING', 'is_demo' => $isDemo]);
    }

    $pdo->beginTransaction();
    try {
        $commit = commitPosStockAndBackorders(
            $pdo,
            $user,
            $ref,
            'IOTEC_MOMO',
            $payment['customer_name'] ?: 'Walk-in Client',
            $payment['customer_phone'] ?: '',
            '',
            (string)($meta['notes'] ?? ''),
            is_array($meta['items'] ?? null) ? $meta['items'] : [],
            !isset($meta['allow_backorder']) || !empty($meta['allow_backorder'])
        );
        $meta['fulfilled_now'] = $commit['fulfilled_now'];
        $meta['backordered_units'] = $commit['backordered_units'];
        $meta['cleared_by'] = $user['name'];
        $delivStatus = $commit['backordered_units'] > 0 ? 'PARTIAL_BACKORDER' : 'DELIVERED';

        $pdo->prepare("UPDATE payments SET status = 'COMPLETED', delivery_status = ?, product_name = ?, raw_response = ? WHERE reference = ?")
            ->execute([$delivStatus, implode(', ', $commit['summary_names']), json_encode($meta), $ref]);
        $pdo->commit();

        logTelemetry($pdo, 'POS_IOTEC_SALE', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "POS ioTec MoMo Sale Cleared {$ref}: {$commit['total_units']} units (\${$commit['total_value_usd']} USD) from {$payment['customer_phone']}", 'SUCCESS', ['reference' => $ref, 'backordered_units' => $commit['backordered_units']]);

        respond([
            'status' => 'success',
            'payment_state' => 'COMPLETED',
            'reference' => $ref,
            'fulfilled_now' => $commit['fulfilled_now'],
            'backordered_units' => $commit['backordered_units'],
            'cash_collected_usd' => $commit['total_value_usd']
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

if ($action === 'backorders_overview' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Inventory or POS permission required.'], 403);
    }
    ensureBackordersTable($pdo);

    $products = $pdo->query("SELECT id, code, name, price, bv, stock_quantity, status FROM products ORDER BY id ASC")->fetchAll();
    $allBackorders = $pdo->query("
        SELECT b.*, COALESCE(p.stock_quantity, 0) AS current_shelf_stock
        FROM backorders b
        LEFT JOIN products p ON p.id = b.product_id
        ORDER BY CASE WHEN b.status = 'OPEN' THEN 0 ELSE 1 END, b.id DESC
        LIMIT 300
    ")->fetchAll();
    $openBackorders = array_values(array_filter($allBackorders, fn($b) => ($b['status'] ?? 'OPEN') === 'OPEN'));
    $fulfilledCount = count(array_filter($allBackorders, fn($b) => ($b['status'] ?? '') === 'FULFILLED'));
    $openUnits = array_sum(array_map(fn($b) => (int)$b['qty_pending'], $openBackorders));
    $openValUsd = array_sum(array_map(fn($b) => (int)$b['qty_pending'] * (float)$b['unit_price_usd'], $openBackorders));

    $canViewFin = canViewFinancialData($user);
    respond([
        'status' => 'success',
        'financial_restricted' => !$canViewFin,
        'products' => $products,
        'open_backorders' => $openBackorders,
        'all_backorders' => $allBackorders,
        'summary' => [
            'open_count' => count($openBackorders),
            'open_units' => $openUnits,
            'open_value_usd' => $canViewFin ? round($openValUsd, 2) : null,
            'fulfilled_count' => $fulfilledCount
        ]
    ]);
}

if ($action === 'create_backorder' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Inventory or POS permission required to register backorders.'], 403);
    }
    ensureBackordersTable($pdo);

    $customerName = trim($input['customer_name'] ?? '');
    $customerPhone = trim($input['customer_phone'] ?? '');
    $customerNlid = trim($input['customer_norland_id'] ?? '');
    $clientType = strtoupper(trim($input['client_type'] ?? 'PAID_CASH')) ?: 'PAID_CASH';
    $paymentRef = trim($input['payment_reference'] ?? '');
    $notes = trim($input['notes'] ?? '');
    $items = is_array($input['items'] ?? null) ? $input['items'] : [];
    if (empty($items) && !empty($input['product_id'])) {
        $items = [['product_id' => (int)$input['product_id'], 'quantity' => max(1, (int)($input['quantity'] ?? 1))]];
    }

    if ($customerName === '') {
        respond(['status' => 'error', 'message' => 'Client Full Name is required.'], 422);
    }
    if (empty($items)) {
        respond(['status' => 'error', 'message' => 'Add at least one product to the backorder.'], 422);
    }

    $pdo->beginTransaction();
    try {
        $pStmt = $pdo->prepare("SELECT id, code, name, price FROM products WHERE id = ? LIMIT 1");
        $insBo = $pdo->prepare("
            INSERT INTO backorders (reference, payment_reference, customer_name, customer_phone, customer_norland_id, product_id, product_code, product_name, qty_ordered, qty_fulfilled, qty_pending, unit_price_usd, client_type, status, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, 'OPEN', ?, ?)
        ");
        $baseRef = 'BO-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
        $created = [];
        $totalUnits = 0;

        foreach ($items as $idx => $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = max(1, (int)($it['quantity'] ?? 1));
            $pStmt->execute([$pid]);
            $prod = $pStmt->fetch();
            if (!$prod) throw new Exception("Selected product #{$pid} not found.");

            $boRef = count($items) > 1 ? ($baseRef . '-' . ($idx + 1)) : $baseRef;
            $insBo->execute([
                $boRef,
                $paymentRef !== '' ? $paymentRef : null,
                $customerName,
                $customerPhone,
                $customerNlid,
                $prod['id'],
                $prod['code'],
                $prod['name'],
                $qty,
                $qty,
                (float)$prod['price'],
                $clientType,
                $notes,
                $user['name']
            ]);
            $created[] = ['reference' => $boRef, 'product_code' => $prod['code'], 'product_name' => $prod['name'], 'quantity' => $qty];
            $totalUnits += $qty;
        }
        $pdo->commit();

        $summaryTxt = implode(', ', array_map(fn($c) => "{$c['quantity']}x {$c['product_name']}", $created));
        logTelemetry($pdo, 'BACKORDER_REGISTERED', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Registered Backorder {$baseRef} for {$customerName}: {$summaryTxt}", 'WARNING', ['base_ref' => $baseRef, 'items' => $created, 'client_type' => $clientType]);

        respond([
            'status' => 'success',
            'reference' => $baseRef,
            'total_units' => $totalUnits,
            'items' => $created,
            'message' => "Backorder {$baseRef} registered ({$totalUnits} unit(s) for {$customerName})."
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

if ($action === 'fulfill_backorder' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || (!hasStaffPermission($user, 'inventory') && !hasStaffPermission($user, 'orders'))) {
        respond(['status' => 'error', 'message' => 'Inventory or POS permission required to fulfill backorders.'], 403);
    }
    ensureBackordersTable($pdo);
    $boId = (int)($input['backorder_id'] ?? 0);
    if ($boId <= 0) respond(['status' => 'error', 'message' => 'Backorder ID required.'], 422);

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM backorders WHERE id = ? LIMIT 1");
        $st->execute([$boId]);
        $bo = $st->fetch();
        if (!$bo) throw new Exception('Backorder not found.');
        if ($bo['status'] !== 'OPEN' || (int)$bo['qty_pending'] <= 0) {
            throw new Exception('This backorder is already fulfilled.');
        }

        $pSt = $pdo->prepare("SELECT id, code, name, stock_quantity, reorder_threshold, units_sold FROM products WHERE id = ? LIMIT 1");
        $pSt->execute([$bo['product_id']]);
        $prod = $pSt->fetch();
        if (!$prod) throw new Exception('Product not found in catalog.');

        $curStock = (int)$prod['stock_quantity'];
        if ($curStock <= 0) {
            throw new Exception("Cannot fulfill backorder yet: {$prod['name']} has 0 units on shelf. Restock first.");
        }

        $reqQty = isset($input['quantity']) && (int)$input['quantity'] > 0 ? (int)$input['quantity'] : (int)$bo['qty_pending'];
        $fulfillQty = min($curStock, (int)$bo['qty_pending'], $reqQty);

        $newStock = $curStock - $fulfillQty;
        $newSold = (int)$prod['units_sold'] + $fulfillQty;
        $reorder = (int)$prod['reorder_threshold'];
        $newProdStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');

        $pdo->prepare("UPDATE products SET stock_quantity = ?, units_sold = ?, status = ? WHERE id = ?")
            ->execute([$newStock, $newSold, $newProdStatus, $prod['id']]);

        $newFulfilled = (int)$bo['qty_fulfilled'] + $fulfillQty;
        $newPending = max(0, (int)$bo['qty_pending'] - $fulfillQty);
        $newBoStatus = $newPending === 0 ? 'FULFILLED' : 'OPEN';

        $pdo->prepare("UPDATE backorders SET qty_fulfilled = ?, qty_pending = ?, status = ?, fulfilled_by = ?, fulfilled_at = ? WHERE id = ?")
            ->execute([$newFulfilled, $newPending, $newBoStatus, $user['name'], date('Y-m-d H:i:s'), $boId]);

        $pdo->prepare("
            INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json)
            VALUES ('STOCK_OUT', ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)
        ")->execute([
            $prod['id'],
            $prod['code'],
            $prod['name'],
            $fulfillQty,
            $bo['reference'],
            $fulfillQty,
            $fulfillQty,
            $user['name'] . ' (Backorder Release)',
            json_encode([
                'notes' => "Fulfilled {$fulfillQty}x backordered {$prod['name']} for {$bo['customer_name']} (Ref {$bo['reference']})",
                'previous_stock' => $curStock,
                'new_stock' => $newStock,
                'remaining_backorder' => $newPending
            ])
        ]);

        $pdo->commit();
        logTelemetry($pdo, 'BACKORDER_FULFILLED', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Fulfilled {$fulfillQty}x {$prod['name']} for {$bo['customer_name']} ({$bo['reference']}) • Remaining owed: {$newPending}", 'SUCCESS', ['backorder_id' => $boId, 'fulfilled_qty' => $fulfillQty, 'remaining_pending' => $newPending]);

        respond([
            'status' => 'success',
            'fulfilled_qty' => $fulfillQty,
            'remaining_pending' => $newPending,
            'backorder_status' => $newBoStatus,
            'message' => $newPending === 0
                ? "Backorder {$bo['reference']} fully fulfilled ({$fulfillQty}x {$prod['name']} released)!"
                : "Released {$fulfillQty}x {$prod['name']} ({$newPending} still pending on backorder)."
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 422);
    }
}

// ================= EMAIL CAMPAIGNS, REGISTERED EMAILS & 7:00 AM EAT DAILY REPORT =================

function ensureAppSettingsTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_settings (
            setting_key VARCHAR(80) PRIMARY KEY,
            setting_value TEXT DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

function getAppSetting(PDO $pdo, string $key, string $default = ''): string {
    ensureAppSettingsTable($pdo);
    $st = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1");
    $st->execute([$key]);
    $val = $st->fetchColumn();
    return ($val !== false && $val !== null) ? (string)$val : $default;
}

function setAppSetting(PDO $pdo, string $key, string $value): void {
    ensureAppSettingsTable($pdo);
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $st = $pdo->prepare("INSERT OR REPLACE INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)");
        $st->execute([$key, $value]);
    } else {
        $st = $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP");
        $st->execute([$key, $value]);
    }
}

function getSuperadminReportEmail(PDO $pdo): string {
    $override = trim(getAppSetting($pdo, 'superadmin_report_email', ''));
    if ($override !== '' && filter_var($override, FILTER_VALIDATE_EMAIL)) {
        return $override;
    }
    $st = $pdo->query("SELECT email FROM distributors WHERE LOWER(role) = 'superadmin' OR norland_id = 'NL-778201' ORDER BY id ASC LIMIT 1");
    $email = trim((string)($st ? $st->fetchColumn() : ''));
    return $email !== '' ? $email : 'edson@norland.com';
}

function buildAndSendDailyEatReport(PDO $pdo, bool $force = false): array {
    $eatTz = new DateTimeZone('Africa/Nairobi');
    $nowEat = new DateTimeImmutable('now', $eatTz);
    $eatToday = $nowEat->format('Y-m-d');
    $eatYesterday = $nowEat->modify('-1 day')->format('Y-m-d');
    $eatTime = $nowEat->format('H:i');

    $lastSent = getAppSetting($pdo, 'last_eat_report_date', '');
    if (!$force) {
        if ($eatTime < '07:00') {
            return ['status' => 'skipped', 'reason' => "Before 07:00 EAT (current EAT: {$eatTime})"];
        }
        if ($lastSent === $eatToday) {
            return ['status' => 'skipped', 'reason' => "Already sent for {$eatToday}"];
        }
    }

    $superEmail = getSuperadminReportEmail($pdo);
    $fxRate = defined('UGX_TO_USD_RATE') && UGX_TO_USD_RATE >= 4300 ? (float)UGX_TO_USD_RATE : 4350.0;

    $stOrders = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_usd), 0) AS sum_usd FROM product_orders WHERE LOWER(payment_status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
    $stOrders->execute([$eatYesterday]);
    $ordRow = $stOrders->fetch() ?: ['cnt' => 0, 'sum_usd' => 0];
    $yestOrdersCount = (int)$ordRow['cnt'];
    $yestSalesUsd = round((float)$ordRow['sum_usd'], 2);
    $yestSalesUgx = (int)round($yestSalesUsd * $fxRate);

    $stSignups = $pdo->prepare("SELECT COUNT(*) FROM distributors WHERE SUBSTR(created_at, 1, 10) = ?");
    $stSignups->execute([$eatYesterday]);
    $yestSignups = (int)$stSignups->fetchColumn();

    $stIn = $pdo->prepare("SELECT COALESCE(SUM(ABS(quantity_change)), 0) FROM inventory_transactions WHERE quantity_change > 0 AND SUBSTR(created_at, 1, 10) = ?");
    $stIn->execute([$eatYesterday]);
    $yestStockIn = (int)$stIn->fetchColumn();

    $stOut = $pdo->prepare("SELECT COALESCE(SUM(ABS(quantity_change)), 0) FROM inventory_transactions WHERE quantity_change < 0 AND SUBSTR(created_at, 1, 10) = ?");
    $stOut->execute([$eatYesterday]);
    $yestStockOut = (int)$stOut->fetchColumn();

    $activeProds = $pdo->query("SELECT code, name, stock_quantity, reorder_threshold, price, status FROM products WHERE LOWER(COALESCE(status, 'In Stock')) NOT IN ('inactive', 'disabled', 'off')")->fetchAll();
    $totalUnits = 0;
    $totalValuationUsd = 0.0;
    $lowStockList = [];
    foreach ($activeProds as $p) {
        $q = (int)$p['stock_quantity'];
        $t = (int)($p['reorder_threshold'] ?: 15);
        $totalUnits += $q;
        $totalValuationUsd += ($q * (float)$p['price']);
        if ($q <= $t) {
            $lowStockList[] = "{$p['name']} ({$p['code']}): {$q} left";
        }
    }
    $lowRowsHtml = empty($lowStockList)
        ? '<li>All active products are above reorder thresholds.</li>'
        : implode('', array_map(fn($x) => '<li>' . htmlspecialchars($x) . '</li>', array_slice($lowStockList, 0, 10)));

    $subject = "Norland Daily 7:00 AM EAT Executive Report — {$eatYesterday} Sales & Closing Stock";
    $html = "
      <div style='font-family:Arial,sans-serif;max-width:640px;margin:0 auto;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden'>
        <div style='background:#0f172a;color:#fff;padding:20px 24px'>
          <p style='margin:0;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;color:#fbbf24'>Edson Prucka • Norland Global</p>
          <h2 style='margin:6px 0 0;font-size:20px'>Daily 7:00 AM EAT Operations Report</h2>
          <p style='margin:4px 0 0;font-size:12px;color:#cbd5e1'>Report Date: {$eatToday} (EAT) • Covering Yesterday: {$eatYesterday}</p>
        </div>
        <div style='padding:22px 24px;color:#1e293b;font-size:13px;line-height:1.6'>
          <h3 style='margin:0 0 10px;font-size:14px;color:#0f172a;text-transform:uppercase'>Yesterday's Performance ({$eatYesterday})</h3>
          <table style='width:100%;border-collapse:collapse;margin-bottom:18px'>
            <tr><td style='padding:8px;border:1px solid #e2e8f0;background:#f8fafc'><strong>Completed Sales</strong></td><td style='padding:8px;border:1px solid #e2e8f0'>{$yestOrdersCount} orders • <strong>\$" . number_format($yestSalesUsd, 2) . "</strong> (UGX " . number_format($yestSalesUgx) . ")</td></tr>
            <tr><td style='padding:8px;border:1px solid #e2e8f0;background:#f8fafc'><strong>New Signups</strong></td><td style='padding:8px;border:1px solid #e2e8f0'>{$yestSignups} distributor(s)</td></tr>
            <tr><td style='padding:8px;border:1px solid #e2e8f0;background:#f8fafc'><strong>Stock Movement</strong></td><td style='padding:8px;border:1px solid #e2e8f0'>+{$yestStockIn} units In / -{$yestStockOut} units Out</td></tr>
          </table>
          <h3 style='margin:0 0 10px;font-size:14px;color:#0f172a;text-transform:uppercase'>Close-of-Business Stock State</h3>
          <p style='margin:0 0 8px'>Total Active Inventory: <strong>" . number_format($totalUnits) . " units</strong> • Catalog Valuation: <strong>\$" . number_format($totalValuationUsd, 2) . "</strong></p>
          <p style='margin:8px 0 4px;font-weight:bold;color:#b45309'>Low Stock Alerts (" . count($lowStockList) . "):</p>
          <ul style='margin:0;padding-left:18px'>{$lowRowsHtml}</ul>
        </div>
      </div>
    ";

    $res = sendResendEmail($superEmail, $subject, $html);
    if (!empty($res['sent'])) {
        setAppSetting($pdo, 'last_eat_report_date', $eatToday);
        setAppSetting($pdo, 'last_eat_report_status', "Sent to {$superEmail} at {$nowEat->format('Y-m-d H:i:s')} EAT");
        logTelemetry($pdo, 'DAILY_EAT_REPORT', 'Automated Scheduler', 'NL-778201', 'EAT-07:00', "Sent 7:00 AM EAT daily report for {$eatYesterday} to {$superEmail}", 'SUCCESS', ['eat_date' => $eatToday, 'sales_usd' => $yestSalesUsd, 'closing_units' => $totalUnits]);
    } else {
        setAppSetting($pdo, 'last_eat_report_status', "Pending/Failed ({$nowEat->format('Y-m-d H:i')} EAT): " . ($res['reason'] ?? 'Unknown'));
    }

    return [
        'status' => !empty($res['sent']) ? 'sent' : 'failed',
        'recipient' => $superEmail,
        'eat_now' => $nowEat->format('Y-m-d H:i:s') . ' EAT',
        'yesterday' => $eatYesterday,
        'sales_usd' => $yestSalesUsd,
        'closing_units' => $totalUnits,
        'resend' => $res
    ];
}

function maybeRunDailyEatReport(PDO $pdo): void {
    try {
        buildAndSendDailyEatReport($pdo, false);
    } catch (Throwable $e) {}
}

if ($action === 'registered_emails' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !in_array(strtolower($user['role'] ?? ''), ['superadmin', 'admin', 'manager', 'event_manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin permission required.'], 403);
    }
    $rows = $pdo->query("SELECT id, norland_id, name, email, role, country, cluster_category, status, created_at FROM distributors WHERE email IS NOT NULL AND TRIM(email) != '' ORDER BY id DESC")->fetchAll();
    $masterclasses = $pdo->query("SELECT id, title, category, target_cluster, duration, video_type FROM videos ORDER BY id DESC LIMIT 50")->fetchAll();
    $blogs = $pdo->query("SELECT id, title, category, date_str, read_time, excerpt, author FROM blog_posts WHERE COALESCE(is_published, 1) = 1 ORDER BY id DESC LIMIT 50")->fetchAll();
    $storeProducts = $pdo->query("SELECT id, code, name, category, price, bv, stock_quantity, status FROM products WHERE LOWER(COALESCE(status, 'In Stock')) NOT IN ('inactive', 'disabled', 'off') ORDER BY is_featured DESC, stock_quantity DESC, id ASC LIMIT 24")->fetchAll();
    $eatNow = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d H:i:s') . ' EAT';
    $resendKey = defined('RESEND_API_KEY') ? trim(RESEND_API_KEY) : '';
    respond([
        'status' => 'success',
        'emails' => $rows,
        'masterclasses' => $masterclasses,
        'blogs' => $blogs,
        'store_products' => $storeProducts,
        'superadmin_email' => getSuperadminReportEmail($pdo),
        'last_eat_report_date' => getAppSetting($pdo, 'last_eat_report_date', 'Not sent yet'),
        'last_eat_report_status' => getAppSetting($pdo, 'last_eat_report_status', 'Scheduled for 07:00 EAT daily'),
        'eat_now' => $eatNow,
        'resend_configured' => ($resendKey !== '' && !isDemoGatewayCredential($resendKey))
    ]);
}

if ($action === 'update_superadmin_email' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || strtolower($user['role'] ?? '') !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin permission required.'], 403);
    }
    $newEmail = trim($input['email'] ?? '');
    if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
        respond(['status' => 'error', 'message' => 'Please enter a valid email address.'], 422);
    }
    $pdo->prepare("UPDATE distributors SET email = ? WHERE id = ? OR norland_id = 'NL-778201'")->execute([$newEmail, (int)$user['id']]);
    setAppSetting($pdo, 'superadmin_report_email', $newEmail);
    logTelemetry($pdo, 'ADMIN_CONFIG', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Updated Super Admin & 7:00 AM EAT report email to {$newEmail}", 'SUCCESS', ['email' => $newEmail]);
    respond(['status' => 'success', 'email' => $newEmail, 'message' => "Super Admin & daily report email updated to {$newEmail}."]);
}

if ($action === 'send_email_campaign' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || !in_array(strtolower($user['role'] ?? ''), ['superadmin', 'admin', 'manager', 'event_manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin permission required.'], 403);
    }
    $campaignType = trim($input['campaign_type'] ?? 'announcement');
    $subject = trim($input['subject'] ?? '');
    $bodyHtml = trim($input['body_html'] ?? '');
    $scope = trim($input['recipient_scope'] ?? 'all');
    $customRaw = trim($input['custom_emails'] ?? '');
    $targetCluster = trim($input['target_cluster'] ?? 'ALL');
    $masterclassTitle = trim($input['masterclass_title'] ?? '');
    $blogId = (int)($input['blog_id'] ?? 0);
    $includeStoreReminder = !empty($input['include_store_reminder']);

    $dispatch = broadcastImmediateResendEmail($pdo, $campaignType, $subject, $bodyHtml, $scope, $customRaw, $targetCluster, $masterclassTitle, $includeStoreReminder, $blogId);
    $sentCount = (int)($dispatch['sent_count'] ?? 0);
    $totalTargeted = (int)($dispatch['total_targeted'] ?? 0);
    $failures = $dispatch['failures'] ?? [];

    if ($totalTargeted === 0) {
        respond(['status' => 'error', 'message' => 'No valid recipient email addresses found.'], 422);
    }

    logTelemetry($pdo, 'EMAIL_CAMPAIGN', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Sent '{$campaignType}' email campaign \"{$subject}\" ({$sentCount}/{$totalTargeted} delivered)", $sentCount > 0 ? 'SUCCESS' : 'WARNING', ['type' => $campaignType, 'sent' => $sentCount, 'total' => $totalTargeted]);

    respond([
        'status' => 'success',
        'total_targeted' => $totalTargeted,
        'sent_count' => $sentCount,
        'failed_count' => count($failures),
        'failures' => $failures,
        'message' => $sentCount > 0
            ? "Delivered {$sentCount} of {$totalTargeted} email(s) immediately via Resend."
            : ("0 emails sent: " . ($failures[0]['reason'] ?? 'Configure RESEND_API_KEY in .env'))
    ]);
}

if ($action === 'run_daily_eat_report' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!$user || strtolower($user['role'] ?? '') !== 'superadmin') {
        respond(['status' => 'error', 'message' => 'Super Admin permission required.'], 403);
    }
    $result = buildAndSendDailyEatReport($pdo, true);
    respond($result);
}

// ================= SUPER ADMIN PAYROLL MODULE (UGANDA URA PAYE / NSSF + STYLED XLSX EXPORT) =================

function ensurePayrollTables(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $autoInc = ($driver === 'sqlite') ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payroll_profiles (
            id {$autoInc},
            norland_id VARCHAR(32) NOT NULL UNIQUE,
            staff_name VARCHAR(120) NOT NULL,
            role VARCHAR(32) NOT NULL,
            country_code VARCHAR(8) NOT NULL DEFAULT 'UG',
            currency_code VARCHAR(8) NOT NULL DEFAULT 'UGX',
            pay_type VARCHAR(24) NOT NULL DEFAULT 'salaried',
            base_salary DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            non_taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            apply_paye INT NOT NULL DEFAULT 1,
            apply_nssf INT NOT NULL DEFAULT 1,
            apply_lst INT NOT NULL DEFAULT 0,
            bank_name VARCHAR(120) DEFAULT '',
            bank_account VARCHAR(80) DEFAULT '',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payroll_adjustments (
            id {$autoInc},
            norland_id VARCHAR(32) NOT NULL,
            staff_name VARCHAR(120) NOT NULL,
            period_label VARCHAR(16) NOT NULL,
            commissions DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            absenteeism DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            attendance_irregularities DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            early_checkout DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            lateness DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            task_penalties DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            other_post_tax DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            notes TEXT DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(norland_id, period_label)
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payroll_runs (
            id {$autoInc},
            run_code VARCHAR(40) NOT NULL UNIQUE,
            period_label VARCHAR(40) NOT NULL,
            country_code VARCHAR(8) NOT NULL DEFAULT 'UG',
            currency_code VARCHAR(8) NOT NULL DEFAULT 'UGX',
            status VARCHAR(24) NOT NULL DEFAULT 'FINALIZED',
            total_gross DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            total_paye DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            total_nssf DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            total_deductions DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            total_advances DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            total_net DECIMAL(16,2) NOT NULL DEFAULT 0.00,
            created_by VARCHAR(120) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS payroll_run_items (
            id {$autoInc},
            run_id INT NOT NULL,
            norland_id VARCHAR(32) NOT NULL,
            staff_name VARCHAR(120) NOT NULL,
            role VARCHAR(32) NOT NULL,
            base_salary DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            non_taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            bonuses DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            earnings_adjustments DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            taxable_income DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            gross_pay DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            nssf_employee DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            nssf_employer DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            lst_deduction DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            paye_tax DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            other_deductions DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            advance_deduction DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            net_pay DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            shift_hours DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            attendance_days INT NOT NULL DEFAULT 0,
            off_days_sundays INT NOT NULL DEFAULT 4,
            details_json TEXT DEFAULT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'APPROVED'
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS salary_advances (
            id {$autoInc},
            reference VARCHAR(40) NOT NULL UNIQUE,
            norland_id VARCHAR(32) NOT NULL,
            staff_name VARCHAR(120) NOT NULL,
            role VARCHAR(32) NOT NULL,
            currency_code VARCHAR(8) NOT NULL DEFAULT 'UGX',
            amount_advanced DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            repayment_months INT NOT NULL DEFAULT 1,
            monthly_installment DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            amount_recovered DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            balance_remaining DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            start_period VARCHAR(16) NOT NULL,
            last_deducted_period VARCHAR(16) DEFAULT NULL,
            disbursement_method VARCHAR(40) NOT NULL DEFAULT 'Cash',
            reason TEXT DEFAULT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'ACTIVE',
            approved_by VARCHAR(120) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    $migrations = [
        "ALTER TABLE payroll_profiles ADD COLUMN apply_lst INT NOT NULL DEFAULT 0",
        "ALTER TABLE payroll_runs ADD COLUMN total_advances DECIMAL(16,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN advance_deduction DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN non_taxable_allowances DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN earnings_adjustments DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN taxable_income DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN lst_deduction DECIMAL(14,2) NOT NULL DEFAULT 0.00",
        "ALTER TABLE payroll_run_items ADD COLUMN attendance_days INT NOT NULL DEFAULT 0",
        "ALTER TABLE payroll_run_items ADD COLUMN off_days_sundays INT NOT NULL DEFAULT 4",
        "ALTER TABLE payroll_run_items ADD COLUMN details_json TEXT DEFAULT NULL"
    ];
    foreach ($migrations as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) {}
    }
    try {
        $pdo->exec("UPDATE payroll_profiles SET country_code = 'UG', currency_code = 'UGX' WHERE country_code != 'UG' OR currency_code != 'UGX'");
    } catch (Throwable $e) {}
}

function calculateUgandaLstInstallment(float $monthlyEmoluments): float {
    // Uganda Local Governments (Amendment) Act — Fifth Schedule (Annual LST recovered in 4 equal installments)
    if ($monthlyEmoluments <= 100000.0) return 0.0;
    if ($monthlyEmoluments <= 200000.0) return 1250.0;
    if ($monthlyEmoluments <= 300000.0) return 2500.0;
    if ($monthlyEmoluments <= 400000.0) return 5000.0;
    if ($monthlyEmoluments <= 500000.0) return 7500.0;
    if ($monthlyEmoluments <= 600000.0) return 10000.0;
    if ($monthlyEmoluments <= 750000.0) return 15000.0;
    if ($monthlyEmoluments <= 1000000.0) return 18750.0;
    return 25000.0;
}

function countSundaysInPeriod(string $periodYm): int {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $periodYm, $m)) {
        $periodYm = date('Y-m');
        preg_match('/^(\d{4})-(\d{2})$/', $periodYm, $m);
    }
    $year = (int)$m[1];
    $month = (int)$m[2];
    $daysInMonth = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
    $sundays = 0;
    for ($d = 1; $d <= $daysInMonth; $d++) {
        if ((int)date('w', mktime(0, 0, 0, $month, $d, $year)) === 0) {
            $sundays++;
        }
    }
    return $sundays;
}

function calculateStatutoryPayroll(
    float $baseSalary,
    float $taxableAllow,
    float $nonTaxableAllow,
    float $commissions,
    float $otherPostTaxDed,
    string $countryCode = 'UG',
    bool $applyPaye = true,
    bool $applyNssf = true,
    float $earningsAdjustmentsNegative = 0.0,
    bool $applyLst = false
): array {
    // Strictly Uganda (UGX) statutory laws:
    // 1. Income Tax Act Cap 340 (URA Resident Monthly PAYE Bands; employee 5% NSSF is NOT pre-tax deductible; LST is allowable pre-tax under s.22(1)(ca))
    // 2. NSSF Act Cap 222 (5% Employee contribution, 10% Employer contribution)
    $base = max(0.0, $baseSalary);
    $taxAllow = max(0.0, $taxableAllow);
    $nonTaxAllow = max(0.0, $nonTaxableAllow);
    $comm = max(0.0, $commissions);
    $adjNeg = min(0.0, $earningsAdjustmentsNegative); // 0 or negative

    $grossEarnings = round($base + $taxAllow + $nonTaxAllow + $comm, 2);
    $chargeableBeforeLst = max(0.0, $base + $taxAllow + $comm + $adjNeg);

    // Pre-tax deduction: Uganda Local Service Tax (when enabled for the installment period)
    $lstDed = $applyLst ? calculateUgandaLstInstallment($chargeableBeforeLst) : 0.0;
    $preTaxTotal = round($lstDed, 2);

    // URA Chargeable / Taxable Income (Note: Employee 5% NSSF does NOT reduce Taxable Income in Uganda)
    $taxableIncome = round(max(0.0, $chargeableBeforeLst - $preTaxTotal), 2);

    // URA Monthly PAYE Bands (Resident Individuals, UGX)
    $paye = 0.0;
    if ($applyPaye && $taxableIncome > 235000.0) {
        if ($taxableIncome <= 335000.0) {
            $paye = ($taxableIncome - 235000.0) * 0.10;
        } elseif ($taxableIncome <= 410000.0) {
            $paye = 10000.0 + ($taxableIncome - 335000.0) * 0.20;
        } else {
            $paye = 25000.0 + ($taxableIncome - 410000.0) * 0.30;
            if ($taxableIncome > 10000000.0) {
                $paye += ($taxableIncome - 10000000.0) * 0.10;
            }
        }
        $paye = round($paye, 2);
    }

    // Uganda NSSF (5% Employee, 10% Employer on gross cash wages adjusted for unpaid absence/penalties)
    $nssfWages = max(0.0, $chargeableBeforeLst);
    $nssfEmp = 0.0;
    $nssfEmpr = 0.0;
    if ($applyNssf && $nssfWages > 0.0) {
        $nssfEmp = round($nssfWages * 0.05, 2);
        $nssfEmpr = round($nssfWages * 0.10, 2);
    }

    $otherDed = round(max(0.0, $otherPostTaxDed), 2);
    $postTaxTotal = round($nssfEmp + $otherDed, 2);
    $employeeDeductions = round($preTaxTotal + $postTaxTotal, 2); // LST + NSSF 5% + Other
    $totalDeductionsBeforeAdvance = round($employeeDeductions + abs($adjNeg) + $paye, 2);
    $netBeforeAdvance = round(max(0.0, $grossEarnings - $totalDeductionsBeforeAdvance), 2);

    return [
        'gross_pay' => $grossEarnings,
        'earnings_adjustments' => round($adjNeg, 2),
        'lst_deduction' => $lstDed,
        'pre_tax_deductions' => $preTaxTotal,
        'taxable_income' => $taxableIncome,
        'nssf_employee' => $nssfEmp,
        'nssf_employer' => $nssfEmpr,
        'paye_tax' => $paye,
        'other_deductions' => $otherDed,
        'post_tax_deductions' => $postTaxTotal,
        'employee_deductions' => $employeeDeductions,
        'total_deductions' => $totalDeductionsBeforeAdvance,
        'net_pay' => $netBeforeAdvance
    ];
}

if ($action === 'payroll_dashboard' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required for Payroll.'], 403);
    }
    ensurePayrollTables($pdo);
    ensureStaffShiftsTable($pdo);

    $staffRows = $pdo->query("SELECT norland_id, name, role, email, phone, country, created_at FROM distributors WHERE LOWER(role) != 'distributor' ORDER BY id ASC")->fetchAll();
    $profiles = $pdo->query("SELECT * FROM payroll_profiles ORDER BY id ASC")->fetchAll();
    $runs = $pdo->query("SELECT * FROM payroll_runs ORDER BY id DESC LIMIT 24")->fetchAll();

    $runId = isset($_GET['run_id']) && (int)$_GET['run_id'] > 0 ? (int)$_GET['run_id'] : (!empty($runs) ? (int)$runs[0]['id'] : 0);
    $activeRun = null;
    foreach ($runs as $r) {
        if ((int)$r['id'] === $runId) { $activeRun = $r; break; }
    }
    $periodFilter = trim($_GET['period'] ?? ($activeRun['period_label'] ?? date('Y-m')));

    $runItems = [];
    if ($runId > 0) {
        $st = $pdo->prepare("SELECT * FROM payroll_run_items WHERE run_id = ? ORDER BY id ASC");
        $st->execute([$runId]);
        $runItems = $st->fetchAll();
    }
    $adjustments = $pdo->query("SELECT * FROM payroll_adjustments ORDER BY period_label DESC, id DESC LIMIT 100")->fetchAll();
    $shifts = $pdo->query("SELECT * FROM staff_shifts ORDER BY id DESC LIMIT 40")->fetchAll();
    $advances = $pdo->query("SELECT * FROM salary_advances ORDER BY id DESC LIMIT 60")->fetchAll();
    $outstandingAdv = (float)$pdo->query("SELECT COALESCE(SUM(balance_remaining), 0) FROM salary_advances WHERE status IN ('ACTIVE', 'PARTIAL')")->fetchColumn();

    respond([
        'status' => 'success',
        'country_code' => 'UG',
        'currency_code' => 'UGX',
        'period_filter' => $periodFilter,
        'staff_members' => $staffRows,
        'profiles' => $profiles,
        'adjustments' => $adjustments,
        'runs' => $runs,
        'active_run_id' => $runId,
        'run_items' => $runItems,
        'shifts' => $shifts,
        'advances' => $advances,
        'outstanding_advances_total' => round($outstandingAdv, 2)
    ]);
}

if ($action === 'save_payroll_profile' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required.'], 403);
    }
    ensurePayrollTables($pdo);

    $nlId = trim($input['norland_id'] ?? '');
    if ($nlId === '') respond(['status' => 'error', 'message' => 'Select a staff member.'], 422);

    $stU = $pdo->prepare("SELECT norland_id, name, role FROM distributors WHERE norland_id = ? LIMIT 1");
    $stU->execute([$nlId]);
    $staff = $stU->fetch();
    if (!$staff) respond(['status' => 'error', 'message' => 'Staff member not found.'], 404);

    // Locked to Uganda (UGX)
    $cc = 'UG';
    $curr = 'UGX';
    $baseSalary = max(0.0, (float)($input['base_salary'] ?? 0));
    $taxAllow = max(0.0, (float)($input['taxable_allowances'] ?? 0));
    $nonTaxAllow = max(0.0, (float)($input['non_taxable_allowances'] ?? 0));
    $applyPaye = !isset($input['apply_paye']) || !empty($input['apply_paye']) ? 1 : 0;
    $applyNssf = !isset($input['apply_nssf']) || !empty($input['apply_nssf']) ? 1 : 0;
    $applyLst = !empty($input['apply_lst']) ? 1 : 0;
    $bankName = trim($input['bank_name'] ?? '');
    $bankAcc = trim($input['bank_account'] ?? '');

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->prepare("INSERT OR REPLACE INTO payroll_profiles (norland_id, staff_name, role, country_code, currency_code, pay_type, base_salary, taxable_allowances, non_taxable_allowances, apply_paye, apply_nssf, apply_lst, bank_name, bank_account, updated_at) VALUES (?, ?, ?, ?, ?, 'salaried', ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)")
            ->execute([$staff['norland_id'], $staff['name'], $staff['role'], $cc, $curr, $baseSalary, $taxAllow, $nonTaxAllow, $applyPaye, $applyNssf, $applyLst, $bankName, $bankAcc]);
    } else {
        $pdo->prepare("INSERT INTO payroll_profiles (norland_id, staff_name, role, country_code, currency_code, pay_type, base_salary, taxable_allowances, non_taxable_allowances, apply_paye, apply_nssf, apply_lst, bank_name, bank_account, updated_at) VALUES (?, ?, ?, ?, ?, 'salaried', ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE staff_name=VALUES(staff_name), role=VALUES(role), country_code='UG', currency_code='UGX', base_salary=VALUES(base_salary), taxable_allowances=VALUES(taxable_allowances), non_taxable_allowances=VALUES(non_taxable_allowances), apply_paye=VALUES(apply_paye), apply_nssf=VALUES(apply_nssf), apply_lst=VALUES(apply_lst), bank_name=VALUES(bank_name), bank_account=VALUES(bank_account), updated_at=CURRENT_TIMESTAMP")
            ->execute([$staff['norland_id'], $staff['name'], $staff['role'], $cc, $curr, $baseSalary, $taxAllow, $nonTaxAllow, $applyPaye, $applyNssf, $applyLst, $bankName, $bankAcc]);
    }

    logTelemetry($pdo, 'PAYROLL_PROFILE', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Saved Uganda payroll profile for {$staff['name']} (UGX " . number_format($baseSalary, 2) . ")", 'SUCCESS', ['norland_id' => $nlId, 'base_salary' => $baseSalary, 'currency' => 'UGX', 'apply_paye' => $applyPaye, 'apply_nssf' => $applyNssf, 'apply_lst' => $applyLst]);
    respond(['status' => 'success', 'message' => "Uganda (UGX) payroll profile saved for {$staff['name']}."]);
}

if ($action === 'save_payroll_adjustment' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required.'], 403);
    }
    ensurePayrollTables($pdo);

    $nlId = trim($input['norland_id'] ?? '');
    $period = trim($input['period_label'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) $period = date('Y-m');
    if ($nlId === '') respond(['status' => 'error', 'message' => 'Select a staff member.'], 422);

    $stU = $pdo->prepare("SELECT norland_id, name FROM distributors WHERE norland_id = ? LIMIT 1");
    $stU->execute([$nlId]);
    $staff = $stU->fetch();
    if (!$staff) respond(['status' => 'error', 'message' => 'Staff member not found.'], 404);

    $commissions = round(max(0.0, (float)($input['commissions'] ?? 0)), 2);
    $absenteeism = round(max(0.0, (float)($input['absenteeism'] ?? 0)), 2);
    $irreg = round(max(0.0, (float)($input['attendance_irregularities'] ?? 0)), 2);
    $earlyOut = round(max(0.0, (float)($input['early_checkout'] ?? 0)), 2);
    $lateness = round(max(0.0, (float)($input['lateness'] ?? 0)), 2);
    $penalties = round(max(0.0, (float)($input['task_penalties'] ?? 0)), 2);
    $otherPost = round(max(0.0, (float)($input['other_post_tax'] ?? 0)), 2);
    $notes = trim($input['notes'] ?? '');

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->prepare("INSERT OR REPLACE INTO payroll_adjustments (norland_id, staff_name, period_label, commissions, absenteeism, attendance_irregularities, early_checkout, lateness, task_penalties, other_post_tax, notes, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)")
            ->execute([$staff['norland_id'], $staff['name'], $period, $commissions, $absenteeism, $irreg, $earlyOut, $lateness, $penalties, $otherPost, $notes]);
    } else {
        $pdo->prepare("INSERT INTO payroll_adjustments (norland_id, staff_name, period_label, commissions, absenteeism, attendance_irregularities, early_checkout, lateness, task_penalties, other_post_tax, notes, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE staff_name=VALUES(staff_name), commissions=VALUES(commissions), absenteeism=VALUES(absenteeism), attendance_irregularities=VALUES(attendance_irregularities), early_checkout=VALUES(early_checkout), lateness=VALUES(lateness), task_penalties=VALUES(task_penalties), other_post_tax=VALUES(other_post_tax), notes=VALUES(notes), updated_at=CURRENT_TIMESTAMP")
            ->execute([$staff['norland_id'], $staff['name'], $period, $commissions, $absenteeism, $irreg, $earlyOut, $lateness, $penalties, $otherPost, $notes]);
    }

    $totPen = $absenteeism + $irreg + $earlyOut + $lateness + $penalties;
    logTelemetry($pdo, 'PAYROLL_ADJUSTMENT', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Saved {$period} adjustments for {$staff['name']} (Commissions: UGX " . number_format($commissions) . " • Penalties: -UGX " . number_format($totPen) . ")", 'INFO', ['norland_id' => $nlId, 'period' => $period, 'commissions' => $commissions, 'penalties' => $totPen]);
    respond(['status' => 'success', 'message' => "Monthly commissions & adjustments saved for {$staff['name']} ({$period})."]);
}

if ($action === 'record_salary_advance' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required.'], 403);
    }
    ensurePayrollTables($pdo);

    $nlId = trim($input['norland_id'] ?? '');
    $amount = round(max(0.0, (float)($input['amount_advanced'] ?? 0)), 2);
    $months = max(1, min(12, (int)($input['repayment_months'] ?? 1)));
    $startPeriod = trim($input['start_period'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $startPeriod)) $startPeriod = date('Y-m');
    $method = trim($input['disbursement_method'] ?? 'Cash') ?: 'Cash';
    $reason = trim($input['reason'] ?? '');

    if ($nlId === '' || $amount <= 0) {
        respond(['status' => 'error', 'message' => 'Select a staff member and enter an advance amount greater than 0.'], 422);
    }

    $stU = $pdo->prepare("SELECT norland_id, name, role FROM distributors WHERE norland_id = ? LIMIT 1");
    $stU->execute([$nlId]);
    $staff = $stU->fetch();
    if (!$staff) respond(['status' => 'error', 'message' => 'Staff member not found.'], 404);

    $curr = 'UGX';
    $installment = round($amount / $months, 2);
    $ref = 'ADV-' . str_replace('-', '', $startPeriod) . '-' . strtoupper(bin2hex(random_bytes(2)));

    $pdo->prepare("
        INSERT INTO salary_advances (reference, norland_id, staff_name, role, currency_code, amount_advanced, repayment_months, monthly_installment, amount_recovered, balance_remaining, start_period, disbursement_method, reason, status, approved_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, 'ACTIVE', ?)
    ")->execute([$ref, $staff['norland_id'], $staff['name'], $staff['role'], $curr, $amount, $months, $installment, $amount, $startPeriod, $method, $reason, $user['name']]);

    logTelemetry($pdo, 'SALARY_ADVANCE', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Issued Salary Advance {$ref} to {$staff['name']} (UGX " . number_format($amount, 2) . " over {$months} mo via {$method})", 'WARNING', ['reference' => $ref, 'norland_id' => $nlId, 'amount' => $amount, 'months' => $months]);

    respond([
        'status' => 'success',
        'reference' => $ref,
        'message' => "Salary Advance {$ref} (UGX " . number_format($amount) . ") recorded for {$staff['name']} — recovers UGX " . number_format($installment) . "/mo starting {$startPeriod}."
    ]);
}

if ($action === 'cancel_salary_advance' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    ensurePayrollTables($pdo);
    $id = (int)($input['id'] ?? 0);
    $st = $pdo->prepare("SELECT * FROM salary_advances WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $adv = $st->fetch();
    if (!$adv) respond(['status' => 'error', 'message' => 'Advance not found.'], 404);
    if ((float)$adv['amount_recovered'] > 0) {
        respond(['status' => 'error', 'message' => 'Cannot cancel an advance that already has partial payroll deductions.'], 422);
    }
    $pdo->prepare("UPDATE salary_advances SET status = 'CANCELLED', balance_remaining = 0 WHERE id = ?")->execute([$id]);
    logTelemetry($pdo, 'SALARY_ADVANCE_CANCEL', $user['name'], $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Cancelled Salary Advance {$adv['reference']} ({$adv['staff_name']})", 'INFO', ['id' => $id]);
    respond(['status' => 'success', 'message' => "Advance {$adv['reference']} cancelled."]);
}

if ($action === 'generate_payroll_run' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required.'], 403);
    }
    ensurePayrollTables($pdo);
    ensureStaffShiftsTable($pdo);

    $period = trim($input['period_label'] ?? date('Y-m'));
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) $period = date('Y-m');
    $bonusesDefault = max(0.0, (float)($input['default_bonus'] ?? 0));
    $dedDefault = max(0.0, (float)($input['default_deduction'] ?? 0));
    $profiles = $pdo->query("SELECT * FROM payroll_profiles ORDER BY id ASC")->fetchAll();
    if (empty($profiles)) {
        respond(['status' => 'error', 'message' => 'Add at least one staff payroll profile first.'], 422);
    }

    $runCode = 'PR-' . strtoupper(preg_replace('/[^A-Z0-9]/', '', $period)) . '-' . strtoupper(bin2hex(random_bytes(2)));
    $cc = 'UG';
    $curr = 'UGX';
    $sundaysCount = countSundaysInPeriod($period);

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO payroll_runs (run_code, period_label, country_code, currency_code, status, created_by) VALUES (?, ?, 'UG', 'UGX', 'FINALIZED', ?)")
            ->execute([$runCode, $period, $user['name']]);
        $runId = (int)$pdo->lastInsertId();

        $totGross = 0.0; $totPaye = 0.0; $totNssf = 0.0; $totDed = 0.0; $totAdv = 0.0; $totNet = 0.0;
        $shStmt = $pdo->prepare("SELECT COALESCE(SUM(duration_minutes), 0) AS mins, COUNT(DISTINCT shift_date) AS days_cnt FROM staff_shifts WHERE norland_id = ? AND shift_date LIKE ?");
        $distStmt = $pdo->prepare("SELECT phone, created_at FROM distributors WHERE norland_id = ? LIMIT 1");
        $adjStmt = $pdo->prepare("SELECT * FROM payroll_adjustments WHERE norland_id = ? AND period_label = ? LIMIT 1");
        $advStmt = $pdo->prepare("SELECT * FROM salary_advances WHERE norland_id = ? AND status IN ('ACTIVE', 'PARTIAL') AND balance_remaining > 0 AND start_period <= ? AND COALESCE(last_deducted_period, '') != ? ORDER BY id ASC");
        $updAdvStmt = $pdo->prepare("UPDATE salary_advances SET amount_recovered = ?, balance_remaining = ?, last_deducted_period = ?, status = ? WHERE id = ?");
        $insItem = $pdo->prepare("
            INSERT INTO payroll_run_items (
                run_id, norland_id, staff_name, role,
                base_salary, taxable_allowances, non_taxable_allowances, allowances, bonuses,
                earnings_adjustments, taxable_income, gross_pay,
                nssf_employee, nssf_employer, lst_deduction, paye_tax, other_deductions, advance_deduction,
                net_pay, shift_hours, attendance_days, off_days_sundays, details_json, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'APPROVED')
        ");

        foreach ($profiles as $pr) {
            $shStmt->execute([$pr['norland_id'], $period . '%']);
            $shRow = $shStmt->fetch() ?: ['mins' => 0, 'days_cnt' => 0];
            $shiftHours = round(((int)$shRow['mins']) / 60.0, 2);
            $attDays = (int)($shRow['days_cnt'] ?? 0);

            $distStmt->execute([$pr['norland_id']]);
            $dRow = $distStmt->fetch() ?: ['phone' => '', 'created_at' => ''];
            $phone = trim((string)($dRow['phone'] ?? '')) ?: ($pr['bank_account'] ?: '256700000000');
            $regRaw = trim((string)($dRow['created_at'] ?? ''));
            $dateRegFmt = $regRaw !== '' && strtotime($regRaw) ? date('M j, Y', strtotime($regRaw)) : date('M j, Y');

            $adjStmt->execute([$pr['norland_id'], $period]);
            $adj = $adjStmt->fetch() ?: null;

            $commissions = round($bonusesDefault + (float)($adj['commissions'] ?? 0), 2);
            $absenteeism = round(max(0.0, (float)($adj['absenteeism'] ?? 0)), 2);
            $irreg = round(max(0.0, (float)($adj['attendance_irregularities'] ?? 0)), 2);
            $earlyOut = round(max(0.0, (float)($adj['early_checkout'] ?? 0)), 2);
            $lateness = round(max(0.0, (float)($adj['lateness'] ?? 0)), 2);
            $taskPen = round(max(0.0, (float)($adj['task_penalties'] ?? 0)), 2);
            $otherPostTax = round($dedDefault + max(0.0, (float)($adj['other_post_tax'] ?? 0)), 2);

            $totalAdjNeg = -round($absenteeism + $irreg + $earlyOut + $lateness + $taskPen, 2);
            if ($totalAdjNeg == -0.0) $totalAdjNeg = 0.0;

            $base = (float)$pr['base_salary'];
            $taxAllow = (float)$pr['taxable_allowances'];
            $nonTaxAllow = (float)$pr['non_taxable_allowances'];

            $calc = calculateStatutoryPayroll(
                $base, $taxAllow, $nonTaxAllow, $commissions, $otherPostTax,
                'UG', (bool)$pr['apply_paye'], (bool)$pr['apply_nssf'],
                $totalAdjNeg, !empty($pr['apply_lst'])
            );

            // Post-tax recovery of active Salary Advances (statutory PAYE & NSSF unaffected)
            $availableNet = $calc['net_pay'];
            $advDeducted = 0.0;
            $advStmt->execute([$pr['norland_id'], $period, $period]);
            foreach ($advStmt->fetchAll() as $adv) {
                if ($availableNet <= 0) break;
                $dueThisMonth = min((float)$adv['balance_remaining'], max(0.01, (float)$adv['monthly_installment']));
                $take = round(min($availableNet, $dueThisMonth), 2);
                if ($take <= 0) continue;

                $newRec = round((float)$adv['amount_recovered'] + $take, 2);
                $newBal = round(max(0.0, (float)$adv['balance_remaining'] - $take), 2);
                $newSt = ($newBal <= 0.009) ? 'RECOVERED' : 'PARTIAL';
                if ($newSt === 'RECOVERED') $newBal = 0.0;

                $updAdvStmt->execute([$newRec, $newBal, $period, $newSt, $adv['id']]);
                $advDeducted = round($advDeducted + $take, 2);
                $availableNet = round($availableNet - $take, 2);
            }

            $finalNet = round(max(0.0, $calc['net_pay'] - $advDeducted), 2);
            $details = [
                'phone' => $phone,
                'date_registered' => $dateRegFmt,
                'bank_name' => $pr['bank_name'] ?? '',
                'bank_account' => $pr['bank_account'] ?? '',
                'taxable_allowances' => round($taxAllow, 2),
                'non_taxable_allowances' => round($nonTaxAllow, 2),
                'commissions' => $commissions,
                'absenteeism' => $absenteeism,
                'attendance_irregularities' => $irreg,
                'early_checkout' => $earlyOut,
                'lateness' => $lateness,
                'task_penalties' => $taskPen,
                'total_earnings_adjustments' => $totalAdjNeg,
                'lst_deduction' => $calc['lst_deduction'],
                'taxable_income' => $calc['taxable_income'],
                'other_post_tax' => $calc['other_deductions'],
                'attendance_days' => $attDays,
                'off_days_sundays' => $sundaysCount
            ];

            $insItem->execute([
                $runId, $pr['norland_id'], $pr['staff_name'], $pr['role'],
                $base, round($taxAllow, 2), round($nonTaxAllow, 2), round($taxAllow + $nonTaxAllow, 2), $commissions,
                $totalAdjNeg, $calc['taxable_income'], $calc['gross_pay'],
                $calc['nssf_employee'], $calc['nssf_employer'], $calc['lst_deduction'], $calc['paye_tax'],
                $calc['other_deductions'], $advDeducted, $finalNet, $shiftHours, $attDays, $sundaysCount,
                json_encode($details)
            ]);

            $totGross += $calc['gross_pay'];
            $totPaye += $calc['paye_tax'];
            $totNssf += $calc['nssf_employee'];
            $totDed += ($calc['total_deductions'] + $advDeducted);
            $totAdv += $advDeducted;
            $totNet += $finalNet;
        }

        $pdo->prepare("UPDATE payroll_runs SET total_gross = ?, total_paye = ?, total_nssf = ?, total_deductions = ?, total_advances = ?, total_net = ? WHERE id = ?")
            ->execute([round($totGross, 2), round($totPaye, 2), round($totNssf, 2), round($totDed, 2), round($totAdv, 2), round($totNet, 2), $runId]);
        $pdo->commit();

        $advNote = $totAdv > 0 ? (" • Advances Recovered: UGX " . number_format($totAdv, 2)) : "";
        logTelemetry($pdo, 'PAYROLL_RUN', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Generated Uganda Payroll Run {$runCode} ({$period}) • Net: UGX " . number_format($totNet, 2) . $advNote, 'SUCCESS', ['run_id' => $runId, 'run_code' => $runCode, 'total_net' => $totNet, 'total_advances' => $totAdv]);
        respond(['status' => 'success', 'run_id' => $runId, 'run_code' => $runCode, 'total_net' => round($totNet, 2), 'total_advances' => round($totAdv, 2), 'currency' => 'UGX']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        respond(['status' => 'error', 'message' => $e->getMessage()], 500);
    }
}

function buildPayrollOpenXmlWorkbook(array $run, array $items, PDO $pdo): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('PHP ZipArchive extension is required to build .xlsx files.');
    }

    $period = trim((string)($run['period_label'] ?? date('Y-m')));
    $sundaysDefault = countSundaysInPeriod($period);
    $paidOnStr = substr((string)($run['created_at'] ?? date('Y-m-d')), 0, 10);

    // Shared strings registry
    $ssList = [];
    $ssIndex = [];
    $addStr = function (string $val) use (&$ssList, &$ssIndex): int {
        if (!array_key_exists($val, $ssIndex)) {
            $idx = count($ssList);
            $ssList[] = $val;
            $ssIndex[$val] = $idx;
        }
        return $ssIndex[$val];
    };

    $colLetter = function (int $col1): string {
        $s = '';
        while ($col1 > 0) {
            $m = ($col1 - 1) % 26;
            $s = chr(65 + $m) . $s;
            $col1 = intdiv($col1 - $m - 1, 26);
        }
        return $s;
    };

    $makeCell = function (int $col1, int $rowNum, $val, ?int $style = null, bool $forceString = false) use ($addStr, $colLetter): string {
        $ref = $colLetter($col1) . $rowNum;
        $sAttr = ($style !== null) ? ' s="' . $style . '"' : '';
        if ($val === null || $val === '') {
            return '<c r="' . $ref . '"' . $sAttr . '/>';
        }
        if (!$forceString && (is_int($val) || is_float($val))) {
            $num = round((float)$val, 2);
            if ($num == 0.0) $num = 0;
            return '<c r="' . $ref . '"' . $sAttr . '><v>' . $num . '</v></c>';
        }
        $idx = $addStr((string)$val);
        return '<c r="' . $ref . '"' . $sAttr . ' t="s"><v>' . $idx . '</v></c>';
    };

    // ==================== SHEET 1: Norland (NW) - UGX ====================
    $s1Rows = [];
    $s1Merges = [];
    $r = 1;

    // Row 1: Column Headers (s=1 bold)
    $s1Rows[] = '<row r="1" spans="1:5">'
        . $makeCell(1, 1, 'Name', 1, true)
        . $makeCell(2, 1, 'Phone', 1, true)
        . $makeCell(3, 1, 'Category', 1, true)
        . $makeCell(4, 1, 'Type', 1, true)
        . $makeCell(5, 1, 'Amount', 1, true)
        . '</row>';

    // Row 2: Employees Banner (s=2 dark slate #1F2937, white bold text)
    $r = 2;
    $s1Rows[] = '<row r="2" spans="1:5">'
        . $makeCell(1, 2, 'Employees', 2, true)
        . $makeCell(2, 2, null, 2)
        . $makeCell(3, 2, null, 2)
        . $makeCell(4, 2, null, 2)
        . $makeCell(5, 2, null, 2)
        . '</row>';
    $s1Merges[] = 'A2:E2';

    $addMergedBanner = function (string $title, int $style) use (&$r, &$s1Rows, &$s1Merges, $makeCell): void {
        $r++;
        $s1Rows[] = '<row r="' . $r . '" spans="1:5">'
            . $makeCell(1, $r, $title, $style, true)
            . $makeCell(2, $r, null, $style)
            . $makeCell(3, $r, null, $style)
            . $makeCell(4, $r, null, $style)
            . $makeCell(5, $r, null, $style)
            . '</row>';
        $s1Merges[] = "A{$r}:E{$r}";
    };

    $addMergedLabelValue = function (string $label, $val, ?int $style = null, bool $valIsString = false) use (&$r, &$s1Rows, &$s1Merges, $makeCell): void {
        $r++;
        if ($style !== null) {
            $s1Rows[] = '<row r="' . $r . '" spans="1:5">'
                . $makeCell(1, $r, $label, $style, true)
                . $makeCell(2, $r, null, $style)
                . $makeCell(3, $r, null, $style)
                . $makeCell(4, $r, null, $style)
                . $makeCell(5, $r, $val, $style, $valIsString)
                . '</row>';
        } else {
            $s1Rows[] = '<row r="' . $r . '" spans="1:5">'
                . $makeCell(1, $r, $label, null, true)
                . $makeCell(5, $r, $val, null, $valIsString)
                . '</row>';
        }
        $s1Merges[] = "A{$r}:D{$r}";
    };

    $addDetailRow = function (string $name, $phoneVal, bool $phoneAsNum, string $cat, string $type, $amount) use (&$r, &$s1Rows, $makeCell): void {
        $r++;
        $s1Rows[] = '<row r="' . $r . '" spans="1:5">'
            . $makeCell(1, $r, $name, null, true)
            . $makeCell(2, $r, $phoneVal, null, !$phoneAsNum)
            . $makeCell(3, $r, $cat, null, true)
            . $makeCell(4, $r, $type, null, true)
            . $makeCell(5, $r, (float)$amount)
            . '</row>';
    };

    $distStmt = $pdo->prepare("SELECT phone, created_at FROM distributors WHERE norland_id = ? LIMIT 1");
    $profStmt = $pdo->prepare("SELECT taxable_allowances, non_taxable_allowances, bank_account FROM payroll_profiles WHERE norland_id = ? LIMIT 1");
    $shStmt = $pdo->prepare("SELECT COUNT(DISTINCT shift_date) FROM staff_shifts WHERE norland_id = ? AND shift_date LIKE ?");

    $commissionRows = [];
    $empCount = count($items);

    foreach ($items as $idx => $it) {
        $det = json_decode((string)($it['details_json'] ?? '{}'), true);
        if (!is_array($det)) $det = [];

        $name = (string)($it['staff_name'] ?? 'Staff Member');
        $nlId = (string)($it['norland_id'] ?? '');

        $distStmt->execute([$nlId]);
        $dRow = $distStmt->fetch() ?: [];
        $profStmt->execute([$nlId]);
        $pRow = $profStmt->fetch() ?: [];

        $phoneRaw = trim((string)($det['phone'] ?? ($dRow['phone'] ?? ($pRow['bank_account'] ?? '256700000000'))));
        $digitsOnly = preg_replace('/\D+/', '', $phoneRaw);
        $phoneAsNum = ($digitsOnly !== '' && strlen($digitsOnly) >= 9 && strlen($digitsOnly) <= 15);
        $phoneVal = $phoneAsNum ? (int)$digitsOnly : ($phoneRaw !== '' ? $phoneRaw : '256700000000');

        $dateReg = trim((string)($det['date_registered'] ?? ''));
        if ($dateReg === '') {
            $cr = trim((string)($dRow['created_at'] ?? ''));
            $dateReg = ($cr !== '' && strtotime($cr)) ? date('M j, Y', strtotime($cr)) : date('M j, Y');
        }

        $basicPay = round((float)($it['base_salary'] ?? 0), 2);
        $taxAllow = isset($det['taxable_allowances']) ? round((float)$det['taxable_allowances'], 2) : round((float)($it['taxable_allowances'] ?? ($pRow['taxable_allowances'] ?? ($it['allowances'] ?? 0))), 2);
        $nonTaxAllow = isset($det['non_taxable_allowances']) ? round((float)$det['non_taxable_allowances'], 2) : round((float)($it['non_taxable_allowances'] ?? ($pRow['non_taxable_allowances'] ?? 0)), 2);
        $totalAllow = round($taxAllow + $nonTaxAllow, 2);
        $commissions = isset($det['commissions']) ? round((float)$det['commissions'], 2) : round((float)($it['bonuses'] ?? 0), 2);
        $grossEarnings = round($basicPay + $totalAllow + $commissions, 2);

        $absenteeism = round(max(0.0, (float)($det['absenteeism'] ?? 0)), 2);
        $irreg = round(max(0.0, (float)($det['attendance_irregularities'] ?? 0)), 2);
        $earlyOut = round(max(0.0, (float)($det['early_checkout'] ?? 0)), 2);
        $lateness = round(max(0.0, (float)($det['lateness'] ?? 0)), 2);
        $taskPen = round(max(0.0, (float)($det['task_penalties'] ?? 0)), 2);
        $totalAdjNeg = isset($det['total_earnings_adjustments'])
            ? round((float)$det['total_earnings_adjustments'], 2)
            : -round($absenteeism + $irreg + $earlyOut + $lateness + $taskPen, 2);
        if ($totalAdjNeg > 0) $totalAdjNeg = -$totalAdjNeg;

        $lstDed = round(max(0.0, (float)($det['lst_deduction'] ?? ($it['lst_deduction'] ?? 0))), 2);
        $preTaxNeg = $lstDed > 0 ? -$lstDed : 0.0;

        $taxableIncome = isset($det['taxable_income']) && (float)$det['taxable_income'] > 0
            ? round((float)$det['taxable_income'], 2)
            : round(max(0.0, $basicPay + $taxAllow + $commissions + $totalAdjNeg - $lstDed), 2);

        $payeTax = round(max(0.0, (float)($it['paye_tax'] ?? 0)), 2);
        $nssfEmp = round(max(0.0, (float)($it['nssf_employee'] ?? 0)), 2);
        $otherPost = round(max(0.0, (float)($det['other_post_tax'] ?? ($it['other_deductions'] ?? 0))), 2);
        $postTaxNeg = -round($nssfEmp + $otherPost, 2);
        if ($postTaxNeg == -0.0) $postTaxNeg = 0.0;

        $advDed = round(max(0.0, (float)($it['advance_deduction'] ?? 0)), 2);
        $advNeg = $advDed > 0 ? -$advDed : 0.0;

        $empDedNeg = -round($lstDed + $nssfEmp + $otherPost, 2);
        if ($empDedNeg == -0.0) $empDedNeg = 0.0;
        $taxPayableNeg = $payeTax > 0 ? -$payeTax : 0.0;
        $totalDedNeg = -round($lstDed + $nssfEmp + $otherPost + abs($totalAdjNeg) + $advDed + $payeTax, 2);
        if ($totalDedNeg == -0.0) $totalDedNeg = 0.0;

        $netPay = round((float)($it['net_pay'] ?? max(0.0, $grossEarnings + $totalDedNeg)), 2);

        $attDays = isset($det['attendance_days']) ? (int)$det['attendance_days'] : (int)($it['attendance_days'] ?? 0);
        if ($attDays === 0 && $nlId !== '') {
            $shStmt->execute([$nlId, $period . '%']);
            $attDays = (int)$shStmt->fetchColumn();
        }
        $offSundays = isset($det['off_days_sundays']) && (int)$det['off_days_sundays'] > 0
            ? (int)$det['off_days_sundays']
            : ((int)($it['off_days_sundays'] ?? 0) ?: $sundaysDefault);

        if ($commissions > 0) {
            $commissionRows[] = [
                'name' => $name,
                'phone_val' => $phoneVal,
                'phone_is_num' => $phoneAsNum,
                'account' => (string)($det['bank_account'] ?? ($pRow['bank_account'] ?? $nlId)),
                'commission' => $commissions,
                'paid_on' => $paidOnStr
            ];
        }

        // 1. Employee Black Header Bar (s=3)
        $addMergedBanner("{$name}'s Payroll Data - Norland (NW)", 3);
        // 2. Date Registered (s=1 bold)
        $addMergedLabelValue('Date Registered', $dateReg, 1, true);
        // 3. Top Net Pay (s=4 emerald highlight)
        $addMergedLabelValue('Net Pay', $netPay, 4);

        // 4. Earnings Section (s=5 light gray)
        $addMergedBanner('Earnings', 5);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Earnings', 'Basic Pay', $basicPay);
        $addMergedLabelValue('Allowances', $totalAllow);
        $addMergedLabelValue('Taxable Allowances', $taxAllow);
        $addMergedLabelValue('Non-Taxable Allowances', $nonTaxAllow);
        $addMergedLabelValue('Commissions', $commissions);
        $addMergedLabelValue('Gross Earnings', $grossEarnings);

        // 5. Earnings Adjustments Section (s=5)
        $addMergedBanner('Earnings Adjustments', 5);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Earnings Adjustments', 'Absenteeism', $absenteeism > 0 ? -$absenteeism : 0);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Earnings Adjustments', 'Attendance Irregularities', $irreg > 0 ? -$irreg : 0);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Earnings Adjustments', 'Early Checkout', $earlyOut > 0 ? -$earlyOut : 0);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Earnings Adjustments', 'Lateness', $lateness > 0 ? -$lateness : 0);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Earnings Adjustments', 'Task Penalties', $taskPen > 0 ? -$taskPen : 0);
        $addMergedLabelValue('Total Earnings Adjustments', $totalAdjNeg);

        // 6. Pre-Tax Deductions Section (s=5) — Uganda Income Tax Act: NSSF 5% is NOT pre-tax; only LST (s.22(1)(ca)) if enabled
        $addMergedBanner('Pre-Tax Deductions', 5);
        if ($lstDed > 0) {
            $addDetailRow($name, $phoneVal, $phoneAsNum, 'Pre-Tax Deductions', 'Local Service Tax (LST - Uganda)', -$lstDed);
        } else {
            $addMergedLabelValue('No pre-tax deductions.', 0);
        }
        $addMergedLabelValue('Total Pre-Tax Deductions', $preTaxNeg);

        // 7. Taxable Income (s=1 bold)
        $addMergedLabelValue('Taxable Income', $taxableIncome, 1);

        // 8. Tax Calculation Section (s=5) — URA Monthly Resident PAYE
        $addMergedBanner('Tax Calculation', 5);
        $addMergedLabelValue('Gross Tax', $payeTax);
        $addMergedLabelValue('Tax Relief', 0);
        $addMergedLabelValue('Tax Payable', $payeTax);

        // 9. Post-Tax Deductions Section (s=5) — Uganda NSSF Employee (5%) + Other Post-Tax
        $addMergedBanner('Post-Tax Deductions', 5);
        if ($nssfEmp > 0 || $otherPost > 0) {
            if ($nssfEmp > 0) {
                $addDetailRow($name, $phoneVal, $phoneAsNum, 'Post-Tax Deductions', 'NSSF Employee (5% - Uganda NSSF Act)', -$nssfEmp);
            }
            if ($otherPost > 0) {
                $addDetailRow($name, $phoneVal, $phoneAsNum, 'Post-Tax Deductions', 'Other Post-Tax Deductions', -$otherPost);
            }
        } else {
            $addMergedLabelValue('No post-tax deductions.', 0);
        }
        $addMergedLabelValue('Total Post-Tax Deductions', $postTaxNeg);

        // 10. Salary Advances
        $addMergedLabelValue('Salary Advances', $advNeg);

        // 11. Deduction Summary Section (s=5)
        $addMergedBanner('Deduction Summary', 5);
        $addMergedLabelValue('Employee Deductions', $empDedNeg);
        $addMergedLabelValue('Earnings Adjustments', $totalAdjNeg);
        $addMergedLabelValue('Salary Advances', $advNeg);
        $addMergedLabelValue('Tax Payable', $taxPayableNeg);
        $addMergedLabelValue('Total Deductions', $totalDedNeg);

        // 12. Bottom Net Pay (s=4 emerald highlight)
        $addMergedLabelValue('Net Pay', $netPay, 4);

        // 13. Attendance Information Section (s=5)
        $addMergedBanner('Attendance Information', 5);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Attendances', 'Attendances', $attDays);
        $addDetailRow($name, $phoneVal, $phoneAsNum, 'Attendances', 'Configured Off Days (sunday)', $offSundays);

        // Two blank merged separator rows between employees (matching template)
        if ($idx < $empCount - 1) {
            for ($sp = 0; $sp < 2; $sp++) {
                $r++;
                $s1Rows[] = '<row r="' . $r . '" spans="1:5">' . $makeCell(1, $r, null) . '</row>';
                $s1Merges[] = "A{$r}:E{$r}";
            }
        }
    }

    $s1MergeXml = '<mergeCells count="' . count($s1Merges) . '">';
    foreach ($s1Merges as $mRef) {
        $s1MergeXml .= '<mergeCell ref="' . $mRef . '"/>';
    }
    $s1MergeXml .= '</mergeCells>';

    $sheet1Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<dimension ref="A1:E' . max(2, $r) . '"/>'
        . '<sheetViews><sheetView tabSelected="1" workbookViewId="0" showGridLines="true" showRowColHeaders="1">'
        . '<pane xSplit="1" ySplit="1" topLeftCell="B2" activePane="bottomRight" state="frozen"/>'
        . '<selection pane="topRight"/><selection pane="bottomLeft"/><selection pane="bottomRight" activeCell="A1" sqref="A1"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="14.4"/>'
        . '<cols>'
        . '<col min="1" max="1" width="25" customWidth="1"/>'
        . '<col min="2" max="2" width="25" customWidth="1"/>'
        . '<col min="3" max="3" width="25" customWidth="1"/>'
        . '<col min="4" max="4" width="37.14" customWidth="1"/>'
        . '<col min="5" max="5" width="25" customWidth="1"/>'
        . '</cols>'
        . '<sheetData>' . implode('', $s1Rows) . '</sheetData>'
        . $s1MergeXml
        . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
        . '</worksheet>';

    // ==================== SHEET 2: Commissions - UGX ====================
    $s2Headers = [
        'Name', 'Phone', 'Tenant', 'Commissionable Type', 'Commissionable ID',
        'Client Name', 'Client Phone Number', 'Account Number', 'Type',
        'Commission', 'Status', 'Tax', 'Amount', 'Paid', 'Paid On', 'Earned On'
    ];
    $s2Rows = [];
    $hCells = '';
    foreach ($s2Headers as $cIdx => $hText) {
        $hCells .= $makeCell($cIdx + 1, 1, $hText, 1, true);
    }
    $s2Rows[] = '<row r="1" spans="1:16">' . $hCells . '</row>';
    $s2Merges = [];

    $r2 = 1;
    if (empty($commissionRows)) {
        $r2 = 2;
        $s2Rows[] = '<row r="2" spans="1:16">' . $makeCell(1, 2, null) . '</row>';
        $s2Merges[] = 'A2:P2';
        $r2 = 4;
        $s2Rows[] = '<row r="4" spans="1:16">'
            . $makeCell(1, 4, 'Tenant', 1, true)
            . $makeCell(2, 4, 'Total Commission', 1, true)
            . $makeCell(3, 4, 'Total Tax', 1, true)
            . $makeCell(4, 4, 'Total Amount', 1, true)
            . '</row>';
    } else {
        $totComm = 0.0;
        foreach ($commissionRows as $ci => $cr) {
            $r2++;
            $totComm += (float)$cr['commission'];
            $s2Rows[] = '<row r="' . $r2 . '" spans="1:16">'
                . $makeCell(1, $r2, $cr['name'], null, true)
                . $makeCell(2, $r2, $cr['phone_val'], null, !$cr['phone_is_num'])
                . $makeCell(3, $r2, 'Norland (NW)', null, true)
                . $makeCell(4, $r2, 'Payroll Commission', null, true)
                . $makeCell(5, $r2, ($run['run_code'] ?? 'PR') . '-' . ($ci + 1), null, true)
                . $makeCell(6, $r2, 'Norland Operations', null, true)
                . $makeCell(7, $r2, '—', null, true)
                . $makeCell(8, $r2, $cr['account'], null, true)
                . $makeCell(9, $r2, 'Commission', null, true)
                . $makeCell(10, $r2, (float)$cr['commission'])
                . $makeCell(11, $r2, 'APPROVED', null, true)
                . $makeCell(12, $r2, 0)
                . $makeCell(13, $r2, (float)$cr['commission'])
                . $makeCell(14, $r2, 'Yes', null, true)
                . $makeCell(15, $r2, $cr['paid_on'], null, true)
                . $makeCell(16, $r2, $period, null, true)
                . '</row>';
        }
        $r2 += 2;
        $s2Rows[] = '<row r="' . $r2 . '" spans="1:16">'
            . $makeCell(1, $r2, 'Tenant', 1, true)
            . $makeCell(2, $r2, 'Total Commission', 1, true)
            . $makeCell(3, $r2, 'Total Tax', 1, true)
            . $makeCell(4, $r2, 'Total Amount', 1, true)
            . '</row>';
        $r2++;
        $s2Rows[] = '<row r="' . $r2 . '" spans="1:16">'
            . $makeCell(1, $r2, 'Norland (NW) - UGX', null, true)
            . $makeCell(2, $r2, round($totComm, 2))
            . $makeCell(3, $r2, 0)
            . $makeCell(4, $r2, round($totComm, 2))
            . '</row>';
    }

    $s2Cols = '<col min="1" max="1" width="35.71" customWidth="1"/>';
    for ($c = 2; $c <= 16; $c++) {
        $s2Cols .= '<col min="' . $c . '" max="' . $c . '" width="25" customWidth="1"/>';
    }
    $s2MergeXml = '';
    if (!empty($s2Merges)) {
        $s2MergeXml = '<mergeCells count="' . count($s2Merges) . '">';
        foreach ($s2Merges as $mRef) $s2MergeXml .= '<mergeCell ref="' . $mRef . '"/>';
        $s2MergeXml .= '</mergeCells>';
    }

    $sheet2Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<dimension ref="A1:P' . max(4, $r2) . '"/>'
        . '<sheetViews><sheetView tabSelected="0" workbookViewId="0" showGridLines="true" showRowColHeaders="1">'
        . '<pane xSplit="1" ySplit="1" topLeftCell="B2" activePane="bottomRight" state="frozen"/>'
        . '<selection pane="topRight"/><selection pane="bottomLeft"/><selection pane="bottomRight" activeCell="A1" sqref="A1"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="14.4"/>'
        . '<cols>' . $s2Cols . '</cols>'
        . '<sheetData>' . implode('', $s2Rows) . '</sheetData>'
        . $s2MergeXml
        . '<pageMargins left="0.7" right="0.7" top="0.75" bottom="0.75" header="0.3" footer="0.3"/>'
        . '</worksheet>';

    // Shared Strings XML
    $ssXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($ssList) . '" uniqueCount="' . count($ssList) . '">';
    foreach ($ssList as $str) {
        $esc = htmlspecialchars($str, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $preserve = (trim($str) !== $str) ? ' xml:space="preserve"' : '';
        $ssXml .= '<si><t' . $preserve . '>' . $esc . '</t></si>';
    }
    $ssXml .= '</sst>';

    // Exact Styles XML matching template (0=Regular, 1=Bold, 2=White Bold on #1F2937, 3=White Bold on #000000, 4=Bold on #DCFCE7, 5=Bold on #E5E7EB)
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="0"/>'
        . '<fonts count="3">'
        . '<font><b val="0"/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'
        . '<font><b val="1"/><sz val="11"/><color rgb="FF000000"/><name val="Calibri"/></font>'
        . '<font><b val="1"/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="6">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF1F2937"/><bgColor rgb="FF1F2937"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF000000"/><bgColor rgb="FF000000"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/><bgColor rgb="FFDCFCE7"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFE5E7EB"/><bgColor rgb="FFE5E7EB"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="6">'
        . '<xf xfId="0" fontId="0" numFmtId="0" fillId="0" borderId="0" applyFont="0" applyFill="0"/>'
        . '<xf xfId="0" fontId="1" numFmtId="0" fillId="0" borderId="0" applyFont="1" applyFill="0"/>'
        . '<xf xfId="0" fontId="2" numFmtId="0" fillId="2" borderId="0" applyFont="1" applyFill="1"/>'
        . '<xf xfId="0" fontId="2" numFmtId="0" fillId="3" borderId="0" applyFont="1" applyFill="1"/>'
        . '<xf xfId="0" fontId="1" numFmtId="0" fillId="4" borderId="0" applyFont="1" applyFill="1"/>'
        . '<xf xfId="0" fontId="1" numFmtId="0" fillId="5" borderId="0" applyFont="1" applyFill="1"/>'
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<bookViews><workbookView activeTab="0"/></bookViews>'
        . '<sheets>'
        . '<sheet name="Norland (NW) - UGX" sheetId="1" r:id="rId3"/>'
        . '<sheet name="Commissions - UGX" sheetId="2" r:id="rId4"/>'
        . '</sheets>'
        . '</workbook>';

    $wbRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
        . '</Relationships>';

    $rootRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>';

    $tmpFile = tempnam(sys_get_temp_dir(), 'nw_xlsx_');
    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true && $zip->open($tmpFile, ZipArchive::CREATE) !== true) {
        throw new RuntimeException('Unable to create temporary XLSX archive.');
    }
    $zip->addFromString('[Content_Types].xml', $contentTypesXml);
    $zip->addFromString('_rels/.rels', $rootRelsXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRelsXml);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/sharedStrings.xml', $ssXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1Xml);
    $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2Xml);
    $zip->close();

    $binary = (string)file_get_contents($tmpFile);
    @unlink($tmpFile);
    return $binary;
}

if ($action === 'export_payroll_xlsx' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required for Payroll export.'], 403);
    }
    ensurePayrollTables($pdo);
    ensureStaffShiftsTable($pdo);

    $runId = (int)($_GET['run_id'] ?? 0);
    if ($runId > 0) {
        $stR = $pdo->prepare("SELECT * FROM payroll_runs WHERE id = ? LIMIT 1");
        $stR->execute([$runId]);
        $run = $stR->fetch();
    } else {
        $run = $pdo->query("SELECT * FROM payroll_runs ORDER BY id DESC LIMIT 1")->fetch();
    }
    if (!$run) {
        respond(['status' => 'error', 'message' => 'Generate a payroll run first before exporting Excel.'], 404);
    }

    $stI = $pdo->prepare("SELECT * FROM payroll_run_items WHERE run_id = ? ORDER BY id ASC");
    $stI->execute([$run['id']]);
    $items = $stI->fetchAll();
    if (empty($items)) {
        respond(['status' => 'error', 'message' => 'No payroll items found in this run.'], 404);
    }

    $period = trim((string)($run['period_label'] ?? date('Y-m')));
    if (preg_match('/^(\d{4})-(\d{2})$/', $period, $pm)) {
        $lastDay = date('t', mktime(0, 0, 0, (int)$pm[2], 1, (int)$pm[1]));
        $startStr = "{$pm[1]}-{$pm[2]}-01_00_00_00";
        $endStr = "{$pm[1]}-{$pm[2]}-{$lastDay}_23_59_59";
    } else {
        $startStr = date('Y-m-01') . '_00_00_00';
        $endStr = date('Y-m-t') . '_23_59_59';
    }
    $filename = "Norwell_Uganda_-_Payroll_for_{$startStr}_to_{$endStr}_-_UGX.xlsx";

    try {
        $xlsxBytes = buildPayrollOpenXmlWorkbook($run, $items, $pdo);
    } catch (Throwable $e) {
        respond(['status' => 'error', 'message' => $e->getMessage()], 500);
    }

    while (ob_get_level() > 0) { @ob_end_clean(); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($xlsxBytes));
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo $xlsxBytes;
    exit;
}

function ensureBillsPayableTable(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $autoInc = $driver === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bills_payable (
            id {$autoInc},
            title VARCHAR(160) NOT NULL,
            category VARCHAR(60) NOT NULL DEFAULT 'Utilities',
            amount_ugx BIGINT NOT NULL DEFAULT 0,
            due_day INT NOT NULL DEFAULT 1,
            next_due_date VARCHAR(20) DEFAULT NULL,
            period_months INT NOT NULL DEFAULT 1,
            remind_days_before INT NOT NULL DEFAULT 3,
            last_reminded_date VARCHAR(20) DEFAULT NULL,
            last_paid_month VARCHAR(10) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
            notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");
    try { $pdo->exec("ALTER TABLE bills_payable ADD COLUMN next_due_date VARCHAR(20) DEFAULT NULL"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE bills_payable ADD COLUMN period_months INT NOT NULL DEFAULT 1"); } catch (Throwable $e) {}
}

function callWhatsAppBot(string $method, string $path, ?array $body = null, int $timeoutSeconds = 12): array {
    $base = rtrim(defined('WHATSAPP_BOT_URL') ? WHATSAPP_BOT_URL : 'http://127.0.0.1:3001', '/');
    $secret = defined('WHATSAPP_BOT_SECRET') ? trim(WHATSAPP_BOT_SECRET) : '';
    $ch = curl_init($base . $path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, max(1, $timeoutSeconds));
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
    $headers = ['Content-Type: application/json'];
    if ($secret !== '') $headers[] = 'X-WA-Secret: ' . $secret;
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $res = @curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res === false || $code === 0) {
        return ['ok' => false, 'http_code' => 0, 'data' => ['status' => 'offline', 'message' => 'WhatsApp bot service is offline (' . ($err ?: 'start whatsapp-bot/server.js') . ').']];
    }
    $parsed = json_decode($res, true);
    if (!is_array($parsed)) $parsed = ['raw' => $res];
    return ['ok' => ($code >= 200 && $code < 300), 'http_code' => $code, 'data' => $parsed];
}

function buildCobWhatsAppReportText(PDO $pdo, string $dateYmd = ''): string {
    $eatTz = new DateTimeZone('Africa/Nairobi');
    $nowEat = new DateTimeImmutable('now', $eatTz);
    $today = $dateYmd !== '' ? $dateYmd : $nowEat->format('Y-m-d');
    $fx = defined('UGX_TO_USD_RATE') && UGX_TO_USD_RATE >= 4300 ? (float)UGX_TO_USD_RATE : 4350.0;

    // 1. Sales & Financials today
    $stPay = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_usd), 0) AS sum_usd FROM payments WHERE LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
    $stPay->execute([$today]);
    $pay = $stPay->fetch() ?: ['cnt' => 0, 'sum_usd' => 0];
    $salesCount = (int)$pay['cnt'];
    $salesUsd = round((float)$pay['sum_usd'], 2);
    $salesUgx = number_format((int)round($salesUsd * $fx));

    $stPos = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'pos_cash' AND LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
    $stPos->execute([$today]);
    $posCashUsd = round((float)$stPos->fetchColumn(), 2);
    $posCashUgx = number_format((int)round($posCashUsd * $fx));

    $stClinicPay = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'consultation' AND LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
    $stClinicPay->execute([$today]);
    $clinicUsd = round((float)$stClinicPay->fetchColumn(), 2);
    $clinicUgx = number_format((int)round($clinicUsd * $fx));

    // 2. Stock Position
    $prods = $pdo->query("SELECT name, stock_quantity, reorder_threshold, price FROM products")->fetchAll();
    $totalUnits = 0;
    $totalValUsd = 0.0;
    $lowItems = [];
    foreach ($prods as $p) {
        $q = (int)($p['stock_quantity'] ?? 0);
        $totalUnits += $q;
        $totalValUsd += $q * (float)($p['price'] ?? 0);
        if ($q <= (int)($p['reorder_threshold'] ?? 5)) {
            $lowItems[] = "• {$p['name']} ({$q} left)";
        }
    }
    $totalValUgx = number_format((int)round($totalValUsd * $fx));
    $stIn = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM inventory_transactions WHERE transaction_type IN ('STOCK_IN', 'OPENING_STOCK') AND SUBSTR(created_at, 1, 10) = ?");
    $stIn->execute([$today]);
    $inToday = (int)$stIn->fetchColumn();
    $stOut = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM inventory_transactions WHERE transaction_type = 'STOCK_OUT' AND SUBSTR(created_at, 1, 10) = ?");
    $stOut->execute([$today]);
    $outToday = (int)$stOut->fetchColumn();

    // 3. Clinic Visits today
    $stVis = $pdo->prepare("SELECT COUNT(*) FROM medical_appointments WHERE SUBSTR(scheduled_at, 1, 10) = ? OR SUBSTR(created_at, 1, 10) = ?");
    $stVis->execute([$today, $today]);
    $visitsToday = (int)$stVis->fetchColumn();
    $pendingRx = (int)$pdo->query("SELECT COUNT(*) FROM medical_prescriptions WHERE status = 'PENDING_DISPENSE'")->fetchColumn();

    // 4. Bills Payable due soon
    ensureBillsPayableTable($pdo);
    $curMonth = $nowEat->format('Y-m');
    $curDay = (int)$nowEat->format('j');
    $bills = $pdo->query("SELECT * FROM bills_payable WHERE status = 'ACTIVE' ORDER BY next_due_date ASC, due_day ASC")->fetchAll();
    $dueLines = [];
    foreach ($bills as $b) {
        $remBefore = max(0, (int)$b['remind_days_before']);
        $amt = number_format((int)$b['amount_ugx']);
        $nextDue = trim((string)($b['next_due_date'] ?? ''));
        $periodM = max(1, (int)($b['period_months'] ?? 1));
        if ($nextDue !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDue)) {
            $dueDt = new DateTimeImmutable($nextDue, $eatTz);
            $diff = (int)$nowEat->setTime(0, 0)->diff($dueDt)->format('%r%a');
            if ($diff <= $remBefore) {
                $tag = $diff < 0 ? 'OVERDUE' : ($diff === 0 ? 'DUE TODAY' : "Due in {$diff}d");
                $dueLines[] = "• *{$b['title']}* ({$b['category']} • {$periodM}mo): UGX {$amt} — _{$tag} ({$nextDue})_";
            }
        } else {
            if (($b['last_paid_month'] ?? '') === $curMonth) continue;
            $dueDay = max(1, min(31, (int)$b['due_day']));
            $diff = $dueDay - $curDay;
            if ($diff <= $remBefore) {
                $tag = $diff < 0 ? 'OVERDUE' : ($diff === 0 ? 'DUE TODAY' : "Due in {$diff}d");
                $dueLines[] = "• *{$b['title']}* ({$b['category']}): UGX {$amt} — _{$tag} (Day {$dueDay})_";
            }
        }
    }

    // 4. Staff Attendance & Check-In Times
    ensureStaffShiftsTable($pdo);
    $stShifts = $pdo->prepare("SELECT staff_name, role, checked_in_at, checked_out_at, status FROM staff_shifts WHERE shift_date = ? ORDER BY id ASC");
    $stShifts->execute([$today]);
    $shiftRows = $stShifts->fetchAll();
    $shiftLines = [];
    foreach ($shiftRows as $sh) {
        $inT = substr((string)($sh['checked_in_at'] ?? ''), 11, 5) ?: ($sh['checked_in_at'] ?? '—');
        $outT = !empty($sh['checked_out_at']) ? (substr((string)$sh['checked_out_at'], 11, 5) ?: $sh['checked_out_at']) : 'Active';
        $shiftLines[] = "• *{$sh['staff_name']}* ({$sh['role']}): In {$inT} • Out {$outT}";
    }

    // 5. Upcoming Masterclasses & Events
    $mcLines = [];
    try {
        $evRows = $pdo->query("SELECT title, event_date, venue FROM events WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC LIMIT 3")->fetchAll();
        foreach ($evRows as $ev) {
            $mcLines[] = "• *{$ev['title']}* — {$ev['event_date']} ({$ev['venue']})";
        }
    } catch (Throwable $e) {}
    try {
        $vidRows = $pdo->query("SELECT title, category, target_cluster FROM videos ORDER BY id DESC LIMIT 3")->fetchAll();
        foreach ($vidRows as $vd) {
            $cl = $vd['target_cluster'] ?? 'ALL';
            $mcLines[] = "• *{$vd['title']}* ({$vd['category']} • {$cl})";
        }
    } catch (Throwable $e) {}

    $msg = "*NORLAND COB OPERATIONS REPORT*\n";
    $msg .= "Date: {$today} (EAT) | Cham Towers Rm 159\n";
    $msg .= "--------------------------------\n";
    $msg .= "*1. SALES & FINANCIALS*\n";
    $msg .= "• Total Completed: {$salesCount} tx • *UGX {$salesUgx}* (\$" . number_format($salesUsd, 2) . ")\n";
    $msg .= "• Counter POS Cash: UGX {$posCashUgx}\n";
    $msg .= "• Clinic Fees: UGX {$clinicUgx}\n\n";
    $msg .= "*2. STOCK POSITION*\n";
    $msg .= "• Closing Stock: *" . number_format($totalUnits) . " units* (Val: UGX {$totalValUgx})\n";
    $msg .= "• Today Movement: +{$inToday} In / -{$outToday} Out\n";
    $msg .= "• Low/Out Stock Alerts: " . count($lowItems) . " product(s)\n";
    if (!empty($lowItems)) {
        $msg .= implode("\n", array_slice($lowItems, 0, 5)) . "\n";
    }
    $msg .= "\n*3. CLINIC VISITS*\n";
    $msg .= "• Patient Visits Today: *{$visitsToday}*\n";
    $msg .= "• Pending Rx Dispense: *{$pendingRx}*\n";
    $msg .= "\n*4. STAFF ATTENDANCE (" . count($shiftLines) . ")*\n";
    $msg .= !empty($shiftLines) ? implode("\n", $shiftLines) . "\n" : "• No staff check-ins logged today.\n";
    $msg .= "\n*5. UPCOMING MASTERCLASSES & EVENTS*\n";
    $msg .= !empty($mcLines) ? implode("\n", $mcLines) . "\n" : "• Weekly Tuesday Masterclasses • edsonprucka.com/frontend/masterclasses.html\n";
    if (!empty($dueLines)) {
        $msg .= "\n*6. BILLS PAYABLE REMINDERS*\n" . implode("\n", $dueLines) . "\n";
    }
    $msg .= "\n_Edson Prucka • Norland Automated Ops_";
    return $msg;
}

function getNorwellWaGuideText(): string {
    return "Hi, This is *Norland*, Smart Data Management System.\n"
        . "Office: Cham Towers, Kampala Road, Room 159, Level 1\n"
        . "--------------------------------\n"
        . "Type any command below in this group to get an instant live report:\n\n"
        . "• *financials* — Sales, POS cash, clinic fees, store valuation & bills\n"
        . "• *attendance* — Today's staff clock-in & clock-out report\n"
        . "• *logs* — Latest system DataLogs & audit trail\n"
        . "• *stock* — Store stock units & low-stock alerts\n"
        . "• *products* — List product codes & current stock\n"
        . "• *addstock CODE QTY* — Add stock (e.g. _addstock NL-01 20 Restock_)\n"
        . "• *stockout CODE QTY* — Deduct stock (e.g. _stockout NL-01 2_)\n"
        . "• *bills* — Bills payable status & due dates\n"
        . "• *masterclasses* — Upcoming masterclasses & events\n"
        . "• *cob* — Full Close-of-Business report right now\n"
        . "• *docs* — System manual & visual guide links\n"
        . "• *how to add stock* — Step-by-step guides (try _how to clinic_, _how to bills_, _how to email_, _how to pos_)\n"
        . "• *help* — Show this guide again";
}

function getNorwellWaDocsReply(string $rawText): string {
    $q = strtolower($rawText);
    $viewsUrl = 'https://edsonprucka.com/docs/views.html';
    $docUrl = 'https://edsonprucka.com/docs/SYSTEM_DOCUMENTATION.md';

    if (preg_match('/\b(stock|inventory|product|restock|opening)\b/', $q)) {
        return "📦 *HOW TO ADD OR ADJUST STOCK*\n"
            . "--------------------------------\n"
            . "*Option A — Right Here on WhatsApp (even if lights/power are out):*\n"
            . "1. Type *products* to view all product codes.\n"
            . "2. Type *addstock CODE QTY [note]*\n"
            . "   _Example: addstock NL-01 20 Restock_\n"
            . "3. To deduct stock, type *stockout CODE QTY [note]*.\n"
            . "4. Norland updates store balance & logs to DataLogs automatically.\n\n"
            . "*Option B — On the Admin Portal:*\n"
            . "1. Sign in at edsonprucka.com/frontend/login.html & click *Check In & Start Shift*.\n"
            . "2. Open *Inventory* in the sidebar.\n"
            . "3. Click *+* / *-* on a product row (or *Set Open* to set opening balance), confirm the dialog, and it posts straight to DataLogs.\n\n"
            . "🔗 Visual Guide: {$viewsUrl}#inventory";
    }

    if (preg_match('/\b(clinic|doctor|patient|consult|appointment|rx|prescription|dispense)\b/', $q)) {
        return "🏥 *HOW TO PROCESS CLINIC & CONSULTATIONS*\n"
            . "--------------------------------\n"
            . "1. *Book:* Client books at edsonprucka.com/frontend/clinic.html or Receptionist schedules under *Hospital & Clinic*.\n"
            . "2. *Check In & Fee:* Receptionist collects the fixed *UGX 250,000* Consultation + Full Checkup fee (marks patient *CHECKED_IN*).\n"
            . "3. *Doctor Exam:* Doctor opens *Hospital & Clinic*, records diagnosis, and submits prescription items.\n"
            . "4. *Dispense:* Manager or Super Admin clicks *Dispense*, enters check-in note, and stock is automatically deducted.\n\n"
            . "🔗 Visual Guide: {$viewsUrl}#clinic";
    }

    if (preg_match('/\b(bill|bills|rent|internet|utilit|payable)\b/', $q)) {
        return "📅 *HOW TO MANAGE BILLS PAYABLE (RENT, INTERNET, ETC.)*\n"
            . "--------------------------------\n"
            . "1. Open *Admin Portal → WhatsApp COB & Bills*.\n"
            . "2. Scroll to *Bills Payable & Automated WhatsApp Reminders*.\n"
            . "3. Enter Bill Name (e.g. _Cham Towers Rent_), Category, Amount (UGX), *Next Due Date (Calendar)*, *Months* covered (e.g. `7` for 7 months rent), and *Warn (d)*.\n"
            . "4. Click *+ Add*. Norland reminds this group before/on the due date.\n"
            . "5. When paid, click *Mark Paid* — the due date automatically advances by those months.\n\n"
            . "🔗 Visual Guide: {$viewsUrl}#whatsapp-tab";
    }

    if (preg_match('/\b(email|broadcast|campaign|blog|newsletter)\b/', $q)) {
        return "✉️ *HOW TO SEND EMAIL CAMPAIGNS (MASTERCLASSES & BLOGS)*\n"
            . "--------------------------------\n"
            . "1. Open *Admin Portal → Email Center*.\n"
            . "2. Pick *Campaign Type*, *Audience* (All, Distributors, Staff, Custom), and *Target Cluster* (ALL, Graduate, Middle Level, High Potential).\n"
            . "3. Optionally select *Which Masterclass?* or *Which Blog Post?*.\n"
            . "4. No typing needed — the system auto-curates the subject, message, CTAs, and Cham Towers store block.\n"
            . "5. Click *Send Campaign via Resend* (dispatches immediately from info@edsonprucka.com).\n\n"
            . "🔗 Visual Guide: {$viewsUrl}#email";
    }

    if (preg_match('/\b(pos|sale|checkout|cash|ewallet)\b/', $q)) {
        return "🧾 *HOW TO PROCESS COUNTER POS SALES*\n"
            . "--------------------------------\n"
            . "1. Click *Check In & Start Shift* in the top bar.\n"
            . "2. Open *POS Terminal* in the sidebar.\n"
            . "3. Add products to the cart, select *Cash Sale* or *Norland E-Wallet Pickup*, enter customer details, and complete checkout.\n"
            . "4. Stock deducts immediately and logs to DataLogs. (Financial revenue totals are visible only to Super Admin & Manager.)\n\n"
            . "🔗 Visual Guide: {$viewsUrl}#admin";
    }

    if (preg_match('/\b(shift|checkin|clock|attendance|otp|login|payroll|role)\b/', $q)) {
        return "🔐 *HOW STAFF LOGIN, SHIFTS & PAYROLL WORK*\n"
            . "--------------------------------\n"
            . "1. *Login & OTP:* Staff sign in at login.html and enter the 6-digit email OTP (only edson@norland.com is exempt).\n"
            . "2. *Start Shift:* Click *Check In & Start Shift* at the top right to activate features.\n"
            . "3. *End Shift:* Click *End Shift* when leaving (signing out also auto-ends your active shift).\n"
            . "4. *Payroll:* Super Admin / Manager opens *Payroll & Shifts* to save salary profiles, generate monthly PAYE/NSSF runs, and export CSV.\n\n"
            . "🔗 Visual Guide: {$viewsUrl}#roles";
    }

    return "📘 *NORLAND SYSTEM DOCUMENTATION*\n"
        . "--------------------------------\n"
        . "• *Visual Screens & WhatsApp Guide:*\n  {$viewsUrl}\n"
        . "• *Full Written Manual:*\n  {$docUrl}\n\n"
        . "*Ask step-by-step right here in chat:*\n"
        . "• _how to add stock_\n"
        . "• _how to process clinic_\n"
        . "• _how to manage bills_\n"
        . "• _how to use pos_\n"
        . "• _how to send email_\n"
        . "• _how shifts and payroll work_";
}

if ($action === 'wa_bot_status' && $requestMethod === 'GET') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) {
        respond(['status' => 'error', 'message' => 'Super Admin or Manager access required.'], 403);
    }
    ensureBillsPayableTable($pdo);
    $bot = callWhatsAppBot('GET', '/status');
    $bills = $pdo->query("SELECT * FROM bills_payable ORDER BY due_day ASC, id DESC")->fetchAll();
    respond([
        'status' => 'success',
        'bot_reachable' => $bot['ok'],
        'bot' => $bot['data'],
        'community_jid' => getAppSetting($pdo, 'wa_community_jid', ''),
        'community_name' => getAppSetting($pdo, 'wa_community_name', 'Edson Prucka • Norland Community'),
        'community_invite_link' => getAppSetting($pdo, 'wa_community_invite_link', ''),
        'group_jid' => getAppSetting($pdo, 'wa_norwell_group_jid', ''),
        'group_name' => getAppSetting($pdo, 'wa_norwell_group_name', 'Norland Office Operations'),
        'group_invite_link' => getAppSetting($pdo, 'wa_norwell_group_invite_link', ''),
        'mc_group_jid' => getAppSetting($pdo, 'wa_masterclass_group_jid', ''),
        'mc_group_name' => getAppSetting($pdo, 'wa_masterclass_group_name', 'Norland Masterclasses & Announcements'),
        'mc_group_invite_link' => getAppSetting($pdo, 'wa_masterclass_group_invite_link', ''),
        'cob_time_eat' => getAppSetting($pdo, 'wa_cob_time_eat', '18:00'),
        'last_cob_date' => getAppSetting($pdo, 'wa_last_cob_date', 'Not sent yet'),
        'bills' => $bills
    ]);
}

if ($action === 'wa_bot_connect' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $bot = callWhatsAppBot('POST', '/connect', []);
    respond(['status' => $bot['ok'] ? 'success' : 'error', 'bot' => $bot['data']], $bot['ok'] ? 200 : 502);
}

if ($action === 'wa_bot_logout' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $bot = callWhatsAppBot('POST', '/logout', []);
    respond(['status' => $bot['ok'] ? 'success' : 'error', 'bot' => $bot['data']], $bot['ok'] ? 200 : 502);
}

if ($action === 'wa_create_group' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $groupType = strtolower(trim($input['group_type'] ?? 'ops')) === 'masterclasses' ? 'masterclasses' : 'ops';
    $defaultName = $groupType === 'masterclasses' ? 'Norland Masterclasses & Announcements' : 'Norland Office Operations';
    $groupName = trim($input['group_name'] ?? $defaultName) ?: $defaultName;
    $phonesRaw = trim($input['phones'] ?? '');
    $phones = array_values(array_filter(preg_split('/[\s,;]+/', $phonesRaw)));
    if (empty($phones)) {
        respond(['status' => 'error', 'message' => 'Enter at least one WhatsApp phone number (e.g. 256770000000).'], 422);
    }
    $bot = callWhatsAppBot('POST', '/groups/create', [
        'name' => $groupName,
        'participants' => $phones,
        'announcement_only' => ($groupType === 'masterclasses')
    ]);
    if (!$bot['ok'] || empty($bot['data']['group_jid'])) {
        respond(['status' => 'error', 'message' => $bot['data']['message'] ?? 'Could not create WhatsApp group.'], 422);
    }
    $jid = $bot['data']['group_jid'];
    $inviteLink = trim((string)($bot['data']['invite_link'] ?? ''));
    if ($groupType === 'masterclasses') {
        setAppSetting($pdo, 'wa_masterclass_group_jid', $jid);
        setAppSetting($pdo, 'wa_masterclass_group_name', $groupName);
        if ($inviteLink !== '') setAppSetting($pdo, 'wa_masterclass_group_invite_link', $inviteLink);
        @callWhatsAppBot('POST', '/send', ['to' => $jid, 'message' => "🎓 *Welcome to {$groupName}!*\nThis channel is dedicated strictly to Norland Masterclasses, Health Seminars & Event Announcements.\nType *masterclasses* or *docs* anytime for upcoming sessions."]);
    } else {
        setAppSetting($pdo, 'wa_norwell_group_jid', $jid);
        setAppSetting($pdo, 'wa_norwell_group_name', $groupName);
        if ($inviteLink !== '') setAppSetting($pdo, 'wa_norwell_group_invite_link', $inviteLink);
        @callWhatsAppBot('POST', '/send', ['to' => $jid, 'message' => getNorwellWaGuideText()]);
    }
    logTelemetry($pdo, 'WHATSAPP_GROUP', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Created WhatsApp {$groupType} group '{$groupName}' ({$jid})", 'SUCCESS', ['group_type' => $groupType, 'group_jid' => $jid, 'invite_link' => $inviteLink, 'phones' => $phones]);
    respond(['status' => 'success', 'group_type' => $groupType, 'group_jid' => $jid, 'group_name' => $groupName, 'invite_link' => $inviteLink, 'message' => "Group '{$groupName}' created and linked!"]);
}

if ($action === 'wa_create_community' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $communityName = trim($input['community_name'] ?? 'Edson Prucka • Norland Community') ?: 'Edson Prucka • Norland Community';
    $opsName = trim($input['ops_group_name'] ?? 'Norland Office Operations') ?: 'Norland Office Operations';
    $mcName = trim($input['mc_group_name'] ?? 'Norland Masterclasses & Announcements') ?: 'Norland Masterclasses & Announcements';
    $phonesRaw = trim($input['phones'] ?? '');
    $phones = array_values(array_filter(preg_split('/[\s,;]+/', $phonesRaw)));
    $existingOps = trim(getAppSetting($pdo, 'wa_norwell_group_jid', ''));
    $existingMc = trim(getAppSetting($pdo, 'wa_masterclass_group_jid', ''));
    if (empty($phones) && ($existingOps === '' || $existingMc === '')) {
        respond(['status' => 'error', 'message' => 'Enter at least one admin WhatsApp phone number (e.g. 256770000000).'], 422);
    }

    $bot = callWhatsAppBot('POST', '/community/setup', [
        'community_name' => $communityName,
        'ops_group_name' => $opsName,
        'mc_group_name' => $mcName,
        'existing_ops_jid' => $existingOps,
        'existing_mc_jid' => $existingMc,
        'participants' => $phones
    ]);
    if (!$bot['ok'] || ($bot['data']['status'] ?? '') !== 'success') {
        respond(['status' => 'error', 'message' => $bot['data']['message'] ?? 'Could not create WhatsApp Community & groups.'], 422);
    }
    $d = $bot['data'];
    if (!empty($d['community_jid'])) {
        setAppSetting($pdo, 'wa_community_jid', $d['community_jid']);
        setAppSetting($pdo, 'wa_community_name', $communityName);
        if (!empty($d['community_invite_link'])) setAppSetting($pdo, 'wa_community_invite_link', $d['community_invite_link']);
    }
    if (!empty($d['ops_group_jid'])) {
        setAppSetting($pdo, 'wa_norwell_group_jid', $d['ops_group_jid']);
        setAppSetting($pdo, 'wa_norwell_group_name', $opsName);
        if (!empty($d['ops_invite_link'])) setAppSetting($pdo, 'wa_norwell_group_invite_link', $d['ops_invite_link']);
        if ($existingOps === '') @callWhatsAppBot('POST', '/send', ['to' => $d['ops_group_jid'], 'message' => getNorwellWaGuideText()]);
    }
    if (!empty($d['mc_group_jid'])) {
        setAppSetting($pdo, 'wa_masterclass_group_jid', $d['mc_group_jid']);
        setAppSetting($pdo, 'wa_masterclass_group_name', $mcName);
        if (!empty($d['mc_invite_link'])) setAppSetting($pdo, 'wa_masterclass_group_invite_link', $d['mc_invite_link']);
        if ($existingMc === '') {
            @callWhatsAppBot('POST', '/send', ['to' => $d['mc_group_jid'], 'message' => "🎓 *Welcome to {$mcName}!*\nPart of *{$communityName}*.\n\nThis channel is strictly for *Masterclasses, Leadership Trainings & Event Announcements*.\n👉 Share this invite link for Masterclasses only: " . ($d['mc_invite_link'] ?? '')]);
        }
    }

    logTelemetry($pdo, 'WHATSAPP_COMMUNITY', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Setup WhatsApp Community '{$communityName}' with Office Ops & Masterclasses groups", 'SUCCESS', $d);
    respond([
        'status' => 'success',
        'message' => "Community & segmented groups ready! Share invite links for Masterclasses vs. Office Operations.",
        'community' => $d
    ]);
}

if ($action === 'wa_refresh_invite_links' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $opsJid = trim(getAppSetting($pdo, 'wa_norwell_group_jid', ''));
    $mcJid = trim(getAppSetting($pdo, 'wa_masterclass_group_jid', ''));
    $commJid = trim(getAppSetting($pdo, 'wa_community_jid', ''));
    if ($opsJid !== '') {
        $r = callWhatsAppBot('GET', '/groups/' . urlencode($opsJid) . '/invite');
        if ($r['ok'] && !empty($r['data']['invite_link'])) setAppSetting($pdo, 'wa_norwell_group_invite_link', $r['data']['invite_link']);
    }
    if ($mcJid !== '') {
        $r = callWhatsAppBot('GET', '/groups/' . urlencode($mcJid) . '/invite');
        if ($r['ok'] && !empty($r['data']['invite_link'])) setAppSetting($pdo, 'wa_masterclass_group_invite_link', $r['data']['invite_link']);
    }
    if ($commJid !== '') {
        $r = callWhatsAppBot('GET', '/groups/' . urlencode($commJid) . '/invite');
        if ($r['ok'] && !empty($r['data']['invite_link'])) setAppSetting($pdo, 'wa_community_invite_link', $r['data']['invite_link']);
    }
    respond([
        'status' => 'success',
        'group_invite_link' => getAppSetting($pdo, 'wa_norwell_group_invite_link', ''),
        'mc_group_invite_link' => getAppSetting($pdo, 'wa_masterclass_group_invite_link', ''),
        'community_invite_link' => getAppSetting($pdo, 'wa_community_invite_link', ''),
        'message' => 'Invite links refreshed from WhatsApp!'
    ]);
}

if ($action === 'wa_send_announcement' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $audience = strtolower(trim($input['audience'] ?? 'masterclasses')); // masterclasses | ops | both
    $title = trim($input['title'] ?? 'Norland Announcement');
    $body = trim($input['message'] ?? '');
    if ($body === '') respond(['status' => 'error', 'message' => 'Enter an announcement message first.'], 422);

    $opsJid = trim(getAppSetting($pdo, 'wa_norwell_group_jid', ''));
    $mcJid = trim(getAppSetting($pdo, 'wa_masterclass_group_jid', ''));
    $targets = [];
    if ($audience === 'masterclasses' || $audience === 'both') {
        if ($mcJid !== '') $targets['Masterclasses & Announcements'] = $mcJid;
    }
    if ($audience === 'ops' || $audience === 'both') {
        if ($opsJid !== '') $targets['Office Operations'] = $opsJid;
    }
    if (empty($targets)) {
        respond(['status' => 'error', 'message' => 'Target WhatsApp group is not created/linked yet.'], 422);
    }

    $fullMsg = "📣 *{$title}*\n--------------------------------\n{$body}\n\n_Edson Prucka • Norland Community_";
    $sentTo = [];
    foreach ($targets as $label => $jid) {
        $res = callWhatsAppBot('POST', '/send', ['to' => $jid, 'message' => $fullMsg]);
        if ($res['ok']) $sentTo[] = $label;
    }
    if (empty($sentTo)) {
        respond(['status' => 'error', 'message' => 'Failed to send announcement. Check WhatsApp bot connection.'], 502);
    }
    logTelemetry($pdo, 'WHATSAPP_ANNOUNCEMENT', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Sent WhatsApp announcement '{$title}' to " . implode(', ', $sentTo), 'SUCCESS', ['audience' => $audience, 'sent_to' => $sentTo]);
    respond(['status' => 'success', 'sent_to' => $sentTo, 'message' => 'Announcement delivered to: ' . implode(' & ', $sentTo) . '!']);
}

if ($action === 'wa_incoming_trigger' && $requestMethod === 'POST') {
    $secret = defined('WHATSAPP_BOT_SECRET') ? trim(WHATSAPP_BOT_SECRET) : '';
    if ($secret !== '' && ($_SERVER['HTTP_X_WA_SECRET'] ?? '') !== $secret) {
        respond(['status' => 'error', 'message' => 'Unauthorized bot trigger'], 401);
    }
    $groupJid = trim($input['group_jid'] ?? '');
    $linkedJid = trim(getAppSetting($pdo, 'wa_norwell_group_jid', ''));
    $mcLinkedJid = trim(getAppSetting($pdo, 'wa_masterclass_group_jid', ''));
    $isMcGroup = ($mcLinkedJid !== '' && $groupJid === $mcLinkedJid);
    $isOpsGroup = ($linkedJid === '' || $groupJid === $linkedJid);
    if (!$isOpsGroup && !$isMcGroup) {
        respond(['status' => 'ignored', 'reply' => '']);
    }

    $rawText = trim($input['text'] ?? '');
    $parts = preg_split('/\s+/', $rawText, 3);
    $cmd = strtolower(preg_replace('/[^a-z]/i', '', $parts[0] ?? ''));
    // Masterclasses group only allows public non-sensitive commands (no financials, attendance, logs, or stock mutations)
    if ($isMcGroup && !$isOpsGroup && !in_array($cmd, ['masterclasses', 'masterclass', 'docs', 'doc', 'help', 'menu', 'guide', 'hi', 'hello', 'hey'], true)) {
        respond(['status' => 'ignored', 'reply' => '']);
    }
    $senderJid = trim($input['sender_jid'] ?? '');
    $senderPhone = preg_replace('/@.*/', '', $senderJid) ?: 'WhatsApp';
    $eatTz = new DateTimeZone('Africa/Nairobi');
    $nowEat = new DateTimeImmutable('now', $eatTz);
    $today = $nowEat->format('Y-m-d');
    $fx = defined('UGX_TO_USD_RATE') && UGX_TO_USD_RATE >= 4300 ? (float)UGX_TO_USD_RATE : 4350.0;

    if (in_array($cmd, ['docs', 'doc', 'documentation', 'manual', 'howto', 'how'], true) || ($cmd === 'guide' && count($parts) > 1)) {
        respond(['status' => 'success', 'reply' => getNorwellWaDocsReply($rawText)]);
    }

    if (in_array($cmd, ['hi', 'hello', 'hey', 'help', 'menu', 'guide', 'norland'], true)) {
        respond(['status' => 'success', 'reply' => getNorwellWaGuideText()]);
    }

    if ($cmd === 'products') {
        $prods = $pdo->query("SELECT code, name, stock_quantity FROM products ORDER BY id ASC LIMIT 30")->fetchAll();
        $lines = array_map(fn($p) => "• *{$p['code']}* — {$p['name']} ({$p['stock_quantity']} in stock)", $prods);
        $reply = "*PRODUCT CODES & STOCK*\n" . (!empty($lines) ? implode("\n", $lines) : "No products found.")
            . "\n\nTo add stock: *addstock CODE QTY* (e.g. _addstock NL-01 10_)";
        respond(['status' => 'success', 'reply' => $reply]);
    }

    if (in_array($cmd, ['addstock', 'stockin', 'stockout'], true)) {
        $isOut = ($cmd === 'stockout');
        $targetKey = trim($parts[1] ?? '');
        $qty = (int)($parts[2] ?? 0);
        // Handle "addstock CODE QTY Note..."
        $fullTokens = preg_split('/\s+/', $rawText);
        $qty = (int)($fullTokens[2] ?? 0);
        $note = count($fullTokens) > 3 ? implode(' ', array_slice($fullTokens, 3)) : ($isOut ? 'WhatsApp stock-out (power/offline desk)' : 'WhatsApp restock (power/offline desk)');

        if ($targetKey === '' || $qty <= 0) {
            respond(['status' => 'success', 'reply' => "Usage: *{$cmd} CODE QTY [note]*\nExample: _{$cmd} NL-01 20 Restock_\nType *products* to see all product codes."]);
        }

        $pStmt = $pdo->prepare("SELECT * FROM products WHERE LOWER(code) = LOWER(?) LIMIT 1");
        $pStmt->execute([$targetKey]);
        $prod = $pStmt->fetch();
        if (!$prod) {
            $mStmt = $pdo->prepare("SELECT * FROM products WHERE LOWER(name) LIKE LOWER(?) LIMIT 5");
            $mStmt->execute(['%' . $targetKey . '%']);
            $matches = $mStmt->fetchAll();
            if (count($matches) === 1) {
                $prod = $matches[0];
            } elseif (count($matches) > 1) {
                $mList = implode("\n", array_map(fn($m) => "• *{$m['code']}* — {$m['name']}", $matches));
                respond(['status' => 'success', 'reply' => "Multiple products matched '{$targetKey}'. Use the exact code:\n{$mList}"]);
            }
        }
        if (!$prod) {
            respond(['status' => 'success', 'reply' => "Product '{$targetKey}' not found. Type *products* to view exact codes."]);
        }

        $curStock = (int)$prod['stock_quantity'];
        if ($isOut && $curStock < $qty) {
            respond(['status' => 'success', 'reply' => "Cannot deduct {$qty} units of *{$prod['name']}*; only {$curStock} in stock."]);
        }

        $newStock = $isOut ? ($curStock - $qty) : ($curStock + $qty);
        $newAdded = $isOut ? (int)($prod['stock_added'] ?? 0) : ((int)($prod['stock_added'] ?? 0) + $qty);
        $newSold = $isOut ? ((int)($prod['units_sold'] ?? 0) + $qty) : (int)($prod['units_sold'] ?? 0);
        $reorder = (int)($prod['reorder_threshold'] ?? 5);
        $newStatus = $newStock <= 0 ? 'Out of Stock' : ($newStock <= $reorder ? 'Low Stock' : 'In Stock');
        $txType = $isOut ? 'STOCK_OUT' : 'STOCK_IN';
        $docRef = 'WA-' . date('Ymd-His');
        $actorLabel = "WhatsApp ({$senderPhone})";

        $pdo->prepare("UPDATE products SET stock_quantity = ?, stock_added = ?, units_sold = ?, status = ? WHERE id = ?")
            ->execute([$newStock, $newAdded, $newSold, $newStatus, $prod['id']]);
        $pdo->prepare("INSERT INTO inventory_transactions (transaction_type, product_id, product_code, product_name, quantity, document_ref, declared_qty, ocr_detected_qty, verification_status, verified_by, ocr_details_json) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'APPLIED_TO_LEDGER', ?, ?)")
            ->execute([$txType, $prod['id'], $prod['code'], $prod['name'], $qty, $docRef, $qty, $qty, $actorLabel, json_encode(['notes' => $note, 'source' => 'whatsapp_group', 'sender' => $senderPhone, 'previous_stock' => $curStock, 'new_stock' => $newStock])]);

        logTelemetry($pdo, $txType, $actorLabel, null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "{$actorLabel} recorded {$txType} {$qty}x {$prod['name']} ({$prod['code']}) • {$curStock} → {$newStock} • {$note}", 'SUCCESS', ['product_id' => $prod['id'], 'qty' => $qty, 'new_stock' => $newStock, 'source' => 'whatsapp']);

        $boMap = getPendingBackorderMap($pdo);
        $boPending = (int)($boMap[(int)$prod['id']] ?? 0);
        $boNote = (!$isOut && $boPending > 0) ? "\n• ⚠️ *Open Backorders:* {$boPending} unit(s) owed to clients — fulfill in POS!" : "";
        $verb = $isOut ? 'Deducted (-)' : 'Added (+)';
        $reply = ($isOut ? "📉 *Stock Deducted via WhatsApp*" : "✅ *Stock Added via WhatsApp*") . "\n"
            . "• Product: *{$prod['name']}* ({$prod['code']})\n"
            . "• {$verb}: *{$qty} unit(s)*\n"
            . "• Balance: {$curStock} → *{$newStock} unit(s)* ({$newStatus})\n"
            . "• Ref: `{$docRef}` • Logged to Inventory & DataLogs" . $boNote;
        respond(['status' => 'success', 'reply' => $reply]);
    }

    if ($cmd === 'cob') {
        respond(['status' => 'success', 'reply' => buildCobWhatsAppReportText($pdo)]);
    }

    if ($cmd === 'financials' || $cmd === 'financial') {
        $stToday = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_usd), 0) AS sum_usd FROM payments WHERE LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
        $stToday->execute([$today]);
        $tRow = $stToday->fetch() ?: ['cnt' => 0, 'sum_usd' => 0];
        $tUsd = round((float)$tRow['sum_usd'], 2);
        $tUgx = number_format((int)round($tUsd * $fx));

        $stPos = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'pos_cash' AND LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
        $stPos->execute([$today]);
        $posUgx = number_format((int)round((float)$stPos->fetchColumn() * $fx));

        $stCl = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'consultation' AND LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
        $stCl->execute([$today]);
        $clUgx = number_format((int)round((float)$stCl->fetchColumn() * $fx));

        $allUsd = round((float)$pdo->query("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE LOWER(status) = 'completed'")->fetchColumn(), 2);
        $allUgx = number_format((int)round($allUsd * $fx));
        $valUsd = round((float)$pdo->query("SELECT COALESCE(SUM(stock_quantity * price), 0) FROM products")->fetchColumn(), 2);
        $valUgx = number_format((int)round($valUsd * $fx));

        ensureBillsPayableTable($pdo);
        $billsTotal = (int)$pdo->query("SELECT COALESCE(SUM(amount_ugx), 0) FROM bills_payable WHERE status = 'ACTIVE'")->fetchColumn();

        $reply = "*NORLAND FINANCIALS REPORT*\n"
            . "As of {$nowEat->format('Y-m-d H:i')} EAT\n"
            . "--------------------------------\n"
            . "• *Today's Revenue:* UGX {$tUgx} (\$" . number_format($tUsd, 2) . ") across {$tRow['cnt']} tx\n"
            . "• *Today POS Cash:* UGX {$posUgx}\n"
            . "• *Today Clinic Fees:* UGX {$clUgx}\n"
            . "• *Cumulative Revenue:* UGX {$allUgx} (\$" . number_format($allUsd, 2) . ")\n"
            . "• *Store Stock Valuation:* UGX {$valUgx} (\$" . number_format($valUsd, 2) . ")\n"
            . "• *Active Bills Payable:* UGX " . number_format($billsTotal) . "\n"
            . "\nType *bills* for bill due dates or *cob* for the full report.";
        respond(['status' => 'success', 'reply' => $reply]);
    }

    if ($cmd === 'attendance') {
        ensureStaffShiftsTable($pdo);
        $st = $pdo->prepare("SELECT staff_name, role, checked_in_at, checked_out_at, duration_minutes, status FROM staff_shifts WHERE shift_date = ? ORDER BY id ASC");
        $st->execute([$today]);
        $rows = $st->fetchAll();
        if (empty($rows)) {
            respond(['status' => 'success', 'reply' => "*STAFF ATTENDANCE ({$today})*\nNo staff members have clocked in yet today."]);
        }
        $lines = [];
        foreach ($rows as $r) {
            $inT = substr((string)($r['checked_in_at'] ?? ''), 11, 5) ?: ($r['checked_in_at'] ?? '—');
            $outT = !empty($r['checked_out_at']) ? (substr((string)$r['checked_out_at'], 11, 5) ?: $r['checked_out_at']) : 'Still Active';
            $lines[] = "• *{$r['staff_name']}* ({$r['role']}), clocked in at {$inT} • Out: {$outT}";
        }
        respond(['status' => 'success', 'reply' => "*STAFF ATTENDANCE ({$today})*\n" . implode("\n", $lines)]);
    }

    if ($cmd === 'logs' || $cmd === 'log') {
        $rows = $pdo->query("SELECT event_id, category, actor_name, description, severity, created_at FROM datalogs ORDER BY id DESC LIMIT 12")->fetchAll();
        if (empty($rows)) {
            respond(['status' => 'success', 'reply' => "*LIVE NETWORK DATALOGS*\nNo system logs recorded yet."]);
        }
        $lines = [];
        foreach ($rows as $r) {
            $actor = $r['actor_name'] ?: 'System';
            $cat = $r['category'] ?: 'SYSTEM';
            $t = substr((string)($r['created_at'] ?? ''), 0, 16);
            $lines[] = "• *{$actor}*, {$cat} at {$t} — {$r['description']}";
        }
        respond(['status' => 'success', 'reply' => "*LIVE NETWORK DATALOGS (Last " . count($rows) . ")*\n" . implode("\n", $lines)]);
    }

    if ($cmd === 'stock') {
        $prods = $pdo->query("SELECT name, stock_quantity, reorder_threshold FROM products ORDER BY stock_quantity ASC")->fetchAll();
        $totalUnits = 0;
        $low = [];
        foreach ($prods as $p) {
            $q = (int)($p['stock_quantity'] ?? 0);
            $totalUnits += $q;
            if ($q <= (int)($p['reorder_threshold'] ?? 5)) $low[] = "• {$p['name']}: {$q} left";
        }
        $reply = "*STORE STOCK POSITION*\n• Total Units in Store: *" . number_format($totalUnits) . "*\n• Low/Out of Stock (" . count($low) . "):\n" . (!empty($low) ? implode("\n", array_slice($low, 0, 10)) : "• All products sufficiently stocked.");
        respond(['status' => 'success', 'reply' => $reply]);
    }

    if ($cmd === 'bills') {
        ensureBillsPayableTable($pdo);
        $bills = $pdo->query("SELECT * FROM bills_payable WHERE status = 'ACTIVE' ORDER BY next_due_date ASC, due_day ASC")->fetchAll();
        if (empty($bills)) {
            respond(['status' => 'success', 'reply' => "*BILLS PAYABLE*\nNo recurring bills configured yet."]);
        }
        $lines = [];
        foreach ($bills as $b) {
            $due = !empty($b['next_due_date']) ? "{$b['next_due_date']} ({$b['period_months']}mo)" : "Day {$b['due_day']} monthly";
            $lines[] = "• *{$b['title']}* ({$b['category']}): UGX " . number_format((int)$b['amount_ugx']) . " — Due: {$due}";
        }
        respond(['status' => 'success', 'reply' => "*BILLS PAYABLE*\n" . implode("\n", $lines)]);
    }

    if ($cmd === 'masterclasses' || $cmd === 'masterclass') {
        $lines = [];
        foreach ($pdo->query("SELECT title, event_date, venue FROM events WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC LIMIT 5")->fetchAll() as $ev) {
            $lines[] = "• *{$ev['title']}* — {$ev['event_date']} ({$ev['venue']})";
        }
        foreach ($pdo->query("SELECT title, category, target_cluster FROM videos ORDER BY id DESC LIMIT 5")->fetchAll() as $vd) {
            $lines[] = "• *{$vd['title']}* ({$vd['category']} • " . ($vd['target_cluster'] ?? 'ALL') . ")";
        }
        $reply = "*UPCOMING MASTERCLASSES & EVENTS*\n" . (!empty($lines) ? implode("\n", $lines) : "• Weekly Tuesday Masterclasses — edsonprucka.com/frontend/masterclasses.html");
        respond(['status' => 'success', 'reply' => $reply]);
    }

    respond(['status' => 'success', 'reply' => getNorwellWaGuideText()]);
}

if ($action === 'wa_add_group_members' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $targetType = strtolower(trim($input['group_type'] ?? 'ops'));
    $settingKey = $targetType === 'masterclasses' ? 'wa_masterclass_group_jid' : 'wa_norwell_group_jid';
    $jid = trim($input['group_jid'] ?? getAppSetting($pdo, $settingKey, ''));
    $phonesRaw = trim($input['phones'] ?? '');
    $phones = array_values(array_filter(preg_split('/[\s,;]+/', $phonesRaw)));
    if ($jid === '' || empty($phones)) {
        respond(['status' => 'error', 'message' => 'Group must be created first and at least one phone number entered.'], 422);
    }
    $bot = callWhatsAppBot('POST', '/groups/add', ['group_jid' => $jid, 'participants' => $phones]);
    if (!$bot['ok']) {
        respond(['status' => 'error', 'message' => $bot['data']['message'] ?? 'Could not add members to group.'], 422);
    }
    logTelemetry($pdo, 'WHATSAPP_GROUP', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Added " . count($phones) . " member(s) to Norland WhatsApp group", 'SUCCESS', ['group_jid' => $jid, 'phones' => $phones]);
    respond(['status' => 'success', 'message' => 'Participant(s) added to the Norland WhatsApp group!']);
}

if ($action === 'wa_save_settings' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $cobTime = trim($input['cob_time_eat'] ?? '18:00');
    if (!preg_match('/^\d{2}:\d{2}$/', $cobTime)) $cobTime = '18:00';
    setAppSetting($pdo, 'wa_cob_time_eat', $cobTime);
    if (isset($input['group_jid']) && trim($input['group_jid']) !== '') {
        setAppSetting($pdo, 'wa_norwell_group_jid', trim($input['group_jid']));
    }
    respond(['status' => 'success', 'cob_time_eat' => $cobTime, 'message' => "COB WhatsApp schedule saved ({$cobTime} EAT)."]);
}

if ($action === 'wa_send_cob_now' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    $jid = trim(getAppSetting($pdo, 'wa_norwell_group_jid', ''));
    if ($jid === '') {
        respond(['status' => 'error', 'message' => 'Create or link the Norland WhatsApp group first.'], 422);
    }
    $text = buildCobWhatsAppReportText($pdo);
    $bot = callWhatsAppBot('POST', '/send', ['to' => $jid, 'message' => $text]);
    if (!$bot['ok']) {
        respond(['status' => 'error', 'message' => $bot['data']['message'] ?? 'Failed to send COB report to WhatsApp group.', 'preview' => $text], 502);
    }
    $eatToday = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('Y-m-d');
    setAppSetting($pdo, 'wa_last_cob_date', $eatToday);
    logTelemetry($pdo, 'WHATSAPP_COB', $user['name'], $user['norland_id'], $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Sent COB WhatsApp report to Norland group ({$jid})", 'SUCCESS', ['group_jid' => $jid]);
    respond(['status' => 'success', 'message' => 'COB report & Bills Payable reminders sent to Norland WhatsApp group!', 'preview' => $text]);
}

if ($action === 'save_bill_payable' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    ensureBillsPayableTable($pdo);
    $id = (int)($input['id'] ?? 0);
    $title = trim($input['title'] ?? '');
    $category = trim($input['category'] ?? 'Utilities') ?: 'Utilities';
    $amountUgx = max(0, (int)($input['amount_ugx'] ?? 0));
    $nextDueDate = trim($input['next_due_date'] ?? '');
    if ($nextDueDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDueDate)) $nextDueDate = '';
    $periodMonths = max(1, min(60, (int)($input['period_months'] ?? 1)));
    $dueDay = $nextDueDate !== '' ? (int)substr($nextDueDate, 8, 2) : max(1, min(31, (int)($input['due_day'] ?? 1)));
    $remDays = max(0, min(30, (int)($input['remind_days_before'] ?? 3)));
    $notes = trim($input['notes'] ?? '');
    if ($title === '') respond(['status' => 'error', 'message' => 'Bill title is required (e.g. Office Rent).'], 422);

    if ($id > 0) {
        $pdo->prepare("UPDATE bills_payable SET title = ?, category = ?, amount_ugx = ?, due_day = ?, next_due_date = ?, period_months = ?, remind_days_before = ?, notes = ? WHERE id = ?")
            ->execute([$title, $category, $amountUgx, $dueDay, $nextDueDate ?: null, $periodMonths, $remDays, $notes, $id]);
    } else {
        $pdo->prepare("INSERT INTO bills_payable (title, category, amount_ugx, due_day, next_due_date, period_months, remind_days_before, notes, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE')")
            ->execute([$title, $category, $amountUgx, $dueDay, $nextDueDate ?: null, $periodMonths, $remDays, $notes]);
    }
    respond(['status' => 'success', 'message' => "Bill '{$title}' saved."]);
}

if ($action === 'mark_bill_paid' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    ensureBillsPayableTable($pdo);
    $id = (int)($input['id'] ?? 0);
    $eatTz = new DateTimeZone('Africa/Nairobi');
    $curMonth = (new DateTimeImmutable('now', $eatTz))->format('Y-m');
    $stB = $pdo->prepare("SELECT next_due_date, period_months FROM bills_payable WHERE id = ? LIMIT 1");
    $stB->execute([$id]);
    $bill = $stB->fetch();
    $nextDue = trim((string)($bill['next_due_date'] ?? ''));
    $periodM = max(1, (int)($bill['period_months'] ?? 1));
    if ($nextDue !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDue)) {
        $newDue = (new DateTimeImmutable($nextDue, $eatTz))->modify("+{$periodM} months")->format('Y-m-d');
        $pdo->prepare("UPDATE bills_payable SET last_paid_month = ?, next_due_date = ? WHERE id = ?")->execute([$curMonth, $newDue, $id]);
        respond(['status' => 'success', 'message' => "Marked paid! Next due date advanced +{$periodM} month(s) to {$newDue}."]);
    }
    $pdo->prepare("UPDATE bills_payable SET last_paid_month = ? WHERE id = ?")->execute([$curMonth, $id]);
    respond(['status' => 'success', 'message' => "Marked bill paid for {$curMonth}."]);
}

if ($action === 'delete_bill_payable' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    if (!canViewFinancialData($user)) respond(['status' => 'error', 'message' => 'Unauthorized'], 403);
    ensureBillsPayableTable($pdo);
    $id = (int)($input['id'] ?? 0);
    $pdo->prepare("DELETE FROM bills_payable WHERE id = ?")->execute([$id]);
    respond(['status' => 'success', 'message' => 'Bill removed.']);
}

function ensureTestimonialsTable(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $autoInc = $driver === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS testimonials (
            id {$autoInc},
            person_name VARCHAR(160) NOT NULL,
            person_role VARCHAR(180) DEFAULT '',
            image_url TEXT,
            story TEXT NOT NULL,
            product_code VARCHAR(64) DEFAULT '',
            product_name VARCHAR(200) DEFAULT '',
            created_by VARCHAR(140) DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

if ($action === 'testimonials' && $requestMethod === 'GET') {
    ensureTestimonialsTable($pdo);
    $rows = $pdo->query("SELECT id, person_name, person_role, image_url, story, product_code, product_name, created_at FROM testimonials ORDER BY id DESC LIMIT 100")->fetchAll();
    respond(['status' => 'success', 'testimonials' => $rows]);
}

if ($action === 'save_testimonial' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required.'], 403);
    }
    ensureTestimonialsTable($pdo);

    $personName = trim($input['person_name'] ?? '');
    $personRole = trim($input['person_role'] ?? '');
    $story = trim($input['story'] ?? '');
    $productCode = trim($input['product_code'] ?? '');
    $productName = trim($input['product_name'] ?? '');
    $imageUrl = trim($input['image_url'] ?? '');
    $imageBase64 = trim($input['image_base64'] ?? '');

    if ($personName === '' || $story === '') {
        respond(['status' => 'error', 'message' => 'Person name and story are required.'], 400);
    }

    $wordCount = count(preg_split('/\s+/u', trim($story), -1, PREG_SPLIT_NO_EMPTY));
    if ($wordCount > 500) {
        respond(['status' => 'error', 'message' => "Story exceeds 500 words ({$wordCount} words). Please keep it within 500 words."], 400);
    }

    if ($imageBase64 !== '' && preg_match('#^data:image/(png|jpe?g|webp|gif);base64,(.+)$#i', $imageBase64, $m)) {
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        $bin = base64_decode($m[2], true);
        if ($bin === false || strlen($bin) > 6 * 1024 * 1024) {
            respond(['status' => 'error', 'message' => 'Invalid image or file exceeds 6MB limit.'], 400);
        }
        $dir = __DIR__ . '/uploads/testimonials';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $fname = 'tm_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $fname, $bin) !== false) {
            $imageUrl = './uploads/testimonials/' . $fname;
        }
    }

    $stmt = $pdo->prepare("INSERT INTO testimonials (person_name, person_role, image_url, story, product_code, product_name, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$personName, $personRole, $imageUrl, $story, $productCode, $productName, $user['name'] ?? 'Admin']);
    $newId = (int)$pdo->lastInsertId();

    logTelemetry($pdo, 'TESTIMONIAL', $user['name'] ?? 'Admin', $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Published testimonial for {$personName}", 'INFO', ['testimonial_id' => $newId, 'product_code' => $productCode]);
    respond(['status' => 'success', 'id' => $newId, 'image_url' => $imageUrl, 'message' => 'Testimonial published successfully.']);
}

if ($action === 'delete_testimonial' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required.'], 403);
    }
    ensureTestimonialsTable($pdo);
    $id = (int)($input['id'] ?? 0);
    $pdo->prepare("DELETE FROM testimonials WHERE id = ?")->execute([$id]);
    respond(['status' => 'success', 'message' => 'Testimonial removed.']);
}

function ensureHallOfExcellenceTable(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $autoInc = $driver === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS hall_of_excellence (
            id {$autoInc},
            awardee_name VARCHAR(160) NOT NULL,
            award_title VARCHAR(200) NOT NULL,
            quarter_label VARCHAR(64) NOT NULL,
            chapter VARCHAR(120) DEFAULT '',
            image_url TEXT,
            is_current TINYINT(1) NOT NULL DEFAULT 1,
            created_by VARCHAR(140) DEFAULT '',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
}

if ($action === 'hall_of_excellence' && $requestMethod === 'GET') {
    ensureHallOfExcellenceTable($pdo);
    $rows = $pdo->query("SELECT id, awardee_name, award_title, quarter_label, chapter, image_url, is_current, created_at FROM hall_of_excellence ORDER BY is_current DESC, id DESC LIMIT 200")->fetchAll();
    respond(['status' => 'success', 'awardees' => $rows]);
}

if ($action === 'save_hall_awardee' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required.'], 403);
    }
    ensureHallOfExcellenceTable($pdo);

    $name = trim($input['awardee_name'] ?? '');
    $award = trim($input['award_title'] ?? '');
    $quarter = trim($input['quarter_label'] ?? '');
    $chapter = trim($input['chapter'] ?? '');
    $isCurrent = isset($input['is_current']) ? (int)((bool)$input['is_current']) : 1;
    $imageUrl = trim($input['image_url'] ?? '');
    $imageBase64 = trim($input['image_base64'] ?? '');

    if ($name === '' || $award === '' || $quarter === '') {
        respond(['status' => 'error', 'message' => 'Awardee name, excellence award, and quarter are required.'], 400);
    }

    if ($imageBase64 !== '' && preg_match('#^data:image/(png|jpe?g|webp|gif);base64,(.+)$#i', $imageBase64, $m)) {
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
        $bin = base64_decode($m[2], true);
        if ($bin === false || strlen($bin) > 6 * 1024 * 1024) {
            respond(['status' => 'error', 'message' => 'Invalid image or file exceeds 6MB limit.'], 400);
        }
        $dir = __DIR__ . '/uploads/excellence';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $fname = 'hall_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
        if (@file_put_contents($dir . '/' . $fname, $bin) !== false) {
            $imageUrl = './uploads/excellence/' . $fname;
        }
    }

    $stmt = $pdo->prepare("INSERT INTO hall_of_excellence (awardee_name, award_title, quarter_label, chapter, image_url, is_current, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$name, $award, $quarter, $chapter, $imageUrl, $isCurrent, $user['name'] ?? 'Admin']);
    $newId = (int)$pdo->lastInsertId();

    logTelemetry($pdo, 'HALL_OF_EXCELLENCE', $user['name'] ?? 'Admin', $user['norland_id'] ?? null, $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1', "Awarded {$name} ({$award} • {$quarter})", 'INFO', ['awardee_id' => $newId]);
    respond(['status' => 'success', 'id' => $newId, 'image_url' => $imageUrl, 'message' => "{$name} added to Hall of Excellence."]);
}

if ($action === 'toggle_hall_awardee_status' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required.'], 403);
    }
    ensureHallOfExcellenceTable($pdo);
    $id = (int)($input['id'] ?? 0);
    $isCurrent = isset($input['is_current']) ? (int)((bool)$input['is_current']) : 0;
    $pdo->prepare("UPDATE hall_of_excellence SET is_current = ? WHERE id = ?")->execute([$isCurrent, $id]);
    respond(['status' => 'success', 'message' => $isCurrent ? 'Moved to Current Quarter Honorees.' : 'Archived to Previous Awardees.']);
}

if ($action === 'archive_hall_quarter' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required.'], 403);
    }
    ensureHallOfExcellenceTable($pdo);
    $pdo->exec("UPDATE hall_of_excellence SET is_current = 0 WHERE is_current = 1");
    respond(['status' => 'success', 'message' => 'All current quarter awardees moved to Previous Awardees archive.']);
}

if ($action === 'delete_hall_awardee' && $requestMethod === 'POST') {
    $user = getAuthenticatedUser($pdo);
    $role = strtolower($user['role'] ?? '');
    if (!$user || !in_array($role, ['superadmin', 'admin', 'manager'], true)) {
        respond(['status' => 'error', 'message' => 'Admin or Manager access required.'], 403);
    }
    ensureHallOfExcellenceTable($pdo);
    $id = (int)($input['id'] ?? 0);
    $pdo->prepare("DELETE FROM hall_of_excellence WHERE id = ?")->execute([$id]);
    respond(['status' => 'success', 'message' => 'Awardee removed.']);
}

if ($action === 'logout') {
    $token = getBearerToken();
    $u = getAuthenticatedUser($pdo);
    if ($u && isStaffRole($u['role'] ?? '')) {
        @endActiveShiftForUser($pdo, $u, 'Auto-ended on Sign Out');
    }
    if ($token) {
        $stmt = $pdo->prepare("DELETE FROM user_sessions WHERE token = ?");
        $stmt->execute([$token]);
    }
    respond(['status' => 'success']);
}

respond(['status' => 'error', 'message' => 'Unknown API action.'], 404);
