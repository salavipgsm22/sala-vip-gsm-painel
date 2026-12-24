<?php

declare(strict_types=1);

namespace SalaVipGsm;

use PDO;

final class WalletService
{
    public static function ensure(string $userKey): void
    {
        $stmt = Database::pdo()->prepare(Database::insertIgnoreSql(
            'INSERT OR IGNORE INTO wallet_balances (user_key, balance_brl, updated_at) VALUES (?, 0.0, ?)',
            'INSERT INTO wallet_balances (user_key, balance_brl, updated_at) VALUES (?, 0.0, ?) ON CONFLICT (user_key) DO NOTHING'
        ));
        $stmt->execute([self::normalize($userKey), gmdate('c')]);
    }

    public static function balance(string $userKey): float
    {
        self::ensure($userKey);
        $stmt = Database::pdo()->prepare('SELECT balance_brl FROM wallet_balances WHERE user_key = ?');
        $stmt->execute([self::normalize($userKey)]);
        return round((float) $stmt->fetchColumn(), 2);
    }

    public static function createTopup(string $userKey, string $method, float $amountBrl, string $txid): array
    {
        $userKey = self::normalize($userKey);
        $method = strtolower(trim($method));
        if ($userKey === '' || !in_array($method, ['pix', 'binance'], true) || $amountBrl <= 0) {
            throw new \InvalidArgumentException('Informe usuário, método e um valor maior que zero.');
        }
        self::ensure($userKey);
        $fx = PricingService::getUsdBrlRate();
        $amountUsd = PricingService::brlToUsd($amountBrl, (float) $fx['rate']);
        $stmt = Database::pdo()->prepare(
            'INSERT INTO wallet_topups (user_key, method, amount_brl, amount_usd, txid, status, created_at, reviewed_at)
             VALUES (?, ?, ?, ?, ?, \'pendente\', ?, \'\')'
        );
        $stmt->execute([$userKey, $method, round($amountBrl, 2), $amountUsd, trim($txid), gmdate('c')]);
        return [
            'id' => Database::lastInsertId('wallet_topups'),
            'amount_usd' => $amountUsd,
            'fx_rate' => $fx['rate'],
        ];
    }

    public static function pending(): array
    {
        return Database::pdo()
            ->query("SELECT * FROM wallet_topups WHERE status = 'pendente' ORDER BY id DESC")
            ->fetchAll();
    }

    public static function approve(int $id): array
    {
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM wallet_topups WHERE id = ?');
            $stmt->execute([$id]);
            $topup = $stmt->fetch();
            if (!$topup) {
                throw new \RuntimeException('Recarga não encontrada.');
            }
            if ($topup['status'] !== 'pendente') {
                throw new \RuntimeException('Esta recarga já foi analisada.');
            }
            self::ensure((string) $topup['user_key']);
            $pdo->prepare(
                'UPDATE wallet_balances SET balance_brl = ' . Database::roundSql('balance_brl + ?') . ', updated_at = ? WHERE user_key = ?'
            )->execute([(float) $topup['amount_brl'], gmdate('c'), $topup['user_key']]);
            $pdo->prepare(
                "UPDATE wallet_topups SET status = 'aprovado', reviewed_at = ? WHERE id = ?"
            )->execute([gmdate('c'), $id]);
            $pdo->commit();
            return [
                'id' => $id,
                'user_key' => $topup['user_key'],
                'balance_brl' => self::balance((string) $topup['user_key']),
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function reject(int $id): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare("SELECT status FROM wallet_topups WHERE id = ?");
        $stmt->execute([$id]);
        $status = $stmt->fetchColumn();
        if ($status === false) {
            throw new \RuntimeException('Recarga não encontrada.');
        }
        if ($status !== 'pendente') {
            throw new \RuntimeException('Esta recarga já foi analisada.');
        }
        $pdo->prepare("UPDATE wallet_topups SET status = 'recusado', reviewed_at = ? WHERE id = ?")
            ->execute([gmdate('c'), $id]);
    }

    public static function debit(string $userKey, float $amountBrl): void
    {
        $pdo = Database::pdo();
        self::ensure($userKey);
        $stmt = $pdo->prepare(
            'UPDATE wallet_balances SET balance_brl = ' . Database::roundSql('balance_brl - ?') . ', updated_at = ?
             WHERE user_key = ? AND balance_brl >= ?'
        );
        $stmt->execute([round($amountBrl, 2), gmdate('c'), self::normalize($userKey), round($amountBrl, 2)]);
        if ($stmt->rowCount() !== 1) {
            throw new \RuntimeException('Saldo insuficiente.');
        }
    }

    public static function normalize(string $userKey): string
    {
        return strtolower(trim($userKey));
    }
}
