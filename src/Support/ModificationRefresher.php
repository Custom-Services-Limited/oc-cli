<?php

namespace OpenCart\CLI\Support;

use DOMDocument;

class ModificationRefresher
{
    /**
     * @var OpenCartRuntime
     */
    private $runtime;

    public function __construct(OpenCartRuntime $runtime)
    {
        $this->runtime = $runtime;
    }

    /**
     * @return array<string, int>
     */
    public function refresh(): array
    {
        $modificationModel = $this->runtime->model((string) $this->modelRoute());
        $xmlSources = [];
        $systemModificationFile = $this->runtime->getSystemDir() . 'modification.xml';

        if (is_file($systemModificationFile)) {
            $xmlSources[] = (string) file_get_contents($systemModificationFile);
        }

        $systemOcmods = glob($this->runtime->getSystemDir() . '*.ocmod.xml') ?: [];
        foreach ($systemOcmods as $file) {
            $xmlSources[] = (string) file_get_contents($file);
        }

        foreach ($modificationModel->getModifications() as $modification) {
            if ((int) $modification['status'] === 1) {
                $xmlSources[] = (string) $modification['xml'];
            }
        }

        $modification = [];
        $original = [];
        $log = [];
        $processed = 0;

        foreach ($xmlSources as $xml) {
            if (trim($xml) === '') {
                continue;
            }

            $dom = new DOMDocument('1.0', 'UTF-8');
            $dom->preserveWhiteSpace = false;

            if (!$dom->loadXml($xml)) {
                continue;
            }

            $processed++;
            $nameNode = $dom->getElementsByTagName('name')->item(0);
            $log[] = 'MOD: ' . ($nameNode ? $nameNode->textContent : 'Unknown');

            $recovery = $modification;
            $fileNodes = $dom->getElementsByTagName('modification')->item(0)->getElementsByTagName('file');

            foreach ($fileNodes as $fileNode) {
                $operations = $fileNode->getElementsByTagName('operation');
                $patterns = explode('|', str_replace("\\", '/', $fileNode->getAttribute('path')));

                foreach ($patterns as $pattern) {
                    $sourcePattern = $this->resolveSourcePattern($pattern);
                    if ($sourcePattern === null) {
                        continue;
                    }

                    $matchedFiles = $this->matchFiles($sourcePattern);
                    foreach ($matchedFiles as $matchedFile) {
                        $key = $this->createModificationKey($matchedFile);
                        if ($key === null) {
                            continue;
                        }

                        if (!isset($modification[$key])) {
                            $content = (string) file_get_contents($matchedFile);
                            $modification[$key] = preg_replace('~\r?\n~', "\n", $content);
                            $original[$key] = $modification[$key];
                        }

                        foreach ($operations as $operation) {
                            $result = $this->applyOperation($modification[$key], $operation, $log);

                            if (!$result['matched']) {
                                $errorMode = (string) $operation->getAttribute('error');
                                if ($errorMode === 'abort') {
                                    $modification = $recovery;
                                    break 4;
                                }

                                if ($errorMode !== 'skip') {
                                    break;
                                }
                            } else {
                                $modification[$key] = $result['content'];
                            }
                        }
                    }
                }
            }

            $log[] = '----------------------------------------------------------------';
        }

        // Replace the old files only once every modification has been worked out.
        $modificationDir = $this->runtime->getModificationDir();
        $this->clearModificationDirectory();

        $written = 0;
        foreach ($modification as $key => $value) {
            if (!isset($original[$key]) || $original[$key] === $value) {
                continue;
            }

            $targetPath = $modificationDir . $key;
            $targetDir = dirname($targetPath);
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0777, true);
            }

            file_put_contents($targetPath, $value);
            $written++;
        }

        $logFile = $this->runtime->getLogsDir() . 'ocmod.log';
        if (!is_dir(dirname($logFile))) {
            mkdir(dirname($logFile), 0777, true);
        }
        file_put_contents($logFile, implode("\n", $log) . "\n");

        return [
            'processed_modifications' => $processed,
            'written_files' => $written,
        ];
    }

    /**
     * OpenCart 4.0 has no modification system.
     */
    public function isSupported(): bool
    {
        return $this->modelRoute() !== null;
    }

    private function modelRoute(): ?string
    {
        foreach (['setting/modification', 'extension/modification'] as $route) {
            if (is_file($this->runtime->getAdminDir() . 'model/' . $route . '.php')) {
                return $route;
            }
        }

        return null;
    }

    /**
     * Expand {a,b} here because GLOB_BRACE is missing on musl systems such as Alpine Linux.
     *
     * @return string[]
     */
    private function matchFiles(string $pattern): array
    {
        if (!preg_match('~^(.*)\{([^{}]*)\}(.*)$~s', $pattern, $parts)) {
            return glob($pattern) ?: [];
        }

        $files = [];
        foreach (explode(',', $parts[2]) as $option) {
            $files = array_merge($files, $this->matchFiles($parts[1] . $option . $parts[3]));
        }

        return array_values(array_unique($files));
    }

    /**
     * @return int
     */
    public function clearModificationDirectory(): int
    {
        $files = [];
        $path = [$this->runtime->getModificationDir() . '*'];

        while (count($path) !== 0) {
            $next = array_shift($path);
            foreach (glob($next) ?: [] as $file) {
                if (is_dir($file)) {
                    $path[] = $file . '/*';
                }
                $files[] = $file;
            }
        }

        rsort($files);

        $deleted = 0;
        foreach ($files as $file) {
            if ($file === $this->runtime->getModificationDir() . 'index.html') {
                continue;
            }

            if (is_file($file)) {
                unlink($file);
                $deleted++;
            } elseif (is_dir($file)) {
                rmdir($file);
            }
        }

        return $deleted;
    }

    private function resolveSourcePattern(string $pattern): ?string
    {
        [$area, $path] = array_pad(explode('/', ltrim($pattern, '/'), 2), 2, '');
        $directory = $this->sourceDirectories()[$area] ?? null;

        return $directory !== null && $path !== '' ? $directory . $path : null;
    }

    private function createModificationKey(string $file): ?string
    {
        foreach ($this->sourceDirectories() as $area => $directory) {
            if (strpos($file, $directory) === 0) {
                return $area . '/' . substr($file, strlen($directory));
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function sourceDirectories(): array
    {
        return [
            'catalog' => $this->runtime->getCatalogDir(),
            'admin' => $this->runtime->getAdminDir(),
            'system' => $this->runtime->getSystemDir(),
            'extension' => $this->runtime->getExtensionDir(),
        ];
    }

    /**
     * @return array{matched: bool, content: string}
     */
    private function applyOperation(string $content, \DOMElement $operation, array &$log): array
    {
        $ignoreIf = $operation->getElementsByTagName('ignoreif')->item(0);
        if ($ignoreIf) {
            if ($ignoreIf->getAttribute('regex') !== 'true' && strpos($content, $ignoreIf->textContent) !== false) {
                return ['matched' => true, 'content' => $content];
            }

            if ($ignoreIf->getAttribute('regex') === 'true' && preg_match($ignoreIf->textContent, $content)) {
                return ['matched' => true, 'content' => $content];
            }
        }

        $searchNode = $operation->getElementsByTagName('search')->item(0);
        $addNode = $operation->getElementsByTagName('add')->item(0);

        if (!$searchNode || !$addNode) {
            return ['matched' => false, 'content' => $content];
        }

        if ($searchNode->getAttribute('regex') === 'true') {
            $search = trim($searchNode->textContent);
            $replace = trim($addNode->textContent);
            $limit = $searchNode->getAttribute('limit');
            $limitValue = $limit === '' ? -1 : (int) $limit;
            $matched = preg_match($search, $content) === 1;

            if ($matched) {
                $log[] = 'REGEX: ' . $search;
                $content = preg_replace($search, $replace, $content, $limitValue);
            }

            return ['matched' => $matched, 'content' => $content];
        }

        $search = $searchNode->textContent;
        $trimSearch = $searchNode->getAttribute('trim');
        if ($trimSearch === '' || $trimSearch === 'true') {
            $search = trim($search);
        }

        $add = $addNode->textContent;
        if ($addNode->getAttribute('trim') === 'true') {
            $add = trim($add);
        }

        $position = $addNode->getAttribute('position') ?: 'replace';
        $offset = $addNode->getAttribute('offset') === '' ? 0 : (int) $addNode->getAttribute('offset');
        $index = $searchNode->getAttribute('index');
        $indexes = $index !== '' ? array_map('intval', explode(',', $index)) : [];

        $lines = explode("\n", $content);
        $matched = false;
        $occurrence = 0;

        for ($lineId = 0; $lineId < count($lines); $lineId++) {
            $line = $lines[$lineId];
            $isLineMatch = false;

            if (stripos($line, $search) !== false) {
                if (!$indexes || in_array($occurrence, $indexes, true)) {
                    $isLineMatch = true;
                }
                $occurrence++;
            }

            if (!$isLineMatch) {
                continue;
            }

            $matched = true;
            $newLines = explode("\n", $add);

            switch ($position) {
                case 'before':
                    array_splice($lines, max(0, $lineId - $offset), 0, $newLines);
                    $lineId += count($newLines);
                    break;
                case 'after':
                    array_splice($lines, ($lineId + 1) + $offset, 0, $newLines);
                    $lineId += count($newLines);
                    break;
                case 'replace':
                default:
                    $replacement = [str_replace($search, $add, $line)];
                    if ($offset < 0) {
                        array_splice($lines, $lineId + $offset, abs($offset) + 1, $replacement);
                        $lineId -= $offset;
                    } else {
                        array_splice($lines, $lineId, $offset + 1, $replacement);
                    }
                    break;
            }
        }

        return ['matched' => $matched, 'content' => implode("\n", $lines)];
    }
}
