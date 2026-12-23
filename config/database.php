<?php

declare(strict_types=1);

$databaseUrl = getenv('DATABASE_URL');
if (!is_string($databaseUrl) || trim($databaseUrl) === '') {
    $databaseUrl = $_ENV['DATABASE_URL'] ?? '';
}
if (!is_string($databaseUrl)) {
    $databaseUrl = '';
}
$databaseUrl = trim($databaseUrl);

$sqlitePath = getenv('SQLITE_PATH');
if (!is_string($sqlitePath) || trim($sqlitePath) === '') {
    $sqlitePath = __DIR__ . '/../storage/sala_vip_gsm.sqlite';
}

return [
    'database_url' => $databaseUrl,
    'sqlite_path' => $sqlitePath,
];
