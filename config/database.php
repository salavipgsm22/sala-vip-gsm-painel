<?php

declare(strict_types=1);

$sqlitePath = getenv('SQLITE_PATH');
if (!is_string($sqlitePath) || trim($sqlitePath) === '') {
    $sqlitePath = __DIR__ . '/../storage/sala_vip_gsm.sqlite';
}

return [
    'sqlite_path' => $sqlitePath,
];
