<?php
// Raptor CRM Configuration
//
// Values are read from environment variables first (set these on the VPS via
// Apache SetEnv, a .env loader, or the shell), falling back to sensible local
// Docker defaults. Never commit real production credentials — set them in the
// server environment. See config.sample.php for the full list.

// Automatically load .env if present
$envFile = dirname(dirname(__DIR__)) . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (strpos($line, '=') !== false) {
            list($envKey, $envVal) = explode('=', $line, 2);
            $envKey = trim($envKey);
            $envVal = trim($envVal, " \t\n\r\0\x0B\"'");
            if (getenv($envKey) === false) {
                putenv("{$envKey}={$envVal}");
                $_ENV[$envKey] = $envVal;
            }
        }
    }
}

if (!function_exists('env')) {
    /** Read an env var with a default. */
    function env(string $key, $default = null) {
        $val = getenv($key);
        return ($val === false || $val === '') ? $default : $val;
    }
}

// Database Settings
$configuredDbHost = env('DB_HOST', 'db');
if ($configuredDbHost === 'db' && gethostbyname('db') === 'db') {
    $configuredDbHost = '127.0.0.1';
}
define('DB_HOST', $configuredDbHost);
define('DB_USER', env('DB_USER', 'raptor_user'));
define('DB_PASS', env('DB_PASS', 'RaptorProd@2026!'));
define('DB_NAME', env('DB_NAME', 'raptor_crm_db'));

// App Paths & URLs
define('APPROOT', dirname(dirname(__FILE__)));

$host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? null;
if ($host) {
    if (strpos($host, ',') !== false) {
        $host = trim(explode(',', $host)[0]);
    }
    $protocol = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
    if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
        $protocol = 'https';
    }
    $script_name = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = dirname($script_name);
    $dir = ($dir === '\\' || $dir === '/') ? '' : $dir;
    $detected_urlroot = $protocol . '://' . $host . $dir;
    define('URLROOT', $detected_urlroot);
} else {
    $defaultHost = (file_exists('/var/www/raptor') || env('APP_ENV') === 'production')
        ? 'https://www.agsraptor.com/public'
        : 'http://localhost:8080/public';
    define('URLROOT', env('URLROOT', env('APP_URL', $defaultHost)));
}
define('SITENAME', env('SITENAME', 'RAPTOR'));
define('APP_VERSION', env('APP_VERSION', '2.2.0'));

// Environment: 'development' shows errors, 'production' hides them.
define('APP_ENV', env('APP_ENV', 'development'));

// Sentry Error Monitoring & Performance Tracing
define('SENTRY_DSN', env('SENTRY_DSN', ''));
define('SENTRY_TRACES_SAMPLE_RATE', (float) env('SENTRY_TRACES_SAMPLE_RATE', 1.0));
define('SENTRY_PROFILES_SAMPLE_RATE', (float) env('SENTRY_PROFILES_SAMPLE_RATE', 1.0));
define('SENTRY_SSL_VERIFY', filter_var(env('SENTRY_SSL_VERIFY', DIRECTORY_SEPARATOR !== '\\'), FILTER_VALIDATE_BOOLEAN));
define('SENTRY_ENVIRONMENT', env('SENTRY_ENVIRONMENT', APP_ENV));

// Session Settings
define('SESSION_TIMEOUT', (int) env('SESSION_TIMEOUT', 1800)); // 30 minutes in seconds

// File storage (selfies, proof uploads). STORAGE_PATH is a private directory
// OUTSIDE the web root; files are served through a controlled endpoint, never
// linked directly. On a VPS point this at e.g. /var/raptor/storage.
define('STORAGE_PATH', env('STORAGE_PATH', APPROOT . '/../storage'));
define('MAX_UPLOAD_BYTES', (int) env('MAX_UPLOAD_BYTES', 5 * 1024 * 1024)); // 5 MB

// S3-compatible cloud storage settings
define('STORAGE_PROVIDER', env('STORAGE_PROVIDER', 'local')); // 'local' or 's3'
define('S3_BUCKET', env('S3_BUCKET', 'app-frontend-hosting-dev-847013096108'));
define('S3_REGION', env('S3_REGION', 'us-east-1'));

// Mail & SMTP Settings (Used for Automated Payslip PDF Emailing & System Alerts)
define('MAIL_DRIVER', env('MAIL_DRIVER', 'smtp'));
define('SMTP_HOST', env('SMTP_HOST', ''));
define('SMTP_PORT', (int) env('SMTP_PORT', 587));
define('SMTP_USER', env('SMTP_USER', ''));
define('SMTP_PASS', env('SMTP_PASS', ''));
define('SMTP_ENCRYPTION', env('SMTP_ENCRYPTION', 'tls'));
define('SMTP_FROM_EMAIL', env('SMTP_FROM_EMAIL', 'accounts@axioraglobalsolutions.com'));
define('SMTP_FROM_NAME', env('SMTP_FROM_NAME', 'Axiora Global Solutions'));

// Error display driven by environment.
error_reporting(E_ALL);
ini_set('display_errors', '1');

/**
 * Timezone Helpers
 */
// Define canonical app timezone — India Standard Time (IST, UTC+5:30)
define('APP_TIMEZONE', env('APP_TIMEZONE', 'Asia/Kolkata'));

if (!function_exists('getUserTimezone')) {
    function getUserTimezone(): string {
        // Always use IST as the application timezone
        return APP_TIMEZONE;
    }
}
date_default_timezone_set(APP_TIMEZONE);


if (!function_exists('formatToLocalTime')) {
    function formatToLocalTime($datetime, $format = 'Y-m-d H:i:s'): string {
        if (empty($datetime)) return '';
        try {
            $targetTz = new DateTimeZone(APP_TIMEZONE); // Asia/Kolkata (IST, UTC+5:30)
            if (is_numeric($datetime)) {
                $dt = new DateTime();
                $dt->setTimestamp((int)$datetime);
                $dt->setTimezone($targetTz);
                return $dt->format($format);
            }
            if (is_string($datetime) && (strpos($datetime, 'Z') !== false || strpos($datetime, '+') !== false)) {
                $dt = new DateTime($datetime);
                $dt->setTimezone($targetTz);
                return $dt->format($format);
            }
            // Parse datetime string in APP_TIMEZONE (Asia/Kolkata)
            $dt = new DateTime($datetime, $targetTz);
            return $dt->format($format);
        } catch (Exception $e) {
            return $datetime;
        }
    }
}

if (!function_exists('parseLocalToUtc')) {
    function parseLocalToUtc($localDatetimeString): string {
        if (empty($localDatetimeString)) return '';
        try {
            $localTz = getUserTimezone();
            $dt = new DateTime($localDatetimeString, new DateTimeZone($localTz));
            $dt->setTimezone(new DateTimeZone('UTC'));
            return $dt->format('Y-m-d H:i:s');
        } catch (Exception $e) {
            return $localDatetimeString;
        }
    }
}
