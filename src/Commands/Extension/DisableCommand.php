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

namespace OpenCart\CLI\Commands\Extension;

use OpenCart\CLI\Command;
use OpenCart\CLI\Support\ExtensionHelper;
use Symfony\Component\Console\Input\InputArgument;

class DisableCommand extends Command
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('extension:disable')
            ->setDescription('Disable an extension entry from the extension table')
            ->addArgument(
                'extension',
                InputArgument::REQUIRED,
                'Extension identifier. Use type:code when multiple entries share a code, '
                . 'or package:type:code on OpenCart 4.'
            );
    }

    protected function handle()
    {
        if (!$this->requireOpenCart()) {
            return 1;
        }

        $db = $this->getDatabaseConnection();
        if (!$db) {
            $this->io->error('Could not connect to database.');
            return 1;
        }

        $config = $this->getOpenCartConfig();
        $table = $config['db_prefix'] . 'extension';
        if (!$this->tableExists($db, $table)) {
            $this->io->error('The extension table is not available for this OpenCart installation.');
            return 1;
        }

        $identifier = $this->input->getArgument('extension');
        $target = ExtensionHelper::resolveTypeAndCode($db, $table, $identifier);
        if ($target === null || !ExtensionHelper::exists($db, $table, $target)) {
            $this->io->error("Extension '{$identifier}' is not enabled.");
            return 1;
        }

        if (ExtensionHelper::hasPackageColumn($db, $table)) {
            $packages = ExtensionHelper::enabledPackages($db, $table, $target);
            if (count($packages) > 1) {
                $this->io->error(
                    "Several packages provide '{$identifier}': " . implode(', ', $packages) . '. '
                    . "Use package:type:code, for example {$packages[0]}:{$target['type']}:{$target['code']}."
                );
                return 1;
            }
        }

        $db->query(
            "DELETE FROM {$table} WHERE " . ExtensionHelper::conditions($db, $target, ' AND ')
        );

        if ($db->countAffected() < 1) {
            $this->io->error("Failed to disable extension '{$target['type']}:{$target['code']}'.");
            return 1;
        }

        $this->io->success("Extension '{$target['type']}:{$target['code']}' disabled successfully.");

        return 0;
    }
}
