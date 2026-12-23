<?php

declare(strict_types=1);

namespace MysqlShim\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../bin/patch-translator.php';

final class TranslatorPatchTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/shim-translator-' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/sqlite', 0777, true);
        file_put_contents($this->directory . '/version.php', "<?php\ndefine( 'SQLITE_DRIVER_VERSION', '" . TRANSLATOR_VERSION . "' );\n");
        file_put_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php', "<?php\n" . TRANSLATOR_PATCHES['binary-column-collation']['from']);
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/version.php');
        unlink($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php');
        rmdir($this->directory . '/sqlite');
        rmdir($this->directory);
    }

    public function testThePatchesApplyOnceAndOnlyOnce(): void
    {
        self::assertSame(['binary-column-collation'], patch_translator($this->directory));
        $patched = file_get_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php');
        self::assertStringContainsString('COLLATE BINARY', $patched);

        self::assertSame([], patch_translator($this->directory));
        self::assertSame($patched, file_get_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php'));
    }

    public function testAnotherVersionIsRejected(): void
    {
        file_put_contents($this->directory . '/version.php', "<?php\ndefine( 'SQLITE_DRIVER_VERSION', '9.9.9' );\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('does not hold version ' . TRANSLATOR_VERSION);
        patch_translator($this->directory);
    }

    public function testAMissingDirectoryIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);

        patch_translator($this->directory . '/nope');
    }

    public function testUpstreamTextThatChangedIsAnError(): void
    {
        file_put_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php', "<?php\n// rewritten upstream\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot apply "binary-column-collation"');
        patch_translator($this->directory);
    }

    public function testTheInstalledTranslatorIsPatched(): void
    {
        self::assertSame([], patch_translator(dirname(MYSQL_SHIM_TRANSLATOR)), 'Run "composer patch-translator".');
    }
}
