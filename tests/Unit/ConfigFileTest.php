<?php

namespace OpenCart\CLI\Tests\Unit;

use OpenCart\CLI\Support\ConfigFile;
use OpenCart\CLI\Tests\Helpers\TestHelper;
use PHPUnit\Framework\TestCase;

class ConfigFileTest extends TestCase
{
    /**
     * @var string
     */
    private $root;

    protected function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . '/oc-cli-config[1]{a,b}-' . uniqid();
        mkdir($this->root . '/backoffice/controller/user', 0755, true);
        mkdir($this->root . '/blog', 0755, true);
    }

    protected function tearDown(): void
    {
        TestHelper::cleanupTempDirectory($this->root);
    }

    public function testResolvesConcatenatedConstantsWithAndWithoutRunningTheFile(): void
    {
        $path = $this->write('config.php', <<<'PHP'
<?php
// define('DIR_CACHE', '/commented/');
define('DIR_OPENCART', __DIR__ . '/');
define('DIR_STORAGE', dirname(__DIR__) . '/moved storage/');
define("DIR_CACHE", DIR_STORAGE . 'cache/');
define('DB_PASSWORD', 'it\'s (a) "test"; // #1');
define('DB_PORT', 3306);
define( 'DB_DATABASE' , 'opencart_db' );
define('HTTPS_SERVER', '');
PHP
        );
        $expected = [
            'DIR_OPENCART' => $this->root . '/',
            'DIR_STORAGE' => dirname($this->root) . '/moved storage/',
            'DIR_CACHE' => dirname($this->root) . '/moved storage/cache/',
            'DB_PASSWORD' => 'it\'s (a) "test"; // #1',
            'DB_PORT' => '3306',
            'DB_DATABASE' => 'opencart_db',
            'HTTPS_SERVER' => '',
        ];

        $read = new \ReflectionMethod(ConfigFile::class, 'read');
        $read->setAccessible(true);

        $this->assertSame($expected, ConfigFile::parse($path));
        $this->assertSame($expected, $read->invoke(null, $path));
    }

    public function testRunsConfigFilesThatSwitchOnTheRequest(): void
    {
        $this->write('config.php', <<<'PHP'
<?php
$root = dirname(__FILE__) . '/';
define('DIR_INSTALLATION', $root);
if (strpos($_SERVER['REQUEST_URI'], 'backoffice/') !== false) {
    define('DIR_APPLICATION', DIR_INSTALLATION . 'backoffice/');
} else {
    define('DIR_APPLICATION', DIR_INSTALLATION . 'catalog/');
}
PHP
        );
        $admin = $this->write('backoffice/config.php', '<?php require_once("../config.php");');

        $catalogConfig = ConfigFile::parse($this->root . '/config.php');
        $adminConfig = ConfigFile::parse($admin, '/backoffice/');

        $this->assertSame($this->root . '/catalog/', $catalogConfig['DIR_APPLICATION']);
        $this->assertSame($this->root . '/backoffice/', $adminConfig['DIR_APPLICATION']);
    }

    public function testFallsBackToReadingWhenTheFileCannotRun(): void
    {
        $path = $this->write('config.php', "<?php define('DIR_CACHE', '/c/'); missing_function();");

        $this->assertSame(['DIR_CACHE' => '/c/'], ConfigFile::parse($path));
    }

    public function testFindsARenamedAdminDirectory(): void
    {
        $this->write('blog/config.php', "<?php touch(__DIR__ . '/executed'); define('DIR_CATALOG', '/x/');");
        $this->assertNull(ConfigFile::findAdmin($this->root));

        $admin = $this->write('backoffice/config.php', '<?php require_once("../config.php");');
        $this->write('backoffice/controller/user/user.php', '<?php');

        $this->assertSame($admin, ConfigFile::findAdmin($this->root));
        $this->assertFileDoesNotExist($this->root . '/blog/executed');
    }

    private function write(string $file, string $content): string
    {
        file_put_contents($this->root . '/' . $file, $content);

        return $this->root . '/' . $file;
    }
}
