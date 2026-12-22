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
        self::ensureColumn($pdo, 'users', 'verified', 'INTEGER NOT NULL DEFAULT 1');
        self::ensureColumn($pdo, 'users', 'verify_token', 'TEXT NOT NULL DEFAULT \'\'');
        self::ensureColumn($pdo, 'users', 'google_sub', 'TEXT NOT NULL DEFAULT \'\'');
        self::ensureColumn($pdo, 'users', 'verify_expires', 'TEXT NOT NULL DEFAULT \'\'');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS auth_throttle (
                ip TEXT NOT NULL,
                action TEXT NOT NULL,
                hits INTEGER NOT NULL DEFAULT 0,
                window_start TEXT NOT NULL,
                PRIMARY KEY (ip, action)
            )'
        );

        self::syncDefaultSupplier($pdo);
    }

    public static function syncDefaultSupplier(?PDO $pdo = null): ?array
    {
        $pdo ??= self::pdo();
        $shru = ShruClient::configured();
        $baseUrl = $shru
            ? ShruClient::baseUrl()
            : rtrim(Env::get('DHRU_BASE_URL', 'https://www.ra1nunlocker.com'), '/');
        if (!str_contains(strtolower($baseUrl), 'ra1nunlocker.com')) {
            $baseUrl = 'https://www.ra1nunlocker.com';
        }
        $username = $shru ? Env::get('SHRU_KEY_ID') : Env::get('DHRU_USERNAME', 'salavipgsm40cd702b0a');
        $apiKey = $shru ? Env::get('SHRU_SECRET') : Env::get('DHRU_API_KEY');
        $supplierName = 'Ra1n Unlocker';
        if ($baseUrl === '' || $username === '' || $apiKey === '') {
            return self::activeSupplier($pdo);
        }

        $margin = (float) Env::get('PROFIT_MARGIN_PCT', '30');
        if ($margin <= 0) {
            $margin = 30.0;
        }

        $existing = self::supplierRow($pdo);
        if ($existing) {
            $keepMargin = (float) ($existing['margin_pct'] ?? 0);
            if ($keepMargin <= 0) {
                $keepMargin = $margin;
            }
            $stmt = $pdo->prepare(
                'UPDATE suppliers SET name = ?, base_url = ?, username = ?, api_key = ?, margin_pct = ?, active = 1 WHERE id = ?'
            );
            $stmt->execute([$supplierName, $baseUrl, $username, $apiKey, $keepMargin, $existing['id']]);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO suppliers (name, base_url, username, api_key, margin_pct, active, created_at)
                 VALUES (?, ?, ?, ?, ?, 1, ?)'
            );
            $stmt->execute([$supplierName, $baseUrl, $username, $apiKey, $margin, gmdate('c')]);
        }

        $current = self::activeSupplier($pdo);
        if ($current) {
            $pdo->prepare('UPDATE suppliers SET active = 0 WHERE id <> ?')->execute([(int) $current['id']]);
        }
        return $current;
    }

    public static function activeSupplier(?PDO $pdo = null): ?array
    {
        $pdo ??= self::pdo();
        foreach (self::supplierRows($pdo) as $row) {
            if ((int) ($row['active'] ?? 0) === 1 && self::isRa1n($row)) {
                return $row;
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function publicSuppliers(?PDO $pdo = null): array
    {
        $pdo ??= self::pdo();
        $out = [];
        foreach (self::supplierRows($pdo) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'base_url' => (string) $row['base_url'],
                'username' => (string) $row['username'],
                'margin_pct' => (float) $row['margin_pct'],
                'active' => (int) $row['active'],
            ];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private static function supplierRows(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT * FROM suppliers ORDER BY id ASC');
        $rows = $stmt ? $stmt->fetchAll() : [];
        return is_array($rows) ? $rows : [];
    }

    /** @param array<string, mixed> $row */
    private static function isRa1n(array $row): bool
    {
        $url = strtolower((string) ($row['base_url'] ?? ''));
        $name = strtolower(trim((string) ($row['name'] ?? '')));
        return str_contains($url, 'ra1nunlocker.com')
            || $name === 'gsx info'
            || $name === 'ra1n unlocker';
    }

    /** @return array<string, mixed>|null */
    private static function supplierRow(PDO $pdo): ?array
    {
        foreach (self::supplierRows($pdo) as $row) {
            if (self::isRa1n($row)) {
                return $row;
            }
        }
        return null;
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

}
