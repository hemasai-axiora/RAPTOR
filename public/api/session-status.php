<?php
// Session Status API Endpoint
require_once dirname(dirname(__DIR__)) . '/app/config/config.php';

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

$gcMaxLifetime = max(43200, defined('SESSION_TIMEOUT') ? (int) SESSION_TIMEOUT : 1800);
@ini_set('session.gc_maxlifetime', (string) $gcMaxLifetime);

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'domain' => '',
    'secure' => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode([
        'success' => false,
        'is_expired' => false,
        'show_popup' => false,
        'remaining_seconds' => 0
    ]);
    exit();
}

if (isset($_SESSION['last_activity']) && defined('SESSION_TIMEOUT') && (time() - (int) $_SESSION['last_activity'] > SESSION_TIMEOUT)) {
    session_unset();
    session_destroy();
    echo json_encode([
        'success' => false,
        'is_expired' => true,
        'show_popup' => false,
        'remaining_seconds' => 0
    ]);
    exit();
}

if (empty($_SESSION['session_expiry'])) {
    $_SESSION['login_time'] = date('Y-m-d H:i:s');
    $_SESSION['session_expiry'] = date('Y-m-d H:i:s', time() + (10 * 3600));
}

$nowTs = time();
$expiryTs = strtotime($_SESSION['session_expiry']);
$remainingSec = $expiryTs - $nowTs;
$showPopup = ($remainingSec <= 0 && $remainingSec >= -300);

// Refresh inactivity timer when explicit keepalive ping arrives during active 10h shift
if ($remainingSec > 0 && (!empty($_GET['keepalive']) || !empty($_POST['keepalive']))) {
    $_SESSION['last_activity'] = $nowTs;
}

echo json_encode([
    'success' => true,
    'session_expiry' => $_SESSION['session_expiry'],
    'server_now' => date('Y-m-d H:i:s', $nowTs),
    'remaining_seconds' => $remainingSec,
    'popup_grace_seconds' => 300,
    'show_popup' => $showPopup,
    'is_expired' => ($remainingSec < -300)
]);
exit();
