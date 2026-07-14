'use strict';

var assert = require('assert');
var crypto = require('crypto');
var disklav = require('../assets/js/disklav-package.js');

var testsRun = 0;

function test(name, callback) {
	try {
		callback();
		testsRun += 1;
	} catch (error) {
		error.message = name + ': ' + error.message;
		throw error;
	}
}

function bytes(value) {
	return new Uint8Array(Buffer.from(value, 'hex'));
}

function sha256(value) {
	return crypto.createHash('sha256').update(Buffer.from(value)).digest('hex');
}

function writeAscii(target, offset, value, length) {
	var text = String(value || '');
	for (var index = 0; index < length; index += 1) {
		target[offset + index] = index < text.length ? text.charCodeAt(index) & 0x7F : 0x20;
	}
}

function writeU16LE(target, offset, value) {
	target[offset] = value & 0xFF;
	target[offset + 1] = (value >>> 8) & 0xFF;
}

function writeU32LE(target, offset, value) {
	value = value >>> 0;
	target[offset] = value & 0xFF;
	target[offset + 1] = (value >>> 8) & 0xFF;
	target[offset + 2] = (value >>> 16) & 0xFF;
	target[offset + 3] = (value >>> 24) & 0xFF;
}

function readU16LE(source, offset) {
	return source[offset] | (source[offset + 1] << 8);
}

function readU32LE(source, offset) {
	return (
		source[offset]
		+ source[offset + 1] * 0x100
		+ source[offset + 2] * 0x10000
		+ source[offset + 3] * 0x1000000
	) >>> 0;
}

function ascii(source) {
	return Buffer.from(source).toString('ascii');
}

function filenameFromKey(key) {
	var stem = ascii(key.slice(0, 8)).replace(/[ \0]+$/g, '');
	var extension = ascii(key.slice(8, 11)).replace(/[ \0]+$/g, '');
	return extension ? stem + '.' + extension : stem;
}

/*
 * Header of TEST.FIL produced by the native PHP converter from the synthetic
 * MIDI fixture in tests/test-converter.php. PIANODIR uses only bytes 0x27..0x76.
 */
var SIMPLE_FIL_HEADER = bytes(
	'fe000089000000434f4d2d455345510000000000000000800040005000000012000000015b0000' +
	'544553542020202046494c005b0404004002000000000000c000000000770000107f000041010000' +
	'80000000000100005465737420202020202020202020202020202020202020202020202020202020'
);

function normalHeader(duration, secondary) {
	var header = new Uint8Array(SIMPLE_FIL_HEADER);
	if (typeof duration === 'number') {
		writeU32LE(header, 0x37, duration);
	}
	if (typeof secondary === 'number') {
		writeU16LE(header, 0x3D, secondary);
	}
	return header;
}

function q11Header() {
	var header = new Uint8Array(0x77);
	header[0] = 0xFE;
	writeAscii(header, 7, 'COM-ESEQ', 8);
	writeAscii(header, 0x0F, 'Q11V1.00', 8);
	header[0x24] = 91;
	writeAscii(header, 0x57, 'Q11 Test', 32);
	return header;
}

test('APS empty PIANODIR parity hash', function () {
	var output = disklav.buildPianodir([], '', '');
	assert.strictEqual(output.length, 6144);
	assert.strictEqual(
		sha256(output),
		'78b5c397d0e0bfc61ab663dc951ffb0ed6df3dcef7953249bfb136c1d49de7eb'
	);
	assert.strictEqual(readU16LE(output, 0x1316), 1);
});

test('APS one-song PIANODIR parity hashes', function () {
	var plain = disklav.buildPackage([{ name: 'TEST.FIL', bytes: SIMPLE_FIL_HEADER }], {});
	assert.strictEqual(
		sha256(plain.pianodir),
		'735bc9d2208fba417dbb86475ad7244f7543100a58daf7949c696224af76573f'
	);
	assert.strictEqual(Buffer.from(plain.pianodir.slice(0x1310, 0x1318)).toString('hex'), '4002000000000200');

	var titled = disklav.buildPackage(
		[{ name: 'TEST.FIL', bytes: SIMPLE_FIL_HEADER }],
		{ diskTitle: 'My Disk' }
	);
	assert.strictEqual(
		sha256(titled.pianodir),
		'3f2001854d3d42ca49a1f47d4e0ba1bfef5746a81b0f48d9c0d6544f583c106b'
	);
});

test('PIANODIR validates missing, malformed, and MDA input', function () {
	assert.throws(function () {
		disklav.buildPackage([], {});
	}, /at least one completed FIL/i);
	assert.throws(function () {
		disklav.buildPackage([{ name: 'SHORT.FIL', bytes: new Uint8Array(20) }], {});
	}, /not a valid Yamaha E-SEQ FIL/i);

	var badSignature = normalHeader();
	badSignature[7] = 0;
	assert.throws(function () {
		disklav.buildPackage([{ name: 'BAD.FIL', bytes: badSignature }], {});
	}, /not a valid Yamaha E-SEQ FIL/i);

	var mda = normalHeader();
	mda.set([0xFE, 0x00, 0x00, 0xFF, 0xFF, 0x00, 0x00], 0);
	assert.throws(function () {
		disklav.buildPackage([{ name: 'CLP.MDA', bytes: mda }], {});
	}, /MUSIC\.DIR, not PIANODIR\.FIL/i);
});

test('PIANODIR accepts 60 songs and rejects 61', function () {
	var sixty = [];
	for (var index = 0; index < 60; index += 1) {
		sixty.push({ name: 'Song ' + index + '.mid', bytes: SIMPLE_FIL_HEADER });
	}
	var output = disklav.buildPackage(sixty, {});
	assert.strictEqual(output.songs.length, 60);
	assert.strictEqual(new Set(output.songs.map(function (song) { return song.name; })).size, 60);
	assert.strictEqual(readU16LE(output.pianodir, 0x1316), 61);

	var sixtyOne = sixty.concat([{ name: 'Overflow.mid', bytes: SIMPLE_FIL_HEADER }]);
	assert.throws(function () {
		disklav.buildPackage(sixtyOne, {});
	}, /at most 60 songs/i);
	assert.throws(function () {
		disklav.buildPianodir(new Array(61).fill({ record: new Uint8Array(0x50) }), '', '');
	}, /at most 60 songs/i);
});

test('DOS names are unique across case and truncation collisions', function () {
	var output = disklav.buildPackage([
		{ name: 'Same.mid', bytes: SIMPLE_FIL_HEADER },
		{ name: 'same.MID', bytes: SIMPLE_FIL_HEADER },
		{ name: 'abcdefgh-one.mid', bytes: SIMPLE_FIL_HEADER },
		{ name: 'ABCDEFGH-two.mid', bytes: SIMPLE_FIL_HEADER },
		{ name: 'PIANODIR.mid', bytes: SIMPLE_FIL_HEADER }
	], {});
	assert.deepStrictEqual(
		output.songs.map(function (song) { return song.name; }),
		['SAME.FIL', 'SAME~2.FIL', 'ABCDEFGH.FIL', 'ABCDEF~2.FIL', 'PIANOD~2.FIL']
	);
	output.songs.forEach(function (song, index) {
		assert.match(song.name, /^[A-Z0-9_~-]{1,8}\.FIL$/);
		assert.strictEqual(filenameFromKey(song.bytes.slice(0x27, 0x32)), song.name);
		assert.strictEqual(filenameFromKey(output.pianodir.slice(0x10 + index * 0x50, 0x1B + index * 0x50)), song.name);
	});
	assert.strictEqual(output.entries[0].name, 'PIANODIR.FIL');
	assert.deepStrictEqual(
		output.entries.slice(1).map(function (entry) { return entry.name; }),
		output.songs.map(function (song) { return song.name; })
	);

	var externallyUsed = { 'song.fil': true };
	assert.strictEqual(disklav.allocateDosName('SONG.mid', externallyUsed), 'SONG~2.FIL');
});

test('DOS device stems are protected case-insensitively', function () {
	var reserved = [
		'con.mid', 'PrN.mid', 'aux.mid', 'NUL.mid', 'clock$.mid',
		'com1.mid', 'COM9.mid', 'lpt1.mid', 'LpT9.mid'
	];
	var used = {};
	reserved.forEach(function (name) {
		var allocated = disklav.allocateDosName(name, used);
		var stem = allocated.replace(/\.FIL$/i, '');
		assert.doesNotMatch(stem, /^(?:CON|PRN|AUX|NUL|CLOCK\$|COM[1-9]|LPT[1-9])$/i);
		assert.match(allocated, /^[A-Z0-9_~-]{1,8}\.FIL$/);
	});
	assert.strictEqual(disklav.allocateDosName('con.mid', {}), 'CON_.FIL');
	assert.strictEqual(disklav.allocateDosName('Com1.mid', {}), 'COM1_.FIL');
	assert.strictEqual(disklav.allocateDosName('lpt9.mid', {}), 'LPT9_.FIL');
});

test('album title and catalog metadata match APS layout and normalization', function () {
	var output = disklav.buildPackage(
		[{ name: 'TEST.FIL', bytes: SIMPLE_FIL_HEADER }],
		{ catalogNumber: 'abc 1234', diskTitle: 'Caf\u00e9\u0000 Recital' }
	).pianodir;
	var metadata = output.slice(0x12D0, 0x1310);
	assert.strictEqual(
		ascii(metadata).replace(/\0+$/g, ''),
		'ABC-1234        Caf? Recital'
	);

	var longTitle = disklav.buildPackage(
		[{ name: 'TEST.FIL', bytes: SIMPLE_FIL_HEADER }],
		{ catalogNumber: 'ab - 123c', diskTitle: 'T'.repeat(64) }
	).pianodir.slice(0x12D0, 0x1310);
	assert.strictEqual(ascii(longTitle), 'AB-123C ' + 'T'.repeat(56));
});

test('Q11 records use the APS special record recipe', function () {
	var source = q11Header();
	var output = disklav.buildPackage([{ name: 'q11-long-name.fil', bytes: source }], {});
	var song = output.songs[0];
	var record = output.pianodir.slice(0x10, 0x60);
	assert.strictEqual(song.name, 'Q11-LONG.FIL');
	assert.strictEqual(filenameFromKey(record.slice(0, 11)), song.name);
	assert.strictEqual(record[0x0B], 0);
	assert.strictEqual(record[0x0C], 91);
	assert.strictEqual(Buffer.from(record.slice(0x1C, 0x2C)).toString('hex'), '02000000107f00004101000000020000');
	assert.strictEqual(ascii(record.slice(0x30, 0x50)).trim(), 'Q11 Test');
	assert.strictEqual(readU32LE(output.pianodir, 0x1310), 0);
});

test('duration totals wrap and secondary totals saturate', function () {
	var output = disklav.buildPackage([
		{ name: 'First.mid', bytes: normalHeader(0xFFFFFFF0, 40000) },
		{ name: 'Second.mid', bytes: normalHeader(0x30, 40000) }
	], {}).pianodir;
	assert.strictEqual(readU32LE(output, 0x1310), 0x20);
	assert.strictEqual(readU16LE(output, 0x1314), 0xFFFF);
	assert.strictEqual(readU16LE(output, 0x1316), 3);
	assert.strictEqual(readU32LE(output, 0x10 + 0x10), 0xFFFFFFF0);
	assert.strictEqual(readU32LE(output, 0x10 + 0x50 + 0x10), 0x30);
});

test('package generation never mutates caller-owned input', function () {
	var source = normalHeader();
	var before = new Uint8Array(source);
	var output = disklav.buildPackage([{ name: 'Renamed Song.mid', bytes: source }], {});
	assert.deepStrictEqual(source, before);
	assert.notStrictEqual(output.songs[0].bytes, source);
	assert.notDeepStrictEqual(output.songs[0].bytes.slice(0x27, 0x32), source.slice(0x27, 0x32));
	output.songs[0].bytes[0] = 0;
	assert.strictEqual(source[0], 0xFE);

	var backing = new Uint8Array(source.length + 4);
	backing.set(source, 2);
	var view = new DataView(backing.buffer, 2, source.length);
	var backingBefore = new Uint8Array(backing);
	disklav.buildPackage([{ name: 'View.mid', bytes: view }], {});
	assert.deepStrictEqual(backing, backingBefore);
});

console.log('Disklavier package tests passed: ' + testsRun + ' tests.');
