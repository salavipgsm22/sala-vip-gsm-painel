<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class App
{
    public static function boot(string $root): void
    {
        Env::load($root);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => $https,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
        Database::pdo();
    }

    public static function sameSecret(string $known, string $given): bool
    {
        if ($known === '' || $given === '') {
            return false;
        }
        return hash_equals($known, $given);
    }

    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function body(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : $_POST;
    }

    public static function user(): ?array
    {
        return $_SESSION['user'] ?? null;
    }

    public static function requireUser(): array
    {
        $user = self::user();
        if (!$user) {
            self::json(['ok' => false, 'error' => 'Faça login.'], 401);
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireUser();
        if (($user['role'] ?? '') !== 'admin') {
            self::json(['ok' => false, 'error' => 'Acesso admin.'], 403);
        }
        return $user;
    }

    public static function manualTools(): array
    {
        return [
            ['id' => 'tool-unlocktool', 'name' => 'UnlockTool — Aluguel / Ativação', 'time' => 'Sob consulta'],
            ['id' => 'tool-chimera', 'name' => 'Chimera Tool — Licença / Créditos', 'time' => 'Sob consulta'],
            ['id' => 'tool-tsm', 'name' => 'TSM Tool — Aluguel / Ativação', 'time' => 'Sob consulta'],
            ['id' => 'tool-dft', 'name' => 'DFT Pro — Aluguel / Licença', 'time' => 'Sob consulta'],
            ['id' => 'tool-octopus', 'name' => 'Octopus Box / Digital — Créditos', 'time' => 'Sob consulta'],
            ['id' => 'tool-amt', 'name' => 'AMT (Android Multi Tool) — Créditos', 'time' => 'Sob consulta'],
            ['id' => 'tool-pandora', 'name' => 'Pandora Box / Digital — Licença', 'time' => 'Sob consulta'],
        ];
    }

    public static function publicConfig(): array
    {
        $fx = PricingService::getUsdBrlRate();
        $config = [
            'whatsapp' => Env::get('WHATSAPP_RENTAL', '31988122950'),
            'pix_key' => Env::get('PIX_KEY'),
            'pix_receiver_name' => Env::get('PIX_RECEIVER_NAME'),
            'pix_configured' => Env::get('PIX_KEY') !== '',
            'binance_pay_id' => Env::get('BINANCE_PAY_ID', '181601956'),
            'dhru_configured' => SupplierClient::configured(),
            'fx_rate' => $fx['rate'],
            'fx_source' => $fx['source'],
            'google_ready' => AccountGate::googleConfigured(),
            'passkey_ready' => true,
        ];
        $user = self::user();
        if ($user && (int) ($user['id'] ?? 0) > 0) {
            $config['passkey_registered'] = Passkey::hasCredential((int) $user['id']);
        }
        if ((self::user()['role'] ?? '') === 'admin') {
            $config['margin_pct'] = PricingService::marginPct();
        }
        return $config;
    }

    public static function missingDhruMessage(): string
    {
        if ((self::user()['role'] ?? '') === 'admin') {
            return SupplierClient::missingMessage();
        }
        return 'Catálogo temporariamente indisponível. Tente novamente em instantes.';
    }

    public static function catalogUserMessage(string $message): string
    {
        if ((self::user()['role'] ?? '') === 'admin') {
            return $message;
        }
        return 'Catálogo temporariamente indisponível. Tente novamente em instantes.';
    }
}
