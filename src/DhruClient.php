<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class DhruClient
{
    public static function defaultSupplier(): ?array
    {
        $pdo = Database::pdo();
        $row = $pdo->query('SELECT * FROM suppliers WHERE active = 1 ORDER BY id ASC LIMIT 1')->fetch();
        return $row ?: null;
    }

    public static function call(string $action, array $extra = [], ?array $supplier = null): array
    {
        $supplier ??= self::defaultSupplier();
        if (!$supplier) {
            throw new \RuntimeException('Nenhum fornecedor ativo cadastrado.');
        }

        $base = rtrim((string) $supplier['base_url'], '/');
        $endpoint = str_ends_with($base, '/api/index.php') ? $base : $base . '/api/index.php';
        $payload = array_merge([
            'username' => (string) $supplier['username'],
            'apiaccesskey' => (string) $supplier['api_key'],
            'action' => $action,
            'requestformat' => 'JSON',
        ], $extra);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($payload),
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => 'SalaVipGSM-Composer/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if (!is_string($body) || $body === '' || $code >= 400) {
            throw new \RuntimeException($error !== '' ? 'Não foi possível concluir a operação agora.' : 'A API não respondeu.');
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new \RuntimeException('A API não retornou JSON.');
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
                return (string) ($item['MESSAGE'] ?? $item['message'] ?? 'A solicitação foi recusada.');
            }
            return (string) $item;
        }
        if (is_array($erro)) {
            return (string) ($erro['MESSAGE'] ?? $erro['message'] ?? 'A solicitação foi recusada.');
        }
        return (string) $erro;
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
                    'cost_usd' => $preco['cost_usd'],
                    'sell_usd' => $preco['sell_usd'],
                    'price_usd' => $preco['sell_usd'],
                    'sell_brl' => $preco['sell_brl'],
                    'price_brl' => $preco['sell_brl'],
                    'fx_rate' => $preco['fx_rate'],
                    'margin_pct' => $marginPct,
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

    public static function parametersXml(array $pares): string
    {
        $miolo = '';
        foreach ($pares as $chave => $valor) {
            $miolo .= '<' . $chave . '>' . htmlspecialchars((string) $valor, ENT_XML1) . '</' . $chave . '>';
        }
        return '<PARAMETERS>' . $miolo . '</PARAMETERS>';
    }
}
