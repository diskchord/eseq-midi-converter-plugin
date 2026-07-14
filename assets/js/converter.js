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
		this.direction = config.direction === 'midi-to-eseq' ? 'midi-to-eseq' : 'eseq-to-midi';
		this.items = [];
		this.sequence = 0;
		this.running = 0;
		this.started = false;
		this.cancelled = false;

		this.fileInput = root.querySelector('[data-file-input]');
		this.dropzone = root.querySelector('[data-dropzone]');
		this.dropTitle = root.querySelector('[data-drop-title]');
		this.chooseButton = root.querySelector('[data-choose]');
		this.formatOptions = root.querySelector('[data-format-options]');
		this.playbackOption = root.querySelector('[data-playback-option]');
		this.playbackFix = root.querySelector('[data-playback-fix]');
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
				self.dropzone.classList.add('is-dragover');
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
			if (event.dataTransfer && event.dataTransfer.files) {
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

		this.files.addEventListener('click', function (event) {
			var button = event.target.closest('[data-item-action]');
			if (!button || !self.files.contains(button)) {
				return;
			}
			var item = self.findItem(button.getAttribute('data-item-id'));
			if (!item) {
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
			}
		});

		window.addEventListener('beforeunload', function () {
			self.items.forEach(function (item) {
				if (item.objectUrl) {
					URL.revokeObjectURL(item.objectUrl);
				}
			});
		});
	};

	Converter.prototype.setDirection = function (direction) {
		if (direction === this.direction || (direction !== 'eseq-to-midi' && direction !== 'midi-to-eseq')) {
			return;
		}
		if (this.items.length && !window.confirm(this.strings.directionConfirm)) {
			return;
		}
		if (this.items.length) {
			this.clearAll();
		}
		this.direction = direction;
		this.syncDirection();
	};

	Converter.prototype.syncDirection = function () {
		var toMidi = this.direction === 'eseq-to-midi';
		this.directionButtons.forEach(function (button) {
			var active = button.getAttribute('data-direction') === (toMidi ? 'eseq-to-midi' : 'midi-to-eseq');
			button.classList.toggle('is-active', active);
			button.setAttribute('aria-pressed', active ? 'true' : 'false');
		});
		this.fileInput.setAttribute('accept', toMidi ? '.fil,.mda,.esq,.eseq' : '.mid,.midi');
		this.chooseButton.textContent = toMidi ? this.strings.chooseEseq : this.strings.chooseMidi;
		this.dropTitle.textContent = toMidi ? this.strings.dropEseq : this.strings.dropMidi;
		this.formatOptions.hidden = toMidi;
		this.playbackOption.hidden = !toMidi;
	};

	Converter.prototype.addFiles = function (fileList) {
		var incoming = Array.prototype.slice.call(fileList || []);
		var totalBytes = this.items.reduce(function (sum, item) {
			return sum + item.file.size;
		}, 0);
		var problems = [];

		for (var index = 0; index < incoming.length; index += 1) {
			var file = incoming[index];
			if (this.items.length >= this.config.maxFiles) {
				problems.push(this.strings.tooMany);
				break;
			}
			if (!this.isAllowedExtension(file.name)) {
				problems.push(this.direction === 'eseq-to-midi' ? this.strings.invalidTypeEseq : this.strings.invalidTypeMidi);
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
				progress: 0,
				error: '',
				xhr: null,
				objectUrl: '',
				blob: null,
				outputName: this.predictedOutputName(file.name),
				removed: false,
				settled: false,
				lastAnnouncedState: '',
				row: null
			};
			item.row = this.renderItem(item);
			this.items.push(item);
			this.files.appendChild(item.row);
			totalBytes += file.size;
		}

		if (problems.length) {
			this.showNotice(problems.filter(function (value, position, array) {
				return array.indexOf(value) === position;
			}).join(' '));
		} else {
			this.hideNotice();
		}

		this.updateUI();
		if (this.started && !this.cancelled) {
			this.pump();
		}
	};

	Converter.prototype.isAllowedExtension = function (filename) {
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

		var content = createElement('div', 'aps-emc__file-content');
		var heading = createElement('div', 'aps-emc__file-heading');
		var name = createElement('strong', 'aps-emc__filename', item.file.name);
		name.title = item.file.name;
		var badge = createElement('span', 'aps-emc__badge', this.direction === 'eseq-to-midi' ? 'E-SEQ → MIDI' : 'MIDI → E-SEQ');
		heading.appendChild(name);
		heading.appendChild(badge);

		var meta = createElement('div', 'aps-emc__file-meta');
		meta.appendChild(createElement('span', '', formatBytes(item.file.size)));
		var status = createElement('span', 'aps-emc__status', this.strings.queued);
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
		var statusText = this.strings.queued;

		progress.classList.remove('is-indeterminate');
		progress.setAttribute('value', String(item.progress || 0));
		switch (item.state) {
			case 'uploading':
				statusText = this.strings.uploading + ' ' + Math.round(item.progress) + '%';
				break;
			case 'converting':
				statusText = this.strings.converting;
				progress.removeAttribute('value');
				progress.classList.add('is-indeterminate');
				break;
			case 'ready':
				statusText = this.strings.ready;
				progress.value = 100;
				break;
			case 'failed':
				statusText = this.strings.failed;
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

	Converter.prototype.startBatch = function () {
		var hasQueued = this.items.some(function (item) {
			return item.state === 'queued';
		});
		if (!hasQueued) {
			this.showNotice(this.strings.noneSelected);
			return;
		}
		this.hideNotice();
		this.started = true;
		this.cancelled = false;
		this.updateUI();
		this.pump();
	};

	Converter.prototype.pump = function () {
		if (!this.started || this.cancelled) {
			return;
		}
		while (this.running < this.config.concurrency) {
			var next = this.items.find(function (item) {
				return item.state === 'queued' && !item.removed;
			});
			if (!next) {
				break;
			}
			this.convertItem(next);
		}
		if (this.running === 0 && !this.items.some(function (item) { return item.state === 'queued'; })) {
			this.started = false;
			this.updateUI();
		}
	};

	Converter.prototype.convertItem = function (item) {
		var self = this;
		var xhr = new XMLHttpRequest();
		var form = new FormData();
		item.xhr = xhr;
		item.settled = false;
		item.state = 'uploading';
		item.progress = 0;
		item.error = '';
		item.outputName = this.predictedOutputName(item.file.name);
		this.running += 1;
		this.refreshItem(item);
		this.updateUI();

		form.append('action', this.config.action);
		form.append('direction', this.direction);
		form.append('container', this.getContainer());
		if (this.direction === 'eseq-to-midi') {
			form.append('playback_fix', this.playbackFix && this.playbackFix.checked ? '1' : '0');
		}
		form.append('source', item.file, item.file.name);

		xhr.open('POST', this.config.endpoint, true);
		xhr.responseType = 'blob';
		xhr.timeout = this.config.timeout;
		xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

		xhr.upload.addEventListener('progress', function (event) {
			if (event.lengthComputable && !item.removed) {
				item.progress = Math.min(100, (event.loaded / event.total) * 100);
				self.refreshItem(item);
			}
		});

		xhr.upload.addEventListener('load', function () {
			if (!item.removed && item.state === 'uploading') {
				item.state = 'converting';
				item.progress = 100;
				self.refreshItem(item);
				self.updateUI();
			}
		});

		xhr.addEventListener('load', function () {
			if (item.removed) {
				self.finishRequest(item);
				return;
			}
			var outputName = self.responseFilename(xhr);
			if (self.isSuccessfulResponse(xhr, outputName)) {
				self.validateOutputBlob(xhr.response).then(function (valid) {
					if (item.removed || item.state === 'cancelled' || self.cancelled) {
						if (!item.removed) {
							item.state = 'cancelled';
							item.error = '';
							self.refreshItem(item);
						}
						self.finishRequest(item);
						return;
					}
					if (!valid) {
						item.state = 'failed';
						item.error = self.strings.genericError;
						self.refreshItem(item);
						self.finishRequest(item);
						return;
					}
					if (item.objectUrl) {
						URL.revokeObjectURL(item.objectUrl);
					}
					item.blob = xhr.response;
					item.objectUrl = URL.createObjectURL(item.blob);
					item.outputName = outputName;
					item.state = 'ready';
					item.progress = 100;
					self.refreshItem(item);
					self.finishRequest(item);
				}).catch(function () {
					item.state = self.cancelled ? 'cancelled' : 'failed';
					item.error = self.cancelled ? '' : self.strings.genericError;
					self.refreshItem(item);
					self.finishRequest(item);
				});
				return;
			}

			self.readErrorResponse(xhr).then(function (message) {
				item.state = 'failed';
				item.error = message;
				self.refreshItem(item);
				self.finishRequest(item);
			});
		});

		xhr.addEventListener('error', function () {
			if (!item.removed) {
				item.state = 'failed';
				item.error = self.strings.networkError;
				self.refreshItem(item);
			}
			self.finishRequest(item);
		});

		xhr.addEventListener('timeout', function () {
			if (!item.removed) {
				item.state = 'failed';
				item.error = self.strings.timeoutError;
				self.refreshItem(item);
			}
			self.finishRequest(item);
		});

		xhr.addEventListener('abort', function () {
			if (!item.removed) {
				item.state = 'cancelled';
				item.error = '';
				self.refreshItem(item);
			}
			self.finishRequest(item);
		});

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

	Converter.prototype.validateOutputBlob = function (blob) {
		var direction = this.direction;
		return blob.slice(0, 16).arrayBuffer().then(function (buffer) {
			var bytes = new Uint8Array(buffer);
			if (direction === 'eseq-to-midi') {
				return bytes.length >= 4 && bytes[0] === 0x4D && bytes[1] === 0x54 && bytes[2] === 0x68 && bytes[3] === 0x64;
			}
			var signature = [0x43, 0x4F, 0x4D, 0x2D, 0x45, 0x53, 0x45, 0x51];
			if (bytes.length < 15 || bytes[0] !== 0xFE) {
				return false;
			}
			for (var index = 0; index < signature.length; index += 1) {
				if (bytes[index + 7] !== signature[index]) {
					return false;
				}
			}
			return true;
		});
	};

	Converter.prototype.finishRequest = function (item) {
		if (item.settled) {
			return;
		}
		item.settled = true;
		item.xhr = null;
		this.running = Math.max(0, this.running - 1);
		this.updateUI();
		this.pump();
	};

	Converter.prototype.cancelBatch = function () {
		this.cancelled = true;
		this.started = false;
		this.items.forEach(function (item) {
			if (item.state === 'queued') {
				item.state = 'cancelled';
				this.refreshItem(item);
			} else if (item.xhr) {
				item.state = 'cancelled';
				item.error = '';
				this.refreshItem(item);
				item.xhr.abort();
			}
		}, this);
		this.updateUI();
	};

	Converter.prototype.retryItem = function (item) {
		if (item.objectUrl) {
			URL.revokeObjectURL(item.objectUrl);
			item.objectUrl = '';
		}
		item.blob = null;
		item.state = 'queued';
		item.progress = 0;
		item.error = '';
		item.settled = false;
		this.refreshItem(item);
		this.started = true;
		this.cancelled = false;
		this.hideNotice();
		this.updateUI();
		this.pump();
	};

	Converter.prototype.removeItem = function (item) {
		item.removed = true;
		if (item.xhr) {
			item.xhr.abort();
		}
		if (item.objectUrl) {
			URL.revokeObjectURL(item.objectUrl);
		}
		item.blob = null;
		if (item.row && item.row.parentNode) {
			item.row.parentNode.removeChild(item.row);
		}
		this.items = this.items.filter(function (candidate) {
			return candidate !== item;
		});
		this.updateUI();
	};

	Converter.prototype.clearAll = function () {
		this.cancelled = true;
		this.started = false;
		this.items.forEach(function (item) {
			item.removed = true;
			if (item.xhr) {
				item.xhr.abort();
			}
			if (item.objectUrl) {
				URL.revokeObjectURL(item.objectUrl);
			}
			item.blob = null;
		});
		this.items = [];
		while (this.files.firstChild) {
			this.files.removeChild(this.files.firstChild);
		}
		this.hideNotice();
		this.updateUI();
	};

	Converter.prototype.downloadItem = function (item) {
		if (!item.objectUrl) {
			return;
		}
		var anchor = document.createElement('a');
		anchor.href = item.objectUrl;
		anchor.download = item.outputName;
		anchor.style.display = 'none';
		document.body.appendChild(anchor);
		anchor.click();
		anchor.remove();
	};

	Converter.prototype.downloadAll = function () {
		var self = this;
		var completed = this.items.filter(function (item) {
			return item.state === 'ready' && item.blob;
		});
		if (!completed.length || this.downloadAllButton.disabled) {
			return;
		}
		var originalLabel = this.downloadAllButton.textContent;
		this.downloadAllButton.disabled = true;
		this.downloadAllButton.setAttribute('aria-busy', 'true');
		this.downloadAllButton.textContent = this.strings.preparingZip;
		this.buildZip(completed).then(function (archive) {
			var url = URL.createObjectURL(archive);
			var anchor = document.createElement('a');
			anchor.href = url;
			anchor.download = self.config.archiveName || 'eseq-midi-conversions.zip';
			anchor.style.display = 'none';
			document.body.appendChild(anchor);
			anchor.click();
			anchor.remove();
			window.setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
			self.downloadAllButton.disabled = false;
			self.downloadAllButton.removeAttribute('aria-busy');
			self.downloadAllButton.textContent = originalLabel;
		}).catch(function () {
			self.showNotice(self.strings.zipError);
			self.downloadAllButton.disabled = false;
			self.downloadAllButton.removeAttribute('aria-busy');
			self.downloadAllButton.textContent = originalLabel;
		});
	};

	Converter.prototype.buildZip = function (items) {
		var parts = [];
		var entries = [];
		var usedNames = {};
		var offset = 0;
		var stamp = zipDateTime(new Date());
		var chain = Promise.resolve();

		items.forEach(function (item) {
			chain = chain.then(function () {
				return item.blob.arrayBuffer();
			}).then(function (buffer) {
				var bytes = new Uint8Array(buffer);
				var name = uniqueArchiveName(item.outputName, usedNames);
				var nameBytes = utf8Bytes(name);
				var entry = {
					crc: crc32(bytes),
					size: item.blob.size,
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
				parts.push(local, nameBytes, item.blob);
				offset += local.length + nameBytes.length + item.blob.size;
				entries.push(entry);
			});
		});

		return chain.then(function () {
			var centralOffset = offset;
			var centralSize = 0;
			entries.forEach(function (entry) {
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
			endView.setUint16(8, entries.length, true);
			endView.setUint16(10, entries.length, true);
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

		this.batch.hidden = total === 0;
		this.batchStatus.textContent = replaceNumberedPlaceholders(this.strings.batchProgress, finished, total);
		this.overallProgress.value = total ? Math.round((finished / total) * 100) : 0;
		this.convertButton.hidden = active || !hasQueued;
		this.cancelButton.hidden = !active;
		this.downloadAllButton.hidden = ready === 0;
		this.clearButton.disabled = active;
		this.directionButtons.forEach(function (button) {
			button.disabled = active;
		});
		Array.prototype.forEach.call(this.formatOptions.querySelectorAll('input'), function (input) {
			input.disabled = active;
		});
		if (this.playbackFix) {
			this.playbackFix.disabled = active;
		}
	};

	Array.prototype.forEach.call(roots, function (root) {
		var config = parseConfig(root);
		if (config) {
			new Converter(root, config);
		}
	});
}());
