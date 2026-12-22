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
