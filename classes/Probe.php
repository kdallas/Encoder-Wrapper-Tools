<?php

class Probe
{
    // Returns: [
    //    'width', 'height', 'video_codec', 'is_hdr', 'hdr_mastering', 'primaries',
    //    'chroma_location', 'color_transfer', 'color_space', 'max_cll', 'max_fall',
    //    'dv_profile', 'dv_rpu_present', 'dv_el_present', 'dv_bl_compat',
    //    'audio_codec', 'audio_channels', // (Legacy/Main track info)
    //    'audio_tracks' => [], // (List of all audio streams)
    //    'subtitles' => [],
    //    'chapters' => bool
    // ]
    public static function analyze($filePath)
    {
        $ffprobe = Config::get('FFPROBE');

        if (!file_exists($ffprobe)) {
            throw new Exception("ffprobe not found at: " . $ffprobe);
        }

        // --- PASS 1: Metadata (Headers) ---
        // We removed the restrictive "show_entries" filter for streams.
        // We now use -show_streams -show_chapters to get EVERYTHING (including tags/language).
        $cmd1 = sprintf(
            '"%s" -hide_banner -loglevel warning -print_format json -show_chapters -show_streams -i "%s"',
            $ffprobe,
            $filePath,
        );
        $data1 = self::getJsonOutput($cmd1);

        // --- PASS 2: HDR Data (Packets) ---
        // We scan 50 packets to find the Video Frame Side Data (Mastering Display Metadata).
        $cmd2 = sprintf(
            '"%s" -hide_banner -loglevel warning -print_format json -show_frames -read_intervals "%%+#50" -show_entries "frame=side_data_list" -i "%s"',
            $ffprobe,
            $filePath,
        );
        $data2 = self::getJsonOutput($cmd2);

        if (!$data1) {
            return null;
        } // Data1 is critical. Data2 is optional (HDR only).

        // Init
        $width = 0;
        $height = 0;
        $primaries = null;
        $chromaLoc = null;
        $colorTransfer = null;
        $colorSpace = null;
        $videoCodec = 'unknown';
        $videoLang = null;
        $dvProfile = null;
        $dvRpuPresent = false;
        $dvElPresent = false;
        $dvBlCompat = null;

        $audioTracks = []; // Collection for all audio streams
        $subtitles = [];

        // Helper: Case-insensitive property getter for Tags
        $getTag = function ($obj, $key) {
            if (empty($obj) || !is_object($obj)) {
                return null;
            }
            // Check exact match first
            if (isset($obj->$key)) {
                return $obj->$key;
            }
            // Check case-insensitive
            foreach ($obj as $k => $v) {
                if (strcasecmp($k, $key) === 0) {
                    return $v;
                }
            }
            return null;
        };

        // Iterate streams (From Pass 1)
        if (isset($data1->streams)) {
            foreach ($data1->streams as $stream) {
                if (isset($stream->codec_type)) {

                    // --- VIDEO ---
                    if ($stream->codec_type === 'video') {
                        // Check for Cover Art / Attached Pictures
                        $disp = $stream->disposition ?? null;
                        $isAttached = (isset($disp->attached_pic) && $disp->attached_pic == 1);

                        // Only capture if it is NOT a cover art image
                        if (!$isAttached) {
                            $width = intval($stream->width ?? 0);
                            $height = intval($stream->height ?? 0);
                            $primaries = $stream->color_primaries ?? null;
                            $chromaLoc = $stream->chroma_location ?? null;
                            $colorTransfer = $stream->color_transfer ?? null;
                            $colorSpace = $stream->color_space ?? null;
                            $videoCodec = $stream->codec_name ?? 'unknown';
                            $vTags = $stream->tags ?? null;
                            $videoLang = $getTag($vTags, 'language');

                            // Dolby Vision configuration record (exposed by ffprobe for both
                            // MKV BlockAdditionMapping and MP4 dvcC/dvvC).
                            if (!empty($stream->side_data_list)) {
                                foreach ($stream->side_data_list as $sd) {
                                    if (($sd->side_data_type ?? '') === 'DOVI configuration record') {
                                        $dvProfile = intval($sd->dv_profile ?? 0);
                                        $dvRpuPresent = !empty($sd->rpu_present_flag);
                                        $dvElPresent = !empty($sd->el_present_flag);
                                        $dvBlCompat = isset($sd->dv_bl_signal_compatibility_id)
                                            ? intval($sd->dv_bl_signal_compatibility_id)
                                            : null;
                                        break;
                                    }
                                }
                            }
                        }
                    }

                    // --- AUDIO ---
                    elseif ($stream->codec_type === 'audio') {
                        $tags = $stream->tags ?? null;
                        $disp = $stream->disposition ?? null;

                        $lang = $getTag($tags, 'language') ?? 'und';
                        $title = $getTag($tags, 'title') ?? '';
                        $isDefault = isset($disp->default) ? $disp->default : 0;
                        $isForced  = isset($disp->forced) ? $disp->forced : 0;

                        // Per-track bitrate: ffprobe reports it when the container has
                        // statistics tags (mkvmerge's BPS). Fall back to the BPS tag.
                        $bitRate = null;
                        if (isset($stream->bit_rate) && is_numeric($stream->bit_rate)) {
                            $bitRate = intval($stream->bit_rate);
                        }
                        if ($bitRate === null) {
                            $bpsTag = $getTag($tags, 'BPS');
                            if (is_numeric($bpsTag)) {
                                $bitRate = intval($bpsTag);
                            }
                        }

                        $audioTracks[] = [
                            'index'    => $stream->index,
                            'codec'    => $stream->codec_name ?? 'opus',
                            'channels' => intval($stream->channels ?? 0),
                            'bit_rate' => $bitRate,
                            'lang'     => $lang,
                            'title'    => $title,
                            'default'  => $isDefault,
                            'forced'   => $isForced,
                        ];
                    }

                    // --- SUBTITLES ---
                    elseif ($stream->codec_type === 'subtitle') {
                        // Capture Subtitle Data
                        $tags = $stream->tags ?? null;
                        $disp = $stream->disposition ?? null;

                        // Now that we have the full stream object, getTag will find 'language' or 'LANGUAGE'
                        $lang = $getTag($tags, 'language') ?? 'und';
                        $title = $getTag($tags, 'title') ?? '';

                        $forced = isset($disp->forced) ? $disp->forced : 0;
                        $sdh    = isset($disp->hearing_impaired) ? $disp->hearing_impaired : 0;

                        $subtitles[] = [
                            'index'  => $stream->index,
                            'codec'  => $stream->codec_name ?? 'unknown',
                            'lang'   => $lang,
                            'title'  => $title,
                            'forced' => $forced,
                            'sdh'    => $sdh,
                        ];
                    }
                }
            }
        }

        // Backward Compatibility: Populate legacy keys using the first audio track found
        $mainAudio = $audioTracks[0] ?? ['codec' => 'opus', 'channels' => 0];
        $legacyAudioCodec = $mainAudio['codec'];
        $legacyAudioChannels = $mainAudio['channels'];

        // Check for Chapters
        $hasChapters = !empty($data1->chapters);

        // Parse HDR
        $hdrString = null;
        $maxCll = null;
        $maxFall = null;
        if ($data2 && !empty($data2->frames)) {
            foreach ($data2->frames as $frame) {
                if (!empty($frame->side_data_list)) {
                    foreach ($frame->side_data_list as $sd) {
                        if (isset($sd->side_data_type)) {
                            if ($sd->side_data_type === "Mastering display metadata") {
                                $hdrString = self::formatMasteringString($sd);
                            } elseif ($sd->side_data_type === "Content light level metadata") {
                                $maxCll  = isset($sd->max_content) ? intval(explode('/', $sd->max_content)[0]) : null;
                                $maxFall = isset($sd->max_average) ? intval(explode('/', $sd->max_average)[0]) : null;
                            }
                        }
                        // Stop scanning frames once we have everything we need
                        if ($hdrString !== null && $maxCll !== null) {
                            break 2;
                        }
                    }
                }
            }
        }

        return [
            'width'          => $width,
            'height'         => $height,
            'video_codec'    => $videoCodec,
            'video_lang'     => $videoLang,
            'is_hdr'         => ($hdrString !== null),
            'hdr_mastering'  => $hdrString,
            'primaries'      => $primaries,
            'chroma_location' => $chromaLoc,
            'color_transfer' => $colorTransfer,
            'color_space'    => $colorSpace,
            'max_cll'        => $maxCll,
            'max_fall'       => $maxFall,
            'dv_profile'     => $dvProfile,
            'dv_rpu_present' => $dvRpuPresent,
            'dv_el_present'  => $dvElPresent,
            'dv_bl_compat'   => $dvBlCompat,

            // Legacy Keys (For current BatchEncoder compatibility)
            'audio_codec'    => $legacyAudioCodec,
            'audio_channels' => $legacyAudioChannels,

            // New Data
            'audio_tracks'   => $audioTracks,

            'subtitles'      => $subtitles,
            'has_chapters'   => $hasChapters,
        ];
    }

    /**
     * Lightweight probe used by --scan: video width/height/codec only.
     * Prefers mkvmerge's header-only identification (no subtitle decoding,
     * which avoids decoder noise on files with DVD subtitles); falls back to
     * ffprobe when mkvmerge cannot read the file.
     * Returns null only when neither tool can identify the file.
     */
    public static function videoInfo($filePath)
    {
        $info = self::videoInfoFromMkvmerge($filePath);
        if ($info !== null) {
            return $info;
        }

        return self::videoInfoFromFfprobe($filePath);
    }

    private static function videoInfoFromMkvmerge($filePath)
    {
        $mkvmerge = Config::get('MKV_MRG');
        if (empty($mkvmerge) || !file_exists($mkvmerge)) {
            return null;
        }

        $cmd = sprintf('"%s" -J "%s" %s', $mkvmerge, $filePath, self::stderrRedirect());
        $data = self::getJsonOutput($cmd);
        if (!$data || !property_exists($data, 'tracks')) {
            return null;
        }

        $sawVideo = false;
        foreach ($data->tracks as $track) {
            if (($track->type ?? '') !== 'video') {
                continue;
            }
            $sawVideo = true;

            // Cover art is not listed as a track by mkvmerge, so the first
            // video track is the real one. Prefer coded pixels over display size.
            $props = $track->properties ?? null;
            $dims = $props->pixel_dimensions ?? $props->display_dimensions ?? null;
            if ($dims !== null && preg_match('/^(\d+)x(\d+)$/', $dims, $m)) {
                return [
                    'width'       => intval($m[1]),
                    'height'      => intval($m[2]),
                    'video_codec' => $track->codec ?? 'unknown',
                ];
            }
        }

        // A video track without usable dimensions: let ffprobe try.
        if ($sawVideo) {
            return null;
        }

        // A valid container with no video track (e.g. audio-only).
        return [
            'width'       => 0,
            'height'      => 0,
            'video_codec' => 'unknown',
        ];
    }

    private static function videoInfoFromFfprobe($filePath)
    {
        $ffprobe = Config::get('FFPROBE');

        // Missing tool: degrade to "unknown" for this file instead of
        // aborting the whole scan report.
        if (empty($ffprobe) || !file_exists($ffprobe)) {
            return null;
        }

        // -loglevel error keeps subtitle-stream warnings (PGS "unspecified
        // size") out of the scan output. -select_streams v returns every video
        // stream so cover art (attached_pic) can be skipped below.
        $cmd = sprintf(
            '"%s" -hide_banner -loglevel error -select_streams v -show_entries "stream=width,height,codec_name:stream_disposition=attached_pic" -print_format json -i "%s" %s',
            $ffprobe,
            $filePath,
            self::stderrRedirect(),
        );

        $data = self::getJsonOutput($cmd);
        // A failed probe yields {} (no "streams" key); an audio-only file
        // yields an empty streams array and is a valid result.
        if (!$data || !property_exists($data, 'streams')) {
            return null;
        }

        // Use the first real video stream; MP4 cover art is an attached picture.
        $stream = null;
        foreach ($data->streams as $candidate) {
            if (empty($candidate->disposition->attached_pic)) {
                $stream = $candidate;
                break;
            }
        }

        return [
            'width'       => intval($stream->width ?? 0),
            'height'      => intval($stream->height ?? 0),
            'video_codec' => $stream->codec_name ?? 'unknown',
        ];
    }

    /**
     * Redirects a probe tool's stderr to the null device. shell_exec() only
     * captures stdout, so file-level warnings/errors would otherwise land in
     * the --scan report.
     */
    private static function stderrRedirect()
    {
        return PHP_OS_FAMILY === 'Windows' ? '2>NUL' : '2>/dev/null';
    }

    private static function getJsonOutput($cmd)
    {
        $rawOutput = shell_exec($cmd);
        if ($rawOutput === null || $rawOutput === '') {
            return null;
        }

        $first = strpos($rawOutput, '{');
        $last  = strrpos($rawOutput, '}');
        if ($first === false || $last === false) {
            return null;
        }

        $json = substr($rawOutput, $first, ($last - $first + 1));
        $decoded = json_decode($json);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }
        return $decoded;
    }

    private static function formatMasteringString($sd)
    {
        $get = fn($val) => explode('/', $val ?? '0')[0];
        $gx = $get($sd->green_x ?? null);
        $gy = $get($sd->green_y ?? null);
        $bx = $get($sd->blue_x ?? null);
        $by = $get($sd->blue_y ?? null);
        $rx = $get($sd->red_x ?? null);
        $ry = $get($sd->red_y ?? null);
        $wx = $get($sd->white_point_x ?? null);
        $wy = $get($sd->white_point_y ?? null);
        $maxL = $get($sd->max_luminance ?? null);
        $minL = $get($sd->min_luminance ?? null);
        return "G({$gx},{$gy})B({$bx},{$by})R({$rx},{$ry})WP({$wx},{$wy})L({$maxL},{$minL})";
    }
}
