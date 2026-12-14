import { escapeHtml, getPostId, onDelegate, postAjax, setProgressWidth } from './api.js';

function appendProgressError($errors, message) {
	if (!$errors) return;
	const $line = document.createElement('div');
	$line.textContent = `⚠️ ${message}`;
	$errors.appendChild($line);
}

async function refreshIngestionStatus(countDocs = false) {
	const $btn = document.getElementById('btn-geo-refresh-job');
	if ($btn) $btn.disabled = true;

	try {
		const data = await postAjax('geo_opt_ingestion_status', { count_docs: countDocs ? 1 : 0 });
		const job = data.job;

		if (job) {
			const failClass = job.failed > 0 ? 'geo-text-danger' : 'geo-text-success';
			let html = `<strong>Dernier Job (<code>${escapeHtml(job.id)}</code>) :</strong> `
				+ `Statut <code>${escapeHtml(job.status)}</code> — `
				+ `Scannés : ${Number(job.scanned)} | `
				+ `Nouveaux : ${Number(job.indexed_new)} | `
				+ `Modifiés : ${Number(job.indexed_modified)} | `
				+ `Supprimés : ${Number(job.deleted)} | `
				+ `<strong class="${failClass}">En échec : ${Number(job.failed)}</strong>`;

			if (job.failed > 0) {
				html += `<div class="geo-job-error-note">⚠️ Attention : ${Number(job.failed)} document(s) en échec malgré la fin du job. Vérifiez les logs Bedrock.</div>`;
			}
			if (job.failure_reasons?.length) {
				html += `<div class="geo-job-error-reasons">${escapeHtml(job.failure_reasons.join(' / '))}</div>`;
			}

			const $details = document.getElementById('geo-job-details');
			if ($details) $details.innerHTML = html;

			if (job.status === 'IN_PROGRESS' || job.status === 'STARTING') {
				setTimeout(() => refreshIngestionStatus(false), 10000);
			}
		}

		if (data.doc_count !== null && data.doc_count !== undefined) {
			const $counter = document.getElementById('geo-kb-doc-counter');
			if ($counter) {
				$counter.innerHTML = `📊 Total actuellement indexé dans la Knowledge Base : <strong>${Number(data.doc_count)} documents</strong>.`;
			}
		}
	} catch (error) {
		alert(error.message || 'Erreur AWS');
	} finally {
		if ($btn) $btn.disabled = false;
	}
}

export function initVectorSync() {
	onDelegate('#btn-geo-sync-single', 'click', async (event, $btn) => {
		event.preventDefault();
		const postId = getPostId();
		if (!postId) return;

		$btn.disabled = true;
		$btn.textContent = 'Synchro...';

		try {
			const data = await postAjax('geo_opt_vector_batch', { ids: [postId], force: 1 });
			if (data.errors?.length) {
				throw new Error(data.errors[0]);
			}
			window.location.reload();
		} catch (error) {
			alert(error.message || 'Erreur lors de la synchronisation.');
			$btn.disabled = false;
			$btn.textContent = 'Synchroniser';
		}
	});

	onDelegate('.js-geo-vector-sync', 'click', async (event, $btn) => {
		event.preventDefault();
		const ids = JSON.parse($btn.dataset.ids || '[]');
		const force = Number($btn.dataset.force) ? 1 : 0;
		const needConfirm = Boolean($btn.dataset.confirm);
		if (!ids.length) return;

		if (needConfirm && !confirm('⚠️ Attention : ré-écrire tout le corpus sur S3 forcera Bedrock à re-vectoriser toutes les pages (~30 min à cause des quotas Cohere Embed v4).\n\nContinuer malgré tout ?')) {
			return;
		}

		document.querySelectorAll('.js-geo-vector-sync').forEach(($el) => { $el.disabled = true; });
		document.getElementById('geo-vector-progress-box')?.classList.add('is-visible');
		const $bar = document.getElementById('geo-vector-progress-bar');
		$bar?.classList.remove('is-danger');
		setProgressWidth($bar, 0);

		const $counter = document.getElementById('geo-vector-progress-counter');
		const $label = document.getElementById('geo-vector-progress-label');
		const $errors = document.getElementById('geo-vector-progress-errors');
		if ($label) $label.textContent = 'Synchronisation S3 en cours...';
		if ($errors) $errors.innerHTML = '';

		const batchSize = 10;
		let processed = 0;
		let totalIndexed = 0;

		for (let i = 0; i < ids.length; i += batchSize) {
			const batch = ids.slice(i, i + batchSize);
			const isLast = i + batchSize >= ids.length ? 1 : 0;

			try {
				const data = await postAjax('geo_opt_vector_batch', { ids: batch, force, is_last: isLast });
				totalIndexed += data.indexed || 0;
				data.errors?.forEach((err) => appendProgressError($errors, err));
			} catch (error) {
				appendProgressError($errors, error.message || `Erreur réseau sur le lot ${Math.floor(i / batchSize) + 1}`);
			}

			processed += batch.length;
			setProgressWidth($bar, Math.min(100, Math.round((processed / ids.length) * 100)));
			if ($counter) $counter.textContent = `${processed} / ${ids.length} (${totalIndexed} envoyées sur S3)`;
		}

		if ($label) $label.textContent = `✅ Dépôt S3 terminé (${totalIndexed} pages mises à jour). Synchronisation KB programmée.`;
		setTimeout(() => window.location.reload(), 1500);
	});

	onDelegate('#btn-geo-refresh-job', 'click', (event) => {
		event.preventDefault();
		refreshIngestionStatus(true);
	});

	onDelegate('#btn-geo-trigger-ingestion', 'click', async (event, $btn) => {
		event.preventDefault();
		$btn.disabled = true;
		$btn.textContent = 'Démarrage...';

		try {
			const data = await postAjax('geo_opt_start_ingestion');
			if (!data.started && data.reason === 'already_running') {
				alert(`Un job d'ingestion est déjà en cours sur Bedrock (${data.job.status}). Patientez quelques minutes.`);
			}
			await refreshIngestionStatus(false);
		} catch (error) {
			alert(`Erreur : ${error.message || 'Impossible de lancer le job.'}`);
		} finally {
			$btn.disabled = false;
			$btn.textContent = 'Synchroniser l\'index KB';
		}
	});

	onDelegate('#btn-geo-vector-purge', 'click', async (event) => {
		event.preventDefault();
		if (!confirm('⚠️ Attention : tous les fichiers présents dans le dossier S3 pages/ vont être supprimés et la Knowledge Base sera vidée (y compris les anciens documents).\n\nConfirmer la remise à zéro complète ?')) {
			return;
		}

		const $controls = document.querySelectorAll('.js-geo-vector-sync, #btn-geo-vector-purge, #btn-geo-trigger-ingestion');
		$controls.forEach(($el) => { $el.disabled = true; });

		document.getElementById('geo-vector-progress-box')?.classList.add('is-visible');
		const $bar = document.getElementById('geo-vector-progress-bar');
		$bar?.classList.add('is-danger');
		setProgressWidth($bar, 20);

		const $counter = document.getElementById('geo-vector-progress-counter');
		const $label = document.getElementById('geo-vector-progress-label');
		const $errors = document.getElementById('geo-vector-progress-errors');
		if ($counter) $counter.textContent = '0 fichier supprimé';
		if ($label) $label.textContent = 'Suppression des fichiers S3 en cours...';
		if ($errors) $errors.innerHTML = '';

		let nextToken = '';
		let totalDeleted = 0;

		do {
			try {
				const data = await postAjax('geo_opt_vector_purge', { next_token: nextToken });
				totalDeleted += data.deleted || 0;
				nextToken = data.next_token || '';
				if ($counter) $counter.textContent = `${totalDeleted} fichiers S3 supprimés`;
				setProgressWidth($bar, nextToken ? 65 : 100);
			} catch (error) {
				appendProgressError($errors, error.message || 'Erreur réseau lors de la purge.');
				break;
			}
		} while (nextToken);

		if (!$errors?.children.length) {
			if ($label) $label.textContent = `✅ S3 vidé (${totalDeleted} fichiers supprimés) et synchronisation Bedrock démarrée. Rechargement...`;
			setTimeout(() => window.location.reload(), 1500);
		} else {
			$controls.forEach(($el) => { $el.disabled = false; });
		}
	});
}
