# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

> **Refer to README.md for user-facing documentation** — CLI arguments (including `--skip-size` and its `--vid-only`/`--aud-only` rescue companions), video/audio profiles, example commands, and the generated-script execution workflow. This file covers only internal architecture and conventions.

## Project Overview

A PHP 8.0+ CLI tool that generates PowerShell scripts for batch HEVC/Opus video transcoding and MKV remuxing. It orchestrates `NVEncC` (GPU video encode), `ffmpeg` (audio encode, subtitle extraction, custom mux), `mkvmerge` (final mux), and `mkvpropedit` (metadata editing). Designed for Windows with Git Bash path compatibility.

## Commands

```bash
# Run the tool (see README for full argument reference)
php run.php --path="..." --prefix=...

# Build the Phar and the single-file exe bundle
php build.php

# Full release package: Phar + exe + .env-example.yaml + zip
./build.sh
```

There is no test suite, linter, or package manager (no composer.json). `php build.php` writes `batch-encoder.phar` (with `run.php` as stub) and `build/batch-encoder.php`, a single-file concatenation of `classes/*.php` plus `run.php`. The standalone exe is packaged by phpacker from the single-file bundle rather than the Phar: PHP's phar stream wrapper misreads entry offsets when the archive sits on a UNC path, so a phar-based exe can only run from local drives. Verify changes by running `php run.php` against a temp directory of dummy/real media files and inspecting the generated `.ps1` output.

## Architecture

**Layout:** only `run.php` and `build.php` are executable PHP in the project root; every class lives in `classes/` as `<ClassName>.php`.

**Entry point & autoloading:** `run.php` uses `spl_autoload_register` to load classes by filename from `classes/` (resolved via `__DIR__`, so it works from any CWD and inside the Phar). It instantiates `BatchEncoder` with `$argv` and calls `->run()`.

**Core classes:**

| Class | Role |
|---|---|
| `BatchEncoder` | CLI arg parsing/validation, path sanitization wrappers, profile resolution, workflow dispatch, and the encode/custom script generators. Scan mode is delegated to `InfoScan`. |
| `InfoScan` | `--scan` workflow: expands sources via `SourceCollector`, sorts with `WindowsSort`, probes with `Probe::videoInfo()`, and renders the table/CSV report. |
| `SourceCollector` | Expands `--path` inputs into a flat media-file list (single files or `ScanDir` trees) with optional notice/progress callbacks; shared by the encode workflows and `InfoScan`. |
| `Console` | Scan output: stdout/stderr routing in CSV mode, TTY/`NO_COLOR`/`--no-color` detection, ANSI labels, and progress dots. |
| `PathTools` | Path normalisation/sanitisation (`sanitize`, `toWin`), robust file size lookup, and human-readable byte formatting. |
| `Probe` | Runs `ffprobe` in two passes: (1) JSON stream/chapter metadata — including the Dolby Vision configuration record and each audio track's `bit_rate`/`BPS` tag — and (2) frame side-data for HDR mastering display metadata. Returns unified array; returns null on unparseable files (callers fall back to defaults and continue). `videoInfo()` is the `--scan` probe: mkvmerge `-J` header identification first (no subtitle decoding), with ffprobe as fallback. |
| `Profiles` | Static `getVideo()`/`getAudio()` returning profile key → argument strings. Callable profiles accept dynamic overrides from `--q`, `--bitrate`, `--bitaud*`. `formatVideoExtraArgs()` separates video-specific args from audio-specific args. |
| `ScanDir` | Recursive or flat directory scanner filtered by extension (mkv, mp4). Static state — call `ScanDir::scan($path, $exts, $recursive, $onDir, $onWarning)`. The optional callbacks handle each directory entered and unreadable directories (used by `SourceCollector` for scan progress and routing warnings off stdout in CSV mode). |
| `WindowsSort` | Explorer-style filename comparator approximating `StrCmpLogicalW`: natural digits, case-insensitive, Windows punctuation weights, and ignorable `'`/`-`. Used by `InfoScan`. |
| `Config` | Static config loader; hardcoded defaults overlaid by `.env.yaml` (gitignored, resolved from the project root — `dirname(__DIR__)` — or alongside the `.phar` via `Phar::running(false)` when packaged). |

**Four workflows, dispatched by `BatchEncoder::run()`** (user-facing behavior documented in README):

1. **Standard encode** (`generateBatchFiles`): up to five `.ps1` scripts per file (`_vid`, `_aud`, `_sub`, `_mux`, `_del`). Each is omitted when it has nothing to do — no `_sub` without matching subtitles, no `_aud` for an `--aud-only` file, no `_vid` for a video-passthrough file. The final `_mux` is mkvmerge (see "Muxing" below). The per-track audio smart-logic (copy vs encode vs downmix) lives in the track loop here; the same loop applies `--langs`/`--default-lang` selection. For auto-encoded ≤2ch tracks it routes mono to `opus-mono` (no forced upmix) and derives the Opus target from the source bitrate — half the source, clamped to 48–96 kbps mono / 64–192 kbps stereo, with explicit `--bitaud*` overrides winning. `--audio-track=<source-stream-index>:<bitrate|copy>` (comma-separated/repeatable) sets a per-track Opus target (rewriting the resolved `-b:a`) or forces passthrough with `copy`; a bitrate on a track the smart rules already copy is ignored with a note. `copy` bypasses the profile and smart-copy rules entirely. Missing per-track bitrate is sampled from packets before falling back to fixed defaults. When no kept track is flagged default, an interactive TTY run (or `--prompt-default`) asks for one: the choice sets `$forcedDefaultIndex`, moves that track to the front of `$keepTracks` (changing the ffmpeg `-map` order and hence the `.mka` track IDs), and drives `$isDef`. `--default-lang` and existing source defaults suppress the prompt. Video passthrough (`--video=copy` global, or per-file via `--vid-only` rescue) shares one code path keyed on `$isVideoCopy`; audio passthrough (`--aud-only`) maps the source file's audio directly in the mux. Size filtering (`--skip-size`) happens earlier in `scanAndGroupTargets()`, which tags rescued files in `$skipMatchedPaths`.
2. **Custom mux / Assembler** (`generateCustomMuxFiles`): groups files from multiple `--path` inputs by normalized filename (casefolded, punctuation → spaces) and applies ffmpeg map/disposition args read from a text file.
3. **Custom props** (`generateCustomPropsFiles`): copies each file to the work path, then runs `mkvpropedit` with args from a text file.
4. **Info scan** (`InfoScan`): `--scan` reports each media file's name, size, and resolution to stdout. `--prefix` and profiles are not required, and no scripts are written; encode/custom workflow flags are rejected. `SourceCollector` expands paths and is shared with the encode workflows (scan adds AVI/ASF/MPG/WMV to the MKV/MP4 extension filter, overridable with `--ext`); `InfoScan` orders files with `WindowsSort` (Explorer order) and probes with `Probe::videoInfo()` (mkvmerge header identification with an ffprobe fallback). Progress dots track directories scanned and files probed, flushed as they occur; recursive reports add a Folder column relative to the matching `--path` root. `--csv` emits the rows as CSV to stdout and routes progress/notices to stderr via `Console`. Labels, the table header/separator, and progress dots are ANSI-coloured only when the target stream is a TTY (`NO_COLOR`, `--no-color`/`--no-colour`, and `TERM=dumb` are respected); CSV stdout is never coloured.

**Path handling convention:**
- Internally, all paths use forward slashes (`C:/path/file.mkv`).
- `sanitizePath()` normalizes: backslashes → forward, strips quotes, converts Git Bash `/c/path` → `C:/path`, resolves relative paths against CWD for Phar compatibility.
- `toWinPath()` converts back to backslashes only at the output boundary (`.ps1` content, tool invocation).
- Generated `.ps1` content quotes paths and titles with `psQuote()` — PowerShell single-quoted strings with `'` doubled and `"` escaped as `\"` for the Windows CRT/native argument parser. The PHP `exec()`/`shell_exec()` probes keep cmd.exe-style double quotes.
- File-existence/size checks try the Unix-style path first, then the Windows-style path.

## Muxing: why the final mux is mkvmerge

The standard workflow's final mux is **mkvmerge** (`MKV_MRG`), consuming the raw `.h265` directly. There is no intermediate `.mkv`. This replaced an older design that ran mkvmerge to build a `<name>__.mkv`, then muxed that with ffmpeg (`MKV_MUX`).

Two independent reasons ffmpeg cannot be the final muxer:

1. **ffmpeg cannot mux raw HEVC at all.** It fails with `Can't write packet with unknown timestamp`, or writes corrupt output even with `-r` (reproduced on ffmpeg 5.1.2 and 8.0.1). The old `__.mkv` existed purely to hand ffmpeg a timestamped Matroska to read.
2. **ffmpeg drops MKV attachments** — embedded subtitle fonts are silently lost.

mkvmerge reads raw HEVC natively and derives the frame rate from the SPS VUI (`default_duration=41708333` for 24000/1001), so no `--default-duration` hint is needed. `MKV_MUX` survives only for the custom-mux workflow, which feeds it ffmpeg args from a user-supplied file.

### mkvmerge CLI semantics (v96) — the rules that corrupt output silently

These differ from ffmpeg's model and are not obvious:

- **Per-file options bind to the *following* input file**, not the preceding one. `--language 1:eng file.mkv` applies to `file.mkv`; `file.mkv --language 1:eng` silently does nothing. This is the inverse of ffmpeg's post-file `-disposition:a:N`.
- **Track-selection flags** (`-D`/`-A`/`-S`, `--no-chapters` — the `--no-*` / `-x-tracks` family) apply to the **next file only**.
- **Track-property options** (`--language`, `--default-track-flag`, `--track-name`, `--sync`, `--forced-display-flag`, …) **persist to every following file**. This is the dangerous one — a stale `--default-track-flag 1:1` is re-applied to later inputs. **Every input must re-declare its own properties explicitly**; never rely on a value carrying through.
- Track IDs are the **input file's** IDs (`mkvmerge -i`), not output positions.
- An option naming a TID the file does not contribute is a **warning, not an error** (exit 0), so mistakes degrade quietly rather than failing loudly.
- An input contributing **zero** tracks is accepted (exit 0). This is what lets the source be appended as a chapters/attachments-only input via `-D -A -S`, so no separate attachment probe is needed.
- Output track order is sorted **by type** (video → audio → subtitles), then input order. No `--track-order` is required.
- **`--audio-tracks` selects but does not reorder.** The list order has no effect on output order. Reordering a direct-source audio passthrough needs a complete `--track-order`; a partial order is dangerous because unlisted tracks are appended at the end (a list of only audio tracks puts the video after the audio). The standard encode path reorders at the ffmpeg `-map` stage instead.

### Chapter merging hazard

**ffmpeg takes chapters from the single input named by `-map_chapters`; mkvmerge merges chapters from *every* input.** The audio job does not pass `-map_chapters -1`, so ffmpeg copies the source's chapters into the `.mka`. Muxing that `.mka` alongside the source without `--no-chapters` on the audio input produces **doubled chapters**. That flag is load-bearing.

### Input shapes in `generateBatchFiles()`

The mux is built per-file in four shapes. All emit each input's options *before* that input's path:

| Shape | Condition | Inputs, in order |
|---|---|---|
| A | normal encode | `.h265` → `outAud` (`-D -S --no-chapters`) → subtitle files → source (`-D -A -S --no-global-tags --no-track-tags`, for chapters + attachments) |
| B | `--video=copy`, or a `--vid-only` rescue | source (`-A -S`, video + chapters + attachments) → `outAud` |
| C | a `--aud-only` rescue | `.h265` → source (`-D -S --audio-tracks …`, audio + chapters + attachments) |
| D | `--video=copy` **and** `--aud-only` | source once (`-S --audio-tracks …`) — the ffmpeg path used to open it twice. Shapes C/D emit a complete `--track-order` when the prompt reordered the audio. |

`--default-track-flag` is always emitted: mkvmerge's natural defaults differ from ffmpeg's, so omitting it changes the output. Video gets `0:1`, and audio tracks get `:1`/`:0` from the same `$isDef` decision that drives ffmpeg's `-disposition:a:N`.

## Opus and container notes

- **Opus pre-skip / `CodecDelay`** is 312 samples ≈ 6.5 ms. Ogg signals it via granule positions, Matroska via `CodecDelay` (6500000 ns). The spec leaves the interaction with block placement ambiguous, so ffmpeg and mkvmerge resolved it differently — this was the origin of the "very slight pops" that motivated the `__.mkv` intermediate in 2022.
- **`Error parsing Opus packet header`** is ffmpeg's own Opus parser flushing at EOF — innocuous, exactly once per file regardless of duration, and independent of which muxer wrote the file (ffmpeg trac #11433). It appears whenever ffmpeg *reads* Opus-in-MKV, but no longer during muxing now that mkvmerge does the final mux.
- **ffprobe stream index vs mkvmerge track ID.** `Probe` records ffprobe's `stream.index` and the mux passes those to mkvmerge as track IDs. For files from ffmpeg/mkvmerge/NVEncC these coincide, but they are different numbering schemes and will diverge on files with unusual Matroska TrackNumbers.
- **Dolby Vision passthrough.** `Probe` reads ffprobe's `DOVI configuration record` stream side data (MKV BlockAdditionMapping / MP4 dvcC). When present, the video job appends `--dolby-vision-profile copy` and, if `rpu_present_flag`, `--dolby-vision-rpu copy`. NVEncC outputs BL+RPU only, so profile 7 (BL+EL) is signalled as `8.1` instead of `copy`; the EL is discarded, as with any re-encode. NVEncC needs libdovi and auto-enables `aud pic-struct buf-period repeat-headers`; mkvmerge then writes the DOVI config record from the raw HEVC. P8.1 keeps its HDR10 metadata; P8.4 maps to `arib-std-b67`, P5 gets BT.2020/PQ from the stream, and P8.2's SDR base stays SDR.

## Verifying a mux change

Payload equality is the only convincing test — container metadata legitimately differs between muxers.

```bash
# video payload (no decode)
ffmpeg -v error -i out.mkv -map 0:v -c copy -f hevc - | md5sum
# audio decoded to PCM — avoids Ogg/Matroska framing differences
ffmpeg -v error -i out.mkv -map 0:a -f s16le - | md5sum
```

Compare those hashes against the reference, then use `mkvmerge -J` for duration, track flags/languages, chapters and attachments. Note `mkvmerge -J` reports tags only as `num_entries` — use `mkvmerge -i` for tag counts, and `mkvinfo` for actual tag contents (`mkvmerge -J` has reported global tags unreliably, observed on v103). File size and container duration will differ between muxers by ~0.1%; identical payload hashes are what matter.

## Code formatting

`.php-cs-fixer.dist.php` pins `@PER-CS3x0`. Three environment gotchas are encoded in that config: files are CRLF on disk (LF in git), so `setLineEnding("\r\n")` is required or every line is rewritten; the cache is disabled because the SMB share cannot be written; and php-cs-fixer cannot write in place on that share at all (`is_writable()` false-negative) — format on local disk and copy back.

## Important constraints

- **No dependencies** — pure PHP with no Composer packages. All tool invocations are via `exec()`/`shell_exec()`.
- **Windows-first** — the generated `.ps1` files are PowerShell scripts; `Config` defaults point to Windows paths.
- **Backup files are gitignored** — `*-bak*` patterns exclude the numerous `.php-bak*.php` files. Only the canonical `.php` files are source of truth.
- **`.env.yaml` is local-only** — never committed; each environment has its own tool paths. `.env-example.yaml` is the documented template.
- **The exe is built from a single-file bundle, not the Phar** — `build/batch-encoder.php` is a concatenation of the classes and `run.php`; phpacker embeds that directly, so the `.exe` runs from UNC/network paths. A phar-based exe cannot: PHP's phar stream wrapper misreads entry offsets on UNC paths, and `run.php` detects the `phar:////` prefix and exits with an explanatory error. `phpacker.json` therefore points `src` at the bundle.
