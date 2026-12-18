/*
 * Disklavier 720 KiB FAT12 and HFE v1 writers.
 * Geometry and IBM MFM layout follow APS MIDI Prep Tool and APS Song Check.
 * Copyright 2026 Alex's Piano Service LLC. Apache License, Version 2.0.
 */
(function (root, factory) {
	'use strict';
	if (typeof module === 'object' && module.exports) {
		module.exports = factory();
	} else {
		root.APS_EMC_DiskImages = factory();
	}
}(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	var CYLINDERS = 80;
	var HEADS = 2;
	var SECTORS = 9;
	var SECTOR_SIZE = 512;
	var IMG_SIZE = CYLINDERS * HEADS * SECTORS * SECTOR_SIZE;
	var CLUSTER_SIZE = 2 * SECTOR_SIZE;
	var FAT_SIZE = 3 * SECTOR_SIZE;
	var ROOT_START = SECTOR_SIZE + 2 * FAT_SIZE;
	var ROOT_ENTRIES = 112;
	var DATA_START = ROOT_START + ROOT_ENTRIES * 32;
	var CAPACITY = IMG_SIZE - DATA_START;
	var DIRECTORY_SIZE = 6144;
	var SONG_LIMIT = 60;

	// Planning also works on queue items before their blobs have been read.
	function allocation(song) {
		var size = song.blob ? song.blob.size : song.size;
		if (size === undefined && song.bytes) {
			size = song.bytes.byteLength;
		}
		if (!Number.isSafeInteger(size) || size <= 0) {
			throw new Error('Each song needs a valid file size.');
		}
		return Math.ceil(size / CLUSTER_SIZE) * CLUSTER_SIZE;
	}

	function used(songs) {
		return songs.reduce(function (sum, song) {
			return sum + allocation(song);
		}, DIRECTORY_SIZE);
	}

	function plan(songs) {
		var disks = [];
		var current;
		var occupied;
		songs.forEach(function (song) {
			var required = allocation(song);
			if (required + DIRECTORY_SIZE > CAPACITY) {
				var error = new Error('This song is too large for a 720 KB disk with PIANODIR.FIL.');
				error.code = 'tooLarge';
				error.song = song;
				throw error;
			}
			if (!current || current.length === SONG_LIMIT || occupied + required > CAPACITY) {
				current = [];
				disks.push(current);
				occupied = DIRECTORY_SIZE;
			}
			current.push(song);
			occupied += required;
		});
		return disks;
	}

	function ascii(bytes, offset, text) {
		for (var i = 0; i < text.length; i += 1) {
			bytes[offset + i] = text.charCodeAt(i);
		}
	}

	function writeBootSector(bytes, view) {
		bytes.set([0xEB, 0x3C, 0x90]);
		ascii(bytes, 3, 'MSDOS5.0');
		view.setUint16(11, SECTOR_SIZE, true);
		bytes[13] = CLUSTER_SIZE / SECTOR_SIZE;
		view.setUint16(14, 1, true);
		bytes[16] = 2;
		view.setUint16(17, ROOT_ENTRIES, true);
		view.setUint16(19, IMG_SIZE / SECTOR_SIZE, true);
		bytes[21] = 0xF9;
		view.setUint16(22, FAT_SIZE / SECTOR_SIZE, true);
		view.setUint16(24, SECTORS, true);
		view.setUint16(26, HEADS, true);
		bytes[38] = 0x29;
		// Each new volume gets an independent serial, even with the same title.
		view.setUint32(39, Math.floor(Math.random() * 0x100000000), true);
		ascii(bytes, 43, 'NO NAME    FAT12   ');
		bytes.set([0x55, 0xAA], 510);
	}

	function setCluster(fat, cluster, next) {
		// Two FAT12 entries share the middle byte of each three-byte group.
		var offset = Math.floor(cluster * 3 / 2);
		if (cluster & 1) {
			fat[offset] = (fat[offset] & 0x0F) | (next << 4);
			fat[offset + 1] = next >> 4;
		} else {
			fat[offset] = next;
			fat[offset + 1] = (fat[offset + 1] & 0xF0) | (next >> 8);
		}
	}

	// Accept the complete, already renamed entries from DisklavPackage.buildPackage.
	function img(entries) {
		if (entries.length < 2 || entries.length > SONG_LIMIT + 1 ||
			entries[0].name !== 'PIANODIR.FIL' || !entries[0].bytes || entries[0].bytes.length !== DIRECTORY_SIZE) {
			throw new Error('A disk needs PIANODIR.FIL and 1 to 60 songs.');
		}
		var bytes = new Uint8Array(IMG_SIZE);
		var view = new DataView(bytes.buffer);
		writeBootSector(bytes, view);
		var fat = bytes.subarray(SECTOR_SIZE, SECTOR_SIZE + FAT_SIZE);
		fat.set([0xF9, 0xFF, 0xFF]);
		var names = new Set();
		var cluster = 2;
		var now = new Date();
		var date = ((now.getFullYear() - 1980) << 9) | ((now.getMonth() + 1) << 5) | now.getDate();
		var time = (now.getHours() << 11) | (now.getMinutes() << 5) | (now.getSeconds() >> 1);
		entries.forEach(function (entry, index) {
			if (!/^[A-Z0-9!#$%&'()@^_`{}~-]{1,8}\.FIL$/.test(entry.name) || names.has(entry.name)) {
				throw new Error('The disk needs unique DOS 8.3 FIL names.');
			}
			names.add(entry.name);
			if (!(entry.bytes instanceof Uint8Array) || !entry.bytes.length) {
				throw new Error('A disk entry is missing its FIL data.');
			}
			var start = DATA_START + (cluster - 2) * CLUSTER_SIZE;
			var end = cluster + Math.ceil(entry.bytes.length / CLUSTER_SIZE);
			if (end > 2 + CAPACITY / CLUSTER_SIZE) {
				throw new Error('The selected files exceed the 720 KB disk capacity.');
			}
			var offset = ROOT_START + index * 32;
			ascii(bytes, offset, entry.name.slice(0, -4).padEnd(8, ' ') + 'FIL');
			bytes[offset + 11] = 0x20;
			view.setUint16(offset + 14, time, true);
			view.setUint16(offset + 16, date, true);
			view.setUint16(offset + 18, date, true);
			view.setUint16(offset + 22, time, true);
			view.setUint16(offset + 24, date, true);
			view.setUint16(offset + 26, cluster, true);
			view.setUint32(offset + 28, entry.bytes.length, true);
			bytes.set(entry.bytes, start);
			for (; cluster < end; cluster += 1) {
				setCluster(fat, cluster, cluster + 1 === end ? 0xFFF : cluster + 1);
			}
		});
		bytes.set(fat, SECTOR_SIZE + FAT_SIZE);
		return bytes;
	}

	// At 250 kbit/s and 300 rpm one revolution holds 6,250 bytes before
	// MFM clock bits. HFE v1 stores the earliest bit in each byte's low bit.
	var SIDE_BYTES = 12500;
	var BLOCKS = Math.ceil(SIDE_BYTES / 256);
	var mfm = new Uint16Array(256);
	var crcTable = new Uint16Array(256);
	for (var i = 0; i < 256; i += 1) {
		var previous = 0;
		var crc = i << 8;
		for (var bit = 0; bit < 8; bit += 1) {
			var data = (i >> (7 - bit)) & 1;
			var clock = (previous | data) ? 0 : 1;
			mfm[i] |= (clock | (data << 1)) << (bit * 2);
			previous = data;
			crc = (crc << 1) ^ ((crc & 0x8000) ? 0x1021 : 0);
		}
		crcTable[i] = crc;
	}

	function encodeSide(source, cylinder, head) {
		var side = new Uint8Array(SIDE_BYTES);
		var cursor = 0;
		var lastBit = 0;
		function write(value) {
			// A preceding one suppresses the first clock bit across byte boundaries.
			var word = mfm[value] & ~lastBit;
			side[cursor++] = word;
			side[cursor++] = word >> 8;
			lastBit = value & 1;
		}
		function repeat(value, count) {
			for (var j = 0; j < count; j += 1) {
				write(value);
			}
		}
		function sync(indexMark) {
			repeat(0, 12);
			// C2 (0x5224) and A1 (0x4489) have deliberately missing clocks.
			for (var j = 0; j < 3; j += 1) {
				side[cursor++] = indexMark ? 0x4A : 0x22;
				side[cursor++] = indexMark ? 0x24 : 0x91;
			}
			lastBit = indexMark ? 0 : 1;
		}
		function field(mark, payload) {
			sync(false);
			// CRC-16/CCITT, initialized to 0xFFFF and advanced through A1 A1 A1.
			var checksum = 0xCDB4;
			for (var j = -1; j < payload.length; j += 1) {
				var value = j < 0 ? mark : payload[j];
				write(value);
				checksum = ((checksum << 8) & 0xFFFF) ^ crcTable[(checksum >> 8) ^ value];
			}
			write(checksum >> 8);
			write(checksum & 0xFF);
		}
		repeat(0x4E, 80);
		sync(true);
		write(0xFC);
		repeat(0x4E, 50);
		for (var sector = 0; sector < SECTORS; sector += 1) {
			var start = ((cylinder * HEADS + head) * SECTORS + sector) * SECTOR_SIZE;
			field(0xFE, [cylinder, head, sector + 1, 2]);
			repeat(0x4E, 22);
			field(0xFB, source.subarray(start, start + SECTOR_SIZE));
			repeat(0x4E, 84);
		}
		repeat(0x4E, (SIDE_BYTES - cursor) / 2);
		return side;
	}

	function hfe(source) {
		if (!(source instanceof Uint8Array) || source.length !== IMG_SIZE) {
			throw new Error('HFE export requires a complete 720 KB IMG.');
		}
		var bytes = new Uint8Array((2 + CYLINDERS * BLOCKS) * 512);
		var view = new DataView(bytes.buffer);
		bytes.fill(0xFF, 0, 1024);
		ascii(bytes, 0, 'HXCPICFE');
		bytes.set([0, CYLINDERS, HEADS, 0], 8); // Revision 0, ISO IBM MFM.
		view.setUint16(12, 250, true);
		view.setUint16(14, 300, true);
		bytes[16] = 0; // IBM PC double density.
		bytes[17] = 1;
		view.setUint16(18, 1, true); // Track table in the second 512-byte block.
		for (var cylinder = 0; cylinder < CYLINDERS; cylinder += 1) {
			var first = 2 + cylinder * BLOCKS;
			view.setUint16(512 + cylinder * 4, first, true);
			view.setUint16(514 + cylinder * 4, HEADS * SIDE_BYTES, true);
			for (var head = 0; head < HEADS; head += 1) {
				var side = encodeSide(source, cylinder, head);
				for (var block = 0; block < BLOCKS; block += 1) {
					// Alternate 256-byte fragments from each side in every block.
					bytes.set(side.subarray(block * 256, (block + 1) * 256), (first + block) * 512 + head * 256);
				}
			}
		}
		return bytes;
	}

	return { capacity: CAPACITY, plan: plan, used: used, img: img, hfe: hfe };
}));
