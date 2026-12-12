<?php

class InfoScan
{
    private $console;
    private $sources;

    public function __construct(Console $console, SourceCollector $sources)
    {
        $this->console = $console;
        $this->sources = $sources;
    }

    public function run($paths, $exts, $recursive, $csv)
    {
        $this->console->notice('Mode:', " Info Scan\n");

        $files = $this->sources->collect($paths, $exts, $recursive, [
            'onDir' => fn() => $this->console->dot(),
            'onDirEnd' => fn() => $this->console->progressText("\n"),
            'onWarning' => fn($dir) => $this->console->notice(
                'Warning:',
                " Could not read directory: {$dir}\n",
                '33',
            ),
            'onNotice' => [$this->console, 'notice'],
        ]);

        if (empty($files)) {
            throw new Exception("No valid files found in any provided paths.");
        }

        // Stable report order across multiple --path inputs (and no duplicates
        // when the same path is supplied twice).
        $files = array_values(array_unique($files));
        usort($files, ['WindowsSort', 'compare']);

        // Probe loop: collect one result object per file.
        $this->console->progressLabel('Probing:');
        $this->console->progressText(' ');
        $results = [];
        foreach ($files as $file) {
            $entry = new stdClass();
            $entry->path = $file;
            $entry->size = PathTools::fileSize($file, fn($name, $error) => $this->console->notice(
                'Warning:',
                " Could not read size of {$name} ({$error})\n",
                '33',
            ));

            try {
                $entry->probe = Probe::videoInfo($file);
            } catch (Exception $e) {
                // One unreadable file must not abort the whole report.
                $entry->probe = null;
            }

            $results[] = $entry;
            $this->console->dot();
        }
        $this->console->progressText("\n\n");

        $this->render($results, $paths, $recursive, $csv);
    }

    private function render(array $results, array $roots, $showFolder, $csv)
    {
        $rows = [];
        $folderWidth = strlen('Folder');
        $nameWidth = strlen('File');
        $sizeWidth = strlen('Size');
        $resWidth = strlen('Resolution');

        foreach ($results as $entry) {
            $sizeText = $entry->size === false ? 'unknown' : PathTools::humanSize($entry->size);

            if ($entry->probe === null) {
                $resText = 'unknown';
            } elseif ($entry->probe['width'] > 0 && $entry->probe['height'] > 0) {
                $resText = $entry->probe['width'] . 'x' . $entry->probe['height'];
            } else {
                $resText = 'no video';
            }

            $name = basename($entry->path);
            if ($showFolder) {
                $folder = $this->relativeFolder($entry->path, $roots);
                $rows[] = [$folder, $name, $sizeText, $resText];
                $folderWidth = max($folderWidth, strlen($folder));
            } else {
                $rows[] = [$name, $sizeText, $resText];
            }
            $nameWidth = max($nameWidth, strlen($name));
            $sizeWidth = max($sizeWidth, strlen($sizeText));
            $resWidth = max($resWidth, strlen($resText));
        }

        if ($csv) {
            $headers = $showFolder
                ? ['Folder', 'File', 'Size', 'Resolution']
                : ['File', 'Size', 'Resolution'];
            fwrite(STDOUT, $this->csvLine($headers));
            foreach ($rows as $row) {
                fwrite(STDOUT, $this->csvLine($row));
            }
            return;
        }

        if ($showFolder) {
            $header = sprintf(
                "  %-{$folderWidth}s  %-{$nameWidth}s  %{$sizeWidth}s  %s",
                'Folder',
                'File',
                'Size',
                'Resolution',
            );
            fwrite(STDOUT, $this->console->colorize($header, '1;33', STDOUT) . "\n");

            $separator = "  " . str_repeat('-', $folderWidth)
                . "  " . str_repeat('-', $nameWidth)
                . "  " . str_repeat('-', $sizeWidth)
                . "  " . str_repeat('-', $resWidth);
            fwrite(STDOUT, $this->console->colorize($separator, '2', STDOUT) . "\n");
            foreach ($rows as [$folder, $name, $sizeText, $resText]) {
                printf(
                    "  %-{$folderWidth}s  %-{$nameWidth}s  %{$sizeWidth}s  %s\n",
                    $folder,
                    $name,
                    $sizeText,
                    $resText,
                );
            }
            return;
        }

        $header = sprintf("  %-{$nameWidth}s  %{$sizeWidth}s  %s", 'File', 'Size', 'Resolution');
        fwrite(STDOUT, $this->console->colorize($header, '1;33', STDOUT) . "\n");

        $separator = "  " . str_repeat('-', $nameWidth)
            . "  " . str_repeat('-', $sizeWidth)
            . "  " . str_repeat('-', $resWidth);
        fwrite(STDOUT, $this->console->colorize($separator, '2', STDOUT) . "\n");

        foreach ($rows as [$name, $sizeText, $resText]) {
            printf("  %-{$nameWidth}s  %{$sizeWidth}s  %s\n", $name, $sizeText, $resText);
        }
    }

    /**
     * Folder relative to the matching --path directory (used in recursive scans).
     * Root-level files report "."; files not under a directory input fall back
     * to their full directory.
     */
    private function relativeFolder($file, array $roots)
    {
        $bestRoot = null;
        foreach ($roots as $input) {
            $root = rtrim($input, '/');
            if ($root === '' || strlen($root) >= strlen($file)) {
                continue;
            }
            if (strncasecmp($file, $root, strlen($root)) !== 0) {
                continue;
            }
            if ($file[strlen($root)] !== '/') {
                continue;
            }
            if ($bestRoot === null || strlen($root) > strlen($bestRoot)) {
                $bestRoot = $root;
            }
        }

        if ($bestRoot === null) {
            return str_replace('/', DIRECTORY_SEPARATOR, dirname($file));
        }

        $relative = substr($file, strlen($bestRoot) + 1);
        $folder = dirname($relative);

        return str_replace('/', DIRECTORY_SEPARATOR, $folder);
    }

    /**
     * Formats one CSV row, quoting only when the field needs it.
     */
    private function csvLine(array $fields)
    {
        $escaped = [];
        foreach ($fields as $field) {
            $field = (string) $field;
            if (strpbrk($field, ",\"\r\n") !== false) {
                $field = '"' . str_replace('"', '""', $field) . '"';
            }
            $escaped[] = $field;
        }
        return implode(',', $escaped) . "\n";
    }
}
