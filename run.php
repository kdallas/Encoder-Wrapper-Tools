#!/usr/bin/php
<?php

/*
USAGE EXAMPLES:
    Standard:   ./run.php --path="..." --prefix=Show  --video=2pass --resize=1280x720
    Dynamic:    ./run.php --path="..." --prefix=Movie --video=cqp   --q=18
    Cropping:   ./run.php --path="..." --prefix=Movie --video=cqp   --crop=0,140,0,140
    Recursive:  ./run.php --path="..." --prefix=Show  --recursive
    Scan:       ./run.php --path="..." --scan --recursive
    Scan CSV:   ./run.php --path="..." --scan --csv > files.csv
*/

// The packaged executable embeds this file in the .exe via PHP's micro SAPI.
// When the .exe lives on a UNC path (a mapped network drive counts), the phar
// stream wrapper reads entry offsets relative to the start of the executable,
// so class includes return machine code and PHP echoes it as inline output.
// Refuse to run rather than dumping pages of binary.
if (str_starts_with(__DIR__, 'phar:////')) {
    fwrite(STDERR, "Error: the standalone executable cannot run from a network share. Copy it and .env.yaml to a local drive and retry.\n");
    exit(1);
}

// Config resolves .env.yaml from this directory. In a plain run this is the
// project root; in the single-file exe it is the directory holding the exe.
if (!defined('APP_BASE_DIR')) {
    define('APP_BASE_DIR', __DIR__);
}

spl_autoload_register(function ($class_name) {
    // Classes live in classes/ next to this file — resolving against
    // __DIR__ means run.php works from any directory, not just the
    // project dir. Forward slashes are used because phar:// URLs are
    // slash-separated on every platform.
    include __DIR__ . '/classes/' . $class_name . '.php';
});

$app = new BatchEncoder($argv);
$app->run();
