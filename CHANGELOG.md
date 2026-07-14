# Changelog

All notable changes to E-SEQ MIDI Converter are documented here. The project follows [Semantic Versioning](https://semver.org/) for tagged releases.

## [Unreleased]

## [1.2.0] - 2026-07-13

### Added

- Checked-by-default Disklavier-ready packaging for MIDI-to-FIL batches.
- Browser-side `PIANODIR.FIL` generation for as many as 60 successful songs, following visible queue order and supporting an optional disk/album title.
- Unique uppercase DOS 8.3 names for packaged `.FIL` songs, with their internal filename keys patched to match.
- Accessible up/down queue controls and live position announcements for setting Disklavier playback order before conversion.

### Changed

- The MIDI-to-FIL batch action now prepares a coordinated Disklavier file-set ZIP while leaving individual song downloads unchanged.
- Package assembly snapshots and processes successful conversion results in the browser without re-uploading them or retaining a server-side archive.
- Disklavier packaging patches FIL headers with Blob slices so full song buffers are read only one at a time while the ZIP is assembled.
- Continuous integration now builds and inspects the distributable WordPress ZIP in addition to testing the source tree.
- Selected files show **Ready to convert** until conversion starts; **Queued** is reserved for files waiting after the convert action.
- Batch-download labels remain visually stable while a non-shifting busy indicator reports package preparation.

### Documentation

- Clarified that the generated ZIP is not a formatted floppy image and that `.MDA`/`MUSIC.DIR` package generation remains unsupported.

## [1.1.0] - 2026-07-13

### Added

- Collapsed, keyboard-accessible Options panel for advanced conversion choices.
- Automatic conservative silent-MIDI playback repair for E-SEQ-to-MIDI conversions, with an archival-preservation opt-out.
- Full GitHub documentation, contribution and security policies, continuous integration, a translation template, and a repeatable release builder.

### Changed

- Moved the Disklavier FIL/Clavinova MDA choice into Options.
- Aligned the WordPress text domain with the installable `eseq-midi-converter` plugin slug.
- Preserved the pertinent upstream APS MIDI Prep Tool notice in the distributed NOTICE file.

## [1.0.0] - 2026-07-13

### Added

- Native PHP conversion between Yamaha E-SEQ and Standard MIDI.
- Disklavier FIL, known Q11, and Clavinova MDA input support.
- SMF0 and SMF1 input with Disklavier FIL and Clavinova MDA output.
- Batch queue with measured upload progress, per-file status, cancellation, retry, individual downloads, and client-built ZIP downloads.
- Responsive, accessible shortcode interface and WordPress Tools page.
- Bounded parsing, structural validation, strict same-origin protection, rolling rate limiting, and best-effort database-backed admission control.
