<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class ShruClient
{
    public static function configured(): bool
    {
        return Env::get('SHRU_KEY_ID') !== '' && Env::get('SHRU_SECRET') !== '';
    }

    public static function baseUrl(): string
    {
        $base = rtrim(Env::get('SHRU_BASE_URL', 'https://www.ra1nunlocker.com'), '/');
        if (str_ends_with($base, '/api/shru')) {
            $base = substr($base, 0, -strlen('/api/shru'));
        }
        if (str_ends_with($base, '/main')) {
            $base = substr($base, 0, -strlen('/main'));
        }
        return rtrim($base, '/');
    }

    public static function redact(string $message): string
    {
        foreach ([Env::get('SHRU_SECRET'), Env::get('SHRU_KEY_ID'), Env::get('DHRU_API_KEY'), Env::get('ADMIN_PASS')] as $secret) {
            if ($secret !== '') {
                $message = str_replace($secret, '[oculto]', $message);
            }
        }
        return $message;
    }

    public static function accountInfo(): array
    {
        return self::request(['action' => 'account_info']);
    }

    public static function sync(): array
    {
        return self::request(['action' => 'sync']);
    }

    /** @param array<string, mixed> $order */
    public static function submitOrder(array $order): array
    {
        return self::request(['action' => 'submit_order'] + $order);
    }

    public static function checkStatus(string $orderId): array
    {
        return self::request(['action' => 'check_status', 'order_id' => (int) $orderId]);
    }

    public static function errorMessage(array $data): ?string
    {
        if (($data['success'] ?? false) === true) {
            return null;
        }
        $message = trim((string) ($data['message'] ?? ''));
        return self::redact($message !== '' ? $message : 'A solicitação foi recusada.');
    }

    public static function parseAccount(array $data): array
    {
        return [
            'email' => (string) ($data['email'] ?? ''),
            'currency' => (string) ($data['currency'] ?? 'USD'),
            'saldo_numerico' => (float) ($data['balance'] ?? 0),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function extractServices(array $data, float $marginPct, float $fxRate): array
    {
        $lista = $data['services'] ?? [];
        $out = [];
        if (!is_array($lista)) {
            return $out;
        }
        foreach ($lista as $srv) {
            if (!is_array($srv)) {
                continue;
            }
            $unit = (float) ($srv['price'] ?? 0);
            $qty = self::orderQuantity($srv);
            $custo = $qty !== null ? $unit * $qty : $unit;
            $preco = PricingService::calcServicePricing($custo, $marginPct, $fxRate);
            $fields = is_array($srv['fields'] ?? null) ? $srv['fields'] : [];
            $requiredField = false;
            foreach ($fields as $field) {
                if (is_array($field) && !empty($field['required'])) {
                    $requiredField = true;
                    break;
                }
            }
            $out[] = [
                'id' => (string) ($srv['id'] ?? ''),
                'name' => (string) ($srv['name'] ?? ''),
                'group' => (string) ($srv['group'] ?? ''),
                'time' => (string) ($srv['delivery'] ?? '-'),
                'input_required' => (bool) ($srv['input_required'] ?? false),
                'quantity' => $qty,
                'needs_fields' => $requiredField,
                'cost_usd' => $preco['cost_usd'],
                'sell_usd' => $preco['sell_usd'],
                'price_usd' => $preco['sell_usd'],
                'sell_brl' => $preco['sell_brl'],
                'price_brl' => $preco['sell_brl'],
                'fx_rate' => $preco['fx_rate'],
                'margin_pct' => $preco['margin_pct'],
            ];
        }
        usort($out, static fn(array $a, array $b): int => [$a['group'], $a['name']] <=> [$b['group'], $b['name']]);
        return $out;
    }

    /** @param array<string, mixed> $service */
    public static function orderQuantity(array $service): ?int
    {
        if (($service['type'] ?? '') !== 'quantity') {
            return null;
        }
        $range = $service['quantity'] ?? null;
        if (!is_array($range)) {
            return 1;
        }
        $min = (int) ($range['min'] ?? 1);
        $max = (int) ($range['max'] ?? $min);
        if ($min < 1) {
            $min = 1;
        }
        if ($min === $max) {
            return $min;
        }
        return $min;
    }

    public static function statusLabel(string $status): string
    {
        return match (strtolower($status)) {
            'queued' => 'Novo',
            'processing' => 'Em processamento',
            'completed' => 'Concluído',
            'rejected' => 'Rejeitado',
            'refunded' => 'Reembolsado',
            default => $status !== '' ? $status : 'PENDING',
        };
    }

    /** @param array<string, mixed> $payload */
    private static function request(array $payload): array
    {
        if (!self::configured()) {
            throw new \RuntimeException('Configure SHRU_KEY_ID e SHRU_SECRET no Environment do Render.');
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($body)) {
            throw new \RuntimeException('Não foi possível montar o pedido para o fornecedor.');
        }

        $timestamp = (string) time();
        $signature = hash_hmac('sha256', "POST\n/api/shru\n{$timestamp}\n{$body}", Env::get('SHRU_SECRET'));
        $endpoint = self::baseUrl() . '/api/shru';

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_USERAGENT => 'SalaVipGSM-Composer/1.0',
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Key-Id: ' . Env::get('SHRU_KEY_ID'),
                'X-Timestamp: ' . $timestamp,
                'X-Signature: ' . $signature,
            ],
        ]);
        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $error !== '') {
            $detail = $error !== '' ? $error : 'falha na conexão';
            $suffix = $code > 0 ? ' (HTTP ' . $code . ')' : '';
            throw new \RuntimeException(self::redact('cURL: ' . $detail . $suffix));
        }
        if (!is_string($raw) || trim($raw) === '') {
            throw new \RuntimeException('Resposta vazia (HTTP ' . $code . ').');
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Resposta inválida: não é JSON (HTTP ' . $code . ').');
        }
        if ($code === 0 || $code >= 500) {
            $message = trim((string) ($data['message'] ?? ''));
            throw new \RuntimeException(self::redact($message !== '' ? $message : 'HTTP ' . $code . ' ao consultar o fornecedor.'));
        }
        if ($code >= 400 && ($data['success'] ?? null) !== false) {
            $message = trim((string) ($data['message'] ?? ''));
            throw new \RuntimeException(self::redact($message !== '' ? $message : 'HTTP ' . $code . ' ao consultar o fornecedor.'));
        }
        return $data;
    }
}
