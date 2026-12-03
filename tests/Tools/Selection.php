<?php

declare(strict_types=1);

namespace Zephyrus\Tests\Tools;

final readonly class Selection
{
    public const string ZONES = 'zones';
    public const string FULL = 'full';
    public const string NONE = 'none';

    /**
     * @param list<string> $files selected test files, relative to the root, sorted
     * @param list<string> $zones names of the zones the change touched
     * @param array<string, string> $reasons changed path => why it selected what it did
     */
    public function __construct(
        public string $mode,
        public array $files,
        public array $zones,
        public array $reasons,
    ) {
    }
}
