<?php

namespace OpenCart\CLI\Support;

class OpenCartRuntime
{
    public const SCOPE_ADMIN = 'admin';
    public const SCOPE_CATALOG = 'catalog';

    /**
     * @var string
     */
    protected $openCartRoot;

    /**
     * @var string
     */
    protected $scope;

    /**
     * @var array<string, mixed>
     */
    protected $config;

    /**
     * @var object|null
     */
    protected $registry;

    /**
     * @var object|null
     */
    private $database;

    /**
     * @var array<string, mixed>|null
     */
    private $definitionCache;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(string $openCartRoot, string $scope, array $config)
    {
        $this->openCartRoot = rtrim($openCartRoot, '/\\');
        $this->scope = $scope;
        $this->config = $config;
    }

    /**
     * @return object
     */
    public function registry()
    {
        if ($this->registry !== null) {
            return $this->registry;
        }

        $this->loadCoreClasses();
        $this->defineConstants();

        $registry = new \Registry();
        $config = new \Config();

        foreach ($this->loadDefaultConfig() as $key => $value) {
            $config->set($key, $value);
        }

        foreach ($this->loadScopeConfig() as $key => $value) {
            $config->set($key, $value);
        }

        $config->set('db_engine', $this->config['db_driver']);
        $config->set('db_hostname', $this->config['db_hostname']);
        $config->set('db_username', $this->config['db_username']);
        $config->set('db_password', $this->config['db_password']);
        $config->set('db_database', $this->config['db_database']);
        $config->set('db_port', (int) $this->config['db_port']);
        $config->set('cache_engine', 'file');
        $config->set('cache_expire', 3600);
        $registry->set('config', $config);

        /** @phpstan-ignore-next-line OpenCart defines its own global Event runtime class. */
        $registry->set('event', new \Event($registry));
        $registry->set('db', $this->database());
        $registry->set('cache', new \Cache($config->get('cache_engine'), (int) $config->get('cache_expire')));
        $registry->set('request', $this->prepareRequest(new \Request()));
        $registry->set('response', new \stdClass());
        $registry->set('session', (object) ['data' => []]);

        $loader = new OpenCartModelLoader($registry, $this->getApplicationDir(), $this->getSystemDir());
        $registry->set('load', $loader);

        $this->loadSettings($registry);
        $this->configureLanguage($registry);

        $this->registry = $registry;

        return $this->registry;
    }

    /**
     * @return object
     */
    public function database()
    {
        if ($this->database !== null) {
            return $this->database;
        }

        $this->defineConstants();
        $this->database = OpenCartDatabase::connect($this->getSystemDir(), $this->config);

        return $this->database;
    }

    /**
     * @return mixed
     */
    public function model(string $route)
    {
        $registry = $this->registry();
        $registry->get('load')->model($route);

        return $registry->get('model_' . str_replace('/', '_', $route));
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefinitionConstants(): array
    {
        if ($this->definitionCache !== null) {
            return $this->definitionCache;
        }

        $admin = ConfigFile::findAdmin($this->openCartRoot) ?: $this->openCartRoot . '/admin/config.php';
        $this->definitionCache = [
            'catalog' => ConfigFile::parse($this->openCartRoot . '/config.php'),
            'admin' => ConfigFile::parse($admin, '/' . basename(dirname($admin)) . '/'),
        ];

        return $this->definitionCache;
    }

    public function getSystemDir(): string
    {
        return $this->directory($this->scope, 'DIR_SYSTEM', $this->openCartRoot . '/system/');
    }

    public function getOpenCartRoot(): string
    {
        return $this->openCartRoot;
    }

    public function getDatabasePrefix(): string
    {
        return (string) $this->config['db_prefix'];
    }

    public function getApplicationDir(): string
    {
        return $this->directory($this->scope, 'DIR_APPLICATION', $this->openCartRoot . '/' . $this->scope . '/');
    }

    public function getAdminDir(): string
    {
        return $this->directory('admin', 'DIR_APPLICATION', $this->openCartRoot . '/admin/');
    }

    public function getCatalogDir(): string
    {
        return $this->directory('catalog', 'DIR_APPLICATION', $this->openCartRoot . '/catalog/');
    }

    public function getExtensionDir(): string
    {
        return $this->directory('catalog', 'DIR_EXTENSION', $this->openCartRoot . '/extension/');
    }

    public function getLanguageDir(): string
    {
        return $this->directory($this->scope, 'DIR_LANGUAGE', $this->getApplicationDir() . 'language/');
    }

    public function getCacheDir(): string
    {
        return $this->directory('catalog', 'DIR_CACHE', $this->openCartRoot . '/system/storage/cache/');
    }

    /**
     * OpenCart 4 writes modified files to an "ocmod" extension instead of a storage directory.
     */
    public function getModificationDir(): string
    {
        $fallback = isset($this->getDefinitionConstants()['catalog']['DIR_EXTENSION'])
            ? $this->getExtensionDir() . 'ocmod/'
            : $this->openCartRoot . '/system/storage/modification/';

        return $this->directory('catalog', 'DIR_MODIFICATION', $fallback);
    }

    public function getLogsDir(): string
    {
        return $this->directory('catalog', 'DIR_LOGS', $this->openCartRoot . '/system/storage/logs/');
    }

    private function directory(string $scope, string $constant, string $fallback): string
    {
        $value = $this->getDefinitionConstants()[$scope][$constant] ?? '';

        return $value !== '' ? rtrim((string) preg_replace('~(?<!^)/{2,}~', '/', $value), '/\\') . '/' : $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDefaultConfig(): array
    {
        $_ = [];
        require $this->getSystemDir() . 'config/default.php';

        return $_;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadScopeConfig(): array
    {
        $this->defineScopeConstants();

        $_ = [];
        require $this->getSystemDir() . 'config/' . $this->scope . '.php';

        return $_;
    }

    protected function defineScopeConstants(): void
    {
        foreach ($this->getDefinitionConstants()[$this->scope] as $name => $value) {
            if (!defined($name)) {
                define($name, $value);
            }
        }
    }

    private function loadCoreClasses(): void
    {
        static $loaded = false;

        if ($loaded) {
            return;
        }

        $systemDir = $this->getSystemDir();

        require_once $systemDir . 'engine/model.php';
        require_once $systemDir . 'engine/proxy.php';
        require_once $systemDir . 'engine/registry.php';
        require_once $systemDir . 'engine/event.php';
        require_once $systemDir . 'engine/action.php';
        require_once $systemDir . 'library/config.php';
        require_once $systemDir . 'library/cache.php';
        require_once $systemDir . 'library/cache/file.php';
        require_once $systemDir . 'library/request.php';
        require_once $systemDir . 'helper/general.php';
        require_once $systemDir . 'helper/utf8.php';

        $loaded = true;
    }

    protected function defineConstants(): void
    {
        if (!defined('DB_PREFIX')) {
            define('DB_PREFIX', $this->config['db_prefix']);
        }

        if (!defined('DIR_SYSTEM')) {
            define('DIR_SYSTEM', $this->getSystemDir());
        }

        if (!defined('DIR_CACHE')) {
            define('DIR_CACHE', $this->getCacheDir());
        }
    }

    /**
     * @param object $request
     * @return object
     */
    protected function prepareRequest($request)
    {
        $request->server['REMOTE_ADDR'] = $request->server['REMOTE_ADDR'] ?? '127.0.0.1';
        $request->server['HTTPS'] = $request->server['HTTPS'] ?? false;
        $request->server['HTTP_HOST'] = $request->server['HTTP_HOST'] ?? 'localhost';
        $request->server['PHP_SELF'] = $request->server['PHP_SELF'] ?? '/index.php';
        $request->server['REQUEST_URI'] = $request->server['REQUEST_URI'] ?? '/';
        $request->server['HTTP_ACCEPT_LANGUAGE'] = $request->server['HTTP_ACCEPT_LANGUAGE'] ?? 'en-GB,en;q=0.9';

        return $request;
    }

    protected function loadSettings($registry): void
    {
        $db = $registry->get('db');
        $config = $registry->get('config');
        $prefix = $this->getDatabasePrefix();
        $storeId = 0;

        $sql = "SELECT * FROM `" . $prefix . "setting` WHERE store_id = '0'";
        if ($this->scope === self::SCOPE_CATALOG) {
            $sql = "SELECT * FROM `" . $prefix . "setting` WHERE store_id = '0' "
                . "OR store_id = '" . (int) $storeId . "' ORDER BY store_id ASC";
        }

        $query = $db->query($sql);
        foreach ($query->rows as $setting) {
            if (!$setting['serialized']) {
                $config->set($setting['key'], $setting['value']);
            } else {
                $config->set($setting['key'], json_decode($setting['value'], true));
            }
        }

        if ($this->scope === self::SCOPE_CATALOG) {
            $config->set('config_store_id', $storeId);
            if (!$config->get('config_url')) {
                $definitions = $this->getDefinitionConstants();
                $config->set('config_url', $definitions['catalog']['HTTP_SERVER'] ?? '');
                $config->set('config_ssl', $definitions['catalog']['HTTPS_SERVER'] ?? '');
            }
        }

        if ($config->get('config_timezone')) {
            date_default_timezone_set($config->get('config_timezone'));
            $db->query("SET time_zone = '" . $db->escape(date('P')) . "'");
        }
    }

    private function configureLanguage($registry): void
    {
        $languageCode = $this->resolveLanguageCode($registry->get('config'));
        $language = new OpenCartLanguage($this->getLanguageDir(), $languageCode);
        $language->load($languageCode);
        $registry->set('language', $language);
        $this->setLanguageId($registry);
    }

    /**
     * The setting names differ between OpenCart 2 and 3, 4.0 and 4.1.
     *
     * @param object $config
     */
    protected function resolveLanguageCode($config): string
    {
        $keys = $this->scope === self::SCOPE_ADMIN
            ? ['config_language_admin', 'config_admin_language']
            : ['config_language_catalog', 'config_language'];

        return (string) ($config->get($keys[0]) ?: $config->get($keys[1]) ?: 'en-gb');
    }

    /**
     * @param object $registry
     */
    protected function setLanguageId($registry): void
    {
        $config = $registry->get('config');
        $db = $registry->get('db');
        $query = $db->query(
            "SELECT language_id FROM `" . $this->getDatabasePrefix() . "language` WHERE code = '"
            . $db->escape($this->resolveLanguageCode($config)) . "'"
        );

        if ($query->num_rows) {
            $config->set('config_language_id', (int) $query->row['language_id']);
        }
    }
}
