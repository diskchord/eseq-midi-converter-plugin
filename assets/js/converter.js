(function () {
	'use strict';

	var roots = document.querySelectorAll('.aps-emc[data-config]');
	if (!roots.length) {
		return;
	}

	function parseConfig(root) {
		try {
			return JSON.parse(root.getAttribute('data-config') || '{}');
		} catch (error) {
			return null;
		}
	}

	function formatBytes(bytes) {
		var units = ['B', 'KB', 'MB', 'GB'];
		var value = Math.max(0, Number(bytes) || 0);
		var unit = 0;
		while (value >= 1024 && unit < units.length - 1) {
			value /= 1024;
			unit += 1;
		}
		return (unit === 0 || value >= 10 ? value.toFixed(0) : value.toFixed(1)) + ' ' + units[unit];
	}

	function replaceNumberedPlaceholders(template, first, second) {
		return String(template || '')
			.replace(/%1\$d/g, String(first))
			.replace(/%2\$d/g, String(second));
	}

	function createElement(tag, className, text) {
		var element = document.createElement(tag);
		if (className) {
			element.className = className;
		}
		if (typeof text === 'string') {
			element.textContent = text;
		}
		return element;
	}

	var crcTable = null;

	function getCrcTable() {
		if (crcTable) {
			return crcTable;
		}
		crcTable = new Uint32Array(256);
		for (var index = 0; index < 256; index += 1) {
			var value = index;
			for (var bit = 0; bit < 8; bit += 1) {
				value = (value & 1) ? (0xEDB88320 ^ (value >>> 1)) : (value >>> 1);
			}
			crcTable[index] = value >>> 0;
		}
		return crcTable;
	}

	function crc32(bytes) {
		var table = getCrcTable();
		var crc = 0xFFFFFFFF;
		for (var index = 0; index < bytes.length; index += 1) {
			crc = table[(crc ^ bytes[index]) & 0xFF] ^ (crc >>> 8);
		}
		return (crc ^ 0xFFFFFFFF) >>> 0;
	}

	function utf8Bytes(value) {
		if (typeof TextEncoder !== 'undefined') {
			return new TextEncoder().encode(String(value));
		}
		var encoded = unescape(encodeURIComponent(String(value)));
		var output = new Uint8Array(encoded.length);
		for (var index = 0; index < encoded.length; index += 1) {
			output[index] = encoded.charCodeAt(index);
		}
		return output;
	}

	function zipDateTime(date) {
		var year = Math.max(1980, Math.min(2107, date.getFullYear()));
		return {
			date: ((year - 1980) << 9) | ((date.getMonth() + 1) << 5) | date.getDate(),
			time: (date.getHours() << 11) | (date.getMinutes() << 5) | Math.floor(date.getSeconds() / 2)
		};
	}

	function uniqueArchiveName(filename, used) {
		var safe = String(filename || 'converted-file').replace(/[\\/]/g, '_');
		var dot = safe.lastIndexOf('.');
		var stem = dot > 0 ? safe.slice(0, dot) : safe;
		var extension = dot > 0 ? safe.slice(dot) : '';
		var candidate = safe;
		var counter = 2;
		while (used[candidate.toLowerCase()]) {
			candidate = stem + ' (' + counter + ')' + extension;
			counter += 1;
		}
		used[candidate.toLowerCase()] = true;
		return candidate;
	}

	function Converter(root, config) {
		this.root = root;
		this.config = config;
		this.strings = config.strings || {};
		this.direction = config.direction;
		this.review = new window.APS_EMC_Review(this.strings);
		this.images = window.APS_EMC_DiskImages;
		this.performance = window.APS_EMC_Performance;
		this.disks = [];
		this.catalog = null;
		this.cooldown = 0;
		this.waitTimer = 0;
		this.concurrency = config.concurrency;
		this.items = [];
		this.sequence = 0;
		this.running = 0;
		this.started = false;
		this.cancelled = false;
		this.packaging = false;
		this.packagingTimer = 0;

		this.fileInput = root.querySelector('[data-file-input]');
		this.dropzone = root.querySelector('[data-dropzone]');
		this.dropTitle = root.querySelector('[data-drop-title]');
		this.chooseButton = root.querySelector('[data-choose]');
		this.formatOptions = root.querySelector('[data-format-options]');
		this.playbackOption = root.querySelector('[data-playback-option]');
		this.playbackFix = root.querySelector('[data-playback-fix]');
		this.headerOption = root.querySelector('[data-header-option]');
		this.preserveHeader = root.querySelector('[data-preserve-header]');
		this.disklavierConversionOptions = root.querySelector('[data-disklavier-conversion-options]');
		this.preserveTiming = root.querySelector('[data-preserve-timing]');
		this.preservePedals = root.querySelector('[data-preserve-pedals]');
		this.pianodirOptions = root.querySelector('[data-pianodir-options]');
		this.includePianodir = root.querySelector('[data-include-pianodir]');
		this.wait = root.querySelector('[data-wait]');
		this.exportFormat = root.querySelector('[data-export]');
		this.diskPanel = root.querySelector('[data-disks]');
		this.diskNumber = root.querySelector('[data-disk-number]');
		this.trackNumber = root.querySelector('[data-track-number]');
		this.previous = root.querySelector('[data-previous]');
		this.next = root.querySelector('[data-next]');
		this.diskTitle = root.querySelector('[data-disk-title]');
		this.disklavPackage = window.APS_EMC_DisklavPackage || null;
		this.notice = root.querySelector('[data-notice]');
		this.batch = root.querySelector('[data-batch]');
		this.files = root.querySelector('[data-files]');
		this.batchStatus = root.querySelector('[data-batch-status]');
		this.overallProgress = root.querySelector('[data-overall-progress]');
		this.convertButton = root.querySelector('[data-convert]');
		this.cancelButton = root.querySelector('[data-cancel]');
		this.downloadAllButton = root.querySelector('[data-download-all]');
		this.clearButton = root.querySelector('[data-clear]');
		this.directionButtons = Array.prototype.slice.call(root.querySelectorAll('[data-direction]'));

		this.bindEvents();
		this.syncDirection();
		this.updateUI();
	}

	Converter.prototype.bindEvents = function () {
		var self = this;

		this.diskNumber.addEventListener('change', function () {
			self.trackNumber.selectedIndex = 0;
			self.renderDisk();
		});
		this.trackNumber.addEventListener('change', function () { self.renderScreen(); });
		this.previous.addEventListener('click', function () {
			self.trackNumber.selectedIndex -= 1;
			self.renderScreen();
		});
		this.next.addEventListener('click', function () {
			self.trackNumber.selectedIndex += 1;
			self.renderScreen();
		});
		this.exportFormat.addEventListener('change', function () { self.updateUI(); });
		this.diskTitle.addEventListener('input', function () { self.updateUI(); });

		this.chooseButton.addEventListener('click', function () {
			self.fileInput.click();
		});

		this.fileInput.addEventListener('change', function () {
			self.addFiles(self.fileInput.files);
			self.fileInput.value = '';
		});

		['dragenter', 'dragover'].forEach(function (eventName) {
			self.dropzone.addEventListener(eventName, function (event) {
				event.preventDefault();
				event.stopPropagation();
				if (!self.packaging) {
					self.dropzone.classList.add('is-dragover');
				}
			});
		});

		['dragleave', 'drop'].forEach(function (eventName) {
			self.dropzone.addEventListener(eventName, function (event) {
				event.preventDefault();
				event.stopPropagation();
				self.dropzone.classList.remove('is-dragover');
			});
		});

		this.dropzone.addEventListener('drop', function (event) {
			if (!self.fileInput.disabled && event.dataTransfer && event.dataTransfer.files) {
				self.addFiles(event.dataTransfer.files);
			}
		});

		this.directionButtons.forEach(function (button) {
			button.addEventListener('click', function () {
				self.setDirection(button.getAttribute('data-direction'));
			});
		});

		this.convertButton.addEventListener('click', function () {
			self.startBatch();
		});

		this.cancelButton.addEventListener('click', function () {
			self.cancelBatch();
		});

		this.clearButton.addEventListener('click', function () {
			self.clearAll();
		});

		this.downloadAllButton.addEventListener('click', function () {
			self.downloadAll();
		});

		Array.prototype.forEach.call(this.formatOptions.querySelectorAll('input[type="radio"]'), function (input) {
			input.addEventListener('change', function () {
				self.syncPackageOptions();
				self.refreshAllItems();
				self.updateUI();
			});
		});

		if (this.includePianodir) {
			this.includePianodir.addEventListener('change', function () {
				self.syncPackageOptions();
				self.refreshAllItems();
				self.updateUI();
			});
		}

		this.files.addEventListener('click', function (event) {
			var button = event.target.closest('[data-item-action]');
			if (!button || !self.files.contains(button)) {
				return;
			}
			var item = self.findItem(button.getAttribute('data-item-id'));
			if (!item) {
				return;
			}
			if (self.packaging && button.getAttribute('data-item-action') !== 'download') {
				return;
			}
			switch (button.getAttribute('data-item-action')) {
				case 'download':
					self.downloadItem(item);
					break;
				case 'retry':
					self.retryItem(item);
					break;
				case 'remove':
					self.removeItem(item);
					break;
				case 'move-up':
					self.moveItem(item, -1);
					break;
				case 'move-down':
					self.moveItem(item, 1);
					break;
			}
		});

		window.addEventListener('pagehide', function () { self.review.close(); });
	};

	Converter.prototype.setDirection = function (direction) {
		if (direction === this.direction || ['eseq-to-midi', 'midi-to-eseq', 'rebuild'].indexOf(direction) === -1) {
			return;
		}
		if ((this.items.length || this.catalog) && !window.confirm(this.strings.directionConfirm)) {
			return;
		}
		this.clearAll();
		this.direction = direction;
		this.syncDirection();
	};

	Converter.prototype.syncDirection = function () {
		var toMidi = this.direction === 'eseq-to-midi';
		var repair = this.direction === 'rebuild';
		this.directionButtons.forEach(function (button) {
			var active = button.getAttribute('data-direction') === this.direction;
			button.classList.toggle('is-active', active);
			button.setAttribute('aria-pressed', active ? 'true' : 'false');
		}, this);
		this.fileInput.setAttribute('accept', repair ? '.fil' : (toMidi ? '.fil,.mda,.esq,.eseq' : '.mid,.midi'));
		this.chooseButton.textContent = repair ? this.strings.chooseFil : (toMidi ? this.strings.chooseEseq : this.strings.chooseMidi);
		this.dropTitle.textContent = repair ? this.strings.dropFil : (toMidi ? this.strings.dropEseq : this.strings.dropMidi);
		this.root.querySelector('[data-options]').hidden = repair;
		this.root.querySelector('[data-repair-help]').hidden = !repair;
		this.convertButton.textContent = repair ? this.strings.rebuild : this.strings.convert;
		this.formatOptions.hidden = toMidi || repair;
		this.playbackOption.hidden = !toMidi;
		this.headerOption.hidden = !toMidi;
		this.syncPackageOptions();
		this.updateUI();
	};

	Converter.prototype.syncPackageOptions = function () {
		var eligible = this.direction === 'midi-to-eseq' && this.getContainer() === 'fil';
		this.disklavierConversionOptions.hidden = !eligible;
		this.pianodirOptions.hidden = !eligible;
	};

	Converter.prototype.isDisklavPackageSelected = function () {
		return this.direction === 'rebuild' || (this.direction === 'midi-to-eseq'
			&& this.getContainer() === 'fil' && this.includePianodir.checked);
	};

	Converter.prototype.readCatalog = function (file) {
		var self = this;
		this.catalog = file;
		this.readingCatalog = true;
		file.slice(0, this.disklavPackage.PIANODIR_SIZE).arrayBuffer().then(function (buffer) {
			if (file !== self.catalog) {
				return;
			}
			var songs = self.items.map(function (item) { return { name: item.file.name, item: item }; });
			var recovered = self.disklavPackage.recoverCatalog(new Uint8Array(buffer), songs);
			self.items = recovered.songs.map(function (song) {
				var item = song.item;
				item.catalogTitle = recovered.titles.get(song);
				self.files.appendChild(item.row);
				return item;
			});
			if (!self.diskTitle.value) {
				self.diskTitle.value = recovered.diskTitle;
			}
			self.catalogInfo = replaceNumberedPlaceholders(self.strings.indexMatched, recovered.matched, songs.length);
			self.refreshAllItems();
		}).catch(function () {
			if (file === self.catalog) {
				self.catalogInfo = self.strings.indexFailed;
			}
		}).then(function () {
			if (file === self.catalog) {
				self.readingCatalog = false;
				self.updateUI();
			}
		});
	};

	Converter.prototype.addFiles = function (fileList) {
		if (this.fileInput.disabled) {
			return;
		}
		var incoming = Array.prototype.slice.call(fileList || []);
		var totalBytes = this.items.reduce(function (sum, item) {
			return sum + item.file.size;
		}, 0);
		var problems = [];
		var repair = this.direction === 'rebuild';
		if (repair) {
			// A corrupt index, including an empty one, is never treated as a song or uploaded.
			incoming = incoming.filter(function (file) {
				if (!/^pianodir\.fil$/i.test(file.name)) {
					return true;
				}
				if (this.catalog || this.items.some(function (item) { return item.state !== 'queued'; })) {
					problems.push(this.strings.invalidTypeFil);
				} else {
					this.catalog = file;
				}
				return false;
			}, this);
		}

		for (var index = 0; index < incoming.length; index += 1) {
			var file = incoming[index];
			if (this.items.length >= this.config.maxFiles) {
				problems.push(this.strings.tooMany);
				break;
			}
			if (!this.isAllowedExtension(file.name)) {
				problems.push(repair ? this.strings.invalidTypeFil : (this.direction === 'eseq-to-midi' ? this.strings.invalidTypeEseq : this.strings.invalidTypeMidi));
				continue;
			}
			if (file.size < 1 || file.size > this.config.maxFileBytes) {
				problems.push(file.name + ': ' + this.strings.fileTooLarge);
				continue;
			}
			if (totalBytes + file.size > this.config.maxTotalBytes) {
				problems.push(this.strings.batchTooLarge);
				break;
			}

			var item = {
				id: 'file-' + (++this.sequence),
				file: file,
				state: 'queued',
				conversionRequested: this.started && !this.cancelled,
				progress: 0,
				error: '',
				request: null,
				retries: 0,
				blob: null,
				outputName: this.predictedOutputName(file.name),
				outputContainer: '',
				lastAnnouncedState: '',
				row: null
			};
			item.row = this.renderItem(item);
			this.items.push(item);
			this.files.appendChild(item.row);
			totalBytes += file.size;
		}

		if (this.catalog && this.items.every(function (item) { return item.state === 'queued'; })) {
			if (this.items.length) {
				this.readCatalog(this.catalog);
			} else {
				problems.push(this.strings.indexOnly);
			}
		}
		if (problems.length) {
			this.showNotice(problems.filter(function (value, position, array) {
				return array.indexOf(value) === position;
			}).join(' '));
		} else {
			this.hideNotice();
		}

		this.refreshAllItems();
		this.updateUI();
		if (this.started && !this.cancelled) {
			this.pump();
		}
	};

	Converter.prototype.isAllowedExtension = function (filename) {
		if (this.direction === 'rebuild') {
			return /\.fil$/i.test(filename);
		}
		var match = String(filename || '').toLowerCase().match(/\.([^.]+)$/);
		if (!match) {
			return false;
		}
		return (this.direction === 'eseq-to-midi' ? ['fil', 'mda', 'esq', 'eseq'] : ['mid', 'midi']).indexOf(match[1]) !== -1;
	};

	Converter.prototype.predictedOutputName = function (filename) {
		var stem = String(filename || 'converted-song').replace(/\.[^.]*$/, '') || 'converted-song';
		if (this.direction === 'eseq-to-midi') {
			return stem + '.mid';
		}
		return stem + '.' + this.getContainer().toUpperCase();
	};

	Converter.prototype.getContainer = function () {
		var selected = this.root.querySelector('[data-format-options] input[type="radio"]:checked');
		return selected && selected.value === 'mda' ? 'mda' : 'fil';
	};

	Converter.prototype.renderItem = function (item) {
		var row = createElement('article', 'aps-emc__file');
		row.setAttribute('data-state', item.state);
		row.setAttribute('data-item-row', item.id);
		row.setAttribute('tabindex', '-1');

		var content = createElement('div', 'aps-emc__file-content');
		var heading = createElement('div', 'aps-emc__file-heading');
		var name = createElement('strong', 'aps-emc__filename', item.file.name);
		name.title = item.file.name;
		var badge = createElement('span', 'aps-emc__badge', this.direction === 'rebuild' ? 'FIL' : (this.direction === 'eseq-to-midi' ? 'E-SEQ → MIDI' : 'MIDI → E-SEQ'));
		heading.appendChild(name);
		heading.appendChild(badge);

		var meta = createElement('div', 'aps-emc__file-meta');
		meta.appendChild(createElement('span', '', formatBytes(item.file.size)));
		var status = createElement('span', 'aps-emc__status', this.strings.readyToConvert);
		status.setAttribute('data-item-status', '');
		meta.appendChild(status);

		var progress = createElement('progress', 'aps-emc__file-progress');
		progress.max = 100;
		progress.value = 0;
		progress.setAttribute('data-item-progress', '');
		progress.setAttribute('aria-label', item.file.name + ' progress');

		var error = createElement('p', 'aps-emc__file-error');
		error.setAttribute('data-item-error', '');
		error.hidden = true;
		var announcement = createElement('span', 'aps-emc__screen-reader');
		announcement.setAttribute('data-item-announcement', '');
		announcement.setAttribute('aria-live', 'polite');
		announcement.setAttribute('aria-atomic', 'true');

		content.appendChild(heading);
		content.appendChild(meta);
		content.appendChild(progress);
		content.appendChild(error);
		content.appendChild(announcement);

		var actions = createElement('div', 'aps-emc__file-actions');
		actions.setAttribute('data-item-actions', '');
		row.appendChild(content);
		row.appendChild(actions);
		this.review.add(item, row);

		this.refreshItem(item, row);
		return row;
	};

	Converter.prototype.refreshItem = function (item, suppliedRow) {
		var row = suppliedRow || item.row;
		if (!row) {
			return;
		}
		row.setAttribute('data-state', item.state);
		var status = row.querySelector('[data-item-status]');
		var progress = row.querySelector('[data-item-progress]');
		var error = row.querySelector('[data-item-error]');
		var actions = row.querySelector('[data-item-actions]');
		var announcement = row.querySelector('[data-item-announcement]');
		var repair = this.direction === 'rebuild';
		var statusText = item.conversionRequested ? this.strings.queued : (repair ? this.strings.readyToCheck : this.strings.readyToConvert);
		if (item.state === 'queued' && item.retries) {
			statusText = this.strings.retrying;
		}

		progress.classList.remove('is-indeterminate');
		progress.setAttribute('value', String(item.progress || 0));
		switch (item.state) {
			case 'uploading':
				statusText = this.strings.uploading + ' ' + Math.round(item.progress) + '%';
				break;
			case 'converting':
				statusText = repair ? this.strings.checking : this.strings.converting;
				progress.removeAttribute('value');
				progress.classList.add('is-indeterminate');
				break;
			case 'ready':
				statusText = this.strings.ready;
				progress.value = 100;
				break;
			case 'failed':
				statusText = repair ? this.strings.checkFailed : this.strings.failed;
				progress.value = 0;
				break;
			case 'cancelled':
				statusText = this.strings.cancelled;
				progress.value = 0;
				break;
		}
		status.textContent = statusText;
		error.textContent = item.error || '';
		error.hidden = !item.error;
		if (item.lastAnnouncedState !== item.state) {
			announcement.textContent = item.file.name + ': ' + statusText + (item.error ? '. ' + item.error : '');
			item.lastAnnouncedState = item.state;
		}

		while (actions.firstChild) {
			actions.removeChild(actions.firstChild);
		}
		if (item.state === 'ready') {
			actions.appendChild(this.itemButton(item, 'download', this.strings.download, 'aps-emc__item-button aps-emc__item-button--download'));
		}
		if (item.state === 'failed' || item.state === 'cancelled') {
			actions.appendChild(this.itemButton(item, 'retry', this.strings.retry, 'aps-emc__item-button'));
		}
		if (this.isDisklavPackageSelected() && (item.state === 'queued' || item.state === 'ready')) {
			var itemIndex = this.items.indexOf(item);
			var moveUp = this.itemButton(item, 'move-up', '↑', 'aps-emc__item-button aps-emc__item-button--order');
			var moveDown = this.itemButton(item, 'move-down', '↓', 'aps-emc__item-button aps-emc__item-button--order');
			moveUp.setAttribute('aria-label', this.strings.moveUp + ': ' + item.file.name);
			moveDown.setAttribute('aria-label', this.strings.moveDown + ': ' + item.file.name);
			moveUp.title = this.strings.moveUp;
			moveDown.title = this.strings.moveDown;
			moveUp.disabled = itemIndex <= 0;
			moveDown.disabled = itemIndex < 0 || itemIndex >= this.items.length - 1;
			actions.appendChild(moveUp);
			actions.appendChild(moveDown);
		}
		if (item.state !== 'uploading' && item.state !== 'converting') {
			actions.appendChild(this.itemButton(item, 'remove', this.strings.remove, 'aps-emc__item-button aps-emc__item-button--muted'));
		}
	};

	Converter.prototype.itemButton = function (item, action, label, className) {
		var button = createElement('button', className, label);
		button.type = 'button';
		button.setAttribute('data-item-action', action);
		button.setAttribute('data-item-id', item.id);
		button.setAttribute('aria-label', label + ': ' + item.file.name);
		return button;
	};

	Converter.prototype.refreshAllItems = function () {
		this.items.forEach(function (item) {
			this.refreshItem(item);
		}, this);
	};

	Converter.prototype.syncMoveButtons = function (locked) {
		this.items.forEach(function (item, index) {
			var moveUp = item.row && item.row.querySelector('[data-item-action="move-up"]');
			var moveDown = item.row && item.row.querySelector('[data-item-action="move-down"]');
			if (moveUp) {
				moveUp.disabled = Boolean(locked) || index === 0;
			}
			if (moveDown) {
				moveDown.disabled = Boolean(locked) || index === this.items.length - 1;
			}
		}, this);
	};

	Converter.prototype.moveItem = function (item, delta) {
		if (!this.isDisklavPackageSelected() || this.started || this.packaging || this.readingCatalog) {
			return;
		}
		var from = this.items.indexOf(item);
		var to = from + delta;
		if (from < 0 || to < 0 || to >= this.items.length) {
			return;
		}
		var focusedAction = document.activeElement && document.activeElement.getAttribute
			? document.activeElement.getAttribute('data-item-action')
			: '';
		this.items.splice(from, 1);
		this.items.splice(to, 0, item);
		this.items.forEach(function (candidate) {
			this.files.appendChild(candidate.row);
		}, this);
		this.syncMoveButtons(false);
		this.updateDisks();
		var announcement = item.row.querySelector('[data-item-announcement]');
		if (announcement) {
			announcement.textContent = item.file.name + ': ' + replaceNumberedPlaceholders(this.strings.movedPosition, to + 1, this.items.length);
		}
		var focusTarget = focusedAction ? item.row.querySelector('[data-item-action="' + focusedAction + '"]') : null;
		if (focusTarget && !focusTarget.disabled) {
			focusTarget.focus();
		} else if (focusedAction) {
			item.row.focus();
		}
	};

	Converter.prototype.startBatch = function () {
		var hasQueued = this.items.some(function (item) {
			return item.state === 'queued';
		});
		if (!hasQueued || this.readingCatalog) {
			this.showNotice(this.strings.noneSelected);
			return;
		}
		this.hideNotice();
		this.concurrency = this.config.concurrency;
		this.started = true;
		this.cancelled = false;
		this.items.forEach(function (item) {
			if (item.state === 'queued') {
				item.conversionRequested = true;
				item.lastAnnouncedState = '';
			}
		});
		this.refreshAllItems();
		this.updateUI();
		this.pump();
	};

	// A shared deadline holds the entire queue, including untouched files. Concurrent
	// 429s can extend it, but a shorter response never brings the next upload forward.
	Converter.prototype.defer = function (item, xhr) {
		var now = Date.now();
		var header = String(xhr.getResponseHeader('Retry-After') || '').trim();
		var delay = /^\d+$/.test(header) ? Number(header) * 1000 : Date.parse(header) - now;
		if (!Number.isFinite(delay) || delay <= 0) {
			delay = (xhr.status === 429 ? 10000 : 2000) * Math.pow(2, item.retries);
		}
		this.cooldown = Math.max(this.cooldown, now + Math.max(1000, delay) + Math.random() * 500);
		this.concurrency = 1;
		item.progress = 0;
		if (item.retries >= 6) {
			item.state = 'failed';
			item.error = this.strings.retryLimit;
		} else {
			item.retries += 1;
			item.state = 'queued';
		}
	};

	Converter.prototype.pump = function () {
		var self = this;
		window.clearTimeout(this.waitTimer);
		this.wait.hidden = true;
		if (!this.started || this.cancelled) {
			return;
		}
		while (this.running < this.concurrency) {
			var next = this.items.find(function (item) { return item.state === 'queued'; });
			if (!next) {
				if (!this.running) {
					this.started = false;
				}
				break;
			}
			var remaining = this.direction === 'rebuild' ? 0 : this.cooldown - Date.now();
			if (remaining > 0) {
				var seconds = Math.ceil(remaining / 1000);
				var time = Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
				this.wait.hidden = false;
				this.wait.textContent = this.strings.wait.replace('%s', time);
				this.waitTimer = window.setTimeout(function () { self.pump(); }, Math.min(remaining, 1000));
				return;
			}
			this.convertItem(next);
		}
		this.updateUI();
	};

	Converter.prototype.convertItem = function (item) {
		var self = this;
		var repair = this.direction === 'rebuild';
		var container = repair ? 'fil' : this.getContainer();
		var request = repair ? {} : new XMLHttpRequest();
		item.request = request;
		item.conversionRequested = true;
		item.state = repair ? 'converting' : 'uploading';
		item.progress = 0;
		item.error = '';
		item.outputContainer = this.direction === 'eseq-to-midi' ? 'mid' : container;
		this.running += 1;
		this.refreshItem(item);

		// Aborts can race with Blob reads or a manual retry. Only this attempt
		// may settle its slot, and only while it still owns the row.
		function finish(error) {
			if (item.request !== request) {
				return;
			}
			item.request = null;
			self.running -= 1;
			if (error) {
				item.state = 'failed';
				item.error = error;
			}
			self.refreshItem(item);
			self.updateUI();
			self.pump();
		}
		function accept(blob, name) {
			blob.arrayBuffer().then(function (buffer) {
				if (item.request !== request) {
					return;
				}
				var bytes = new Uint8Array(buffer);
				if (repair) {
					var format = self.performance.analyze(bytes, name, false).format;
					if (format !== 'FIL' && format !== 'Q11') {
						throw new Error();
					}
				}
				if (item.outputContainer === 'mid') {
					item.title = self.performance.midiTitle(bytes);
				} else {
					if (bytes[0] !== 0xFE || String.fromCharCode.apply(null, bytes.subarray(7, 15)) !== 'COM-ESEQ') {
						throw new Error();
					}
					if (item.outputContainer === 'fil') {
						item.header = bytes.slice(0, 0x77);
						var embedded = self.performance.eseqTitle(bytes, name);
						item.title = item.catalogTitle ? self.disklavPackage.readField(item.catalogTitle) : embedded;
					}
				}
				item.blob = blob;
				item.outputName = name;
				item.state = 'ready';
				item.progress = 100;
				self.addTitle(item);
				self.review.ready(item);
				finish();
			}).catch(function () { finish(repair ? self.strings.badFil : self.strings.genericError); });
		}
		if (repair) {
			accept(item.file, item.file.name);
			return;
		}

		var xhr = request;
		var form = new FormData();
		form.append('action', this.config.action);
		form.append('direction', this.direction);
		form.append('container', container);
		if (this.direction === 'eseq-to-midi') {
			form.append('playback_fix', this.playbackFix.checked ? '1' : '0');
			form.append('metadata_policy', this.preserveHeader.checked ? 'archival' : 'clean');
		} else {
			form.append('timing_policy', this.preserveTiming.checked ? 'preserve' : 'auto');
			form.append('pedal_policy', this.preservePedals.checked ? 'preserve' : 'auto');
		}
		form.append('source', item.file, item.file.name);
		xhr.open('POST', this.config.endpoint, true);
		xhr.responseType = 'blob';
		xhr.timeout = this.config.timeout;
		xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
		xhr.upload.addEventListener('progress', function (event) {
			if (event.lengthComputable && item.request === xhr) {
				item.progress = Math.min(100, (event.loaded / event.total) * 100);
				self.refreshItem(item);
			}
		});
		xhr.upload.addEventListener('load', function () {
			if (item.request === xhr) {
				item.state = 'converting';
				self.refreshItem(item);
			}
		});
		xhr.addEventListener('load', function () {
			if (item.request !== xhr) {
				return;
			}
			if (xhr.status === 429 || xhr.status === 503) {
				self.defer(item, xhr);
				finish();
				return;
			}
			var name = self.responseFilename(xhr);
			if (self.isSuccessfulResponse(xhr, name)) {
				accept(xhr.response, name);
			} else {
				self.readErrorResponse(xhr).then(finish, function () { finish(self.strings.genericError); });
			}
		});
		xhr.addEventListener('error', function () { finish(self.strings.networkError); });
		xhr.addEventListener('timeout', function () { finish(self.strings.timeoutError); });
		xhr.addEventListener('abort', function () { finish(self.strings.networkError); });
		xhr.send(form);
	};

	Converter.prototype.readErrorResponse = function (xhr) {
		var fallback = xhr.status === 413 ? this.strings.fileTooLarge : this.strings.genericError;
		if (!xhr.response || typeof xhr.response.text !== 'function') {
			return Promise.resolve(fallback);
		}
		return xhr.response.text().then(function (text) {
			try {
				var parsed = JSON.parse(text);
				if (parsed && parsed.data && parsed.data.message) {
					return parsed.data.message;
				}
			} catch (error) {
				// The web server may return an HTML error page; do not expose it.
			}
			return fallback;
		});
	};

	Converter.prototype.responseFilename = function (xhr) {
		var encoded = xhr.getResponseHeader('X-APS-EMC-Filename');
		if (!encoded) {
			return '';
		}
		try {
			return decodeURIComponent(encoded);
		} catch (error) {
			return '';
		}
	};

	Converter.prototype.isSuccessfulResponse = function (xhr, outputName) {
		if (xhr.status < 200 || xhr.status >= 300 || !xhr.response || !xhr.response.size) {
			return false;
		}
		if (xhr.getResponseHeader('X-APS-EMC-Success') !== '1' || !outputName) {
			return false;
		}
		var contentType = String(xhr.getResponseHeader('Content-Type') || '').split(';')[0].trim().toLowerCase();
		var expected = this.direction === 'eseq-to-midi' ? 'audio/midi' : 'application/octet-stream';
		return contentType === expected;
	};

	Converter.prototype.cancelBatch = function () {
		this.cancelled = true;
		this.started = false;
		window.clearTimeout(this.waitTimer);
		this.wait.hidden = true;
		this.items.forEach(function (item) {
			var request = item.request;
			if (item.state === 'queued' || request) {
				item.request = null;
				item.state = 'cancelled';
				item.error = '';
				this.refreshItem(item);
				if (request && request.abort) {
					request.abort();
				}
			}
		}, this);
		this.running = 0;
		this.updateUI();
	};

	Converter.prototype.retryItem = function (item) {
		if (item.state !== 'failed' && item.state !== 'cancelled') {
			return;
		}
		item.state = 'queued';
		item.conversionRequested = true;
		item.retries = 0;
		item.progress = 0;
		item.error = '';
		this.refreshItem(item);
		this.started = true;
		this.cancelled = false;
		this.hideNotice();
		this.updateUI();
		this.pump();
	};

	Converter.prototype.removeItem = function (item) {
		if (item.request) {
			return;
		}
		if (this.review.current === item) {
			this.review.close();
		}
		item.row.remove();
		this.items = this.items.filter(function (candidate) { return candidate !== item; });
		if (!this.items.length) {
			this.clearAll();
			return;
		}
		this.updateUI();
		this.pump();
	};

	Converter.prototype.clearAll = function () {
		this.cancelBatch();
		this.review.close();
		this.items = [];
		this.catalog = null;
		this.catalogInfo = '';
		this.readingCatalog = false;
		this.diskTitle.value = '';
		this.exportFormat.value = 'zip';
		this.files.textContent = '';
		this.diskNumber.textContent = this.trackNumber.textContent = '';
		this.hideNotice();
		this.updateUI();
	};

	Converter.prototype.addTitle = function (item) {
		var self = this;
		var label = createElement('label', 'aps-emc__song-title');
		item.row.insertBefore(label, item.review.toggle.parentNode);
		if (item.outputContainer === 'mda') {
			label.textContent = this.strings.noTitle;
			return;
		}
		var input = item.titleInput = document.createElement('input');
		input.type = 'text';
		input.autocomplete = 'off';
		input.maxLength = item.outputContainer === 'fil' ? 32 : 256;
		input.value = item.title;
		var initial = input.value;
		input.setAttribute('aria-label', this.strings.songTitle + ' · ' + item.file.name);
		label.appendChild(createElement('span', '', this.strings.songTitle));
		label.appendChild(input);
		var hint = createElement('small');
		label.appendChild(hint);
		function edited() {
			item.edit = input.value === initial ? undefined : input.value;
			input.setCustomValidity(item.edit && /[^\x20-\x7e\xa0-\xff]/.test(item.edit) ? self.strings.titleError : '');
			input.setAttribute('aria-invalid', String(!input.validity.valid));
			hint.textContent = input.validationMessage || (item.catalogTitle && item.edit === undefined ? self.strings.catalogTitle : '');
			hint.hidden = !hint.textContent;
			self.updateUI();
		}
		input.addEventListener('input', edited);
		edited();
	};

	Converter.prototype.editedBlob = function (item) {
		if (item.edit === undefined) {
			return Promise.resolve(item.blob);
		}
		var title = item.edit;
		if (item.outputContainer === 'fil') {
			var field = this.disklavPackage.titleBytes(title);
			return Promise.resolve(new Blob([item.blob.slice(0, 0x57), field, item.blob.slice(0x77)], { type: item.blob.type }));
		}
		var performance = this.performance;
		return item.blob.arrayBuffer().then(function (buffer) {
			return new Blob([performance.setMidiTitle(new Uint8Array(buffer), title)], { type: 'audio/midi' });
		});
	};

	function saveBlob(blob, name) {
		var url = URL.createObjectURL(blob);
		var anchor = document.createElement('a');
		anchor.href = url;
		anchor.download = name;
		anchor.style.display = 'none';
		document.body.appendChild(anchor);
		anchor.click();
		anchor.remove();
		window.setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
	}

	Converter.prototype.downloadItem = function (item) {
		var self = this;
		if (item.titleInput && !item.titleInput.reportValidity()) {
			return;
		}
		this.editedBlob(item).then(function (blob) {
			saveBlob(blob, item.outputName);
		}).catch(function () { self.showNotice(self.strings.genericError); });
	};

	// Preview and export share the same prepared headers and catalog bytes.
	Converter.prototype.updateDisks = function () {
		var self = this;
		var info = this.root.querySelector('[data-disk-info]');
		var content = this.root.querySelector('[data-disk-content]');
		var completed = this.items.filter(function (item) { return item.state === 'ready'; });
		this.disks = [];
		this.diskPanel.hidden = !this.isDisklavPackageSelected() || !completed.length || this.started
			|| this.items.some(function (item) { return item.state === 'queued'; });
		this.exportFormat.hidden = this.diskPanel.hidden;
		if (this.diskPanel.hidden) {
			return;
		}
		content.hidden = true;
		info.textContent = '';
		try {
			this.disks = this.images.plan(completed).map(function (items) {
				var originals = items.map(function (item) {
					return { name: item.outputName, bytes: item.header, title: item.edit, catalogTitle: item.catalogTitle };
				});
				var disk = self.disklavPackage.buildPackage(originals, { diskTitle: self.diskTitle.value });
				disk.items = items;
				return disk;
			});
		} catch (error) {
			info.textContent = error.code === 'tooLarge' ? error.song.outputName + ' · ' + this.strings.oversize : this.strings.disklavPackageError;
			this.exportFormat.hidden = true;
			return;
		}
		var renamed = this.disks.some(function (disk) {
			return disk.songs.some(function (song) { return song.renamed; });
		});
		if (renamed && this.direction === 'rebuild') {
			info.textContent = this.strings.renamed;
		}
		var indexAllowed = !renamed && this.direction === 'rebuild' && this.disks.length === 1;
		this.exportFormat.querySelector('[value="index"]').hidden = !indexAllowed;
		if (!indexAllowed && this.exportFormat.value === 'index') {
			this.exportFormat.value = 'zip';
		}
		content.hidden = false;
		var current = this.diskNumber.selectedIndex;
		this.diskNumber.textContent = '';
		this.disks.forEach(function (disk, index) {
			self.diskNumber.add(new Option(replaceNumberedPlaceholders(self.strings.disk, index + 1, self.disks.length), String(index)));
		});
		this.diskNumber.selectedIndex = Math.max(0, Math.min(current, this.disks.length - 1));
		this.renderDisk();
	};

	Converter.prototype.renderDisk = function () {
		var disk = this.disks[this.diskNumber.selectedIndex];
		var used = this.images.used(disk.items);
		this.root.querySelector('[data-disk-usage]').textContent = replaceNumberedPlaceholders(
			this.strings.diskUsage, used / 1024, this.images.capacity / 1024
		);
		var current = this.trackNumber.selectedIndex;
		this.trackNumber.textContent = '';
		disk.songs.forEach(function (song, index) {
			var title = this.disklavPackage.readField(song.record.subarray(0x30)) || this.strings.untitled;
			this.trackNumber.add(new Option(String(index + 1).padStart(2, '0') + '  ' + title, String(index)));
		}, this);
		this.trackNumber.selectedIndex = Math.max(0, Math.min(current, disk.songs.length - 1));
		this.renderScreen();
	};

	Converter.prototype.renderScreen = function () {
		var disk = this.disks[this.diskNumber.selectedIndex];
		var track = this.trackNumber.selectedIndex;
		this.root.querySelector('[data-screen-label]').textContent =
			this.disklavPackage.readField(disk.pianodir.subarray(0x12D0, 0x1310)) || this.diskNumber.selectedOptions[0].text;
		this.root.querySelector('[data-screen-song]').textContent = this.trackNumber.selectedOptions[0].textContent;
		this.root.querySelector('[data-screen-name]').textContent = disk.songs[track].name;
		this.previous.disabled = track === 0;
		this.next.disabled = track === disk.songs.length - 1;
	};

	Converter.prototype.downloadAll = async function () {
		var self = this;
		var completed = this.items.filter(function (item) { return item.state === 'ready' && item.blob; });
		if (!completed.length || this.downloadAllButton.disabled || this.downloadAllButton.hidden || this.packaging) {
			return;
		}
		if (completed.some(function (item) { return item.titleInput && !item.titleInput.reportValidity(); })) {
			return;
		}
		var packageSelected = this.isDisklavPackageSelected();
		if (packageSelected && completed.length !== this.items.length && !window.confirm(this.strings.partialDisklavConfirm)) {
			return;
		}
		this.hideNotice();
		this.packaging = true;
		this.downloadAllButton.setAttribute('aria-busy', 'true');
		this.downloadAllButton.setAttribute(
			'aria-label',
			this.downloadAllButton.textContent + ' · ' + (packageSelected ? this.strings.preparingDisklavSet : this.strings.preparingZip)
		);
		this.packagingTimer = window.setTimeout(function () {
			self.downloadAllButton.classList.add('is-packaging');
		}, 180);
		this.updateUI();
		try {
			if (packageSelected) {
				await this.downloadDisks(this.disks, this.exportFormat.value);
			} else {
				var entries = [];
				for (var item of completed) {
					entries.push({ name: item.outputName, blob: await this.editedBlob(item) });
				}
				saveBlob(await this.buildZipEntries(entries), this.config.archiveName);
			}
		} catch (error) {
			this.showNotice(packageSelected ? this.strings.disklavPackageError : this.strings.zipError);
		} finally {
			this.packaging = false;
			window.clearTimeout(this.packagingTimer);
			this.downloadAllButton.classList.remove('is-packaging');
			this.downloadAllButton.removeAttribute('aria-busy');
			this.downloadAllButton.removeAttribute('aria-label');
			this.updateUI();
		}
	};

	Converter.prototype.downloadDisks = async function (disks, format) {
		if (!disks.length) {
			throw new Error('No disks prepared.');
		}
		if (format === 'index') {
			saveBlob(new Blob([disks[0].pianodir]), 'PIANODIR.FIL');
			return;
		}
		var entries = [];
		for (var index = 0; index < disks.length; index += 1) {
			var disk = disks[index];
			var number = String(index + 1).padStart(2, '0');
			var files = [{ name: 'PIANODIR.FIL', bytes: disk.pianodir }];
			disk.songs.forEach(function (song, position) {
				var source = disk.items[position].blob;
				files.push({ name: song.name, blob: new Blob([song.bytes, source.slice(0x77)]) });
			});
			if (format === 'zip') {
				files.forEach(function (entry) {
					if (disks.length > 1) {
						entry.diskNumber = number;
					}
					entries.push(entry);
				});
				continue;
			}
			// Materialize a single floppy at a time, including for large HFE batches.
			for (var file of files) {
				if (file.blob) {
					file.bytes = new Uint8Array(await file.blob.arrayBuffer());
				}
			}
			var image = this.images.img(files);
			var blob = new Blob([format === 'hfe' ? this.images.hfe(image) : image], { type: 'application/octet-stream' });
			var name = 'Disk-' + number + '.' + format;
			if (disks.length === 1) {
				saveBlob(blob, name);
				return;
			}
			entries.push({ name: name, blob: blob });
		}
		saveBlob(await this.buildZipEntries(entries), this.config.disklavArchiveName);
	};

	Converter.prototype.buildZipEntries = function (sourceEntries) {
		var parts = [];
		var centralEntries = [];
		var usedNames = Object.create(null);
		var offset = 0;
		var stamp = zipDateTime(new Date());
		var chain = Promise.resolve();

		sourceEntries.forEach(function (source) {
			chain = chain.then(function () {
				if (source.bytes) {
					var sourceBytes = source.bytes instanceof Uint8Array ? source.bytes : new Uint8Array(source.bytes);
					return { bytes: sourceBytes, payload: sourceBytes };
				}
				return source.blob.arrayBuffer().then(function (buffer) {
					return { bytes: new Uint8Array(buffer), payload: source.blob };
				});
			}).then(function (data) {
				var bytes = data.bytes;
				// Only the generated disk number may introduce a ZIP folder.
				var name = source.diskNumber ? 'Disk-' + source.diskNumber + '/' + source.name
					: uniqueArchiveName(source.name, usedNames);
				var nameBytes = utf8Bytes(name);
				if (nameBytes.length > 65535 || centralEntries.length >= 65535 || offset + bytes.length + nameBytes.length + 30 > 0xFFFFFFFF) {
					throw new Error('ZIP32 limit exceeded.');
				}
				var entry = {
					crc: crc32(bytes),
					size: bytes.length,
					name: nameBytes,
					offset: offset
				};
				var local = new Uint8Array(30);
				var view = new DataView(local.buffer);
				view.setUint32(0, 0x04034B50, true);
				view.setUint16(4, 20, true);
				view.setUint16(6, 0x0800, true);
				view.setUint16(8, 0, true);
				view.setUint16(10, stamp.time, true);
				view.setUint16(12, stamp.date, true);
				view.setUint32(14, entry.crc, true);
				view.setUint32(18, entry.size, true);
				view.setUint32(22, entry.size, true);
				view.setUint16(26, nameBytes.length, true);
				view.setUint16(28, 0, true);
				parts.push(local, nameBytes, data.payload);
				offset += local.length + nameBytes.length + entry.size;
				centralEntries.push(entry);
			});
		});

		return chain.then(function () {
			var centralOffset = offset;
			var centralSize = 0;
			centralEntries.forEach(function (entry) {
				var central = new Uint8Array(46);
				var view = new DataView(central.buffer);
				view.setUint32(0, 0x02014B50, true);
				view.setUint16(4, 20, true);
				view.setUint16(6, 20, true);
				view.setUint16(8, 0x0800, true);
				view.setUint16(10, 0, true);
				view.setUint16(12, stamp.time, true);
				view.setUint16(14, stamp.date, true);
				view.setUint32(16, entry.crc, true);
				view.setUint32(20, entry.size, true);
				view.setUint32(24, entry.size, true);
				view.setUint16(28, entry.name.length, true);
				view.setUint16(30, 0, true);
				view.setUint16(32, 0, true);
				view.setUint16(34, 0, true);
				view.setUint16(36, 0, true);
				view.setUint32(38, 0, true);
				view.setUint32(42, entry.offset, true);
				parts.push(central, entry.name);
				centralSize += central.length + entry.name.length;
			});

			var end = new Uint8Array(22);
			var endView = new DataView(end.buffer);
			endView.setUint32(0, 0x06054B50, true);
			endView.setUint16(4, 0, true);
			endView.setUint16(6, 0, true);
			endView.setUint16(8, centralEntries.length, true);
			endView.setUint16(10, centralEntries.length, true);
			endView.setUint32(12, centralSize, true);
			endView.setUint32(16, centralOffset, true);
			endView.setUint16(20, 0, true);
			parts.push(end);
			return new Blob(parts, { type: 'application/zip' });
		});
	};

	Converter.prototype.findItem = function (id) {
		return this.items.find(function (item) {
			return item.id === id;
		});
	};

	Converter.prototype.showNotice = function (message) {
		this.notice.textContent = message || this.strings.genericError;
		this.notice.hidden = false;
	};

	Converter.prototype.hideNotice = function () {
		this.notice.hidden = true;
		this.notice.textContent = '';
	};

	Converter.prototype.updateUI = function () {
		var total = this.items.length;
		var finished = this.items.filter(function (item) {
			return item.state === 'ready' || item.state === 'failed' || item.state === 'cancelled';
		}).length;
		var ready = this.items.filter(function (item) {
			return item.state === 'ready';
		}).length;
		var hasQueued = this.items.some(function (item) {
			return item.state === 'queued';
		});
		var active = this.running > 0 || (this.started && hasQueued);
		var hasConverted = this.items.some(function (item) {
			return item.state !== 'queued';
		});
		var conversionLocked = active || hasConverted || this.packaging;
		var packageSelected = this.isDisklavPackageSelected();

		this.batch.hidden = total === 0 && !this.catalog;
		this.batchStatus.textContent = replaceNumberedPlaceholders(this.strings.batchProgress, finished, total)
			+ (this.catalogInfo ? ' · ' + this.catalogInfo : '');
		this.overallProgress.value = total ? Math.round((finished / total) * 100) : 0;
		this.convertButton.hidden = active || !hasQueued;
		this.convertButton.disabled = Boolean(this.readingCatalog) || this.packaging;
		this.cancelButton.hidden = !active;
		var invalid = this.items.some(function (item) { return item.titleInput && !item.titleInput.validity.valid; });
		if (!this.packaging) {
			if (invalid) {
				this.diskPanel.hidden = this.exportFormat.hidden = true;
				this.disks = [];
			} else {
				this.updateDisks();
			}
		}
		this.downloadAllButton.hidden = ready === 0 || (packageSelected && (active || hasQueued || !this.disks.length));
		this.downloadAllButton.disabled = this.packaging || invalid;
		if (!this.packaging) {
			var label = this.strings.downloadAll;
			if (packageSelected) {
				var format = this.exportFormat.value;
				label = this.strings.downloadDisklavSet;
				if (format === 'index') {
					label = this.strings.downloadIndex;
				} else if (format !== 'zip') {
					label = this.disks.length > 1 ? this.strings.downloadImages
						: (format === 'img' ? this.strings.downloadImg : this.strings.downloadHfe);
				}
			}
			this.downloadAllButton.textContent = label;
		}
		this.clearButton.disabled = active || this.packaging;
		this.fileInput.disabled = this.packaging || Boolean(this.readingCatalog) || (active && this.direction === 'rebuild');
		this.chooseButton.disabled = this.fileInput.disabled;
		this.dropzone.classList.toggle('is-disabled', this.fileInput.disabled);
		this.directionButtons.forEach(function (button) {
			button.disabled = active || this.packaging;
		}, this);
		this.syncMoveButtons(active || this.packaging || this.readingCatalog);
		Array.prototype.forEach.call(this.root.querySelectorAll('[data-item-action]'), function (button) {
			var action = button.getAttribute('data-item-action');
			if (action !== 'download' && action !== 'move-up' && action !== 'move-down') {
				button.disabled = this.packaging || Boolean(this.readingCatalog);
			}
		}, this);
		Array.prototype.forEach.call(this.formatOptions.querySelectorAll('input'), function (input) {
			input.disabled = conversionLocked;
		});
		this.playbackFix.disabled = active || this.packaging;
		[this.preserveHeader, this.preserveTiming, this.preservePedals].forEach(function (input) {
			input.disabled = conversionLocked;
		});
		this.includePianodir.disabled = this.diskTitle.disabled = this.exportFormat.disabled = this.packaging;
		this.items.forEach(function (item) {
			if (item.titleInput) {
				item.titleInput.disabled = this.packaging;
			}
		}, this);
	};

	Array.prototype.forEach.call(roots, function (root) {
		var config = parseConfig(root);
		if (config) {
			new Converter(root, config);
		}
	});
}());
