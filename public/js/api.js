/**
 * Utilitaires partagés : client AJAX WordPress (fetch), délégation DOM et presse-papier.
 */

export function getConfig() {
	return window.geo_optimizer ?? null;
}

export function getPostId() {
	const config = getConfig();
	return config?.post_id || document.getElementById('post_ID')?.value || '';
}

export function escapeHtml(rawText) {
	const $div = document.createElement('div');
	$div.textContent = String(rawText ?? '');
	return $div.innerHTML;
}

export function setProgressWidth($bar, percent) {
	$bar?.style.setProperty('--geo-progress', `${percent}%`);
}

export function onDelegate(selector, eventType, handler) {
	document.addEventListener(eventType, (event) => {
		const $target = event.target?.closest?.(selector);
		if ($target) {
			handler(event, $target);
		}
	});
}

export async function copyToClipboard(text) {
	if (navigator.clipboard?.writeText) {
		await navigator.clipboard.writeText(text);
		return;
	}

	const $temp = document.createElement('textarea');
	$temp.value = text;
	$temp.setAttribute('readonly', '');
	$temp.className = 'screen-reader-text';
	document.body.appendChild($temp);
	$temp.select();
	document.execCommand('copy');
	document.body.removeChild($temp);
}

/**
 * Exécute un appel admin-ajax.php et retourne `json.data` ou lève une Error explicite.
 */
export async function postAjax(action, payload = {}) {
	const config = getConfig();
	if (!config?.ajax_url) {
		throw new Error('Configuration geo_optimizer manquante.');
	}

	const body = new URLSearchParams();
	body.set('action', action);
	body.set('nonce', config.nonce || '');

	for (const [key, value] of Object.entries(payload)) {
		if (value === undefined || value === null) continue;
		if (Array.isArray(value)) {
			value.forEach((item) => body.append(`${key}[]`, String(item)));
		} else {
			body.set(key, String(value));
		}
	}

	const response = await fetch(config.ajax_url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
		body: body.toString(),
	});

	let json = null;
	try {
		json = await response.json();
	} catch {
		throw new Error(`Réponse serveur invalide (HTTP ${response.status}).`);
	}

	if (!response.ok || !json?.success) {
		const message = json?.data?.message || (typeof json?.data === 'string' ? json.data : '') || `Erreur HTTP ${response.status}`;
		throw new Error(message);
	}

	return json.data ?? {};
}
