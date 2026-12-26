<?php
// webhook.php - Receiver callback provider (Digiflazz-style, idempotent & sinkron schema)
date_default_timezone_set('Asia/Jakarta');

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/api.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    hpJsonResponse(405, ['ok' => false, 'message' => 'Method not allowed']);
}

if (empty($dbReady) || !($pdo instanceof PDO)) {
    hpJsonResponse(503, ['ok' => false, 'message' => 'Database unavailable']);
}

hpEnsureTables($pdo);
$cfg = hpLoadApiConfig($pdo);

$rawPayload = file_get_contents('php://input') ?: '';
$sigHeader  = trim((string)(
    $_SERVER['HTTP_X_HUB_SIGNATURE']
    ?? $_SERVER['HTTP_X_HUB_SIGNATURE_256']
    ?? $_SERVER['HTTP_X_DIGIFLAZZ_SIGNATURE']
    ?? $_SERVER['HTTP_X_SIGNATURE']
    ?? ''
));

$secret   = trim((string)($cfg['webhook_secret'] ?? ''));
$sigValid = true;

if ($secret !== '') {
    $expectedSha1   = 'sha1=' . hash_hmac('sha1', $rawPayload, $secret);
    $expectedSha256 = 'sha256=' . hash_hmac('sha256', $rawPayload, $secret);
    $expectedMd5    = md5($secret . $rawPayload);
    $sigLower       = strtolower($sigHeader);

    $sigValid = (
        $sigHeader !== '' && (
            hash_equals($expectedSha1, $sigLower) ||
            hash_equals($expectedSha256, $sigLower) ||
            hash_equals($expectedMd5, $sigLower)
        )
    );
}

$decoded = json_decode($rawPayload, true);
$data    = (is_array($decoded) && isset($decoded['data']) && is_array($decoded['data']))
    ? $decoded['data']
    : (is_array($decoded) ? $decoded : []);

$refId     = trim((string)($data['ref_id'] ?? ''));
$rc        = trim((string)($data['rc'] ?? ''));
$sn        = trim((string)($data['sn'] ?? ($data['serial_number'] ?? '')));
$rawStatus = (string)($data['status'] ?? ($data['trx_status'] ?? ''));

// Abaikan ping/test webhook tanpa ref_id agar tidak dianggap error
if ($refId === '') {
    hpJsonResponse(200, ['ok' => true, 'message' => 'Ping ignored (no ref_id)']);
}

$nextStatus = hpNormalizeProviderStatus($rawStatus, $rc);
$eventHash  = hash('sha256', $refId . '|' . $nextStatus . '|' . $rc . '|' . $sn . '|' . $rawPayload);

try {
    // 1. Catat log dulu agar tetap terekam meski signature tidak valid
    $logStmt = $pdo->prepare("
        INSERT IGNORE INTO halimpay_webhook_logs
            (event_hash, ref_id, status_mapped, signature_valid, payload)
        VALUES
            (:h, :ref_id, :st, :valid, :payload)
    ");
    $logStmt->execute([
        ':h'       => $eventHash,
        ':ref_id'  => $refId,
        ':st'      => $nextStatus,
        ':valid'   => $sigValid ? 1 : 0,
        ':payload' => $rawPayload,
    ]);

    if (!$sigValid) {
        hpJsonResponse(401, ['ok' => false, 'message' => 'Invalid signature']);
    }

    if ($logStmt->rowCount() === 0) {
        hpJsonResponse(200, ['ok' => true, 'duplicate' => true]);
    }

    $pdo->beginTransaction();

    $cols = hpTrxColumns($pdo);

    $stExpr = (isset($cols['trx_status']) && isset($cols['status']))
        ? "COALESCE(NULLIF(trx_status, ''), status)"
        : (isset($cols['trx_status']) ? 'trx_status' : 'status');
    $priceExpr = isset($cols['sell_price']) ? 'sell_price' : (isset($cols['price']) ? 'price' : '0');
    $hasPtsCol = hpColumnExists($pdo, 'halimpay_transactions', 'points_earned');
    $ptsExpr   = $hasPtsCol ? 'points_earned' : '0';

    $whereRef = isset($cols['ref_id'])
        ? '(ref_id = :ref_id OR trx_code = :trx_code)'
        : 'trx_code = :trx_code';
    $findArgs = [':trx_code' => $refId];
    if (isset($cols['ref_id'])) {
        $findArgs[':ref_id'] = $refId;
    }

    $tStmt = $pdo->prepare("
        SELECT id, trx_code, user_id, {$priceExpr} AS sell_price, {$ptsExpr} AS points_earned, {$stExpr} AS cur_status
        FROM halimpay_transactions
        WHERE {$whereRef}
        ORDER BY id DESC
        LIMIT 1
        FOR UPDATE
    ");
    $tStmt->execute($findArgs);
    $trx = $tStmt->fetch(PDO::FETCH_ASSOC);

    if (is_array($trx)) {
        $prevStatus = hpNormalizeProviderStatus($trx['cur_status'] ?? 'PENDING');
        $userId     = (int)$trx['user_id'];
        $sellPrice  = (int)$trx['sell_price'];
        $points     = (int)$trx['points_earned'];

        if ($points <= 0 && $sellPrice >= 1000) {
            $points = (int)floor($sellPrice / 1000);
        }

        // Refund saldo hanya sekali jika sebelumnya masih PENDING
        if ($nextStatus === 'GAGAL' && $prevStatus === 'PENDING' && $sellPrice > 0) {
            $pdo->prepare("UPDATE halimpay_users SET balance = balance + :amt WHERE id = :id")
                ->execute([':amt' => $sellPrice, ':id' => $userId]);
        }

        // Tambah poin hanya sekali saat transisi dari PENDING ke SUKSES
        if ($nextStatus === 'SUKSES' && $prevStatus === 'PENDING' && $points > 0) {
            $pdo->prepare("UPDATE halimpay_users SET points = points + :pts WHERE id = :id")
                ->execute([':pts' => $points, ':id' => $userId]);
        }

        // Jangan timpa status final (SUKSES / GAGAL) kembali menjadi PENDING
        $allowStatusUpdate = ($prevStatus === 'PENDING' || $nextStatus !== 'PENDING');

        $sets = [];
        $args = [':id' => (int)$trx['id']];

        if ($allowStatusUpdate && isset($cols['status']))     { $sets[] = "status = :status";         $args[':status'] = $nextStatus; }
        if ($allowStatusUpdate && isset($cols['trx_status'])) { $sets[] = "trx_status = :trx_status"; $args[':trx_status'] = $nextStatus; }
        if ($sn !== '' && isset($cols['sn']))                 { $sets[] = "sn = :sn";                 $args[':sn'] = $sn; }
        if ($sn !== '' && isset($cols['serial_number']))      { $sets[] = "serial_number = :sn_alt";  $args[':sn_alt'] = $sn; }
        if (isset($cols['raw_response']))                     { $sets[] = "raw_response = :raw_resp"; $args[':raw_resp'] = $rawPayload; }
        if (isset($cols['updated_at']))                       { $sets[] = "updated_at = NOW()"; }
        if (hpColumnExists($pdo, 'halimpay_transactions', 'raw_provider_json')) {
            $sets[] = "raw_provider_json = :raw_json";
            $args[':raw_json'] = $rawPayload;
        }

        if (!empty($sets)) {
            $pdo->prepare("UPDATE halimpay_transactions SET " . implode(', ', $sets) . " WHERE id = :id")
                ->execute($args);
        }

        $pdo->prepare("UPDATE halimpay_webhook_logs SET trx_code = :code WHERE event_hash = :h")
            ->execute([':code' => (string)$trx['trx_code'], ':h' => $eventHash]);
    }

    $pdo->commit();
    hpJsonResponse(200, ['ok' => true, 'ref_id' => $refId, 'status' => $nextStatus]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('HalimPay webhook error: ' . $e->getMessage());
    hpJsonResponse(500, ['ok' => false, 'message' => 'Webhook processing failed']);
}
