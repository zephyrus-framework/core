<?php

declare(strict_types=1);

use Tracy\Debugger;
use Zephyrus\Core\DebugIntegration;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

DebugIntegration::initialize(debug: true, logDirectory: (string) getenv('REPORT_DIRECTORY'), sessionName: 'PHPSESSID');
Debugger::log(new RuntimeException('Report under test'), Debugger::EXCEPTION);
echo 'logged';
