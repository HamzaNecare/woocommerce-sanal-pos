<?php

declare(strict_types=1);

use MockBank\Bank;
use MockBank\Config;
use MockBank\Request;
use MockBank\Response;
use MockBank\Store;

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MockBank\\')) {
        require __DIR__ . '/../src/' . substr($class, strlen('MockBank\\')) . '.php';
    }
});

ini_set('display_errors', '0');

try {
    $config = Config::fromEnvironment();
    (new Bank($config, new Store($config->database)))->handle(Request::fromGlobals())->send();
} catch (Throwable $e) {
    error_log((string) $e);
    Response::error(500, 'internal_error')->send();
}
