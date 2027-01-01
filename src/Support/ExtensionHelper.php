<?php

namespace OpenCart\CLI\Support;

/**
 * Shared helpers for OpenCart extension table operations.
 */
class ExtensionHelper
{
    /**
     * Resolve an extension identifier into a type/code pair.
     *
     * Supports "type:code" input or an existing enabled code lookup. OpenCart 4 also accepts
     * "package:type:code", where the package is the directory below extension/.
     *
     * @param object $db
     * @param string $table
     * @param string $identifier
     * @return array<string, string>|null
     */
    public static function resolveTypeAndCode($db, $table, $identifier)
    {
        $identifier = trim($identifier);

        if (substr_count($identifier, ':') === 2 && self::hasPackageColumn($db, $table)) {
            [$package, $type, $code] = array_map('trim', explode(':', $identifier));

            return $package !== '' && $type !== '' && $code !== ''
                ? ['extension' => $package, 'type' => $type, 'code' => $code]
                : null;
        }

        if (strpos($identifier, ':') !== false) {
            [$type, $code] = explode(':', $identifier, 2);
            $type = trim($type);
            $code = trim($code);

            if ($type !== '' && $code !== '') {
                return [
                    'type' => $type,
                    'code' => $code,
                ];
            }
        }

        $escapedCode = $db->escape($identifier);
        $result = $db->query("SELECT type, code FROM {$table} WHERE code = '{$escapedCode}' LIMIT 1");

        if ($result && $result->num_rows > 0) {
            return [
                'type' => $result->row['type'],
                'code' => $result->row['code'],
            ];
        }

        return null;
    }

    /**
     * @param object $db
     */
    public static function hasPackageColumn($db, string $table): bool
    {
        $result = $db->query("SHOW COLUMNS FROM {$table} LIKE 'extension'");

        return $result && $result->num_rows > 0;
    }

    /**
     * Find the only OpenCart 4 package that ships the given extension.
     */
    public static function findPackage(string $extensionDir, string $type, string $code): ?string
    {
        $path = "{$type}/{$code}.php";
        $files = glob(GlobPath::escape($extensionDir) . '*/admin/controller/' . GlobPath::escape($path)) ?: [];

        return count($files) === 1 ? basename(dirname($files[0], 4)) : null;
    }

    /**
     * List the OpenCart 4 packages with an enabled row for the target.
     *
     * @param object $db
     * @param array<string, string> $target
     * @return string[]
     */
    public static function enabledPackages($db, string $table, array $target): array
    {
        $result = $db->query(
            "SELECT DISTINCT extension FROM {$table} WHERE " . self::conditions($db, $target, ' AND ')
        );

        return array_column($result->rows, 'extension');
    }

    /**
     * @param object $db
     * @param array<string, string> $target
     */
    public static function exists($db, string $table, array $target): bool
    {
        $result = $db->query(
            "SELECT extension_id FROM {$table} WHERE " . self::conditions($db, $target, ' AND ') . " LIMIT 1"
        );

        return $result && $result->num_rows > 0;
    }

    /**
     * @param object $db
     * @param array<string, string> $target
     */
    public static function conditions($db, array $target, string $separator): string
    {
        $conditions = [];
        foreach ($target as $column => $value) {
            $conditions[] = $column . " = '" . $db->escape($value) . "'";
        }

        return implode($separator, $conditions);
    }
}
