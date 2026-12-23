<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class SupplierClient
{
    public static function usesShru(): bool
    {
        return ShruClient::configured();
    }

    public static function configured(): bool
    {
        return self::usesShru() || Env::get('DHRU_API_KEY') !== '';
    }

    public static function missingMessage(): string
    {
        return 'Configure SHRU_KEY_ID e SHRU_SECRET da Ra1n Unlocker no Environment do Render para ativar o catálogo. O painel continua no ar.';
    }

    public static function redact(string $message): string
    {
        return ShruClient::redact(DhruClient::redact($message));
    }

    public static function defaultSupplier(): ?array
    {
        return DhruClient::defaultSupplier();
    }

    /** @return list<array<string, mixed>> */
    public static function services(array $supplier, float $margin, float $fxRate): array
    {
        if (self::usesShru()) {
            $raw = ShruClient::sync();
            $erro = ShruClient::errorMessage($raw);
            if ($erro) {
                throw new \RuntimeException($erro);
            }
            return ShruClient::extractServices($raw, $margin, $fxRate);
        }

        $raw = DhruClient::call('imeiservicelist', [], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            throw new \RuntimeException($erro);
        }
        $services = DhruClient::extractServices($raw, $margin, $fxRate);
        try {
            $serverRaw = DhruClient::call('serverservicelist', [], $supplier);
            if (!DhruClient::errorMessage($serverRaw)) {
                $services = self::mergeServices($services, DhruClient::extractServices($serverRaw, $margin, $fxRate));
            }
        } catch (\Throwable) {
            // A lista IMEI da Ra1n já inclui as ativações; a lista de servidor é complementar.
        }
        return $services;
    }

    /**
     * @param list<array<string, mixed>> $base
     * @param list<array<string, mixed>> $extra
     * @return list<array<string, mixed>>
     */
    private static function mergeServices(array $base, array $extra): array
    {
        $seen = [];
        foreach ($base as $item) {
            $seen[(string) ($item['id'] ?? '')] = true;
        }
        foreach ($extra as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $base[] = $item;
            $seen[$id] = true;
        }
        return $base;
    }

    public static function account(array $supplier): array
    {
        if (self::usesShru()) {
            $raw = ShruClient::accountInfo();
            $erro = ShruClient::errorMessage($raw);
            if ($erro) {
                throw new \RuntimeException($erro);
            }
            return ShruClient::parseAccount($raw);
        }

        $raw = DhruClient::call('accountinfo', [], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            throw new \RuntimeException($erro);
        }
        return DhruClient::parseAccount($raw);
    }

    /**
     * @param array<string, mixed> $service
     * @param array<string, string> $extra
     */
    public static function place(array $supplier, array $service, string $input, array $extra = []): array
    {
        if (self::usesShru()) {
            if (!empty($service['needs_fields'])) {
                throw new \RuntimeException('Este serviço pede campos extras. Fale pelo WhatsApp.');
            }
            $order = ['service_id' => (int) $service['id']];
            if (!empty($service['input_required'])) {
                if ($input === '') {
                    throw new \RuntimeException('Informe o IMEI/Serial.');
                }
                $order['input'] = $input;
            } elseif ($input !== '') {
                $order['input'] = $input;
            }
            if (isset($service['quantity']) && $service['quantity'] !== null) {
                $order['quantity'] = (int) $service['quantity'];
            }
            $raw = ShruClient::submitOrder($order);
            $erro = ShruClient::errorMessage($raw);
            if ($erro) {
                throw new \RuntimeException($erro);
            }
            return [
                'reference_id' => (string) ($raw['order_id'] ?? ''),
                'result_text' => '',
                'message' => 'Pedido enviado.',
                'status' => ShruClient::statusLabel((string) ($raw['status'] ?? 'queued')),
            ];
        }

        $params = ['ID' => (string) $service['id'], 'IMEI' => $input];
        $custom = [];
        foreach (is_array($service['custom_fields'] ?? null) ? $service['custom_fields'] : [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = trim((string) ($field['fieldname'] ?? ''));
            if ($name === '') {
                continue;
            }
            $value = $extra[$name] ?? $input;
            if ($value !== '') {
                $custom[$name] = $value;
                $params[$name] = $value;
            }
        }
        foreach ($extra as $name => $value) {
            if ($value !== '' && !isset($custom[$name])) {
                $custom[$name] = $value;
                $params[$name] = $value;
            }
        }
        if ($custom !== []) {
            $params['CUSTOMFIELD'] = base64_encode((string) json_encode($custom, JSON_UNESCAPED_UNICODE));
        }
        $raw = DhruClient::call('placeimeiorder', [
            'parameters' => DhruClient::parametersXml($params),
        ], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            throw new \RuntimeException($erro);
        }
        $block = DhruClient::successBlock($raw);
        return [
            'reference_id' => trim((string) ($block['REFERENCEID'] ?? $block['referenceid'] ?? '')),
            'result_text' => DhruClient::resultText($block),
            'message' => (string) ($block['MESSAGE'] ?? 'Pedido enviado.'),
            'status' => 'PENDING',
        ];
    }

    public static function status(array $supplier, string $reference): array
    {
        if (self::usesShru()) {
            $raw = ShruClient::checkStatus($reference);
            $erro = ShruClient::errorMessage($raw);
            if ($erro) {
                throw new \RuntimeException($erro);
            }
            return [
                'status' => ShruClient::statusLabel((string) ($raw['status'] ?? '')),
                'result_text' => trim((string) ($raw['reply'] ?? '')),
            ];
        }

        $raw = DhruClient::call('getimeiorder', [
            'parameters' => DhruClient::parametersXml(['ID' => $reference]),
        ], $supplier);
        $erro = DhruClient::errorMessage($raw);
        if ($erro) {
            throw new \RuntimeException($erro);
        }
        $block = DhruClient::successBlock($raw);
        $code = trim((string) ($block['STATUS'] ?? ''));
        $names = ['0' => 'Novo', '1' => 'Em processamento', '2' => 'Em processamento', '3' => 'Rejeitado', '4' => 'Concluído'];
        return [
            'status' => $names[$code] ?? ($code !== '' ? $code : 'PENDING'),
            'result_text' => DhruClient::resultText($block),
        ];
    }
}
