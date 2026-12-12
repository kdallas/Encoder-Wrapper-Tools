<?php

class ScanDir
{
    private static $directories;
    private static $files;
    private static $ext_filter;
    private static $recursive;
    private static $onDirectory;
    private static $onWarning;

    // scan(dirpath::string|array, extensions::string|array, recursive::true|false)
    public static function scan()
    {
        // Initialize defaults
        self::$recursive = false;
        self::$directories = [];
        self::$files = [];
        self::$ext_filter = false;
        self::$onDirectory = null;
        self::$onWarning = null;

        // Check we have minimum parameters
        if (!$args = func_get_args()) {
            throw new Exception("Must provide a path string or array of path strings");
        }
        if (gettype($args[0]) != "string" && gettype($args[0]) != "array") {
            throw new Exception("Must provide a path string or array of path strings");
        }

        // Check if recursive scan | default action: no sub-directories
        if (isset($args[2]) && $args[2] == true) {
            self::$recursive = true;
        }

        // Optional per-directory callback (used for scan progress output).
        if (isset($args[3]) && is_callable($args[3])) {
            self::$onDirectory = $args[3];
        }

        // Optional unreadable-directory callback (used to route scan warnings).
        if (isset($args[4]) && is_callable($args[4])) {
            self::$onWarning = $args[4];
        }

        // Was a filter on file extensions included? | default action: return all file types
        if (isset($args[1])) {
            if (gettype($args[1]) == "array") {
                self::$ext_filter = array_map('strtolower', $args[1]);
            } elseif (gettype($args[1]) == "string") {
                self::$ext_filter[] = strtolower($args[1]);
            }
        }

        // Grab path(s)
        self::verifyPaths($args[0]);
        return self::$files;
    }

    private static function verifyPaths($paths)
    {
        $path_errors = [];
        if (gettype($paths) == "string") {
            $paths = [$paths];
        }

        foreach ($paths as $path) {
            if (is_dir($path)) {
                self::$directories[] = $path;
                $dirContents = self::find_contents($path);
            } else {
                $path_errors[] = $path;
            }
        }

        if ($path_errors) {
            throw new Exception("The following directories do not exist: " . implode(', ', $path_errors));
        }
    }

    // This is how we scan directories
    private static function find_contents($dir)
    {
        if (self::$onDirectory !== null) {
            (self::$onDirectory)($dir);
        }

        $result = [];
        $root = scandir($dir);
        if ($root === false) {
            if (self::$onWarning !== null) {
                (self::$onWarning)($dir);
            } else {
                echo "Warning: Could not read directory: {$dir}\n";
            }
            return [];
        }
        foreach ($root as $value) {
            if ($value === '.' || $value === '..') {
                continue;
            }
            if (is_file($dir . DIRECTORY_SEPARATOR . $value)) {
                if (!self::$ext_filter || in_array(strtolower(pathinfo($dir . DIRECTORY_SEPARATOR . $value, PATHINFO_EXTENSION)), self::$ext_filter)) {
                    self::$files[] = $result[] = $dir . DIRECTORY_SEPARATOR . $value;
                }
                continue;
            }
            if (self::$recursive) {
                foreach (self::find_contents($dir . DIRECTORY_SEPARATOR . $value) as $found) {
                    // The recursive call already appended $found to self::$files;
                    // only collect it here for this directory's return value.
                    $result[] = $found;
                }
            }
        }
        // Return required for recursive search
        return $result;
    }
}
