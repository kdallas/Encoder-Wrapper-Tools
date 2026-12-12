<?php

class PathTools
{
    /**
     * CENTRAL PATH CLEANER
     * Converts everything to Forward Slashes (/) for internal consistency
     * and Git Bash compatibility.
     */
    public static function sanitize($path, $isDir = false)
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
            $isDir = is_dir($clean) || is_dir(self::toWin($clean));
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
    public static function toWin($path)
    {
        return str_replace('/', '\\', $path);
    }

    public static function humanSize($bytes)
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
     * Returns bytes, or false when the size cannot be determined. The optional
     * $onError callback receives (basename, error message) on a read failure;
     * the utility itself is silent so callers can choose the output context.
     */
    public static function fileSize($path, $onError = null)
    {
        foreach ([$path, self::toWin($path)] as $candidate) {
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
                if ($onError !== null) {
                    $onError(basename($candidate), $e->getMessage());
                }
                return false;
            } finally {
                restore_error_handler();
            }
        }
        return false;
    }
}
