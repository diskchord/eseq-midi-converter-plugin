=== E-SEQ MIDI Converter ===
Contributors: alexanderpeppe
Tags: midi, eseq, disklavier, clavinova, converter
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.4.1
License: Apache License 2.0
License URI: https://www.apache.org/licenses/LICENSE-2.0

Convert batches of Yamaha E-SEQ files to Standard MIDI and MIDI files to E-SEQ with individual progress and downloads.

== Description ==

E-SEQ MIDI Converter adds a responsive public converter with the shortcode `[eseq_midi_converter]`.

Features:

* Batch selection, drag and drop, and two concurrent file conversions.
* Measured upload progress and per-file converting, ready, failed, cancelled, and retry states.
* Normal Disklavier FIL/ESQ, known Q11, and Clavinova/CVP MDA input.
* Standard MIDI format 0 and format 1 input.
* Disklavier FIL and Clavinova MDA output choices.
* Updated Yamaha startup tempo, relative tempo, header meter, playback flags, and timed SysEx handling.
* Original FIL/Q11/MDA header preservation through MIDI text metadata, with a clean-metadata option.
* Classic Disklavier timing and Yamaha sustain/soft pedal layers for fresh MIDI, with separate timing and pedal preservation options.
* Piano preview and performance comparisons before downloading.
* Editable FIL and MIDI song titles and a Disklavier controller preview.
* Local PIANODIR.FIL repair from existing FIL songs.
* Disklavier-ready ZIP, FAT12 IMG and HFE downloads with automatic disk splitting.
* Up to 150 songs per batch by default with automatic waiting and retries on HTTP 429 and 503.
* Automatic silent-MIDI playback repair for a narrow legacy zero-volume condition, with an archival opt-out under Options.
* Individual browser downloads and a client-built ZIP for completed batches, without retaining uploaded or converted files.
* Native PHP conversion with no Python, shell, Composer, or external-service dependency.

The conversion engine is derived from APS MIDI Prep Tool. It is an independent compatibility utility and is not affiliated with or endorsed by Yamaha or other product makers.

== Installation ==

1. Upload the plugin directory to `/wp-content/plugins/`.
2. Activate the plugin through the Plugins screen.
3. Add `[eseq_midi_converter]` to a page or post.
4. Open Tools > E-SEQ MIDI Converter for configuration notes and the effective upload limit.

Optional shortcode example:

`[eseq_midi_converter title="Convert piano files" default_direction="midi-to-eseq"]`

== Frequently Asked Questions ==

= Are uploaded files stored in WordPress? =

No. Each file uses temporary storage for one request and its converted result is returned directly to the browser. The plugin does not retain uploaded or converted files.

= Does this create a complete Disklavier floppy? =

Choose MIDI to E-SEQ, keep Disklavier FIL selected and leave the Disklavier-ready setting enabled. You can download a complete 720 KB FAT12 IMG, an HFE v1 for a compatible emulator, or a ZIP with FIL songs and PIANODIR.FIL. Each disk holds up to 60 songs and 707 KiB of song data after cluster rounding. Multiple disks download together in a ZIP. MDA output does not include MUSIC.DIR.

= How do I fix a missing or damaged PIANODIR.FIL? =

Choose Rebuild disk and select the original FIL songs. Include the old PIANODIR.FIL if available to recover readable titles and ordering by filename. Choose Rebuild directory, check the controller preview and adjust titles and order before downloading. The browser handles this locally. The catalog alone cannot restore missing song files.

= Can I listen and edit before downloading? =

Open Preview on a song. After conversion, compare the two performances and switch between them. Playback uses a synthesized piano and may differ from the target hardware. Edit the song title for FIL (32 characters) or MIDI (256 characters) using printable Latin-1 text. MDA has no embedded title field.

= What happens when the server is busy? =

The batch waits automatically on HTTP 429 and 503. It honors Retry-After, or waits progressively longer when a server supplies no useful delay. Keep the page open for the queue to resume. You can cancel pending uploads or manually retry a file after six unsuccessful retries.

= Which MIDI files work? =

Standard MIDI format 0 and format 1 with a PPQN timebase. Format 2, SMPTE timebases and performances using multiple MIDI ports are rejected.

= Why is the conversion progress indeterminate after upload? =

The binary conversion happens atomically during one PHP request. The plugin reports measured upload progress, then labels the actual conversion stage without inventing a percentage.

= What does automatic MIDI playback repair change? =

E-SEQ to MIDI removes zero channel-volume messages through each channel’s first sounding note. It preserves later mutes, positive volume settings and channels without sounding notes. Turn repair off in Options to preserve every volume event.

== Changelog ==

= 1.4.1 =

* Fixed the dark highlight some themes added to Preview & compare and Clear all on hover or focus.

= 1.4.0 =

* Updated the conversion engine to APS MIDI Prep Tool revision 659c981, including factory lengths, timing, pedal resets, port validation and startup mute handling.
* Added synthesized piano playback, original and converted performance comparison, song title editing and controller preview.
* Added local PIANODIR.FIL recovery, 720 KB IMG and HFE downloads and automatic disk splitting.
* Added automatic queue pauses and retries for HTTP 429 and 503.

= 1.3.0 =

* Updated both conversion directions with the current APS MIDI Prep Tool header and tempo model.
* Corrected zero-tempo handling, integer FB ratios, initial meter selection, and sixteen-channel playback flags.
* Retained original FIL/Q11/MDA headers through archival MIDI metadata, including Q11 extension bytes and opaque flags.
* Added MID2ESEQ-compatible timing and Yamaha detailed/binary pedal layers for fresh FIL output, with preservation options.
* Preserved embedded SysEx delays as timed continuation packets and rejected unsafe escapes/interleaving.
* Added 108 synthetic APS reference comparisons and focused header, timing, pedal, and parser regression coverage.

= 1.2.0 =

* Added a checked-by-default Disklavier-ready package for MIDI-to-FIL batches.
* Added browser-side PIANODIR.FIL generation for up to 60 songs, with visible-queue ordering and optional disk/album title metadata.
* Added unique uppercase DOS 8.3 package naming and matching internal FIL filename keys while leaving individual downloads unchanged.
* Clarified that the package is a file-set ZIP, not a formatted floppy image, and that MUSIC.DIR generation for MDA output is not supported.

= 1.1.0 =

* Enabled conservative silent-MIDI playback repair automatically for E-SEQ-to-MIDI conversion.
* Moved playback repair and FIL/MDA target controls into a collapsed Options panel.
* Added GitHub project documentation, automated checks, translation template, and repeatable release packaging.

= 1.0.0 =

* Initial release.
* Added native PHP conversion between Yamaha E-SEQ and Standard MIDI.
* Added batch queue, individual upload/progress/status rows, retry, cancellation, and browser downloads.
* Added Disklavier FIL and Clavinova MDA output profiles.
* Added bounded parsers, structural validation, strict same-origin protection, database-backed admission control, and best-effort rate limiting.

== Upgrade Notice ==

= 1.3.0 =

Fresh MIDI-to-FIL output now uses classic Disklavier timing and Yamaha pedal layers. Use Preserve MIDI timing and Preserve pedal messages under Options to retain the source representation. Returning E-SEQ MIDI preserves timing automatically. MIDI exports retain original E-SEQ headers by default; disable Retain original E-SEQ header for clean metadata.

= 1.2.0 =

MIDI-to-FIL batches can now download a Disklavier-ready ZIP with PIANODIR.FIL. Review the checked-by-default package option and optional disk title under Options.

= 1.1.0 =

Silent-MIDI playback repair is now automatic for E-SEQ-to-MIDI conversion. Disable it under Options for exact controller preservation.
