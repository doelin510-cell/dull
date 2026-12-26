<?php
// api.php - Backend API HalimPay (Kompatibel PHP 7.3+ / 8.x, Asia/Jakarta)
date_default_timezone_set('Asia/Jakarta');
ob_start();

$sessionLifetime = 60 * 60 * 24 * 7;
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
    || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

ini_set('display_errors', '0');
error_reporting(E_ALL);

// ============================================================
// 1. KONEKSI DATABASE
// ============================================================
if (is_file(__DIR__ . '/db_config.php')) {
    require_once __DIR__ . '/db_config.php';
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    $DB_HOST = getenv('HP_DB_HOST') ?: '127.0.0.1';
    $DB_NAME = getenv('HP_DB_NAME') ?: 'halimpay';
    $DB_USER = getenv('HP_DB_USER') ?: 'root';
    $DB_PASS = getenv('HP_DB_PASS') ?: '';

    $pdo     = null;
    $dbReady = false;
    $dbError = '';

    try {
        $dsn = "mysql:host={$DB_HOST};dbname={$DB_NAME};charset=utf8mb4";
        $pdo = new PDO($dsn, $DB_USER, $DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $dbReady = true;
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
        error_log('HalimPay DB connection error: ' . $dbError);
        $pdo     = null;
        $dbReady = false;
    }
} else {
    $dbReady = true;
    $dbError = '';
}

// ============================================================
// 2. HELPER UMUM, MARGIN, QRIS & STATUS
// ============================================================
function hpColumnExists(PDO $pdo, $table, $column)
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = :tbl
          AND COLUMN_NAME = :col
    ");
    $stmt->execute([
        ':tbl' => (string)$table,
        ':col' => (string)$column,
    ]);
    return ((int)$stmt->fetchColumn()) > 0;
}

function hpEnsureColumn(PDO $pdo, $table, $column, $definitionSql)
{
    if (!hpColumnExists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definitionSql}");
    }
}

function hpTrxColumns(PDO $pdo)
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $allowed = [
        'id', 'trx_code', 'ref_id', 'user_id', 'category', 'sku',
        'product_name', 'target_number', 'target', 'base_price', 'sell_price',
        'price', 'payment_method', 'payment_status', 'status', 'trx_status',
        'serial_number', 'sn', 'raw_response', 'created_at', 'updated_at',
    ];
    $cols = [];
    try {
        $rows = $pdo->query("
            SELECT COLUMN_NAME
            FROM INFORMATION_SCHEMA.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'halimpay_transactions'
        ")->fetchAll(PDO::FETCH_COLUMN);

        $existing = array_flip(array_map('strtolower', is_array($rows) ? $rows : []));
        foreach ($allowed as $c) {
            if (isset($existing[strtolower($c)])) {
                $cols[$c] = true;
            }
        }
    } catch (Throwable $ignored) {
    }

    $cache = $cols;
    return $cache;
}

function hpSafeUtf8($str)
{
    $s = (string)$str;
    return function_exists('mb_convert_encoding')
        ? mb_convert_encoding($s, 'UTF-8', 'UTF-8')
        : $s;
}

function hpSafeSubstr($str, $start, $length)
{
    $s = hpSafeUtf8($str);
    return function_exists('mb_substr')
        ? mb_substr($s, (int)$start, (int)$length, 'UTF-8')
        : substr($s, (int)$start, (int)$length);
}

function hpIsInCutOff($startTime, $endTime)
{
    $start = trim((string)$startTime);
    $end   = trim((string)$endTime);
    if ($start === '' || $end === '' || !preg_match('/^\d{1,2}:\d{1,2}/', $start) || !preg_match('/^\d{1,2}:\d{1,2}/', $end)) {
        return false;
    }

    $sp     = explode(':', $start);
    $ep     = explode(':', $end);
    $sMin   = ((int)$sp[0]) * 60 + (int)$sp[1];
    $eMin   = ((int)$ep[0]) * 60 + (int)$ep[1];
    $nowMin = ((int)date('G')) * 60 + (int)date('i');

    if ($sMin === $eMin) {
        return false;
    }
    return ($sMin < $eMin)
        ? ($nowMin >= $sMin && $nowMin <= $eMin)
        : ($nowMin >= $sMin || $nowMin <= $eMin);
}

function hpJsonResponse($statusCode, array $payload)
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code((int)$statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    $flags = JSON_UNESCAPED_UNICODE;
    if (defined('JSON_INVALID_UTF8_SUBSTITUTE')) {
        $flags |= JSON_INVALID_UTF8_SUBSTITUTE;
    }
    $out = json_encode($payload, $flags);
    echo ($out !== false) ? $out : json_encode(['status' => false, 'message' => 'HalimPay: Gagal memproses respons JSON API.']);
    exit;
}

function hpNormalizeApiMode($raw)
{
    $mode = strtolower(trim((string)$raw));
    return in_array($mode, ['prod', 'production', 'live'], true) ? 'production' : 'development';
}

function hpNormalizeProviderStatus($rawStatus, $rc = '')
{
    $s    = strtoupper(trim((string)$rawStatus));
    $code = trim((string)$rc);

    if ($code === '00' || $code === '0') {
        return 'SUKSES';
    }
    if (in_array($code, [
        '02', '06', '07', '14', '40', '41', '42', '43', '44', '45', '47', '49',
        '50', '51', '52', '53', '54', '55', '56', '57', '58', '59', '60', '61',
        '62', '63', '64', '65', '66', '67', '68', '69', '70', '71', '72', '73',
        '74', '83', '84', '85', '86'
    ], true)) {
        return 'GAGAL';
    }

    if (preg_match('/\b(SUKSES|SUCCESS|OK|BERHASIL|DONE|COMPLETED|SELESAI|PAID|SETTLED)\b/', $s)) {
        return 'SUKSES';
    }
    if (preg_match('/\b(GAGAL|FAILED|FAIL|ERROR|BATAL|REFUND|CANCELLED|CANCELED|EXPIRED)\b/', $s)) {
        return 'GAGAL';
    }
    return 'PENDING';
}

function hpTranslateDigiflazzError($rc, $rawMsg = '')
{
    $code = trim((string)$rc);
    $msg  = trim((string)$rawMsg);

    $map = [
        '01' => 'Koneksi ke server provider sedang timeout. Silakan cek riwayat HalimPay beberapa saat lagi.',
        '02' => 'Transaksi gagal diproses oleh operator tujuan. Silakan coba kembali di HalimPay.',
        '40' => 'Format permintaan transaksi di HalimPay tidak sesuai. Silakan ulangi dari awal.',
        '41' => 'Validasi sistem HalimPay gagal (signature). Silakan hubungi CS HalimPay.',
        '42' => 'Transaksi belum dapat diproses oleh sistem HalimPay. Silakan coba beberapa saat lagi.',
        '43' => 'Produk yang dipilih tidak ditemukan atau sedang tidak aktif di HalimPay.',
        '44' => 'Saldo sistem HalimPay tidak mencukupi. Silakan hubungi CS HalimPay.',
        '45' => 'Akses server HalimPay belum terdaftar. Silakan hubungi CS HalimPay.',
        '47' => 'Transaksi ditolak karena batas pemakaian tercapai. Silakan coba lagi nanti di HalimPay.',
        '49' => 'Kode transaksi (Ref ID) duplikat di HalimPay. Silakan ulangi pemesanan.',
        '50' => 'Stok produk sedang kosong atau transaksi masih dalam proses di HalimPay.',
        '51' => 'Nomor tujuan yang dimasukkan diblokir atau tidak aktif. Periksa kembali di HalimPay.',
        '52' => 'Nomor tujuan tidak sesuai dengan operator produk yang dipilih di HalimPay.',
        '53' => 'Produk sedang tidak tersedia di server penyedia HalimPay.',
        '54' => 'Nomor tujuan salah atau tidak terdaftar. Silakan periksa kembali di HalimPay.',
        '55' => 'Produk sedang mengalami gangguan atau cut off sementara di HalimPay.',
        '58' => 'Layanan sedang memasuki jadwal cut off harian. Silakan coba kembali nanti di HalimPay.',
        '60' => 'Tagihan sudah lunas atau data pelanggan tidak ditemukan di HalimPay.',
        '62' => 'Nomor tujuan sedang dalam masa tenggang atau tidak valid. Cek kembali di HalimPay.',
    ];

    if ($code !== '' && isset($map[$code])) {
        return $map[$code];
    }
    if ($msg !== '') {
        return (stripos($msg, 'halimpay') !== false) ? $msg : ('HalimPay: ' . $msg);
    }
    return 'Transaksi belum dapat diproses oleh HalimPay saat ini. Silakan coba beberapa saat lagi.';
}

function hpLoadCategoryMarginRules(PDO $pdo)
{
    $rules = [];
    try {
        if (!(bool)$pdo->query("SHOW TABLES LIKE 'halimpay_category_margins'")->fetchColumn()) {
            return $rules;
        }
        $rows = $pdo->query("SELECT cat_key, tier_low, tier_mid, tier_high, round_step FROM halimpay_category_margins")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = strtolower(trim((string)($r['cat_key'] ?? '')));
            if ($k === '') continue;
            $rs = (int)($r['round_step'] ?? 0);
            $rules[$k] = [
                'tier_low'   => (int)($r['tier_low'] ?? 800),
                'tier_mid'   => (int)($r['tier_mid'] ?? 1200),
                'tier_high'  => (int)($r['tier_high'] ?? 2000),
                'round_step' => in_array($rs, [0, 500, 1000], true) ? $rs : 0,
            ];
        }
    } catch (Throwable $ignored) {
    }
    return $rules;
}

function hpComputeFinalSellPrice($basePrice, $customMargin, array $cfg, $fallbackSellPrice = 0, $catKey = '', array $catRules = [])
{
    $basePrice = max(0, (int)$basePrice);
    if ($basePrice <= 0) {
        return max(0, (int)$fallbackSellPrice);
    }

    if (!empty($cfg['margin_enabled'])) {
        return max(0, $basePrice + (int)($cfg['margin'] ?? 0));
    }

    $ck = strtolower(trim((string)$catKey));
    if ($ck !== '' && isset($catRules[$ck])) {
        $rule = $catRules[$ck];
        if ($basePrice < 10000) {
            $appliedMargin = (int)$rule['tier_low'];
        } elseif ($basePrice <= 30000) {
            $appliedMargin = (int)$rule['tier_mid'];
        } else {
            $appliedMargin = (int)$rule['tier_high'];
        }

        $rawTarget = max(0, $basePrice + $appliedMargin);
        $roundStep = (int)$rule['round_step'];
        return ($roundStep > 0 && $rawTarget > 0)
            ? (int)(ceil($rawTarget / $roundStep) * $roundStep)
            : $rawTarget;
    }

    $usedMargin = ($customMargin !== false && $customMargin !== null && $customMargin !== '')
        ? (int)$customMargin
        : 0;
    return max(0, $basePrice + $usedMargin);
}

function hpQrisCrc16($payload)
{
    $crc = 0xFFFF;
    $len = strlen((string)$payload);
    for ($i = 0; $i < $len; $i++) {
        $crc ^= (ord($payload[$i]) << 8);
        for ($bit = 0; $bit < 8; $bit++) {
            $crc = (($crc & 0x8000) !== 0)
                ? (($crc << 1) ^ 0x1021) & 0xFFFF
                : ($crc << 1) & 0xFFFF;
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

function hpBuildLockedQrisString($baseQris, $amount)
{
    $qris   = trim((string)$baseQris);
    $amount = (int)$amount;
    if ($qris === '' || $amount <= 0) {
        return $qris;
    }

    $body = $qris;
    if (strlen($qris) >= 8) {
        $tailTagPos = strrpos($qris, '6304');
        if ($tailTagPos !== false && $tailTagPos === strlen($qris) - 8) {
            $body = substr($qris, 0, $tailTagPos);
        }
    }

    $len      = strlen($body);
    $idx      = 0;
    $tlv      = [];
    $validTlv = true;

    while ($idx + 4 <= $len) {
        $tag       = substr($body, $idx, 2);
        $valLenStr = substr($body, $idx + 2, 2);
        if (!ctype_digit($valLenStr)) {
            $validTlv = false;
            break;
        }
        $valLen   = (int)$valLenStr;
        $valStart = $idx + 4;
        if ($valStart + $valLen > $len) {
            $validTlv = false;
            break;
        }
        $val = substr($body, $valStart, $valLen);
        if ($tag !== '63') {
            $tlv[] = [$tag, $val];
        }
        $idx = $valStart + $valLen;
    }

    if (!$validTlv || empty($tlv)) {
        return $qris;
    }

    $amtStr     = (string)$amount;
    $amtLen     = str_pad((string)strlen($amtStr), 2, '0', STR_PAD_LEFT);
    $rebuilt    = '';
    $inserted54 = false;

    foreach ($tlv as $pair) {
        $t = $pair[0];
        $v = $pair[1];
        if (!$inserted54 && (int)$t >= 58) {
            $rebuilt   .= '54' . $amtLen . $amtStr;
            $inserted54 = true;
        }
        $rebuilt .= $t . str_pad((string)strlen($v), 2, '0', STR_PAD_LEFT) . $v;
    }
    if (!$inserted54) {
        $rebuilt .= '54' . $amtLen . $amtStr;
    }

    $toSign = $rebuilt . '6304';
    return $toSign . hpQrisCrc16($toSign);
}

function hpLoadQrisConfig(PDO $pdo)
{
    $cfg = [
        'qris_string' => '',
        'poster_img'  => '',
        'overlay_box' => '{"top":31.5,"left":21.5,"width":57,"height":42.5}',
    ];
    try {
        $stmt = $pdo->query("SELECT shopee_qris_string, qris_template_image, qris_overlay_box FROM qrssetting WHERE id = 1 LIMIT 1");
        $row  = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        if (is_array($row)) {
            $cfg['qris_string'] = trim((string)($row['shopee_qris_string'] ?? ''));
            $relImg = ltrim((string)($row['qris_template_image'] ?? ''), '/');
            if ($relImg !== '' && file_exists(__DIR__ . '/' . $relImg)) {
                $cfg['poster_img'] = $relImg;
            }
            if (!empty($row['qris_overlay_box'])) {
                $cfg['overlay_box'] = (string)$row['qris_overlay_box'];
            }
        }
    } catch (Throwable $ignored) {
    }
    return $cfg;
}

// ============================================================
// 3. PEMETAAN KATEGORI & BRAND (DINAMIS DARI DATABASE)
// ============================================================
function hpMapCategory($raw, $extra = '')
{
    $cat = strtolower(trim((string)$raw));
    $all = strtolower(trim((string)$raw . ' ' . (string)$extra));

    if ($all === '') {
        return 'pulsa';
    }

    if ($cat !== '') {
        if (strpos($cat, 'pascabayar') !== false || strpos($cat, 'pasca') !== false || strpos($cat, 'tagihan') !== false) return 'pasca';
        if (strpos($cat, 'sms') !== false || strpos($cat, 'telepon') !== false || strpos($cat, 'telpon') !== false || strpos($cat, 'voice') !== false) return 'paket_sms_telepon';
        if (strpos($cat, 'masa aktif') !== false || strpos($cat, 'masaaktif') !== false || strpos($cat, 'active period') !== false) return 'masaaktif';
        if (strpos($cat, 'e-money') !== false || strpos($cat, 'ewallet') !== false || strpos($cat, 'e-wallet') !== false || strpos($cat, 'saldo') !== false) return 'ewallet';
        if (strpos($cat, 'pln') !== false || strpos($cat, 'token') !== false || strpos($cat, 'listrik') !== false) return 'pln';
        if (strpos($cat, 'data') !== false || strpos($cat, 'kuota') !== false || strpos($cat, 'internet') !== false) return 'data';
        if (strpos($cat, 'game') !== false || strpos($cat, 'voucher') !== false) return 'game';
        if (strpos($cat, 'pulsa') !== false) return 'pulsa';
    }

    if (preg_match('/\b(sms|telepon|telpon|telp|nelpon|voice|bicara)\b/', $all)) return 'paket_sms_telepon';
    if (strpos($all, 'masa aktif') !== false || strpos($all, 'masaaktif') !== false || strpos($all, 'active period') !== false) return 'masaaktif';
    if (preg_match('/(e-money|ewallet|e-wallet|saldo|dana|gopay|ovo|shopeepay|shopee|spay|linkaja)/', $all)) return 'ewallet';

    $isTelkomPasca = (strpos($all, 'telkom') !== false && strpos($all, 'telkomsel') === false && strpos($all, 'pulsa') === false);
    if (strpos($all, 'pasca') !== false || strpos($all, 'tagihan') !== false || strpos($all, 'pdam') !== false || strpos($all, 'bpjs') !== false || $isTelkomPasca) return 'pasca';

    if (strpos($all, 'pln') !== false || strpos($all, 'token') !== false || strpos($all, 'listrik') !== false) return 'pln';
    if (strpos($all, 'data') !== false || strpos($all, 'kuota') !== false || strpos($all, 'internet') !== false) return 'data';
    if (strpos($all, 'game') !== false || strpos($all, 'voucher') !== false || strpos($all, 'diamond') !== false) return 'game';

    return 'pulsa';
}

function hpLoadDynamicCategories(PDO $pdo)
{
    $cats = [];
    if (!(bool)$pdo->query("SHOW TABLES LIKE 'halimpay_category_icons'")->fetchColumn()) {
        return $cats;
    }
    $rows = $pdo->query("SELECT cat_key, label_name FROM halimpay_category_icons ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $k = strtolower(trim((string)($r['cat_key'] ?? '')));
        $l = strtolower(trim((string)($r['label_name'] ?? '')));
        if ($k !== '') {
            $cats[$k] = $l;
        }
    }
    return $cats;
}

function hpMatchCategoryKeyword($catKey, $labelName, $haystack)
{
    $hay   = strtolower((string)$haystack);
    $key   = strtolower((string)$catKey);
    $label = strtolower((string)$labelName);

    if ($key !== '' && $key !== 'all' && strpos($hay, $key) !== false) return true;
    if ($label !== '' && strpos($hay, $label) !== false) return true;

    $rawWords  = preg_split('/[^a-z0-9]+/', $key . ' ' . $label);
    $skipWords = ['dan', 'atau', 'paket', 'paktet', 'layanan', 'produk', 'bayar', 'tagihan', 'all', 'semua', 'the'];
    foreach ($rawWords as $w) {
        if (strlen($w) >= 3 && !in_array($w, $skipWords, true) && strpos($hay, $w) !== false) {
            return true;
        }
    }

    if (strpos($key . ' ' . $label, 'sms') !== false || strpos($key . ' ' . $label, 'tel') !== false) {
        foreach (['sms', 'telepon', 'telpon', 'telp', 'nelpon', 'voice', 'bicara'] as $kw) {
            if (strpos($hay, $kw) !== false) return true;
        }
    }
    if (strpos($key . ' ' . $label, 'masa') !== false || strpos($key . ' ' . $label, 'aktif') !== false) {
        foreach (['masa aktif', 'masaaktif', 'active period'] as $kw) {
            if (strpos($hay, $kw) !== false) return true;
        }
    }
    return false;
}

function hpMatchBrandFilter($filterBrand, $brandHay)
{
    $fb = strtolower(trim((string)$filterBrand));
    if ($fb === '') {
        return true;
    }

    $hay = strtolower(trim((string)$brandHay));
    if (strpos($hay, $fb) !== false) {
        return true;
    }

    // Normalisasi karakter pemisah (contoh: "by.u" == "byu", "go-pay" == "gopay")
    $normFb  = preg_replace('/[^a-z0-9]+/', '', $fb);
    $normHay = preg_replace('/[^a-z0-9]+/', '', $hay);

    return ($normFb !== '' && strpos($normHay, $normFb) !== false);
}

// ============================================================
// 4. SCHEMA DATABASE & KONFIGURASI API
// ============================================================
function hpEnsureTables(PDO $pdo)
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL DEFAULT 'Pengguna',
            identifier VARCHAR(120) NOT NULL DEFAULT '',
            password_hash VARCHAR(255) NOT NULL DEFAULT '',
            role VARCHAR(24) NOT NULL DEFAULT 'user',
            referral_code VARCHAR(32) NOT NULL DEFAULT '',
            balance BIGINT NOT NULL DEFAULT 0,
            points BIGINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_identifier (identifier)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS digiflazz_config (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(120) NOT NULL DEFAULT '',
            api_key VARCHAR(255) NOT NULL DEFAULT '',
            production_key VARCHAR(255) NOT NULL DEFAULT '',
            dev_username VARCHAR(120) NOT NULL DEFAULT '',
            dev_api_key VARCHAR(255) NOT NULL DEFAULT '',
            webhook_secret VARCHAR(255) NOT NULL DEFAULT '',
            api_mode VARCHAR(24) NOT NULL DEFAULT 'development',
            margin INT NOT NULL DEFAULT 1500,
            margin_enabled TINYINT(1) NOT NULL DEFAULT 1,
            logo_url VARCHAR(255) NOT NULL DEFAULT 'logo-halimpay.png',
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    hpEnsureColumn($pdo, 'digiflazz_config', 'production_key', "VARCHAR(255) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'digiflazz_config', 'dev_username', "VARCHAR(120) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'digiflazz_config', 'dev_api_key', "VARCHAR(255) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'digiflazz_config', 'webhook_secret', "VARCHAR(255) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'digiflazz_config', 'api_mode', "VARCHAR(24) NOT NULL DEFAULT 'development'");
    hpEnsureColumn($pdo, 'digiflazz_config', 'margin_enabled', "TINYINT(1) NOT NULL DEFAULT 1");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_category_margins (
            cat_key VARCHAR(64) NOT NULL PRIMARY KEY,
            margin_value INT NOT NULL DEFAULT 0,
            tier_low INT NOT NULL DEFAULT 800,
            tier_mid INT NOT NULL DEFAULT 1200,
            tier_high INT NOT NULL DEFAULT 2000,
            round_step INT NOT NULL DEFAULT 500,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_products (
            id INT(10) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sku VARCHAR(80) NOT NULL,
            cat_key VARCHAR(32) NOT NULL DEFAULT 'pulsa',
            category_raw VARCHAR(100) NOT NULL DEFAULT '',
            type VARCHAR(60) NOT NULL DEFAULT 'Umum',
            brand VARCHAR(100) NOT NULL DEFAULT '',
            seller_name VARCHAR(100) NOT NULL DEFAULT '',
            name VARCHAR(160) NOT NULL,
            description TEXT NULL,
            base_price BIGINT(20) NOT NULL DEFAULT 0,
            admin_margin INT(11) NULL DEFAULT NULL,
            sell_price BIGINT(20) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            start_cut_off VARCHAR(16) NOT NULL DEFAULT '',
            end_cut_off VARCHAR(16) NOT NULL DEFAULT '',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_sku (sku),
            KEY idx_cat_status (cat_key, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    hpEnsureColumn($pdo, 'halimpay_products', 'cat_key', "VARCHAR(32) NOT NULL DEFAULT 'pulsa'");
    hpEnsureColumn($pdo, 'halimpay_products', 'category_raw', "VARCHAR(100) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'halimpay_products', 'type', "VARCHAR(60) NOT NULL DEFAULT 'Umum'");
    hpEnsureColumn($pdo, 'halimpay_products', 'brand', "VARCHAR(100) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'halimpay_products', 'seller_name', "VARCHAR(100) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'halimpay_products', 'description', "TEXT NULL");
    hpEnsureColumn($pdo, 'halimpay_products', 'base_price', "BIGINT(20) NOT NULL DEFAULT 0");
    hpEnsureColumn($pdo, 'halimpay_products', 'admin_margin', "INT(11) NULL DEFAULT NULL");
    hpEnsureColumn($pdo, 'halimpay_products', 'sell_price', "BIGINT(20) NOT NULL DEFAULT 0");
    hpEnsureColumn($pdo, 'halimpay_products', 'status', "VARCHAR(20) NOT NULL DEFAULT 'active'");
    hpEnsureColumn($pdo, 'halimpay_products', 'start_cut_off', "VARCHAR(16) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'halimpay_products', 'end_cut_off', "VARCHAR(16) NOT NULL DEFAULT ''");
    hpEnsureColumn($pdo, 'halimpay_products', 'updated_at', "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_transactions (
            id INT(10) UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            trx_code VARCHAR(64) NOT NULL,
            ref_id VARCHAR(64) NOT NULL DEFAULT '',
            user_id INT(10) UNSIGNED NOT NULL,
            category VARCHAR(40) NOT NULL DEFAULT 'pulsa',
            sku VARCHAR(80) NOT NULL DEFAULT '',
            product_name VARCHAR(160) NOT NULL DEFAULT '',
            target_number VARCHAR(100) NOT NULL DEFAULT '',
            target VARCHAR(100) NOT NULL DEFAULT '',
            base_price BIGINT(20) NOT NULL DEFAULT 0,
            sell_price BIGINT(20) NOT NULL DEFAULT 0,
            price BIGINT(20) NOT NULL DEFAULT 0,
            payment_method VARCHAR(20) NOT NULL DEFAULT 'SALDO',
            payment_status VARCHAR(20) NOT NULL DEFAULT 'PAID',
            status VARCHAR(30) NOT NULL DEFAULT 'PENDING',
            serial_number VARCHAR(255) NOT NULL DEFAULT '',
            sn VARCHAR(255) NOT NULL DEFAULT '',
            raw_response TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_trx_code (trx_code),
            KEY idx_ref_id (ref_id),
            KEY idx_user_created (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    hpEnsureColumn($pdo, 'halimpay_transactions', 'payment_method', "VARCHAR(20) NOT NULL DEFAULT 'SALDO'");
    hpEnsureColumn($pdo, 'halimpay_transactions', 'payment_status', "VARCHAR(20) NOT NULL DEFAULT 'PAID'");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS halimpay_webhook_logs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            event_hash VARCHAR(64) NOT NULL,
            ref_id VARCHAR(64) NOT NULL DEFAULT '',
            trx_code VARCHAR(64) NOT NULL DEFAULT '',
            status_mapped VARCHAR(32) NOT NULL DEFAULT '',
            signature_valid TINYINT(1) NOT NULL DEFAULT 0,
            payload MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_event_hash (event_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
}

function hpLoadApiConfig(PDO $pdo)
{
    $default = [
        'id'             => null,
        'username'       => getenv('DIGIFLAZZ_USERNAME') ?: '',
        'dev_username'   => getenv('DIGIFLAZZ_USERNAME') ?: '',
        'dev_api_key'    => getenv('DIGIFLAZZ_DEV_KEY') ?: '',
        'production_key' => getenv('DIGIFLAZZ_PROD_KEY') ?: '',
        'api_key'        => getenv('DIGIFLAZZ_API_KEY') ?: '',
        'webhook_secret' => getenv('DIGIFLAZZ_WEBHOOK_SECRET') ?: '',
        'api_mode'       => 'development',
        'margin'         => 1500,
        'margin_enabled' => true,
        'logo_url'       => 'logo-halimpay.png',
        'has_creds'      => false,
        'updated_at'     => null,
    ];

    if (!(bool)$pdo->query("SHOW TABLES LIKE 'digiflazz_config'")->fetchColumn()) {
        return $default;
    }

    $row = $pdo->query("SELECT * FROM digiflazz_config ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return $default;
    }

    $mode          = hpNormalizeApiMode($row['api_mode'] ?? 'development');
    $username      = trim((string)($row['username'] ?? ''));
    $devUsername   = trim((string)($row['dev_username'] ?? '')) ?: $username;
    $legacyApiKey  = trim((string)($row['api_key'] ?? ''));
    $devApiKey     = trim((string)($row['dev_api_key'] ?? ''));
    $productionKey = trim((string)($row['production_key'] ?? ''));

    if ($devApiKey === '' && $mode === 'development' && $legacyApiKey !== '') {
        $devApiKey = $legacyApiKey;
    }
    if ($productionKey === '' && $mode === 'production' && $legacyApiKey !== '') {
        $productionKey = $legacyApiKey;
    }

    $activeUsername = ($mode === 'development') ? $devUsername : ($username ?: $devUsername);
    $activeKey      = ($mode === 'production') ? $productionKey : $devApiKey;
    $marginEnabled  = isset($row['margin_enabled']) ? ((int)$row['margin_enabled'] === 1) : true;
    $margin         = isset($row['margin']) ? (int)$row['margin'] : 1500;

    return [
        'id'             => (int)$row['id'],
        'username'       => $username ?: $devUsername,
        'dev_username'   => $devUsername,
        'dev_api_key'    => $devApiKey,
        'production_key' => $productionKey,
        'api_key'        => $activeKey,
        'webhook_secret' => trim((string)($row['webhook_secret'] ?? $default['webhook_secret'])),
        'api_mode'       => $mode,
        'margin'         => $margin,
        'margin_enabled' => $marginEnabled,
        'logo_url'       => trim((string)($row['logo_url'] ?? 'logo-halimpay.png')) ?: 'logo-halimpay.png',
        'has_creds'      => ($activeUsername !== '' && $activeKey !== ''),
        'updated_at'     => $row['updated_at'] ?? null,
    ];
}

// ============================================================
// 5. INTEGRASI DIGIFLAZZ (CACHE, SYNC & TOPUP)
// ============================================================
function hpSavePricelistCache(array $items)
{
    $cacheFile = __DIR__ . '/cache_pricelist.json';
    $map       = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $sku = trim((string)($item['buyer_sku_code'] ?? ''));
        if ($sku === '') continue;

        $buyerActive  = isset($item['buyer_product_status']) ? (bool)$item['buyer_product_status'] : true;
        $sellerActive = isset($item['seller_product_status']) ? (bool)$item['seller_product_status'] : true;

        $map[$sku] = [
            'active' => ($buyerActive && $sellerActive),
            'price'  => (int)($item['price'] ?? ($item['admin'] ?? 0)),
        ];
    }
    @file_put_contents(
        $cacheFile,
        json_encode(['updated_at' => time(), 'items' => $map], JSON_UNESCAPED_UNICODE),
        LOCK_EX
    );
}

function hpVerifySkuLiveWithCache(PDO $pdo, array $cfg, $sku, $cacheSeconds = 300)
{
    $sku = trim((string)$sku);
    if ($sku === '') {
        return ['ok' => false, 'message' => 'HalimPay: SKU produk tidak valid.'];
    }

    $cacheFile = __DIR__ . '/cache_pricelist.json';
    $cacheData = null;

    if (is_file($cacheFile)) {
        $rawCache = @file_get_contents($cacheFile);
        $decoded  = is_string($rawCache) ? json_decode($rawCache, true) : null;
        if (is_array($decoded) && isset($decoded['items']) && is_array($decoded['items'])) {
            $cacheData = $decoded;
        }
    }

    $isExpired = ($cacheData === null) || ((time() - (int)($cacheData['updated_at'] ?? 0)) >= (int)$cacheSeconds);

    if ($isExpired && !empty($cfg['has_creds'])) {
        $activeUsername = ($cfg['api_mode'] === 'development') ? $cfg['dev_username'] : $cfg['username'];
        $activeKey      = $cfg['api_key'];
        $sign           = md5($activeUsername . $activeKey . 'pricelist');

        $ch = curl_init('https://api.digiflazz.com/v1/price-list');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode([
                'cmd'      => 'prepaid',
                'username' => $activeUsername,
                'sign'     => $sign,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);

        if ($raw !== false) {
            $resp = json_decode($raw, true);
            if (is_array($resp) && isset($resp['data']) && is_array($resp['data'])) {
                hpSavePricelistCache($resp['data']);
                $rawCache = @file_get_contents($cacheFile);
                $decoded  = is_string($rawCache) ? json_decode($rawCache, true) : null;
                if (is_array($decoded) && isset($decoded['items']) && is_array($decoded['items'])) {
                    $cacheData = $decoded;
                }
            }
        }
    }

    if ($cacheData === null || empty($cacheData['items'])) {
        return ['ok' => true, 'source' => 'db_fallback'];
    }

    if (!isset($cacheData['items'][$sku]) || empty($cacheData['items'][$sku]['active'])) {
        try {
            $pdo->prepare("UPDATE halimpay_products SET status = 'inactive' WHERE sku = :sku")
                ->execute([':sku' => $sku]);
        } catch (Throwable $ignored) {
        }
        return [
            'ok'      => false,
            'message' => 'HalimPay: Produk sedang tidak tersedia atau gangguan sementara.',
        ];
    }

    return ['ok' => true, 'source' => 'cache_verified'];
}

function hpSyncDigiflazzPricelist(PDO $pdo, array $cfg, $type = 'prepaid', $filterCat = 'all', $filterBrand = '')
{
    $activeUsername = ($cfg['api_mode'] === 'development') ? $cfg['dev_username'] : $cfg['username'];
    $activeKey      = $cfg['api_key'];
    $cmd            = (strtolower(trim((string)$type)) === 'postpaid') ? 'pasca' : 'prepaid';
    $filterCat      = strtolower(trim((string)$filterCat));
    $filterBrand    = strtolower(trim((string)$filterBrand));

    if ($activeUsername === '' || $activeKey === '') {
        return ['ok' => false, 'message' => 'HalimPay: Kredensial API Digiflazz belum lengkap.'];
    }

    $sign = md5($activeUsername . $activeKey . 'pricelist');
    $ch   = curl_init('https://api.digiflazz.com/v1/price-list');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'cmd'      => $cmd,
            'username' => $activeUsername,
            'sign'     => $sign,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'message' => 'HalimPay: Koneksi ke Digiflazz gagal — ' . ($err ?: 'timeout')];
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data'])) {
        $msg = (is_array($decoded) && isset($decoded['data']['message']))
            ? (string)$decoded['data']['message']
            : "Respons Digiflazz tidak valid (HTTP {$code}).";
        return ['ok' => false, 'message' => (stripos($msg, 'halimpay') !== false ? $msg : 'HalimPay: ' . $msg)];
    }

    if ($cmd === 'prepaid') {
        hpSavePricelistCache($decoded['data']);
    }

    $dynamicCats = hpLoadDynamicCategories($pdo);
    $catRules    = hpLoadCategoryMarginRules($pdo);
    $defaultKeys = ['pulsa', 'data', 'pln', 'ewallet', 'game', 'pasca'];

    $selExisting = $pdo->prepare("SELECT admin_margin FROM halimpay_products WHERE sku = :sku LIMIT 1");
    $upsertStmt  = $pdo->prepare("
        INSERT INTO halimpay_products
            (sku, cat_key, category_raw, type, brand, seller_name, name, description, base_price, admin_margin, sell_price, status, start_cut_off, end_cut_off)
        VALUES
            (:sku, :cat_key, :category_raw, :type, :brand, :seller_name, :name, :description, :base_price, :admin_margin, :sell_price, :status, :start_cut_off, :end_cut_off)
        ON DUPLICATE KEY UPDATE
            cat_key       = VALUES(cat_key),
            category_raw  = VALUES(category_raw),
            type          = VALUES(type),
            brand         = VALUES(brand),
            seller_name   = VALUES(seller_name),
            name          = VALUES(name),
            description   = VALUES(description),
            base_price    = VALUES(base_price),
            admin_margin  = VALUES(admin_margin),
            sell_price    = VALUES(sell_price),
            status        = VALUES(status),
            start_cut_off = VALUES(start_cut_off),
            end_cut_off   = VALUES(end_cut_off),
            updated_at    = CURRENT_TIMESTAMP
    ");

    $syncedCount = 0;
    $activeCount = 0;

    foreach ($decoded['data'] as $item) {
        if (!is_array($item)) continue;
        $sku = hpSafeSubstr(trim((string)($item['buyer_sku_code'] ?? '')), 0, 80);
        if ($sku === '') continue;

        $rawCat      = hpSafeSubstr(trim((string)($item['category'] ?? '')), 0, 100);
        $rawType     = hpSafeSubstr(trim((string)($item['type'] ?? '')), 0, 60);
        $brand       = hpSafeSubstr(trim((string)($item['brand'] ?? '')), 0, 100);
        $sellerName  = hpSafeSubstr(trim((string)($item['seller_name'] ?? '')), 0, 100);
        $name        = hpSafeSubstr(trim((string)($item['product_name'] ?? $sku)), 0, 160);
        $desc        = hpSafeSubstr(trim((string)($item['desc'] ?? '')), 0, 2000);
        $startCutOff = hpSafeSubstr(trim((string)($item['start_cut_off'] ?? '')), 0, 16);
        $endCutOff   = hpSafeSubstr(trim((string)($item['end_cut_off'] ?? '')), 0, 16);
        $haystack    = strtolower($rawCat . ' ' . $rawType . ' ' . $brand . ' ' . $name . ' ' . $sku);
        $rawCatLower = strtolower($rawCat);

        $detectedCat = hpMapCategory($rawCat, $brand . ' ' . $name . ' ' . $sku);

        if ($filterCat !== '' && $filterCat !== 'all') {
            $targetLabel = isset($dynamicCats[$filterCat]) ? $dynamicCats[$filterCat] : $filterCat;
            if ($detectedCat === 'pulsa' && $filterCat !== 'pulsa' && strpos($rawCatLower, 'pulsa') !== false) {
                continue;
            }
            if ($detectedCat !== $filterCat && !hpMatchCategoryKeyword($filterCat, $targetLabel, $haystack)) {
                continue;
            }
            $catKey = ($detectedCat !== '') ? $detectedCat : $filterCat;
        } else {
            $catKey = $detectedCat;
            if ($catKey === 'pulsa' && strpos($rawCatLower, 'pulsa') === false) {
                foreach ($dynamicCats as $dk => $dl) {
                    if (in_array($dk, $defaultKeys, true)) continue;
                    if (hpMatchCategoryKeyword($dk, $dl, $haystack)) {
                        $catKey = $dk;
                        break;
                    }
                }
            }
        }

        // Cocokkan langsung terhadap kolom brand asli dari Digiflazz
        if ($filterBrand !== '' && !hpMatchBrandFilter($filterBrand, $brand)) {
            continue;
        }

        $priceRaw     = ($cmd === 'pasca') ? (int)($item['admin'] ?? 0) : (int)($item['price'] ?? 0);
        $buyerActive  = isset($item['buyer_product_status']) ? (bool)$item['buyer_product_status'] : true;
        $sellerActive = isset($item['seller_product_status']) ? (bool)$item['seller_product_status'] : true;
        $isActive     = ($buyerActive && $sellerActive);

        $selExisting->execute([':sku' => $sku]);
        $existingMarginRaw = $selExisting->fetchColumn();
        $sellPrice         = hpComputeFinalSellPrice($priceRaw, $existingMarginRaw, $cfg, 0, $catKey, $catRules);
        $dbAdminMargin     = !empty($cfg['margin_enabled']) ? null : ($priceRaw > 0 ? ($sellPrice - $priceRaw) : 0);

        $upsertStmt->execute([
            ':sku'           => $sku,
            ':cat_key'       => $catKey,
            ':category_raw'  => $rawCat !== '' ? $rawCat : $catKey,
            ':type'          => $rawType !== '' ? $rawType : 'Umum',
            ':brand'         => $brand,
            ':seller_name'   => $sellerName,
            ':name'          => $name,
            ':description'   => $desc,
            ':base_price'    => max(0, $priceRaw),
            ':admin_margin'  => $dbAdminMargin,
            ':sell_price'    => $sellPrice,
            ':status'        => $isActive ? 'active' : 'inactive',
            ':start_cut_off' => $startCutOff,
            ':end_cut_off'   => $endCutOff,
        ]);

        $syncedCount++;
        if ($isActive) $activeCount++;
    }

    return [
        'ok'           => true,
        'type'         => $cmd,
        'cat'          => $filterCat,
        'brand'        => $filterBrand,
        'synced_count' => $syncedCount,
        'active_count' => $activeCount,
    ];
}

function hpCallDigiflazzTopup(array $cfg, $refId, $sku, $target)
{
    $isDev          = ($cfg['api_mode'] !== 'production');
    $activeUsername = $isDev ? ($cfg['dev_username'] ?: $cfg['username']) : ($cfg['username'] ?: $cfg['dev_username']);
    $activeKey      = $isDev ? ($cfg['dev_api_key'] ?: $cfg['api_key']) : ($cfg['production_key'] ?: $cfg['api_key']);

    if ($activeUsername === '' || $activeKey === '') {
        return [
            'simulated' => false,
            'status'    => 'Gagal',
            'rc'        => '40',
            'sn'        => '',
            'message'   => 'HalimPay: Kredensial Digiflazz (' . ($isDev ? 'development' : 'production') . ') belum lengkap.',
            'http_code' => 0,
            'raw'       => null,
        ];
    }

    $payload = [
        'username'       => $activeUsername,
        'buyer_sku_code' => $sku,
        'customer_no'    => $target,
        'ref_id'         => $refId,
        'sign'           => md5($activeUsername . $activeKey . $refId),
    ];
    if ($isDev) {
        $payload['testing'] = true;
    }

    $ch = curl_init('https://api.digiflazz.com/v1/transaction');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
    ]);
    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return [
            'simulated' => false,
            'status'    => 'Pending',
            'rc'        => '03',
            'sn'        => '',
            'message'   => 'HalimPay: Koneksi ke Digiflazz timeout — ' . ($err ?: 'coba cek riwayat beberapa saat lagi.'),
            'http_code' => $code,
            'raw'       => null,
        ];
    }

    $decoded = json_decode($raw, true);
    $data    = (is_array($decoded) && isset($decoded['data']) && is_array($decoded['data'])) ? $decoded['data'] : [];

    return [
        'simulated' => false,
        'status'    => ($code >= 500) ? 'Pending' : (string)($data['status'] ?? ($code >= 400 ? 'Gagal' : 'Pending')),
        'rc'        => ($code >= 500) ? '03' : (string)($data['rc'] ?? ''),
        'sn'        => ($code >= 500) ? '' : (string)($data['sn'] ?? ''),
        'message'   => (string)($data['message'] ?? ($code >= 500 ? "HalimPay: Provider error HTTP {$code}" : "HTTP {$code}")),
        'http_code' => $code,
        'raw'       => $decoded ?: $raw,
    ];
}

// Berhenti di sini jika file di-include oleh index.php / riwayat.php / file lain
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') !== 'api.php') {
    return;
}

// ============================================================
// 6. ROUTER ENDPOINT API
// ============================================================
$action = strtolower(trim((string)($_GET['action'] ?? '')));
$userId = isset($_SESSION['halimpay_user_id']) ? (int)$_SESSION['halimpay_user_id'] : 0;

if ($action === 'mark_aktivitas_seen') {
    if ($userId <= 0) {
        hpJsonResponse(401, ['status' => false, 'message' => 'HalimPay: Anda belum masuk.']);
    }
    $_SESSION['halimpay_aktivitas_seen_at'] = time();
    hpJsonResponse(200, ['status' => true]);
}

// --- HALAMAN PEMBAYARAN QRIS ---
if ($action === 'pay_qris') {
    if (ob_get_length()) ob_clean();
    header('Content-Type: text/html; charset=utf-8');
    $trxCode = strtoupper(trim((string)($_GET['trx_code'] ?? '')));

    $payError   = '';
    $payTrx     = null;
    $lockedQris = '';
    $expiresTs  = 0;
    $qrisCfg    = [
        'qris_string' => '',
        'poster_img'  => '',
        'overlay_box' => '{"top":31.5,"left":21.5,"width":57,"height":42.5}',
    ];

    if ($userId <= 0) {
        $payError = 'Silakan masuk terlebih dahulu ke akun HalimPay untuk melihat halaman pembayaran QRIS.';
    } elseif ($trxCode === '') {
        $payError = 'HalimPay: Kode transaksi tidak valid.';
    } elseif (!$dbReady || !($pdo instanceof PDO)) {
        $payError = 'HalimPay: Koneksi database belum siap.';
    } else {
        try {
            hpEnsureTables($pdo);
            $qrisCfg = hpLoadQrisConfig($pdo);

            $stmt = $pdo->prepare("
                SELECT trx_code, product_name, target_number, sell_price, payment_method, payment_status, status, created_at
                FROM halimpay_transactions
                WHERE trx_code = :code AND user_id = :uid
                LIMIT 1
            ");
            $stmt->execute([':code' => $trxCode, ':uid' => $userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!is_array($row)) {
                $payError = 'HalimPay: Transaksi tidak ditemukan.';
            } else {
                $payTrx    = $row;
                $createdTs = strtotime((string)($row['created_at'] ?? '')) ?: time();
                $expiresTs = $createdTs + (24 * 3600);
                $remSec    = max(0, $expiresTs - time());
                $payStatus = strtoupper(trim((string)($row['payment_status'] ?? 'UNPAID')));
                $trxStatus = strtoupper(trim((string)($row['status'] ?? 'PENDING')));

                if ($payStatus === 'PAID' || $trxStatus === 'SUKSES') {
                    $payError = 'HalimPay: Transaksi ini sudah dibayar (' . $trxStatus . ').';
                } elseif ($trxStatus === 'GAGAL') {
                    $payError = 'HalimPay: Transaksi ini sudah dibatalkan / gagal.';
                } elseif ($remSec <= 0) {
                    $payError = 'HalimPay: Batas waktu 24 jam pembayaran QRIS untuk transaksi ini sudah berakhir.';
                } elseif ($qrisCfg['qris_string'] === '') {
                    $payError = 'HalimPay: String QRIS belum diatur di settingqrs.php.';
                } else {
                    $lockedQris = hpBuildLockedQrisString($qrisCfg['qris_string'], (int)$row['sell_price']);
                }
            }
        } catch (Throwable $e) {
            error_log('api.php pay_qris error: ' . $e->getMessage());
            $payError = 'HalimPay: Gagal memuat data pembayaran QRIS.';
        }
    }

    $boxArr = json_decode($qrisCfg['overlay_box'], true) ?: [
        'top' => 31.5, 'left' => 21.5, 'width' => 57, 'height' => 42.5
    ];
    ?>
    <!DOCTYPE html>
    <html lang="id">
    <head>
      <meta charset="UTF-8" />
      <meta name="viewport" content="width=device-width, initial-scale=1.0" />
      <title>Pembayaran QRIS — HalimPay</title>
      <script src="https://cdn.tailwindcss.com"></script>
      <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
      <link rel="preconnect" href="https://fonts.googleapis.com">
      <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
      <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&display=swap" rel="stylesheet">
      <style>
        :root { --hp-mono: 'JetBrains Mono', 'Courier New', ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; }
        html, body, button, input, select, textarea, a, div, span, p, h1, h2, h3, h4, label { font-family: var(--hp-mono) !important; }
        body { background-color: #f1f5f9; color: #0f172a; }
        .font-mono-num { font-variant-numeric: tabular-nums; }
        #qrisOverlayQr img, #qrisOverlayQr canvas { width: 100% !important; height: 100% !important; object-fit: contain; display: block; }
      </style>
    </head>
    <body class="antialiased min-h-screen flex items-center justify-center py-6 px-4">
      <div class="w-full max-w-md mx-auto bg-white rounded-2xl border border-slate-200/90 shadow-lg overflow-hidden">
        <div class="p-5 border-b border-slate-100 flex items-center justify-between gap-3">
          <div>
            <h1 class="font-extrabold text-xl leading-none">
              <span class="text-[#166534]">Bayar</span> <span class="text-[#e7a725]">QRIS</span>
            </h1>
            <p class="text-[11px] text-slate-500 mt-1">Order Produk &bull; Berlaku 24 jam</p>
          </div>
          <a href="index.php" class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 border border-slate-200 text-xs font-bold text-slate-700 transition">Beranda</a>
        </div>

        <div class="p-5 space-y-4">
          <?php if ($payError !== ''): ?>
            <div class="bg-amber-50 border border-amber-300 text-amber-900 rounded-2xl p-4 text-xs font-medium space-y-3 text-center">
              <p><?= htmlspecialchars($payError, ENT_QUOTES, 'UTF-8') ?></p>
              <a href="riwayat.php" class="inline-block px-4 py-2 rounded-xl bg-emerald-700 hover:bg-emerald-800 text-white font-bold text-xs transition">Lihat Riwayat</a>
            </div>
          <?php else: ?>
            <div class="bg-slate-50 border border-slate-200/90 rounded-2xl p-4 space-y-2 text-xs">
              <div class="flex items-center justify-between gap-2">
                <span class="text-slate-500">Kode TRX</span>
                <span class="font-mono-num font-bold text-slate-900"><?= htmlspecialchars((string)$payTrx['trx_code'], ENT_QUOTES, 'UTF-8') ?></span>
              </div>
              <div class="flex items-center justify-between gap-2">
                <span class="text-slate-500">Produk</span>
                <span class="font-bold text-slate-800 text-right"><?= htmlspecialchars((string)$payTrx['product_name'], ENT_QUOTES, 'UTF-8') ?></span>
              </div>
              <div class="flex items-center justify-between gap-2">
                <span class="text-slate-500">Tujuan</span>
                <span class="font-mono-num font-bold text-emerald-700"><?= htmlspecialchars((string)$payTrx['target_number'], ENT_QUOTES, 'UTF-8') ?></span>
              </div>
              <div class="flex items-center justify-between gap-2 pt-2 border-t border-dashed border-slate-200">
                <span class="text-slate-500">Total Terkunci</span>
                <span class="font-mono-num text-base font-extrabold text-emerald-700">Rp <?= number_format((int)$payTrx['sell_price'], 0, ',', '.') ?></span>
              </div>
              <div class="flex items-center justify-between gap-2">
                <span class="text-slate-500">Sisa Waktu</span>
                <span id="countdownText" class="font-mono-num font-extrabold text-amber-700">--:--:--</span>
              </div>
            </div>

            <?php if ($qrisCfg['poster_img'] !== ''): ?>
              <div class="relative w-full max-w-[280px] mx-auto rounded-2xl overflow-hidden bg-white border border-slate-200 shadow-sm">
                <img src="<?= htmlspecialchars($qrisCfg['poster_img'] . '?v=' . time(), ENT_QUOTES, 'UTF-8') ?>" alt="Poster QRIS" class="w-full h-auto block select-none">
                <div
                  class="absolute bg-white p-1 flex items-center justify-center"
                  style="top:<?= (float)$boxArr['top'] ?>%; left:<?= (float)$boxArr['left'] ?>%; width:<?= (float)$boxArr['width'] ?>%; height:<?= (float)$boxArr['height'] ?>%;">
                  <div id="qrisOverlayQr" class="w-full h-full flex items-center justify-center"></div>
                </div>
              </div>
            <?php else: ?>
              <div class="flex justify-center py-2">
                <div id="qrisOverlayQr" class="bg-white p-3 rounded-2xl border border-slate-200 w-52 h-52 flex items-center justify-center shadow-sm"></div>
              </div>
            <?php endif; ?>

            <p class="text-[11px] text-slate-500 text-center leading-relaxed">
              Scan QRIS di atas dengan aplikasi pembayaran Anda. Setelah pembayaran terverifikasi, pesanan HalimPay akan diproses otomatis.
            </p>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($payError === '' && $lockedQris !== ''): ?>
      <script>
        const LOCKED_QRIS = <?= json_encode($lockedQris, JSON_UNESCAPED_SLASHES) ?>;
        const EXPIRES_TS  = <?= (int)$expiresTs ?>;
        const TRX_CODE    = <?= json_encode((string)$payTrx['trx_code']) ?>;

        function formatHms(sec) {
          if (sec <= 0) return '00:00:00';
          const h = Math.floor(sec / 3600);
          const m = Math.floor((sec % 3600) / 60);
          const s = sec % 60;
          return [h, m, s].map(n => String(n).padStart(2, '0')).join(':');
        }

        function updateTimer() {
          const nowSec = Math.floor(Date.now() / 1000);
          const rem = Math.max(0, EXPIRES_TS - nowSec);
          const el = document.getElementById('countdownText');
          if (el) el.textContent = formatHms(rem);
          if (rem <= 0) window.location.reload();
        }

        const target = document.getElementById('qrisOverlayQr');
        if (target) {
          target.innerHTML = '';
          new QRCode(target, {
            text: LOCKED_QRIS,
            width: 260,
            height: 260,
            colorDark: '#000000',
            colorLight: '#ffffff',
            correctLevel: QRCode.CorrectLevel.M
          });
        }

        updateTimer();
        setInterval(updateTimer, 1000);
        setInterval(async () => {
          try {
            const res = await fetch(`api.php?action=check_status&trx_code=${encodeURIComponent(TRX_CODE)}&_t=${Date.now()}`, { cache: 'no-store' });
            const d = await res.json();
            if (d && (d.payment_status === 'PAID' || d.trx_status === 'SUKSES' || d.trx_status === 'GAGAL')) {
              window.location.reload();
            }
          } catch (e) {}
        }, 5000);
      </script>
      <?php endif; ?>
    </body>
    </html>
    <?php
    exit;
}

// --- PRICELIST & SINKRONISASI ANTI-LIMIT ---
if ($action === 'pricelist') {
    if (!$dbReady || !($pdo instanceof PDO)) {
        hpJsonResponse(503, ['status' => false, 'message' => 'HalimPay: Database tidak tersedia.']);
    }

    try {
        hpEnsureTables($pdo);
        $type  = strtolower(trim((string)($_GET['type'] ?? 'prepaid')));
        $cat   = strtolower(trim((string)($_GET['cat'] ?? 'all')));
        $brand = trim((string)($_GET['brand'] ?? ''));
        $force = isset($_GET['force']) && (string)$_GET['force'] === '1';
        $sync  = null;

        $sessRole = strtolower(trim((string)($_SESSION['halimpay_user_role'] ?? '')));
        $isAdmin  = ($userId > 0 && $sessRole === 'admin');

        if ($force || $isAdmin) {
            if (!$isAdmin) {
                hpJsonResponse(403, [
                    'status'  => false,
                    'message' => 'HalimPay: Hanya admin yang dapat melakukan sinkronisasi produk.',
                ]);
            }

            $cooldownSeconds = 60;
            $cmdKey          = ($type === 'postpaid') ? 'pasca' : 'prepaid';
            $lockFile        = __DIR__ . '/sync_cooldown_' . $cmdKey . '.txt';
            $lastSyncTs      = is_file($lockFile) ? (int)trim((string)@file_get_contents($lockFile)) : 0;
            $nowTs           = time();

            if ($lastSyncTs <= 0 || $lastSyncTs > $nowTs) {
                $lastSyncTs = 0;
            }

            $elapsed = $nowTs - $lastSyncTs;
            if ($lastSyncTs > 0 && $elapsed < $cooldownSeconds) {
                $sisaDetik = max(1, min($cooldownSeconds, $cooldownSeconds - $elapsed));
                $stmt = $pdo->query("
                    SELECT sku, cat_key, type, brand, seller_name, name, description, base_price, sell_price, status, start_cut_off, end_cut_off
                    FROM halimpay_products
                    ORDER BY cat_key ASC, sell_price ASC, id ASC
                ");
                hpJsonResponse(200, [
                    'status'  => true,
                    'message' => "HalimPay: Data baru saja disinkronkan. Tunggu {$sisaDetik} detik lagi untuk tarik ulang (Anti-Limit).",
                    'sync'    => [
                        'type'         => $cmdKey,
                        'cat'          => $cat,
                        'brand'        => $brand,
                        'synced_count' => 0,
                        'active_count' => 0,
                        'cached'       => true,
                    ],
                    'data'    => $stmt->fetchAll(PDO::FETCH_ASSOC),
                ]);
            }

            $cfg = hpLoadApiConfig($pdo);
            @file_put_contents($lockFile, (string)$nowTs, LOCK_EX);

            $syncRes = hpSyncDigiflazzPricelist($pdo, $cfg, $type, $cat, $brand);
            if (!$syncRes['ok']) {
                $errLower = strtolower((string)$syncRes['message']);
                if (strpos($errLower, 'limit') === false && strpos($errLower, 'terlalu sering') === false && strpos($errLower, 'too many') === false) {
                    @file_put_contents($lockFile, (string)($nowTs - ($cooldownSeconds - 10)), LOCK_EX);
                }
                hpJsonResponse(502, ['status' => false, 'message' => $syncRes['message']]);
            }

            $sync = [
                'type'         => $syncRes['type'],
                'cat'          => $syncRes['cat'],
                'brand'        => $syncRes['brand'],
                'synced_count' => $syncRes['synced_count'],
                'active_count' => $syncRes['active_count'],
            ];
        }

        $stmt = $pdo->query("
            SELECT sku, cat_key, type, brand, seller_name, name, description, base_price, sell_price, status, start_cut_off, end_cut_off
            FROM halimpay_products
            ORDER BY cat_key ASC, sell_price ASC, id ASC
        ");

        hpJsonResponse(200, [
            'status' => true,
            'sync'   => $sync,
            'data'   => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ]);
    } catch (Throwable $e) {
        error_log('HalimPay pricelist error: ' . $e->getMessage());
        hpJsonResponse(500, ['status' => false, 'message' => 'HalimPay: Error DB pricelist — ' . $e->getMessage()]);
    }
}

// --- CEK STATUS TRANSAKSI ---
if ($action === 'check_status') {
    if ($userId <= 0) {
        hpJsonResponse(401, ['status' => false, 'message' => 'HalimPay: Anda belum masuk.']);
    }
    if (!$dbReady || !($pdo instanceof PDO)) {
        hpJsonResponse(503, ['status' => false, 'message' => 'HalimPay: Database tidak tersedia.']);
    }

    $trxCode = trim((string)($_GET['trx_code'] ?? ($_GET['ref_id'] ?? '')));
    if ($trxCode === '') {
        hpJsonResponse(400, ['status' => false, 'message' => 'HalimPay: trx_code atau ref_id wajib diisi.']);
    }

    try {
        $cols         = hpTrxColumns($pdo);
        $hasTrxStatus = isset($cols['trx_status']);
        $hasStatus    = isset($cols['status']);
        $hasPayMethod = isset($cols['payment_method']);
        $hasPayStatus = isset($cols['payment_status']);
        $snExpr       = (isset($cols['sn']) && isset($cols['serial_number']))
            ? "COALESCE(NULLIF(sn, ''), serial_number)"
            : (isset($cols['sn']) ? 'sn' : (isset($cols['serial_number']) ? 'serial_number' : "''"));
        $priceExpr    = isset($cols['sell_price']) ? 'sell_price' : (isset($cols['price']) ? 'price' : '0');
        $targetExpr   = (isset($cols['target_number']) && isset($cols['target']))
            ? "COALESCE(NULLIF(target_number, ''), target)"
            : (isset($cols['target_number']) ? 'target_number' : (isset($cols['target']) ? 'target' : "''"));

        $whereCode = isset($cols['ref_id']) ? "(trx_code = :code OR ref_id = :ref)" : "trx_code = :code";
        $queryArgs = [':code' => $trxCode, ':uid' => $userId];
        if (isset($cols['ref_id'])) {
            $queryArgs[':ref'] = $trxCode;
        }

        $stCols = [];
        if ($hasStatus)    $stCols[] = 'status AS db_status';
        if ($hasTrxStatus) $stCols[] = 'trx_status AS db_trx_status';
        $stSelect = !empty($stCols) ? implode(', ', $stCols) : "'PENDING' AS db_status";
        $pmSelect = $hasPayMethod ? 'payment_method' : "'SALDO' AS payment_method";
        $psSelect = $hasPayStatus ? 'payment_status' : "'PAID' AS payment_status";

        $stmt = $pdo->prepare("
            SELECT trx_code, ref_id, sku, {$targetExpr} AS target, {$stSelect}, {$pmSelect}, {$psSelect}, {$snExpr} AS sn, {$priceExpr} AS sell_price, created_at, updated_at
            FROM halimpay_transactions
            WHERE {$whereCode} AND user_id = :uid
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmt->execute($queryArgs);
        $trx = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($trx)) {
            hpJsonResponse(404, ['status' => false, 'message' => 'HalimPay: Transaksi tidak ditemukan.']);
        }

        $payMethod = strtoupper(trim((string)($trx['payment_method'] ?? 'SALDO')));
        $payStatus = strtoupper(trim((string)($trx['payment_status'] ?? 'PAID')));

        $st1 = $hasStatus ? hpNormalizeProviderStatus($trx['db_status'] ?? '') : 'PENDING';
        $st2 = $hasTrxStatus ? hpNormalizeProviderStatus($trx['db_trx_status'] ?? '') : 'PENDING';
        $normalizedStatus = ($st1 === 'GAGAL' || $st2 === 'GAGAL')
            ? 'GAGAL'
            : (($st1 === 'SUKSES' || $st2 === 'SUKSES') ? 'SUKSES' : 'PENDING');

        $snVal   = trim((string)($trx['sn'] ?? ''));
        $provRc  = '';
        $provMsg = '';

        if ($normalizedStatus === 'PENDING' && $snVal !== '' && strpos($snVal, 'Ref:') !== false) {
            $normalizedStatus = 'SUKSES';
        }

        $isPaidForFulfill = ($payMethod !== 'QRIS' || $payStatus === 'PAID');

        if ($normalizedStatus === 'PENDING' && $isPaidForFulfill) {
            $refIdCheck = trim((string)($trx['ref_id'] ?? ''));
            $lastUpdTs  = !empty($trx['updated_at']) ? strtotime((string)$trx['updated_at']) : 0;
            $createdTs  = !empty($trx['created_at']) ? strtotime((string)$trx['created_at']) : 0;
            $forceCheck = (isset($_GET['force']) && (string)$_GET['force'] === '1');
            $cooldownOk = $forceCheck || ($lastUpdTs === 0) || ($createdTs > 0 && $lastUpdTs <= $createdTs) || ((time() - $lastUpdTs) >= 5);

            $cfg = hpLoadApiConfig($pdo);
            if ($cooldownOk && $refIdCheck !== '' && $cfg['has_creds'] && !empty($trx['sku']) && !empty($trx['target'])) {
                if (isset($cols['updated_at'])) {
                    $pdo->prepare("UPDATE halimpay_transactions SET updated_at = NOW() WHERE trx_code = :code AND user_id = :uid")
                        ->execute([':code' => (string)$trx['trx_code'], ':uid' => $userId]);
                }

                $providerRes = hpCallDigiflazzTopup($cfg, $refIdCheck, (string)$trx['sku'], (string)$trx['target']);
                $provStatus  = hpNormalizeProviderStatus($providerRes['status'] ?? 'PENDING', $providerRes['rc'] ?? '');
                $provSn      = trim((string)($providerRes['sn'] ?? ''));
                $provRc      = (string)($providerRes['rc'] ?? '');
                $rawMsg      = (string)($providerRes['message'] ?? '');
                $provMsg     = ($provStatus === 'GAGAL') ? hpTranslateDigiflazzError($provRc, $rawMsg) : $rawMsg;

                if ($provStatus !== 'PENDING') {
                    $normalizedStatus = $provStatus;
                    if ($provSn !== '') {
                        $snVal = $provSn;
                    }

                    $pdo->beginTransaction();

                    $sets = [];
                    $args = [':code' => (string)$trx['trx_code'], ':uid' => $userId];
                    if ($hasStatus)                    { $sets[] = "status = :st";         $args[':st'] = $normalizedStatus; }
                    if ($hasTrxStatus)                 { $sets[] = "trx_status = :tst";    $args[':tst'] = $normalizedStatus; }
                    if (isset($cols['sn']))            { $sets[] = "sn = :sn";             $args[':sn'] = $snVal; }
                    if (isset($cols['serial_number'])) { $sets[] = "serial_number = :sn2"; $args[':sn2'] = $snVal; }
                    if (isset($cols['raw_response']))  { $sets[] = "raw_response = :raw";  $args[':raw'] = json_encode($providerRes, JSON_UNESCAPED_UNICODE); }
                    if (isset($cols['updated_at']))    { $sets[] = "updated_at = NOW()"; }

                    if (!empty($sets)) {
                        $pendingCond = $hasStatus
                            ? " AND (UPPER(TRIM(status)) = 'PENDING' OR TRIM(status) = '')"
                            : ($hasTrxStatus ? " AND (UPPER(TRIM(trx_status)) = 'PENDING' OR TRIM(trx_status) = '')" : '');
                        $updStmt = $pdo->prepare("UPDATE halimpay_transactions SET " . implode(', ', $sets) . " WHERE trx_code = :code AND user_id = :uid{$pendingCond}");
                        $updStmt->execute($args);

                        if ($updStmt->rowCount() > 0) {
                            $sellPrice = (int)($trx['sell_price'] ?? 0);
                            if ($normalizedStatus === 'GAGAL' && $sellPrice > 0 && ($payMethod === 'SALDO' || ($payMethod === 'QRIS' && $payStatus === 'PAID'))) {
                                $pdo->prepare("UPDATE halimpay_users SET balance = balance + :amt WHERE id = :id")
                                    ->execute([':amt' => $sellPrice, ':id' => $userId]);
                            } elseif ($normalizedStatus === 'SUKSES' && $sellPrice >= 1000) {
                                $pts = (int)floor($sellPrice / 1000);
                                $pdo->prepare("UPDATE halimpay_users SET points = points + :pts WHERE id = :id")
                                    ->execute([':pts' => $pts, ':id' => $userId]);
                            }
                        }
                    }

                    $pdo->commit();
                }
            }
        }

        $uStmt = $pdo->prepare("SELECT balance, points FROM halimpay_users WHERE id = :id LIMIT 1");
        $uStmt->execute([':id' => $userId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC) ?: ['balance' => null, 'points' => null];

        hpJsonResponse(200, [
            'status'         => true,
            'trx_code'       => $trx['trx_code'],
            'ref_id'         => $trx['ref_id'],
            'payment_method' => $payMethod,
            'payment_status' => $payStatus,
            'trx_status'     => $normalizedStatus,
            'sn'             => $snVal,
            'serial_number'  => $snVal,
            'rc'             => $provRc,
            'message'        => $provMsg,
            'balance'        => $uRow['balance'] !== null ? (int)$uRow['balance'] : null,
            'points'         => $uRow['points'] !== null ? (int)$uRow['points'] : null,
            'updated_at'     => $trx['updated_at'] ?? '',
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HalimPay check_status error: ' . $e->getMessage());
        hpJsonResponse(500, ['status' => false, 'message' => 'HalimPay: Gagal mengecek status — ' . $e->getMessage()]);
    }
}

// --- BUAT ORDER BARU ---
if ($action === 'order') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        hpJsonResponse(405, ['status' => false, 'message' => 'HalimPay: Method tidak diizinkan.']);
    }
    if ($userId <= 0) {
        hpJsonResponse(401, ['status' => false, 'message' => 'Mohon maaf anda belum masuk ke akun HalimPay.']);
    }
    if (!$dbReady || !($pdo instanceof PDO)) {
        hpJsonResponse(503, ['status' => false, 'message' => 'HalimPay: Database tidak tersedia.']);
    }

    hpEnsureTables($pdo);
    $cfg = hpLoadApiConfig($pdo);

    $input = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($input)) {
        hpJsonResponse(400, ['status' => false, 'message' => 'HalimPay: Format permintaan tidak valid.']);
    }

    $sku           = trim((string)($input['sku'] ?? ''));
    $category      = hpMapCategory($input['category'] ?? 'pulsa');
    $productName   = trim((string)($input['product_name'] ?? ''));
    $target        = trim((string)($input['target'] ?? ''));
    $paymentMethod = strtoupper(trim((string)($input['payment_method'] ?? 'SALDO')));
    if ($paymentMethod !== 'QRIS') {
        $paymentMethod = 'SALDO';
    }

    if ($sku === '' || $target === '') {
        hpJsonResponse(400, ['status' => false, 'message' => 'HalimPay: SKU dan nomor/ID tujuan wajib diisi.']);
    }

    $pStmt = $pdo->prepare("SELECT sku, cat_key, name, base_price, admin_margin, sell_price, status, start_cut_off, end_cut_off FROM halimpay_products WHERE sku = :sku LIMIT 1");
    $pStmt->execute([':sku' => $sku]);
    $dbProd = $pStmt->fetch(PDO::FETCH_ASSOC);

    if (!is_array($dbProd)) {
        hpJsonResponse(404, ['status' => false, 'message' => 'Produk tidak ditemukan di HalimPay.']);
    }
    if (strtolower(trim((string)($dbProd['status'] ?? 'active'))) !== 'active') {
        hpJsonResponse(400, ['status' => false, 'message' => 'Produk sedang tidak aktif atau gangguan di HalimPay.']);
    }
    if (hpIsInCutOff($dbProd['start_cut_off'] ?? '', $dbProd['end_cut_off'] ?? '')) {
        hpJsonResponse(400, [
            'status'        => false,
            'is_cut_off'    => true,
            'product_name'  => (string)$dbProd['name'],
            'start_cut_off' => (string)$dbProd['start_cut_off'],
            'end_cut_off'   => (string)$dbProd['end_cut_off'],
            'message'       => 'Produk sedang cut off / pemeliharaan sistem HalimPay (' . $dbProd['start_cut_off'] . ' – ' . $dbProd['end_cut_off'] . ' WIB). Silakan coba lagi setelah jam cut off selesai.',
        ]);
    }

    $skuCheck = hpVerifySkuLiveWithCache($pdo, $cfg, $sku, 300);
    if (!$skuCheck['ok']) {
        hpJsonResponse(400, ['status' => false, 'message' => $skuCheck['message']]);
    }

    $basePrice = (int)$dbProd['base_price'];
    $catRules  = hpLoadCategoryMarginRules($pdo);
    $sellPrice = hpComputeFinalSellPrice($basePrice, $dbProd['admin_margin'] ?? null, $cfg, (int)$dbProd['sell_price'], (string)($dbProd['cat_key'] ?? $category), $catRules);
    if ($sellPrice <= 0) {
        hpJsonResponse(404, ['status' => false, 'message' => 'Harga produk belum tersedia di HalimPay.']);
    }
    if ($productName === '') {
        $productName = (string)$dbProd['name'];
    }

    $cols    = hpTrxColumns($pdo);
    $dupArgs = [':uid' => $userId, ':sku' => $sku, ':tgt' => $target];
    if (isset($cols['target_number']) && isset($cols['target'])) {
        $dupCond          = "(target_number = :tgt OR target = :tgt2)";
        $dupArgs[':tgt2'] = $target;
    } elseif (isset($cols['target_number'])) {
        $dupCond = "target_number = :tgt";
    } else {
        $dupCond = "target = :tgt";
    }

    $dupStmt = $pdo->prepare("
        SELECT trx_code, ref_id
        FROM halimpay_transactions
        WHERE user_id = :uid
          AND sku = :sku
          AND {$dupCond}
          AND UPPER(TRIM(status)) = 'PENDING'
          AND created_at >= (NOW() - INTERVAL 30 SECOND)
        ORDER BY id DESC
        LIMIT 1
    ");
    $dupStmt->execute($dupArgs);
    $dupRow = $dupStmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($dupRow)) {
        hpJsonResponse(429, [
            'status'   => false,
            'message'  => 'HalimPay: Transaksi serupa sedang diproses (' . $dupRow['trx_code'] . '). Mohon tunggu sebentar.',
            'trx_code' => $dupRow['trx_code'],
            'ref_id'   => $dupRow['ref_id'],
        ]);
    }

    $trxCode      = 'TRX' . strtoupper(bin2hex(random_bytes(6)));
    $refId        = $trxCode;
    $pointsEarned = (int)floor($sellPrice / 1000);

    // JALUR 1: PEMBAYARAN VIA QRIS
    if ($paymentMethod === 'QRIS') {
        $qrisCfg = hpLoadQrisConfig($pdo);
        if ($qrisCfg['qris_string'] === '') {
            hpJsonResponse(400, ['status' => false, 'message' => 'HalimPay: Pembayaran QRIS belum diatur di settingqrs.php.']);
        }

        try {
            $insertMap = [
                'trx_code'       => $trxCode,
                'ref_id'         => $refId,
                'user_id'        => $userId,
                'category'       => $category,
                'sku'            => $sku,
                'product_name'   => $productName !== '' ? $productName : $sku,
                'target_number'  => $target,
                'target'         => $target,
                'base_price'     => $basePrice,
                'sell_price'     => $sellPrice,
                'price'          => $sellPrice,
                'payment_method' => 'QRIS',
                'payment_status' => 'UNPAID',
                'status'         => 'PENDING',
                'trx_status'     => 'PENDING',
            ];

            $insCols = [];
            $insVals = [];
            $insArgs = [];
            foreach ($insertMap as $k => $v) {
                if (isset($cols[$k])) {
                    $insCols[]        = "`{$k}`";
                    $insVals[]        = ":{$k}";
                    $insArgs[":{$k}"] = $v;
                }
            }
            $pdo->prepare("INSERT INTO halimpay_transactions (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")")
                ->execute($insArgs);

            hpJsonResponse(200, [
                'status'         => true,
                'payment_method' => 'QRIS',
                'payment_status' => 'UNPAID',
                'trx_code'       => $trxCode,
                'ref_id'         => $refId,
                'trx_status'     => 'PENDING',
                'pay_url'        => 'api.php?action=pay_qris&trx_code=' . urlencode($trxCode),
                'message'        => 'HalimPay: Tagihan QRIS berhasil dibuat.',
            ]);
        } catch (Throwable $e) {
            error_log('HalimPay QRIS order error: ' . $e->getMessage());
            hpJsonResponse(500, ['status' => false, 'message' => 'HalimPay: Gagal membuat tagihan QRIS.']);
        }
    }

    // JALUR 2: PEMBAYARAN VIA SALDO DOMPET
    try {
        $pdo->beginTransaction();

        $uStmt = $pdo->prepare("SELECT id, balance, points FROM halimpay_users WHERE id = :id FOR UPDATE");
        $uStmt->execute([':id' => $userId]);
        $user = $uStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($user)) {
            $pdo->rollBack();
            hpJsonResponse(404, ['status' => false, 'message' => 'HalimPay: Akun tidak ditemukan.']);
        }

        $currentBalance = (int)$user['balance'];
        if ($sellPrice > 0 && $currentBalance < $sellPrice) {
            $pdo->rollBack();
            hpJsonResponse(400, [
                'status'  => false,
                'message' => 'Saldo dompet HalimPay tidak mencukupi. Silakan isi saldo terlebih dahulu.',
                'balance' => $currentBalance,
            ]);
        }

        $newBalance = max(0, $currentBalance - $sellPrice);
        $pdo->prepare("UPDATE halimpay_users SET balance = :bal WHERE id = :id")
            ->execute([':bal' => $newBalance, ':id' => $userId]);

        $insertMap = [
            'trx_code'       => $trxCode,
            'ref_id'         => $refId,
            'user_id'        => $userId,
            'category'       => $category,
            'sku'            => $sku,
            'product_name'   => $productName !== '' ? $productName : $sku,
            'target_number'  => $target,
            'target'         => $target,
            'base_price'     => $basePrice,
            'sell_price'     => $sellPrice,
            'price'          => $sellPrice,
            'payment_method' => 'SALDO',
            'payment_status' => 'PAID',
            'status'         => 'PENDING',
            'trx_status'     => 'PENDING',
        ];

        $insCols = [];
        $insVals = [];
        $insArgs = [];
        foreach ($insertMap as $k => $v) {
            if (isset($cols[$k])) {
                $insCols[]        = "`{$k}`";
                $insVals[]        = ":{$k}";
                $insArgs[":{$k}"] = $v;
            }
        }
        $pdo->prepare("INSERT INTO halimpay_transactions (" . implode(', ', $insCols) . ") VALUES (" . implode(', ', $insVals) . ")")
            ->execute($insArgs);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HalimPay order DB error: ' . $e->getMessage());
        hpJsonResponse(500, ['status' => false, 'message' => 'HalimPay: Gagal memproses transaksi.']);
    }

    $providerRes = hpCallDigiflazzTopup($cfg, $refId, $sku, $target);
    $trxStatus   = hpNormalizeProviderStatus($providerRes['status'] ?? 'PENDING', $providerRes['rc'] ?? '');
    $snText      = trim((string)($providerRes['sn'] ?? ''));
    $provRc      = (string)($providerRes['rc'] ?? '');
    $rawMsg      = (string)($providerRes['message'] ?? '');
    $provMsg     = ($trxStatus === 'GAGAL') ? hpTranslateDigiflazzError($provRc, $rawMsg) : $rawMsg;
    $rawJson     = json_encode($providerRes, JSON_UNESCAPED_UNICODE);

    try {
        $pdo->beginTransaction();

        $sets = [];
        $args = [':trx_code' => $trxCode];
        if (isset($cols['status']))        { $sets[] = "status = :status";         $args[':status'] = $trxStatus; }
        if (isset($cols['trx_status']))    { $sets[] = "trx_status = :trx_status"; $args[':trx_status'] = $trxStatus; }
        if (isset($cols['sn']))            { $sets[] = "sn = :sn";                 $args[':sn'] = $snText; }
        if (isset($cols['serial_number'])) { $sets[] = "serial_number = :sn_alt";  $args[':sn_alt'] = $snText; }
        if (isset($cols['raw_response']))  { $sets[] = "raw_response = :raw_resp"; $args[':raw_resp'] = $rawJson; }
        if (isset($cols['updated_at']))    { $sets[] = "updated_at = NOW()"; }

        if (!empty($sets)) {
            $pendingCond = isset($cols['status'])
                ? " AND (UPPER(TRIM(status)) = 'PENDING' OR TRIM(status) = '')"
                : (isset($cols['trx_status']) ? " AND (UPPER(TRIM(trx_status)) = 'PENDING' OR TRIM(trx_status) = '')" : '');

            $updStmt = $pdo->prepare("UPDATE halimpay_transactions SET " . implode(', ', $sets) . " WHERE trx_code = :trx_code{$pendingCond}");
            $updStmt->execute($args);

            if ($updStmt->rowCount() > 0) {
                if ($trxStatus === 'GAGAL' && $sellPrice > 0) {
                    $pdo->prepare("UPDATE halimpay_users SET balance = balance + :amt WHERE id = :id")
                        ->execute([':amt' => $sellPrice, ':id' => $userId]);
                } elseif ($trxStatus === 'SUKSES' && $pointsEarned > 0) {
                    $pdo->prepare("UPDATE halimpay_users SET points = points + :pts WHERE id = :id")
                        ->execute([':pts' => $pointsEarned, ':id' => $userId]);
                }
            }
        }

        $uAfter = $pdo->prepare("SELECT balance, points FROM halimpay_users WHERE id = :id");
        $uAfter->execute([':id' => $userId]);
        $afterRow = $uAfter->fetch(PDO::FETCH_ASSOC) ?: ['balance' => $newBalance, 'points' => 0];

        $pdo->commit();

        hpJsonResponse(200, [
            'status'         => true,
            'payment_method' => 'SALDO',
            'payment_status' => 'PAID',
            'trx_code'       => $trxCode,
            'ref_id'         => $refId,
            'trx_status'     => $trxStatus,
            'sn'             => $snText,
            'serial_number'  => $snText,
            'rc'             => $provRc,
            'message'        => $provMsg,
            'balance'        => (int)$afterRow['balance'],
            'points'         => (int)$afterRow['points'],
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('HalimPay order finalize error: ' . $e->getMessage());
        hpJsonResponse(200, [
            'status'         => true,
            'payment_method' => 'SALDO',
            'payment_status' => 'PAID',
            'trx_code'       => $trxCode,
            'ref_id'         => $refId,
            'trx_status'     => 'PENDING',
            'sn'             => '',
            'serial_number'  => '',
            'rc'             => $provRc,
            'message'        => $provMsg,
            'balance'        => $newBalance,
        ]);
    }
}

hpJsonResponse(400, ['status' => false, 'message' => 'HalimPay: Action tidak dikenali.']);
