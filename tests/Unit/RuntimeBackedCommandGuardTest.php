<?php

namespace OpenCart\CLI\Tests\Unit;

use OpenCart\CLI\Application;
use OpenCart\CLI\Commands\Cache\ClearCommand;
use OpenCart\CLI\Commands\Order\UpdateStatusCommand;
use OpenCart\CLI\Tests\Helpers\TestHelper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class RuntimeBackedCommandGuardTest extends TestCase
{
    public function testRuntimeBackedCommandsRejectDatabaseOnlyOptions(): void
    {
        $command = new ClearCommand();
        $command->setApplication(new Application());

        $input = new ArrayInput([
            '--db-host' => 'localhost',
            '--db-user' => 'oc',
            '--db-pass' => 'oc',
            '--db-name' => 'opencart',
        ]);
        $output = new BufferedOutput();

        $result = $command->run($input, $output);

        $this->assertSame(1, $result);
        $this->assertStringContainsString('real OpenCart installation root', $output->fetch());
    }

    /**
     * @testWith ["1.5.6.4"]
     *           ["2.2.0.0"]
     *           ["4.0.1.1"]
     *           ["5.0.0.0"]
     */
    public function testRuntimeBackedCommandsFailFastOnUnsupportedVersion(string $version): void
    {
        $root = TestHelper::createTempOpenCartInstallation([], $version);

        try {
            $command = new UpdateStatusCommand();
            $command->setApplication(new Application());

            $input = new ArrayInput([
                '--opencart-root' => $root,
                'order-id' => '1',
                'status' => 'Processing',
            ]);
            $output = new BufferedOutput();

            $result = $command->run($input, $output);

            $this->assertSame(1, $result);
            $this->assertStringContainsString('supports OpenCart 2.3, 3.x and 4.0.2 or newer', $output->fetch());
        } finally {
            TestHelper::cleanupTempDirectory($root);
        }
    }
}
