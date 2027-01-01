<?php

namespace OpenCart\CLI\Commands\Cache;

use OpenCart\CLI\Command;
use OpenCart\CLI\Support\CacheCleaner;
use Symfony\Component\Console\Input\InputOption;

class ClearCommand extends Command
{
    protected function configure()
    {
        parent::configure();

        $this
            ->setName('cache:clear')
            ->setDescription('Clear OpenCart caches')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, 'Cache type (data|theme|sass|all)', 'all');
    }

    protected function handle()
    {
        if (!$this->requireSupportedRuntime()) {
            return 1;
        }

        $type = (string) $this->input->getOption('type');
        if (!in_array($type, ['data', 'theme', 'sass', 'all'], true)) {
            $this->io->error('Type must be one of: data, theme, sass, all.');
            return 1;
        }

        $cleaner = new CacheCleaner($this->getAdminRuntime());
        $cleared = [
            'data' => 0,
            'theme' => 0,
            'sass' => 0,
        ];

        try {
            if (in_array($type, ['data', 'all'], true)) {
                $cleared['data'] = $cleaner->clearData();
            }

            if (in_array($type, ['theme', 'all'], true)) {
                $cleared['theme'] = $cleaner->clearTheme();
            }

            if (in_array($type, ['sass', 'all'], true)) {
                $cleared['sass'] = $cleaner->clearSass();
            }
        } catch (\RuntimeException $e) {
            $this->io->error('Failed to clear cache: ' . $e->getMessage());
            return 1;
        }

        $this->io->success(
            sprintf(
                'Cache cleared successfully. data=%d theme=%d sass=%d',
                $cleared['data'],
                $cleared['theme'],
                $cleared['sass']
            )
        );

        return 0;
    }
}
