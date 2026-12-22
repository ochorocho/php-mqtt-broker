<?php

declare(strict_types=1);

namespace PhpMqtt\Broker\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The binaries as Composer installs them in another project: in vendor/ochorocho/php-mqtt-broker/bin/, with the
 * project's autoloader two folders up, and called through Composer's proxy in vendor/bin/ or directly.
 */
final class InstalledAsPackageTest extends TestCase
{
    private string $project;

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/mqtt-package-test-' . bin2hex(random_bytes(4));
        mkdir($this->project . '/vendor/ochorocho/php-mqtt-broker/bin', 0700, true);
        mkdir($this->project . '/vendor/bin', 0700);
        // The project's autoloader; this checkout's stands in for it.
        file_put_contents($this->project . '/vendor/autoload.php', sprintf("<?php\nreturn require %s;\n", var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true)));
        foreach (['mqtt-broker', 'mqtt-passwd'] as $binary) {
            copy(dirname(__DIR__, 3) . '/bin/' . $binary, $this->project . '/vendor/ochorocho/php-mqtt-broker/bin/' . $binary);
            // What Composer writes into vendor/bin/ for a PHP binary, shortened.
            file_put_contents($this->project . '/vendor/bin/' . $binary, sprintf(
                "<?php\n\$GLOBALS['_composer_bin_dir'] = __DIR__;\n\$GLOBALS['_composer_autoload_path'] = __DIR__ . '/..'.'/autoload.php';\n"
                . "include __DIR__ . '/..'.'/ochorocho/php-mqtt-broker/bin/%s';\n",
                $binary,
            ));
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->project, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->project);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function ways(): array
    {
        return [
            'through vendor/bin' => ['vendor/bin/mqtt-passwd'],
            'directly' => ['vendor/ochorocho/php-mqtt-broker/bin/mqtt-passwd'],
        ];
    }

    #[DataProvider('ways')]
    public function testMqttPasswdFindsTheProjectsAutoloader(string $script): void
    {
        $file = $this->project . '/passwd';
        [$exit, $output] = $this->execute($script, ['-b', '--cost=4', $file, 'alice', 'secret']);

        self::assertSame(0, $exit, $output);
        self::assertStringStartsWith('alice:$2y$04$', (string) file_get_contents($file));
    }

    #[DataProvider('ways')]
    public function testTheBrokerFindsTheProjectsAutoloader(string $script): void
    {
        // Refuses to start without authentication: it got that far, so its classes were found.
        [$exit, $output] = $this->execute(str_replace('mqtt-passwd', 'mqtt-broker', $script), []);

        self::assertSame(1, $exit, $output);
        self::assertStringNotContainsString('autoload', $output);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function execute(string $script, array $arguments): array
    {
        $command = array_merge([PHP_BINARY, $this->project . '/' . $script], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }
}
