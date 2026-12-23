<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class CatalogOrders
{
    public const ORDER_IMEI = 'imei_order';
    public const ORDER_REQUEST = 'request_order';
    public const ORDER_REMOTE = 'remote_order';
    public const ORDER_RENTAL = 'rental_order';

    public const ORDER_LABELS = [
        self::ORDER_IMEI => 'Ordem IMEI',
        self::ORDER_REQUEST => 'Ordem Pedido',
        self::ORDER_REMOTE => 'Ordem Remoto',
        self::ORDER_RENTAL => 'Ordem Aluguel de Ferramentas',
    ];

    /** @return list<string> */
    public static function sequence(): array
    {
        return [self::ORDER_IMEI, self::ORDER_REQUEST, self::ORDER_REMOTE, self::ORDER_RENTAL];
    }

    /** @param array<string, mixed> $service */
    public static function classify(array $service): string
    {
        $text = strtolower(trim(implode(' ', [
            (string) ($service['group'] ?? ''),
            (string) ($service['category'] ?? ''),
            (string) ($service['type'] ?? ''),
            (string) ($service['name'] ?? ''),
            (string) ($service['service_name'] ?? ''),
        ])));

        if (preg_match('/\b(rental|rent|aluguel|license|licen[cç]a|activation|ativa[cç][aã]o|unlocktool|dft|tsm|amt|chimera|octopus)\b/iu', $text)) {
            return self::ORDER_RENTAL;
        }
        if (preg_match('/\b(remote|remoto|usb\s*redirector|teamviewer|anydesk|server|credits?|cr[eé]dito)\b/iu', $text)) {
            return self::ORDER_REMOTE;
        }
        if (preg_match('/\b(imei|fmi|carrier|network|simlock|mdm|payjoy|mi\s*account|frp)\b/iu', $text)) {
            return self::ORDER_IMEI;
        }
        return self::ORDER_REQUEST;
    }

    /**
     * @param array<string, mixed> $service
     * @return array{kind:string,input:string,input_label:string,action_label:string,needs_input:bool}
     */
    public static function fulfillment(array $service): array
    {
        $name = strtolower((string) ($service['name'] ?? ''));
        $group = strtolower((string) ($service['group'] ?? ''));
        $text = trim($name . ' ' . $group);
        $custom = is_array($service['custom_fields'] ?? null) ? $service['custom_fields'] : [];
        $emailField = self::customHas($custom, ['email', 'e-mail', 'mail']);
        $userField = self::customHas($custom, ['username', 'user', 'usuario', 'usuário', 'login']);

        $isCheck = (bool) preg_match('/\b(check|gsx|warranty|sold by|case history)\b/iu', $text);
        $isRental = !$isCheck && (bool) preg_match('/\b(rent|rental|aluguel)\b/iu', $name . ' ' . $group);
        $isCredits = !$isRental && (bool) preg_match('/\b(credits?|cr[eé]ditos?)\b/iu', $name);
        $isActivation = !$isCheck && !$isRental && !$isCredits && (
            $emailField
            || (bool) preg_match('/(activation|ativa[cç][aã]o|license|licen[cç]a|\bplan\b|\b\d+\s*(year|years|month|months|ano|anos)|1year|3months|6months|12\s*months)/iu', $name)
        );

        if ($isRental) {
            return [
                'kind' => 'rental',
                'input' => 'none',
                'input_label' => '',
                'action_label' => 'Alugar ativação',
                'needs_input' => false,
            ];
        }
        if ($isActivation || $isCredits || $emailField || $userField) {
            return [
                'kind' => $isCredits ? 'credits' : 'activation',
                'input' => 'email',
                'input_label' => 'E-mail cadastrado',
                'action_label' => $isCredits ? 'Enviar créditos' : 'Enviar ativação',
                'needs_input' => true,
            ];
        }

        return [
            'kind' => 'imei',
            'input' => 'imei',
            'input_label' => 'IMEI / Serial',
            'action_label' => 'Enviar Pedido',
            'needs_input' => true,
        ];
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param list<string> $needles
     */
    public static function customHas(array $fields, array $needles): bool
    {
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = strtolower(trim((string) ($field['fieldname'] ?? $field['name'] ?? '')));
            foreach ($needles as $needle) {
                if ($name !== '' && str_contains($name, $needle)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param list<array<string, mixed>> $services
     * @return list<array<string, mixed>>
     */
    public static function tag(array $services): array
    {
        $rank = array_flip(self::sequence());
        foreach ($services as &$service) {
            $order = self::classify($service);
            $service['order_type'] = $order;
            $service['order_label'] = self::ORDER_LABELS[$order];
            $fulfillment = self::fulfillment($service);
            $service['fulfillment'] = $fulfillment['kind'];
            $service['input_kind'] = $fulfillment['input'];
            $service['input_label'] = $fulfillment['input_label'];
            $service['action_label'] = $fulfillment['action_label'];
            $service['needs_input'] = $fulfillment['needs_input'];
            $service = PricingService::applyFixedSellToService($service);
        }
        unset($service);

        usort($services, static function (array $a, array $b) use ($rank): int {
            $left = $rank[$a['order_type'] ?? ''] ?? 99;
            $right = $rank[$b['order_type'] ?? ''] ?? 99;
            return [$left, (string) ($a['group'] ?? ''), (string) ($a['name'] ?? '')]
                <=> [$right, (string) ($b['group'] ?? ''), (string) ($b['name'] ?? '')];
        });

        return $services;
    }
}
