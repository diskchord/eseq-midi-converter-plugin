'use strict';

const assert = require('assert').strict;
const fs = require('fs');
const vm = require('vm');
const { Blob } = require('buffer');

// Expose the real instance in this VM only. Stub the DOM and audio review,
// leaving the queue, upload events, response handling and UI locks intact.
const source = fs.readFileSync(require.resolve('../assets/js/converter.js'), 'utf8')
	.replace('new Converter(root, config);', 'window.queue = new Converter(root, config);');
const noop = () => {};
const settle = () => new Promise(resolve => setImmediate(resolve));

function element() {
	return {
		addEventListener: noop, appendChild: noop, setAttribute: noop, remove: noop,
		classList: { toggle: noop }, querySelector: element, querySelectorAll: () => []
	};
}

function batch(count, concurrency = 1) {
	let now = Date.UTC(2026, 10, 28, 14, 0, 0);
	let sequence = 0;
	const timers = new Map();
	const requests = [];
	const root = element();
	root.getAttribute = () => JSON.stringify({
		direction: 'eseq-to-midi', concurrency, endpoint: '/convert', action: 'convert',
		maxFiles: 200, maxFileBytes: 4096, maxTotalBytes: 1000000, timeout: 60000,
		strings: { wait: 'Wait %s', retryLimit: 'Retry limit reached', genericError: 'Failed' }
	});
	const window = {
		APS_EMC_Review: function () { return { close: noop, ready: noop }; },
		APS_EMC_Performance: { midiTitle: () => 'Song', eseqTitle: () => 'Song', analyze: () => ({ format: 'FIL' }) },
		APS_EMC_DisklavPackage: require('../assets/js/disklav-package.js'),
		addEventListener: noop, confirm: () => true,
		setTimeout(callback, delay) {
			assert.ok(delay > 0 && Number.isFinite(delay));
			timers.set(++sequence, { callback, at: now + delay });
			return sequence;
		},
		clearTimeout(id) { timers.delete(id); }
	};
	function advance(ms) {
		const target = now + ms;
		while (timers.size) {
			assert.equal(timers.size, 1, 'Only one countdown should run per queue');
			const [id, timer] = timers.entries().next().value;
			if (timer.at > target) {
				break;
			}
			now = timer.at;
			timers.delete(id);
			timer.callback();
		}
		now = target;
	}
	class Request {
		constructor() {
			this.upload = { addEventListener: (name, fn) => { this.upload[name] = fn; } };
			this.events = {};
		}
		addEventListener(name, fn) { this.events[name] = fn; }
		open(method, url) {
			assert.equal(method, 'POST');
			assert.equal(url, '/convert');
		}
		setRequestHeader() {}
		getResponseHeader(name) { return this.headers[name] || null; }
		send(form) {
			this.file = form.get('source');
			requests.push(this);
		}
		abort() {
			this.aborted = true;
			this.events.abort();
		}
		respond(status, retryAfter) {
			this.status = status;
			this.headers = { 'Retry-After': retryAfter };
			if (status === 200) {
				this.headers['X-APS-EMC-Success'] = '1';
				this.headers['X-APS-EMC-Filename'] = 'Song.mid';
				this.headers['Content-Type'] = 'audio/midi';
				this.response = new Blob(['MThd']);
			} else {
				this.response = new Blob([status === 422 ? '{"data":{"message":"Invalid song"}}' : '<html>Busy</html>']);
			}
			this.events.load();
		}
	}
	vm.runInNewContext(source, {
		document: { querySelectorAll: () => [root] }, window,
		XMLHttpRequest: Request,
		FormData: class extends Map { append(key, value) { this.set(key, value); } },
		Date: class extends Date { static now() { return now; } },
		Math: Object.assign(Object.create(Math), { random: () => 0 })
	});
	const queue = window.queue;
	queue.renderItem = element;
	queue.refreshItem = queue.addTitle = queue.updateDisks = noop;
	queue.addFiles(Array.from({ length: count }, (_, i) => ({ name: i + '.FIL', size: 512 })));
	queue.startBatch();
	return { queue, requests, advance, timers, after: ms => new Date(now + ms).toUTCString() };
}

async function retryHeaders() {
	const { queue, requests, advance, after, timers } = batch(1);
	const item = queue.items[0];
	requests[0].upload.progress({ lengthComputable: true, loaded: 90, total: 100 });
	requests[0].upload.load();
	assert.equal(item.state, 'converting');
	requests[0].respond(429, ' 65 ');
	assert.equal(item.progress, 0);
	assert.equal(item.state, 'queued');
	assert.equal(queue.wait.textContent, 'Wait 1:05');
	assert.equal(queue.cancelButton.hidden, false);
	advance(64999);
	assert.equal(queue.wait.textContent, 'Wait 0:01');
	assert.equal(requests.length, 1);
	advance(1);
	assert.equal(requests[1].file, item.file);
	requests[1].respond(429, after(7000));
	advance(6999);
	assert.equal(requests.length, 2);
	advance(1);
	requests[2].respond(200);
	await settle();
	assert.equal(item.state, 'ready');
	assert.equal(item.progress, 100);
	assert.equal(queue.running, 0);
	assert.equal(queue.started, false);
	assert.equal(queue.wait.hidden, true);
	assert.equal(timers.size, 0);
}

async function sharedCooldown() {
	const { queue, requests, advance } = batch(5, 3);
	assert.equal(requests.length, 3);
	requests[2].respond(429, '4');
	advance(1000);
	requests[1].respond(503, '8'); // Extends the original deadline to t=9.
	requests[0].respond(429, '1'); // Must not shorten it.
	queue.addFiles([{ name: 'Additional.FIL', size: 512 }]);
	advance(7999);
	assert.equal(requests.length, 3);
	advance(1);
	for (const item of queue.items) {
		assert.equal(queue.running, 1);
		const current = requests[requests.length - 1];
		assert.equal(current.file, item.file);
		current.respond(200);
		await settle();
		assert.equal(item.state, 'ready');
	}
	assert.equal(requests.length, 9);
	assert.equal(queue.overallProgress.value, 100);
}

async function retriesExhausted() {
	const { queue, requests, advance, timers } = batch(1);
	const item = queue.items[0];
	for (let i = 0; i < 6; i += 1) {
		requests[i].respond(429);
		advance(10000 * (2 ** i) - 1);
		assert.equal(requests.length, i + 1);
		advance(1);
	}
	requests[6].respond(429);
	assert.equal(item.state, 'failed');
	assert.equal(item.error, 'Retry limit reached');
	assert.equal(timers.size, 0);
	advance(1000000);
	assert.equal(requests.length, 7);
	queue.retryItem(item);
	assert.equal(item.error, '');
	assert.equal(item.retries, 0);
	requests[7].respond(503);
	advance(1999);
	assert.equal(requests.length, 8);
	advance(1);
	requests[8].respond(200);
	await settle();
	assert.equal(item.state, 'ready');
}

async function permanentFailure() {
	const { queue, requests, advance } = batch(2);
	requests[0].respond(422);
	await settle();
	assert.equal(queue.items[0].state, 'failed');
	assert.equal(queue.items[0].error, 'Invalid song');
	assert.equal(queue.items[0].retries, 0);
	assert.equal(requests[1].file, queue.items[1].file);
	requests[1].respond(200);
	await settle();
	advance(1000000);
	assert.equal(requests.length, 2);
	assert.equal(queue.items[1].state, 'ready');
}

async function cancelAndResume() {
	const { queue, requests, advance, timers } = batch(3, 2);
	requests[0].respond(429, '5');
	queue.cancelBatch();
	assert.equal(requests[1].aborted, true);
	assert.ok(queue.items.every(item => item.state === 'cancelled' && !item.request));
	assert.equal(queue.running, 0);
	queue.retryItem(queue.items[0]);
	assert.equal(queue.wait.hidden, false);
	queue.cancelBatch();
	assert.equal(queue.wait.hidden, true);
	assert.equal(timers.size, 0);
	advance(60000);
	assert.equal(requests.length, 2);
	queue.retryItem(queue.items[1]);
	requests[2].respond(200);
	// Cancel while the response blob is being read. Old events and promises
	// must not complete the new attempt or release its slot a second time.
	queue.cancelBatch();
	queue.retryItem(queue.items[1]);
	requests[2].events.error();
	requests[2].upload.load();
	await settle();
	assert.equal(queue.running, 1);
	assert.equal(queue.items[1].state, 'uploading');
	assert.equal(queue.items[1].request, requests[3]);
	requests[3].respond(200);
	await settle();
	assert.equal(queue.running, 0);
	assert.equal(queue.items[1].state, 'ready');
	assert.equal(requests.length, 4);
}

async function localRepairDuringCooldown() {
	const { queue, requests } = batch(1);
	requests[0].respond(429, '90');
	queue.cancelBatch();
	queue.setDirection('rebuild');
	const bytes = new Uint8Array(512);
	bytes[0] = 0xFE;
	bytes.set(Buffer.from('COM-ESEQ'), 7);
	queue.addFiles([Object.assign(new Blob([bytes]), { name: 'SONG.FIL' })]);
	queue.startBatch();
	await settle();
	assert.equal(queue.items[0].state, 'ready');
	assert.equal(requests.length, 1);
}

(async function () {
	await retryHeaders();
	await sharedCooldown();
	await retriesExhausted();
	await permanentFailure();
	await cancelAndResume();
	await localRepairDuringCooldown();
	console.log('Queue tests passed for retries, shared cooldown, cancellation, resume and local repair.');
}()).catch(error => {
	console.error(error);
	process.exitCode = 1;
});
