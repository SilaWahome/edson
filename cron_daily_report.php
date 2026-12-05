<?php
/**
 * cron_daily_report.php - Automated 7:00 AM EAT (Africa/Nairobi) Executive Report
 * Run every minute via cron regardless of server system timezone:
 *   * * * * * php /www/wwwroot/edsonprucka.com/cron_daily_report.php >/dev/null 2>&1
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/db_setup.php';
require_once __DIR__ . '/config.php';

$pdo = getDbConnection();

function sendResendEmailCron(string $to, string $subject, string $html): array {
    $apiKey = defined('RESEND_API_KEY') ? trim(RESEND_API_KEY) : '';
    $from = defined('RESEND_FROM_EMAIL') ? trim(RESEND_FROM_EMAIL) : 'Norwell Global <tickets@norwell.com>';
    if ($apiKey === '' || str_contains(strtolower($apiKey), 'norwell') || str_contains(strtolower($apiKey), 'placeholder')) {
        return ['sent' => false, 'reason' => 'Resend API key not configured'];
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

$eatTz = new DateTimeZone('Africa/Nairobi');
$nowEat = new DateTimeImmutable('now', $eatTz);
$eatToday = $nowEat->format('Y-m-d');
$eatYesterday = $nowEat->modify('-1 day')->format('Y-m-d');
$eatTime = $nowEat->format('H:i');

if ($eatTime < '07:00') {
    echo "Skipped: before 07:00 EAT ({$eatTime})\n";
    exit(0);
}

$pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(80) PRIMARY KEY, setting_value TEXT DEFAULT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
$st = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'last_eat_report_date' LIMIT 1");
$st->execute();
if ((string)$st->fetchColumn() === $eatToday) {
    echo "Already sent for {$eatToday}\n";
    exit(0);
}

$stEmail = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'superadmin_report_email' LIMIT 1");
$stEmail->execute();
$superEmail = trim((string)$stEmail->fetchColumn());
if ($superEmail === '' || !filter_var($superEmail, FILTER_VALIDATE_EMAIL)) {
    $superEmail = trim((string)$pdo->query("SELECT email FROM distributors WHERE LOWER(role) = 'superadmin' OR norland_id = 'NL-778201' ORDER BY id ASC LIMIT 1")->fetchColumn());
}
if ($superEmail === '') $superEmail = 'edson@norwell.com';

$fxRate = defined('UGX_TO_USD_RATE') && UGX_TO_USD_RATE >= 4300 ? (float)UGX_TO_USD_RATE : 4350.0;
$stOrders = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total_usd), 0) AS sum_usd FROM product_orders WHERE LOWER(payment_status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
$stOrders->execute([$eatYesterday]);
$ord = $stOrders->fetch() ?: ['cnt' => 0, 'sum_usd' => 0];
$yestOrders = (int)$ord['cnt'];
$yestSalesUsd = round((float)$ord['sum_usd'], 2);
$yestSalesUgx = (int)round($yestSalesUsd * $fxRate);

$stSig = $pdo->prepare("SELECT COUNT(*) FROM distributors WHERE SUBSTR(created_at, 1, 10) = ?");
$stSig->execute([$eatYesterday]);
$yestSignups = (int)$stSig->fetchColumn();

$activeProds = $pdo->query("SELECT code, name, stock_quantity, reorder_threshold, price FROM products WHERE LOWER(COALESCE(status, 'In Stock')) NOT IN ('inactive', 'disabled', 'off')")->fetchAll();
$totalUnits = 0;
$totalVal = 0.0;
$lowList = [];
foreach ($activeProds as $p) {
    $q = (int)$p['stock_quantity'];
    $t = (int)($p['reorder_threshold'] ?: 15);
    $totalUnits += $q;
    $totalVal += ($q * (float)$p['price']);
    if ($q <= $t) $lowList[] = "{$p['name']} ({$p['code']}): {$q} left";
}
$lowHtml = empty($lowList) ? '<li>All active products are well stocked.</li>' : implode('', array_map(fn($x) => '<li>' . htmlspecialchars($x) . '</li>', array_slice($lowList, 0, 10)));

$subject = "Norwell Daily 7:00 AM EAT Report — {$eatYesterday} Sales & Closing Stock";
$html = "<div style='font-family:Arial,sans-serif;max-width:640px;margin:0 auto;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden'><div style='background:#0f172a;color:#fff;padding:18px 22px'><h2 style='margin:0'>Daily 7:00 AM EAT Operations Report</h2><p style='margin:4px 0 0;font-size:12px;color:#cbd5e1'>EAT Date: {$eatToday} • Yesterday: {$eatYesterday}</p></div><div style='padding:20px 22px;font-size:13px;color:#1e293b'><p><strong>Completed Sales:</strong> {$yestOrders} orders • \$" . number_format($yestSalesUsd, 2) . " (UGX " . number_format($yestSalesUgx) . ")</p><p><strong>New Signups:</strong> {$yestSignups}</p><p><strong>Closing Stock:</strong> " . number_format($totalUnits) . " units • \$" . number_format($totalVal, 2) . "</p><p><strong>Low Stock Alerts (" . count($lowList) . "):</strong></p><ul>{$lowHtml}</ul></div></div>";

$res = sendResendEmailCron($superEmail, $subject, $html);
echo json_encode(['eat_today' => $eatToday, 'recipient' => $superEmail, 'result' => $res]) . "\n";
if (!empty($res['sent'])) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->prepare("INSERT OR REPLACE INTO app_settings (setting_key, setting_value, updated_at) VALUES ('last_eat_report_date', ?, CURRENT_TIMESTAMP)")->execute([$eatToday]);
    } else {
        $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES ('last_eat_report_date', ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP")->execute([$eatToday]);
    }
}
