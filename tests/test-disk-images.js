'use strict';

var assert = require('assert').strict;
var disks = require('../assets/js/disk-images.js');
var catalog = require('../assets/js/disklav-package.js');

// Synthetic headers and varied sector payloads. No commercial songs or disk
// images are required to exercise the complete filesystem and MFM stream.
function song(name, size) {
	var bytes = new Uint8Array(size);
	for (var i = 0; i < size; i += 1) {
		bytes[i] = (i * 41 + (i >> 9) + (i >> 16)) & 255;
	}
	bytes[0] = 0xFE;
	bytes.set(Buffer.from('COM-ESEQ'), 7);
	return { name: name, bytes: bytes };
}

var available = 707 * 1024;
assert.equal(disks.capacity, 713 * 1024);
assert.equal(disks.used([]), catalog.PIANODIR_SIZE);
assert.deepEqual(disks.plan([]), []);
assert.equal(disks.used([{ size: 1025 }, { bytes: new Uint8Array(10), blob: { size: 2049 } }]), 11 * 1024);
var oversized = { name: 'BIG.FIL', size: available + 1 };
assert.throws(function () { disks.plan([{ size: 128 }, oversized]); }, function (error) {
	return error.code === 'tooLarge' && error.song === oversized;
});
assert.throws(function () { disks.plan([{ size: -1 }]); }, /size/);
assert.throws(function () { disks.plan([{}]); }, /size/);

var small = Array.from({ length: 121 }, function (_, i) {
	return { name: i + '.FIL', size: 8192 };
});
var groups = disks.plan(small);
assert.deepEqual(groups.map(function (group) { return group.length; }), [60, 60, 1]);
groups.flat().forEach(function (item, index) { assert.equal(item, small[index]); });

// The last song would fit if file sizes were summed without cluster rounding.
var source = [
	song('Long title.FIL', 1025),
	song('Long title.FIL', available - 2048),
	song('C.FIL', 200)
];
var split = disks.plan(source);
assert.equal(split.length, 2);
assert.equal(disks.used(split[0]), disks.capacity);
assert.deepEqual(split[1], [source[2]]);
var entries = catalog.buildPackage(split[0], { diskTitle: 'Capacity test' }).entries;
assert.throws(function () { disks.img(entries.concat(source[2])); }, /capacity/);
assert.throws(function () { disks.img(entries.concat(entries[1])); }, /unique/);
assert.throws(function () { disks.img(entries.slice(1)); }, /PIANODIR/);
assert.throws(function () { disks.img(entries.concat(song('../C.FIL', 200))); }, /DOS/);
assert.throws(function () { disks.hfe(new Uint8Array(737279)); }, /720 KB/);

function verifyFat12(image, files) {
	var bytes = Buffer.from(image);
	assert.equal(bytes.length, 737280);
	assert.equal(bytes.readUInt16LE(510), 0xAA55);
	assert.equal(bytes.readUInt16LE(11), 512);
	assert.equal(bytes[13], 2);
	assert.equal(bytes.readUInt16LE(14), 1);
	assert.equal(bytes[16], 2);
	assert.equal(bytes.readUInt16LE(17), 112);
	assert.equal(bytes.readUInt16LE(19), 1440);
	assert.equal(bytes[21], 0xF9);
	assert.equal(bytes.readUInt16LE(22), 3);
	assert.equal(bytes.readUInt16LE(24), 9);
	assert.equal(bytes.readUInt16LE(26), 2);
	var fat = bytes.subarray(512, 2048);
	assert.deepEqual(fat, bytes.subarray(2048, 3584));
	assert.equal(fat.readUIntLE(0, 3), 0xFFFFF9);
	var seen = new Set();
	files.forEach(function (file, index) {
		var pos = 3584 + index * 32;
		assert.deepEqual(bytes.subarray(pos, pos + 11), Buffer.from(catalog.dosKey(file.name)));
		assert.equal(bytes[pos + 11], 0x20);
		var size = bytes.readUInt32LE(pos + 28);
		var cluster = bytes.readUInt16LE(pos + 26);
		var data = [];
		while (cluster < 0xFF8) {
			assert.ok(cluster >= 2 && cluster < 715 && !seen.has(cluster));
			seen.add(cluster);
			var offset = 7168 + (cluster - 2) * 1024;
			data.push(bytes.subarray(offset, offset + 1024));
			var pair = fat.readUIntLE((cluster >> 1) * 3, 3);
			cluster = (cluster & 1) ? pair >> 12 : pair & 0xFFF;
		}
		assert.equal(data.length, Math.ceil(size / 1024));
		assert.deepEqual(Buffer.concat(data).subarray(0, size), Buffer.from(file.bytes));
	});
	assert.equal(bytes[3584 + files.length * 32], 0);
	assert.equal(seen.size * 1024, disks.used(files.slice(1)));
}

// Read fields independently by finding missing-clock A1 marks. Verify the
// CCITT remainder over each complete field, including syncs and stored CRC.
function readField(track, cursor, length) {
	var field = Buffer.alloc(length);
	var previous = 1;
	for (var i = 0; i < length; i += 1) {
		for (var j = 0; j < 8; j += 1) {
			var pair = (track[cursor + 2 * i + (j >> 2)] >> (2 * (j % 4))) & 3;
			var value = pair >> 1;
			assert.equal(pair & 1, previous || value ? 0 : 1);
			field[i] = (field[i] << 1) | value;
			previous = value;
		}
	}
	var crc = 0xFFFF;
	Buffer.concat([Buffer.from([0xA1, 0xA1, 0xA1]), field]).forEach(function (value) {
		crc ^= value << 8;
		for (var bit = 0; bit < 8; bit += 1) {
			crc = ((crc << 1) ^ ((crc & 0x8000) ? 0x1021 : 0)) & 0xFFFF;
		}
	});
	assert.equal(crc, 0);
	return field.subarray(0, -2);
}

function verifyHfe(hfe, image) {
	var data = Buffer.from(hfe);
	assert.equal(data.toString('ascii', 0, 8), 'HXCPICFE');
	assert.deepEqual(Array.from(data.subarray(8, 12)), [0, 80, 2, 0]);
	assert.equal(data.readUInt16LE(12), 250);
	assert.equal(data.readUInt16LE(14), 300);
	assert.equal(data[16], 0);
	assert.equal(data.readUInt16LE(18), 1);
	assert.equal(data[21], 0xFF);
	var sync = Buffer.from([0x22, 0x91, 0x22, 0x91, 0x22, 0x91]);
	var sectors = [];
	for (var cylinder = 0; cylinder < 80; cylinder += 1) {
		var start = data.readUInt16LE(512 + cylinder * 4) * 512;
		var length = data.readUInt16LE(514 + cylinder * 4) / 2;
		assert.equal(length, 12500);
		for (var head = 0; head < 2; head += 1) {
			var track = Buffer.alloc(length);
			for (var pos = 0; pos < length; pos += 256) {
				var block = start + 2 * pos + head * 256;
				data.copy(track, pos, block, block + 256);
			}
			var cursor = 0;
			for (var number = 1; number <= 9; number += 1) {
				cursor = track.indexOf(sync, cursor);
				assert.ok(cursor >= 0);
				var id = readField(track, cursor + 6, 7);
				assert.deepEqual(Array.from(id), [0xFE, cylinder, head, number, 2]);
				cursor = track.indexOf(sync, cursor + 20);
				assert.ok(cursor >= 0);
				var payload = readField(track, cursor + 6, 515);
				assert.equal(payload[0], 0xFB);
				sectors.push(payload.subarray(1));
				cursor += 6 + 515 * 2;
			}
			assert.equal(track.indexOf(sync, cursor), -1);
		}
	}
	assert.equal(sectors.length, 1440);
	assert.deepEqual(Buffer.concat(sectors), Buffer.from(image));
}

var image = disks.img(entries);
verifyFat12(image, entries);
var second = catalog.buildPackage(split[1]).entries;
verifyFat12(disks.img(second), second);
verifyHfe(disks.hfe(image), image);
console.log('Passed disk splitting, FAT12 readback and all 1,440 HFE sectors.');
