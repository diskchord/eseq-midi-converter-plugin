/*
 * Read-only performance summaries, MIDI title editing and local piano preview.
 * Yamaha timing and container rules follow APS MIDI Prep Tool.
 * Copyright 2026 Alex's Piano Service LLC. Apache License, Version 2.0.
 */
(function (root, factory) {
	'use strict';
	var api = factory(root);
	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	} else {
		root.APS_EMC_Performance = api;
	}
}(typeof self !== 'undefined' ? self : globalThis, function (root) {
	'use strict';

	var MAX_BYTES = 64 * 1024 * 1024;
	var MAX_OPERATIONS = 250000;
	var MAX_SYSEX = 2 * 1024 * 1024;

	function check(condition, message) {
		if (!condition) {
			throw new Error(message || 'The song contains an invalid or incomplete event.');
		}
	}

	function binary(input) {
		var bytes = input instanceof ArrayBuffer ? new Uint8Array(input) : input;
		check(bytes instanceof Uint8Array && bytes.length <= MAX_BYTES, 'Expected up to 64 MiB of binary song data.');
		return bytes;
	}

	function view(bytes) {
		return new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
	}

	function matches(bytes, offset, text) {
		for (var i = 0; i < text.length; ++i) {
			if (bytes[offset + i] !== text.charCodeAt(i)) {
				return false;
			}
		}
		return true;
	}

	// Keep the same byte-for-character Latin-1 convention as the server.
	function titleText(bytes, start, length) {
		var title = '';
		for (var i = start; i < start + Math.min(length, 256) && bytes[i]; ++i) {
			title += String.fromCharCode(bytes[i]);
		}
		return title;
	}

	function Reader(bytes, start, end) {
		this.bytes = bytes;
		this.pos = start;
		this.end = end;
	}

	Reader.prototype.take = function (size) {
		var start = this.pos;
		this.pos += size;
		check(this.pos <= this.end);
		return start;
	};

	Reader.prototype.byte = function () {
		return this.bytes[this.take(1)];
	};

	Reader.prototype.vlq = function () {
		var value = 0;
		for (var i = 0; i < 4; ++i) {
			var byte = this.byte();
			value = value * 128 + (byte & 127);
			if (byte < 128) {
				return value;
			}
		}
		throw new Error('The MIDI variable-length quantity is too long.');
	};

	Reader.prototype.pair = function () {
		return (this.byte() & 127) | ((this.byte() & 127) << 7);
	};

	function songData(format, division, mpqn, title) {
		return { format: format, division: division, mpqn: mpqn, title: title,
			events: [], operations: 0, end: 0, channelMask: 0 };
	}

	function event(song, tick, status, key, value, port) {
		if (song) {
			song.events.push({ tick: tick, status: status, key: key, value: value, port: port || 0 });
		}
	}

	function channelMessage(reader, song, tick, status, port) {
		check(status >= 0x80 && status < 0xF0);
		var kind = status & 0xF0;
		var key = reader.byte();
		var value = kind === 0xC0 || kind === 0xD0 ? 0 : reader.byte();
		check(key < 128 && value < 128);
		if (song) {
			song.channelMask |= 1 << (status & 15);
			if (kind === 0x80 || kind === 0x90 || kind === 0xB0) {
				event(song, tick, status, key, value, port);
			}
		}
	}

	// Recognize GM, GM2, GS and XG resets across packets. Never play SysEx.
	function systemReset(data) {
		return (data.length === 5 && data[0] === 0x7E && data[2] === 9 && (data[3] === 1 || data[3] === 3))
			|| (data.length === 10 && data[0] === 0x41 && data[1] < 32 && matches(data, 2, '\x42\x12\x40\x00\x7F\x00\x41\xF7'))
			|| (data.length === 8 && data[0] === 0x43 && (data[1] & 0xF0) === 0x10 && matches(data, 2, '\x4C\x00\x00\x7E\x00\xF7'));
	}

	function midiLayout(bytes) {
		check(bytes.length >= 14 && matches(bytes, 0, 'MThd'), 'Expected a Standard MIDI file.');
		var data = view(bytes);
		var offset = 8 + data.getUint32(4);
		var format = data.getUint16(8);
		var count = data.getUint16(10);
		var division = data.getUint16(12);
		check(offset >= 14 && offset <= bytes.length && format <= 1 && count && count <= 256
			&& (format || count === 1) && division && division < 0x8000, 'Unsupported MIDI header or timing.');
		var tracks = [];
		for (var chunks = 0; offset < bytes.length; ++chunks) {
			check(chunks < 512);
			var trailing = tracks.length === count;
			var track = matches(bytes, offset, 'MTrk');
			check(!trailing || !track, 'The MIDI file contains an undeclared track.');
			// Opaque application data can follow the declared tracks. Continue
			// past complete ancillary chunks to detect any extra track boundary.
			if (trailing && offset + 8 > bytes.length) {
				break;
			}
			check(offset + 8 <= bytes.length);
			var end = offset + 8 + data.getUint32(offset + 4);
			if (trailing && end > bytes.length) {
				break;
			}
			check(end <= bytes.length);
			if (track) {
				tracks.push({ start: offset + 8, end: end });
			}
			offset = end;
		}
		check(tracks.length === count, 'The MIDI track count is incorrect.');
		return { division: division, tracks: tracks };
	}

	// For title-only access, stop on the first track name without allocating a score.
	function midiTrack(bytes, track, song) {
		var reader = new Reader(bytes, track.start, track.end);
		var tick = 0;
		var running = 0;
		var port = 0;
		var sysex = null;
		var sysexSize = 0;
		var operations = song ? song.operations : 0;
		while (reader.pos < reader.end) {
			tick += reader.vlq();
			check(++operations <= MAX_OPERATIONS && tick <= 100000000, 'MIDI preview limits exceeded.');
			var status = bytes[reader.pos] >= 128 ? reader.byte() : running;
			running = status < 0xF0 ? status : 0;
			if (status === 0xFF) {
				var type = reader.byte();
				var lengthOffset = reader.pos;
				var size = reader.vlq();
				var payload = reader.take(size);
				if (type === 0x2F) {
					check(size === 0 && !sysex);
					if (song) {
						song.end = Math.max(song.end, tick);
						song.operations = operations;
					}
					return null;
				}
				if (type === 3 && (!song || !song.title)) {
					var title = titleText(bytes, payload, size);
					if (!song) {
						return { title: title, start: lengthOffset, end: reader.pos };
					}
					song.title = title;
				} else if (type === 0x51) {
					check(size === 3);
					var mpqn = bytes[payload] * 65536 + bytes[payload + 1] * 256 + bytes[payload + 2];
					check(mpqn > 0);
					event(song, tick, 0x51, 0, mpqn);
				} else if (type === 0x21) {
					check(size === 1);
					port = bytes[payload];
				}
			} else if (status === 0xF0 || status === 0xF7) {
				if (status === 0xF0) {
					check(!sysex);
					sysex = [];
					sysexSize = 1;
				}
				var length = reader.vlq();
				sysexSize += length;
				check(sysex && sysexSize <= MAX_SYSEX);
				var offset = reader.take(length);
				for (var i = offset; i < reader.pos && sysex.length < 11; ++i) {
					sysex.push(bytes[i]);
				}
				if (length && bytes[reader.pos - 1] === 0xF7) {
					if (systemReset(sysex)) {
						event(song, tick, 0xF0, 0, 0, port);
					}
					sysex = null;
				}
			} else {
				check(!sysex);
				channelMessage(reader, song, tick, status, port);
			}
		}
		throw new Error('A MIDI track is missing its end marker.');
	}

	function midiTitle(input) {
		var bytes = binary(input);
		var name = midiTrack(bytes, midiLayout(bytes).tracks[0]);
		return name ? name.title : '';
	}

	function setMidiTitle(input, title) {
		check(typeof title === 'string' && title.length <= 256 && !/[^\x20-\x7e\xa0-\xff]/.test(title),
			'Use up to 256 printable Latin-1 characters for the MIDI title.');
		var bytes = binary(input);
		var track = midiLayout(bytes).tracks[0];
		var name = midiTrack(bytes, track);
		// Preserve the original delta. With no FF03, insert a new tick-zero event.
		var start = name ? name.start : track.start;
		var end = name ? name.end : track.start;
		var prefix = name ? [] : [0, 0xFF, 3];
		if (title.length > 127) {
			prefix.push(128 | (title.length >> 7));
		}
		prefix.push(title.length & 127);
		var delta = prefix.length + title.length - (end - start);
		check(bytes.length + delta <= MAX_BYTES);
		var output = new Uint8Array(bytes.length + delta);
		output.set(bytes.subarray(0, start));
		output.set(prefix, start);
		for (var i = 0; i < title.length; ++i) {
			output[start + prefix.length + i] = title.charCodeAt(i);
		}
		output.set(bytes.subarray(end), end + delta);
		view(output).setUint32(track.start - 4, track.end - track.start + delta);
		return output;
	}

	function readMidi(bytes) {
		var layout = midiLayout(bytes);
		var song = songData('MIDI', layout.division, 500000, '');
		layout.tracks.forEach(function (track) {
			midiTrack(bytes, track, song);
		});
		// Stable sort retains source track and event order for simultaneous messages.
		song.events.sort(function (a, b) { return a.tick - b.tick; });
		return song;
	}

	function eseqFormat(bytes, filename) {
		check(bytes[0] === 0xFE && matches(bytes, 7, 'COM-ESEQ') && bytes.length > 0x57
			&& !/\.evt$/i.test(filename), 'Expected a Yamaha E-SEQ song.');
		if (matches(bytes, 15, 'Q11V1.00')) {
			check(bytes.length >= 0x77);
			return 'Q11';
		}
		if (matches(bytes, 0x57, '\xF1\x00') && (
			(matches(bytes, 0, '\xFE\x00\x00\xFF\xFF\x00\x00') && matches(bytes, 0x17, '\x80\x00\x21\x00\x30\x00\x00\x00'))
			|| (/\.mda$/i.test(filename) && bytes[0x59] === 0xF9))) {
			return 'MDA';
		}
		check(bytes.length >= 0x77);
		return 'FIL';
	}

	function eseqTitle(input, filename) {
		var bytes = binary(input);
		return eseqFormat(bytes, filename) === 'MDA' ? '' : titleText(bytes, 0x57, 32).replace(/ +$/, '');
	}

	function eseqReader(bytes, format) {
		var data = view(bytes);
		var count = data.getUint32(0x1F, true);
		var used = data.getUint32(3, true);
		var start = format === 'Q11' ? 0x200 : (format === 'MDA' ? 0x57 : 0x77);
		var end = bytes.length;
		// Factory FIL block estimates and the detailed-pedal placeholder are
		// not exact stream bounds. A validated F2 terminates those performances.
		var blocks = format === 'FIL' && bytes[0x19] === 0x40 && data.getUint32(0x1B, true) === 0x50
			&& count && count % 2048 === 0 && (used === start + count - 256 || used === start + count - 512
				|| (used === 0xFFFF && count >= 65536));
		var placeholder = format === 'FIL' && count === 0x50 && used === 0xFFFF
			&& matches(bytes, 0x17, '\x80\x00\x40\x00\x50\x00\x00\x00') && matches(bytes, 0x43, '\x00\x77\x01\x00');
		var total = format === 'Q11' && matches(bytes, 0x17, '\x80\x00\x00\x00\xD9\x01\x00\x00')
			&& count > start && count % 2048 === 0 && used === Math.min(count, 0xFFFF);
		if (format === 'MDA' || total || (format === 'Q11' && count === used && used > start)) {
			end = count || bytes.length;
		} else if (!blocks && !placeholder) {
			end = count ? start + count : (used > start && used <= bytes.length ? used : bytes.length);
		}
		check(start < end && end <= bytes.length, 'The E-SEQ stream is incomplete.');
		var reader = new Reader(bytes, start, end);
		reader.checkPadding = blocks || placeholder || total;
		reader.allowSlack = blocks && end % 1024 === 0;
		return reader;
	}

	function readEseq(bytes, filename) {
		var format = eseqFormat(bytes, filename);
		var reader = eseqReader(bytes, format);
		var tempo = bytes[format === 'FIL' ? 0x33 : 0x24];
		var base = Math.floor(60000000 / (tempo ? tempo + 29 : 117));
		var song = songData(format, 384, base, eseqTitle(bytes, filename));
		var tick = 0;
		function delay(status) {
			tick += status === 0xF3 ? reader.byte() : reader.pair();
			check(tick <= 100000000, 'E-SEQ preview duration limit exceeded.');
		}
		while (reader.pos < reader.end) {
			check(++song.operations <= MAX_OPERATIONS, 'E-SEQ preview event limit exceeded.');
			var status = reader.byte();
			if (status < 128 || status === 0xF6) {
				continue;
			}
			if (status === 0xF2) {
				if (reader.checkPadding && !(reader.allowSlack && reader.end - reader.pos < 1024)) {
					while (reader.pos < reader.end) {
						var padding = reader.byte();
						check(padding === 0 || padding === 0xF6, 'Unexpected data follows a factory E-SEQ song.');
					}
				}
				song.end = tick;
				return song;
			}
			if (status === 0xF1) {
				check(reader.byte() < 128);
			} else if (status === 0xF3 || status === 0xF4) {
				delay(status);
			} else if (status === 0xFB) {
				event(song, tick, 0x51, 0, Math.floor(base * 1000 / Math.max(1, reader.pair())));
			} else if (status === 0xFF || status === 0xF9) {
				reader.take(status === 0xFF ? 1 : 2);
			} else if (status === 0xF0) {
				var start = reader.pos - 1;
				var data = [];
				do {
					check(reader.pos - start < MAX_SYSEX);
					var byte = reader.byte();
					if (byte === 0xF3 || byte === 0xF4) {
						delay(byte);
					} else {
						check(byte < 128 || byte === 0xF7);
						if (data.length < 11) {
							data.push(byte);
						}
					}
				} while (byte !== 0xF7);
				if (systemReset(data)) {
					event(song, tick, 0xF0);
				}
			} else {
				channelMessage(reader, song, tick, status, 0);
			}
		}
		throw new Error('The E-SEQ song is missing its F2 end marker.');
	}

	function channels(mask) {
		var list = [];
		for (var channel = 0; channel < 16; ++channel) {
			if (mask & (1 << channel)) {
				list.push(channel + 1);
			}
		}
		return list;
	}

	// Resolve releases before scheduling so a seek can resume sustained notes.
	// Repeated notes pair FIFO. Each release can move from sostenuto to damper
	// once, without rescanning the held notes on every controller sample.
	function Part() {
		this.pressed = [];
		this.damper = [];
		this.sostenuto = [];
		this.capture = null;
		this.sustain = false;
		this.soft = false;
		this.volume = 100;
		this.expression = 127;
	}

	Part.prototype.release = function (note, time) {
		if (this.capture !== null && note.id < this.capture) {
			this.sostenuto.push(note);
		} else if (this.sustain) {
			this.damper.push(note);
		} else {
			note.end = time;
		}
	};

	Part.prototype.lift = function (pedal, time) {
		if (pedal !== 66) {
			this.sustain = false;
			this.damper.forEach(function (note) { note.end = time; });
			this.damper = [];
		}
		if (pedal !== 64) {
			this.capture = null;
			this.sostenuto.forEach(function (note) { this.release(note, time); }, this);
			this.sostenuto = [];
		}
	};

	Part.prototype.message = function (message, time, score) {
		var kind = message.status & 0xF0;
		var key = message.key;
		var value = message.value;
		var queue = this.pressed[key];
		if (kind === 0x90 && value > 0) {
			var level = value / 127 * (this.volume / 127) * (this.expression / 127) * (this.soft ? 0.66 : 1);
			var note = { id: score.length, key: key, channel: message.status & 15, velocity: value,
				level: level, start: time, end: Infinity };
			score.push(note);
			if (!queue) {
				queue = this.pressed[key] = { notes: [], first: 0 };
			}
			queue.notes.push(note);
		} else if (kind === 0x80 || kind === 0x90) {
			if (queue) {
				this.release(queue.notes[queue.first++], time);
				if (queue.first === queue.notes.length) {
					this.pressed[key] = null;
				}
			}
		} else if (key === 7) {
			this.volume = value;
		} else if (key === 11) {
			this.expression = value;
		} else if (key === 67) {
			this.soft = value >= 64;
		} else if (key === 64 || key === 66) {
			if (value < 64) {
				this.lift(key, time);
			} else if (key === 64) {
				this.sustain = true;
			} else if (this.capture === null) {
				this.capture = score.length;
			}
		} else if (key === 121) {
			this.expression = 127;
			this.soft = false;
			this.lift(0, time);
		} else if (key === 120 || key >= 123) {
			// All Sound Off silences the current voices but preserves the
			// damper setting for future notes. All Notes Off respects the pedal.
			var sustain = this.sustain;
			if (key === 120) {
				this.lift(0, time);
			}
			this.pressed.forEach(function (active) {
				while (active && active.first < active.notes.length) {
					this.release(active.notes[active.first++], time);
				}
			}, this);
			this.pressed = [];
			this.sustain = sustain;
		}
	};

	function analyze(input, filename, includeScore) {
		var bytes = binary(input);
		var song = matches(bytes, 0, 'MThd') ? readMidi(bytes) : readEseq(bytes, filename);
		var score = includeScore === false ? null : [];
		var result = {
			format: song.format, title: song.title, notes: 0, firstNote: 0, minVelocity: 0, maxVelocity: 0,
			allChannels: channels(song.channelMask), cc64: 0, cc66: 0, cc67: 0, mutes: 0, tempos: 0
		};
		var parts = [];
		var mask = 0;
		var mpqn = song.mpqn;
		var initial = mpqn;
		var time = 0;
		var tick = 0;
		function advance(next) {
			time += (next - tick) * mpqn / song.division / 1000000;
			tick = next;
		}
		song.events.forEach(function (message) {
			advance(message.tick);
			var kind = message.status & 0xF0;
			var channel = message.status & 15;
			var key = message.key;
			var value = message.value;
			if (message.status === 0x51) {
				mpqn = value;
				if (!tick) {
					initial = mpqn;
				} else {
					++result.tempos;
				}
				return;
			}
			if (kind === 0x90 && value > 0) {
				if (!result.notes) {
					result.firstNote = time;
				}
				mask |= 1 << channel;
				++result.notes;
				result.minVelocity = Math.min(result.minVelocity || 127, value);
				result.maxVelocity = Math.max(result.maxVelocity, value);
			} else if (kind === 0xB0) {
				if (key === 64 || key === 66 || key === 67) {
					++result['cc' + key];
				} else if (key === 7 && value === 0) {
					++result.mutes;
				}
			}
			if (!score) {
				return;
			}
			var first = message.port * 16;
			if (kind === 0xF0) {
				for (var i = first; i < first + 16; ++i) {
					if (parts[i]) {
						parts[i].message({ status: 0xB0, key: 120 }, time, score);
						parts[i] = null;
					}
				}
				return;
			}
			var part = first + channel;
			parts[part] = parts[part] || new Part();
			parts[part].message(message, time, score);
		});
		advance(song.end);
		result.duration = time;
		result.tempo = Math.round(6000000000 / initial) / 100;
		result.channels = channels(mask);
		result.pedals = result.cc64 + result.cc66 + result.cc67;
		if (score) {
			score.forEach(function (note) {
				note.end = Math.min(note.end, time);
			});
			Object.defineProperty(result, 'score', { value: score });
		}
		return result;
	}

	// Compare in event order and measure timing from the first attack, so the
	// Disklavier preparation delay does not swamp smaller timing differences.
	function compare(original, converted) {
		var largest = 0;
		for (var index = 0; index < Math.max(original.notes, converted.notes); index += 1) {
			var left = original.score[index];
			var right = converted.score[index];
			if (!left || !right || left.key !== right.key || left.channel !== right.channel || left.velocity !== right.velocity) {
				return { firstDifference: index + 1 };
			}
			var drift = (right.start - converted.firstNote) - (left.start - original.firstNote);
			largest = Math.max(largest, Math.abs(drift));
		}
		return { maxShiftMs: Math.round(largest * 1000) };
	}

	// One sustained string tone plus a brighter, slightly detuned hammer attack.
	// Only schedule a short window. Pending Web Audio nodes stay bounded even for
	// densely stacked chords or held pedals in a malformed file.
	function piano(context, end) {
		var output = context.createDynamicsCompressor();
		var master = context.createGain();
		// Soften the cut when a key is still held at the end of the file.
		master.gain.setValueAtTime(1, Math.max(context.currentTime, end - 0.015));
		master.gain.linearRampToValueAtTime(0, end);
		output.connect(master);
		master.connect(context.destination);
		var body = context.createPeriodicWave(new Float32Array(7), new Float32Array([0, 1, 0.42, 0.11, 0.09, 0.04, 0.02]));
		var attack = context.createPeriodicWave(new Float32Array(9), new Float32Array([0, 0.17, 0.38, 0.65, 0.46, 0.35, 0.22, 0.17, 0.1]));
		var voices = 0;

		function tone(wave, frequency, start, release, level, decay, tail) {
			var oscillator = context.createOscillator();
			var envelope = context.createGain();
			oscillator.frequency.value = frequency;
			oscillator.setPeriodicWave(wave);
			envelope.gain.setValueAtTime(0, start);
			envelope.gain.linearRampToValueAtTime(level, start + 0.004);
			envelope.gain.exponentialRampToValueAtTime(Math.max(0.000001, level * Math.exp((start - release) / decay)), release);
			envelope.gain.exponentialRampToValueAtTime(0.000001, release + tail);
			oscillator.connect(envelope);
			envelope.connect(output);
			++voices;
			oscillator.onended = function () { --voices; };
			oscillator.start(start);
			oscillator.stop(release + tail);
		}

		return function (note, origin) {
			var start = Math.max(context.currentTime, origin + note.start);
			var age = start - origin - note.start;
			var decay = Math.max(0.45, 2.6 - note.key * 0.019);
			if (!note.level || age >= 6 * decay || origin + note.end < start || voices >= 96) {
				return;
			}
			var release = Math.max(start + 0.02, Math.min(origin + note.end, origin + note.start + 6 * decay));
			var frequency = 440 * Math.pow(2, (note.key - 69) / 12);
			var level = 0.18 * note.level * Math.exp(-age / decay);
			tone(body, frequency, start, release, level, decay, 0.18);
			if (age < 0.02 && voices < 96) {
				tone(attack, frequency * 1.0015, start, Math.min(release, start + 0.42), level * note.level * 0.7, 0.085, 0.08);
			}
		};
	}

	function play(analysis, startSeconds, onEnd) {
		var Context = root.AudioContext || root.webkitAudioContext;
		check(Context, 'This browser does not support Web Audio.');
		check(analysis && analysis.score && analysis.notes && analysis.duration > 0, 'There are no timed notes to preview.');
		check(analysis.duration <= 86400, 'The song is too long for audio preview.');
		var context = new Context();
		var start = Math.max(0, Math.min(analysis.duration, Number(startSeconds) || 0));
		var origin = context.currentTime + 0.025 - start;
		var next = 0;
		var timer;
		var stopped = false;
		var lastPosition;
		var strike;

		function position() {
			return stopped ? lastPosition : Math.min(analysis.duration, Math.max(start, context.currentTime - origin));
		}

		function stop() {
			if (!stopped) {
				lastPosition = position();
				stopped = true;
				clearInterval(timer);
				context.close();
			}
		}

		function finish(error) {
			if (!stopped) {
				stop();
				if (onEnd) {
					onEnd(error);
				}
			}
		}

		function schedule() {
			var now = position();
			while (next < analysis.score.length && analysis.score[next].start <= now + 0.16) {
				var note = analysis.score[next++];
				if (note.end >= now) {
					strike(note, origin);
				}
			}
		}

		function update() {
			if (position() >= analysis.duration) {
				finish();
				return;
			}
			try {
				schedule();
			} catch (error) {
				finish(error);
			}
		}

		try {
			if (context.state === 'suspended') {
				context.resume().catch(finish);
			}
			strike = piano(context, origin + analysis.duration);
			schedule();
			timer = setInterval(update, 40);
		} catch (error) {
			stop();
			throw error;
		}
		return { stop: stop, position: position };
	}

	return {
		analyze: analyze,
		compare: compare,
		midiTitle: midiTitle,
		eseqTitle: eseqTitle,
		setMidiTitle: setMidiTitle,
		play: play
	};
}));
