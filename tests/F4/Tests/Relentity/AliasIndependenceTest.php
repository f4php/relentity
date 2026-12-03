<?php

declare(strict_types=1);

namespace F4\Tests\Relentity;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionClassConstant;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use F4\Relentity\Relation\{Source, Target};

/**
 * The internal names of relations are private, so a release may change them. This proves that the suite,
 * which follows the README, does not depend on them: it runs the whole suite again against a copy of src/
 * whose internal names are different.
 */
final class AliasIndependenceTest extends TestCase
{
    private const string COPY_VARIABLE = 'RELENTITY_SOURCE_COPY';

    private static function root(): string
    {
        return dirname(__DIR__, 4);
    }

    #[Group('alias-independence')]
    public function testTheSuitePassesWithOtherInternalNames(): void
    {
        $copy = realpath(sys_get_temp_dir()) . '/relentity-aliases-' . bin2hex(random_bytes(6));
        try {
            $renamed = self::copySourceWithOtherInternalNames(self::root() . '/src/F4/Relentity', $copy);
            $this->assertCount(3, $renamed, 'every internal name is renamed');

            $command = [
                PHP_BINARY,
                self::root() . '/vendor/bin/phpunit',
                '--bootstrap', __DIR__ . '/AliasIndependence/bootstrap.php',
                '--exclude-group', 'alias-independence',
                '--exclude-group', 'reserved-names', // the README documents the actual values
                '--fail-on-deprecation',
                '--fail-on-warning',
                self::root() . '/tests',
            ];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::root(), [...getenv(), self::COPY_VARIABLE => $copy]);
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);

            $this->assertSame(0, $exitCode, $output);
            $this->assertMatchesRegularExpression('/^OK \(\d+ tests/m', $output);
        } finally {
            self::remove($copy);
        }
    }

    /**
     * Runs in both suites: the classes come from src/ normally, and from the copy with other names in the second run
     */
    public function testInternalNamesComeFromTheLoadedSource(): void
    {
        $copy = getenv(self::COPY_VARIABLE);
        $file = (string) new ReflectionClass(Source::class)->getFileName();
        $names = [
            new ReflectionClassConstant(Source::class, 'ALIAS')->getValue(),
            new ReflectionClassConstant(Target::class, 'ALIAS')->getValue(),
            new ReflectionClassConstant(Target::class, 'ROWS')->getValue(),
        ];
        if ($copy === false) {
            $this->assertStringStartsWith(self::root() . '/src/', $file);
            $this->assertSame([], array_filter($names, static fn(string $name): bool => str_starts_with($name, 'renamed_')));
        } else {
            $this->assertStringStartsWith($copy . '/', $file);
            $this->assertSame($names, array_filter($names, static fn(string $name): bool => str_starts_with($name, 'renamed_')));
        }
    }

    /**
     * @return list<string> the renamed constants
     */
    private static function copySourceWithOtherInternalNames(string $source, string $copy): array
    {
        $renamed = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $target = $copy . substr($file->getPathname(), strlen($source));
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), recursive: true);
            }
            $contents = file_get_contents($file->getPathname());
            if (in_array($file->getFilename(), ['Source.php', 'Target.php'], strict: true)) {
                $contents = preg_replace_callback(
                    "/private const string (ALIAS|ROWS) = '([^']+)'/",
                    static function (array $match) use ($file, &$renamed): string {
                        $renamed[] = $file->getFilename() . '::' . $match[1];
                        return sprintf("private const string %s = 'renamed_%s'", $match[1], strtolower($match[1] . '_' . $file->getBasename('.php')));
                    },
                    $contents,
                );
            }
            file_put_contents($target, $contents);
        }
        return $renamed;
    }

    private static function remove(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
