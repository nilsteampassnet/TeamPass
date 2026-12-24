<?php

declare(strict_types=1);

namespace TeampassTests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/sources/upgrade_files_check.php';

/**
 * Pre-upgrade comparison of the deployed code with app/files_reference.txt.
 */
class UpgradeFilesCheckTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/tp-files-check-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/app', 0700, true);
    }

    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /** @param array<string, string> $files Path => released content */
    private function release(array $files): void
    {
        $lines = [];
        foreach ($files as $path => $content) {
            if (!is_dir(dirname($this->root . '/' . $path))) {
                mkdir(dirname($this->root . '/' . $path), 0700, true);
            }
            file_put_contents($this->root . '/' . $path, $content);
            $lines[] = $path . ' ' . md5($content);
        }
        file_put_contents($this->root . '/app/files_reference.txt', implode("\n", $lines) . "\n");
    }

    public function testMatchingFilesPass(): void
    {
        $this->release(['app/config/include.php' => 'new', 'public/index.php' => 'new']);

        self::assertSame([], tpUpgradeFilesCheckLines(tpUpgradeFilesCheck($this->root)));
    }

    public function testOutdatedAndMissingFilesAreReported(): void
    {
        $this->release(['app/config/include.php' => 'new', 'app/sources/restore_guard.php' => 'new']);
        file_put_contents($this->root . '/app/config/include.php', 'old');
        unlink($this->root . '/app/sources/restore_guard.php');

        self::assertSame(
            ['missing: app/sources/restore_guard.php', 'modified: app/config/include.php'],
            tpUpgradeFilesCheckLines(tpUpgradeFilesCheck($this->root))
        );
    }

    public function testFilesAnAdministratorMayChangeAreIgnored(): void
    {
        $ignored = ['public/.htaccess', 'app/vendor/composer/installed.php', 'app/config/settings.php', 'docs/x.php'];
        $this->release(array_fill_keys($ignored, 'new'));
        foreach ($ignored as $path) {
            file_put_contents($this->root . '/' . $path, 'changed');
        }

        self::assertSame([], tpUpgradeFilesCheckLines(tpUpgradeFilesCheck($this->root)));
    }

    public function testMissingReferenceDoesNotBlock(): void
    {
        $check = tpUpgradeFilesCheck($this->root);

        self::assertFalse($check['available']);
        self::assertSame([], tpUpgradeFilesCheckLines($check));
    }

    public function testListIsCapped(): void
    {
        $check = ['available' => true, 'missing' => ['a', 'b', 'c'], 'modified' => []];

        self::assertSame(['missing: a', 'missing: b', '... and 1 more'], tpUpgradeFilesCheckLines($check, 2));
    }
}
