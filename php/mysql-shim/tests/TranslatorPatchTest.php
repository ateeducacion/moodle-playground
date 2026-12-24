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
        $files = [];
        foreach (TRANSLATOR_PATCHES as $patch) {
            $files[$patch['file']] = ($files[$patch['file']] ?? "<?php\n") . $patch['from'];
        }
        foreach ($files as $file => $source) {
            file_put_contents($this->directory . '/' . $file, $source);
        }
    }

    protected function tearDown(): void
    {
        unlink($this->directory . '/version.php');
        unlink($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php');
        unlink($this->directory . '/sqlite/class-wp-sqlite-information-schema-builder.php');
        rmdir($this->directory . '/sqlite');
        rmdir($this->directory);
    }

    public function testThePatchesApplyOnceAndOnlyOnce(): void
    {
        self::assertSame(array_keys(TRANSLATOR_PATCHES), patch_translator($this->directory));
        $patched = file_get_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php');
        self::assertStringContainsString('COLLATE BINARY', $patched);
        foreach (['function-calls', 'keyword-function-calls', 'having-without-group-by', 'month-arithmetic', 'trim-function', 'empty-information-schema-tables', 'update-with-outer-join', 'update-list-value', 'substring-function'] as $name) {
            self::assertStringContainsString('// mysql-shim: ' . $name . '.', $patched);
        }
        $builder = file_get_contents($this->directory . '/sqlite/class-wp-sqlite-information-schema-builder.php');
        self::assertStringContainsString("'referential_constraints'", $builder);
        self::assertStringContainsString("'key_column_usage'", $builder);
        self::assertStringContainsString("'check_constraints'", $builder);
        self::assertStringContainsString('// mysql-shim: table-collation.', $builder);
        self::assertStringContainsString('// mysql-shim: column-default-collation.', $builder);
        self::assertStringContainsString(TRANSLATOR_PATCHES['drop-table-constraints']['from'], $builder);

        self::assertSame([], patch_translator($this->directory));
        self::assertSame($patched, file_get_contents($this->directory . '/sqlite/class-wp-mysql-on-sqlite.php'));
        self::assertSame($builder, file_get_contents($this->directory . '/sqlite/class-wp-sqlite-information-schema-builder.php'));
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
