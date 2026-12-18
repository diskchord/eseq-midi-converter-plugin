'use strict';

var assert = require('assert');
var performance = require('../assets/js/performance.js');

function hex(text) {
	return Buffer.from(text.replace(/\s/g, ''), 'hex');
}

function chunk(id, payload) {
	var header = Buffer.alloc(8);
	header.write(id);
	header.writeUInt32BE(payload.length, 4);
	return Buffer.concat([header, payload]);
}

function midi() {
	var tracks = Array.from(arguments);
	var header = Buffer.alloc(6);
	header.writeUInt16BE(tracks.length === 1 ? 0 : 1, 0);
	header.writeUInt16BE(tracks.length, 2);
	header.writeUInt16BE(384, 4);
	return Buffer.concat([chunk('MThd', header)].concat(tracks.map(function (track) {
		return chunk('MTrk', hex(track));
	})));
}

function eseq(format, events) {
	var stream = hex(events);
	var header = Buffer.alloc({ FIL: 0x77, Q11: 0x200, MDA: 0x57 }[format]);
	header[0] = 0xFE;
	header.write('COM-ESEQ', 7);
	header.writeUInt32LE(header.length + stream.length, 3);
	header.writeUInt32LE(stream.length, 0x1F);
	header[0x24] = 31; // 60 BPM.
	header[0x33] = 91; // 120 BPM.
	if (format === 'MDA') {
		header.writeUInt32LE(0xFFFF, 3);
		header.writeUInt32LE(header.length + stream.length, 0x1F);
		hex('8000210030000000').copy(header, 0x17);
	} else {
		header.write('  Étude   ', 0x57, 'latin1');
		if (format === 'Q11') {
			header.write('Q11V1.00', 15);
		} else {
			hex('8000400050000000').copy(header, 0x17);
		}
	}
	return Buffer.concat([header, stream]);
}

// Conductor tempo map, running status, note-on release and EOT silence.
var first = '00ff0303436166 00ff510307a120 8300ff51030f4240 8600ff2f00';
var second = '00b00700 00b00764 00b2407f 00903c30 00407f 83003c00 8300804000 00ff2f00';
var source = midi(first, second);
var summary = performance.analyze(source);
assert.deepStrictEqual(summary, {
	format: 'MIDI', title: 'Caf', notes: 2, firstNote: 0, minVelocity: 48, maxVelocity: 127,
	allChannels: [1, 3], cc64: 1, cc66: 0, cc67: 0, mutes: 1, tempos: 1, duration: 2.5,
	tempo: 120, channels: [1], pedals: 1
});
assert.deepStrictEqual(summary.score.map(function (note) { return note.end; }), [0.5, 1.5]);
assert.ok(summary.score[0].level < summary.score[1].level);
assert.strictEqual(performance.analyze(source, '', false).score, undefined);
assert.deepStrictEqual(performance.analyze(source, '', false), summary);

var phrase = performance.analyze(midi('00903c40 60903d50 60ff2f00'));
assert.deepStrictEqual(performance.compare(phrase, performance.analyze(midi('60903c40 30903d50 60ff2f00'))), { maxShiftMs: 63 });
assert.deepStrictEqual(performance.compare(phrase, performance.analyze(midi('60903c40 60903d50 60ff2f00'))), { maxShiftMs: 0 });
['913d50', '903c50', '903d51', '803d50'].forEach(function (changed) {
	var other = performance.analyze(midi('00903c40 60' + changed + ' 60ff2f00'));
	assert.deepStrictEqual(performance.compare(phrase, other), { firstDifference: 2 });
});

// Preserve untouched chunks, other track names, nonzero title delta and trailing data.
var titleTrack = midi('10903c50 10ff0303414243 00ff010358595a 00ff2f00 cdef', '00ff0303444546 00ff2f00');
var withExtra = Buffer.concat([titleTrack.subarray(0, 14), chunk('Xtra', hex('ff0303414243')), titleTrack.subarray(14), hex('ffaaff')]);
var before = Buffer.from(withExtra);
assert.strictEqual(performance.midiTitle(withExtra), 'ABC');
['', '  Café ', 'N'.repeat(127), 'N'.repeat(128), 'N'.repeat(256)].forEach(function (title) {
	var edited = performance.setMidiTitle(withExtra, title);
	assert.strictEqual(performance.midiTitle(edited), title);
	assert.deepStrictEqual(Buffer.from(performance.setMidiTitle(edited, 'ABC')), before);
	assert.deepStrictEqual(withExtra, before);
});
assert.throws(function () { performance.setMidiTitle(withExtra, 'Œ'); }, /Latin-1/);
assert.throws(function () { performance.setMidiTitle(source, 'A'.repeat(257)); }, /256/);
assert.throws(function () { performance.setMidiTitle(source, '\0'); }, /Latin-1/);
var nameless = midi('00c000 00903c40 8300803c00 00ff2f00');
var named = performance.setMidiTitle(nameless, 'É');
assert.deepStrictEqual(Buffer.from(named), midi('00ff0301c9 00c000 00903c40 8300803c00 00ff2f00'));
assert.strictEqual(performance.analyze(named.buffer).duration, 0.5);

// An embedded SysEx delay counts toward the timeline. Both FB factors refer to
// the original clock. Q11 signature takes precedence over the filename.
var events = 'f100 f90402 fb500f f04310f40003f7 903c70 fb6807 f40003 803c00 f2';
['FIL', 'Q11', 'MDA'].forEach(function (format) {
	var bytes = eseq(format, events);
	var result = performance.analyze(bytes);
	var title = format === 'MDA' ? '' : '  Étude';
	assert.strictEqual(result.format, format);
	assert.strictEqual(result.tempo, format === 'FIL' ? 240 : 120);
	assert.strictEqual(result.tempos, 1);
	assert.strictEqual(result.notes, 1);
	assert.strictEqual(result.firstNote, format === 'FIL' ? 0.25 : 0.5);
	assert.strictEqual(result.duration, format === 'FIL' ? 0.75 : 1.5);
	assert.strictEqual(result.title, title);
	assert.strictEqual(performance.eseqTitle(bytes), title);
	if (format === 'MDA') {
		bytes.writeUInt32LE(bytes.length, 3);
		assert.strictEqual(performance.analyze(bytes, 'SONG.mDa').format, 'MDA');
	} else if (format === 'Q11') {
		hex('f100f9').copy(bytes, 0x57);
		bytes.writeUInt32LE(bytes.length, 0x1F);
		assert.strictEqual(performance.analyze(bytes, 'song.MDA').duration, 1.5);
	}
});

// Legacy block estimates may cut through music; exact lengths may not.
var legacy = eseq('FIL', 'f100' + 'f6'.repeat(2048) + '903c41 f40003 803c00 f2');
legacy.writeUInt32LE(2048, 0x1F);
legacy.writeUInt32LE(2048 + 0x77 - 256, 3);
assert.strictEqual(performance.analyze(legacy).notes, 1);
legacy.writeUInt32LE(0xFFFF, 3);
legacy.writeUInt32LE(0x50, 0x1F);
hex('00770100').copy(legacy, 0x43);
assert.strictEqual(performance.analyze(legacy).duration, 0.5);
legacy[0x43] = 1;
assert.throws(function () { performance.analyze(legacy); }, /end marker/);

// Sustain, sostenuto, soft pedal, repeated pitches, CC121 reset and split GM reset.
var pedalled = performance.analyze(midi('00903c50 00b0427f 00903c50 00803c00 60803c00 60b04200 ' +
	'00b0407f 00b0437f 00903c50 00803c00 60b07900 00b0407f 00903c50 00803c00 ' +
	'00f0027e7f 60f7030901f7 60ff2f00'));
assert.deepStrictEqual(pedalled.score.map(function (note) { return note.end; }), [0.25, 0.125, 0.375, 0.5]);
assert.ok(pedalled.score[2].level < pedalled.score[3].level);
assert.strictEqual(pedalled.pedals, 5);
var allOff = performance.analyze(midi('00b0407f 00903c50 60b07800 00903c50 60b07b00 60b04000 00ff2f00'));
assert.deepStrictEqual(allOff.score.map(function (note) { return note.end; }), [0.125, 0.375]);
var muted = performance.analyze(midi('00b00700 00903c40 8300803c00 00ff2f00'));
assert.strictEqual(muted.mutes, 1);
assert.strictEqual(muted.score[0].level, 0);
var ports = performance.analyze(midi('00ff210100 00b00700 00ff2f00', '00ff210101 00903c40 8300803c00 00ff2f00'));
assert.ok(ports.score[0].level > 0);

// Never rely on padding or JS out-of-range reads for truncated events.
[
	Buffer.alloc(0), hex('4d546864ffffffff'), midi('00ff5181'), midi('00ff5103000000 00ff2f00'),
	Buffer.concat([source, chunk('Xtra', hex('00')), chunk('MTrk', hex('00ff2f00'))]),
	midi('00ff2f01ff'), midi('00f0030000'), midi('00903c40'), midi('00c000 00ff0100 0001 00ff2f00'),
	midi('8180808000903c40 00ff2f00'), midi('00903c80 00ff2f00'), midi('00f000 00ff2f00'),
	eseq('FIL', 'f100f043f2'), eseq('FIL', 'f100903cf2'), eseq('Q11', 'f100f4'), eseq('MDA', 'f100f9'),
	eseq('FIL', 'f100' + 'f6'.repeat(250000) + 'f2')
].forEach(function (invalid) {
	assert.throws(function () { performance.analyze(invalid); });
});

// Exercise the scheduler without audio hardware or wall-clock timers.
assert.throws(function () { performance.play(summary); }, /Web Audio/);
var timer;
var context;
var originalInterval = global.setInterval;
var originalClear = global.clearInterval;
global.setInterval = function (update) { timer = update; return 1; };
global.clearInterval = function () { timer = null; };
function noop() {}
global.AudioContext = function () {
	context = this;
	this.currentTime = 10;
	this.started = [];
	this.closed = 0;
	this.close = function () { ++this.closed; };
	this.createDynamicsCompressor = function () { return { connect: noop }; };
	this.createPeriodicWave = noop;
	this.createGain = function () {
		return { connect: noop, gain: { setValueAtTime: noop, linearRampToValueAtTime: noop, exponentialRampToValueAtTime: noop } };
	};
	this.createOscillator = function () {
		return {
			frequency: {}, setPeriodicWave: noop, connect: noop, stop: noop,
			start: function (time) { context.started.push(time); }
		};
	};
};
try {
	var ended = 0;
	function done(error) {
		assert.ifError(error);
		++ended;
	}
	var player = performance.play(summary, 0, done);
	assert.ok(context.started.length >= 2);
	assert.strictEqual(player.position(), 0);
	context.currentTime += 0.5;
	assert.ok(Math.abs(player.position() - 0.475) < 0.0001);
	player.stop();
	player.stop();
	assert.strictEqual(context.closed, 1);
	assert.strictEqual(timer, null);
	assert.strictEqual(ended, 0);
	player = performance.play(summary, 1, done);
	assert.strictEqual(context.started.length, 1); // Second note is already sounding.
	assert.strictEqual(player.position(), 1);
	context.currentTime += 2;
	timer();
	assert.strictEqual(player.position(), 2.5);
	assert.strictEqual(context.closed, 1);
	assert.strictEqual(ended, 1);
	player = performance.play(performance.analyze(midi('00903c40'.repeat(1000) + '8300ff2f00')));
	assert.ok(context.started.length > 0 && context.started.length <= 96);
	player.stop();
} finally {
	global.setInterval = originalInterval;
	global.clearInterval = originalClear;
	delete global.AudioContext;
}

console.log('Performance summaries, title round trips and audio preview tests passed.');
