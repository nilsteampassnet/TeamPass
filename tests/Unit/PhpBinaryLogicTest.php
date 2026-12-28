<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/php_binary_logic.php';

/**
 * The path of PHP set by an administrator ends in command lines and in the crontab.
 */
class PhpBinaryLogicTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/tp-php-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/bin', 0700, true);
        mkdir($this->base . '/files', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['bin', 'files'] as $folder) {
            array_map('unlink', glob($this->base . '/' . $folder . '/*') ?: []);
            rmdir($this->base . '/' . $folder);
        }
        rmdir($this->base);
    }

    private function program(string $name, int $mode = 0700): string
    {
        $path = $this->base . '/' . $name;
        file_put_contents($path, "#!/bin/sh\n");
        chmod($path, $mode);

        return $path;
    }

    public function testTheUsualNamesOfPhpAreAccepted(): void
    {
        foreach (['php', 'php8.4', 'php8.4-cli', 'ea-php82', 'lsphp'] as $name) {
            self::assertTrue(phpBinaryIsAcceptable($this->program('bin/' . $name), [$this->base . '/files']), $name);
        }
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach (['php;id', 'php x', 'php%x', "php\n", 'php$(id)', 'bash', 'php-fpm8.4', 'php.sh', 'phpinfo'] as $name) {
            self::assertFalse(phpBinaryIsAcceptable($this->program('bin/' . $name), []), $name);
        }
        self::assertFalse(phpBinaryIsAcceptable($this->program('bin/php8', 0600), []), 'cannot be run');
        foreach (['', 'php', './php', '/nowhere/php'] as $path) {
            self::assertFalse(phpBinaryIsAcceptable($path, []), $path);
        }
    }

    public function testAFileTeamPassWroteIsRefused(): void
    {
        $kept = phpBinaryFoldersKeptOut(['path_to_files_folder' => $this->base . '/files'], '/nowhere');
        $sent = $this->program('files/php');
        self::assertFalse(phpBinaryIsAcceptable($sent, $kept));
        self::assertFalse(phpBinaryIsAcceptable($this->base . '/bin/../files/php', $kept));
        symlink($sent, $this->base . '/bin/php');
        self::assertFalse(phpBinaryIsAcceptable($this->base . '/bin/php', $kept), 'through a link');
    }

    public function testEveryPathGoesThroughTheCheck(): void
    {
        foreach (['main.functions.php', 'admin.queries.php', 'pilot_shape.functions.php'] as $file) {
            self::assertStringContainsString('phpBinaryIsAcceptable($', (string) file_get_contents(__DIR__ . '/../../app/sources/' . $file), $file);
        }
    }
}
