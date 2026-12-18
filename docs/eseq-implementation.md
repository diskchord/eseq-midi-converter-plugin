# E-SEQ conversion model

The PHP port follows the APS MIDI Prep Tool conversion modules at revision
`659c981ddf90d52eff2b18e17acb5cada75f32e6` (the exact checkout revision and
module SHA-256 hashes are recorded in
[`tests/fixtures/aps-reference.json`](../tests/fixtures/aps-reference.json)).
The source is the local APS checkout inspected on 2026-12-17. Relevant upstream
modules are `eseq_converter.py`, `eseq_header.py`, `eseq_pedals.py`,
`eseq_legacy.py`, `midi_type0_converter.py`, and `smf.py`.

The implementation draws on APS's recovered Yamaha Mark IV reader/writer and
pedal behavior, plus its independently verified MID2ESEQ 2.01 clock and
scheduler. No vendor executable, firmware, or commercial song is distributed.
Software equivalence does not establish physical piano playback compatibility.

## Header fields

Offsets are hexadecimal. Interpret the normal FIL program block only when
`0x19 == 0x40` and the little-endian word at `0x1B` is `0x50`. Q11 and MDA reuse
parts of the header for different structures.

| Field | Normal FIL | Q11 | MDA |
| --- | --- | --- | --- |
| Stream start | `0x77` | `0x200` | `0x57` |
| Startup tempo | `0x33` | `0x24` | `0x24` |
| Tempo mirror | `0x24` | Not interpreted as FIL | Not interpreted as FIL |
| Meter | Numerator `0x34`, literal denominator `0x35` | Explicit F9 only | Explicit F9 only |
| Filename key | `0x27–0x31`, DOS 8.3 bytes | Same | Same |
| Title | `0x57–0x76`, 32 Latin-1 bytes | Same | Filename fallback in MIDI |

A tempo byte of zero means 117 BPM. Other values mean byte + 29 BPM. Yamaha
first calculates `base_mpqn = floor(60000000 / base_bpm)`. Each FB command
sets `mpqn = floor(base_mpqn * 1000 / max(1, factor))`, relative to that original
base. The last tick-zero command controls startup speed. New headers never use
zero to encode 29 BPM. MIDI's implicit tempo remains 120 BPM.

The `Q11V1.00` signature takes precedence over the filename. A `.MDA` name
with `F1 00 F9` at `0x57` identifies older Clavinova variants even when they
lack the usual MDA prefix.

The parser respects exact stream bounds. Some factory FIL files store
2048-byte block estimates with a total 256 or 512 bytes short of the implied
end, sometimes saturated at `0xFFFF`. An older pedal header carries a fixed
`0x50` stream count and `0xFFFF` total. In those layouts the parser follows
commands through a validated F2, including events beyond the estimate. After
F2 it requires zero or F6 padding, except in the unused portion of a final
1024-byte allocation block on block-estimate files. Q11 headers with the
factory padded-total signature require the complete declared file size, even
when the smaller control word has saturated.

### Normal FIL header details from `inspect_eseq()`

| Offset | Meaning and treatment |
| --- | --- |
| `0x37–0x3A` | Little-endian duration ticks. Inspection also reports the independently parsed end tick. |
| `0x3B–0x40` | Factory timing bookkeeping, retained as raw bytes. These are not universal leading/trailing silence fields. New preservation headers follow APS's derived-delay convention. |
| `0x41–0x42` | Raw tail-position bookkeeping. The legacy writer sets its known block-position value. |
| `0x45` | XG marker. Newly generated files detect the XG-On prefix across valid SysEx packets. |
| `0x4D` | Ensemble status. |
| `0x4F` | Write-protect bit `0x80`. |
| `0x50` | Piano status. The low two bits also expose the arrangement value. |
| `0x51` | Detailed CC64/67 data on channel 3, provided that channel has no note events. |
| `0x53` | Unestablished raw byte, never interpreted as a flag. |
| `0x54–0x55` | Little-endian 16-bit mask of note-on/off channels, including zero-velocity note-ons. |
| `0x56` | Time display when zero, measure display otherwise. |

For the XG, ensemble, piano, and detailed-pedal fields, only 0/1 are exposed as
booleans. Other historical values, including `0x80`, remain raw. Imported flags
and the rest of the original header are retained by archival conversion. Fresh
output updates the proven XG, detailed-pedal, and note-mask fields. PIANODIR
copies the normal song's complete `0x27–0x76` record.

## API and defaults

```php
APS_EMC_Converter::eseq_to_midi(
    $bytes, $filename = '', $cc7_policy = 'remove_startup_mutes',
    $metadata_policy = 'archival' // or 'clean'
);
APS_EMC_Converter::midi_to_eseq(
    $bytes, $filename = '', $container = 'fil', $cc7_policy = 'preserve',
    $timing_policy = 'auto', // 'preserve' or 'mid2eseq'
    $pedal_policy = 'auto'   // 'preserve' or 'yamaha'
);
$details = APS_EMC_Converter::inspect_eseq($bytes, $filename);
```

By default E-SEQ to MIDI removes zero channel-volume (CC7) messages through
each channel's first sounding note, including any at the same tick. It leaves
later mutes, positive settings and channels without sounding notes untouched.
Choose `preserve` for all original CC7 messages. MIDI to E-SEQ preserves CC7 by
default. The explicit PHP policies `playback_fix_100` and `playback_fix_127`
remain available.

Fresh FIL uses compatibility timing and Yamaha pedal preparation by default.
Recognized returning E-SEQ MIDI and MDA preserve timing and routing.
Explicit `mid2eseq` or `yamaha` rejects MDA.
The short conversion notice and validated APS archive records identify E-SEQ
origin. Filename extensions alone do not identify origin.

Compatibility output integrates the source tempo map into 748.8 ticks/second,
uses the legacy minimum first onset and crowded-message scheduler, appends
1498 ticks after the last scheduled event, and writes an unpadded FIL.
Preservation output rescales absolute ticks to 384 PPQN with ties-to-even
rounding, uses header-relative FB factors, retains MIDI EOT silence, and pads
FIL/Q11 output to 2048 bytes. Both writers use F3 only up to 127 ticks.

Pedal preparation selects continuous channel-1 CC64/67 lanes only when channel
3 has neither notes nor the corresponding native controller lane. It emits
binary channel-1 companions before detailed channel-3 values at the same tick.
CC64 presses at 84 and releases below 82. CC67 presses at 64 and releases below
61. Edges compare the current raw value with the previous raw value, initially
zero. Repeated detailed values are omitted. Synthesized companions do not
consume legacy scheduler calls. Suppressed source messages retain their call.

Channel 1 CC121 also releases active synthesized channel 3 pedals at the reset
tick. Channel 3 CC121 clears only the detailed pedal history. Complete GM, GM2,
GS and XG resets clear both histories, including across SysEx continuations.

### MIDI routing and event order

A port declaration applies to subsequent messages on its track, which starts
on port zero. The converter accepts any single used port. It rejects multiple
ports carrying channel messages or SysEx so independent parts cannot interact.
Unused port declarations are harmless. Both writers validate tempo, time
signature, port and channel-prefix payloads before conversion. Meta events and
SysEx cancel running status. The preservation writer accepts denominator
exponents 0 through 7. The compatibility writer intentionally omits meters.

When several MIDI tempo or meter changes round to one E-SEQ tick, the final
setting of each kind wins. Explicit timing changes retain their position among
same-tick packets. Only generated barlines can be skipped inside a SysEx.
E-SEQ export to MIDI uses the last tick-zero tempo and meter, preserving later
changes in stream order. A first meter after tick zero adds no initial meter.

## Archival and intentional differences from desktop APS

- This plugin defaults to archival header text, with a visible clean-metadata
  opt-out. APS desktop defaults to clean metadata. Disable CC7 repair separately
  for exact channel-volume preservation.
- MDA has no title field. The plugin uses the uploaded filename stem as the
  MIDI track name, encoded in Latin-1. The Python converter defaults to
  `Yamaha File` unless a title override is supplied. The plugin also uses
  `Yamaha File` when no usable filename is available.
- Header text uses APS's `APS-ESEQ-HEADER` and `APS-ESEQ-TIMING` conventions.
  Accepted prefixes must be exactly the recognized FIL, Q11, or MDA header
  size with matching structural signatures. The header text record is capped
  at 2048 bytes, and slice-only older FIL records are supported.
- FIL and MDA preserve their complete validated prefix, and Q11 preserves all
  `0x200` bytes. MDA archives never supply FIL field interpretations. Known
  file-length fields, supplied filename keys and edited titles are updated.
  Blank source titles remain blank. The `source_note_mask` field records
  measured FIL note routing. An unchanged performance keeps opaque factory
  mask bytes. Changing note channels updates the mask at `0x54–0x55`.
- MIDI event ticks, EOT, and tempo maps remain authoritative, including edits.
  Old archive silence hints do not shift notes or extend an edited MIDI file.
  Opaque factory bookkeeping is preserved instead of guessed or recalculated.
  Event re-encoding, generated barlines, and padding can change whole-file bytes.
- Extreme E-SEQ tempos beyond MIDI's 24-bit MPQN field fail conversion rather
  than being silently clamped. Inspection still exposes their raw FB operand.
  The preservation writer likewise rejects MIDI tempos beyond the chosen
  header's 14-bit relative-tempo range instead of saturating the factor.
- The public parser continues to require complete E-SEQ F2 and MIDI EOT markers,
  valid bounds and channel data, and bounded input/output/event/marker counts.
  Complete SysEx messages are limited to 2 MiB across all continuation packets.
- A valid SMF EOT ends its track, even if ancillary bytes follow within that
  track chunk. After all declared tracks, the converter skips application
  trailers and rejects an additional MTrk at a chunk boundary. Standalone F7
  escapes, cross-track continuations and interleaved transmitted events fail
  safely.

## Verification

`php tests/test-converter.php` includes hand-built header/tempo/SysEx fixtures
and an independent MIDI reader checking event ticks, wire bytes, meters, and
elapsed time. It also runs 142 golden hash comparisons against the APS Python
implementation across both writers, clean and archival metadata, startup
mutes, pedal resets, SysEx timing, MDA, FIL and Q11 reading.
Fixtures are entirely synthetic and require no external checkout at test time.

Run these checks when refreshing the upstream comparisons.

```sh
python3 scripts/generate-aps-fixtures.py /path/to/aps-midi-prep-tool
php tests/test-converter.php
```

Review changed hashes and source provenance before accepting an upstream update.
WordPress tests cover option defaults and validation. Package tests verify that
PIANODIR carries the updated flag bytes. These checks cover software behavior.
They do not replace testing on the target Yamaha instrument.
