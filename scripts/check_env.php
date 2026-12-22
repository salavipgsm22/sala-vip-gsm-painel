<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Env.php';

SalaVipGsm\Env::load($root);

$checks = [
    'DHRU_API_KEY',
    'SHRU_KEY_ID',
    'SHRU_SECRET',
    'PIX_KEY',
    'PIX_RECEIVER_NAME',
    'ADMIN_PASS',
    'BINANCE_PAY_ID',
];

foreach ($checks as $key) {
    $present = SalaVipGsm\Env::get($key) !== '';
    echo $key . ': ' . ($present ? 'OK' : 'FALTA') . PHP_EOL;
}
