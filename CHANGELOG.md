# Changelog

All notable changes to E-SEQ MIDI Converter are documented here. The project follows [Semantic Versioning](https://semver.org/) for tagged releases.

## [Unreleased]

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
