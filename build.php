#!/usr/bin/php
<?php

$pharFile = 'batch-encoder.phar';

// Cleanup: Remove old build if it exists
if (file_exists($pharFile)) {
    unlink($pharFile);
}

// Initialize Phar
$phar = new Phar($pharFile);

// Add entry point and class files
$phar->addFile('run.php');
$phar->addFile('classes/BatchEncoder.php');
$phar->addFile('classes/Config.php');
$phar->addFile('classes/Console.php');
$phar->addFile('classes/InfoScan.php');
$phar->addFile('classes/PathTools.php');
$phar->addFile('classes/Probe.php');
$phar->addFile('classes/Profiles.php');
$phar->addFile('classes/ScanDir.php');
$phar->addFile('classes/SourceCollector.php');
$phar->addFile('classes/WindowsSort.php');

// Exclude the build script itself
if (isset($phar['build.php'])) {
    unset($phar['build.php']);
}

// Set the "Stub"
$defaultStub = $phar->createDefaultStub('run.php');

// Add the shebang line so it runs directly on Linux/Mac/GitBash
$stub = "#!/usr/bin/php\n" . $defaultStub;

$phar->setStub($stub);

// Finalize
$phar->stopBuffering();

// Make executable (Unix/Linux/GitBash only)
chmod($pharFile, 0770);

echo "Build complete: $pharFile\n";

// Build a single-file bundle for the standalone executable. phpacker's micro
// runtime cannot read files from an appended phar when the executable runs
// from a UNC path, so the exe embeds plain PHP instead.
$bundleFiles = [
    'classes/Config.php',
    'classes/Profiles.php',
    'classes/Probe.php',
    'classes/ScanDir.php',
    'classes/WindowsSort.php',
    'classes/PathTools.php',
    'classes/Console.php',
    'classes/SourceCollector.php',
    'classes/InfoScan.php',
    'classes/BatchEncoder.php',
    'run.php',
];

$bundle = "<?php\n\n";
foreach ($bundleFiles as $file) {
    $code = file_get_contents($file);
    $openTag = strpos($code, '<?php');
    if ($openTag === false) {
        throw new Exception("No PHP opening tag found in {$file}");
    }
    $bundle .= substr($code, $openTag + 5) . "\n";
}

$bundlePath = 'build/batch-encoder.php';
if (!is_dir(dirname($bundlePath)) && !mkdir(dirname($bundlePath), 0777, true)) {
    throw new Exception("Failed to create build directory");
}
if (file_put_contents($bundlePath, $bundle) === false) {
    throw new Exception("Failed to write {$bundlePath}");
}
echo "Bundle complete: {$bundlePath}\n";
