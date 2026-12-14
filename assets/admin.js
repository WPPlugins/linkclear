(function () {
	'use strict';

	if (typeof window.linkclearAdmin === 'undefined') {
		return;
	}

	const cfg = window.linkclearAdmin;
	let scanning = false;

	const startBtn = document.getElementById('linkclear-start-scan');
	const pauseBtn = document.getElementById('linkclear-pause-scan');
	const resetBtn = document.getElementById('linkclear-reset-scan');
	const statusEl = document.getElementById('linkclear-scan-status');
	const progressBar = document.getElementById('linkclear-progress-bar');

	async function apiPost(path, body) {
		const res = await fetch(cfg.restUrl + path, {
			method: 'POST',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': cfg.nonce
			},
			body: body ? JSON.stringify(body) : '{}'
		});
		const data = await res.json();
		if (!res.ok) {
			throw new Error(data.message || cfg.i18n.errorGeneric);
		}
		return data;
	}

	function updateCounts(counts) {
		if (!counts) return;
		let total = 0;
		let done = 0;
		Object.keys(counts).forEach(function (bucket) {
			const val = Number(counts[bucket]) || 0;
			total += val;
			if (bucket !== 'pending') {
				done += val;
			}
			const el = document.querySelector('[data-bucket-count="' + bucket + '"]');
			if (el) el.textContent = String(val);
		});
		if (progressBar && total > 0) {
			progressBar.style.width = Math.round((done / total) * 100) + '%';
		}
	}

	async function runLoop() {
		if (!scanning) return;
		try {
			const tick = await apiPost('/scan/tick');
			updateCounts(tick.counts);
			if (tick.has_more && scanning) {
				setTimeout(runLoop, 300);
			} else if (!tick.has_more) {
				scanning = false;
				if (startBtn) startBtn.disabled = false;
				if (pauseBtn) pauseBtn.disabled = true;
				if (statusEl) statusEl.textContent = cfg.i18n.complete;
				window.location.reload();
			}
		} catch (err) {
			scanning = false;
			if (startBtn) startBtn.disabled = false;
			if (pauseBtn) pauseBtn.disabled = true;
			if (statusEl) statusEl.textContent = err.message;
		}
	}

	if (startBtn) {
		startBtn.addEventListener('click', function () {
			scanning = true;
			startBtn.disabled = true;
			if (pauseBtn) pauseBtn.disabled = false;
			if (statusEl) statusEl.textContent = cfg.i18n.scanning;
			runLoop();
		});
	}

	if (pauseBtn) {
		pauseBtn.addEventListener('click', function () {
			scanning = false;
			if (startBtn) startBtn.disabled = false;
			pauseBtn.disabled = true;
			if (statusEl) statusEl.textContent = cfg.i18n.paused;
		});
	}

	if (resetBtn) {
		resetBtn.addEventListener('click', async function () {
			if (!window.confirm(cfg.i18n.confirmReset)) return;
			scanning = false;
			await apiPost('/scan/reset');
			window.location.reload();
		});
	}

	document.querySelectorAll('.linkclear-action-recheck').forEach(function (btn) {
		btn.addEventListener('click', async function () {
			btn.disabled = true;
			try {
				await apiPost('/url/' + btn.dataset.urlId + '/recheck');
				window.location.reload();
			} catch (err) {
				window.alert(err.message);
				btn.disabled = false;
			}
		});
	});

	document.querySelectorAll('.linkclear-action-ignore').forEach(function (btn) {
		btn.addEventListener('click', async function () {
			btn.disabled = true;
			try {
				await apiPost('/url/' + btn.dataset.urlId + '/ignore');
				window.location.reload();
			} catch (err) {
				window.alert(err.message);
				btn.disabled = false;
			}
		});
	});

	document.querySelectorAll('.linkclear-action-unlink').forEach(function (btn) {
		btn.addEventListener('click', async function () {
			if (!window.confirm(cfg.i18n.confirmUnlink)) return;
			try {
				await apiPost('/occurrence/unlink', {
					post_id: Number(btn.dataset.postId),
					old_url: btn.dataset.oldUrl
				});
				window.location.reload();
			} catch (err) {
				window.alert(err.message);
			}
		});
	});

	const modal = document.getElementById('linkclear-edit-modal');
	const modalPostId = document.getElementById('linkclear-modal-post-id');
	const modalOldUrl = document.getElementById('linkclear-modal-old-url');
	const modalNewUrl = document.getElementById('linkclear-modal-new-url');
	const modalSave = document.getElementById('linkclear-modal-save');
	const modalCancel = document.getElementById('linkclear-modal-cancel');

	document.querySelectorAll('.linkclear-action-edit').forEach(function (btn) {
		btn.addEventListener('click', function () {
			if (!modal) return;
			modalPostId.value = btn.dataset.postId;
			modalOldUrl.value = btn.dataset.oldUrl;
			modalNewUrl.value = btn.dataset.oldUrl;
			modal.hidden = false;
			modalNewUrl.focus();
		});
	});

	if (modalCancel) {
		modalCancel.addEventListener('click', function () {
			modal.hidden = true;
		});
	}

	if (modalSave) {
		modalSave.addEventListener('click', async function () {
			modalSave.disabled = true;
			try {
				await apiPost('/occurrence/edit-url', {
					post_id: Number(modalPostId.value),
					old_url: modalOldUrl.value,
					new_url: modalNewUrl.value
				});
				window.location.reload();
			} catch (err) {
				window.alert(err.message);
				modalSave.disabled = false;
			}
		});
	}
})();
