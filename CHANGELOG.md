# Changelog

All notable changes to E-SEQ MIDI Converter are documented here. The project follows [Semantic Versioning](https://semver.org/) for tagged releases.

## [Unreleased]

## [1.4.1] - 2026-12-18

### Fixed

- Kept Preview & compare and Clear all transparent when WordPress themes apply dark button backgrounds on hover or focus.

## [1.4.0] - 2026-12-17

### Added

- Browser piano playback and comparison of note order, relative onset timing, tempo, channel use and pedal messages.
- Editable MIDI and FIL titles and a controller preview using the exported catalog.
- Local directory reconstruction with optional title and order recovery from damaged PIANODIR.FIL records.
- FAT12 IMG and HFE v1 exports with automatic splitting by cluster allocation and the 60-song directory limit.
- Queue-wide waiting for HTTP 429 and 503, Retry-After headers for WordPress rate and admission limits, countdowns and bounded retries.

### Changed

- Updated conversion to APS MIDI Prep Tool revision `659c981`. Added factory FIL/Q11 length handling, pedal reset handling, single-port validation, same-tick timing fixes and edited note-channel mask updates.
- Playback repair now removes startup CC7 zero events through each channel's first sounding note. Exact CC7 preservation is still available.
- Raised the default browser selection limit from 50 to 150 songs. The 100 MiB batch ceiling and server limits remain unchanged.
- Expanded the APS reference suite to 142 cases and added browser, disk readback and retry tests.

## [1.3.0] - 2026-09-10

### Changed

- Ported the current APS MIDI Prep Tool E-SEQ model: Yamaha's zero/default tempo, variant-specific startup tempo, integer relative-tempo arithmetic, header meter, and same-tick precedence.
- Fresh MIDI-to-FIL conversions now use MID2ESEQ 2.01 timing and Yamaha detailed/binary sustain and soft pedals. Added independent timing and pedal preservation options; recognized returning E-SEQ MIDI and MDA preserve timing/routing automatically.
- Generated headers describe XG-On, detailed-pedal data, and all sixteen note channels. Ordinary controllers no longer claim note or pedal flags.
- Default MIDI exports retain APS archival header records. Return conversions restore original FIL/Q11/MDA header fields with bounded validation, while MIDI tempo and timing edits remain authoritative. Added a clean-metadata opt-out.
- Preserve delays within Yamaha SysEx as timed MIDI continuation packets. Reject standalone F7 escapes, incomplete messages, interleaved packets, and aggregate SysEx sizes over the existing limit.
- Write seven-bit F3 delays, retain header-only meters, and stop reading each MIDI track at end-of-track while retaining other tracks' remaining events.

### Added

- Read-only `inspect_eseq()` API exposing original tempo bytes, factors, decoded header facts, and opaque fields.
- Synthetic regression coverage and 108 committed golden comparisons with the current APS Python implementation, plus WordPress option and PIANODIR flag tests.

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
