<?php

/**
 * Console output helper for scan mode: routes notices and progress to stdout,
 * or to stderr when the machine-readable CSV report is being written.
 * Colour is used only on a terminal, never with NO_COLOR/TERM=dumb, and never
 * for redirected output.
 */
class Console
{
    private $noColor;
    private $routeToStderr;
    private $colorSupport = [];

    public function __construct($noColor = false, $routeToStderr = false)
    {
        $this->noColor = $noColor;
        $this->routeToStderr = $routeToStderr;
    }

    public function notice($label, $message, $color = '36')
    {
        $stream = $this->stream();
        fwrite($stream, $this->colorize($label, $color, $stream) . $message);
    }

    public function progressText($text)
    {
        $stream = $this->stream();
        fwrite($stream, $text);
        fflush($stream);
    }

    public function progressLabel($label)
    {
        $stream = $this->stream();
        fwrite($stream, $this->colorize($label, '36', $stream));
        fflush($stream);
    }

    public function dot()
    {
        $stream = $this->stream();
        fwrite($stream, $this->colorize('.', '90', $stream));
        fflush($stream);
    }

    /**
     * Wraps text in an SGR sequence when the target stream supports ANSI.
     */
    public function colorize($text, $code, $stream)
    {
        if (!$this->supportsColor($stream)) {
            return $text;
        }
        return "\033[{$code}m{$text}\033[0m";
    }

    private function stream()
    {
        return $this->routeToStderr ? STDERR : STDOUT;
    }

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
}
