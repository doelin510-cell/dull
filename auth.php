<?php
// auth.php - Endpoint Login, Daftar Akun, Role Admin & Kode Referral HalimPay
ini_set('display_errors', '0');
error_reporting(E_ALL);

date_default_timezone_set('Asia/Jakarta');

ob_start();
if (session_status() === PHP_SESSION_NONE) {
    $sessionLifetime = 60 * 60 * 24 * 7; // 7 hari
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');

    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/db_config.php';

function sendAuthJson(array $payload, int $httpCode = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($httpCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function hpNormalizeRole(?string $role): string {
    $clean = strtolower(trim((string)$role));
    return in_array($clean, ['user', 'admin'], true) ? $clean : 'user';
}

function hpSyncAuthSession(array $userRow): void {
    $id   = (int)($userRow['id'] ?? 0);
    $name = (string)($userRow['name'] ?? 'Pengguna');
    $role = hpNormalizeRole($userRow['role'] ?? 'user');

    $_SESSION['halimpay_user_id']       = $id;
    $_SESSION['halimpay_user_name']     = $name;
    $_SESSION['halimpay_user_role']     = $role;
    $_SESSION['halimpay_last_activity'] = time();
    $_SESSION['user_id']                = $id;
}

function ensureUsersTable(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            identifier VARCHAR(120) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role VARCHAR(20) NOT NULL DEFAULT 'user',
            referral_code VARCHAR(24) NOT NULL UNIQUE,
            referred_by_code VARCHAR(24) NULL DEFAULT NULL,
            balance BIGINT NOT NULL DEFAULT 0,
            points INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_referred_by (referred_by_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $colsStmt = $pdo->query("SHOW COLUMNS FROM halimpay_users");
    $cols = [];
    while ($col = $colsStmt->fetch(PDO::FETCH_ASSOC)) {
        if (!empty($col['Field'])) {
            $cols[strtolower((string)$col['Field'])] = true;
        }
    }

    if (!isset($cols['role'])) {
        $pdo->exec("ALTER TABLE halimpay_users ADD COLUMN role VARCHAR(20) NOT NULL DEFAULT 'user' AFTER password_hash");
    }
}

function generateUniqueReferralCode(PDO $pdo): string {
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $code = 'HP';
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $stmt = $pdo->prepare("SELECT id FROM halimpay_users WHERE referral_code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
        if (!$stmt->fetch()) {
            return $code;
        }
    }
    return 'HP' . strtoupper(bin2hex(random_bytes(3)));
}

function countReferrals(PDO $pdo, string $referralCode): int {
    if ($referralCode === '') {
        return 0;
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM halimpay_users WHERE referred_by_code = :code");
    $stmt->execute([':code' => $referralCode]);
    return (int)$stmt->fetchColumn();
}

function formatUserResponse(PDO $pdo, array $row): array {
    $refCode = (string)($row['referral_code'] ?? '');
    $role    = hpNormalizeRole($row['role'] ?? 'user');
    return [
        'id'               => (int)($row['id'] ?? 0),
        'name'             => (string)($row['name'] ?? ''),
        'identifier'       => (string)($row['identifier'] ?? ''),
        'role'             => $role,
        'referral_code'    => $refCode,
        'referred_by_code' => (string)($row['referred_by_code'] ?? ''),
        'referral_count'   => countReferrals($pdo, $refCode),
    ];
}

if (empty($dbReady) || !($pdo instanceof PDO)) {
    sendAuthJson([
        'status'  => false,
        'message' => 'Koneksi database gagal: ' . (string)($dbError ?? 'Tidak diketahui'),
    ], 500);
}

try {
    ensureUsersTable($pdo);
} catch (Throwable $e) {
    sendAuthJson([
        'status'  => false,
        'message' => 'Gagal menyiapkan tabel akun: ' . $e->getMessage(),
    ], 500);
}

$action = strtolower(trim((string)($_GET['action'] ?? 'me')));

if ($action === 'me') {
    $userId = (int)($_SESSION['halimpay_user_id'] ?? $_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        sendAuthJson(['status' => true, 'logged_in' => false, 'user' => null]);
    }

    $stmt = $pdo->prepare("SELECT id, name, identifier, role, referral_code, referred_by_code FROM halimpay_users WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!is_array($user)) {
        unset(
            $_SESSION['halimpay_user_id'],
            $_SESSION['halimpay_user_name'],
            $_SESSION['halimpay_user_role'],
            $_SESSION['halimpay_last_activity'],
            $_SESSION['user_id']
        );
        sendAuthJson(['status' => true, 'logged_in' => false, 'user' => null]);
    }

    hpSyncAuthSession($user);

    sendAuthJson([
        'status'    => true,
        'logged_in' => true,
        'user'      => formatUserResponse($pdo, $user),
    ]);
}

if ($action === 'logout') {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'] ?? '/',
            $params['domain'] ?? '',
            (bool)($params['secure'] ?? false),
            (bool)($params['httponly'] ?? true)
        );
    }
    session_destroy();
    sendAuthJson(['status' => true, 'message' => 'Berhasil keluar dari akun.']);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendAuthJson(['status' => false, 'message' => 'Metode request harus POST.'], 405);
}

$rawInput = (string)file_get_contents('php://input');
$body = json_decode($rawInput, true);
if (!is_array($body)) {
    $body = $_POST;
}

if ($action === 'register') {
    $name       = trim((string)($body['name'] ?? ''));
    $identifier = strtolower(trim((string)($body['identifier'] ?? '')));
    $password   = (string)($body['password'] ?? '');
    $refInput   = strtoupper(trim((string)($body['referral_code'] ?? '')));

    if ($name === '' || $identifier === '' || $password === '') {
        sendAuthJson(['status' => false, 'message' => 'Nama, No. HP / Email / Username, dan password wajib diisi.'], 400);
    }

    if (strlen($password) < 6) {
        sendAuthJson(['status' => false, 'message' => 'Password minimal 6 karakter.'], 400);
    }

    $checkStmt = $pdo->prepare("SELECT id FROM halimpay_users WHERE identifier = :identifier LIMIT 1");
    $checkStmt->execute([':identifier' => $identifier]);
    if ($checkStmt->fetch()) {
        sendAuthJson(['status' => false, 'message' => 'No. HP / Email / Username tersebut sudah terdaftar.'], 409);
    }

    $validReferredBy = null;
    if ($refInput !== '') {
        $refStmt = $pdo->prepare("SELECT referral_code FROM halimpay_users WHERE referral_code = :ref LIMIT 1");
        $refStmt->execute([':ref' => $refInput]);
        $foundRef = $refStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($foundRef)) {
            sendAuthJson(['status' => false, 'message' => 'Kode referral tidak ditemukan. Kosongkan jika tidak punya.'], 400);
        }
        $validReferredBy = (string)$foundRef['referral_code'];
    }

    $myReferralCode = generateUniqueReferralCode($pdo);
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $ins = $pdo->prepare("
        INSERT INTO halimpay_users (name, identifier, password_hash, role, referral_code, referred_by_code)
        VALUES (:name, :identifier, :password_hash, 'user', :referral_code, :referred_by_code)
    ");
    $ins->execute([
        ':name'             => $name,
        ':identifier'       => $identifier,
        ':password_hash'    => $hash,
        ':referral_code'    => $myReferralCode,
        ':referred_by_code' => $validReferredBy,
    ]);

    $newId = (int)$pdo->lastInsertId();
    $getStmt = $pdo->prepare("SELECT id, name, identifier, role, referral_code, referred_by_code FROM halimpay_users WHERE id = :id LIMIT 1");
    $getStmt->execute([':id' => $newId]);
    $createdUser = $getStmt->fetch(PDO::FETCH_ASSOC);

    session_regenerate_id(true);
    hpSyncAuthSession(is_array($createdUser) ? $createdUser : ['id' => $newId, 'name' => $name, 'role' => 'user']);

    sendAuthJson([
        'status'  => true,
        'message' => 'Akun berhasil dibuat. Kode referral Anda: ' . $myReferralCode,
        'user'    => is_array($createdUser) ? formatUserResponse($pdo, $createdUser) : null,
    ]);
}

if ($action === 'login') {
    $identifier = strtolower(trim((string)($body['identifier'] ?? '')));
    $password   = (string)($body['password'] ?? '');

    if ($identifier === '' || $password === '') {
        sendAuthJson(['status' => false, 'message' => 'No. HP / Email / Username dan password wajib diisi.'], 400);
    }

    $stmt = $pdo->prepare("SELECT id, name, identifier, password_hash, role, referral_code, referred_by_code FROM halimpay_users WHERE identifier = :identifier LIMIT 1");
    $stmt->execute([':identifier' => $identifier]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!is_array($user) || !password_verify($password, (string)($user['password_hash'] ?? ''))) {
        sendAuthJson(['status' => false, 'message' => 'Akun atau password salah.'], 401);
    }

    session_regenerate_id(true);
    hpSyncAuthSession($user);

    sendAuthJson([
        'status'  => true,
        'message' => 'Berhasil masuk ke akun HalimPay.',
        'user'    => formatUserResponse($pdo, $user),
    ]);
}

sendAuthJson(['status' => false, 'message' => 'Action autentikasi tidak dikenali.'], 400);
