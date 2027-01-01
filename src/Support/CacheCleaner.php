<?php

namespace OpenCart\CLI\Support;

/**
 * Deletes cache files directly. Most OpenCart versions ignore a '*' passed to their cache library.
 */
class CacheCleaner
{
    /**
     * @var OpenCartRuntime
     */
    private $runtime;

    public function __construct(OpenCartRuntime $runtime)
    {
        $this->runtime = $runtime;
    }

    public function clearData(): int
    {
        return $this->deleteFiles(glob($this->runtime->getCacheDir() . 'cache.*') ?: []);
    }

    public function clearTheme(): int
    {
        $deleted = 0;
        foreach (glob($this->runtime->getCacheDir() . 'template/*', GLOB_ONLYDIR) ?: [] as $directory) {
            $deleted += $this->deleteFiles(glob($directory . '/*') ?: []);
            rmdir($directory);
        }

        return $deleted;
    }

    public function clearSass(): int
    {
        $sources = array_merge(
            [$this->runtime->getAdminDir() . 'view/stylesheet/sass/_bootstrap.scss'],
            glob($this->runtime->getCatalogDir() . 'view/theme/*/stylesheet/sass/_bootstrap.scss') ?: []
        );

        return $this->deleteFiles(array_map(static function (string $source): string {
            return dirname($source, 2) . '/bootstrap.css';
        }, array_filter($sources, 'is_file')));
    }

    /**
     * @param string[] $files
     */
    private function deleteFiles(array $files): int
    {
        return count(array_filter($files, static function (string $file): bool {
            return is_file($file) && unlink($file);
        }));
    }
}
