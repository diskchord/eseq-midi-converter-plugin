/* On-demand comparison and playback. Only the open row retains performance data. */
(function (root) {
	'use strict';

	var performance = root.APS_EMC_Performance;

	function element(tag, parent, value, className) {
		var node = document.createElement(tag);
		node.textContent = value || '';
		node.className = className || '';
		parent.appendChild(node);
		return node;
	}

	function button(parent, text) {
		var node = element('button', parent, text, 'aps-emc__item-button');
		node.type = 'button';
		return node;
	}

	function clock(seconds) {
		var ticks = Math.round(seconds * 100);
		return Math.floor(ticks / 6000) + ':' + String(Math.floor(ticks / 100) % 60).padStart(2, '0')
			+ '.' + String(ticks % 100).padStart(2, '0');
	}

	function Review(strings) {
		this.strings = strings;
		this.current = null;
	}

	Review.prototype.add = function (item, row) {
		var self = this;
		var container = element('div', row, '', 'aps-emc__review');
		var toggle = button(container, this.strings.preview);
		toggle.className = 'aps-emc__text-button';
		toggle.setAttribute('aria-expanded', 'false');
		var panel = element('div', container, '', 'aps-emc__panel');
		panel.hidden = true;
		item.review = { toggle: toggle, panel: panel };
		toggle.addEventListener('click', function () {
			if (self.current === item) {
				self.close();
			} else {
				self.open(item);
			}
		});
	};

	Review.prototype.ready = function (item) {
		if (item.file !== item.blob) {
			item.review.toggle.textContent = this.strings.compare;
			if (this.current === item) {
				this.open(item);
			}
		}
	};

	Review.prototype.close = function () {
		if (this.current) {
			var review = this.current.review;
			this.current = null;
			this.session = null;
			if (review.stop) {
				review.stop();
				review.stop = null;
			}
			review.panel.hidden = true;
			review.panel.textContent = '';
			review.toggle.setAttribute('aria-expanded', 'false');
		}
	};

	Review.prototype.open = function (item) {
		this.close();
		this.current = item;
		var self = this;
		var strings = this.strings;
		var panel = item.review.panel;
		var session = this.session = {};
		panel.hidden = false;
		panel.textContent = strings.loading;
		item.review.toggle.setAttribute('aria-expanded', 'true');
		function read(blob, name) {
			return blob.arrayBuffer().then(function (buffer) {
				if (self.session === session) {
					return performance.analyze(new Uint8Array(buffer), name);
				}
			}).catch(function () { return null; });
		}
		var pending = [read(item.file, item.file.name)];
		if (item.blob && item.blob !== item.file) {
			pending.push(read(item.blob, item.outputName));
		}
		Promise.all(pending).then(function (songs) {
			if (self.session !== session) {
				return;
			}
			panel.textContent = '';
			var sources = element('div', panel, '', 'aps-emc__sources');
			var controls = element('div', panel, '', 'aps-emc__transport');
			var play = button(controls, strings.play);
			var stop = button(controls, strings.stop);
			var seek = element('input', controls);
			seek.type = 'range';
			seek.min = 0;
			seek.step = '0.01';
			seek.setAttribute('aria-label', strings.seek);
			var counter = element('span', controls);
			var hint = element('p', panel, '', 'aps-emc__hint');
			hint.setAttribute('role', 'status');
			var player, timer, selected;
			function update(position) {
				seek.value = position;
				counter.textContent = clock(position) + ' / ' + clock(songs[selected].duration);
			}
			function pause() {
				window.clearInterval(timer);
				if (player) {
					player.stop();
					player = null;
				}
				play.textContent = strings.play;
			}
			item.review.stop = pause;
			function start() {
				pause();
				var song = songs[selected];
				var position = Number(seek.value);
				hint.textContent = strings.previewInfo;
				try {
					player = performance.play(song, position >= song.duration ? 0 : position, function (error) {
						pause();
						update(0);
						if (error) {
							hint.textContent = strings.audioFailed;
						}
					});
					play.textContent = strings.pause;
					timer = window.setInterval(function () { update(player.position()); }, 100);
				} catch (error) {
					hint.textContent = strings.audioFailed;
				}
			}
			play.onclick = function () { if (player) { pause(); } else { start(); } };
			stop.onclick = function () { pause(); update(0); };
			var resume = false;
			seek.oninput = function () {
				resume = resume || Boolean(player);
				pause();
				update(Number(seek.value));
			};
			seek.onchange = function () { if (resume) { resume = false; start(); } };

			var labels = [strings.original, strings.converted];
			var choices = songs.map(function (song, index) {
				var choice = button(sources, labels[index] + (song ? ' · ' + song.format : ''));
				choice.disabled = !song;
				choice.onclick = function () { select(index); };
				return choice;
			});
			function select(index) {
				var playing = Boolean(player);
				var time = selected === undefined ? 0 : Number(seek.value);
				pause();
				selected = index;
				choices.forEach(function (choice, i) { choice.setAttribute('aria-pressed', String(index === i)); });
				var song = songs[index];
				seek.max = song.duration;
				play.disabled = stop.disabled = seek.disabled = !song.notes || !song.duration || song.duration > 86400;
				update(time < song.duration ? time : 0);
				hint.textContent = songs.indexOf(null) < 0 ? strings.previewInfo : strings.previewFailed;
				if (playing && !play.disabled) {
					start();
				}
			}
			if (!songs.some(Boolean)) {
				panel.textContent = strings.previewFailed;
				return;
			}
			select(songs[1] ? 1 : 0);
			if (songs[0] && songs[1] && (songs[0].notes || songs[1].notes)) {
				var comparison = performance.compare(songs[0], songs[1]);
				element('p', panel, comparison.firstDifference
					? strings.notesChanged.replace('%d', comparison.firstDifference)
					: strings.notesMatch.replace('%d', comparison.maxShiftMs), 'aps-emc__result');
			}
			var table = element('table', panel, '', 'aps-emc__comparison');
			var heading = element('tr', element('thead', table));
			element('th', heading);
			songs.forEach(function (song, index) { element('th', heading, labels[index]).scope = 'col'; });
			var body = element('tbody', table);
			function metric(key, format) {
				var tr = element('tr', body);
				element('th', tr, strings[key]).scope = 'row';
				var values = songs.map(function (song) {
					return song ? String(format ? format(song) : song[key]) : '—';
				});
				values.forEach(function (value, i) {
					var td = element('td', tr, value);
					if (i && value !== values[0]) {
						td.className = 'is-changed';
					}
				});
			}
			metric('time', function (song) { return clock(song.duration); });
			metric('firstNote', function (song) { return song.notes ? clock(song.firstNote) : '—'; });
			metric('notes');
			metric('velocity', function (song) { return song.notes ? song.minVelocity + '–' + song.maxVelocity : '—'; });
			metric('channels', function (song) { return song.allChannels.join(', ') || '—'; });
			metric('tempo');
			metric('tempos');
			metric('pedals', function (song) { return [song.cc64, song.cc66, song.cc67].join(' / '); });
			metric('mutes');
		});
	};

	root.APS_EMC_Review = Review;
}(window));
