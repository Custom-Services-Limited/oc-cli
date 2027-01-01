<?php

namespace OpenCart\CLI\Support;

/**
 * Reads the constants an OpenCart config.php defines.
 */
class ConfigFile
{
    private const TERM = '(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"'
        . '|dirname\(\s*__(?:FILE|DIR)__\s*\)|__DIR__|\w+)';

    private const DUMP = '$_SERVER = ["HTTP_HOST" => "localhost", "SERVER_PORT" => "80", "REQUEST_URI" => $argv[2]]'
        . ' + $_SERVER; chdir(dirname($argv[1])); ob_start(); require $argv[1]; ob_end_clean();'
        . ' echo json_encode(get_defined_constants(true)["user"] ?? []);';

    /**
     * @var array<string, array<string, string>>
     */
    private static $parsed = [];

    /**
     * Run the file in a separate PHP process, because stores may build their paths with variables and
     * conditions. Where processes are not allowed, read the plain definitions instead.
     *
     * @return array<string, string>
     */
    public static function parse(string $path, string $requestUri = '/'): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException('OpenCart config file not found: ' . $path);
        }

        $key = $path . '|' . $requestUri;

        return self::$parsed[$key] = self::$parsed[$key] ?? (self::execute($path, $requestUri) ?: self::read($path));
    }

    /**
     * @return array<string, string>
     */
    private static function execute(string $path, string $requestUri): array
    {
        if (!function_exists('proc_open')) {
            return [];
        }

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', self::DUMP, '--', $path, $requestUri],
            [1 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return [];
        }

        $constants = json_decode((string) stream_get_contents($pipes[1]), true);
        proc_close($process);

        return is_array($constants) ? array_map('strval', array_filter($constants, 'is_scalar')) : [];
    }

    /**
     * Constants whose value is not built from literals, known constants or __DIR__ are left out.
     *
     * @return array<string, string>
     */
    private static function read(string $path): array
    {
        $term = self::TERM;
        preg_match_all(
            "~\bdefine\s*\(\s*(['\"])(\w+)\\1\s*,\s*((?:{$term}\s*\.\s*)*{$term})\s*\)~i",
            php_strip_whitespace($path),
            $definitions,
            PREG_SET_ORDER
        );

        $constants = [];
        foreach ($definitions as $definition) {
            preg_match_all("~{$term}~i", $definition[3], $terms);
            $values = array_map(static function (string $term) use ($constants, $path): ?string {
                return self::resolve($term, $constants, $path);
            }, $terms[0]);

            if (!in_array(null, $values, true)) {
                $constants[$definition[2]] = implode('', $values);
            }
        }

        return $constants;
    }

    /**
     * Find the admin config.php, including in stores that renamed the admin directory.
     */
    public static function findAdmin(string $root): ?string
    {
        $root = rtrim($root, '/\\');
        if (is_file($root . '/admin/config.php')) {
            return $root . '/admin/config.php';
        }

        // Recognise the directory by its files, so that unrelated config.php files are never executed.
        foreach (glob(GlobPath::escape($root) . '/*/controller/user/user.php') ?: [] as $controller) {
            $path = dirname($controller, 3) . '/config.php';
            if (is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $constants
     */
    private static function resolve(string $term, array $constants, string $path): ?string
    {
        if ($term[0] === "'" || $term[0] === '"') {
            return (string) preg_replace('~\\\\([\\\\\'"])~', '$1', substr($term, 1, -1));
        }

        if (ctype_digit($term)) {
            return $term;
        }

        switch (strtolower((string) preg_replace('~\s+~', '', $term))) {
            case 'true':
                return '1';
            case 'false':
                return '';
            case '__dir__':
            case 'dirname(__file__)':
                return dirname($path);
            case 'dirname(__dir__)':
                return dirname($path, 2);
            default:
                return $constants[$term] ?? null;
        }
    }
}
