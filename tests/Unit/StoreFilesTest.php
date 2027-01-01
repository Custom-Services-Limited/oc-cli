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
        $this->root = sys_get_temp_dir() . '/oc-cli-files-' . uniqid() . '/';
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
        $cleaner = new CacheCleaner($this->runtime([]));

        $this->assertSame(1, $cleaner->clearData());
        $this->assertSame(1, $cleaner->clearTheme());
        $this->assertSame(0, $cleaner->clearSass());
        $this->assertFileExists($this->root . 'cache/index.html');
        $this->assertDirectoryDoesNotExist($this->root . 'cache/template/ab');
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
