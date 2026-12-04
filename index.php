<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/gitwebhook.php';

// Prefer a config file outside the web root, fall back to configs/config.json
$configFile = is_file(__DIR__ . '/../env/gitwebhook_config.json') ? __DIR__ . '/../env/gitwebhook_config.json' : __DIR__ . '/configs/config.json';

$options = [
    'logDir'          => __DIR__ . '/logs',
    'tmpDir'          => __DIR__ . '/tmp',
    'lockMaxAttempts' => 10,  // failed requests from one IP ...
    'lockWindow'      => 900, // ... within this many seconds lock that IP for the same duration
];

try {
    if (!is_file($configFile) || !is_readable($configFile)) {
        throw new RuntimeException("Config file {$configFile} does not exist or is not readable");
    }

    try {
        $config = json_decode((string) file_get_contents($configFile), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        throw new RuntimeException("Config file {$configFile} is not valid JSON: " . $e->getMessage());
    }

    if (!is_array($config) || $config === []) {
        throw new RuntimeException("Config file {$configFile} contains no projects");
    }

    Gitwebhook::fromGlobals($config, $options)->run();
} catch (Throwable $e) {
    // Details only go to the logs, the caller gets a generic 500
    Gitwebhook::logFatal($options['logDir'], $e->getMessage() . ' (' . $e->getFile() . ':' . $e->getLine() . ')');

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo "Internal error\n";
}
