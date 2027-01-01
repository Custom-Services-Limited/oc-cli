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
        return $this->deleteFiles(glob(GlobPath::escape($this->runtime->getCacheDir()) . 'cache.*') ?: []);
    }

    public function clearTheme(): int
    {
        $deleted = 0;
        $root = $this->runtime->getCacheDir() . 'template';
        if (is_link($root)) {
            $this->removeLink($root);
        }

        foreach (glob(GlobPath::escape($root) . '/*', GLOB_ONLYDIR) ?: [] as $directory) {
            if (is_link($directory)) {
                $this->removeLink($directory);
                continue;
            }

            $deleted += $this->deleteFiles(glob(GlobPath::escape($directory) . '/*') ?: []);
            rmdir($directory);
        }

        return $deleted;
    }

    public function clearSass(): int
    {
        $sources = array_merge(
            [$this->runtime->getAdminDir() . 'view/stylesheet/sass/_bootstrap.scss'],
            glob(
                GlobPath::escape($this->runtime->getCatalogDir()) . 'view/theme/*/stylesheet/sass/_bootstrap.scss'
            ) ?: []
        );

        return $this->deleteFiles(array_map(static function (string $source): string {
            return dirname($source, 2) . '/bootstrap.css';
        }, array_filter($sources, 'is_file')));
    }

    /**
     * Remove the link itself and never touch what it points to. Stop when that fails, or it would be followed.
     */
    private function removeLink(string $path): void
    {
        if (!@unlink($path)) {
            throw new \RuntimeException('Could not remove the link ' . $path);
        }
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
