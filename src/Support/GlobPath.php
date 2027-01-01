<?php

namespace OpenCart\CLI\Support;

class GlobPath
{
    /**
     * Make a directory name literal inside a glob() pattern, for example a store in "shop[1]".
     */
    public static function escape(string $path): string
    {
        return (string) preg_replace('~[*?[]~', '[$0]', $path);
    }
}
