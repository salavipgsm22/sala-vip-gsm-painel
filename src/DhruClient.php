<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class DhruClient
{
    public static function defaultSupplier(): ?array
    {
        $pdo = Database::pdo();
        $row = Database::activeSupplier($pdo);
        if (!$row) {
            $row = Database::syncDefaultSupplier($pdo);
        }
        if ($row) {
            return $row;
        }
        return null;
    }

    public static function outboundIp(): string
    {
        $ch = curl_init('https://api.ipify.org');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_USERAGENT => 'SalaVipGSM-Composer/1.0',
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        $ip = is_string($body) ? trim($body) : '';
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : '';
    }

    public static function redact(string $message): string
    {
        $secrets = [
            Env::get('DHRU_API_KEY'),
            Env::get('SHRU_SECRET'),
            Env::get('SHRU_KEY_ID'),
            Env::get('ADMIN_PASS'),
            Env::get('DATABASE_URL'),
        ];
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $message = str_replace($secret, '[oculto]', $message);
            }
        }
        return $message;
    }

    public static function call(string $action, array $extra = [], ?array $supplier = null): array
    {
        $supplier ??= self::defaultSupplier();
        if (!$supplier) {
            throw new \RuntimeException('Nenhum fornecedor ativo cadastrado.');
        }

        $apiKey = Env::get('DHRU_API_KEY');
        if ($apiKey === '') {
            throw new \RuntimeException('Chave da API do fornecedor não configurada.');
        }
        $username = Env::get('DHRU_USERNAME', (string) ($supplier['username'] ?? ''));
        if ($username === '') {
            throw new \RuntimeException('Usuário da API do fornecedor não configurado.');
        }

        $base = rtrim((string) $supplier['base_url'], '/');
        $endpoint = str_ends_with($base, '/api/index.php') ? $base : $base . '/api/index.php';
        $payload = array_merge([
            'username' => $username,
            'apiaccesskey' => $apiKey,
            'action' => $action,
            'requestformat' => 'JSON',
        ], $extra);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($payload),
            CURLOPT_TIMEOUT => 30,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_USERAGENT => 'SalaVipGSM-Composer/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $error !== '') {
            $detail = $error !== '' ? $error : 'falha na conexão';
            $suffix = $code > 0 ? ' (HTTP ' . $code . ')' : '';
            throw new \RuntimeException(self::redact('cURL: ' . $detail . $suffix));
        }
        if (!is_string($body) || trim($body) === '') {
            throw new \RuntimeException('Resposta vazia (HTTP ' . $code . ').');
        }
        if ($code >= 400 || $code === 0) {
            throw new \RuntimeException('HTTP ' . $code . ' ao consultar o fornecedor.');
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Resposta inválida: não é JSON (HTTP ' . $code . ').');
        }
        return $data;
    }

    public static function errorMessage(array $data): ?string
    {
        $erro = $data['ERROR'] ?? null;
        if (!$erro) {
            return null;
        }
        if (is_array($erro) && isset($erro[0])) {
            $item = $erro[0];
            if (is_array($item)) {
                return self::redact((string) ($item['MESSAGE'] ?? $item['message'] ?? 'A solicitação foi recusada.'));
            }
            return self::redact((string) $item);
        }
        if (is_array($erro)) {
            return self::redact((string) ($erro['MESSAGE'] ?? $erro['message'] ?? 'A solicitação foi recusada.'));
        }
        return self::redact((string) $erro);
    }

    public static function successBlock(array $data): array
    {
        $sucesso = $data['SUCCESS'] ?? null;
        if (is_array($sucesso) && isset($sucesso[0]) && is_array($sucesso[0])) {
            return $sucesso[0];
        }
        if (is_array($sucesso)) {
            return $sucesso;
        }
        return $data;
    }

    public static function parseAccount(array $data): array
    {
        $origem = self::successBlock($data);
        $bloco = $origem['AccountInfo'] ?? $origem['AccoutInfo'] ?? $data['AccountInfo'] ?? $data['AccoutInfo'] ?? [];
        if (is_array($bloco) && isset($bloco[0]) && is_array($bloco[0])) {
            $bloco = $bloco[0];
        }
        if (!is_array($bloco)) {
            $bloco = [];
        }
        $raw = (string) ($bloco['creditraw'] ?? $bloco['credit'] ?? '0');
        $saldo = (float) str_replace(['$', ','], '', $raw);
        return [
            'email' => (string) ($bloco['mail'] ?? ''),
            'currency' => (string) ($bloco['currency'] ?? 'USD'),
            'saldo_numerico' => $saldo,
        ];
    }

    public static function extractServices(array $data, float $marginPct, float $fxRate): array
    {
        $raiz = self::successBlock($data);
        $lista = isset($raiz['LIST']) && is_array($raiz['LIST']) ? $raiz['LIST'] : $raiz;
        $out = [];
        if (!is_array($lista)) {
            return $out;
        }
        foreach ($lista as $chave => $valor) {
            if (!is_array($valor) || !isset($valor['SERVICES']) || !is_array($valor['SERVICES'])) {
                continue;
            }
            $grupo = (string) ($valor['GROUPNAME'] ?? $chave);
            foreach ($valor['SERVICES'] as $sid => $srv) {
                if (!is_array($srv)) {
                    continue;
                }
                $custo = (float) str_replace(['$', ','], '', (string) ($srv['CREDIT'] ?? '0'));
                $preco = PricingService::calcServicePricing($custo, $marginPct, $fxRate);
                $out[] = [
                    'id' => (string) ($srv['SERVICEID'] ?? $sid),
                    'name' => (string) ($srv['SERVICENAME'] ?? ''),
                    'group' => (string) ($srv['GROUPNAME'] ?? $grupo),
                    'time' => (string) ($srv['TIME'] ?? '-'),
                    'service_type' => (string) ($srv['SERVICETYPE'] ?? $valor['GROUPTYPE'] ?? ''),
                    'custom_fields' => self::customFields($srv),
                    'cost_usd' => $preco['cost_usd'],
                    'sell_usd' => $preco['sell_usd'],
                    'price_usd' => $preco['sell_usd'],
                    'sell_brl' => $preco['sell_brl'],
                    'price_brl' => $preco['sell_brl'],
                    'fx_rate' => $preco['fx_rate'],
                    'margin_pct' => $preco['margin_pct'],
                ];
            }
        }
        usort($out, static fn(array $a, array $b): int => [$a['group'], $a['name']] <=> [$b['group'], $b['name']]);
        return $out;
    }

    public static function resultText(array $block): string
    {
        $partes = [];
        foreach (['CODE', 'RESULT', 'MESSAGE', 'COMMENTS'] as $chave) {
            $valor = $block[$chave] ?? $block[strtolower($chave)] ?? '';
            if ($valor !== null && $valor !== '') {
                $partes[] = trim((string) $valor);
            }
        }
        return implode("\n", $partes);
    }

    /**
     * @param array<string, mixed> $service
     * @return list<array<string, mixed>>
     */
    public static function customFields(array $service): array
    {
        $raw = $service['Requires.Custom'] ?? $service['CUSTOM'] ?? $service['Requires']['Custom'] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = trim((string) ($field['fieldname'] ?? $field['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $required = $field['required'] ?? 0;
            $out[] = [
                'fieldname' => $name,
                'fieldtype' => (string) ($field['fieldtype'] ?? 'text'),
                'required' => $required === 1 || $required === '1' || $required === 'on' || $required === true,
            ];
        }
        return $out;
    }

    public static function parametersXml(array $pares): string
    {
        $miolo = '';
        foreach ($pares as $chave => $valor) {
            $miolo .= '<' . $chave . '>' . htmlspecialchars((string) $valor, ENT_XML1) . '</' . $chave . '>';
        }
        return '<PARAMETERS>' . $miolo . '</PARAMETERS>';
    }
}
