<?php

/**
 * OC-CLI - OpenCart Command Line Interface
 *
 * @author    Custom Services Limited <info@opencartgreece.gr>
 * @copyright 2024 Custom Services Limited
 * @license   GPL-3.0-or-later
 * @link      https://support.opencartgreece.gr/
 * @link      https://github.com/Custom-Services-Limited/oc-cli
 */

namespace OpenCart\CLI\Tests\Unit;

use OpenCart\CLI\Application;
use OpenCart\CLI\Tests\Helpers\TestHelper;
use OpenCart\CLI\Tests\Helpers\TestableCommand;
use PHPUnit\Framework\TestCase;

class CommandUtilityMethodsTest extends TestCase
{
    /**
     * @var TestableCommand
     */
    private $command;

    protected function setUp(): void
    {
        $application = new Application();
        $this->command = new TestableCommand();
        $this->command->setApplication($application);
    }

    public function testFormatBytesZero()
    {
        $this->assertEquals('0 B', $this->command->formatBytesPublic(0));
    }

    public function testFormatBytesBytes()
    {
        $this->assertEquals('512 B', $this->command->formatBytesPublic(512));
    }

    public function testFormatBytesKilobytes()
    {
        $this->assertEquals('1 KB', $this->command->formatBytesPublic(1024));
    }

    public function testFormatBytesMegabytes()
    {
        $this->assertEquals('1 MB', $this->command->formatBytesPublic(1048576));
    }

    public function testFormatBytesGigabytes()
    {
        $this->assertEquals('1 GB', $this->command->formatBytesPublic(1073741824));
    }

    public function testFormatBytesTerabytes()
    {
        $this->assertEquals('1 TB', $this->command->formatBytesPublic(1099511627776));
    }

    public function testFormatBytesWithDecimals()
    {
        $this->assertEquals('1.5 KB', $this->command->formatBytesPublic(1536));
    }

    public function testFormatBytesWithCustomPrecision()
    {
        $this->assertEquals('2 KB', $this->command->formatBytesPublic(1536, 0));
    }

    public function testFormatBytesLargeNumber()
    {
        $this->assertEquals('2.5 GB', $this->command->formatBytesPublic(2684354560));
    }

    public function testFormatBytesMaxUnit()
    {
        $this->assertEquals('1024 TB', $this->command->formatBytesPublic(1125899906842624));
    }

    public function testConfigReadsValuesBuiltFromVariables()
    {
        $root = TestHelper::createTempOpenCartInstallation();

        try {
            file_put_contents($root . '/config.php', <<<'PHP'
<?php
$account = 'shop';
define('DB_HOSTNAME', 'localhost');
define('DB_USERNAME', $account . '_user');
define('DB_PASSWORD', implode('', ['a"', "'b"]));
define('DB_DATABASE', $account . '_db');
define('DIR_SYSTEM', dirname(__FILE__) . '/' . $account . '/system/');
PHP
            );
            $this->command->setOpenCartRootPublic($root);
            $config = $this->command->getOpenCartConfigPublic();

            $this->assertSame('shop_user', $config['db_username']);
            $this->assertSame('a"\'b', $config['db_password']);
            $this->assertSame('shop_db', $config['db_database']);
            $this->assertSame(realpath($root) . '/shop/system/', $config['dir_system']);
            $this->assertSame([3306, '', 'mysqli'], [$config['db_port'], $config['db_prefix'], $config['db_driver']]);
        } finally {
            TestHelper::cleanupTempDirectory($root);
        }
    }
}
