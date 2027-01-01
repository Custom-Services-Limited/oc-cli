<?php

namespace OpenCart\CLI\Tests\Unit;

use OpenCart\CLI\Support\CacheCleaner;
use OpenCart\CLI\Support\ModificationRefresher;
use OpenCart\CLI\Support\OpenCartRuntime;
use OpenCart\CLI\Tests\Helpers\TestHelper;
use PHPUnit\Framework\TestCase;

class StoreFilesTest extends TestCase
{
    /**
     * @var string
     */
    private $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/oc-cli-files[1]{a,b}-' . uniqid() . '/';
        foreach (['admin/model/setting', 'catalog', 'system', 'mod/catalog', 'cache/template/ab', 'logs'] as $dir) {
            mkdir($this->root . $dir, 0755, true);
        }
        file_put_contents($this->root . 'admin/model/setting/modification.php', '<?php');
        foreach (['header', 'footer', 'menu'] as $name) {
            file_put_contents($this->root . 'catalog/' . $name . '.php', "<?php\n// start\n");
        }
        file_put_contents($this->root . 'mod/catalog/old.php', 'old');
    }

    protected function tearDown(): void
    {
        chmod($this->root . 'mod', 0755);
        is_dir($this->root . 'mod/catalog') && chmod($this->root . 'mod/catalog', 0755);
        TestHelper::cleanupTempDirectory(rtrim($this->root, '/'));
    }

    public function testRebuildExpandsBracesWithoutGlobBraceSupport(): void
    {
        $xml = '<modification><name>M</name><file path="catalog/{header,f{oo,ee}ter}.php|catalog/me*.php"><operation>'
            . '<search>// start</search><add position="after">// added</add></operation></file></modification>';

        $result = (new ModificationRefresher($this->runtime([['status' => 1, 'xml' => $xml]])))->refresh();

        $this->assertSame(['processed_modifications' => 1, 'written_files' => 3], $result);
        foreach (['header', 'footer', 'menu'] as $name) {
            $this->assertStringContainsString('// added', file_get_contents($this->root . "mod/catalog/{$name}.php"));
        }
        $this->assertFileDoesNotExist($this->root . 'mod/catalog/old.php');
        $this->assertSame([], array_diff(scandir($this->root . 'mod'), ['.', '..', '.lock', 'catalog']));
    }

    /**
     * A read-only "mod" fails while staging. A read-only "mod/catalog" fails while swapping.
     *
     * @testWith ["mod"]
     *           ["mod/catalog"]
     */
    public function testUnwritableDirectoryKeepsTheExistingFiles(string $readOnly): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('The root user ignores directory permissions.');
        }

        $xml = '<modification><name>M</name><file path="catalog/menu.php"><operation>'
            . '<search>// start</search><add position="after">// added</add></operation></file></modification>';
        chmod($this->root . $readOnly, 0555);

        try {
            (new ModificationRefresher($this->runtime([['status' => 1, 'xml' => $xml]])))->refresh();
            $this->fail('The refresh should fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not', $e->getMessage());
            $this->assertSame('old', file_get_contents($this->root . 'mod/catalog/old.php'));
            $this->assertSame([], array_diff(scandir($this->root . 'mod'), ['.', '..', '.lock', 'catalog']));
        }
    }

    public function testRebuildNeverWritesThroughLinkedWorkingDirectories(): void
    {
        mkdir($this->root . 'elsewhere');
        file_put_contents($this->root . 'elsewhere/keep.txt', 'keep');
        symlink($this->root . 'elsewhere', $this->root . 'mod/.new');
        symlink($this->root . 'elsewhere', $this->root . 'mod/.old');
        $xml = '<modification><name>M</name><file path="catalog/menu.php"><operation>'
            . '<search>// start</search><add position="after">// added</add></operation></file></modification>';

        (new ModificationRefresher($this->runtime([['status' => 1, 'xml' => $xml]])))->refresh();

        $this->assertSame(['.', '..', 'keep.txt'], scandir($this->root . 'elsewhere'));
        $this->assertSame([], array_diff(scandir($this->root . 'mod'), ['.', '..', '.lock', 'catalog']));
        $this->assertFileExists($this->root . 'mod/catalog/menu.php');
    }

    public function testRebuildStopsWhenALinkedWorkingDirectoryCannotBeRemoved(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('The root user ignores directory permissions.');
        }

        mkdir($this->root . 'elsewhere/catalog', 0755, true);
        file_put_contents($this->root . 'elsewhere/catalog/menu.php', 'keep');
        symlink($this->root . 'elsewhere', $this->root . 'mod/.new');
        touch($this->root . 'mod/.lock');
        chmod($this->root . 'mod', 0555);
        $xml = '<modification><name>M</name><file path="catalog/menu.php"><operation>'
            . '<search>// start</search><add position="after">// added</add></operation></file></modification>';

        try {
            (new ModificationRefresher($this->runtime([['status' => 1, 'xml' => $xml]])))->refresh();
            $this->fail('The refresh should fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not remove the link', $e->getMessage());
            $this->assertSame('keep', file_get_contents($this->root . 'elsewhere/catalog/menu.php'));
            $this->assertSame('old', file_get_contents($this->root . 'mod/catalog/old.php'));
        }
    }

    public function testWorkingDirectoryIsNeverCreatedThroughALink(): void
    {
        mkdir($this->root . 'elsewhere');
        $refresher = new ModificationRefresher($this->runtime([]));
        $create = new \ReflectionMethod(ModificationRefresher::class, 'createEmptyDirectory');
        $create->setAccessible(true);

        symlink($this->root . 'elsewhere', $this->root . 'mod/.new');
        $create->invoke($refresher, $this->root . 'mod/.new/');
        $this->assertFalse(is_link($this->root . 'mod/.new'));
        $this->assertDirectoryExists($this->root . 'mod/.new');

        // A file stands in for whatever appears between the cleanup and the creation.
        touch($this->root . 'mod/.old');
        $this->expectExceptionMessage('Could not create directory');
        $create->invoke($refresher, $this->root . 'mod/.old/');
    }

    public function testThemeCacheLinkIsRemovedWithoutTouchingItsTarget(): void
    {
        rename($this->root . 'cache/template', $this->root . 'elsewhere');
        file_put_contents($this->root . 'elsewhere/ab/keep.php', 'keep');
        symlink($this->root . 'elsewhere', $this->root . 'cache/template');

        $this->assertSame(0, (new CacheCleaner($this->runtime([])))->clearTheme());
        $this->assertFileExists($this->root . 'elsewhere/ab/keep.php');
        $this->assertFalse(is_link($this->root . 'cache/template'));
    }

    /**
     * @testWith ["cache/template", "cache"]
     *           ["cache/template/linked", "cache/template"]
     */
    public function testThemeCacheLinkThatCannotBeRemovedIsNotFollowed(string $link, string $readOnly): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('The root user ignores directory permissions.');
        }

        mkdir($this->root . 'elsewhere/ab', 0755, true);
        file_put_contents($this->root . 'elsewhere/keep.php', 'keep');
        file_put_contents($this->root . 'elsewhere/ab/keep.php', 'keep');
        rmdir($this->root . 'cache/template/ab');
        if ($link === 'cache/template') {
            rmdir($this->root . 'cache/template');
        }
        symlink($this->root . 'elsewhere', $this->root . $link);
        chmod($this->root . $readOnly, 0555);

        try {
            (new CacheCleaner($this->runtime([])))->clearTheme();
            $this->fail('Clearing should fail.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not remove the link', $e->getMessage());
            $this->assertFileExists($this->root . 'elsewhere/keep.php');
            $this->assertFileExists($this->root . 'elsewhere/ab/keep.php');
        } finally {
            chmod($this->root . $readOnly, 0755);
            unlink($this->root . $link);
        }
    }

    public function testFailedRebuildKeepsTheExistingFiles(): void
    {
        $refresher = new ModificationRefresher($this->runtime(null));

        try {
            $refresher->refresh();
            $this->fail('The refresh should fail.');
        } catch (\RuntimeException $e) {
            $this->assertFileExists($this->root . 'mod/catalog/old.php');
        }
    }

    public function testCacheCleanerDeletesDataAndThemeFiles(): void
    {
        file_put_contents($this->root . 'cache/cache.product.123', '');
        file_put_contents($this->root . 'cache/index.html', '');
        file_put_contents($this->root . 'cache/template/ab/one.php', '');
        symlink($this->root . 'catalog', $this->root . 'cache/template/linked');
        $cleaner = new CacheCleaner($this->runtime([]));

        $this->assertSame(1, $cleaner->clearData());
        $this->assertSame(1, $cleaner->clearTheme());
        $this->assertSame(0, $cleaner->clearSass());
        $this->assertFileExists($this->root . 'cache/index.html');
        $this->assertSame(['.', '..'], scandir($this->root . 'cache/template'));
        $this->assertFileExists($this->root . 'catalog/header.php');
    }

    /**
     * @param array<int, array<string, mixed>>|null $modifications
     */
    private function runtime(?array $modifications): OpenCartRuntime
    {
        $directories = [
            'getAdminDir' => 'admin/',
            'getCatalogDir' => 'catalog/',
            'getSystemDir' => 'system/',
            'getExtensionDir' => 'extension/',
            'getModificationDir' => 'mod/',
            'getCacheDir' => 'cache/',
            'getLogsDir' => 'logs/',
        ];
        $runtime = $this->getMockBuilder(OpenCartRuntime::class)
            ->disableOriginalConstructor()
            ->onlyMethods(array_merge(['model'], array_keys($directories)))
            ->getMock();
        foreach ($directories as $method => $directory) {
            $runtime->method($method)->willReturn($this->root . $directory);
        }
        $runtime->method('model')->willReturn(new class ($modifications) {
            private $modifications;
            public function __construct(?array $modifications)
            {
                $this->modifications = $modifications;
            }
            public function getModifications(): array
            {
                if ($this->modifications === null) {
                    throw new \RuntimeException('Database error');
                }

                return $this->modifications;
            }
        });

        return $runtime;
    }
}
