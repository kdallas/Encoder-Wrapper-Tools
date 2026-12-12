<?php

class BatchEncoder
{
    // Inputs
    private $pathInputs = [];
    private $prefixInput = "";
    private $customMuxFile = "";
    private $customPropsFile = "";
    private $titleInput = null;
    private $recursive = false;
    private $scanMode = false;      // --scan: report media info instead of generating scripts
    private $scanExtensions = null; // --ext=mkv,mp4: override the scan extension filter
    private $csvMode = false;       // --csv: emit scan results as CSV instead of a table
    private $colorSupport = [];     // Lazily computed ANSI support per stream (stdout/stderr)
    private $noColor = false;       // --no-color/--no-colour: force ANSI output off
    private $skipSizeBytes = 0;      // Files smaller than this are skipped (0 = disabled)
    private $vidOnly = false;        // --vid-only: rescue skip-size matches, skip VIDEO encode (mux source video)
    private $audOnly = false;        // --aud-only: rescue skip-size matches, skip AUDIO encode (mux source audio)
    private $skipMatchedPaths = [];  // Full paths of files rescued by the --skip-size filter (partial-encode set)

    // Track Selection Inputs
    private $audioLangs = [];  // e.g. ['eng', 'jpn']
    private $defaultLang = ""; // e.g. 'eng'
    private $audioTrackBitrates = []; // Per-track overrides: source stream index => bitrate|copy
    private $forcePromptDefault = false; // --prompt-default: prompt even without a TTY

    // Paths
    private $wrkPath = ""; // Destination for .h265/.opus/.mkv files
    private $jobPath = ""; // Destination for .ps1 files

    // Profiles & Modifiers
    private $videoProfileKey = "default";
    private $audioProfileKey = "default";
    private $resizeInput = "";
    private $cropInput = "";
    private $vppInput = "";
    private $extraArgs = [];

    // Calculated Options
    private $finalVidOptions = "";
    private $finalAudOptions = "";

    /**
     * Flags that require a "=value". A bare "--flag" would otherwise fall through to
     * the dynamic-args catch-all and be silently handed to NVEncC as a boolean switch.
     * Values are example usages, shown in the error message.
     */
    private const VALUE_FLAGS = [
        '--path'         => '--path="D:/Media/Show"',
        '--prefix'       => '--prefix=MyShow',
        '--custom-mux'   => '--custom-mux="mux-params.txt"',
        '--custom-props' => '--custom-props="props.txt"',
        '--langs'        => '--langs=eng,jpn',
        '--default-lang' => '--default-lang=eng',
        '--audio-track'  => '--audio-track=2:128k',
        '--out-path'     => '--out-path="R:/temp-stuff/_encodes/"',
        '--job-path'     => '--job-path="./output/"',
        '--video'        => '--video=2pass',
        '--audio'        => '--audio=opus-5.1',
        '--resize'       => '--resize=1920x1080',
        '--crop'         => '--crop=0,140,0,140',
        '--vpp'          => '--vpp=deband',
        '--title'        => '--title="My Show" (or --title="" to strip the title)',
        '--skip-size'    => '--skip-size=500MB',
        '--ext'          => '--ext=mkv,mp4',
    ];

    /**
     * Boolean flags. A "=value" form is rejected so it cannot silently fall
     * through to the NVEncC dynamic-args catch-all.
     */
    private const BOOLEAN_FLAGS = [
        '--scan',
        '--csv',
        '--no-color',
        '--no-colour',
        '--recursive',
        '--vid-only',
        '--aud-only',
        '--prompt-default',
    ];

    public function __construct($argv)
    {
        try {
            // Initialize Defaults (Sanitized immediately)
            $this->wrkPath = $this->sanitizePath(Config::get('DEFAULT_WRK_PATH'), true);
            $this->jobPath = $this->sanitizePath(Config::get('DEFAULT_JOB_PATH'), true);

            $this->parseArguments($argv);
            $this->validateInputs();

            // Only resolve profiles if NOT scanning and NOT doing a custom job
            if ($this->scanMode) {
                $this->info('Mode:', " Info Scan\n");
            } elseif (empty($this->customMuxFile) && empty($this->customPropsFile)) {
                $this->resolveProfiles();
            } else {
                echo "Mode: Custom Job (skipping profile resolution)\n";
                if ($this->customMuxFile) {
                    echo "Type: Mux Passthrough ({$this->customMuxFile})\n";
                }
                if ($this->customPropsFile) {
                    echo "Type: Property Edit ({$this->customPropsFile})\n";
                }
                echo "Output Path (Work): {$this->wrkPath}\n";
                echo "Output Path (Jobs): {$this->jobPath}\n\n";
            }
        } catch (Exception $e) {
            fwrite($this->csvMode ? STDERR : STDOUT, "Error: " . $e->getMessage() . "\n");
            exit(1);
        }
    }

    public function run()
    {
        try {
            // Info scan: report media details to stdout instead of generating scripts.
            if ($this->scanMode) {
                $this->runScan();
                return;
            }

            // Group files by normalized filename (e.g. "S01E01" -> [Path1, Path2])
            $fileSets = $this->scanAndGroupTargets();

            if (!empty($this->customMuxFile)) {
                // 1. Custom Mux Workflow (Merging multiple inputs)
                $this->generateCustomMuxFiles($fileSets);
            } elseif (!empty($this->customPropsFile)) {
                // 2. Custom Props Workflow (Copy + Edit)
                // Flatten the groups: We only edit the first file found for each name
                $flatList = [];
                foreach ($fileSets as $key => $paths) {
                    $flatList[] = $paths[0];
                }
                $this->generateCustomPropsFiles($flatList);
            } else {
                // 3. Standard Encode Workflow
                $flatList = [];
                foreach ($fileSets as $key => $paths) {
                    $flatList[] = $paths[0];
                }
                $this->generateBatchFiles($flatList);
            }

        } catch (Exception $e) {
            fwrite($this->csvMode ? STDERR : STDOUT, "Error: " . $e->getMessage() . "\n");
            exit(1);
        }
    }

    /**
     * CENTRAL PATH CLEANER
     * Converts everything to Forward Slashes (/) for internal consistency
     * and Git Bash compatibility.
     */
    private function sanitizePath($path, $isDir = false)
    {
        // Unify Slashes to /
        $clean = str_replace('\\', '/', $path);

        // Remove surrounding quotes (Single or Double)
        $clean = trim($clean, ' "\'');

        // Fix Git Bash "Drive Letter" paths (e.g., /c/Windows -> C:/Windows)
        // Only apply if it looks like a drive path, NOT a UNC path (//Server)
        if (!str_starts_with($clean, '//') && preg_match('/^\/([a-zA-Z])\/(.*)/', $clean, $matches)) {
            $drive = strtoupper($matches[1]);
            $clean = $drive . ':/' . $matches[2];
        }

        $pharPath = Phar::running(false);

        // Force Absolute Path (Critical for Phar)
        // If path does not start with '/' (Unix/Root) and does not match 'C:/' (Win)
        if ($pharPath && !str_starts_with($clean, '/') && !preg_match('/^[a-zA-Z]:\//', $clean)) {
            // It is relative. Prepend the Current Working Directory.
            $cwd = str_replace('\\', '/', getcwd());
            $clean = rtrim($cwd, '/') . '/' . $clean;
        }

        // Trailing Slash Logic (only for directories)
        // We use a robust check: is_dir(Unix) OR is_dir(Win)
        if (!$isDir) {
            $isDir = is_dir($clean) || is_dir($this->toWinPath($clean));
        }

        if ($isDir && !str_ends_with($clean, '/')) {
            $clean .= '/';
        }

        if (!$isDir && str_ends_with($clean, '/')) {
            $clean = rtrim($clean, '/');
        }

        return $clean;
    }

    /**
     * OUTPUT HELPER
     * Converts internal forward slashes to Windows backslashes
     * Used for: .ps1 generation, UNC file checks, and FFmpeg commands.
     */
    private function toWinPath($path)
    {
        return str_replace('/', '\\', $path);
    }

    /**
     * Quotes a value for safe interpolation into a generated PowerShell script.
     * Single-quoted PowerShell strings do not expand $ or backticks; embedded
     * single quotes are doubled.
     */
    private function psQuote($value)
    {
        $value = str_replace("'", "''", (string) $value);
        // PowerShell passes the single-quoted string as one native argument, but the
        // Windows CRT parser still treats embedded double quotes as delimiters, so
        // escape them for native tools (ffmpeg, mkvmerge).
        $value = str_replace('"', '\\"', $value);
        return "'" . $value . "'";
    }

    private function parseArguments($argv)
    {
        // Env Var Check (Legacy support for single path)
        $envPath = getenv('BATCH_PATH');
        if ($envPath !== false && !empty($envPath)) {
            $this->pathInputs[] = $this->sanitizePath($envPath, false);
            echo "Input Source: Loaded from BATCH_PATH environment variable.\n";
        }

        for ($i = 1; $i < count($argv); $i++) {
            $arg = $argv[$i];

            if (str_starts_with($arg, '--path=')) {
                $raw = substr($arg, 7);
                // Stitch spaces if path was unquoted
                for ($j = $i + 1; $j < count($argv); $j++) {
                    if (str_starts_with($argv[$j], '-')) {
                        break;
                    }
                    $raw .= " " . $argv[$j];
                    $i++;
                }
                // Sanitize immediately (False for $isDir, because it might be a file), then add to array
                $this->pathInputs[] = $this->sanitizePath($raw, false);
            } elseif (str_starts_with($arg, '--custom-mux=')) {
                $this->customMuxFile = $this->sanitizePath(substr($arg, 13), false);
            } elseif (str_starts_with($arg, '--custom-props=')) {
                $this->customPropsFile = $this->sanitizePath(substr($arg, 15), false);
            } elseif (str_starts_with($arg, '--prefix=')) {
                $this->prefixInput = substr($arg, 9);
                for ($j = $i + 1; $j < count($argv); $j++) {
                    if (str_starts_with($argv[$j], '-')) {
                        break;
                    }
                    $this->prefixInput .= " " . $argv[$j];
                    $i++;
                }
            }
            // Audio Lang Selection
            elseif (str_starts_with($arg, '--langs=')) {
                $this->audioLangs = array_map('strtolower', explode(',', substr($arg, 8)));
            }
            // Default Lang Selection
            elseif (str_starts_with($arg, '--default-lang=')) {
                $this->defaultLang = strtolower(substr($arg, 15));
            }
            // Per-track audio overrides, keyed by source stream index.
            // array_replace (not array_merge) so integer track indexes are preserved.
            elseif (str_starts_with($arg, '--audio-track=')) {
                $this->audioTrackBitrates = array_replace(
                    $this->audioTrackBitrates,
                    $this->parseTrackBitrates(substr($arg, 14)),
                );
            } elseif (str_starts_with($arg, '--out-path=')) {
                // User override for Work Path -> Force Dir
                $this->wrkPath = $this->sanitizePath(substr($arg, 11), true);
            } elseif (str_starts_with($arg, '--job-path=')) {
                // User override for Job Path -> Force Dir
                $this->jobPath = $this->sanitizePath(substr($arg, 11), true);
            } elseif (str_starts_with($arg, '--video=')) {
                $this->videoProfileKey = substr($arg, 8);
            } elseif (str_starts_with($arg, '--audio=')) {
                $this->audioProfileKey = substr($arg, 8);
            } elseif (str_starts_with($arg, '--resize=')) {
                $this->resizeInput = substr($arg, 9);
            } elseif (str_starts_with($arg, '--crop=')) {
                $this->cropInput = substr($arg, 7);
            } elseif (str_starts_with($arg, '--vpp=')) {
                $this->vppInput = substr($arg, 6);
            } elseif (str_starts_with($arg, '--title=')) {
                // " --title=" results in empty string, effectively removing it
                $this->titleInput = substr($arg, 8);
            } elseif (str_starts_with($arg, '--skip-size=')) {
                $this->skipSizeBytes = $this->parseSizeArg(substr($arg, 12));
            } elseif ($arg === '--vid-only') {
                $this->vidOnly = true;
            } elseif ($arg === '--aud-only') {
                $this->audOnly = true;
            } elseif ($arg === '--prompt-default') {
                $this->forcePromptDefault = true;
            } elseif ($arg === '--scan') {
                $this->scanMode = true;
            } elseif (str_starts_with($arg, '--ext=')) {
                $exts = [];
                foreach (explode(',', substr($arg, 6)) as $ext) {
                    $ext = ltrim(strtolower(trim($ext)), '.');
                    if ($ext === '') {
                        continue;
                    }
                    if (!preg_match('/^[a-z0-9]+$/', $ext)) {
                        throw new Exception("Invalid extension '{$ext}' in --ext. Use letters/digits only, e.g. --ext=mkv,mp4");
                    }
                    $exts[] = $ext;
                }
                if (empty($exts)) {
                    throw new Exception("--ext requires at least one extension. Example: --ext=mkv,mp4");
                }
                $this->scanExtensions = array_values(array_unique(
                    array_merge($this->scanExtensions ?? [], $exts),
                ));
            } elseif ($arg === '--recursive') {
                $this->recursive = true;
            } elseif ($arg === '--csv') {
                $this->csvMode = true;
            } elseif ($arg === '--no-color' || $arg === '--no-colour') {
                $this->noColor = true;
            } elseif (isset(self::VALUE_FLAGS[$arg])) {
                // Caught before the catch-all so a value-less flag fails loudly
                throw new Exception("{$arg} requires a value. Example: " . self::VALUE_FLAGS[$arg]);
            } elseif (preg_match('/^(--[a-z-]+)=/', $arg, $boolMatch) && in_array($boolMatch[1], self::BOOLEAN_FLAGS, true)) {
                // Boolean flags take no value; reject instead of leaking to NVEncC.
                throw new Exception("{$boolMatch[1]} does not take a value. Use {$boolMatch[1]} on its own.");
            } elseif (str_starts_with($arg, '--')) {
                // Dynamic args (e.g. --q=20)
                $cleanArg = substr($arg, 2);
                $parts = explode('=', $cleanArg, 2);
                $this->extraArgs[$parts[0]] = $parts[1] ?? true;
            }
        }
    }

    /**
     * HELPER: Parses a human-readable size (e.g. "500MB", "1.5GB") into bytes.
     * Note: MB/GB are treated as binary units (MiB = 1024^2, GiB = 1024^3).
     */
    private function parseSizeArg($raw)
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(mb|gb)$/i', $raw, $m)) {
            throw new Exception("Invalid --skip-size value '{$raw}'. Expected format: e.g. --skip-size=500MB or --skip-size=1GB");
        }
        $bytes = (float) $m[1] * (strtolower($m[2]) === 'gb' ? 1024 ** 3 : 1024 ** 2);
        return (int) round($bytes);
    }

    /**
     * HELPER: Parses --audio-track values: comma-separated
     * "<source-index>:<bitrate|copy>" entries (e.g. "1:copy,2:128k").
     * Later entries for the same index win.
     */
    private function parseTrackBitrates($raw)
    {
        $parsed = [];
        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            if (!preg_match('/^(\d+):(copy|[0-9]+(?:\.[0-9]+)?[kKmM]?)$/i', $pair, $m)) {
                throw new Exception(
                    "Invalid --audio-track entry '{$pair}'. "
                    . "Expected <track-index>:<bitrate|copy>, e.g. --audio-track=2:128k or 1:copy",
                );
            }
            $parsed[intval($m[1])] = strcasecmp($m[2], 'copy') === 0 ? 'copy' : $m[2];
        }
        if (empty($parsed)) {
            throw new Exception("--audio-track requires at least one <track-index>:<bitrate|copy> entry.");
        }
        return $parsed;
    }

    /**
     * Prompts for a default audio track when the source flags none. Only runs when
     * stdin is a terminal unless --prompt-default is passed. Returns the selected
     * source stream index, or null to keep the current order and flags.
     */
    private function promptForDefaultAudio($fileName, $keepTracks)
    {
        if (empty($keepTracks) || $this->defaultLang !== "") {
            return null;
        }
        foreach ($keepTracks as $track) {
            if (!empty($track['default'])) {
                return null;
            }
        }

        $interactive = defined('STDIN') && function_exists('stream_isatty') && stream_isatty(STDIN);
        if (!$interactive && !$this->forcePromptDefault) {
            return null;
        }

        // With a single kept track there is no choice to make.
        if (count($keepTracks) === 1) {
            return $keepTracks[0]['index'];
        }

        echo "  [Default Audio]: No default audio track is set for {$fileName}:\n";
        foreach ($keepTracks as $track) {
            $rate = !empty($track['bit_rate']) ? ' @' . round($track['bit_rate'] / 1000) . 'kbps' : '';
            $title = !empty($track['title']) ? ' - ' . $track['title'] : '';
            echo "      Trk {$track['index']} ({$track['codec']} {$track['channels']}ch{$rate}){$title}\n";
        }
        echo "    Select the track to make default and first (0/Enter to skip): ";

        while (($line = fgets(STDIN)) !== false) {
            $choice = trim($line);
            if ($choice === '' || $choice === '0') {
                echo "    Skipped; no default audio track will be set.\n";
                return null;
            }
            foreach ($keepTracks as $track) {
                if ((string) $track['index'] === $choice) {
                    return $track['index'];
                }
            }
            echo "    Invalid selection '{$choice}'. Enter a Trk number above, or 0 to skip: ";
        }

        echo "\n    Input closed; no default audio track will be set.\n";
        return null;
    }

    /**
     * HELPER: Formats a byte count as a human-readable MB/GB string.
     * Never emits KB, since --skip-size only accepts MB/GB values.
     */
    private function humanSize($bytes)
    {
        if ($bytes >= 1024 ** 3) {
            return round($bytes / 1024 ** 3, 2) . ' GB';
        }
        if ($bytes >= 1024 ** 2) {
            return round($bytes / 1024 ** 2, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        return $bytes . ' B';
    }

    /**
     * HELPER: Robust file size check (tries Unix-style path first, then Windows-style).
     * Returns bytes, or false when the size cannot be determined (caller skips the filter).
     */
    private function getFileSize($path)
    {
        foreach ([$path, $this->toWinPath($path)] as $candidate) {
            if (!file_exists($candidate)) {
                continue;
            }

            // Convert the E_WARNING filesize() raises on failure into a catchable error.
            set_error_handler(static function ($severity, $message) {
                throw new ErrorException($message);
            });
            try {
                return filesize($candidate);
            } catch (ErrorException $e) {
                echo "  [Skip-Size]: Warning: could not read size of " . basename($candidate)
                    . " ({$e->getMessage()}). File will not be size-filtered.\n";
                return false;
            } finally {
                restore_error_handler();
            }
        }
        return false;
    }

    private function validateInputs()
    {
        if (empty($this->pathInputs)) {
            throw new Exception("Missing --path value(s)");
        }

        if ($this->scanExtensions !== null && !$this->scanMode) {
            throw new Exception("--ext is only supported with --scan.");
        }
        if ($this->csvMode && !$this->scanMode) {
            throw new Exception("--csv is only supported with --scan.");
        }

        // Scan mode is the only mode that does not require --prefix (or profiles).
        if ($this->scanMode) {
            $conflicts = [];
            if (!empty($this->customMuxFile)) {
                $conflicts[] = '--custom-mux';
            }
            if (!empty($this->customPropsFile)) {
                $conflicts[] = '--custom-props';
            }
            if ($this->skipSizeBytes > 0) {
                $conflicts[] = '--skip-size';
            }
            if ($this->vidOnly) {
                $conflicts[] = '--vid-only';
            }
            if ($this->audOnly) {
                $conflicts[] = '--aud-only';
            }
            if (!empty($conflicts)) {
                throw new Exception("--scan cannot be combined with: " . implode(', ', $conflicts));
            }

            return;
        }

        if (empty($this->prefixInput)) {
            throw new Exception("Missing --prefix value");
        }

        if ($this->vidOnly && $this->audOnly) {
            throw new Exception("--vid-only and --aud-only are mutually exclusive. Use --video=copy --audio=copy for a full passthrough remux.");
        }
        if (($this->vidOnly || $this->audOnly) && $this->skipSizeBytes <= 0) {
            throw new Exception("--vid-only/--aud-only are companions to --skip-size and require it to be set.");
        }
        if ($this->skipSizeBytes > 0 && (!empty($this->customMuxFile) || !empty($this->customPropsFile))) {
            throw new Exception("--skip-size is not supported with --custom-mux/--custom-props. "
                . "Those workflows pair files across --path inputs, so dropping individual files breaks the "
                . "input mapping. Filter the source list before running instead.");
        }

        if (!empty($this->customMuxFile)) {
            if (!file_exists($this->customMuxFile) && !file_exists($this->toWinPath($this->customMuxFile))) {
                throw new Exception("Custom mux file not found: {$this->customMuxFile}");
            }
        }
        if (!empty($this->customPropsFile)) {
            if (!file_exists($this->customPropsFile) && !file_exists($this->toWinPath($this->customPropsFile))) {
                throw new Exception("Custom props file not found: {$this->customPropsFile}");
            }
        }
    }

    private function resolveProfiles()
    {
        $vidProfiles = Profiles::getVideo();
        $audProfiles = Profiles::getAudio();

        if (!array_key_exists($this->videoProfileKey, $vidProfiles)) {
            throw new Exception("Unknown Video Profile '{$this->videoProfileKey}'");
        }
        if (!array_key_exists($this->audioProfileKey, $audProfiles)) {
            throw new Exception("Unknown Audio Profile '{$this->audioProfileKey}'");
        }

        $rawVid = $vidProfiles[$this->videoProfileKey];
        // Check for Video Copy Mode
        if ($this->videoProfileKey === 'copy') {
            $this->finalVidOptions = 'copy';
        } else {
            $this->finalVidOptions = is_callable($rawVid) ? $rawVid($this->extraArgs) : $rawVid;
        }

        $rawAud = $audProfiles[$this->audioProfileKey];
        $this->finalAudOptions = is_callable($rawAud) ? $rawAud($this->extraArgs) : $rawAud;

        // VPP Logic
        switch ($this->vppInput) {
            case 'edge':
                $vppString = '--vpp-edgelevel';
                break;
            case 'deband':
                $vppString = '--vpp-deband';
                break;
            case 'both':
                $vppString = '--vpp-edgelevel --vpp-deband';
                break;
            case 'none':
            default:
                $vppString = '';
        }

        if (!empty($vppString) && $this->videoProfileKey !== 'copy') {
            $this->finalVidOptions .= " " . $vppString;
            echo "Modifier [VPP]: {$this->vppInput} -> $vppString\n";
        }

        if (!empty($this->resizeInput)) {
            if (!preg_match('/^\d+x\d+$/', $this->resizeInput)) {
                throw new Exception("Invalid resize format '{$this->resizeInput}'. Use WxH.");
            }
            $this->finalVidOptions .= " --output-res " . $this->resizeInput;
            echo "Modifier [Resize]: {$this->resizeInput}\n";
        }

        if (!empty($this->cropInput)) {
            if (!preg_match('/^\d+,\d+,\d+,\d+$/', $this->cropInput)) {
                throw new Exception("Invalid crop format '{$this->cropInput}'. Use L,T,R,B.");
            }
            $this->finalVidOptions .= " --crop " . $this->cropInput;
            echo "Modifier [Crop]: {$this->cropInput}\n";
        }

        echo "Profile [Video]: {$this->videoProfileKey}\n";
        echo "Profile [Audio]: {$this->audioProfileKey}\n";
        echo "Output Path (Work): {$this->wrkPath}\n";
        echo "Output Path (Jobs): {$this->jobPath}\n\n";
    }

    /**
     * Scan all path inputs and group them by filename (without extension).
     * Returns: ['MyVideo' => ['Path/To/Source1/MyVideo.mkv', 'Path/To/Source2/MyVideo.mp4']]
     */
    private function scanAndGroupTargets()
    {
        $fileSets = [];
        $foundFiles = $this->collectSourceFiles();

        // Grouping Logic
        foreach ($foundFiles as $file) {
            // Skip-Size Filter: exclude files smaller than the user-defined limit
            if ($this->skipSizeBytes > 0) {
                $size = $this->getFileSize($file);
                if ($size !== false && $size < $this->skipSizeBytes) {
                    // Companion flags rescue the file: scripts are still generated,
                    // but one stream is passed through from the source instead of encoded.
                    if ($this->vidOnly || $this->audOnly) {
                        $this->skipMatchedPaths[$file] = true;
                        $mode = $this->vidOnly
                            ? 'rescued (vid-only: video encode skipped, final mux keeps source video)'
                            : 'rescued (aud-only: audio encode skipped, final mux keeps source audio)';
                        echo "  [Skip-Size]: " . basename($file) . " (" . $this->humanSize($size)
                            . " < " . $this->humanSize($this->skipSizeBytes) . ") - $mode\n";
                    } else {
                        echo "  [Skip-Size]: " . basename($file) . " (" . $this->humanSize($size)
                            . " < " . $this->humanSize($this->skipSizeBytes) . ") - skipped\n";
                        continue;
                    }
                }
            }
            $info = pathinfo($file);
            $baseName = $info['filename'];
            // Determine Key (Base Name)
            // Note: For parallel matching to work, filenames must match between folders!
            //       Uses Normalized Key for matching (ignores punctuation/case)
            $key = $this->normalizeFilename($baseName);

            if (!isset($fileSets[$key])) {
                $fileSets[$key] = [];
            }
            $fileSets[$key][] = $file;
        }

        if (empty($fileSets)) {
            throw new Exception("No valid files found in any provided paths.");
        }

        return $fileSets;
    }

    /**
     * Resolve all --path inputs into a flat list of media files.
     * Shared by the encode workflows and --scan (which also accepts AVI).
     */
    private function collectSourceFiles($srcExts = ['mkv', 'mp4'], $onDir = null, $onWarning = null)
    {
        $files = [];

        foreach ($this->pathInputs as $inputPath) {
            // Robust Check: Try Unix path first, then Windows path
            $existsFile = is_file($inputPath) || is_file($this->toWinPath($inputPath));
            $existsDir  = is_dir($inputPath)  || is_dir($this->toWinPath($inputPath));

            if ($existsFile) {
                $this->info('Source identified as Single File:', " {$inputPath}\n");
                $files[] = $inputPath;
            } elseif ($existsDir) {
                // Remove any trailing slashes since ScanDir adds DIRECTORY_SEPARATOR
                // Pass Windows-style path to the scanner to ensure UNC compatibility
                $scanPath = $this->toWinPath(rtrim($inputPath, ' /\\'));
                $this->info('Scanning:', " {$scanPath} (Recursive: " . ($this->recursive ? 'ON' : 'OFF') . ")\n");

                // ScanDir returns filenames/paths, which we then sanitize back to /
                $found = ScanDir::scan($scanPath, $srcExts, $this->recursive, $onDir, $onWarning);

                // End the per-directory progress line before the next input.
                if ($onDir !== null) {
                    $this->progressText("\n");
                }

                // ScanDir might return mixed slashes depending on OS; unify them here for safety.
                foreach (array_map(fn($p) => $this->sanitizePath($p, false), $found) as $file) {
                    $files[] = $file;
                }
            } else {
                $this->info('Warning:', " Path not found: {$inputPath}\n", '33');
            }
        }

        return $files;
    }

    /**
     * --scan: report each media file's name, size, and resolution.
     */
    private function runScan()
    {
        $exts = $this->scanExtensions ?? ['mkv', 'mp4', 'avi', 'asf', 'mpg', 'wmv'];
        $files = $this->collectSourceFiles(
            $exts,
            function () {
                $this->progressDot();
            },
            function ($dir) {
                $this->info('Warning:', " Could not read directory: {$dir}\n", '33');
            },
        );

        if (empty($files)) {
            throw new Exception("No valid files found in any provided paths.");
        }

        // Stable report order across multiple --path inputs (and no duplicates
        // when the same path is supplied twice).
        $files = array_values(array_unique($files));
        usort($files, ['WindowsSort', 'compare']);

        // Probe loop: collect one result object per file.
        $this->progressLabel('Probing:');
        $this->progressText(' ');
        $results = [];
        foreach ($files as $file) {
            $entry = new stdClass();
            $entry->path = $file;
            $entry->size = $this->getFileSize($file);

            try {
                $entry->probe = Probe::videoInfo($file);
            } catch (Exception $e) {
                // One unreadable file must not abort the whole report.
                $entry->probe = null;
            }

            $results[] = $entry;
            $this->progressDot();
        }
        $this->progressText("\n\n");

        // Output loop: format the rows, then print an aligned table.
        $showFolder = $this->recursive;
        $rows = [];
        $folderWidth = strlen('Folder');
        $nameWidth = strlen('File');
        $sizeWidth = strlen('Size');
        $resWidth = strlen('Resolution');

        foreach ($results as $entry) {
            $sizeText = $entry->size === false ? 'unknown' : $this->humanSize($entry->size);

            if ($entry->probe === null) {
                $resText = 'unknown';
            } elseif ($entry->probe['width'] > 0 && $entry->probe['height'] > 0) {
                $resText = $entry->probe['width'] . 'x' . $entry->probe['height'];
            } else {
                $resText = 'no video';
            }

            $name = basename($entry->path);
            if ($showFolder) {
                $folder = $this->relativeFolder($entry->path);
                $rows[] = [$folder, $name, $sizeText, $resText];
                $folderWidth = max($folderWidth, strlen($folder));
            } else {
                $rows[] = [$name, $sizeText, $resText];
            }
            $nameWidth = max($nameWidth, strlen($name));
            $sizeWidth = max($sizeWidth, strlen($sizeText));
            $resWidth = max($resWidth, strlen($resText));
        }

        if ($this->csvMode) {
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
            fwrite(STDOUT, $this->colorize($header, '1;33', STDOUT) . "\n");

            $separator = "  " . str_repeat('-', $folderWidth)
                . "  " . str_repeat('-', $nameWidth)
                . "  " . str_repeat('-', $sizeWidth)
                . "  " . str_repeat('-', $resWidth);
            fwrite(STDOUT, $this->colorize($separator, '2', STDOUT) . "\n");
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
        fwrite(STDOUT, $this->colorize($header, '1;33', STDOUT) . "\n");

        $separator = "  " . str_repeat('-', $nameWidth)
            . "  " . str_repeat('-', $sizeWidth)
            . "  " . str_repeat('-', $resWidth);
        fwrite(STDOUT, $this->colorize($separator, '2', STDOUT) . "\n");

        foreach ($rows as [$name, $sizeText, $resText]) {
            printf("  %-{$nameWidth}s  %{$sizeWidth}s  %s\n", $name, $sizeText, $resText);
        }
    }

    /**
     * Folder relative to the matching --path directory (used in recursive scans).
     * Root-level files report "."; files not under a directory input fall back
     * to their full directory.
     */
    private function relativeFolder($file)
    {
        $bestRoot = null;
        foreach ($this->pathInputs as $input) {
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
     * Writes scan notices to stdout, or stderr in CSV mode so stdout stays
     * machine-parseable. The label is coloured when scan mode is active and
     * the target stream supports ANSI.
     */
    private function info($label, $message, $color = '36')
    {
        $stream = $this->csvMode ? STDERR : STDOUT;
        $text = $this->scanMode ? $this->colorize($label, $color, $stream) : $label;
        fwrite($stream, $text . $message);
    }

    /**
     * Writes progress output immediately; in CSV mode it goes to stderr.
     */
    private function progressText($text)
    {
        $stream = $this->csvMode ? STDERR : STDOUT;
        fwrite($stream, $text);
        fflush($stream);
    }

    /**
     * Writes a coloured progress label immediately.
     */
    private function progressLabel($label)
    {
        $stream = $this->csvMode ? STDERR : STDOUT;
        fwrite($stream, $this->colorize($label, '36', $stream));
        fflush($stream);
    }

    /**
     * Writes a single progress dot (used by --scan).
     */
    private function progressDot()
    {
        $stream = $this->csvMode ? STDERR : STDOUT;
        fwrite($stream, $this->colorize('.', '90', $stream));
        fflush($stream);
    }

    /**
     * Wraps text in an SGR sequence when the target stream supports ANSI.
     */
    private function colorize($text, $code, $stream)
    {
        if (!$this->supportsColor($stream)) {
            return $text;
        }
        return "\033[{$code}m{$text}\033[0m";
    }

    /**
     * ANSI is used only on a terminal, never with NO_COLOR/TERM=dumb, and
     * never for redirected output.
     */
    private function supportsColor($stream)
    {
        $key = $stream === STDERR ? 'err' : 'out';
        if (array_key_exists($key, $this->colorSupport)) {
            return $this->colorSupport[$key];
        }

        $enabled = !$this->noColor;
        $envNoColor = getenv('NO_COLOR');
        if ($enabled && $envNoColor !== false && $envNoColor !== '') {
            $enabled = false;
        }
        if ($enabled && getenv('TERM') === 'dumb') {
            $enabled = false;
        }
        if ($enabled && (!function_exists('stream_isatty') || !@stream_isatty($stream))) {
            $enabled = false;
        }
        if ($enabled && PHP_OS_FAMILY === 'Windows' && function_exists('sapi_windows_vt100_support')) {
            // Best effort: enables VT processing on classic conhost; Windows
            // Terminal and mintty already understand ANSI.
            @sapi_windows_vt100_support($stream, true);
        }

        return $this->colorSupport[$key] = $enabled;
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

    /**
     * Helper to ensure filenames match even with punctuation differences
     * e.g. "Title; Subtitle" == "Title Subtitle"
     */
    private function normalizeFilename($name)
    {
        $n = strtolower($name);
        // Replace common punctuation with space
        $n = str_replace([';', ',', '_', '-', '.', '[', ']', '(', ')'], ' ', $n);
        // Collapse multiple spaces
        $n = trim(preg_replace('/\s+/', ' ', $n));
        return $n;
    }

    /**
     * Matches a track language tag against --default-lang.
     * Accepts exact tags, regional variants (en-US vs en), and a 2-letter
     * ISO 639-1 code as a prefix of the 3-letter ISO 639-2 form (en -> eng).
     */
    private function languageMatches($trackLang, $requested)
    {
        $trackLang = strtolower(trim((string) $trackLang));
        $requested = strtolower(trim((string) $requested));

        if ($trackLang === $requested) {
            return true;
        }

        $primary = fn($lang) => preg_split('/[-_]/', $lang)[0];
        $trackPrimary = $primary($trackLang);
        $requestedPrimary = $primary($requested);

        if ($trackPrimary === $requestedPrimary) {
            return true;
        }

        return (strlen($requestedPrimary) === 2 && str_starts_with($trackPrimary, $requestedPrimary))
            || (strlen($trackPrimary) === 2 && str_starts_with($requestedPrimary, $trackPrimary));
    }

    /**
     * Generates jobs based on Custom Mux Parameters
     */
    private function generateCustomMuxFiles($fileSets)
    {
        // Read Params. Trusted input: the user-authored args are passed through verbatim.
        $rawParams = file_get_contents($this->customMuxFile);
        // Collapse newlines into spaces
        $cleanParams = trim(preg_replace('/\s+/', ' ', $rawParams));

        // Ensure Directory
        if (!is_dir($this->jobPath)) {
            if (!mkdir($this->jobPath, 0777, true)) {
                throw new Exception("Failed to create custom mux job directory: " . $this->jobPath);
            }
        }

        $mergeBat = $this->jobPath . $this->prefixInput . '_mux.ps1';
        if (file_exists($mergeBat)) {
            unlink($mergeBat);
        }

        $encCmd = $this->toWinPath(Config::get('MKV_MUX')); // Usually ffmpeg

        foreach ($fileSets as $baseName => $sources) {
            // Check if we have enough sources?
            // The user might supply 1 path (internal edit) or 2+ (merge).
            // We just pass them all in order.

            $inputArgs = "";
            foreach ($sources as $src) {
                $inputArgs .= sprintf(' -i %s', $this->psQuote($this->toWinPath($src)));
            }

            // Output File Logic:
            // Since the Key is normalized (lowercase/no punctuation), we don't want to use it for the file name.
            // Instead, grab the original filename from the first source file found.
            $originalName = pathinfo($sources[0], PATHINFO_FILENAME);
            $finalMkv = $this->wrkPath . $originalName . '.mkv';

            $cmd = sprintf(
                '%s %s %s %s' . "\n",
                $encCmd,
                $inputArgs,
                $cleanParams,
                $this->psQuote($this->toWinPath($finalMkv)),
            );

            echo "Queuing Custom Mux: $originalName (" . count($sources) . " sources)\n";
            file_put_contents($mergeBat, $cmd, FILE_APPEND);
        }

        echo "\nDone. Created: $mergeBat\n";
    }

    /**
     * CUSTOM PROPS: Copy + MkvPropEdit
     */
    private function generateCustomPropsFiles($files)
    {
        // Read Params (strip newlines). Trusted input: passed through verbatim.
        $rawParams = file_get_contents($this->customPropsFile);
        $cleanParams = trim(preg_replace('/\s+/', ' ', $rawParams));

        if (!is_dir($this->jobPath)) {
            if (!mkdir($this->jobPath, 0777, true)) {
                throw new Exception("Failed to create custom props job directory: " . $this->jobPath);
            }
        }

        $propBat = $this->jobPath . $this->prefixInput . '_props.ps1';
        if (file_exists($propBat)) {
            unlink($propBat);
        }

        $toolCmd = $this->toWinPath(Config::get('MKV_PED'));

        foreach ($files as $sourcePath) {
            $fileName = basename($sourcePath);
            $finalMkv = $this->wrkPath . $fileName;

            // 1. Copy Source -> Output
            $copyCmd = sprintf(
                'Copy-Item %s %s',
                $this->psQuote($this->toWinPath($sourcePath)),
                $this->psQuote($this->toWinPath($finalMkv)),
            );

            // 2. Run PropEdit on Output
            $editCmd = sprintf(
                '%s %s %s',
                $toolCmd,
                $this->psQuote($this->toWinPath($finalMkv)),
                $cleanParams,
            );

            echo "Queuing Custom Props: $fileName\n";

            // Append commands to batch file
            file_put_contents($propBat, $copyCmd . "\n" . $editCmd . "\n", FILE_APPEND);
        }

        echo "\nDone. Created: $propBat\n";
    }

    private function generateBatchFiles($files)
    {
        // Ensure Batch Script Directory Exists
        if (!is_dir($this->jobPath)) {
            if (!mkdir($this->jobPath, 0777, true)) {
                throw new Exception("Failed to create batch job output directory: " . $this->jobPath);
            }
        }

        $videoBat = $this->jobPath . $this->prefixInput . '_vid.ps1';
        $audioBat = $this->jobPath . $this->prefixInput . '_aud.ps1';
        $subBat   = $this->jobPath . $this->prefixInput . '_sub.ps1';
        $mergeBat = $this->jobPath . $this->prefixInput . '_mux.ps1';
        $cleanBat = $this->jobPath . $this->prefixInput . '_del.ps1';

        // Reset output files
        if (file_exists($videoBat)) {
            unlink($videoBat);
        }
        if (file_exists($audioBat)) {
            unlink($audioBat);
        }
        if (file_exists($subBat)) {
            unlink($subBat);
        }
        if (file_exists($mergeBat)) {
            unlink($mergeBat);
        }
        if (file_exists($cleanBat)) {
            unlink($cleanBat);
        }

        $maxLength = 80;

        // Track which --audio-track indexes actually matched a track in this run.
        $usedTrackBitrates = [];

        foreach ($files as $cleanPath) {
            // $cleanPath is guaranteed to be C:/Path/to/file.mkv
            $fileName = basename($cleanPath);

            // Partial-encode treatment: ONLY files rescued by the --skip-size filter
            $isVidPassthrough = isset($this->skipMatchedPaths[$cleanPath]) && $this->vidOnly;
            $isAudPassthrough = isset($this->skipMatchedPaths[$cleanPath]) && $this->audOnly;
            if ($isVidPassthrough) {
                echo "  [Skip-Size]: Video encode SKIPPED (vid-only). Mux will take video from source.\n";
            }
            if ($isAudPassthrough) {
                echo "  [Skip-Size]: Audio encode SKIPPED (aud-only). Mux will take audio from source.\n";
            }
            // Per-file video copy: global --video=copy OR vid-only rescue (reuses copy machinery)
            $isVideoCopy = ($this->videoProfileKey === 'copy') || $isVidPassthrough;

            // Probe Logic
            // FIX: Pass Windows Path to Probe for UNC compatibility
            $probeData = Probe::analyze($this->toWinPath($cleanPath));

            if (!$probeData) {
                echo "Warning: Could not analyze file $fileName. Using defaults.\n";
                $probeData = [
                    'video_codec'    => 'unknown',
                    'width'          => 1920,
                    'height'         => 1080,
                    'primaries'      => null,
                    'color_transfer' => null,
                    'is_hdr'         => false,
                    'has_chapters'   => false,
                    'dv_profile'     => null,
                    'dv_rpu_present' => false,
                    'dv_el_present'  => false,
                    'dv_bl_compat'   => null,
                    'audio_codec'    => 'opus',
                    'audio_channels' => 0,
                    'audio_tracks'   => [], // Ensure array exists
                    'subtitles'      => [],
                ];
            }

            // --- REPORT SOURCE ANALYSIS ---
            echo "  [Source Report]:\n";
            echo "    Video: {$probeData['width']}x{$probeData['height']} ({$probeData['video_codec']})\n";
            if ($probeData['is_hdr']) {
                echo "    HDR:   Yes [{$probeData['hdr_mastering']}]\n";
                if (!empty($probeData['max_cll'])) {
                    echo "    MaxCLL: {$probeData['max_cll']} cd/m² | MaxFALL: " . ($probeData['max_fall'] ?? 'N/A') . " cd/m²\n";
                }
            } else {
                echo "    HDR:   No\n";
            }
            if (isset($probeData['dv_profile']) && $probeData['dv_profile'] !== null) {
                $dvCompat = $probeData['dv_bl_compat'] ?? null;
                $dvLabel = $probeData['dv_profile'] . ($dvCompat !== null ? '.' . $dvCompat : '');
                $dvRpu = !empty($probeData['dv_rpu_present']) ? ' (RPU)' : '';
                echo "    DV:    Profile {$dvLabel}{$dvRpu}\n";
            }
            if (!empty($probeData['chroma_location'])) {
                echo "    Chroma: {$probeData['chroma_location']}\n";
            }
            echo "    Audio: {$probeData['audio_codec']} ({$probeData['audio_channels']}ch)\n";

            // --- Report Audio Track Selection ---
            $keepTracks = [];
            if (!empty($this->audioLangs)) {
                foreach ($probeData['audio_tracks'] as $track) {
                    foreach ($this->audioLangs as $wantedLang) {
                        if ($this->languageMatches($track['lang'], $wantedLang)) {
                            $keepTracks[] = $track;
                            break;
                        }
                    }
                }
                if (empty($keepTracks)) {
                    echo "    Warning: No audio matched '" . implode(',', $this->audioLangs) . "'. Keeping ALL.\n";
                    $keepTracks = $probeData['audio_tracks'];
                } else {
                    echo "    Audio Selection: Keeping " . count($keepTracks) . " tracks matching '" . implode(',', $this->audioLangs) . "'.\n";
                }
            } else {
                // Default: Keep ALL tracks (New Behavior for Multi-Track support)
                $keepTracks = $probeData['audio_tracks'];
                // Only log if interesting
                if (count($keepTracks) > 1) {
                    echo "    Audio Selection: Keeping ALL " . count($keepTracks) . " tracks.\n";
                }
            }
            // ----------------------------------------

            // --- DEFAULT AUDIO SELECTION ---
            // If the source flags no default among the kept tracks, offer to pick one.
            // The chosen track moves to the first audio position. Skipped silently when
            // run non-interactively unless --prompt-default was passed.
            $forcedDefaultIndex = null;
            $audioReordered = false;
            $selectedDefault = $this->promptForDefaultAudio($fileName, $keepTracks);
            if ($selectedDefault !== null) {
                $forcedDefaultIndex = $selectedDefault;
                if ($keepTracks[0]['index'] !== $selectedDefault) {
                    $audioReordered = true;
                    $ordered = [];
                    foreach ($keepTracks as $track) {
                        if ($track['index'] === $selectedDefault) {
                            $ordered[] = $track;
                        }
                    }
                    foreach ($keepTracks as $track) {
                        if ($track['index'] !== $selectedDefault) {
                            $ordered[] = $track;
                        }
                    }
                    $keepTracks = $ordered;
                }
                echo "  [Default Audio]: Trk {$selectedDefault} will be audio track 1 and default.\n";
            }

            // --- SUBTITLE & CHAPTER LOGIC ---
            $subJobs = "";
            $mkvSubInputs = ""; // mkvmerge per-file options + path, one entry per subtitle
            $subInputCount = 0; // Number of subtitle inputs, for --track-order
            $subClean  = "";

            // Chapters need no mapping: mkvmerge carries them from whichever input holds
            // them (the source), so there is no input index to track.
            if ($probeData['has_chapters']) {
                echo "  [Chapter]: Carried from Source input.\n";
            }

            // Subtitle Logic
            foreach ($probeData['subtitles'] as $sub) {
                // Filter: Lang = English
                $isEng = in_array(strtolower($sub['lang']), ['eng', 'en', 'en-us']);
                // Filter: Not Hearing Impaired (SDH)
                $isSDH = ($sub['sdh'] == 1) || (stripos($sub['title'], 'sdh') !== false);

                if ($isEng && !$isSDH) {
                    $suffix = "_" . $sub['lang'];
                    if ($sub['forced']) {
                        $suffix .= "_forced";
                    }

                    // Append Track Index to ensure Uniqueness (e.g. _eng_3.mkv)
                    $suffix .= "_" . $sub['index'];

                    // Extract to temp MKV (Safest for PGS/ASS/SRT)
                    $subOut = $this->wrkPath . $this->swapExt($fileName, 'mkv', $suffix);

                    // Added -map_chapters -1 to prevent chapters in sub file
                    $subJobs .= sprintf(
                        '%s -i %s -map 0:%d -c copy -map_chapters -1 %s' . "\n",
                        $this->toWinPath(Config::get('AUD_ENC')),
                        $this->psQuote($this->toWinPath($cleanPath)),
                        $sub['index'],
                        $this->psQuote($this->toWinPath($subOut)),
                    );

                    // Add to Muxer. The extraction above keeps a single stream, so the
                    // subtitle is track ID 0 within its own file.
                    $mkvSubInputs .= sprintf(
                        ' -D -A --language 0:%s --default-track-flag 0:0 %s',
                        $sub['lang'],
                        $this->psQuote($this->toWinPath($subOut)),
                    );
                    $subInputCount++;
                    $subClean  .= sprintf('Remove-Item %s' . "\n", $this->psQuote($this->toWinPath($subOut)));

                    echo "  [Subtitle]: Keeping Track {$sub['index']} ({$sub['lang']}" . ($sub['forced'] ? ' Forced' : '') . ")\n";
                }
            }

            // Global fallback values from initial probe
            $srcCodec = strtolower($probeData['audio_codec'] ?? '');
            $srcCh    = intval($probeData['audio_channels'] ?? 0);

            // Universal container for multi-track mixing (supports Opus + AC3 copies in same file)
            $audioExt = 'mka'; // Previously defaulted to .opus

            // --- PER-TRACK SMART AUDIO LOGIC & MAPS & FLAGS ---
            $audMapStr = "";
            $audDispStr = "";
            $finalAudOptsStr = "";
            $outAudIndex = 0;
            // mkvmerge per-input track options. outAud holds only audio in mapping order, so
            // $outAudIndex doubles as its track ID; the passthrough variant indexes the
            // source file's own track IDs instead.
            $audMkvOpts = "";
            $audPassMkvOpts = "";
            $audPassTracks = [];
            // Per-file copy of --default-lang: consumed by the first matching track in THIS file,
            // so every file in the batch gets its default flagged (not just the first file).
            $defaultLangPending = $this->defaultLang;

            echo "  [Audio Processing]:\n";

            foreach ($keepTracks as $track) {
                $audMapStr .= " -map 0:{$track['index']}";

                // Per-track facts come from the pass-1 Probe; no second ffprobe needed.
                $trackCodec = strtolower($track['codec'] ?? '');
                if ($trackCodec === '') {
                    $trackCodec = $srcCodec;
                }
                $trackCh = intval($track['channels'] ?? 0);
                if ($trackCh === 0) {
                    // Malformed/unknown channel count: fall back to the first track's value.
                    $trackCh = $srcCh;
                }
                $srcBps = isset($track['bit_rate']) && $track['bit_rate'] > 0
                    ? intval($track['bit_rate'])
                    : null;
                // Containers without statistics tags may report N/A; sample packets once.
                if ($srcBps === null && $trackCh > 0 && $trackCh <= 2) {
                    $srcBps = $this->estimateAudioBitrate($cleanPath, $track['index']);
                }
                $srcRateDisplay = !empty($srcBps) ? " @" . round($srcBps / 1000) . "kbps" : "";

                // 2. Smart Logic for THIS Track
                $activeProfile = $this->audioProfileKey;
                $isAutoBitrateProfile = false;
                $trackOverride = $this->audioTrackBitrates[$track['index']] ?? null;

                // A per-track "copy" override bypasses the profile and the smart-copy rules.
                if ($trackOverride === 'copy') {
                    $activeProfile = 'copy';
                }
                // SANITY CHECK: Prevent upmixing Stereo to 5.1 (opus-8-6)
                elseif ($activeProfile === 'opus-8-6' && $trackCh <= 2) {
                    $activeProfile = $trackCh === 1 ? 'opus-mono' : 'opus-stereo';
                    $isAutoBitrateProfile = true;
                    echo "    [Smart Audio]: Profile 'opus-8-6' selected but source is <= 2ch. Switching to '{$activeProfile}'.\n";
                }
                // Default handling for exactly 6 channels (5.1)
                elseif ($activeProfile === 'default' && $trackCh === 6) {
                    echo "    [Smart Audio]: 5.1ch Source detected on 'default'. Switching to 'opus-5.1'.\n";
                    $activeProfile = 'opus-5.1';
                }
                // Default handling for >6 channels (7.1+)
                elseif ($activeProfile === 'default' && $trackCh > 6) {
                    echo "    [Smart Audio]: 7.1ch+ Source detected on 'default'. Switching to 'opus-8-6' downmix.\n";
                    $activeProfile = 'opus-8-6';
                }
                // Route <= 2ch to the matching Opus profile when using 'default'. Mono stays
                // mono; forcing -ac 2 on a 1.0 source only doubles the bitrate for nothing.
                elseif ($activeProfile === 'default' && $trackCh <= 2) {
                    $activeProfile = $trackCh === 1 ? 'opus-mono' : 'opus-stereo';
                    $isAutoBitrateProfile = true;
                    echo "    [Smart Audio]: <= 2ch Source detected on 'default'. Switching to '{$activeProfile}'.\n";
                }

                if ($trackCodec === 'opus') {
                    if ($activeProfile === 'default') {
                        // Default usually encodes, but if source is Opus, we prefer Copy
                        $activeProfile = 'copy';
                        echo "    [Smart Audio]: Source is Opus (Default Profile). Switched to Copy.\n";
                    } elseif (($activeProfile === 'opus-5.1' || $activeProfile === 'opus-8-6') && $trackCh === 6) {
                        $activeProfile = 'copy';
                        echo "    [Smart Audio]: Source is Opus 5.1. Switched to Copy.\n";
                    } elseif ($activeProfile === 'opus-stereo' && $trackCh === 2) {
                        $activeProfile = 'copy';
                        echo "    [Smart Audio]: Source is Opus Stereo. Switched to Copy.\n";
                    } elseif ($activeProfile === 'opus-mono' && $trackCh === 1) {
                        $activeProfile = 'copy';
                        echo "    [Smart Audio]: Source is Opus Mono. Switched to Copy.\n";
                    } elseif ($activeProfile === 'opus-pans' && $trackCh === 2) {
                        // Pans profile is usually for downmixing. If source is already stereo, we copy.
                        $activeProfile = 'copy';
                        echo "    [Smart Audio]: Source is Opus Stereo (Pans Profile). Switched to Copy.\n";
                    }
                } elseif ($activeProfile === 'aac-opus' && $trackCodec === 'aac') {
                    echo "    [Smart Audio]: Source is AAC. Forced converting to Opus.\n";
                } elseif ($trackCodec === 'aac' && $trackOverride !== 'copy') {
                    // Rule: Copy AAC unless downmixing (5.1->Stereo OR 7.1->5.1)
                    $isDownmix = (($trackCh > 2) && ($activeProfile === 'opus-stereo' || $activeProfile === 'opus-pans'))
                              || (($trackCh > 6) && ($activeProfile === 'opus-8-6'));

                    if (!$isDownmix) {
                        $activeProfile = 'copy';
                        echo "    [Smart Audio]: Source is AAC (No Downmix). Switched to Copy.\n";
                    }
                } elseif ($activeProfile === 'opus-8-6' && $trackCh > 6) {
                    echo "    [Smart Audio]: Source is $trackCodec ($trackCh channels). Will downmix to 5.1 Opus.\n";
                }

                // 3. Resolve Arguments
                $trackOpts = "";
                $outPos = $outAudIndex + 1; // 1-based position in the output audio order
                if ($activeProfile === 'copy') {
                    $trackOpts = '-c:a copy';
                    echo "      Out {$outPos}: Trk {$track['index']} ($trackCodec {$trackCh}ch{$srcRateDisplay}) -> Copy\n";
                    if ($trackOverride === 'copy') {
                        $usedTrackBitrates[$track['index']] = true;
                        echo "        Note: Copy forced by --audio-track.\n";
                    } elseif ($trackOverride !== null) {
                        $usedTrackBitrates[$track['index']] = true;
                        echo "        Note: --audio-track bitrate ignored (source track is copied).\n";
                    }
                } else {
                    $profileArgs = $this->extraArgs;
                    $hasBitrateOverride = isset($this->extraArgs['bitaud-20'])
                        || isset($this->extraArgs['abitrate'])
                        || isset($this->extraArgs['bitaud']);
                    if ($isAutoBitrateProfile && !$hasBitrateOverride && $trackOverride === null) {
                        // Half the source bitrate, clamped per channel count: low-bitrate
                        // sources are not upcoded, high-bitrate ones buy a better encode.
                        $profileArgs['bitaud-20'] = $this->formatOpusBitrate(
                            $this->targetOpusBitrate($trackCh, $srcBps),
                        );
                    }

                    $freshProfiles = Profiles::getAudio();
                    if (isset($freshProfiles[$activeProfile])) {
                        $raw = $freshProfiles[$activeProfile];
                        $trackOpts = is_callable($raw) ? $raw($profileArgs) : $raw;
                    } else {
                        $trackOpts = $this->finalAudOptions;
                    }

                    if ($trackOverride !== null) {
                        // Enforce the override on the resolved command so it also applies
                        // to static profiles (e.g. `default`) that ignore dynamic args.
                        if (preg_match('/-b:a\s+\S+/', $trackOpts)) {
                            $trackOpts = preg_replace('/-b:a\s+\S+/', '-b:a ' . $trackOverride, $trackOpts, 1);
                        } else {
                            echo "      [Audio-Track]: Warning: override '{$trackOverride}' for Trk {$track['index']}"
                                . " was ignored (resolved profile has no -b:a).\n";
                        }
                        $usedTrackBitrates[$track['index']] = true;
                    }

                    // Extract bitrate for display purposes
                    $bitrateDisplay = "";
                    if (preg_match('/-b:a\s+([0-9]+[kKmM]?)/i', $trackOpts, $matches)) {
                        $bitrateDisplay = " @" . strtoupper($matches[1]) . "bps";
                    }

                    echo "      Out {$outPos}: Trk {$track['index']} ($trackCodec {$trackCh}ch{$srcRateDisplay}) -> Encode ($activeProfile{$bitrateDisplay})\n";
                }

                if (!empty($track['title'])) {
                    echo "        Title: {$track['title']}\n";
                }

                // 4. Inject Stream Specifiers
                // Replaces '-c:a ' with '-c:a:0 ' so FFmpeg maps the profile correctly to the stream
                $trackOpts = str_replace(
                    ['-c:a ', '-b:a ', '-ac ', '-af '],
                    ["-c:a:$outAudIndex ", "-b:a:$outAudIndex ", "-ac:a:$outAudIndex ", "-filter:a:$outAudIndex "],
                    $trackOpts . ' ',
                );

                $finalAudOptsStr .= " " . trim($trackOpts);

                // 5. Flags / Disposition
                $isDef = 0;
                if ($forcedDefaultIndex !== null) {
                    // The track chosen (or auto-picked) in the default-audio prompt.
                    $isDef = ($track['index'] === $forcedDefaultIndex) ? 1 : 0;
                } elseif ($defaultLangPending !== "") {
                    if ($this->languageMatches($track['lang'], $defaultLangPending)) {
                        $isDef = 1;
                        $defaultLangPending = ""; // Only flag the first matching track per file
                    }
                } elseif ($track['default']) {
                    $isDef = 1;
                }

                $audDispStr .= " -disposition:a:$outAudIndex " . ($isDef ? 'default' : '0');
                // Same decision again in mkvmerge's terms: --default-track-flag is indexed by
                // the track ID inside the input file it precedes, not by output position.
                // Non-default is emitted explicitly, since mkvmerge would otherwise pick its
                // own default when no flag is given.
                $audMkvOpts .= sprintf(
                    ' --language %d:%s --default-track-flag %d:%d',
                    $outAudIndex,
                    $track['lang'],
                    $outAudIndex,
                    $isDef,
                );
                $audPassMkvOpts .= sprintf(
                    ' --language %d:%s --default-track-flag %d:%d',
                    $track['index'],
                    $track['lang'],
                    $track['index'],
                    $isDef,
                );
                $audPassTracks[] = $track['index'];
                $outAudIndex++;
            }

            // Video/Level Logic
            $targetW = $probeData['width'];
            $targetH = $probeData['height'];

            if (!empty($this->resizeInput) && preg_match('/^(\d+)x(\d+)$/', $this->resizeInput, $resMatch)) {
                $targetW = intval($resMatch[1]);
                $targetH = intval($resMatch[2]);
            }

            $colorParams = "";
            $hdrParams   = "";
            $chromaParams = "";
            $cllParams   = "";
            $dvParams    = "";

            // Chroma location (applies to both HDR and SDR)
            if (!empty($probeData['chroma_location'])) {
                $chromaParams = "--chromaloc " . $probeData['chroma_location'];
            }

            // Dolby Vision: copy the DOVI configuration record and RPU into the encode.
            // NVEncC needs libdovi for this; mkvmerge then writes the dvcC record from the
            // encoded HEVC. Without these flags DV is silently downgraded to HDR10.
            if (!empty($probeData['dv_profile'])) {
                // NVEncC outputs BL+RPU only. Profile 7's enhancement layer cannot be
                // re-encoded, so signal 8.1 (HDR10-compatible BL+RPU) instead of copying 7.
                $dvProfileArg = intval($probeData['dv_profile']) === 7 ? '8.1' : 'copy';
                $dvParams = "--dolby-vision-profile {$dvProfileArg}";
                if (!empty($probeData['dv_rpu_present'])) {
                    $dvParams .= " --dolby-vision-rpu copy";
                }
            }

            $isHlg = strtolower($probeData['color_transfer'] ?? '') === 'arib-std-b67'
                || (($probeData['dv_bl_compat'] ?? null) === 4);
            // P8.2 carries an SDR base layer; its VUI must stay SDR, not BT.2020/PQ.
            $dvSdr = !empty($probeData['dv_profile']) && (($probeData['dv_bl_compat'] ?? null) === 2);

            if ($probeData['is_hdr'] && !$dvSdr) {
                $transfer = $isHlg ? 'arib-std-b67' : 'smpte2084';
                $colorParams = "--transfer {$transfer} --colorprim bt2020 --colormatrix bt2020nc";
                if (!empty($probeData['hdr_mastering'])) {
                    $hdrParams = '--master-display ' . $this->psQuote($probeData['hdr_mastering']);
                }
                if (!empty($probeData['max_cll'])) {
                    $fall = $probeData['max_fall'] ?? '0';
                    $cllParams = "--max-cll {$probeData['max_cll']},{$fall}";
                }
                echo "  [Auto-Spec]: Detected HDR. Using BT.2020 color matrix.\n";
            } elseif (!empty($probeData['dv_profile']) && !$dvSdr) {
                // DV without HDR10 mastering metadata (e.g. profile 5): keep the stream's
                // transfer characteristics so the copied RPU stays valid.
                $transfer = $isHlg ? 'arib-std-b67' : 'smpte2084';
                $colorParams = "--transfer {$transfer} --colorprim bt2020 --colormatrix bt2020nc";
                echo "  [Auto-Spec]: Dolby Vision detected. Using BT.2020 color matrix.\n";
            } else {
                if ($probeData['primaries'] === 'bt709') {
                    $colorParams = "--transfer bt709 --colorprim bt709 --colormatrix bt709";
                    echo "  [Auto-Spec]: SDR (bt709) Detected.\n";
                } else {
                    echo "  [Auto-Spec]: SDR (Unknown/Other).\n";
                }
            }

            // BUILD JOBS

            $outVid = $this->wrkPath . $this->swapExt($fileName, 'h265');
            $outAud = $this->wrkPath . $this->swapExt($fileName, $audioExt);
            $finMkv = $this->wrkPath . $this->swapExt($fileName, 'mkv');

            $currentVidOptions = trim(preg_replace('/\s+/', ' ', $this->finalVidOptions . " $colorParams $hdrParams $chromaParams $cllParams $dvParams"));

            // Format Commands (Use toWinPath() here for the Batch File content)

            $cleanJob = "";

            if (!$isVideoCopy) {
                // Video Encode Job
                $videoJob = sprintf(
                    '%s %s -i %s -o %s' . "\n",
                    $this->toWinPath(Config::get('VID_ENC')),
                    $currentVidOptions,
                    $this->psQuote($this->toWinPath($cleanPath)),
                    $this->psQuote($this->toWinPath($outVid)),
                );

                // No pre-mux: mkvmerge reads the raw HEVC directly for the final mux and
                // derives the frame rate from the SPS VUI, which is what the old
                // intermediate existed to provide.
                $cleanJob .= sprintf('Remove-Item %s' . "\n", $this->psQuote($this->toWinPath($outVid)));
            } else {
                echo $isVidPassthrough
                    ? "  [Video]: Vid-Only Passthrough (skip-size match). Skipping Encode.\n"
                    : "  [Video]: Copy Mode (Remux). Skipping Encode.\n";
            }

            $metaArgs = "";
            if ($this->titleInput !== null) {
                // Determine title arg (empty string strips it)
                $metaArgs = sprintf(' -metadata title=%s', $this->psQuote($this->titleInput));
            }

            // Audio Job (Updated with multi-track Maps)
            $audioJob = sprintf(
                '%s -i %s %s %s %s %s %s' . "\n",
                $this->toWinPath(Config::get('AUD_ENC')),
                $this->psQuote($this->toWinPath($cleanPath)),
                $audMapStr,    // Map specific tracks
                $finalAudOptsStr, // Injects dynamic mapped options (-c:a:0... -filter:a:1...)
                $audDispStr,   // Set flags
                $metaArgs,
                $this->psQuote($this->toWinPath($outAud)),
            );

            // Mux Job (mkvmerge)
            // Per-file options must precede the file they apply to. Track-selection flags
            // (-D/-A/-S) apply to the next file only, but track-property options
            // (--language, --default-track-flag) persist to every following file — so each
            // input re-declares its own properties instead of relying on a default.
            $muxCmd = $this->toWinPath(Config::get('MKV_MRG'));
            $mkvInputs = "";

            // Video language (raw HEVC carries none, so default to und like ffmpeg did)
            $videoLangArg = !empty($probeData['video_lang']) ? $probeData['video_lang'] : 'und';

            // Selected source audio IDs when audio is passed through. An empty selection
            // (probe failure) omits --audio-tracks so the source contributes all audio.
            $audSelArg = ($isAudPassthrough && !empty($audPassTracks))
                ? ' --audio-tracks ' . implode(',', $audPassTracks)
                : '';

            // 1. Video Input
            if ($isVideoCopy) {
                // Source File: provides video, plus chapters and attachments. When the audio
                // is also coming from the source (--video=copy with --aud-only) the file is
                // opened once rather than twice, which is what the ffmpeg path did.
                $mkvInputs .= sprintf(
                    ' %s%s --default-track-flag 0:1 --language 0:%s%s %s',
                    $isAudPassthrough ? '-S' : '-A -S',
                    $isAudPassthrough ? $audSelArg : '',
                    $videoLangArg,
                    $isAudPassthrough ? $audPassMkvOpts : '',
                    $this->psQuote($this->toWinPath($cleanPath)),
                );
            } else {
                // Encoded Video: the raw HEVC file itself.
                $mkvInputs .= sprintf(
                    ' --default-track-flag 0:1 --language 0:%s %s',
                    $videoLangArg,
                    $this->psQuote($this->toWinPath($outVid)),
                );
            }

            // 2. Audio Input
            if ($isAudPassthrough) {
                if (!$isVideoCopy) {
                    // Source File: audio taken directly from the original, per keepTracks.
                    // $audSelArg carries the selected IDs (or nothing on probe failure,
                    // matching the old -map 1:a fallback).
                    $mkvInputs .= sprintf(
                        ' -D -S%s%s %s',
                        $audSelArg,
                        $audPassMkvOpts,
                        $this->psQuote($this->toWinPath($cleanPath)),
                    );
                }
                // else: the combined case already opened the source above.
            } else {
                // Encoded Audio File. --no-chapters is load-bearing: the audio job below does
                // not pass -map_chapters -1, so ffmpeg copies the source's chapters into the
                // .mka, and mkvmerge merges chapters from every input — which would double
                // them. ffmpeg's -map_chapters picked one input and ignored the rest.
                $mkvInputs .= sprintf(' -D -S --no-chapters%s %s', $audMkvOpts, $this->psQuote($this->toWinPath($outAud)));
            }

            // 3. Subtitle Inputs
            $mkvInputs .= $mkvSubInputs;

            // 4. Chapters & Attachments
            // The source is added as an extras-only input whenever it is not already one.
            // An input contributing no tracks is accepted, so this preserves any embedded
            // subtitle fonts without needing a separate attachment probe. Tags are
            // suppressed to match the previous ffmpeg pipeline, whose input 0 was the
            // (tagless) intermediate.
            if (!$isVideoCopy && !$isAudPassthrough) {
                $mkvInputs .= sprintf(
                    ' -D -A -S --no-global-tags --no-track-tags %s',
                    $this->psQuote($this->toWinPath($cleanPath)),
                );
            }

            // Direct-source audio passthrough cannot be reordered by the --audio-tracks
            // list (verified: its order does not affect output order), so a complete
            // --track-order is needed. Encoded audio is already reordered by the ffmpeg
            // -map order. A partial order is dangerous: mkvmerge appends unlisted tracks
            // at the end, which would put the video after the audio.
            $trackOrderArg = "";
            if ($isAudPassthrough && $audioReordered && !empty($keepTracks) && !empty($audPassTracks)) {
                $audioInputIndex = $isVideoCopy ? 0 : 1;
                $order = ['0:0'];
                foreach ($keepTracks as $track) {
                    $order[] = $audioInputIndex . ':' . $track['index'];
                }
                $subInputBase = $isVideoCopy ? 1 : 2;
                for ($i = 0; $i < $subInputCount; $i++) {
                    $order[] = ($subInputBase + $i) . ':0';
                }
                $trackOrderArg = ' --track-order ' . implode(',', $order);
            }

            // Title (an empty string strips it)
            $titleArg = "";
            if ($this->titleInput !== null) {
                $titleArg = sprintf(' --title %s', $this->psQuote($this->titleInput));
            }

            // Generate Final Command
            $muxerJob = sprintf(
                '%s -o %s%s%s%s' . "\n",
                $muxCmd,
                $this->psQuote($this->toWinPath($finMkv)),
                $titleArg,
                $trackOrderArg,
                $mkvInputs,
            );

            // Remaining Cleanup
            if (!$isAudPassthrough) {
                $cleanJob .= sprintf('Remove-Item %s' . "\n", $this->psQuote($this->toWinPath($outAud)));
            }
            $cleanJob .= $subClean;

            // Output to Screen
            $displaySrc = $this->toWinPath($cleanPath);
            $displaySrc = (strlen($displaySrc) > $maxLength) ? '...' . substr($displaySrc, -$maxLength) : $displaySrc;
            echo "Queuing: $displaySrc\n";

            // Write to Files (Restored Original Block Structure)
            // Only write the Video job if we are NOT copying
            if (!$isVideoCopy) {
                file_put_contents($videoBat, $videoJob, FILE_APPEND);
            }
            if (strlen($subJobs)) {
                file_put_contents($subBat, $subJobs, FILE_APPEND);
            }
            if (!$isAudPassthrough) {
                file_put_contents($audioBat, $audioJob, FILE_APPEND);
            }
            file_put_contents($mergeBat, $muxerJob, FILE_APPEND);
            file_put_contents($cleanBat, $cleanJob, FILE_APPEND);
        }

        foreach (array_diff_key($this->audioTrackBitrates, $usedTrackBitrates) as $index => $bitrate) {
            echo "Warning: --audio-track={$index}:{$bitrate} matched no audio track in this run.\n";
        }

        echo "\nDone. Created:\n";
        foreach ([$videoBat, $audioBat, $subBat, $mergeBat, $cleanBat] as $bat) {
            if (file_exists($bat)) {
                echo "- $bat\n";
            }
        }
        echo "\n";
    }

    /**
     * Estimates an audio track's bitrate from packet sizes when the container carries
     * no per-stream bitrate (common for MKV files without mkvmerge statistics tags).
     */
    private function estimateAudioBitrate($filePath, $streamIndex)
    {
        $cmd = sprintf(
            '"%s" -v error -select_streams %d -read_intervals "%%+#500" -show_entries "packet=size,duration_time" -print_format json "%s"',
            $this->toWinPath(Config::get('FFPROBE')),
            $streamIndex,
            $this->toWinPath($filePath),
        );
        $raw = shell_exec($cmd);
        if ($raw === null) {
            return null;
        }

        $first = strpos($raw, '{');
        $last = strrpos($raw, '}');
        if ($first === false || $last === false) {
            return null;
        }
        $data = json_decode(substr($raw, $first, $last - $first + 1));
        if (empty($data->packets) || !is_array($data->packets)) {
            return null;
        }

        $bytes = 0.0;
        $duration = 0.0;
        foreach ($data->packets as $packet) {
            $bytes += (float) ($packet->size ?? 0);
            $duration += (float) ($packet->duration_time ?? 0);
        }
        if ($duration <= 0) {
            return null;
        }

        return (int) round(($bytes * 8) / $duration);
    }

    /**
     * Opus target for auto-encoded <= 2ch tracks: half the source bitrate, clamped
     * per channel layout. Unknown bitrates fall back to the old fixed defaults.
     */
    private function targetOpusBitrate($channels, $sourceBitrate)
    {
        $isMono = ($channels === 1);
        if (empty($sourceBitrate)) {
            return $isMono ? 64000 : 100000;
        }

        $target = intdiv(intval($sourceBitrate), 2);
        if ($isMono) {
            return max(48000, min(96000, $target));
        }
        return max(64000, min(192000, $target));
    }

    private function formatOpusBitrate($bps)
    {
        return round($bps / 1000) . 'k';
    }

    private function swapExt($filename, $newExt, $suffix = '')
    {
        $info = pathinfo($filename);
        return $info['filename'] . $suffix . '.' . $newExt;
    }
}
