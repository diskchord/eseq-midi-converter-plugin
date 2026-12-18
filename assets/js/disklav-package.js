/*
 * Disklavier set and PIANODIR.FIL builder.
 *
 * Derived from APS MIDI Prep Tool's eseq_pianodir.py.
 * Copyright 2026 Alex's Piano Service LLC.
 * Licensed under the Apache License, Version 2.0.
 */
(function (root, factory) {
	'use strict';

	var api = factory();
	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	} else {
		root.APS_EMC_DisklavPackage = api;
	}
}(typeof self !== 'undefined' ? self : this, function () {
	'use strict';

	var PIANODIR_SIZE = 6144;
	var PIANODIR_MAX_TRACKS = 60;
	var PIANODIR_RECORD_SIZE = 0x50;
	var PIANODIR_METADATA_OFFSET = 0x12D0;
	var PIANODIR_METADATA_SIZE = 0x40;
	var PIANODIR_TOTAL_DURATION_OFFSET = 0x1310;
	var PIANODIR_SECONDARY_TOTAL_OFFSET = 0x1314;
	var PIANODIR_COUNT_OFFSET = 0x1316;
	var ESEQ_ORDER_KEY_OFFSET = 0x27;
	var ESEQ_RECORD_END = 0x77;
	var PIANODIR_HEADER = [
		0xFE, 0x00, 0x00, 0x00, 0x14, 0x00, 0x00, 0x50,
		0x49, 0x41, 0x4E, 0x4F, 0x44, 0x49, 0x52, 0x00
	];
	var ESEQ_SIGNATURE = [0x43, 0x4F, 0x4D, 0x2D, 0x45, 0x53, 0x45, 0x51];
	var MDA_PREFIX = [0xFE, 0x00, 0x00, 0xFF, 0xFF, 0x00, 0x00];
	var Q11_SIGNATURE = [0x51, 0x31, 0x31, 0x56, 0x31, 0x2E, 0x30, 0x30];

	function bytesEqualAt(bytes, expected, offset) {
		if (bytes.length < offset + expected.length) {
			return false;
		}
		for (var index = 0; index < expected.length; index += 1) {
			if (bytes[offset + index] !== expected[index]) {
				return false;
			}
		}
		return true;
	}

	function copyBytes(value) {
		if (value instanceof Uint8Array) {
			return new Uint8Array(value);
		}
		if (typeof ArrayBuffer !== 'undefined' && value instanceof ArrayBuffer) {
			return new Uint8Array(value.slice(0));
		}
		if (typeof ArrayBuffer !== 'undefined' && ArrayBuffer.isView && ArrayBuffer.isView(value)) {
			return new Uint8Array(value.buffer.slice(value.byteOffset, value.byteOffset + value.byteLength));
		}
		throw new Error('A Disklavier package song must contain binary FIL data.');
	}

	function basename(value) {
		var normalized = String(value || '').replace(/\\/g, '/');
		return normalized.slice(normalized.lastIndexOf('/') + 1);
	}

	function filenameStem(value) {
		var name = basename(value);
		var dot = name.lastIndexOf('.');
		return dot > 0 ? name.slice(0, dot) : name;
	}

	function dosUpper(value) {
		// FAT folds ASCII case. Unicode expansions could falsely match a different file.
		return value.replace(/[a-z]/g, function (letter) { return letter.toUpperCase(); });
	}

	function safeDosStem(value) {
		var source = Array.from(String(value || '').toUpperCase());
		var output = '';
		source.forEach(function (character) {
			output += /^[A-Z0-9_~-]$/.test(character) ? character : '_';
		});
		output = output.replace(/^_+|_+$/g, '');
		return output || 'PIANO';
	}

	function isDosDeviceStem(value) {
		return /^(?:CON|PRN|AUX|NUL|CLOCK\$|COM[1-9]|LPT[1-9])$/i.test(String(value || ''));
	}

	function archiveNameIsUsed(usedNames, candidate) {
		var normalized = String(candidate || '').toUpperCase();
		return Object.keys(usedNames || {}).some(function (name) {
			return Boolean(usedNames[name]) && String(name).toUpperCase() === normalized;
		});
	}

	function allocateDosName(filename, usedNames) {
		var original = dosUpper(basename(filename));
		// Keep existing legal FIL names intact so a repaired catalog works on its own.
		var base = /^[A-Z0-9!#$%&'()@^_`{}~-]{1,8}\.FIL$/.test(original)
			? filenameStem(original) : safeDosStem(filenameStem(filename));
		/* DOS/Windows reserves these stems even when a normal extension is present. */
		if (isDosDeviceStem(base)) {
			base += '_';
		}
		var stem = base.slice(0, 8);
		var candidate = stem + '.FIL';
		var counter = 2;
		while (archiveNameIsUsed(usedNames, candidate)) {
			var suffix = '~' + counter;
			stem = base.slice(0, Math.max(1, 8 - suffix.length)) + suffix;
			candidate = stem + '.FIL';
			counter += 1;
		}
		if (usedNames) {
			usedNames[candidate] = true;
		}
		return candidate;
	}

	function dosKey(filename) {
		var name = basename(filename).toUpperCase();
		var dot = name.lastIndexOf('.');
		var stem = dot > 0 ? name.slice(0, dot) : name;
		var extension = dot > 0 ? name.slice(dot + 1) : 'FIL';
		var key = new Uint8Array(11);
		key.fill(0x20);
		for (var index = 0; index < Math.min(8, stem.length); index += 1) {
			key[index] = stem.charCodeAt(index) & 0x7F;
		}
		for (var extIndex = 0; extIndex < Math.min(3, extension.length); extIndex += 1) {
			key[8 + extIndex] = extension.charCodeAt(extIndex) & 0x7F;
		}
		return key;
	}

	function readU16LE(bytes, offset) {
		return bytes[offset] | (bytes[offset + 1] << 8);
	}

	function readU32LE(bytes, offset) {
		return (
			bytes[offset]
			+ bytes[offset + 1] * 0x100
			+ bytes[offset + 2] * 0x10000
			+ bytes[offset + 3] * 0x1000000
		) >>> 0;
	}

	function writeU16LE(bytes, offset, value) {
		bytes[offset] = value & 0xFF;
		bytes[offset + 1] = (value >>> 8) & 0xFF;
	}

	function writeU32LE(bytes, offset, value) {
		value = value >>> 0;
		bytes[offset] = value & 0xFF;
		bytes[offset + 1] = (value >>> 8) & 0xFF;
		bytes[offset + 2] = (value >>> 16) & 0xFF;
		bytes[offset + 3] = (value >>> 24) & 0xFF;
	}

	function asciiText(value) {
		var output = '';
		Array.from(String(value || '')).forEach(function (character) {
			var code = character.charCodeAt(0);
			output += code <= 0x7F ? character : '?';
		});
		return output.replace(/\0/g, '');
	}

	function normalizeCatalog(value) {
		var clean = asciiText(value).trim();
		var yamaha = clean.match(/^([A-Z]{3})[\s-]*(\d{4})$/i);
		if (yamaha) {
			return yamaha[1].toUpperCase() + '-' + yamaha[2];
		}
		clean = clean.replace(/\s*-\s*/g, '-').replace(/\s+/g, '-');
		var general = clean.match(/^([A-Z]{2,5})[\s-]*(\d{3,6})([A-Z]?)$/i);
		if (general) {
			return general[1].toUpperCase() + '-' + general[2] + general[3].toUpperCase();
		}
		return clean;
	}

	function metadataBytes(catalogNumber, diskTitle) {
		var catalog = normalizeCatalog(catalogNumber);
		var title = asciiText(diskTitle).trim();
		var combined = '';
		if (catalog && title) {
			combined = catalog.padEnd(16, ' ') + title;
			if (combined.length > PIANODIR_METADATA_SIZE) {
				combined = catalog + ' ' + title;
			}
		} else {
			combined = catalog || title;
		}
		var output = new Uint8Array(PIANODIR_METADATA_SIZE);
		for (var index = 0; index < Math.min(output.length, combined.length); index += 1) {
			output[index] = combined.charCodeAt(index) & 0x7F;
		}
		return output;
	}

	function q11Record(bytes, key) {
		var record = new Uint8Array(PIANODIR_RECORD_SIZE);
		record.set(key, 0x00);
		record[0x0B] = 0x00;
		record[0x0C] = bytes[0x24];
		record.set([0x02, 0x00, 0x00, 0x00], 0x1C);
		record.set([0x10, 0x7F, 0x00, 0x00], 0x20);
		record.set([0x41, 0x01, 0x00, 0x00], 0x24);
		record.set([0x00, 0x02, 0x00, 0x00], 0x28);
		record.set(bytes.slice(0x57, 0x77), 0x30);
		return record;
	}

	function readField(bytes) {
		return String.fromCharCode.apply(null, bytes).split('\0')[0].replace(/ +$/, '');
	}

	function titleBytes(title) {
		if (title.length > 32 || /[^\x20-\x7e\xa0-\xff]/.test(title)) {
			throw new Error('FIL titles must fit in 32 printable Latin-1 bytes.');
		}
		var field = new Uint8Array(32).fill(0x20);
		for (var index = 0; index < title.length; index += 1) {
			field[index] = title.charCodeAt(index);
		}
		return field;
	}

	// Only take ordering and legible titles from surviving, unambiguous records.
	// Counts, playback flags, timing totals and filenames always come from the songs.
	function recoverCatalog(bytes, songs) {
		var ordered = [];
		var titles = new Map();
		var names = new Map();
		songs.forEach(function (song) {
			var name = dosUpper(basename(song.name));
			names.set(name, names.has(name) ? null : song);
		});
		for (var slot = 0; slot < PIANODIR_MAX_TRACKS; slot += 1) {
			var offset = PIANODIR_HEADER.length + slot * PIANODIR_RECORD_SIZE;
			if (offset + 11 > bytes.length) {
				break;
			}
			var stem = readField(bytes.subarray(offset, offset + 8));
			var ext = readField(bytes.subarray(offset + 8, offset + 11));
			var song = names.get(dosUpper(stem + '.' + ext));
			if (!song || ordered.indexOf(song) !== -1) {
				continue;
			}
			ordered.push(song);
			var field = bytes.slice(offset + 0x30, offset + 0x50);
			var title = readField(field);
			if (field.length === 32 && title && !/^\xff+$/.test(title) && !/[^\x20-\x7e\xa0-\xff]/.test(title)) {
				titles.set(song, field);
			}
		}
		var label = readField(bytes.subarray(PIANODIR_METADATA_OFFSET, PIANODIR_TOTAL_DURATION_OFFSET));
		return {
			matched: ordered.length,
			songs: ordered.concat(songs.filter(function (song) { return ordered.indexOf(song) < 0; })),
			titles: titles,
			diskTitle: /^[\x20-\x7e]+$/.test(label) ? label : ''
		};
	}

	function prepareSong(song, usedNames) {
		var bytes = copyBytes(song.bytes);
		if (bytes.length < ESEQ_RECORD_END || bytes[0] !== 0xFE || !bytesEqualAt(bytes, ESEQ_SIGNATURE, 7)) {
			throw new Error('A completed file is not a valid Yamaha E-SEQ FIL song.');
		}
		// Some large FIL songs also have a saturated 0xFFFF length word.
		var q11 = bytesEqualAt(bytes, Q11_SIGNATURE, 0x0F);
		var mda = bytesEqualAt(bytes, MDA_PREFIX, 0) && bytesEqualAt(bytes, [0x80, 0, 0x21, 0, 0x30, 0, 0, 0], 0x17)
			&& bytesEqualAt(bytes, [0xF1, 0], 0x57);
		if (!q11 && (mda || (/\.mda$/i.test(song.name) && bytesEqualAt(bytes, [0xF1, 0, 0xF9], 0x57)))) {
			throw new Error('Clavinova MDA files require MUSIC.DIR, not PIANODIR.FIL.');
		}

		var packagedName = allocateDosName(song.name, usedNames);
		var key = dosKey(packagedName);
		bytes.set(key, ESEQ_ORDER_KEY_OFFSET);
		bytes[ESEQ_ORDER_KEY_OFFSET + 11] = 0x00;
		if (typeof song.title === 'string') {
			bytes.set(titleBytes(song.title), 0x57);
		}

		var record;
		if (q11) {
			record = q11Record(bytes, key);
		} else {
			record = bytes.slice(ESEQ_ORDER_KEY_OFFSET, ESEQ_RECORD_END);
			record.set(key, 0);
		}
		if (song.catalogTitle && typeof song.title !== 'string') {
			if (song.catalogTitle.length !== 32) {
				throw new Error('Invalid directory title field.');
			}
			record.set(song.catalogTitle, 0x30);
		}

		return {
			name: packagedName,
			bytes: bytes,
			record: record,
			originalName: String(song.name || ''),
			renamed: dosUpper(basename(song.name)) !== packagedName
		};
	}

	function buildPianodir(preparedSongs, catalogNumber, diskTitle) {
		if (preparedSongs.length > PIANODIR_MAX_TRACKS) {
			throw new Error('A PIANODIR.FIL set can contain at most 60 songs.');
		}
		var output = new Uint8Array(PIANODIR_SIZE);
		output.set(PIANODIR_HEADER, 0);
		var totalDuration = 0;
		var secondaryTotal = 0;

		preparedSongs.forEach(function (song, slot) {
			var offset = PIANODIR_HEADER.length + slot * PIANODIR_RECORD_SIZE;
			output.set(song.record, offset);
			totalDuration = (totalDuration + readU32LE(song.record, 0x10)) >>> 0;
			secondaryTotal += readU16LE(song.record, 0x16);
		});

		output.set(metadataBytes(catalogNumber, diskTitle), PIANODIR_METADATA_OFFSET);
		writeU32LE(output, PIANODIR_TOTAL_DURATION_OFFSET, totalDuration);
		writeU16LE(output, PIANODIR_SECONDARY_TOTAL_OFFSET, Math.min(secondaryTotal, 0xFFFF));
		writeU16LE(output, PIANODIR_COUNT_OFFSET, preparedSongs.length + 1);
		return output;
	}

	function buildPackage(songs, options) {
		var sourceSongs = Array.prototype.slice.call(songs || []);
		if (!sourceSongs.length) {
			throw new Error('Add at least one completed FIL song to build a Disklavier set.');
		}
		if (sourceSongs.length > PIANODIR_MAX_TRACKS) {
			throw new Error('A PIANODIR.FIL set can contain at most 60 songs.');
		}
		var usedNames = { 'PIANODIR.FIL': true };
		var prepared = sourceSongs.map(function (song) {
			return prepareSong(song, usedNames);
		});
		var settings = options || {};
		var pianodir = buildPianodir(prepared, settings.catalogNumber, settings.diskTitle);
		var entries = [{ name: 'PIANODIR.FIL', bytes: pianodir }];
		prepared.forEach(function (song) {
			entries.push({ name: song.name, bytes: song.bytes });
		});
		return {
			entries: entries,
			pianodir: pianodir,
			songs: prepared
		};
	}

	return {
		PIANODIR_SIZE: PIANODIR_SIZE,
		PIANODIR_MAX_TRACKS: PIANODIR_MAX_TRACKS,
		buildPackage: buildPackage,
		buildPianodir: buildPianodir,
		readField: readField,
		titleBytes: titleBytes,
		recoverCatalog: recoverCatalog,
		allocateDosName: allocateDosName,
		dosKey: dosKey
	};
}));
