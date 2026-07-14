=== E-SEQ MIDI Converter ===
Contributors: alexanderpeppe
Tags: midi, eseq, disklavier, clavinova, converter
Requires at least: 6.2
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.2.0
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
* A checked-by-default Disklavier-ready ZIP option for MIDI-to-FIL batches, with generated PIANODIR.FIL and an optional disk title.
* Automatic silent-MIDI playback repair for a narrow legacy zero-volume condition, with an archival opt-out under Options.
* Individual browser downloads and a client-built ZIP for completed batches, without creating Media Library attachments or retaining converted files.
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

No. Each file uses PHP's temporary upload for one request and its converted result is returned directly to the browser. The plugin does not create Media Library items or retained output files.

= Does this create a complete Disklavier floppy? =

For a MIDI-to-FIL output batch, it can create a coordinated ZIP containing Disklavier FIL songs and a generated PIANODIR.FIL. It does not format or create a floppy-disk image. Extract or copy the files using the workflow appropriate for the target media. MDA output does not generate MUSIC.DIR; use APS MIDI Prep Tool for complete MDA disk and image workflows.

= How does the Disklavier-ready ZIP work? =

Choose MIDI to E-SEQ and leave Disklavier FIL selected. Under Options, Prepare a Disklavier-ready set is checked by default, and an optional disk/album title can be entered. The title supports up to 64 ASCII characters; unsupported characters become ?. Use the arrow buttons beside queued files to set disk order. The batch download packages up to 60 successful songs in that visible order. It gives the packaged copies unique uppercase DOS 8.3 names, updates their internal filename keys to match, and adds PIANODIR.FIL. Individual song downloads remain unchanged. The ZIP and directory are built in the browser; converted files are not uploaded again.

= Which MIDI files work? =

Standard MIDI format 0 and format 1 with a PPQN timebase. Format 2 and SMPTE timebases are rejected.

= Why is the conversion progress indeterminate after upload? =

The binary conversion happens atomically during one PHP request. The plugin reports measured upload progress, then labels the actual conversion stage without inventing a percentage.

= What does automatic MIDI playback repair change? =

For E-SEQ-to-MIDI conversion, repair is on by default. It changes an early channel-volume (CC7) value of zero to 100 only when notes follow on that channel before any non-zero volume restoration. This prevents otherwise silent playback in standards-compliant MIDI players. Open Options and turn it off when exact controller preservation is more important. It does not repair arbitrary corrupt or malformed MIDI files.

== Changelog ==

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

= 1.2.0 =

MIDI-to-FIL batches can now download a Disklavier-ready ZIP with PIANODIR.FIL. Review the checked-by-default package option and optional disk title under Options.

= 1.1.0 =

Silent-MIDI playback repair is now automatic for E-SEQ-to-MIDI conversion. Disable it under Options for exact controller preservation.
