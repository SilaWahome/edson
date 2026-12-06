<?php
// config.php – central configuration for the Norland dashboard
// -------------------------------------------------------------------
// Database connection settings (adjust to your environment)
define('DB_HOST', 'localhost');
define('DB_NAME', 'norland_dashboard');
define('DB_USER', 'root');
define('DB_PASS', ''); // WAMP default – change if you set a password

// Norland API configuration – fill with real values
define('NORLAND_API_BASE', 'https://api.norland.com'); // placeholder
define('NORLAND_CLIENT_ID', 'YOUR_CLIENT_ID');
define('NORLAND_CLIENT_SECRET', 'YOUR_CLIENT_SECRET');
define('NORLAND_REDIRECT_URI', 'http://localhost/prucka-site/callback.php'); // Adjust if you use a sub‑path

// Helper to read from .env if present
if (!function_exists('getEnvValue')) {
    function getEnvValue(string $key, string $default = ''): string {
        static $envData = null;
        if ($envData === null) {
            $envData = [];
            $envPath = __DIR__ . '/.env';
            if (file_exists($envPath)) {
                $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                foreach ($lines as $line) {
                    $line = trim($line);
                    if ($line === '' || str_starts_with($line, '#')) continue;
                    if (str_contains($line, '=')) {
                        [$k, $v] = explode('=', $line, 2);
                        $envData[trim($k)] = trim(trim($v), '"\'');
                    }
                }
            }
        }
        return $_ENV[$key] ?? $_SERVER[$key] ?? $envData[$key] ?? $default;
    }
}

// Google OAuth 2.0 Settings
define('GOOGLE_CLIENT_ID', getEnvValue('GOOGLE_CLIENT_ID', 'your-google-client-id.apps.googleusercontent.com'));
define('GOOGLE_CLIENT_SECRET', getEnvValue('GOOGLE_CLIENT_SECRET', ''));
define('GOOGLE_REDIRECT_URI', getEnvValue('GOOGLE_REDIRECT_URI', 'http://localhost/prucka-site/frontend/login.html'));

// Paystack Payment Gateway Settings (USD)
define('PAYSTACK_PUBLIC_KEY', getEnvValue('PAYSTACK_PUBLIC_KEY', 'pk_test_norwell_paystack_usd'));
define('PAYSTACK_SECRET_KEY', getEnvValue('PAYSTACK_SECRET_KEY', 'sk_test_norwell_paystack_usd'));
define('PAYSTACK_CURRENCY', getEnvValue('PAYSTACK_CURRENCY', 'USD'));

// ioTec Payment Gateway Settings (Mobile Money & Card in USD)
define('IOTECH_CLIENT_ID', getEnvValue('IOTECH_CLIENT_ID', 'iotec_client_norwell'));
define('IOTECH_CLIENT_SECRET', getEnvValue('IOTECH_CLIENT_SECRET', 'iotec_secret_norwell'));
define('IOTECH_WALLET_ID', getEnvValue('IOTECH_WALLET_ID', ''));
define('IOTECH_AUTH_URL', getEnvValue('IOTECH_AUTH_URL', 'https://id.iotec.io/connect/token'));
define('IOTECH_API_BASE', getEnvValue('IOTECH_API_BASE', 'https://pay.iotec.io/api'));
define('IOTECH_CURRENCY', getEnvValue('IOTECH_CURRENCY', 'USD'));

// Resend Email Settings (Event Ticket Delivery)
define('RESEND_API_KEY', getEnvValue('RESEND_API_KEY', ''));
define('RESEND_FROM_EMAIL', getEnvValue('RESEND_FROM_EMAIL', 'Edson Prucka <info@edsonprucka.com>'));

// Store Delivery & WhatsApp Order Routing
define('UG_DELIVERY_FEE_UGX', (int)getEnvValue('UG_DELIVERY_FEE_UGX', '10000'));
define('UGX_TO_USD_RATE', (float)getEnvValue('UGX_TO_USD_RATE', '4350'));
define('WHATSAPP_ORDER_NUMBER', getEnvValue('WHATSAPP_ORDER_NUMBER', '254700100100'));
define('WHATSAPP_BOT_URL', getEnvValue('WHATSAPP_BOT_URL', 'http://127.0.0.1:3001'));
define('WHATSAPP_BOT_SECRET', getEnvValue('WHATSAPP_BOT_SECRET', ''));

// Session settings – keep it simple for now
if (php_sapi_name() !== 'cli' && session_status() === PHP_SESSION_NONE) {
    @session_start();
}
?>
