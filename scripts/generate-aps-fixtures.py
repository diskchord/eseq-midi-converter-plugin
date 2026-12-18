#!/usr/bin/env python3
"""Regenerate synthetic golden hashes from an explicitly supplied APS checkout.

Usage: python3 scripts/generate-aps-fixtures.py /path/to/aps-midi-prep-tool
The PHP suite consumes the committed JSON without Python or APS dependencies.
No musical/customer files are read. Review upstream changes before regenerating.
"""

import base64
import hashlib
import json
from pathlib import Path
import random
import struct
import subprocess
import sys

source = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(source))
sys.dont_write_bytecode = True
from aps_midi_prep_tool_app.eseq_converter import (  # noqa: E402
    convert_eseq_bytes_to_midi_bytes,
    convert_midi_bytes_to_eseq_bytes,
)


def vlq(value):
    result = bytes((value & 127,))
    value >>= 7
    while value:
        result = bytes((128 | (value & 127),)) + result
        value >>= 7
    return result


def midi(events, division=384, end=0):
    track, previous = bytearray(), 0
    for tick, raw in sorted(events, key=lambda event: event[0]):
        track.extend(vlq(tick - previous) + raw)
        previous = tick
    track.extend(vlq(max(previous, end) - previous) + b"\xff\x2f\x00")
    return struct.pack(">4sIHHH", b"MThd", 6, 0, 1, division) + b"MTrk" + struct.pack(">I", len(track)) + track


cases = []


def add(name, method, data, args, output):
    cases.append({"name": name, "method": method, "input_base64": base64.b64encode(data).decode(),
                  "args": args, "sha256": hashlib.sha256(output).hexdigest()})


for seed in range(24):
    rng = random.Random(seed)
    division = rng.choice((96, 384, 480, 960))
    events = [(0, b"\xff\x03\x07Fixture"), (0, b"\xff\x51\x03" + rng.choice((500000, 512820, 1000000, 333333)).to_bytes(3, "big"))]
    # Nonminimal but legal metadata lengths and simultaneous meters.
    events += [(0, b"\xff\x58\x80\x04\x06\x03\x18\x08"), (0, b"\xff\x58\x04\x03\x02\x18\x08")]
    if seed % 2:
        events += [(0, b"\xf0\x07\x43\x1f\x4c\x00\x00\x7e\xf7")]
    for index in range(8):
        tick = index * division + rng.choice((0, 1, 2, 3, 127))
        channel = rng.choice((0, 0, 0, 3, 15))
        key = 48 + index
        events.extend(((tick, bytes((0x90 | channel, key, 60))),
                       (tick + division // 2, bytes((0x80 | channel, key, 0)))))
        events.append((tick, bytes((0xB0, rng.choice((64, 67)), rng.choice((0, 32, 61, 64, 82, 83, 84, 127))))))
    events.append((3 * division, b"\xff\x51\x03\x06\x1a\x80"))
    data = midi(events, division, 10 * division)
    for container, timing, pedal in (("fil", "auto", "auto"), ("fil", "preserve", "auto"), ("fil", "mid2eseq", "preserve"), ("mda", "auto", "auto")):
        name = f"synthetic-{seed}-{container}-{timing}-{pedal}"
        filename = "FIXTURE." + container.upper()
        output = convert_midi_bytes_to_eseq_bytes(data, filename_hint=filename, cc7_policy="preserve",
            container_variant="clavinova_mda" if container == "mda" else "disklavier", timing_policy=timing, pedal_policy=pedal)
        add(name, "midi_to_eseq", data, [filename, container, "preserve", timing, pedal], output)

# Header and relative-tempo interpretation use hand-built input, not writer output.
for kind, size in (("fil", 0x77), ("q11", 0x200), ("mda", 0x57)):
    for tempo in (0, 31, 88, 91):
        header = bytearray(size)
        header[0] = 0xFE
        header[7:15] = b"COM-ESEQ"
        header[0x17:0x1f] = bytes.fromhex("8000400050000000")
        header[0x24] = header[0x33] = tempo
        header[0x34:0x36] = b"\x03\x08"
        if kind != "mda":
            header[0x57:0x77] = b"Fixture".ljust(32, b" ")
        if kind == "q11":
            header[0x0f:0x17] = b"Q11V1.00"
            header[0x19] = 0x21
        if kind == "mda":
            header[:7] = bytes.fromhex("fe0000ffff0000")
            header[0x17:0x1f] = bytes.fromhex("8000210030000000")
        stream = bytes.fromhex("f100fb4d02f04310f403004c00007ef7903c40f40003fb500f803c00f40003fb0906f360f2")
        if kind != "mda":
            header[3:7] = (size + len(stream)).to_bytes(4, "little")
        header[0x1f:0x23] = (size + len(stream) if kind == "mda" else len(stream)).to_bytes(4, "little")
        data = bytes(header) + stream
        # Empty filename retains APS's generic MDA title.
        for policy in ("clean", "archival"):
            output = convert_eseq_bytes_to_midi_bytes(data, cc7_policy="preserve", midi_metadata_policy=policy)
            add(f"header-{kind}-{tempo}-{policy}", "eseq_to_midi", data, ["", "preserve", policy], output)

# Each reset falls between identical presses on both detailed pedal lanes.
for name, reset in (
    ("ch1", ["b07900"]), ("ch3", ["b27900"]), ("unrelated", ["b17900"]),
    ("gm", ["f0057e7f0901f7"]), ("gm2", ["f0057e7f0903f7"]),
    ("gs", ["f00a4110421240007f0041f7"]), ("xg", ["f00843104c00007e00f7"]),
    ("packetized-xg", ["f00343104c", "f70500007e00f7"]),
):
    press = ["b0435a", "b04054"]
    sequence = press + reset + press + ["903c40", "803c00"]
    data = midi([(i * 96, bytes.fromhex(raw)) for i, raw in enumerate(sequence)])
    for timing in ("auto", "preserve"):
        output = convert_midi_bytes_to_eseq_bytes(data, filename_hint="RESET.FIL", timing_policy=timing)
        add(f"reset-{name}-{timing}", "midi_to_eseq", data, ["RESET.FIL", "fil", "preserve", timing], output)

# A tempo and a meter at the tick where the first SysEx ends and the next begins.
data = midi([
    (0, bytes.fromhex("f0024301")), (96, bytes.fromhex("f70202f7")),
    (96, bytes.fromhex("ff51030f4240")), (96, bytes.fromhex("ff580403021808")),
    (96, bytes.fromhex("f0024311")), (192, bytes.fromhex("f70212f7")),
    (192, bytes.fromhex("903c40")), (576, bytes.fromhex("803c00")),
])
for container, variant in (("fil", "disklavier"), ("mda", "clavinova_mda")):
    name = "CLOCK." + container.upper()
    output = convert_midi_bytes_to_eseq_bytes(data, filename_hint=name, timing_policy="preserve", container_variant=variant)
    add(f"sysex-clock-{container}", "midi_to_eseq", data, [name, container, "preserve", "preserve"], output)
    exported = convert_eseq_bytes_to_midi_bytes(output, midi_metadata_policy="archival")
    add(f"sysex-clock-{container}-export", "eseq_to_midi", output, [], exported)

data = midi([(0, bytes.fromhex("ff51030f4240")), (1, bytes.fromhex("ff510307a120")),
             (2, bytes.fromhex("903c40")), (1920, bytes.fromhex("803c00"))], division=1920)
output = convert_midi_bytes_to_eseq_bytes(data, filename_hint="TEMPO.FIL", timing_policy="preserve")
add("rounded-tempo", "midi_to_eseq", data, ["TEMPO.FIL", "fil", "preserve", "preserve"], output)
data = midi([(0, bytes.fromhex("b00700")), (0, bytes.fromhex("b10700")),
             (12000, bytes.fromhex("b00764")), (12001, bytes.fromhex("903c40")),
             (12001, bytes.fromhex("b00700")), (12002, bytes.fromhex("b00700")),
             (12100, bytes.fromhex("803c00"))])
source_fil = convert_midi_bytes_to_eseq_bytes(data, filename_hint="MUTES.FIL", timing_policy="preserve")
output = convert_eseq_bytes_to_midi_bytes(source_fil, midi_metadata_policy="archival")
add("startup-mutes", "eseq_to_midi", source_fil, [], output)

destination = Path(__file__).resolve().parents[1] / "tests/fixtures/aps-reference.json"
destination.parent.mkdir(parents=True, exist_ok=True)
revision = subprocess.check_output(["git", "-C", str(source), "rev-parse", "HEAD"], text=True).strip()
modules = ("eseq_converter.py", "eseq_header.py", "eseq_pedals.py", "eseq_legacy.py", "midi_type0_converter.py", "smf.py")
hashes = {name: hashlib.sha256((source / "aps_midi_prep_tool_app" / name).read_bytes()).hexdigest() for name in modules}
destination.write_text(json.dumps({"source_revision": revision, "source_sha256": hashes, "cases": cases}, indent=2) + "\n")
print(f"Wrote {len(cases)} synthetic APS reference cases to {destination}")
