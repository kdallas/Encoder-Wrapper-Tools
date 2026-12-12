<?php

/**
 * Resolves --path inputs into a flat list of media files.
 * Shared by the encode workflows and the info scan.
 *
 * Optional callbacks:
 *   onDir($dir)                    - each directory entered
 *   onDirEnd()                     - after a directory input finishes
 *   onWarning($dir)                - unreadable directory
 *   onNotice($label, $msg, $color) - scan progress notices
 */
class SourceCollector
{
    public function collect($paths, $srcExts = ['mkv', 'mp4'], $recursive = false, array $callbacks = [])
    {
        $files = [];
        $onNotice = $callbacks['onNotice'] ?? null;
        $onDir = $callbacks['onDir'] ?? null;
        $onDirEnd = $callbacks['onDirEnd'] ?? null;
        $onWarning = $callbacks['onWarning'] ?? null;

        foreach ($paths as $inputPath) {
            // Robust Check: Try Unix path first, then Windows path
            $existsFile = is_file($inputPath) || is_file(PathTools::toWin($inputPath));
            $existsDir  = is_dir($inputPath)  || is_dir(PathTools::toWin($inputPath));

            if ($existsFile) {
                $this->notice($onNotice, 'Source identified as Single File:', " {$inputPath}\n");
                $files[] = $inputPath;
            } elseif ($existsDir) {
                // Remove any trailing slashes since ScanDir adds DIRECTORY_SEPARATOR
                // Pass Windows-style path to the scanner to ensure UNC compatibility
                $scanPath = PathTools::toWin(rtrim($inputPath, ' /\\'));
                $this->notice(
                    $onNotice,
                    'Scanning:',
                    " {$scanPath} (Recursive: " . ($recursive ? 'ON' : 'OFF') . ")\n",
                );

                // ScanDir returns filenames/paths, which we then sanitize back to /
                $found = ScanDir::scan($scanPath, $srcExts, $recursive, $onDir, $onWarning);

                // ScanDir might return mixed slashes depending on OS; unify them here for safety.
                foreach (array_map(fn($p) => PathTools::sanitize($p, false), $found) as $file) {
                    $files[] = $file;
                }

                // End the per-directory progress line before the next input.
                if ($onDirEnd !== null) {
                    $onDirEnd();
                }
            } else {
                $this->notice($onNotice, 'Warning:', " Path not found: {$inputPath}\n", '33');
            }
        }

        return $files;
    }

    private function notice($onNotice, $label, $message, $color = '36')
    {
        if ($onNotice !== null) {
            $onNotice($label, $message, $color);
            return;
        }

        echo $label . $message;
    }
}
