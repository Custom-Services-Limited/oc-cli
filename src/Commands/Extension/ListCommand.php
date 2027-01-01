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
use Symfony\Component\Console\Input\InputOption;

class ListCommand extends Command
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('extension:list')
            ->setDescription('List enabled extensions')
            ->addArgument(
                'type',
                InputArgument::OPTIONAL,
                'Extension type (module, payment, shipping, etc.)'
            )
            ->addOption(
                'format',
                'f',
                InputOption::VALUE_REQUIRED,
                'Output format (table, json, yaml)',
                'table'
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

        $type = $this->input->getArgument('type');
        try {
            $extensions = $this->getExtensions($db, $type);
        } catch (\Exception $e) {
            $this->io->error($e->getMessage());
            return 1;
        }

        if (empty($extensions)) {
            $message = $type
                ? "No extensions found for type '{$type}'."
                : 'No extensions found.';
            $this->io->warning($message);
            return 0;
        }

        $this->displayExtensions($extensions);
        return 0;
    }

    private function getExtensions($db, $type = null)
    {
        $config = $this->getOpenCartConfig();
        $prefix = $config['db_prefix'];
        $table = $prefix . 'extension';

        if (!$this->tableExists($db, $table)) {
            throw new \RuntimeException('The extension table is not available for this OpenCart installation.');
        }

        $package = ExtensionHelper::hasPackageColumn($db, $table);
        $column = $package ? 'e.extension,' : '';

        $sql = "
            SELECT {$column}
                e.type,
                e.code,
                'enabled' AS status
            FROM {$table} e
        ";

        if ($type) {
            $sql .= " WHERE e.type = '" . $db->escape($type) . "'";
        }

        $result = $db->query($sql);

        $extensions = [];
        if ($result && !empty($result->rows)) {
            foreach ($result->rows as $row) {
                $extensions[] = ($package ? ['extension' => $row['extension']] : []) + [
                    'type' => $row['type'],
                    'code' => $row['code'],
                    'status' => $row['status']
                ];
            }
        }

        return $extensions;
    }

    private function displayExtensions($extensions)
    {
        $format = $this->input->getOption('format');

        switch ($format) {
            case 'json':
                $this->io->writeln(json_encode($extensions, JSON_PRETTY_PRINT));
                break;
            case 'yaml':
                foreach ($extensions as $i => $extension) {
                    $this->io->writeln("- extension_{$i}:");
                    foreach ($extension as $key => $value) {
                        $this->io->writeln("    {$key}: {$value}");
                    }
                }
                break;
            default:
                $this->io->title('Installed Extensions');

                $rows = [];
                foreach ($extensions as $extension) {
                    $statusIcon = $extension['status'] === 'enabled' ? '✓' : '✗';
                    $extension['status'] = $statusIcon . ' ' . ucfirst($extension['status']);
                    $rows[] = array_values($extension);
                }

                $this->io->table(
                    array_map('ucfirst', array_keys($extensions[0])),
                    $rows
                );
                break;
        }
    }
}
