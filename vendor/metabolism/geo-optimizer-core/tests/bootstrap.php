<?php

declare(strict_types=1);

$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'GeoOptimizer\\Core\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file     = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

final class CoreTestRunner
{
    public static int $passed = 0;
    public static int $failed = 0;
    /** @var string[] */
    private static array $failures = [];

    public static function run(string $name, callable $fn): void
    {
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
        echo "\nRésultat Core : " . self::$passed . "/{$total} tests réussis";
        if (self::$failed > 0) {
            echo ' (' . self::$failed . " échec(s)):\n";
            foreach (self::$failures as $failure) {
                echo " - {$failure}\n";
            }
            return 1;
        }
        echo ".\n";
        return 0;
    }
}
