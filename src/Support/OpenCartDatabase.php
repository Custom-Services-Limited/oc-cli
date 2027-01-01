<?php

namespace OpenCart\CLI\Support;

/**
 * Opens a connection through the store's own database library.
 */
class OpenCartDatabase
{
    private const NAMESPACED_CLASS = 'Opencart\System\Library\DB';

    /**
     * @param array<string, mixed> $config
     * @return object
     */
    public static function connect(string $systemDir, array $config)
    {
        $driver = $config['db_driver'] ?: 'mysqli';
        $driverFile = $systemDir . 'library/db/' . $driver . '.php';

        if (!is_file($driverFile)) {
            throw new \RuntimeException('OpenCart database driver not found: ' . $driverFile);
        }

        require_once $systemDir . 'library/db.php';
        require_once $driverFile;

        $class = class_exists(self::NAMESPACED_CLASS, false) ? self::NAMESPACED_CLASS : 'DB';

        /** @phpstan-ignore-next-line The class and its parameters depend on the OpenCart version. */
        return new $class(
            $driver,
            (string) $config['db_hostname'],
            (string) $config['db_username'],
            (string) $config['db_password'],
            (string) $config['db_database'],
            (int) $config['db_port'],
            (string) ($config['db_ssl_key'] ?? ''),
            (string) ($config['db_ssl_cert'] ?? ''),
            (string) ($config['db_ssl_ca'] ?? '')
        );
    }
}
