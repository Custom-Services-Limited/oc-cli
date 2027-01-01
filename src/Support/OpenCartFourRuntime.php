<?php

namespace OpenCart\CLI\Support;

/**
 * Boots the namespaced OpenCart 4 engine and uses its own model loader.
 */
class OpenCartFourRuntime extends OpenCartRuntime
{
    /**
     * @return object
     */
    public function registry()
    {
        if ($this->registry !== null) {
            return $this->registry;
        }

        $this->defineConstants();
        $this->defineScopeConstants();

        $systemDir = $this->getSystemDir();
        require_once $systemDir . 'engine/autoloader.php';
        require_once $systemDir . 'engine/config.php';
        foreach (['general', 'utf8', 'validation'] as $helper) {
            if (is_file($systemDir . 'helper/' . $helper . '.php')) {
                require_once $systemDir . 'helper/' . $helper . '.php';
            }
        }

        $application = ucfirst($this->scope);
        $autoloader = $this->create('Engine\Autoloader');
        $autoloader->register('Opencart\\' . $application, $this->getApplicationDir());
        $autoloader->register('Opencart\Extension', $this->getExtensionDir());
        $autoloader->register('Opencart\System', $systemDir);

        $config = $this->create('Engine\Config');
        $config->addPath($systemDir . 'config/');
        $config->load('default');
        $config->load($this->scope);
        $config->set('application', $application);
        date_default_timezone_set($config->get('date_timezone') ?: 'UTC');

        $registry = $this->create('Engine\Registry');
        $registry->set('autoloader', $autoloader);
        $registry->set('config', $config);
        $registry->set('log', $this->create('Library\Log', 'error.log'));
        $registry->set('event', $this->create('Engine\Event', $registry));
        $registry->set('db', $this->database());
        $registry->set('cache', $this->create('Library\Cache', 'file', 3600));
        $registry->set('request', $this->prepareRequest($this->create('Library\Request')));
        $registry->set('response', new \stdClass());
        $registry->set('session', (object) ['data' => []]);
        if (class_exists('Opencart\System\Engine\Factory')) {
            $registry->set('factory', $this->create('Engine\Factory', $registry));
        }
        $registry->set('load', $this->create('Engine\Loader', $registry));

        $this->loadSettings($registry);
        $this->registerExtensions($autoloader, $application);

        $language = $this->create('Library\Language', $this->resolveLanguageCode($config));
        $language->addPath($this->getLanguageDir());
        $language->load('default');
        $registry->set('language', $language);
        $this->setLanguageId($registry);

        return $this->registry = $registry;
    }

    /**
     * @return mixed
     */
    public function model(string $route)
    {
        // OpenCart 4.1 edits products with a model that only its admin controller loads.
        if ($route === 'catalog/product') {
            parent::model('design/seo_url');
        }

        return parent::model($route);
    }

    /**
     * Order totals and fraud checks load their models from these extension directories.
     *
     * @param object $autoloader
     */
    private function registerExtensions($autoloader, string $application): void
    {
        $extensions = $this->database()->query(
            "SELECT DISTINCT `extension` FROM `" . $this->getDatabasePrefix() . "extension`"
        );

        foreach ($extensions->rows as $row) {
            $directory = $this->getExtensionDir() . $row['extension'];
            $namespace = str_replace(['_', '/'], ['', '\\'], ucwords((string) $row['extension'], '_/'));
            $autoloader->register(
                'Opencart\\' . $application . '\Model\Extension\\' . $namespace,
                $directory . '/' . $this->scope . '/model/'
            );
            $autoloader->register(
                'Opencart\System\Library\Extension\\' . $namespace,
                $directory . '/system/library/'
            );
        }
    }

    /**
     * @param mixed ...$arguments
     * @return object
     */
    private function create(string $class, ...$arguments)
    {
        $class = 'Opencart\System\\' . $class;

        return new $class(...$arguments);
    }
}
