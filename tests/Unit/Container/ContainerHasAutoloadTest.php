<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Unit\Container;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Zephyrus\Container\Container;

final class ContainerHasAutoloadTest extends TestCase
{
    private Container $container;

    /** @var list<string> */
    private array $probed = [];

    protected function setUp(): void
    {
        $this->container = new Container();
        $this->probed = [];

        spl_autoload_register($this->recordProbe(...), prepend: true);
    }

    protected function tearDown(): void
    {
        spl_autoload_unregister($this->recordProbe(...));
    }

    public function recordProbe(string $class): void
    {
        $this->probed[] = $class;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function nonClassIdentifiers(): array
    {
        return [
            'a traversal attempt' => ['../../etc/passwd'],
            'a dotted service key' => ['app.name'],
            'a path' => ['/var/www/html/index.php'],
            'a url' => ['https://example.test/x'],
            'a doubled separator' => ['Foo\\\\Bar'],
            'a leading digit' => ['9Bad'],
            'an empty string' => [''],
            'a space' => ['Foo Bar'],
            'a NUL byte' => ["Foo\0Bar"],
        ];
    }

    #[DataProvider('nonClassIdentifiers')]
    public function testAnIdentifierThatCannotNameAClassNeverReachesTheAutoloader(string $id): void
    {
        $found = $this->container->has($id);
        // Snapshot first: PHPUnit's constraint classes autoload on the first assertion.
        $probed = $this->probed;

        self::assertFalse($found);
        self::assertNotContains($id, $probed, 'The autoloader must not be asked about ' . var_export($id, true));
    }

    public function testTheTwoIdentifiersThatPreviouslyGotThroughAreStopped(): void
    {
        foreach (['Foo\\\\Bar', '9Bad'] as $id) {
            $found = $this->container->has($id);
            $probed = $this->probed;

            self::assertFalse($found);
            self::assertNotContains($id, $probed, $id . ' must not reach the autoloader');
        }
    }

    public function testAnExplicitBindingIsAnsweredWithoutTouchingTheAutoloader(): void
    {
        $this->container->instance('app.name', 'Zephyrus');

        $found = $this->container->has('app.name');
        $probed = $this->probed;

        self::assertTrue($found);
        self::assertSame([], $probed);
    }

    public function testAnAlreadyLoadedClassIsAnsweredWithoutTouchingTheAutoloader(): void
    {
        $found = $this->container->has(Container::class);
        $probed = $this->probed;

        self::assertTrue($found);
        self::assertSame([], $probed);
    }

    public function testAWellFormedClassNameIsStillResolvedThroughTheAutoloader(): void
    {
        $found = $this->container->has('Zephyrus\\NoSuchClass');
        $probed = $this->probed;

        self::assertFalse($found);
        self::assertContains('Zephyrus\\NoSuchClass', $probed);
    }

    public function testAnAutoWireableClassIsStillDiscovered(): void
    {
        self::assertTrue($this->container->has(\Zephyrus\Event\EventDispatcher::class));
    }
}
