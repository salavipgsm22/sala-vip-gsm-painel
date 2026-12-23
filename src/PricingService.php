<?php

declare(strict_types=1);

namespace SalaVipGsm;

final class PricingService
{
    private const CACHE_TTL = 21600;
    private const FX_URL = 'https://economia.awesomeapi.com.br/json/last/USD-BRL';

    public static function marginPct(): float
    {
        return 35.0;
    }

    public static function marginForCost(float $costUsd): float
    {
        return $costUsd < 5.0 ? 50.0 : 35.0;
    }

    public static function fallbackRate(): float
    {
        $rate = (float) Env::get('USD_BRL_RATE', '5.80');
        return $rate > 0 ? $rate : 5.80;
    }

    public static function getUsdBrlRate(): array
    {
        $cacheFile = dirname(__DIR__) . '/storage/fx_cache.json';
        $cache = self::readCache($cacheFile);
        $now = time();
        if ($cache && ($now - (int) $cache['fetched_at']) < self::CACHE_TTL) {
            return [
                'rate' => (float) $cache['rate'],
                'source' => 'cache',
                'updated_at' => (string) $cache['updated_at'],
            ];
        }

        try {
            $raw = self::httpGet(self::FX_URL, 5);
            $data = json_decode($raw, true);
            $block = is_array($data) ? ($data['USDBRL'] ?? null) : null;
            $rate = is_array($block) ? (float) str_replace(',', '.', (string) ($block['bid'] ?? '0')) : 0.0;
            if ($rate <= 0) {
                throw new \RuntimeException('cotacao invalida');
            }
            $updatedAt = is_array($block) ? (string) ($block['create_date'] ?? gmdate('c')) : gmdate('c');
            self::writeCache($cacheFile, $rate, $updatedAt, $now);
            return ['rate' => $rate, 'source' => 'live', 'updated_at' => $updatedAt];
        } catch (\Throwable) {
            if ($cache) {
                return [
                    'rate' => (float) $cache['rate'],
                    'source' => 'cache',
                    'updated_at' => (string) $cache['updated_at'],
                ];
            }
            return [
                'rate' => self::fallbackRate(),
                'source' => 'fallback',
                'updated_at' => gmdate('c'),
            ];
        }
    }

    public static function calcServicePricing(float $costUsd, float $marginPct, float $fxRate): array
    {
        $marginPct = self::marginForCost($costUsd);
        $sellUsd = round($costUsd * (1 + $marginPct / 100.0), 4);
        return [
            'cost_usd' => $costUsd,
            'sell_usd' => $sellUsd,
            'fx_rate' => $fxRate,
            'sell_brl' => round($sellUsd * $fxRate, 2),
            'cost_brl' => round($costUsd * $fxRate, 2),
            'margin_pct' => $marginPct,
        ];
    }

    /** @param array<string, mixed> $service */
    public static function fixedSellBrl(array $service): ?float
    {
        $name = strtolower((string) ($service['name'] ?? ''));
        $text = strtolower(trim($name . ' ' . (string) ($service['group'] ?? '')));
        $isUnlockTool = (bool) preg_match('/\bunlock\s*tool\b|\bunlocktool\b/u', $text);
        if (preg_match('/\b(rent|rental|aluguel)\b/u', $text)) {
            if ($isUnlockTool) {
                return 9.00;
            }
            if (preg_match('/\btsm\b/u', $text)) {
                return 11.00;
            }
            if (preg_match('/android\s*multi|android\s*multitool|\bamt\b/u', $text)) {
                return 6.00;
            }
            return null;
        }
        if ($isUnlockTool && preg_match('/\b12\s*months?\b|\b1\s*years?\b|\b1year\b|\b12\s*meses\b|\b1\s*ano\b/u', $name)) {
            return 230.00;
        }
        return null;
    }

    /**
     * @param array<string, mixed> $service
     * @param array<string, mixed> $price
     * @return array<string, mixed>
     */
    public static function applyFixedSell(array $service, array $price): array
    {
        $fixed = self::fixedSellBrl($service);
        if ($fixed === null) {
            return $price;
        }
        $fx = (float) ($price['fx_rate'] ?? 0);
        $costUsd = (float) ($price['cost_usd'] ?? 0);
        $price['sell_brl'] = $fixed;
        if ($fx > 0) {
            $price['sell_usd'] = round($fixed / $fx, 4);
        }
        if ($costUsd > 0 && isset($price['sell_usd'])) {
            $price['margin_pct'] = round((((float) $price['sell_usd'] / $costUsd) - 1) * 100, 2);
        }
        return $price;
    }

    /**
     * @param array<string, mixed> $service
     * @return array<string, mixed>
     */
    public static function applyFixedSellToService(array $service): array
    {
        $price = self::applyFixedSell($service, [
            'cost_usd' => (float) ($service['cost_usd'] ?? 0),
            'sell_usd' => (float) ($service['sell_usd'] ?? $service['price_usd'] ?? 0),
            'fx_rate' => (float) ($service['fx_rate'] ?? 0),
            'sell_brl' => (float) ($service['sell_brl'] ?? $service['price_brl'] ?? 0),
            'margin_pct' => (float) ($service['margin_pct'] ?? 0),
        ]);
        $service['sell_brl'] = $price['sell_brl'];
        $service['price_brl'] = $price['sell_brl'];
        $service['sell_usd'] = $price['sell_usd'];
        $service['price_usd'] = $price['sell_usd'];
        $service['margin_pct'] = $price['margin_pct'];
        return $service;
    }

    public static function brlToUsd(float $amountBrl, ?float $fxRate = null): float
    {
        $rate = $fxRate ?? (float) self::getUsdBrlRate()['rate'];
        if ($rate <= 0) {
            $rate = self::fallbackRate();
        }
        return round($amountBrl / $rate, 2);
    }

    private static function readCache(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || (float) ($data['rate'] ?? 0) <= 0) {
            return null;
        }
        return $data;
    }

    private static function writeCache(string $path, float $rate, string $updatedAt, int $fetchedAt): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($path, json_encode([
            'rate' => $rate,
            'updated_at' => $updatedAt,
            'fetched_at' => $fetchedAt,
        ], JSON_UNESCAPED_UNICODE));
    }

    private static function httpGet(string $url, int $timeout): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'SalaVipGSM-Composer/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (!is_string($body) || $code >= 400) {
            throw new \RuntimeException('falha cambio');
        }
        return $body;
    }
}
