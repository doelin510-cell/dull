<?php
// db_config.php - Konfigurasi koneksi PDO & inisialisasi tabel HalimPay

$dbHost = 'localhost';
$dbName = 'hapt3441_halimpay';
$dbUser = 'hapt3441_halimpay';
$dbPass = 'halimpay12345@';

$dbReady = false;
$dbError = '';
$pdo = null;

try {
    $dsn = "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS digiflazz_config (
            id INT AUTO_INCREMENT PRIMARY KEY,
            username VARCHAR(100) NOT NULL,
            api_key VARCHAR(255) NOT NULL,
            margin INT NOT NULL DEFAULT 1500,
            logo_url VARCHAR(255) NOT NULL DEFAULT 'logo-halimpay.png',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    try {
        $pdo->exec("ALTER TABLE digiflazz_config ADD COLUMN logo_url VARCHAR(255) NOT NULL DEFAULT 'logo-halimpay.png' AFTER margin");
    } catch (PDOException $e) {
        // Abaikan jika kolom logo_url sudah ada
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS ppob_transactions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ref_id VARCHAR(64) NOT NULL UNIQUE,
            sku VARCHAR(64) NOT NULL,
            product_name VARCHAR(150) NOT NULL,
            target_no VARCHAR(64) NOT NULL,
            price INT NOT NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'PENDING',
            sn VARCHAR(150) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $dbReady = true;
} catch (PDOException $e) {
    $dbError = $e->getMessage();
}
