# E-SEQ MIDI Converter for WordPress

E-SEQ MIDI Converter is a public-facing WordPress plugin that converts batches of Yamaha E-SEQ song files to Standard MIDI files and Standard MIDI files back to E-SEQ. It was built for [alexanderpeppe.com](https://www.alexanderpeppe.com/) and uses a bounded, native-PHP port of the conversion engine from [APS MIDI Prep Tool](https://www.alexanderpeppe.com/aps-midi-prep-tool/).

![E-SEQ MIDI Converter interface](docs/converter-interface.png)

The plugin performs each conversion in one stateless request, returns the result directly to the browser, and does not retain uploaded or converted files. No Python runtime, shell command, Composer dependency, or external conversion service is required.

## Features

- Convert normal Disklavier `.FIL`, `.ESQ`, and `.ESEQ` songs to SMF0 MIDI.
- Read the known `Q11V1.00` E-SEQ variant.
- Convert Clavinova/CVP `.MDA` songs to SMF0 MIDI.
- Convert SMF0 and SMF1 MIDI to Disklavier `.FIL` or Clavinova `.MDA`.
- Use APS's updated Yamaha header, tempo, meter, and SysEx timing model.
- Retain original FIL, Q11, and MDA headers through MIDI text metadata for return conversion.
- Prepare fresh Disklavier MIDI with MID2ESEQ-compatible timing and Yamaha pedal layers, with explicit preservation options.
- Remove startup channel-volume mutes that can silence converted MIDI.
- Preserve original controller data instead by turning repair off under **Options**.
- Select many files at once or use drag and drop.
- Track measured upload progress and the conversion state of every file independently.
- Cancel, retry, remove, or download individual files without restarting the batch.
- Wait and retry automatically on HTTP 429 and 503 responses.
- Preview the original and converted performances using a local piano synthesizer and compare note attacks, timing, tempo and pedal messages.
- Edit embedded FIL and MIDI song titles before downloading.
- Download all successful results in a client-built ZIP.
- Rebuild missing or damaged `PIANODIR.FIL` directories from existing FIL songs, with optional order and title recovery.
- Review the controller display and export 720 KB FAT12 IMG or HFE v1 disks. The browser splits large collections across disks.
- Prepare a Disklavier-ready `.FIL` set with a generated `PIANODIR.FIL`, hardware-safe song names, and an optional disk title.
- Avoid retaining uploaded or converted files on the server.
- Use a responsive, keyboard-accessible interface styled for alexanderpeppe.com.
- Bound file sizes, event counts, ticks, SysEx payloads, generated markers, tracks, chunks, request rates, and server concurrency.

## Requirements

- WordPress 6.2 or newer.
- 64-bit PHP 7.4 or newer.
- A modern browser with JavaScript, `Blob`, typed arrays and File APIs. Playback also uses Web Audio.
- A PHP/WordPress upload limit large enough for the files being submitted.

The public endpoint uses WordPress's `admin-post.php`. Pretty permalinks are not required.

## Installation

### Install a release ZIP

1. Download `eseq-midi-converter-1.4.1.zip` from a release or build it locally with `./scripts/build-release.sh`.
2. In WordPress, open **Plugins → Add New → Upload Plugin**.
3. Select the ZIP, choose **Install Now**, and activate **E-SEQ MIDI Converter**.
4. Add `[eseq_midi_converter]` to a page or post.

### Install from source

1. Clone or download this repository.
2. Copy it to `wp-content/plugins/eseq-midi-converter`.
3. Activate **E-SEQ MIDI Converter** in WordPress.
4. Add `[eseq_midi_converter]` to a page or post.

Setup notes and the effective server upload limit are available under **Tools → E-SEQ MIDI Converter**.

## Shortcode reference

The basic shortcode is:

```text
[eseq_midi_converter]
```

Supported attributes:

| Attribute | Default | Allowed value | Purpose |
| --- | --- | --- | --- |
| `title` | `E-SEQ ⇄ MIDI Converter` | Plain text | Replaces the converter heading. |
| `description` | `Convert Yamaha E-SEQ and Standard MIDI files in either direction.` | Plain text | Replaces the introductory sentence. |
| `default_direction` | `eseq-to-midi` | `eseq-to-midi`, `midi-to-eseq` or `rebuild` | Chooses the initial conversion or repair workflow. |

Examples:

```text
[eseq_midi_converter default_direction="midi-to-eseq"]

[eseq_midi_converter title="Convert piano files" description="Convert your files online."]
```

Invalid `default_direction` values safely fall back to `eseq-to-midi`. Titles and descriptions are escaped as text.

## Using the converter

1. Choose **E-SEQ → MIDI** or **MIDI → E-SEQ**.
2. Open **Options** only if you want to change the recommended default.
3. Drop files onto the upload area or choose them with the file picker.
4. Review the queue and choose **Convert files**.
5. Watch each file move through queued, uploading, converting, and ready/failed/cancelled states.
6. Use **Preview & compare** to listen to the results, then edit the song titles as needed.
7. Download individual files or choose the batch format. For MIDI-to-FIL batches, the default is a Disklavier-ready ZIP with `PIANODIR.FIL`.

The browser submits one file per HTTP request with two requests in flight by default. This avoids PHP's `max_file_uploads` limit, isolates a malformed file from the rest of the batch, and makes per-file cancellation and retry reliable.

### Options

The Options disclosure is collapsed by default.

| Option | Direction | Default | Effect and tradeoff |
| --- | --- | --- | --- |
| **Repair silent MIDI playback automatically** | E-SEQ → MIDI | On | Removes startup `CC7=0` events through the first sounding note on each channel. Turn off for exact controller preservation. |
| **Retain original E-SEQ header** | E-SEQ → MIDI | On | Stores APS archival text records so return conversion can restore the original tempo base, variant, flags, and opaque header fields. Turn off for clean MIDI metadata. |
| **E-SEQ output format** | MIDI → E-SEQ | Disklavier `.FIL` | Choose `.FIL` for classic Disklavier systems or `.MDA` for compatible Clavinova/CVP systems. |
| **Preserve MIDI timing** | MIDI → FIL | Off | Retains the MIDI tempo map and opening/ending silence. Otherwise fresh MIDI uses classic Disklavier preparation timing; recognized E-SEQ-origin MIDI preserves timing automatically. |
| **Preserve pedal messages** | MIDI → FIL | Off | Retains original pedal routing and values. Otherwise fresh MIDI receives Yamaha binary and detailed CC64/67 layers when the destination lane is available. |
| **Prepare a Disklavier-ready set** | MIDI → E-SEQ with `.FIL` output | On | Offers a ZIP or disk images with generated `PIANODIR.FIL` and coordinated song filenames. |
| **Disk/album title** | Disklavier-ready set | Empty | Optionally writes up to 64 ASCII characters into the generated directory metadata. |

Fresh Disklavier MIDI uses the APS MID2ESEQ compatibility writer: its tempo map is integrated into a fixed 117 BPM clock (748.8 ticks/second), with the legacy preparation delay, crowded-message spacing, and a 1498-tick ending. These FIL files are unpadded. **Preserve MIDI timing** instead scales musical ticks to 384 PPQN, writes relative tempo changes, retains end-of-track silence, and pads FIL output to 2048 bytes. MDA and recognized returning E-SEQ MIDI use the preservation path automatically.

For fresh FIL output, continuous sustain/soft pedal lanes on MIDI channel 1 receive detailed positions on channel 3 and Yamaha binary companions on channel 1. Existing native lanes, channel 3 notes, binary-only pedals, other channels, and sostenuto prevent or bypass the relevant routing. Returning E-SEQ MIDI and MDA retain their pedal routing by default. Other APS transforms such as stuck-pedal cleanup, XP processing, part remapping, and volume-to-velocity rendering are not applied.

### Preview and edit

[See the comparison and controller preview](docs/compare-and-preview.png).

Open **Preview** on a selected file to hear it before uploading. After conversion, **Preview & compare** lets you switch between the original and converted songs, pause, seek and stop. The comparison checks note-on pitches, velocities and channels in order. When those match, it reports the largest onset difference relative to each file’s first note. The table also shows duration, lead-in, note count, velocity range, channel use, tempo changes, pedal message counts and zero-volume messages.

The browser synthesizes every channel as piano. It follows timing, velocity, channel volume, expression and pedal messages. Instrument patches, mechanical response and Yamaha-specific sounds can differ on the target device. Preview is limited to timed performances up to 24 hours. It sends no audio or MIDI to external devices.

The **Song title** field edits the downloaded song and any new catalog entry. FIL stores 32 Latin-1 bytes. The MIDI editor writes up to 256 printable Latin-1 bytes to the track name. MDA has no embedded song-title field. Original uploads and filenames stay intact.

### Rebuild a disk

1. Choose **Rebuild disk** or use `[eseq_midi_converter default_direction="rebuild"]`.
2. Select the disk’s `.FIL` songs together. Include the old `PIANODIR.FIL` if available, even if damaged.
3. Choose **Rebuild directory**. The browser checks song streams and rebuilds the directory from the readable songs. Existing records with unambiguous filename matches supply the initial order and readable titles. Unmatched songs follow in selection order. The old totals and playback flags are discarded.
4. Check the order with the arrow buttons, review titles and enter an optional disk label. Recovered catalog titles can differ from the embedded titles. An explicit edit updates both copies.
5. Download a set or disk image. **PIANODIR.FIL only** is available for one disk when the original filenames still match the generated names. Use the ZIP or image when filenames need updating.

Rebuilding stays in the browser. It uses individual FIL files, including Q11, and an optional directory. It cannot recover missing performance data from the directory alone.

### Automatic silent-MIDI repair

By default, E-SEQ to MIDI removes zero channel-volume messages (`CC7=0`) at or before the first sounding note on each channel, even if volume was later restored. Positive volume settings, later mutes and channels without sounding notes remain untouched. Disable repair under **Options** for archival preservation. MIDI to E-SEQ preserves CC7.

## Supported formats

| Input | Output | Notes |
| --- | --- | --- |
| Disklavier `.FIL`, `.ESQ`, `.ESEQ` | `.mid` | Reads normal headers and the known Q11 profile. |
| Clavinova/CVP `.MDA` | `.mid` | Reads the E-SEQ stream from the known MDA container profile. |
| SMF0 `.mid`, `.midi` | Disklavier `.FIL` | Selects compatibility timing for fresh MIDI; offers explicit timing preservation. |
| SMF1 `.mid`, `.midi` | Disklavier `.FIL` | Merges tracks deterministically before E-SEQ conversion. |
| SMF0 or SMF1 `.mid`, `.midi` | Clavinova `.MDA` | Writes the known Clavinova/CVP container profile. |

The converter rejects:

- MIDI format 2 files and MIDI files using multiple ports for transmitted events;
- SMPTE-timed MIDI files;
- structurally truncated or malformed MIDI/E-SEQ data;
- incomplete E-SEQ or MIDI SysEx messages, standalone SMF F7 escapes, and unsafe interleaved continuation packets;
- Yamaha Electone `.EVT` files;
- `PIANODIR.FIL` and `MUSIC.DIR` as conversion inputs (use **Rebuild disk** for PIANODIR); and
- files that use a supported extension but do not contain the required binary signature.

Disk image generation supports Disklavier FIL sets. Clavinova MDA conversion produces individual songs and a regular ZIP. Use APS MIDI Prep Tool for `MUSIC.DIR` workflows.

## Batch progress and downloads

Every selected file has its own lifecycle:

1. **Ready to convert** — selected, but conversion has not been started.
2. **Queued** — after **Convert files** is pressed, waiting for an available browser slot.
3. **Uploading** — measured from the browser's network upload progress.
4. **Converting** — shown as indeterminate because conversion is an atomic server operation.
5. **Ready to download**, **Failed**, or **Cancelled**.

The interface never invents a conversion percentage. Successful responses are validated by status, a plugin response header, MIME type, output filename, and binary magic before a file becomes downloadable.

On HTTP 429 or 503, the entire queue pauses for the longest outstanding `Retry-After` deadline. Both HTTP dates and seconds are understood. Without a usable header, waits start at 10 seconds for 429 and 2 seconds for 503 and double on repeat attempts, with a small random delay. The browser counts down and resumes with a single upload at a time. Each file gets up to six automatic retries. Cancellation stops pending retries. Other errors remain available for manual retry. Keep the page open to retain results.

The browser holds completed files as Blobs. **Download all as ZIP** disambiguates duplicate filenames. When **Prepare a Disklavier-ready set** is enabled, the controller preview shows the disk label, selected track number, catalog title and DOS filename from the same records used for export. This is a generic display approximation. You can reorder the songs before or after conversion. If any songs failed or were cancelled, the plugin asks before packaging a partial set.

| Download | Contents |
| --- | --- |
| ZIP | A coordinated set with `PIANODIR.FIL` and unique uppercase DOS 8.3 filenames. Multi-disk archives contain one folder per disk. |
| IMG | A 737,280-byte FAT12 image with two FATs, 80 cylinders, two sides and nine 512-byte sectors per track. |
| HFE | HFE v1 encoding of the 720 KB disk for compatible floppy emulators. The encoded file is larger than the IMG. |

Each disk has 713 KiB of data space, including the 6 KiB catalog. The planner rounds each file up to a 1 KiB cluster and starts a new disk when the next song would exceed capacity or 60 songs. One song over 707 KiB cannot fit. Remove it or download it individually. Multiple images are delivered together in a ZIP. All disk assembly stays local. Test on a copy before using a disk with your instrument.

## Privacy and data lifecycle

- WordPress/PHP receives one temporary uploaded file per conversion request.
- The plugin reads that temporary file, converts it in memory, and streams the result directly to the browser.
- The plugin does not create public content, user records, or retained output files.
- PHP removes its normal temporary upload after the request lifecycle.
- The plugin does not send file data to APS MIDI Prep Tool, alexanderpeppe.com, or any third-party conversion API.
- A short random reference is returned for server errors. The error log receives the reference and exception message, not the uploaded file contents.

Server, reverse-proxy, CDN, security-plugin, and hosting logs remain subject to the site's own configuration and privacy policy.

## Limits and security

Default public-endpoint controls:

| Control | Default |
| --- | --- |
| File upload limit | 12 MiB, further limited by WordPress/PHP and the 32 MiB engine ceiling |
| Selected browser batch | 150 songs and 100 MiB |
| Browser concurrency | 2 requests |
| Disklavier-ready package | 60 successful `.FIL` songs per disk, subject to capacity |
| Request timeout | 120 seconds |
| Rate limit | 75 accepted conversions per remote address in a rolling ten-minute window |
| Server admission | 4 database-backed named-lock slots when MySQL/MariaDB exposes `GET_LOCK()` |
| Conversion input ceiling | 32 MiB |
| Conversion output ceiling | 64 MiB |
| Parsed events | 100,000 |
| Parser operations | 250,000 |
| Tick value | 100,000,000 |
| SysEx event | 2 MiB |
| Generated bar markers | 50,000 |
| MIDI tracks/chunks | 256 tracks and 512 chunks |

The public endpoint requires a same-origin browser `Origin` or `Referer`. Scheme, hostname, and effective port must match `home_url()`; requests with neither header are rejected. Uploaded extensions and signatures are checked before full parsing, and all parser offsets and declared lengths are bounded.

The database named-lock admission control is best effort. When a host does not expose `GET_LOCK()`, the bounded parser still runs, but high-traffic sites should also enforce request/body limits and rate limiting at the CDN, WAF, or reverse-proxy layer.

### WordPress filters

Site owners can tune deployment limits:

| Filter | Default | Clamp/behavior |
| --- | --- | --- |
| `aps_emc_max_file_size` | `12 * MB_IN_BYTES` | Effective value is at least 1 byte and no higher than WordPress's upload limit; the engine still caps input at 32 MiB. |
| `aps_emc_max_batch_files` | `150` | At least 1. Browser-side selection limit. |
| `aps_emc_max_batch_bytes` | `100 * MB_IN_BYTES` | At least the effective per-file limit. Browser-side selection limit. |
| `aps_emc_browser_concurrency` | `2` | Clamped to 1–4. |
| `aps_emc_server_concurrency` | `4` | Clamped to 0–32; `0` disables named-lock admission. |
| `aps_emc_request_timeout_ms` | `120000` | At least 30,000 milliseconds. |
| `aps_emc_rate_limit` | `75` | Values below 1 disable the plugin's per-address limiter. |

Example:

```php
add_filter( 'aps_emc_max_file_size', fn() => 16 * MB_IN_BYTES );
add_filter( 'aps_emc_max_batch_files', fn() => 25 );
add_filter( 'aps_emc_max_batch_bytes', fn() => 80 * MB_IN_BYTES );
add_filter( 'aps_emc_browser_concurrency', fn() => 2 );
add_filter( 'aps_emc_server_concurrency', fn() => 4 );
add_filter( 'aps_emc_request_timeout_ms', fn() => 90000 );
add_filter( 'aps_emc_rate_limit', fn() => 50 );
```

These examples use PHP arrow functions, which are available on the plugin's minimum PHP 7.4 runtime.

## Conversion and round-trip notes

- E-SEQ-to-MIDI output is SMF0 at 384 PPQN and retains the parsed E-SEQ end tick.
- Output MIDI includes tempo, time signature when available, C-major key metadata, a track title, a short APS conversion marker, channel events, channel prefixes, and valid SysEx packets. Original header metadata is included by default. An edited FIL note-channel assignment updates the note mask on return conversion.
- Normal FIL reads startup tempo from `0x33`; Q11/MDA read `0x24`. Zero means 117 BPM. Every `FB` ratio applies to the original integer microseconds-per-quarter clock, not to the previous tempo. Tick-zero `FB` commands determine effective starting speed.
- Normal FIL's header meter is used until an explicit `F9` overrides it. Later meter changes do not replace the initial meter. Simultaneous changes retain MIDI source precedence.
- Newly generated headers record XG-On at `0x45`, actual detailed pedals at `0x51`, and the full 16-bit note-channel mask at `0x54–0x55`. Ordinary controllers do not set pedal or note flags. PIANODIR copies these fields.
- Preservation-path `.FIL` output is padded to a 2048-byte boundary with `F6`; fresh compatibility output is unpadded. Both write seven-bit `F3` operands and use `F4` for larger delays.
- `.MDA` output follows the container profile observed in the APS corpus and is not FIL-block-padded.
- E-SEQ titles are single-byte Latin-1 fields limited to 32 bytes; unrepresentable filename-fallback characters become `?`.
- Internal E-SEQ filename keys are DOS 8.3-style printable ASCII.
- Disklavier-ready sets and images use unique uppercase DOS 8.3 names, and their internal E-SEQ filename keys are updated to match.
- Generated `PIANODIR.FIL` records follow the visible queue order and may include the optional disk/album title entered in the controller preview.
- The optional directory title is limited to 64 ASCII bytes; unsupported characters are stored as `?`.
- Tempo-factor conversion and 384-PPQN rescaling can introduce rounding differences. Compatibility mode intentionally changes fine timing through its legacy scheduler. E-SEQ tempos outside MIDI's 24-bit tempo range are rejected rather than silently changing playback speed.
- Most nonmusical MIDI metadata has no E-SEQ equivalent and is omitted.
- Archival return conversion restores the complete original header for the matching container, including the Q11 extension and unknown firmware bytes. It updates file lengths and requested names/titles; existing factory timing bookkeeping and flags remain opaque. MIDI event ticks, end tick, and tempo edits remain authoritative. Archives are not a promise of whole-file byte identity.
- A clean Q11-to-MIDI-to-E-SEQ conversion writes a normal `.FIL`. The short APS conversion notice still identifies returning MIDI; removing all APS origin metadata makes automatic conversion treat it as fresh MIDI.
- `.MDA` compatibility cannot be guaranteed across every Clavinova/CVP model; test output on the intended instrument using copies.

See [E-SEQ implementation notes](docs/eseq-implementation.md) for the source revision, header field map, API policies, and verification scope.

## Development

The conversion engine has no WordPress runtime dependency, so its regression suite runs directly with PHP:

```bash
php tests/test-converter.php
php tests/test-wordpress-integration.php
for test in tests/test-*.js; do node "$test"; done
find . -name '*.php' -not -path './dist/*' -print0 | xargs -0 -n1 php -l
for script in assets/js/*.js; do node --check "$script"; done
```

The PHP suite includes 142 synthetic reference comparisons from APS MIDI Prep Tool revision `659c981`. The JavaScript suites cover catalog repair, FAT12 allocation, all 1,440 HFE sectors, preview and title round trips, queue backoff and cancellation. With Python Playwright and Chromium installed, run `python3 tests/browser-smoke.py` to exercise the rendered shortcode against a local PHP upload handler.

The tests use synthetic musical data. They cover FIL and MDA writing, round trips, Q11 reading, SMF1 merging, running status, tempo changes, channel prefixes, complete SysEx, automatic and archival CC7 policies, Unicode filename handling, PIANODIR records and package naming, malformed structures, shortcode output, late asset loading, same-origin normalization, rolling rate limits, and the Options panel defaults.

GitHub Actions runs these checks across the supported PHP versions. No musical fixture from a commercial library should be committed to this repository.

### Project layout

```text
assets/                         Browser CSS and JavaScript
includes/                       Conversion engine and WordPress integration
languages/                      Translation template
scripts/build-release.sh        Reproducible WordPress ZIP builder
tests/                          Standalone regression and integration tests
eseq-midi-converter.php         Plugin bootstrap and metadata
readme.txt                      WordPress plugin readme
README.md                       GitHub project documentation
LICENSE                         Apache License 2.0
NOTICE                          Copyright, derivation, and attribution notices
```

### Building a release

From the repository root:

```bash
./scripts/build-release.sh
```

The script verifies version synchronization, runs the test and syntax suites, stages only distributable files, normalizes permissions, creates `dist/eseq-midi-converter-VERSION.zip`, checks the archive, and writes `dist/SHA256SUMS`.

Release tags use `vMAJOR.MINOR.PATCH`. Build from a clean tagged commit and attach the ZIP and checksum file to the matching GitHub Release rather than committing `dist/` artifacts.

## Contributing, support, and security

- Read [CONTRIBUTING.md](CONTRIBUTING.md) before submitting a change.
- See [SECURITY.md](SECURITY.md) for private vulnerability-reporting guidance.
- User-facing setup information is also available under **Tools → E-SEQ MIDI Converter** in WordPress.
- General service and product information is available at [alexanderpeppe.com](https://www.alexanderpeppe.com/).

Do not attach copyrighted PianoSoft disks, commercial player-piano libraries, proprietary software, private customer files, or any other material you do not have the right to share to a public issue. Use synthetic, public-domain, or explicitly redistributable test files.

## License and attribution

E-SEQ MIDI Converter is licensed under the [Apache License, Version 2.0](LICENSE).

The native PHP conversion engine and browser-side `PIANODIR.FIL` writer are derived from APS MIDI Prep Tool, ported from Python, and modified for bounded public WordPress request processing and private client-side packaging. Required attribution and modification notices are in [NOTICE](NOTICE) and the source headers.

Yamaha, Disklavier, PianoSoft, Electone, Clavinova, CVP, and other names are trademarks or product names of their respective owners. They are used only to identify format, instrument, and preservation-workflow compatibility. This project and APS MIDI Prep Tool are independent utilities and are not affiliated with, sponsored by, or endorsed by those owners.

Use the converter only with recordings and files you own or are authorized to preserve, convert, repair, or modify. Do not use it to distribute copyrighted music or commercial player-piano libraries without permission.
