<?php

namespace OpenCart\CLI\Commands\Cache;

use OpenCart\CLI\Command;
use OpenCart\CLI\Support\CacheCleaner;
use OpenCart\CLI\Support\ModificationRefresher;
use Symfony\Component\Console\Input\InputOption;

class RebuildCommand extends Command
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('cache:rebuild')
            ->setDescription('Rebuild OpenCart modification cache')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Rebuild target (modification|all)', 'all');
    }

    protected function handle()
    {
        if (!$this->requireSupportedRuntime()) {
            return 1;
        }

        $type = (string) $this->input->getOption('type');
        if (!in_array($type, ['modification', 'all'], true)) {
            $this->io->error('Type must be one of: modification, all.');
            return 1;
        }

        $adminRuntime = $this->getAdminRuntime();
        $refresher = new ModificationRefresher($adminRuntime);
        $supported = $refresher->isSupported();

        if (!$supported && $type === 'modification') {
            $this->io->error('This OpenCart version has no modification system, so there is nothing to rebuild.');
            return 1;
        }

        try {
            $result = $supported
                ? $refresher->refresh(function (): void {
                    $this->io->writeln('Waiting for another rebuild to finish.');
                })
                : ['processed_modifications' => 0, 'written_files' => 0];
            $themeCleared = 0;
            $sassCleared = 0;
            $dataCleared = 0;

            if ($type === 'all') {
                $cleaner = new CacheCleaner($adminRuntime);
                $dataCleared = $cleaner->clearData();
                $themeCleared = $cleaner->clearTheme();
                $sassCleared = $cleaner->clearSass();
            }
        } catch (\Throwable $e) {
            $this->io->error('Failed to rebuild cache: ' . $e->getMessage());
            return 1;
        }

        $message = sprintf(
            'Cache rebuilt successfully. modifications=%d written_files=%d',
            $result['processed_modifications'],
            $result['written_files']
        );

        if ($type === 'all') {
            $message .= sprintf(' data=%d theme=%d sass=%d', $dataCleared, $themeCleared, $sassCleared);
        }

        $this->io->success($message);
        return 0;
    }
}
