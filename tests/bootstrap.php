<?php

declare(strict_types=1);

define('ABSPATH', dirname(__DIR__) . '/');
define('GEOOPT_VERSION', '0.2.0');
define('GEOOPT_FILE', dirname(__DIR__) . '/geo-optimizer.php');
define('GEOOPT_DIR', dirname(__DIR__));
define('LOGGED_IN_KEY', 'test-logged-in-key-1234567890');
define('LOGGED_IN_SALT', 'test-logged-in-salt-0987654321');
define('OBJECT', 'OBJECT');

require_once GEOOPT_DIR . '/vendor/autoload.php';
require_once __DIR__ . '/wp-stubs.php';

/**
 * Mini runner CLI sans dépendance externe.
 */
final class TestRunner
{
    public static int $passed = 0;
    public static int $failed = 0;
    private static array $failures = [];

    public static function run(string $name, callable $fn): void
    {
        WpTestStore::reset();
        try {
            $fn();
            self::$passed++;
            echo "  [OK] {$name}\n";
        } catch (Throwable $e) {
            self::$failed++;
            self::$failures[] = "{$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})";
            echo "  [FAIL] {$name} -> {$e->getMessage()}\n";
        }
    }

    public static function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            $prefix = $msg !== '' ? "{$msg} — " : '';
            throw new RuntimeException($prefix . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public static function assertTrue(bool $condition, string $msg = 'Expected true'): void
    {
        if (!$condition) {
            throw new RuntimeException($msg);
        }
    }

    public static function assertFalse(bool $condition, string $msg = 'Expected false'): void
    {
        if ($condition) {
            throw new RuntimeException($msg);
        }
    }

    public static function assertContains(string $needle, string $haystack, string $msg = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            $prefix = $msg !== '' ? "{$msg} — " : '';
            throw new RuntimeException($prefix . "Expected string to contain '{$needle}' in:\n{$haystack}");
        }
    }

    public static function assertNotContains(string $needle, string $haystack, string $msg = ''): void
    {
        if (str_contains($haystack, $needle)) {
            $prefix = $msg !== '' ? "{$msg} — " : '';
            throw new RuntimeException($prefix . "Expected string NOT to contain '{$needle}' in:\n{$haystack}");
        }
    }

    public static function summary(): int
    {
        $total = self::$passed + self::$failed;
        echo "\nRésultat : " . self::$passed . "/{$total} tests réussis";
        if (self::$failed > 0) {
            echo " (" . self::$failed . " échec(s)):\n";
            foreach (self::$failures as $failure) {
                echo " - {$failure}\n";
            }
            return 1;
        }
        echo ".\n";
        return 0;
    }
}
