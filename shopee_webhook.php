<?php
// shopee_webhook.php - Penerima Notifikasi Pembayaran QRIS (Deposit Saldo & Order Produk)
ini_set('display_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');

date_default_timezone_set('Asia/Jakarta');
require_once __DIR__ . '/db_config.php';
require_once __DIR__ . '/api.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

if (empty($dbReady) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database belum siap']);
    exit;
}

try {
    $pdo->exec("SET time_zone = '+07:00'");

    // Ambil token webhook dari qrssetting
    $cfgStmt    = $pdo->query("SELECT webhook_token FROM qrssetting WHERE id = 1 LIMIT 1");
    $cfgRow     = $cfgStmt ? $cfgStmt->fetch(PDO::FETCH_ASSOC) : false;
    $savedToken = trim((string)($cfgRow['webhook_token'] ?? ''));

    // Baca input JSON raw maupun form-urlencoded
    $rawInput = file_get_contents('php://input');
    $jsonBody = json_decode($rawInput ?: '', true);
    if (!is_array($jsonBody)) {
        $jsonBody = [];
    }

    $postedToken = trim((string)(
        $_POST['token']
        ?? ($jsonBody['token']
        ?? ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''))
    ));

    $notifText = trim((string)(
        $_POST['pesan']
        ?? ($jsonBody['pesan']
        ?? ($_POST['text']
        ?? ($jsonBody['text']
        ?? ($_POST['message']
        ?? ($jsonBody['message'] ?? '')))))
    ));

    // Validasi token
    $tokenMatch = ($savedToken !== '' && hash_equals($savedToken, $postedToken));
    if (!$tokenMatch) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Token webhook tidak valid']);
        exit;
    }

    if ($notifText === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Teks notifikasi (pesan) kosong']);
        exit;
    }

    // 1) Tandai deposit top-up PENDING > 24 jam sebagai EXPIRED
    $pdo->exec("
        UPDATE halimpay_topups
        SET status = 'EXPIRED'
        WHERE status = 'PENDING' AND created_at < (NOW() - INTERVAL 24 HOUR)
    ");

    // 2) Tandai order produk QRIS UNPAID > 24 jam sebagai GAGAL / EXPIRED (cek kolom otomatis)
    $trxCols = hpTrxColumns($pdo);
    if (isset($trxCols['payment_method']) && isset($trxCols['payment_status'])) {
        $expSets = ["payment_status = 'EXPIRED'"];
        if (isset($trxCols['status']))     $expSets[] = "status = 'GAGAL'";
        if (isset($trxCols['trx_status'])) $expSets[] = "trx_status = 'GAGAL'";
        if (isset($trxCols['updated_at'])) $expSets[] = "updated_at = NOW()";
        $expWhere = isset($trxCols['status']) ? "AND UPPER(TRIM(status)) = 'PENDING'" : '';
        $pdo->exec("
            UPDATE halimpay_transactions
            SET " . implode(', ', $expSets) . "
            WHERE payment_method = 'QRIS'
              AND payment_status = 'UNPAID'
              {$expWhere}
              AND created_at < (NOW() - INTERVAL 24 HOUR)
        ");
    }

    // Ekstrak nominal Rp dari teks notifikasi
    $paidAmount = 0;
    if (preg_match('/Rp\s*\.?\s*([0-9][0-9.,]*)/i', $notifText, $m)) {
        $paidAmount = (int)preg_replace('/[^0-9]/', '', $m[1]);
    } elseif (preg_match('/\b([0-9]{4,9})\b/', $notifText, $m)) {
        $paidAmount = (int)$m[1];
    }

    if ($paidAmount <= 0) {
        echo json_encode([
            'ok'      => false,
            'message' => 'Nominal tidak ditemukan pada teks notifikasi',
            'pesan'   => $notifText,
        ]);
        exit;
    }

    // =========================================================================
    // CEK 1: DEPOSIT SALDO (halimpay_topups)
    // =========================================================================
    $pdo->beginTransaction();

    $findTopup = $pdo->prepare("
        SELECT id, user_id, ref_code, amount, points_earned, status
        FROM halimpay_topups
        WHERE status = 'PENDING'
          AND amount = :amt
          AND created_at >= (NOW() - INTERVAL 24 HOUR)
        ORDER BY id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $findTopup->execute([':amt' => $paidAmount]);
    $topup = $findTopup->fetch(PDO::FETCH_ASSOC);

    if (is_array($topup)) {
        $updTopup = $pdo->prepare("
            UPDATE halimpay_topups
            SET status = 'BERHASIL'
            WHERE id = :id AND status = 'PENDING'
        ");
        $updTopup->execute([':id' => $topup['id']]);

        if ($updTopup->rowCount() < 1) {
            $pdo->rollBack();
            echo json_encode(['ok' => false, 'message' => 'Tagihan top-up sudah diproses sebelumnya']);
            exit;
        }

        $updUser = $pdo->prepare("
            UPDATE halimpay_users
            SET balance = balance + :amt,
                points  = points + :pts
            WHERE id = :uid
        ");
        $updUser->execute([
            ':amt' => (int)$topup['amount'],
            ':pts' => (int)$topup['points_earned'],
            ':uid' => (int)$topup['user_id'],
        ]);

        $pdo->commit();

        echo json_encode([
            'ok'       => true,
            'type'     => 'topup',
            'message'  => 'Pembayaran top-up terverifikasi, saldo & poin berhasil ditambahkan',
            'ref_code' => $topup['ref_code'],
            'amount'   => (int)$topup['amount'],
        ]);
        exit;
    }

    // =========================================================================
    // CEK 2: ORDER PRODUK QRIS (halimpay_transactions)
    // =========================================================================
    $priceCol  = isset($trxCols['sell_price']) ? 'sell_price' : 'price';
    $targetCol = isset($trxCols['target_number']) ? 'target_number' : 'target';

    $orderTrx = false;
    if (isset($trxCols['payment_method']) && isset($trxCols['payment_status'])) {
        $findOrder = $pdo->prepare("
            SELECT id, trx_code, ref_id, user_id, sku, {$targetCol} AS target, {$priceCol} AS sell_price
            FROM halimpay_transactions
            WHERE payment_method = 'QRIS'
              AND payment_status = 'UNPAID'
              AND UPPER(TRIM(status)) = 'PENDING'
              AND {$priceCol} = :amt
              AND created_at >= (NOW() - INTERVAL 24 HOUR)
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $findOrder->execute([':amt' => $paidAmount]);
        $orderTrx = $findOrder->fetch(PDO::FETCH_ASSOC);
    }

    if (!is_array($orderTrx)) {
        $pdo->rollBack();
        echo json_encode([
            'ok'      => false,
            'message' => 'Tidak ada tagihan top-up maupun order QRIS PENDING dengan nominal Rp ' . number_format($paidAmount, 0, ',', '.'),
        ]);
        exit;
    }

    // Tandai payment_status = 'PAID' terlebih dahulu (mencegah double-process)
    $updPay = $pdo->prepare("
        UPDATE halimpay_transactions
        SET payment_status = 'PAID',
            updated_at = NOW()
        WHERE id = :id AND payment_status = 'UNPAID'
    ");
    $updPay->execute([':id' => $orderTrx['id']]);

    if ($updPay->rowCount() < 1) {
        $pdo->rollBack();
        echo json_encode(['ok' => false, 'message' => 'Order QRIS sudah diproses sebelumnya']);
        exit;
    }

    $pdo->commit();

    // Setelah commit PAID, kirim order ke Digiflazz
    $cfg         = hpLoadApiConfig($pdo);
    $refId       = trim((string)($orderTrx['ref_id'] ?: $orderTrx['trx_code']));
    $providerRes = hpCallDigiflazzTopup($cfg, $refId, (string)$orderTrx['sku'], (string)$orderTrx['target']);
    $trxStatus   = hpNormalizeProviderStatus($providerRes['status'] ?? 'PENDING', $providerRes['rc'] ?? '');
    $snText      = trim((string)($providerRes['sn'] ?? ''));
    $rawJson     = json_encode($providerRes, JSON_UNESCAPED_UNICODE);

    $pdo->beginTransaction();

    $sets = [];
    $args = [':id' => $orderTrx['id']];
    if (isset($trxCols['status']))        { $sets[] = "status = :status";         $args[':status'] = $trxStatus; }
    if (isset($trxCols['trx_status']))    { $sets[] = "trx_status = :trx_status"; $args[':trx_status'] = $trxStatus; }
    if (isset($trxCols['sn']))            { $sets[] = "sn = :sn";                 $args[':sn'] = $snText; }
    if (isset($trxCols['serial_number'])) { $sets[] = "serial_number = :sn_alt";  $args[':sn_alt'] = $snText; }
    if (isset($trxCols['raw_response']))  { $sets[] = "raw_response = :raw_resp"; $args[':raw_resp'] = $rawJson; }
    if (isset($trxCols['updated_at']))    { $sets[] = "updated_at = NOW()"; }

    if (!empty($sets)) {
        $pdo->prepare("UPDATE halimpay_transactions SET " . implode(', ', $sets) . " WHERE id = :id")
            ->execute($args);
    }

    // Tambah poin jika transaksi langsung SUKSES
    $sellPrice = (int)($orderTrx['sell_price'] ?? 0);
    if ($trxStatus === 'SUKSES' && $sellPrice >= 1000) {
        $pts = (int)floor($sellPrice / 1000);
        $pdo->prepare("UPDATE halimpay_users SET points = points + :pts WHERE id = :uid")
            ->execute([':pts' => $pts, ':uid' => (int)$orderTrx['user_id']]);
    }

    $pdo->commit();

    echo json_encode([
        'ok'         => true,
        'type'       => 'order_qris',
        'message'    => 'Pembayaran order QRIS terverifikasi dan diproses ke provider',
        'trx_code'   => $orderTrx['trx_code'],
        'amount'     => $sellPrice,
        'trx_status' => $trxStatus,
        'sn'         => $snText,
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('shopee_webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => 'Internal server error',
    ]);
}
