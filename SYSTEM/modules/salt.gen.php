<?php

declare(strict_types=1);

if(!defined('SECURE_ACCESS')) { die('Direct access not permitted'); }

require_once __DIR__ . '/file-state.php';

function readSiteSalt(string $path): string|int {
    $mySalt = 0;
    // Читаем с диска даже при включённом файловом OPcache.
    @require 'php://filter/read=/resource=' . $path;
    return $mySalt;
}

function loadSiteSalt(): string|int {
    $path = dirname(__DIR__) . '/salt.php';
    $salt = readSiteSalt($path);
    if($salt !== 0) {
        return $salt;
    }

    $lock = lockStateFile(dirname(__DIR__, 2) . '/DATABASE/lock/salt.lock', LOCK_EX);
    if($lock === false) {
        throw new RuntimeException('Не удалось заблокировать инициализацию соли.');
    }

    try {
        $salt = readSiteSalt($path);
        if($salt !== 0) {
            return $salt;
        }

        $contents = @file_get_contents($path);
        $salt = bin2hex(random_bytes(64));
        if($contents === false || !replaceFileContents($path, $contents . "\n\$mySalt = \"$salt\";\n")) {
            throw new RuntimeException('Не удалось сохранить соль.');
        }
        return $salt;
    } finally {
        fclose($lock);
    }
}

try {
    $mySalt = loadSiteSalt();
} catch(Throwable $error) {
    error_log('Froggy-BLC: ' . $error->getMessage());
    http_response_code(503);
    exit('Site salt unavailable');
}
