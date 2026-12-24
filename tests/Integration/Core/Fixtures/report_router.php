<?php

declare(strict_types=1);

use Tracy\Debugger;
use Zephyrus\Core\DebugIntegration;
use Zephyrus\Http\Request;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

DebugIntegration::initialize(debug: true, logDirectory: (string) getenv('REPORT_DIRECTORY'), sessionName: 'PHPSESSID');

// The report shows the request's URL only while the Request is an argument on the stack.
function failWith(Request $request): never
{
    throw new RuntimeException('Report under test');
}

try {
    failWith(Request::fromGlobals());
} catch (RuntimeException $exception) {
    Debugger::log($exception, Debugger::EXCEPTION);
}
echo 'logged';
