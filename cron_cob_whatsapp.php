<?php
/**
 * cron_cob_whatsapp.php - Automated Close-of-Business (COB) & Bills Payable WhatsApp Report
 * Run every minute via cron regardless of server timezone:
 *   * * * * * /usr/local/lsws/lsphp84/bin/lsphp -q /www/wwwroot/edsonprucka.com/cron_cob_whatsapp.php >/dev/null 2>&1
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/db_setup.php';
require_once __DIR__ . '/config.php';

$pdo = getDbConnection();
$pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(80) PRIMARY KEY, setting_value TEXT DEFAULT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");

function getWaSetting(PDO $pdo, string $key, string $default = ''): string {
    $st = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = ? LIMIT 1");
    $st->execute([$key]);
    $v = $st->fetchColumn();
    return ($v !== false && $v !== null && $v !== '') ? (string)$v : $default;
}

function setWaSetting(PDO $pdo, string $key, string $val): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'sqlite') {
        $pdo->prepare("INSERT OR REPLACE INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP)")->execute([$key, $val]);
    } else {
        $pdo->prepare("INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP")->execute([$key, $val]);
    }
}

$eatTz = new DateTimeZone('Africa/Nairobi');
$nowEat = new DateTimeImmutable('now', $eatTz);
$eatToday = $nowEat->format('Y-m-d');
$eatTime = $nowEat->format('H:i');

$cobTime = getWaSetting($pdo, 'wa_cob_time_eat', '18:00');
if ($eatTime < $cobTime) {
    echo "Skipped: before {$cobTime} EAT (now {$eatTime})\n";
    exit(0);
}

if (getWaSetting($pdo, 'wa_last_cob_date', '') === $eatToday) {
    echo "Already sent COB WhatsApp report for {$eatToday}\n";
    exit(0);
}

$groupJid = trim(getWaSetting($pdo, 'wa_norwell_group_jid', ''));
if ($groupJid === '') {
    echo "Skipped: Norwell WhatsApp group JID not configured yet.\n";
    exit(0);
}

$fx = defined('UGX_TO_USD_RATE') && UGX_TO_USD_RATE >= 4300 ? (float)UGX_TO_USD_RATE : 4350.0;

$stPay = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_usd), 0) AS sum_usd FROM payments WHERE LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
$stPay->execute([$eatToday]);
$pay = $stPay->fetch() ?: ['cnt' => 0, 'sum_usd' => 0];
$salesCount = (int)$pay['cnt'];
$salesUsd = round((float)$pay['sum_usd'], 2);
$salesUgx = number_format((int)round($salesUsd * $fx));

$stPos = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'pos_cash' AND LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
$stPos->execute([$eatToday]);
$posCashUgx = number_format((int)round((float)$stPos->fetchColumn() * $fx));

$stClinicPay = $pdo->prepare("SELECT COALESCE(SUM(amount_usd), 0) FROM payments WHERE item_type = 'consultation' AND LOWER(status) = 'completed' AND SUBSTR(created_at, 1, 10) = ?");
$stClinicPay->execute([$eatToday]);
$clinicUgx = number_format((int)round((float)$stClinicPay->fetchColumn() * $fx));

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
$stIn->execute([$eatToday]);
$inToday = (int)$stIn->fetchColumn();
$stOut = $pdo->prepare("SELECT COALESCE(SUM(quantity), 0) FROM inventory_transactions WHERE transaction_type = 'STOCK_OUT' AND SUBSTR(created_at, 1, 10) = ?");
$stOut->execute([$eatToday]);
$outToday = (int)$stOut->fetchColumn();

$stVis = $pdo->prepare("SELECT COUNT(*) FROM medical_appointments WHERE SUBSTR(scheduled_at, 1, 10) = ? OR SUBSTR(created_at, 1, 10) = ?");
$stVis->execute([$eatToday, $eatToday]);
$visitsToday = (int)$stVis->fetchColumn();
$pendingRx = (int)$pdo->query("SELECT COUNT(*) FROM medical_prescriptions WHERE status = 'PENDING_DISPENSE'")->fetchColumn();

$dueLines = [];
try {
    $curMonth = $nowEat->format('Y-m');
    $curDay = (int)$nowEat->format('j');
    $bills = $pdo->query("SELECT * FROM bills_payable WHERE status = 'ACTIVE' ORDER BY next_due_date ASC, due_day ASC")->fetchAll();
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
} catch (Throwable $e) {
    // bills_payable not initialized yet
}

$shiftLines = [];
try {
    $stShifts = $pdo->prepare("SELECT staff_name, role, checked_in_at, checked_out_at, status FROM staff_shifts WHERE shift_date = ? ORDER BY id ASC");
    $stShifts->execute([$eatToday]);
    foreach ($stShifts->fetchAll() as $sh) {
        $inT = substr((string)($sh['checked_in_at'] ?? ''), 11, 5) ?: ($sh['checked_in_at'] ?? '—');
        $outT = !empty($sh['checked_out_at']) ? (substr((string)$sh['checked_out_at'], 11, 5) ?: $sh['checked_out_at']) : 'Active';
        $shiftLines[] = "• *{$sh['staff_name']}* ({$sh['role']}): In {$inT} • Out {$outT}";
    }
} catch (Throwable $e) {}

$mcLines = [];
try {
    foreach ($pdo->query("SELECT title, event_date, venue FROM events WHERE COALESCE(is_active, 1) = 1 ORDER BY id DESC LIMIT 3")->fetchAll() as $ev) {
        $mcLines[] = "• *{$ev['title']}* — {$ev['event_date']} ({$ev['venue']})";
    }
} catch (Throwable $e) {}
try {
    foreach ($pdo->query("SELECT title, category, target_cluster FROM videos ORDER BY id DESC LIMIT 3")->fetchAll() as $vd) {
        $cl = $vd['target_cluster'] ?? 'ALL';
        $mcLines[] = "• *{$vd['title']}* ({$vd['category']} • {$cl})";
    }
} catch (Throwable $e) {}

$msg = "*NORWELL COB OPERATIONS REPORT*\n";
$msg .= "Date: {$eatToday} (EAT) | Cham Towers Rm 159\n";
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
$msg .= "\n_Edson Prucka • Norwell Automated Ops_";

$base = rtrim(defined('WHATSAPP_BOT_URL') ? WHATSAPP_BOT_URL : 'http://127.0.0.1:3001', '/');
$secret = defined('WHATSAPP_BOT_SECRET') ? trim(WHATSAPP_BOT_SECRET) : '';
$ch = curl_init($base . '/send');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 15);
$headers = ['Content-Type: application/json'];
if ($secret !== '') $headers[] = 'X-WA-Secret: ' . $secret;
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['to' => $groupJid, 'message' => $msg]));
$res = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($code >= 200 && $code < 300) {
    setWaSetting($pdo, 'wa_last_cob_date', $eatToday);
    echo "Sent COB WhatsApp report to {$groupJid}\n";
} else {
    echo "Failed sending COB WhatsApp report (HTTP {$code}): {$res}\n";
    exit(1);
}
