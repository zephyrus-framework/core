<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Integration\Core;

use PHPUnit\Framework\TestCase;

/**
 * Logs an exception during a request to PHP's built-in server, where Tracy sees the request's headers and URL.
 */
final class ErrorReportMaskingTest extends TestCase
{
    private string $directory;

    /** @var ?resource */
    private $server = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/zephyrus-report-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0o700));
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testTheErrorReportsHideTheSecretsOfTheRequest(): void
    {
        $secrets = [
            'authorization' => bin2hex(random_bytes(16)),
            'session cookie' => bin2hex(random_bytes(16)),
            'API key' => bin2hex(random_bytes(16)),
            'query token' => bin2hex(random_bytes(16)),
            'nested query password' => bin2hex(random_bytes(16)),
            'referrer token' => bin2hex(random_bytes(16)),
        ];
        $ordinary = bin2hex(random_bytes(16));
        $ordinaryParameter = bin2hex(random_bytes(16));
        $target = '/?token=' . $secrets['query token'] . '&user%5Bpassword%5D=' . $secrets['nested query password']
            . '&page=' . $ordinaryParameter;

        $response = $this->get($target, [
            'Authorization: Bearer ' . $secrets['authorization'],
            'Cookie: PHPSESSID=' . $secrets['session cookie'],
            'X-API-Key: ' . $secrets['API key'],
            'Referer: https://app.example.test/reset?token=' . $secrets['referrer token'],
            'X-Info: ' . $ordinary,
        ]);

        $leaked = [];
        foreach (['md', 'html'] as $format) {
            $reports = glob($this->directory . '/exception--*.' . $format) ?: [];
            self::assertCount(1, $reports, $response);
            $report = (string) file_get_contents($reports[0]);
            self::assertStringContainsString($ordinary, $report, $format);
            self::assertStringContainsString($ordinaryParameter, $report, $format);
            foreach ($secrets as $name => $secret) {
                if (str_contains($report, $secret)) {
                    $leaked[] = $format . ': ' . $name;
                }
            }
        }
        self::assertSame([], $leaked);
    }

    /**
     * @param list<string> $headers
     */
    private function get(string $target, array $headers): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $server = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-S', $address, __DIR__ . '/Fixtures/report_router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            env_vars: ['REPORT_DIRECTORY' => $this->directory] + getenv(),
        );
        self::assertIsResource($server);
        $this->server = $server;
        // The server announces itself on stderr once it listens.
        do {
            $line = fgets($pipes[2]);
        } while ($line !== false && !str_contains($line, 'Development Server'));
        self::assertNotFalse($line, 'The built-in server did not start.');

        $context = stream_context_create(['http' => ['header' => $headers, 'ignore_errors' => true, 'timeout' => 10]]);

        return (string) file_get_contents('http://' . $address . $target, context: $context);
    }
}
