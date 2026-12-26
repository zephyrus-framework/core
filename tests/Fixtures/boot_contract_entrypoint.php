<?php

declare(strict_types=1);

/** Run as a subprocess by EnvironmentContractTest: prints BOOTED and MODE, or is refused at boot. */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Zephyrus\Core\Config\EnvironmentContract;

$contract = EnvironmentContract::create();

if (getenv('CONTRACT_EMPTY') !== '1') {
    $contract = $contract
        ->requireOneOf('APP_ENV', ['dev', 'staging', 'production'])
        ->requireOneOf('MODE', ['WEB', 'API'], canonicalise: true)
        ->requireBase64Bytes('ENCRYPTION_KEY', 32);
}

$contract->enforce();

echo 'BOOTED MODE=' . (string) getenv('MODE') . PHP_EOL;
