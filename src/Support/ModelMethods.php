<?php

namespace OpenCart\CLI\Support;

/**
 * OpenCart 4 renamed many model methods, for example getOrderProducts() to getProducts().
 */
class ModelMethods
{
    /**
     * Return the first method the model offers. OpenCart proxies expose methods as properties.
     */
    public static function find(object $model, string ...$names): ?string
    {
        foreach ($names as $name) {
            if (method_exists($model, $name) || isset($model->{$name})) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param string[] $names
     * @param mixed ...$arguments
     * @return mixed
     */
    public static function call(object $model, array $names, ...$arguments)
    {
        $method = self::find($model, ...$names);
        if ($method === null) {
            throw new \RuntimeException('This OpenCart version has none of: ' . implode(', ', $names) . '.');
        }

        return $model->{$method}(...$arguments);
    }
}
