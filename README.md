# **Batch Video Encoder Wrapper Tools**

This readme provides a comprehensive overview of the PHP-based batch video encoding system designed to automate high-quality HEVC/Opus transcoding and complex remuxing workflows.

A robust, configurable batch automation tool written in PHP. It generates PowerShell scripts to process video files (MKV/MP4) using `ffmpeg`, `mkvmerge`, `mkvpropedit`, and `NVEncC`.

> **Prefer not to install PHP?** The [standalone Windows executable](https://github.com/kdallas/Encoder-Wrapper-Tools/releases) bundles PHP. Download `batch-encoder-win-x64.zip` from the latest release, extract it, configure `.env.yaml`, and run `batch-encoder.exe`; the external tools below are still required.

It automates the complex chain of **Video Encoding** (NVEnc/HEVC), **Audio Processing** (Smart Copy/Opus/AAC), **Subtitle Extraction**, **Chapter Preservation**, and final **Muxing**. Beyond standard encoding, it now supports advanced **"Assembler"** workflows for merging streams from multiple sources and editing file metadata in batches.

<br>

---
<br>

## **Features**

- **Batch & Recursive Processing**: Automatically scans directories for `.mkv` and `.mp4` files, with optional recursive subdirectory support.
- **Multi-Source "Assembler" Mode**: Can scan multiple input paths simultaneously (`--path="A/" --path="B/"`) and group files by fuzzy filename matching to merge video from one source with audio/subs from another.
- **Custom Muxing Engine**: Supports "Passthrough" mode where complex `ffmpeg` mapping logic (maps, dispositions, metadata) is read from a text file and applied to batches of files.
- **Metadata Editing**: Includes a mode for `mkvpropedit` to perform in-place updates of track flags and titles without full file remuxing.
- **Intelligent HDR Handling**: Detects HDR10 metadata (Mastering Display Metadata, MaxCLL/MaxFALL) and automatically configures NVEncC with correct transfer characteristics and color matrices. Dolby Vision profile/RPU metadata is detected and copied through the encode, so DV survives the transcode.
- **Smart Audio Logic**: Analyzes source audio streams **per-track**; if the source is already Opus or AAC and matches the target profile (e.g., Opus 2.0 -> Opus 2.0), it defaults to a lossless copy (`.mka`) instead of re-encoding. Supports mixed-format outputs (e.g., keeping an AC-3 commentary with `--audio-track=1:copy` while encoding DTS 5.1 to Opus).
- **Subtitle & Chapter Extraction**: Preserves original chapters and extracts English-language subtitles while filtering out SDH (Hearing Impaired) tracks.
- **Encoder-Level Automation**: Video level is left to NVEncC (`--level auto`) for every encoding profile; resize/crop/VPP modifiers are folded into the encode automatically.
- **Modular Script Generation**: Creates separated PowerShell scripts (`_vid`, `_aud`, `_sub`, `_mux`, `_del`) for modular execution.
- **Git Bash / Windows Friendly:** Accepts paths in both Windows (`C:\Path`) and Git Bash (`/c/Path`) formats.
- **Video Post-Processing (VPP)**: Built-in support for debanding and edge-leveling filters.

<br>

## **Requirements**

- **PHP 8.0+ (CLI)**: Required only when running from source: [PHP for Windows](https://windows.php.net/download/). The [standalone release](https://github.com/kdallas/Encoder-Wrapper-Tools/releases) already bundles PHP.
- **NVEncC**: Used for GPU hardware-accelerated HEVC video encoding: [Rigaya NVEnc](https://github.com/rigaya/NVEnc/releases).
- **FFmpeg Utils**: (`ffmpeg.exe` & `ffprobe.exe`) Required for audio encoding, stream analysis, and muxing: [Gyan builds](https://www.gyan.dev/ffmpeg/builds/).
- **MKVToolNix**: (`mkvmerge.exe` & `mkvpropedit.exe`) Used for container operations and metadata editing: [MKVToolNix](https://mkvtoolnix.download/downloads.html#windows).
- **Windows PowerShell**: Required to execute the generated `.ps1` batch files.

<br>

## **Configuration**

The system is configured via `.env.yaml` with fallback to paths in `classes/Config.php`. Ensure the following paths are correct for your environment:

- **Tools**: Define absolute paths for MKV_MRG, MKV_PED, VID_ENC, AUD_ENC, and FFPROBE.
- **Default Paths**: Set DEFAULT_WRK_PATH for temporary/final media files and DEFAULT_JOB_PATH for the generated scripts.

`.env-example.yaml`:
```yaml
# Tool Paths
MKV_MRG: "E:/Apps/mkvtoolnix/mkvmerge.exe"    # Final mux for the standard workflow
MKV_PED: "E:/Apps/mkvtoolnix/mkvpropedit.exe"
VID_ENC: "E:/Apps/NVEnc/NVEncC64.exe"
AUD_ENC: "E:/Apps/ffmpeg/ffmpeg.exe"          # Audio encoding and subtitle extraction
MKV_MUX: "E:/Apps/ffmpeg/ffmpeg.exe"          # Custom-mux workflow only (ffmpeg args from file)
FFPROBE: "E:/Apps/ffmpeg/ffprobe.exe"

# Defaults
DEFAULT_WRK_PATH: "E:/temp/"
DEFAULT_JOB_PATH: "./output/"
```

`classes/Config.php`:
```php
class Config
{
    // --- DEFAULTS (Fallback if .env.yaml is missing) ---
    private static $defaults = [
        'MKV_MRG' => 'E:/Apps/mkvtoolnix/mkvmerge.exe', // Final mux for the standard workflow
        'MKV_PED' => 'E:/Apps/mkvtoolnix/mkvpropedit.exe',
        'VID_ENC' => 'E:/Apps/NVEnc/NVEncC64.exe',
        'AUD_ENC' => 'E:/Apps/ffmpeg/ffmpeg.exe', // Audio encoding and subtitle extraction
        'MKV_MUX' => 'E:/Apps/ffmpeg/ffmpeg.exe', // Custom-mux workflow only (ffmpeg args from file)
        'FFPROBE' => 'E:/Apps/ffmpeg/ffprobe.exe',

        // DEFAULTS (Also set in .env, then can be overridden via CLI)
        'DEFAULT_WRK_PATH' => 'E:/temp/',  // Where temporary encoding artifacts (h265, opus, mkv) are stored
        'DEFAULT_JOB_PATH' => './output/', // Where the generated .ps1 scripts are saved
    ];
}
```

<br>

## **Usage**

Run the application from the terminal using the following syntax:

```bash
./run.php --path="[Source Path]" --prefix="[Output Name]" [Options]
```

When using the standalone executable, substitute `.\batch-encoder.exe` for `./run.php` in the examples below.

## **Core Arguments**

| **Argument &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp; &nbsp;** | **Description** |
| --- | --- |
| `--path` | **Required.** The source path. Can be used multiple times for multi-source merging. |
| `--prefix` | **Required**, except with `--scan`. A unique name for the job batch (names the output `.ps1` files). |
| `--recursive` | Enables recursive scanning of subdirectories. |
| `--scan` | Reports media info to stdout instead of generating scripts. `--scan` prints a table of each MKV, MP4, AVI, ASF, MPG, or WMV file's name, size, and resolution, sorted in Windows Explorer order. `--prefix` is not required. Combine with `--recursive` to include subdirectories; recursive reports add a Folder column showing each file's folder relative to the scanned root (`.` for root files). Progress dots show each directory scanned and each file probed before the report. Labels and progress are ANSI-coloured when writing to a terminal (honours `NO_COLOR` and `--no-color`/`--no-colour`); CSV output is never coloured. Cannot be combined with `--custom-mux`, `--custom-props`, `--skip-size`, `--vid-only`, or `--aud-only`. |
| `--ext` | Comma-separated list of extensions for `--scan`, overriding the default set (e.g. `--ext=mkv` or `--ext=mkv,mp4`). Case-insensitive; leading dots are ignored; repeatable. Only valid with `--scan` (explicitly named `--path=file.ext` inputs are always included). |
| `--csv` | With `--scan`, emits CSV to stdout instead of the table. Columns are `Folder,File,Size,Resolution` when `--recursive` is set, otherwise `File,Size,Resolution`. Progress dots and notices go to stderr, so stdout can be redirected directly to a `.csv` file. |
| `--no-color` | Disables ANSI colour output for this run. `--no-colour` is accepted as an alias; the `NO_COLOR` environment variable has the same effect. |
| `--out-path` | Overrides the work path where intermediate/final media is written (default: `DEFAULT_WRK_PATH` from `.env.yaml`). |
| `--job-path` | Overrides the directory the generated `.ps1` scripts are written to (default: `DEFAULT_JOB_PATH` from `.env.yaml`). |
| `--skip-size` | Skips source files smaller than the given size, excluding them from all generated `.ps1` outputs (Format: `500MB` or `1.5GB`; decimal values allowed). MB/GB are treated as binary units (MiB/GiB). Standard workflow only — rejected with `--custom-mux`/`--custom-props`, since those pair files across `--path` inputs and dropping individual files would break the input mapping. |
| `--vid-only` | Companion to `--skip-size`. Size-matched files are rescued instead of dropped: the video encode is skipped and the final mux takes video from the original source (audio/subs/chapters still processed). Requires `--skip-size`; mutually exclusive with `--aud-only`. |
| `--aud-only` | Companion to `--skip-size`. Size-matched files are rescued instead of dropped: the audio encode is skipped and the final mux takes the selected audio tracks from the original source (video/subs/chapters still processed). Requires `--skip-size`; mutually exclusive with `--vid-only`. |
| `--custom-mux` | Path to a text file containing raw `ffmpeg` args for custom remuxing jobs. |
| `--custom-props` | Path to a text file containing `mkvpropedit` args for metadata updates. |
| `--title` | Sets the global Title metadata. Use `--title=""` to strip the title entirely. |
| `--video` | Selects the video profile (e.g., `2pass`, `cqp`, `copy`). Default: `default`. |
| `--audio` | Selects the audio profile (e.g., `opus-5.1`, `copy`). Default: `default`. |
| `--resize` | Resizes the output video (Format: `WxH`, e.g., `--resize=1920x1080`). |
| `--crop` | Crops the input video (Format: `Left,Top,Right,Bottom`, e.g., `--crop=0,140,0,140`). |
| `--vpp` | Apply hardware video pre-processing filters (`edge`, `deband`, `both`, `none`). |
| `--q` | Overrides the constant quality (CQP) value (e.g., `--q=18`). |
| `--bitvid` | (Also `--bitrate`). Sets target bitrate (Kbps) for 2pass mode (e.g., `--bitvid=2000`). |
| `--bitaud` | (Also `--abitrate`). Sets global target bitrate for Opus audio transcode (e.g., `--bitaud=300k`). |
| `--bitaud-51` | Overrides target bitrate specifically for 5.1/7.1 channel downmix/encodes (e.g., `--bitaud-51=400k`). |
| `--bitaud-20` | Overrides target bitrate specifically for stereo/mono channel downmix/encodes (e.g., `--bitaud-20=150k`). |
| `--audio-track` | Per-track audio override, keyed to the source stream index shown as `Trk n` in the console. A bitrate sets the Opus target (`--audio-track=2:128k`); `copy` forces that track to passthrough regardless of source codec (`--audio-track=1:copy,2:128k`). Accepts comma-separated entries and may be repeated. Takes precedence over `--bitaud-20`, `--bitaud`/`--abitrate`, and the automatic source-derived target. |
| `--langs` | Comma-separated language codes. Only matching audio tracks are kept and encoded (e.g., `--langs=eng,jpn`). Matching is the same as `--default-lang`: case-insensitive, regional variants (`en-US` matches `en`), and 2/3-letter ISO prefixes (`en` matches `eng`). If nothing matches, all tracks are kept with a warning. Default: keep all tracks. |
| `--default-lang` | Marks the first audio track matching this language as the default track in each output file (e.g., `--default-lang=eng`). In each file, only the first match is flagged. Falls back to the source file's own default flag when unset. Disables the default-audio prompt. |
| `--prompt-default` | Forces the default-audio prompt even when stdin is not a terminal (e.g. `echo 2 \| ./run.php ... --prompt-default`). Normally the prompt appears automatically only when stdin is a terminal. The chosen track is moved to audio track 1 and flagged default; enter `0` or press Enter to skip. |
| *(any other `--flag`)* | **Passthrough to NVEncC** (standard encode workflow). Any `--flag[=value]` that does not match a known option above is collected and passed to NVEncC as `--flag value`, quoted where needed, or as a bare switch for `--flag`. Known audio keys (`--bitaud*`, `--abitrate`, `--audio-track`) are filtered out so they never reach the video encoder. Examples: `--tune=uhq`, `--vpp-edgelevel="strength=4,threshold=28"`. |

<br>

---

## **Advanced Workflows**

### **1. Custom Muxing (The Assembler)**

This mode allows you to merge streams from multiple files (e.g., Video from Source A + Audio from Source B) using a custom mapping definition.

* **How it works**: The script scans all provided `--path` inputs. It groups files by their "fuzzy" filename (ignoring punctuation/case).
* **Usage**: Provide a `params.txt` file containing standard `ffmpeg` arguments.

**Command:**
```bash
./run.php --path="X:/VideoSource/" --path="G:/AudioSource/" --prefix="MyRemux" --custom-mux="mux-params.txt"
```

**Example `mux-params.txt` :**
```text
-map 0:v:0
-map 1:a:1 -map 1:a:0
-map 1:s -map 1:t?
-map_chapters 1
-c copy
-disposition:a:0 default
-metadata:s:a:0 title="Japanese"
-metadata title=""
```
*Result: Generates a batch script that combines the video from the first path with audio/subs from the second path, applying the specific map order and metadata flags defined in the text file.*

### **2. Custom Property Editing**

This mode allows you to modify file headers (Default flags, Track Names) in-place without remuxing the entire file.

* **How it works**: It copies the source file to the output directory, then runs `mkvpropedit` on the copy.
* **Usage**: Provide a `props.txt` file containing `mkvpropedit` selectors.

**Command:**
```bash
./run.php --path="X:/Library/" --prefix="FixFlags" --custom-props="props.txt"
```

**Example `props.txt` :**
```text
--edit track:a1 --set flag-default=0
--edit track:a2 --set flag-default=1
--edit track:s1 --set name="Full Subs"
```

<br>

---

## **Profiles**

### **Video Profiles**

- **2pass**: Variable Bitrate (VBR) targeting a specific bitrate (default: 1200).
- **cqp**: Constant Quality mode (default Q: 20) using 10-bit depth.
- **basic**: Same VBR encode as `2pass`, but trims the non-essential extras (temporal AQ, lookahead, etc.) for a faster/lighter encode. Accepts `--bitrate`/`--bitvid`.
- **copy**: Passthrough mode. Copies the video stream as-is without encoding.

### **Audio Profiles**

- **opus-8-6**: Downmixes 7.1 source and encodes to 5.1 channel Opus at 320Kb VBR (better than AC3 640Kb).
- **opus-5.1**: Encodes to 5.1 channel Opus at 224Kb.
- **opus-pans**: Downmixes to stereo at 128Kb with a center channel volume boost.
- **opus-mono**: Encodes to 1.0 channel Opus at 64Kb (or the source-derived target). Selected automatically for mono sources under `default`.
- **opus-stereo**: Encodes to 2.0 channel Opus at 100Kb (or the source-derived target).
- **aac-opus**: Generic Opus encode (relies on `--abitrate`/`--bitaud`, default 224Kb) with no channel mapping. Unlike the other encoding profiles, an AAC source is encoded to Opus rather than copied — use it when you specifically want Opus regardless of the source codec.
- **copy**: Directly copies the source audio stream (wraps in `.mka` container).
- **default**: Smart Encode (Opus 5.1, stereo, or mono depending on source). For ≤2ch tracks, the target bitrate is derived from the source track.

### **Smart Copy Notes**
- If you select `default` or `opus-stereo`, but the source file is **already** in that format (e.g., source is Opus 2.0 and you requested `opus-stereo`), the script will automatically switch to **Copy Mode** to prevent quality loss. The same applies to `opus-mono` with mono Opus sources.
- Both "upmix" and downmix checks ensure the source and target aren't the same channel layout or trying to increase channels (e.g. 2.0 to 5.1).
- Mono sources stay mono in automatic mode — the `default` profile selects `opus-mono` instead of forcing a stereo upmix.
- For auto-encoded ≤2ch tracks, the Opus target is half the source track's bitrate, clamped to 48–96 kbps for mono and 64–192 kbps for stereo. Explicit `--bitaud-20`/`--bitaud`/`--abitrate` values override this, and `--audio-track=<source-index>:<bitrate>` overrides everything for a single track. Use `--audio-track=<source-index>:copy` to keep that track untouched (passthrough) while the rest are encoded. If the container carries no bitrate metadata, it is sampled from the track's packets; if that fails, the fixed defaults (100Kb stereo, 64Kb mono) are used.
- Similarly, if the source is AAC and the number of channels isn't changing from 5.1 to 2.0 -- then **Copy Mode** is used (the `aac-opus` profile is the exception: it encodes AAC to Opus instead of switching to copy). This is due to the performance of AAC and Opus being comparable for little yielded improvement in compression.

### **Default Audio Selection**
- When none of the kept audio tracks is flagged default, an interactive run prompts for one. The chosen track is moved to the first audio position and flagged default; the remaining tracks keep their source order.
- Processing lines are printed in output order and prefixed with the output audio position (`Out 1: Trk 2 ...`). The `Trk` number remains the source stream index used by `--audio-track`.
- The prompt appears only when stdin is a terminal, so piped/automated runs are unaffected. Use `--prompt-default` to force it (and pipe a selection if desired). Enter `0` or press Enter to skip.
- `--default-lang` and any source default flag suppress the prompt. In interactive mode, files with a single kept audio track are flagged default without asking.

<br>

## **Example Commands**

**Note:** Assuming your `run.php` is set to executable (`chmod +x run.php`), or substitute the commands with: `php run.php` below.

**Resolution Info Scan (no encode):**
```sh
./run.php --path="X:\Movies\1990s" --scan --recursive
```

**Scan to CSV:**
```sh
./run.php --path="X:\Movies\1990s" --scan --recursive --csv > movies.csv
```

**Standard High-Quality Recursive Batch:**
```sh
./run.php --path="D:\TV\ShowName" --prefix=ShowName --video=cqp --q=18 --recursive
```

**720p Encode (from higher resolution source):**
```sh
./run.php --path="C:\Movies\MyMovie.mkv" --prefix=MyMovie --video=2pass --resize=1280x720
```

**Cropped Movie with Debanding:**
```sh
./run.php --path="C:\Files\Movie.mkv" --prefix=Clipped --crop=0,140,0,140 --vpp=deband
```

**TV Show using Linux path:**
```sh
./run.php --path="/e/Downloads/TV_Show/" --prefix="Season1"
```

**Anime Optimization (Deband + Stereo Audio):**
```sh
./run.php --path="/e/Anime/Series/" --prefix="AnimeBatch" --video=2pass --bitvid=1000 --vpp=deband --audio=opus-stereo
```

**Default Video Encode (vbrhq 1200) with 7.1 to 5.1 Downmix:**
```sh
./run.php --path="C:\Movies\MyMovie.mkv" --prefix=MyMovie --audio=opus-8-6
```

**Multi-Track Audio Encoding with Specific Bitrates and Filter Overrides:**
```sh
./run.php --path="C:\Movies\MyMovie.mkv" --prefix=MyMovie --video=2pass --vpp-edgelevel="strength=4,threshold=28" --tune=uhq --bitrate=4250 --bitaud-51=400k --bitaud-20=150k
```

**Clean Remux (Strip Title + Copy Streams):**
```sh
./run.php --path="C:\Movies\MyMovie.mkv" --prefix=CleanMovie --video=copy --audio=copy --title=""
```

**Multi-Source Merge (Video from X, Audio from G):**
```sh
./run.php --path="X:/Video/" --path="G:/Audio/" --prefix="MergeBatch" --custom-mux="mux.txt"
```

**Ignore Samples/Trailers (Skip Undersized Files in a Downloads Folder):**
```sh
./run.php --path="D:\Downloads\MyShow.S02" --prefix=MyShow --video=2pass --bitrate=2500 --skip-size=100MB
```
*Result: Any source file under 100 MB (e.g., samples, trailers, or other junk from torrent packs) is logged and skipped during the scan, producing no `.ps1` outputs; everything else is encoded as usual.*

**Rescue Undersized Files Without Re-Encoding the Video:**
```sh
./run.php --path="D:\Downloads\MyShow.S02" --prefix=MyShow --video=2pass --bitrate=2500 --skip-size=990MB --vid-only
```
*Result: Files under 990 MB are rescued instead of dropped — they skip the NVEnc video encode and the final mux takes the video (and chapters) straight from the source, while audio/subs are still processed into their `.ps1` outputs. All other files in the same run get the full encode. Swap `--vid-only` for `--aud-only` to keep the original audio instead.*

<br>

## **Output**

Upon completion, the application generates up to five PowerShell scripts in the job directory. Some are omitted when they have nothing to do — there is no `_sub.ps1` when the source has no matching subtitles, and no `_aud.ps1` for `--aud-only` files:

- **\[Prefix\]\_vid.ps1**: Runs the hardware video encoding.
- **\[Prefix\]\_aud.ps1**: Processes the audio streams.
- **\[Prefix\]\_sub.ps1**: Extracts and prepares subtitle files.
- **\[Prefix\]\_mux.ps1**: Merges video, audio, subs, and chapters into the final MKV with `mkvmerge`. Video is muxed straight from the raw HEVC output, and any attachments embedded in the source (such as subtitle fonts) are carried across.
- **\[Prefix\]\_del.ps1**: Cleans up all intermediate temporary files.

## **Workflow**

You can run the first 3 jobs sequentially or in parallel (e.g., run `_vid` and `_aud` at the same time).

```sh
./Prefix_vid.ps1
./Prefix_aud.ps1
./Prefix_sub.ps1
# Wait for above to finish
./Prefix_mux.ps1
# Verify file, then clean up
./Prefix_del.ps1
```

<br>

---
<br>

## **Why? aka quick history...**

Yes, there are many great wrapper tools already for encoding and multiplexing! Handbrake is a good example. I started using NVEnc as a CLI tool long before thinking about encoding audio. For me it was only about taking old media that was typically in H.264 (but occupied a lot of storage) and trying to get those file sizes down without any perceptual loss in quality.

NVEnc was the first time I had seen the potential for leveraging my Nvidia GPU for video transcoding whilst really tweaking the params -- and I was blown away by its performance. Initially the quality wasn't as good for equal bitrates compared with pure CPU-based encodes (which is a complicated topic), but current iterations of cards with huge arrays of CUDA cores has made it possible to transcode in minutes what used to take several hours. So any meagre quality differences aside, the encode times make it all worth it.

Naturally using this tool in isolation meant having to re-mux the source audio manually into a new MKV.  Once I started encoding whole directories of content, it was becoming tiresome. But I didn't want to lose all the preset parameters I'd been using or try to shoehorn them into another wrapper tool.  Naturally this evolved to batch files, manually created, then eventually crudely automated into a single CLI script with fixed hand-coded params. Written in PHP since it's my daily driver, (if you want to fork and migrate to Python or a Bash script -- knock yourself out).
