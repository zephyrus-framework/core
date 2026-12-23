<?php

declare(strict_types=1);

/**
 * Zone map read by tests/Tools/ChangeSelector.php: which tests a changed path selects.
 * Globs: `*` stays inside a directory, `**` crosses directories.
 */

$area = static fn (string $name, array $integration = []): array => [
    'sources' => ["src/Zephyrus/$name/**"],
    'tests' => ["tests/Unit/$name/**", ...$integration],
];

return [
    'zones' => [
        'console' => [
            'sources' => ['src/Zephyrus/Console/**', 'bin/zephyrus'],
            'tests' => ['tests/Unit/Console/**', 'tests/Integration/ZephyrusBinaryTest.php'],
        ],
        'container' => $area('Container'),
        'controller' => $area('Controller'),
        'core-config' => [
            'sources' => ['src/Zephyrus/Core/Config/**'],
            'tests' => ['tests/Unit/Core/Config/**'],
        ],
        'core-cache' => [
            'sources' => ['src/Zephyrus/Core/Cache/**'],
            'tests' => ['tests/Unit/Core/Cache/**'],
        ],
        'core' => [
            'sources' => ['src/Zephyrus/Core/*.php', 'src/Zephyrus/Core/Bootstrap/**'],
            'tests' => [
                'tests/Unit/Core/*Test.php',
                'tests/Integration/ApplicationBootstrapLocalizationTest.php',
                'tests/Integration/BootstrapExampleTest.php',
                'tests/Integration/Core/**',
                'tests/Integration/FormatterGroupingWiringTest.php',
                'tests/Integration/HttpKernel*Test.php',
                'tests/Integration/Http/RequestPostMaxSizeTest.php',
            ],
        ],
        'data' => $area('Data', [
            'tests/Integration/Database*PostgresTest.php',
            'tests/Integration/DatabasePostgres*Test.php',
            'tests/Integration/DatabaseSessionHandler*Test.php',
            'tests/Integration/SessionIdleTimeoutTest.php',
        ]),
        'event' => $area('Event'),
        'exceptions' => $area('Exceptions'),
        'filesystem' => $area('FileSystem'),
        'formatting' => $area('Formatting'),
        'http' => $area('Http', [
            'tests/Integration/Http/**',
            'tests/Integration/RequestHostAllowlistTest.php',
            'tests/Integration/RequestPathCanonicalizationTest.php',
            'tests/Integration/RequestRouteIdentityTest.php',
        ]),
        'localization' => $area('Localization'),
        'mailer' => $area('Mailer'),
        'rendering' => $area('Rendering'),
        'routing' => $area('Routing', [
            'tests/Integration/ApplicationBuilderRouteNamesTest.php',
            'tests/Integration/RequestRouteIdentityTest.php',
            'tests/Integration/RoutingSecurityAuditTest.php',
        ]),
        'security' => $area('Security', [
            'tests/Integration/RequestHostAllowlistTest.php',
            'tests/Integration/RoutingSecurityAuditTest.php',
            'tests/Integration/SecurityConfigurationWiringTest.php',
        ]),
        'session' => $area('Session', [
            'tests/Integration/DatabaseSessionHandler*Test.php',
            'tests/Integration/SessionIdleTimeoutTest.php',
            'tests/Integration/SessionManagerRealSessionTest.php',
        ]),
        'upload' => $area('Upload'),
        'validation' => $area('Validation'),
        'infection' => [
            'sources' => ['infection.json5'],
            'tests' => ['tests/Unit/InfectionIgnoreLinesTest.php'],
        ],
        'tools' => [
            'sources' => [],
            'tests' => ['tests/Unit/Tools/**'],
        ],
        'functions' => [
            'sources' => ['src/Zephyrus/functions.php'],
            'tests' => [
                'tests/Unit/FunctionsTest.php',
                'tests/Unit/EscapeHelperTest.php',
                'tests/Unit/FormatHelperAllowlistTest.php',
                'tests/Unit/EnvHelperHardeningTest.php',
            ],
        ],
    ],

    'guards' => [
        'tests/Unit/NoDiscardCopyingMethodsTest.php' => ['src/**'],
        'tests/Unit/InfectionIgnoreLinesTest.php' => ['src/**'],
    ],

    'untested' => [
        '*.md',
        'LICENSE',
        '.gitignore',
        'codecov.yml',
        '.github/assets/**',
        '.github/dependabot.yml',
    ],

    'full' => [
        'composer.json',
        'composer.lock',
        'phpunit.xml',
        'phpstan.neon.dist',
        'phpstan-baseline.neon',
        '.github/workflows/**',
        '.github/scripts/**',
        'tests/Support/**',
        'tests/Fixtures/**',
        'tests/zones.php',
        'tests/Tools/**',
        'public/**',
        'resources/**',
    ],
];
