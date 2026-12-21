<?php

declare(strict_types=1);

namespace SalaVipGsm;

use PDO;

final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $config = require dirname(__DIR__) . '/config/database.php';
        $path = (string) $config['sqlite_path'];
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        self::$pdo = $pdo;
        self::migrate($pdo);
        return $pdo;
    }

    public static function migrate(?PDO $pdo = null): void
    {
        $pdo ??= self::pdo();

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role TEXT NOT NULL DEFAULT \'client\',
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS wallet_balances (
                user_key TEXT PRIMARY KEY,
                balance_brl REAL NOT NULL DEFAULT 0.0,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS wallet_topups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_key TEXT NOT NULL,
                method TEXT NOT NULL,
                amount_brl REAL NOT NULL,
                amount_usd REAL DEFAULT 0.0,
                txid TEXT DEFAULT \'\',
                status TEXT NOT NULL DEFAULT \'pendente\',
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                reviewed_at TEXT DEFAULT \'\'
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS suppliers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                base_url TEXT NOT NULL,
                username TEXT NOT NULL,
                api_key TEXT NOT NULL,
                margin_pct REAL NOT NULL DEFAULT 30.0,
                active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL
            )'
        );

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS orders (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_key TEXT NOT NULL,
                service_id TEXT NOT NULL,
                service_name TEXT NOT NULL,
                imei TEXT NOT NULL,
                reference_id TEXT DEFAULT \'\',
                supplier_id INTEGER,
                cost_usd REAL NOT NULL DEFAULT 0,
                sell_usd REAL NOT NULL DEFAULT 0,
                fx_rate REAL NOT NULL DEFAULT 0,
                sell_brl REAL NOT NULL DEFAULT 0,
                result_text TEXT NOT NULL DEFAULT \'\',
                status TEXT NOT NULL DEFAULT \'PENDING\',
                created_at TEXT DEFAULT CURRENT_TIMESTAMP
            )'
        );

        self::ensureColumn($pdo, 'orders', 'supplier_id', 'INTEGER');
        self::ensureColumn($pdo, 'orders', 'cost_usd', 'REAL NOT NULL DEFAULT 0');
        self::ensureColumn($pdo, 'orders', 'sell_usd', 'REAL NOT NULL DEFAULT 0');
        self::ensureColumn($pdo, 'orders', 'fx_rate', 'REAL NOT NULL DEFAULT 0');
        self::ensureColumn($pdo, 'orders', 'sell_brl', 'REAL NOT NULL DEFAULT 0');
        self::ensureColumn($pdo, 'orders', 'result_text', 'TEXT NOT NULL DEFAULT \'\'');
        self::ensureColumn($pdo, 'wallet_topups', 'amount_usd', 'REAL DEFAULT 0.0');
        self::ensureColumn($pdo, 'wallet_topups', 'txid', 'TEXT DEFAULT \'\'');
        self::ensureColumn($pdo, 'wallet_topups', 'reviewed_at', 'TEXT DEFAULT \'\'');

        self::seedDefaultSupplier($pdo);
    }

    private static function ensureColumn(PDO $pdo, string $table, string $column, string $definition): void
    {
        $stmt = $pdo->query('PRAGMA table_info(' . $table . ')');
        $columns = $stmt ? $stmt->fetchAll() : [];
        foreach ($columns as $info) {
            if (($info['name'] ?? '') === $column) {
                return;
            }
        }
        try {
            $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
        } catch (\Throwable) {
            // Banco antigo: ignora se a coluna já existir ou o ALTER não for suportado.
        }
    }

    private static function seedDefaultSupplier(PDO $pdo): void
    {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn();
        if ($count > 0) {
            return;
        }

        $baseUrl = rtrim(Env::get('DHRU_BASE_URL', 'https://gsx.info'), '/');
        $username = Env::get('DHRU_USERNAME', 'salavipgsm22');
        $apiKey = Env::get('DHRU_API_KEY');
        if ($baseUrl === '' || $username === '' || $apiKey === '') {
            return;
        }

        $margin = (float) Env::get('PROFIT_MARGIN_PCT', '30');
        $stmt = $pdo->prepare(
            'INSERT INTO suppliers (name, base_url, username, api_key, margin_pct, active, created_at)
             VALUES (?, ?, ?, ?, ?, 1, ?)'
        );
        $stmt->execute(['GSX Info', $baseUrl, $username, $apiKey, $margin > 0 ? $margin : 30.0, gmdate('c')]);
    }
}
